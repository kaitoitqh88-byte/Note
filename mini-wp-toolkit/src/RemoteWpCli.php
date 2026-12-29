<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/SshAuthPause.php';

use phpseclib3\Net\SSH2;

final class RemoteWpCli implements WpCliInterface
{
    private SSH2 $ssh;
    private string $username;
    private string $binary;
    private string $webRoot;
    private int $timeout;

    public function __construct(
        string $host,
        int $port,
        string $username,
        string $password,
        string $binary = 'wp',
        string $webRoot = '/www/wwwroot',
        int $timeout = 300
    ) {
        $this->username = $username;
        $this->binary = $binary;
        $this->webRoot = rtrim($webRoot, '/');
        if ($this->webRoot === '' || $this->webRoot[0] !== '/' || strpos($this->webRoot, '..') !== false) {
            throw new InvalidArgumentException('The remote website root must be a safe absolute Linux path.');
        }
        $this->timeout = max(10, $timeout);
        $this->ssh = new SSH2($host, $port, 15);
        $this->ssh->setTimeout($this->timeout);

        if (!\SshAuthPause::login($this->ssh, $username, $password, 'RemoteWpCli')) {
            throw new RuntimeException(\SshAuthPause::failureMessage('SSH authentication failed for the selected VPS profile.'));
        }
    }

    public function download(string $sitePath): string
    {
        return $this->runCommand($sitePath, ['core', 'download']);
    }

    public function createConfig(
        string $sitePath,
        string $databaseName,
        string $databaseUser,
        string $databasePassword,
        string $databaseHost = 'localhost'
    ): string {
        return $this->runCommand($sitePath, [
            'config',
            'create',
            '--dbname=' . $databaseName,
            '--dbuser=' . $databaseUser,
            '--dbpass=' . $databasePassword,
            '--dbhost=' . $databaseHost,
            '--dbprefix=wp_',
            '--dbcharset=utf8mb4',
            '--skip-check',
        ]);
    }

    public function install(
        string $sitePath,
        string $url,
        string $title,
        string $adminUser,
        string $adminPassword,
        string $adminEmail
    ): string {
        return $this->runCommand($sitePath, [
            'core',
            'install',
            '--url=' . $url,
            '--title=' . $title,
            '--admin_user=' . $adminUser,
            '--admin_password=' . $adminPassword,
            '--admin_email=' . $adminEmail,
            '--skip-email',
        ]);
    }

    public function verifyCoreChecksums(string $sitePath): array
    {
        $result = $this->executeCommand($sitePath, ['core', 'verify-checksums', '--include-root']);
        if ($result['output'] === false) {
            throw new RuntimeException('Could not read the remote WP-CLI scan result.');
        }

        return $result;
    }

    public function getCoreVersion(string $sitePath): string
    {
        $version = $this->runCommand($sitePath, ['core', 'version']);
        if (!preg_match('/^[0-9][0-9A-Za-z.-]*$/', $version)) {
            throw new RuntimeException('Could not determine the remote WordPress version.');
        }

        return $version;
    }

    public function checkCoreUpdates(string $sitePath): array
    {
        $result = $this->executeCommand($sitePath, [
            'core',
            'check-update',
            '--format=json',
        ]);
        $output = is_string($result['output']) ? trim($result['output']) : '';
        if ($output === '') {
            return [];
        }

        try {
            $updates = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Could not parse the remote WordPress update information.');
        }

        if (!is_array($updates)) {
            throw new RuntimeException('Could not parse the remote WordPress update information.');
        }

        return $updates;
    }

    public function updateCore(string $sitePath, ?string $targetVersion = null): string
    {
        $arguments = ['core', 'update'];
        if ($targetVersion !== null) {
            $targetVersion = trim($targetVersion);
            if (!preg_match('/^[0-9]+(?:\.[0-9]+){1,2}(?:-[0-9A-Za-z.-]+)?$/', $targetVersion)) {
                throw new InvalidArgumentException('The target WordPress version is invalid.');
            }
            $arguments[] = '--version=' . $targetVersion;
        }

        $output = $this->runCommand($sitePath, $arguments);
        return trim($output);
    }

    public function getWpCronStatus(string $sitePath): array
    {
        $output = $this->runCommand($sitePath, ['config', 'list', '--format=json']);
        try {
            $config = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Could not parse the remote WordPress configuration.');
        }

        if (!is_array($config)) {
            throw new RuntimeException('Could not parse the remote WordPress configuration.');
        }

        foreach ($config as $entry) {
            if (!is_array($entry) || ($entry['name'] ?? null) !== 'DISABLE_WP_CRON') {
                continue;
            }

            return [
                'configured' => true,
                'disabled' => (bool) ($entry['value'] ?? false),
            ];
        }

        return [
            'configured' => false,
            'disabled' => false,
        ];
    }

    public function setWpCronDisabled(string $sitePath, bool $disabled): array
    {
        $status = $this->getWpCronStatus($sitePath);
        if ($disabled) {
            $this->runCommand($sitePath, [
                'config',
                'set',
                'DISABLE_WP_CRON',
                'true',
                '--raw',
                '--anchor=$table_prefix',
                '--placement=before',
            ]);
        } elseif ($status['configured']) {
            $this->runCommand($sitePath, ['config', 'delete', 'DISABLE_WP_CRON']);
        }

        $updatedStatus = $this->getWpCronStatus($sitePath);
        if ($updatedStatus['disabled'] !== $disabled) {
            throw new RuntimeException('The WordPress cron setting did not reach the requested state.');
        }

        return $updatedStatus;
    }

    public function findWordPressSites(): array
    {
        $command = 'find ' . $this->quoteRemoteArgument($this->webRoot)
            . ' -mindepth 3 -maxdepth 8 -type f -path \'*/wp-includes/version.php\' -print';
        $this->ssh->setTimeout($this->timeout);
        $output = $this->ssh->exec($command);
        $exitCode = $this->ssh->getExitStatus();
        if ($output === false || ($exitCode !== null && $exitCode !== 0)) {
            throw new RuntimeException('Could not discover WordPress installations under the configured website root.');
        }

        $sites = [];
        foreach (preg_split('/\r?\n/', trim((string) $output)) ?: [] as $versionFile) {
            if ($versionFile === '') {
                continue;
            }
            $sitePath = substr($versionFile, 0, -strlen('/wp-includes/version.php'));
            $this->validateSitePath($sitePath);
            $sites[$sitePath] = $sitePath;
        }

        return array_values($sites);
    }

    public function scanPhpFiles(string $sitePath): array
    {
        $this->validateSitePath($sitePath);

        $patterns = [
            'phar' => '__HALT_COMPILER[[:space:]]*\\([[:space:]]*\\)[[:space:]]*;|GBMB',
            'encoder' => 'ionCube|ioncube|SourceGuardian|Source Guardian|Zend Guard|zend_loader_file_encoded|ixed\\.|phpBolt|SG[0-9]{2,}',
            'obfuscation' => 'eval[[:space:]]*\\([[:space:]]*(base64_decode|gzinflate|gzuncompress|str_rot13)[[:space:]]*\\(|assert[[:space:]]*\\([[:space:]]*base64_decode',
        ];
        $combinedPattern = '(' . implode(')|(', array_values($patterns)) . ')';
        $script = 'for file do '
            . 'grep -a -i -q -E ' . $this->quoteRemoteArgument($combinedPattern) . ' -- "$file"; status=$?; '
            . '[ "$status" -le 1 ] || exit "$status"; '
            . 'if [ "$status" -eq 0 ]; then '
            . 'markers=""; '
            . 'grep -a -i -q -E ' . $this->quoteRemoteArgument($patterns['phar']) . ' -- "$file"; status=$?; '
            . '[ "$status" -le 1 ] || exit "$status"; '
            . 'if [ "$status" -eq 0 ]; then markers="${markers}phar,"; fi; '
            . 'grep -a -i -q -E ' . $this->quoteRemoteArgument($patterns['encoder']) . ' -- "$file"; status=$?; '
            . '[ "$status" -le 1 ] || exit "$status"; '
            . 'if [ "$status" -eq 0 ]; then markers="${markers}encoder,"; fi; '
            . 'grep -a -i -q -E ' . $this->quoteRemoteArgument($patterns['obfuscation']) . ' -- "$file"; status=$?; '
            . '[ "$status" -le 1 ] || exit "$status"; '
            . 'if [ "$status" -eq 0 ]; then markers="${markers}obfuscation,"; fi; '
            . 'encoded=$(printf "%s" "$file" | base64 | tr -d "\\n"); '
            . 'printf "%s\\t%s\\n" "$markers" "$encoded"; '
            . 'fi; done';
        $command = 'find ' . $this->quoteRemoteArgument($sitePath)
            . ' -mindepth 1 -maxdepth 1 -type f -name \'index.php\''
            . ' -exec sh -c ' . $this->quoteRemoteArgument($script) . ' sh {} +'
            . '; scan_status=$?; printf "\\n__WP_PHP_SCAN_EXIT__%s\\n" "$scan_status"; exit "$scan_status"';

        $this->ssh->setTimeout($this->timeout);
        $output = $this->ssh->exec($command);
        $exitCode = $this->ssh->getExitStatus();
        $stdError = trim((string) $this->ssh->getStdError());
        if ($output === false) {
            throw new RuntimeException(
                'Could not execute the PHP file scan under ' . $sitePath
                . ($stdError !== '' ? ': ' . substr($stdError, -1000) : '.')
            );
        }

        $scanExitCode = null;
        if (preg_match('/(?:^|\n)__WP_PHP_SCAN_EXIT__(\d+)\s*$/', (string) $output, $matches)) {
            $scanExitCode = (int) $matches[1];
            $output = preg_replace('/(?:^|\n)__WP_PHP_SCAN_EXIT__\d+\s*$/', '', (string) $output);
        } elseif ($exitCode !== false) {
            $scanExitCode = $exitCode;
        }
        if ($scanExitCode !== 0) {
            $diagnostic = $stdError !== '' ? substr($stdError, -1000) : '';
            $statusText = $scanExitCode === null
                ? 'remote shell did not return a scan exit status'
                : 'remote scan exited with code ' . $scanExitCode;
            throw new RuntimeException(
                'Could not scan PHP files under ' . $sitePath . ': ' . $statusText
                . ($diagnostic !== '' ? '. ' . $diagnostic : '.')
            );
        }

        $findings = [];
        foreach (preg_split('/\r?\n/', trim((string) $output)) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            $parts = explode("\t", $line, 2);
            if (count($parts) !== 2) {
                throw new RuntimeException('The remote PHP file scan returned an invalid result.');
            }
            $filePath = base64_decode($parts[1], true);
            if (!is_string($filePath) || strpos($filePath, $sitePath . '/') !== 0) {
                throw new RuntimeException('The remote PHP file scan returned an invalid file path.');
            }
            $findings[] = [
                'file' => $filePath,
                'types' => array_values(array_filter(explode(',', rtrim($parts[0], ',')))),
            ];
        }

        return $findings;
    }

    public function scanWordPressStructure(string $sitePath): array
    {
        $this->validateSitePath($sitePath);

        $rootIndex = rtrim($sitePath, '/') . '/index.php';
        return [
            'root_index_exists' => $this->remoteFileExists($rootIndex),
            'root_images_directory_exists' => $this->remoteDirectoryExists(
                rtrim($sitePath, '/') . '/images'
            ),
        ];
    }

    private function remoteDirectoryExists(string $path): bool
    {
        $this->ssh->setTimeout($this->timeout);
        $this->ssh->exec('test -d ' . $this->quoteRemoteArgument($path));
        $status = $this->ssh->getExitStatus();
        if ($status === 0) {
            return true;
        }
        if ($status === 1) {
            return false;
        }
        throw new RuntimeException('Could not inspect the root images directory at ' . $path . '.');
    }

    private function remoteFileExists(string $path): bool
    {
        $this->ssh->setTimeout($this->timeout);
        $this->ssh->exec('test -f ' . $this->quoteRemoteArgument($path));
        $status = $this->ssh->getExitStatus();
        if ($status === 0) {
            return true;
        }
        if ($status === 1) {
            return false;
        }
        throw new RuntimeException('Could not inspect the root index.php file at ' . $path . '.');
    }

    public function runCommand(string $sitePath, array $arguments): string
    {
        $result = $this->executeCommand($sitePath, $arguments);
        if ($result['output'] === false || ($result['exit_code'] !== null && $result['exit_code'] !== 0)) {
            $message = trim((string) $result['output']);
            if ($message === '') {
                $message = 'Remote WP-CLI command failed with exit code ' . (string) $result['exit_code'] . '.';
            }
            throw new RuntimeException(substr($message, -1000));
        }

        return trim((string) $result['output']);
    }

    private function executeCommand(string $sitePath, array $arguments): array
    {
        $this->validateSitePath($sitePath);
        if ($arguments === []) {
            throw new InvalidArgumentException('A WP-CLI command is required.');
        }
        foreach ($arguments as $argument) {
            if (!is_string($argument) || strpos($argument, "\0") !== false) {
                throw new InvalidArgumentException('WP-CLI arguments must be strings without null bytes.');
            }
        }

        $command = 'cd ' . $this->quoteRemoteArgument($sitePath)
            . ' && ' . $this->quoteRemoteArgument($this->binary)
            . ' --no-color';
        $command = 'test -d ' . $this->quoteRemoteArgument($sitePath)
            . ' && ' . $command;
        if ($this->username === 'root') {
            $command .= ' --allow-root';
        }
        foreach ($arguments as $argument) {
            $command .= ' ' . $this->quoteRemoteArgument($argument);
        }

        $this->ssh->setTimeout($this->timeout);
        $output = $this->ssh->exec($command);
        return [
            'output' => $output,
            'exit_code' => $this->ssh->getExitStatus(),
        ];
    }

    private function validateSitePath(string $sitePath): void
    {
        if (strpos($sitePath, $this->webRoot . '/') !== 0
            || strpos($sitePath, '..') !== false
            || strpos($sitePath, '//') !== false
            || !preg_match('#^[a-zA-Z0-9._/-]+$#', $sitePath)) {
            throw new InvalidArgumentException('The remote WordPress path is invalid.');
        }
    }

    private function quoteRemoteArgument(string $argument): string
    {
        return "'" . str_replace("'", "'\\''", $argument) . "'";
    }
}
