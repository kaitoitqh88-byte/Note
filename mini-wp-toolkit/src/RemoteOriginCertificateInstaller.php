<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/SshAuthPause.php';

use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;

final class RemoteOriginCertificateInstaller
{
    private const NGINX_VHOST_DIRECTORY = '/www/server/panel/vhost/nginx';
    private const NGINX_CERTIFICATE_DIRECTORY = '/www/server/panel/vhost/cert';
    private const NGINX_REWRITE_DIRECTORY = '/www/server/panel/vhost/rewrite';
    private const FORCE_HTTPS_MARKER = '# Mini WP Toolkit: Force HTTPS';

    public function install(
        array $profile,
        string $domain,
        string $certificate,
        string $privateKey,
        bool $forceHttps = false,
        bool $configureWordPressRewrite = false
    ): array
    {
        if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/i', $domain)) {
            throw new InvalidArgumentException('Enter a valid website domain.');
        }
        $this->validateCertificatePair($certificate, $privateKey, $domain);

        $host = (string) ($profile['ip'] ?? '');
        $username = (string) ($profile['username'] ?? '');
        $password = (string) ($profile['password'] ?? '');
        $port = (int) ($profile['ssh_port'] ?? 22);
        if (filter_var($host, FILTER_VALIDATE_IP) === false || $username === '' || $password === '') {
            throw new InvalidArgumentException('The selected VPS profile does not have valid SSH credentials.');
        }
        $panelUrl = trim((string) ($profile['panel_url'] ?? ''));
        $apiKey = trim((string) ($profile['api_key'] ?? ''));
        $apiSecret = trim((string) ($profile['api_secret'] ?? ''));
        if ($panelUrl === '' || $apiKey === '' || $apiSecret === '') {
            throw new InvalidArgumentException('The selected VPS profile must include aaPanel API access to synchronize certificate metadata over SSH.');
        }
        $ssh = new SSH2($host, $port, 15);
        $ssh->setTimeout(120);
        if (!\SshAuthPause::login($ssh, $username, $password, 'RemoteOriginCertificateInstaller')) {
            throw new RuntimeException(\SshAuthPause::failureMessage('SSH authentication failed for the selected VPS profile.'));
        }
        $sftp = new SFTP($host, $port, 15);
        if (!\SshAuthPause::login($sftp, $username, $password, 'RemoteOriginCertificateInstaller')) {
            throw new RuntimeException(\SshAuthPause::failureMessage('SFTP authentication failed for the selected VPS profile.'));
        }

        $configPath = self::NGINX_VHOST_DIRECTORY . '/' . $domain . '.conf';
        $certificateDirectory = self::NGINX_CERTIFICATE_DIRECTORY . '/' . $domain;
        $certificatePath = $certificateDirectory . '/fullchain.pem';
        $privateKeyPath = $certificateDirectory . '/privkey.pem';
        if (!$sftp->is_file($configPath)) {
            throw new RuntimeException('aaPanel Nginx vhost configuration was not found for ' . $domain . '.');
        }
        $originalConfig = $sftp->get($configPath);
        if (!is_string($originalConfig)) {
            throw new RuntimeException('Could not read the aaPanel Nginx vhost configuration.');
        }
        $rewritePath = null;
        $oldRewriteConfig = null;
        $updatedRewriteConfig = null;
        $configForInstall = $originalConfig;
        if ($configureWordPressRewrite) {
            $rewritePath = self::NGINX_REWRITE_DIRECTORY . '/' . $domain . '.conf';
            if (!$sftp->is_dir(self::NGINX_REWRITE_DIRECTORY)) {
                throw new RuntimeException('The aaPanel URL Rewrite directory was not found.');
            }
            if ($sftp->is_file($rewritePath)) {
                $oldRewriteConfig = $sftp->get($rewritePath);
                if (!is_string($oldRewriteConfig)) {
                    throw new RuntimeException('Could not read the existing aaPanel URL Rewrite file.');
                }
            }
            $rewriteFiles = self::buildWordPressRewriteFiles($originalConfig, $oldRewriteConfig, $domain);
            $configForInstall = $rewriteFiles['nginx_config'];
            $updatedRewriteConfig = $rewriteFiles['rewrite_config'];
        }
        if ($forceHttps) {
            // Validate the redirect before remote changes; apply it only after the SSL reload succeeds.
            self::buildNginxConfig(
                $configForInstall,
                $domain,
                $certificatePath,
                $privateKeyPath,
                true
            );
        }
        $updatedConfig = self::buildNginxConfig(
            $configForInstall,
            $domain,
            $certificatePath,
            $privateKeyPath,
            false
        );

        $oldCertificate = $sftp->is_file($certificatePath) ? $sftp->get($certificatePath) : null;
        $oldPrivateKey = $sftp->is_file($privateKeyPath) ? $sftp->get($privateKeyPath) : null;
        if ($oldCertificate !== null && !is_string($oldCertificate)
            || $oldPrivateKey !== null && !is_string($oldPrivateKey)) {
            throw new RuntimeException('Could not read the existing aaPanel certificate files for safe replacement.');
        }
        if (!$sftp->is_dir($certificateDirectory) && !$sftp->mkdir($certificateDirectory, 0750, true)) {
            throw new RuntimeException('Could not create the aaPanel certificate directory.');
        }

        $nonce = bin2hex(random_bytes(8));
        $backupPath = $configPath . '.origin-backup-' . $nonce;
        $rewriteBackupPath = $oldRewriteConfig === null || $rewritePath === null
            ? null
            : $rewritePath . '.origin-backup-' . $nonce;
        $secureTemporaryDirectory = '/tmp/mini-wp-origin-ssl-' . $nonce;
        if (!$sftp->put($backupPath, $originalConfig, SFTP::SOURCE_STRING)
            || !$sftp->chmod(0600, $backupPath)) {
            if ($sftp->file_exists($backupPath)) {
                $sftp->delete($backupPath);
            }
            throw new RuntimeException('Could not preserve a backup of the current aaPanel Nginx configuration.');
        }
        if ($rewriteBackupPath !== null
            && (!$sftp->put($rewriteBackupPath, $oldRewriteConfig, SFTP::SOURCE_STRING)
                || !$sftp->chmod(0600, $rewriteBackupPath))) {
            if ($sftp->file_exists($rewriteBackupPath)) {
                $sftp->delete($rewriteBackupPath);
            }
            $sftp->delete($backupPath);
            throw new RuntimeException('Could not preserve a backup of the current aaPanel URL Rewrite file.');
        }
        if (!$sftp->mkdir($secureTemporaryDirectory, 0700)
            || !$sftp->chmod(0700, $secureTemporaryDirectory)) {
            if ($sftp->is_dir($secureTemporaryDirectory)) {
                $sftp->rmdir($secureTemporaryDirectory);
            }
            if ($rewriteBackupPath !== null) {
                $sftp->delete($rewriteBackupPath);
            }
            $sftp->delete($backupPath);
            throw new RuntimeException('Could not create a private temporary directory for the Origin private key.');
        }

        $metadataSynced = false;
        $metadataWarning = null;
        try {
            $this->writeRemoteFile(
                $sftp,
                $ssh,
                $certificatePath,
                $certificate,
                0644,
                $nonce . 'c',
                $secureTemporaryDirectory
            );
            $this->writeRemoteFile(
                $sftp,
                $ssh,
                $privateKeyPath,
                $privateKey,
                0600,
                $nonce . 'k',
                $secureTemporaryDirectory
            );
            if ($rewritePath !== null && $updatedRewriteConfig !== null) {
                $this->writeRemoteFile($sftp, $ssh, $rewritePath, $updatedRewriteConfig, 0644, $nonce . 'w');
            }
            $this->writeRemoteFile($sftp, $ssh, $configPath, $updatedConfig, 0644, $nonce . 'm');
            $this->verifyDeployedCertificateFiles(
                $sftp,
                $certificatePath,
                $privateKeyPath,
                $certificate,
                $privateKey
            );
            $this->validateAndReloadNginx($ssh);
            if ($forceHttps) {
                $updatedConfig = self::buildNginxConfig(
                    $updatedConfig,
                    $domain,
                    $certificatePath,
                    $privateKeyPath,
                    true
                );
                $this->writeRemoteFile($sftp, $ssh, $configPath, $updatedConfig, 0644, $nonce . 'h');
                $this->validateAndReloadNginx($ssh);
            }
            $sshDeployedConfig = $updatedConfig;

            try {
                $this->setAaPanelSsl(
                    $sftp,
                    $ssh,
                    $profile,
                    $domain,
                    $certificatePath,
                    $privateKeyPath,
                    $secureTemporaryDirectory,
                    $nonce,
                    $certificate,
                    $privateKey
                );
                $this->verifyDeployedCertificateFiles(
                    $sftp,
                    $certificatePath,
                    $privateKeyPath,
                    $certificate,
                    $privateKey
                );
                $panelConfig = $sftp->get($configPath);
                if (!is_string($panelConfig)) {
                    throw new RuntimeException('aaPanel did not return the updated Nginx vhost configuration.');
                }
                $updatedConfig = self::buildNginxConfig(
                    $panelConfig,
                    $domain,
                    $certificatePath,
                    $privateKeyPath,
                    $forceHttps
                );
                $this->writeRemoteFile($sftp, $ssh, $configPath, $updatedConfig, 0644, $nonce . 'p');
                $this->validateAndReloadNginx($ssh);
                $this->syncAaPanelSslMetadata(
                    $sftp,
                    $ssh,
                    $profile,
                    $domain,
                    $secureTemporaryDirectory,
                    $nonce,
                    $certificate,
                    $privateKey
                );
                $metadataSynced = true;
            } catch (RuntimeException $exception) {
                $metadataWarning = 'aaPanel metadata synchronization was skipped; SSH SSL remains installed: '
                    . $exception->getMessage();
                $this->writeRemoteFile(
                    $sftp,
                    $ssh,
                    $certificatePath,
                    $certificate,
                    0644,
                    $nonce . 'f',
                    $secureTemporaryDirectory
                );
                $this->writeRemoteFile(
                    $sftp,
                    $ssh,
                    $privateKeyPath,
                    $privateKey,
                    0600,
                    $nonce . 'g',
                    $secureTemporaryDirectory
                );
                if ($rewritePath !== null && $updatedRewriteConfig !== null) {
                    $this->writeRemoteFile(
                        $sftp,
                        $ssh,
                        $rewritePath,
                        $updatedRewriteConfig,
                        0644,
                        $nonce . 'r'
                    );
                }
                $this->verifyDeployedCertificateFiles(
                    $sftp,
                    $certificatePath,
                    $privateKeyPath,
                    $certificate,
                    $privateKey
                );
                $updatedConfig = $sshDeployedConfig;
                $this->writeRemoteFile($sftp, $ssh, $configPath, $updatedConfig, 0644, $nonce . 'f');
                $this->validateAndReloadNginx($ssh);
            }
        } catch (Throwable $exception) {
            $rollbackErrors = $this->rollback(
                $sftp,
                $ssh,
                $configPath,
                $originalConfig,
                $certificatePath,
                $oldCertificate,
                $privateKeyPath,
                $oldPrivateKey,
                $nonce,
                $secureTemporaryDirectory,
                $rewritePath,
                $oldRewriteConfig
            );
            if (!$this->removePrivateTemporaryDirectory($sftp, $secureTemporaryDirectory, $nonce)) {
                $rollbackErrors[] = 'Could not remove the private temporary directory ' . $secureTemporaryDirectory;
            }
            if ($rollbackErrors === []) {
                if ($sftp->file_exists($backupPath)) {
                    $sftp->delete($backupPath);
                }
                if ($rewriteBackupPath !== null && $sftp->file_exists($rewriteBackupPath)) {
                    $sftp->delete($rewriteBackupPath);
                }
            }
            $backupLocations = [$backupPath];
            if ($rewriteBackupPath !== null) {
                $backupLocations[] = $rewriteBackupPath;
            } elseif ($rewritePath !== null) {
                $backupLocations[] = $rewritePath;
            }
            $rollbackMessage = $rollbackErrors === []
                ? ''
                : ' Rollback was incomplete; review backups at '
                    . implode(' and ', $backupLocations) . ': ' . implode('; ', $rollbackErrors);
            throw new RuntimeException(
                'Could not deploy the Origin Certificate over SSH to Nginx: '
                    . $exception->getMessage() . $rollbackMessage,
                0,
                $exception
            );
        }

        $cleanupWarning = $this->removePrivateTemporaryDirectory($sftp, $secureTemporaryDirectory, $nonce)
            ? null
            : 'Could not remove the private temporary directory ' . $secureTemporaryDirectory;

        return [
            'certificate_path' => $certificatePath,
            'private_key_path' => $privateKeyPath,
            'config_backup_path' => $backupPath,
            'rewrite_path' => $rewritePath,
            'rewrite_backup_path' => $rewriteBackupPath,
            'deployment_method' => 'ssh',
            'aapanel_metadata_synced' => $metadataSynced,
            'metadata_warning' => $metadataWarning,
            'cleanup_warning' => $cleanupWarning,
        ];
    }

    public static function buildNginxConfig(
        string $config,
        string $domain,
        string $certificatePath,
        string $privateKeyPath,
        bool $forceHttps = false
    ): string {
        $matches = self::findMatchingServerBlocks($config, $domain);
        $selected = self::selectMatchingServerBlock($matches);
        $httpMatches = array_filter($matches, static function (array $match): bool {
            return $match['has_http_listener'];
        });
        if ($forceHttps && $httpMatches === []) {
            throw new RuntimeException('The matching aaPanel Nginx vhost has no HTTP port 80 listener for Force HTTPS.');
        }
        $wildcardHttpBlockOpen = $forceHttps && $httpMatches !== []
            ? $httpMatches[0]['block']['open']
            : null;

        $updates = [];
        foreach ($matches as $match) {
            $newBody = $match['body'];
            if ($match['block']['open'] === $selected['block']['open']) {
                $newBody = self::buildSslServerBlock(
                    $newBody,
                    $match['has_https_listener'],
                    $certificatePath,
                    $privateKeyPath,
                    $domain
                );
            }
            if ($match['block']['open'] === $wildcardHttpBlockOpen) {
                $newBody = self::addWildcardServerName($newBody, $domain);
            }
            $newBody = self::updateForceHttpsBlock(
                $newBody,
                $forceHttps && $match['has_http_listener']
            );
            $updates[] = [
                'start' => $match['block']['open'] + 1,
                'end' => $match['block']['close'],
                'body' => $newBody,
            ];
        }
        usort($updates, static function (array $left, array $right): int {
            return $right['start'] <=> $left['start'];
        });
        foreach ($updates as $update) {
            $config = substr($config, 0, $update['start'])
                . $update['body']
                . substr($config, $update['end']);
        }

        return $config;
    }

    public static function buildWordPressRewriteFiles(
        string $nginxConfig,
        ?string $rewriteConfig,
        string $domain
    ): array {
        $matches = self::findMatchingServerBlocks($nginxConfig, $domain);
        $selected = self::selectMatchingServerBlock($matches);
        $rewritePath = self::NGINX_REWRITE_DIRECTORY . '/' . $domain . '.conf';
        $rewriteIncludeFound = false;
        foreach (self::getTopLevelDirectives($selected['body']) as $directive) {
            if ($directive['name'] !== 'include') {
                continue;
            }
            $includePath = trim($directive['value'], " \t\n\r\0\x0B\"'");
            if ($includePath === $rewritePath) {
                $rewriteIncludeFound = true;
                break;
            }
        }
        if (!$rewriteIncludeFound) {
            throw new RuntimeException('The matching aaPanel vhost does not include its URL Rewrite file: ' . $rewritePath);
        }

        $bodyLines = self::splitLines($selected['body']);
        $rootLocations = self::findRootLocationBlocks($bodyLines);
        if (count($rootLocations) > 1) {
            throw new RuntimeException('Multiple exact location / blocks exist in the aaPanel vhost; refusing to move them into the URL Rewrite file.');
        }

        $rewriteContents = $rewriteConfig ?? '';
        if ($rootLocations !== []) {
            $legacyLocation = $rootLocations[0];
            $legacyBlockLines = array_slice(
                $bodyLines,
                $legacyLocation['start'],
                $legacyLocation['close'] - $legacyLocation['start'] + 1
            );
            $rewriteContents = self::mergeLegacyRootLocation($rewriteContents, $legacyBlockLines);
            $bodyLines = array_merge(
                array_slice($bodyLines, 0, $legacyLocation['start']),
                array_slice($bodyLines, $legacyLocation['close'] + 1)
            );
        }
        $updatedBody = self::removeWordPressAdminRewrite(implode('', $bodyLines));
        $block = $selected['block'];
        $updatedNginxConfig = substr($nginxConfig, 0, $block['open'] + 1)
            . $updatedBody
            . substr($nginxConfig, $block['close']);

        return [
            'nginx_config' => $updatedNginxConfig,
            'rewrite_config' => self::updateWordPressRewrite($rewriteContents),
        ];
    }

    private static function findMatchingServerBlocks(string $config, string $domain): array
    {
        $matches = [];
        foreach (self::findServerBlocks($config) as $block) {
            $body = substr($config, $block['open'] + 1, $block['close'] - $block['open'] - 1);
            $directives = self::getTopLevelDirectives($body);
            $names = [];
            foreach ($directives as $directive) {
                if ($directive['name'] === 'server_name') {
                    $names = array_merge($names, preg_split('/\s+/', trim($directive['value'])) ?: []);
                }
            }
            if (!in_array($domain, $names, true) && !in_array('www.' . $domain, $names, true)) {
                continue;
            }

            $hasHttpsListener = false;
            $hasHttpListener = false;
            foreach ($directives as $directive) {
                if ($directive['name'] === 'listen') {
                    $hasHttpsListener = $hasHttpsListener
                        || preg_match('/(?:^|[\s:])443(?:\s|$)/', $directive['value']) === 1;
                    $hasHttpListener = $hasHttpListener
                        || preg_match('/(?:^|[\s:])80(?:\s|$)/', $directive['value']) === 1;
                }
            }
            $matches[] = [
                'block' => $block,
                'body' => $body,
                'has_https_listener' => $hasHttpsListener,
                'has_http_listener' => $hasHttpListener,
            ];
        }

        return $matches;
    }

    private static function selectMatchingServerBlock(array $matches): array
    {
        if ($matches === []) {
            throw new RuntimeException('The aaPanel Nginx vhost does not contain the requested domain.');
        }
        $httpsMatches = array_values(array_filter($matches, static function (array $match): bool {
            return $match['has_https_listener'];
        }));
        $candidates = $httpsMatches !== [] ? $httpsMatches : $matches;
        if (count($candidates) !== 1) {
            throw new RuntimeException('Multiple aaPanel Nginx server blocks match this domain; refusing an ambiguous SSL update.');
        }

        return $candidates[0];
    }

    private static function updateWordPressRewrite(string $body): string
    {
        $body = self::updateRootLocationTryFiles($body);
        $lines = self::splitLines($body);
        $rewriteIndexes = [];
        $depth = 0;
        foreach ($lines as $index => $line) {
            if ($depth === 0
                && preg_match('/^\s*rewrite\s+\/wp-admin\$\s+[^;]+;/i', self::stripComment($line))) {
                if (!self::isManagedWordPressAdminRewrite($line)) {
                    throw new RuntimeException('A custom /wp-admin rewrite exists in the aaPanel URL Rewrite file; refusing to replace it.');
                }
                $rewriteIndexes[] = $index;
            }
            $depth += self::braceDelta($line);
        }

        if ($rewriteIndexes !== []) {
            $firstIndex = $rewriteIndexes[0];
            preg_match('/^[ \t]*/', $lines[$firstIndex], $indentMatch);
            $indent = $indentMatch[0] ?? '';
            $newline = strpos($lines[$firstIndex], "\r\n") !== false ? "\r\n" : "\n";
            $rewriteLines = array_fill_keys($rewriteIndexes, true);
            $output = [];
            foreach ($lines as $index => $line) {
                if (!isset($rewriteLines[$index])) {
                    $output[] = $line;
                } elseif ($index === $firstIndex) {
                    $output[] = $indent . 'rewrite /wp-admin$ $scheme://$host$uri/ permanent;' . $newline;
                }
            }

            return implode('', $output);
        }

        $newline = self::detectLineEnding($lines);
        if ($lines !== [] && substr($lines[count($lines) - 1], -1) !== "\n") {
            $lines[count($lines) - 1] .= $newline;
        }
        $lines[] = 'rewrite /wp-admin$ $scheme://$host$uri/ permanent;' . $newline;

        return implode('', $lines);
    }

    private static function updateRootLocationTryFiles(string $body): string
    {
        $lines = self::splitLines($body);
        $locationBlocks = self::findRootLocationBlocks($lines);
        if (count($locationBlocks) > 1) {
            throw new RuntimeException('Multiple exact location / blocks exist in the aaPanel vhost; refusing an ambiguous WordPress rewrite update.');
        }

        if ($locationBlocks === []) {
            $indent = '';
            $newline = self::detectLineEnding($lines);
            if ($lines !== [] && substr($lines[count($lines) - 1], -1) !== "\n") {
                $lines[count($lines) - 1] .= $newline;
            }
            if ($lines !== []) {
                $lines[] = $newline;
            }
            $lines[] = $indent . 'location /' . $newline;
            $lines[] = $indent . '{' . $newline;
            $lines[] = $indent . '    try_files $uri $uri/ /index.php?$args;' . $newline;
            $lines[] = $indent . '}' . $newline;

            return implode('', $lines);
        }

        $location = $locationBlocks[0];
        $tryFilesIndexes = [];
        $depth = 1;
        for ($index = $location['open'] + 1; $index < $location['close']; $index++) {
            if ($depth === 1) {
                $directive = self::getLineDirective($lines[$index]);
                if ($directive !== null && $directive['name'] === 'try_files') {
                    $tryFilesIndexes[] = $index;
                }
            }
            $depth += self::braceDelta($lines[$index]);
        }

        $indentSourceIndex = $tryFilesIndexes[0] ?? $location['start'];
        preg_match('/^[ \t]*/', $lines[$indentSourceIndex], $indentMatch);
        $indent = $tryFilesIndexes === []
            ? ($indentMatch[0] ?? '') . '    '
            : ($indentMatch[0] ?? '');
        $newlineSourceIndex = $tryFilesIndexes[0] ?? $location['open'];
        $newline = strpos($lines[$newlineSourceIndex], "\r\n") !== false ? "\r\n" : "\n";
        if ($tryFilesIndexes === []) {
            array_splice($lines, $location['open'] + 1, 0, [
                $indent . 'try_files $uri $uri/ /index.php?$args;' . $newline,
            ]);

            return implode('', $lines);
        }

        $tryFilesLines = array_fill_keys($tryFilesIndexes, true);
        $firstTryFilesIndex = $tryFilesIndexes[0];
        $output = [];
        foreach ($lines as $index => $line) {
            if (!isset($tryFilesLines[$index])) {
                $output[] = $line;
            } elseif ($index === $firstTryFilesIndex) {
                $output[] = $indent . 'try_files $uri $uri/ /index.php?$args;' . $newline;
            }
        }

        return implode('', $output);
    }

    private static function findRootLocationBlocks(array $lines): array
    {
        $blocks = [];
        $serverDepth = 0;
        $lineCount = count($lines);
        for ($index = 0; $index < $lineCount; $index++) {
            $content = trim(self::stripComment($lines[$index]));
            if ($serverDepth === 0 && preg_match('/^location\s+\/\s*\{\s*$/i', $content)) {
                $openIndex = $index;
            } elseif ($serverDepth === 0 && preg_match('/^location\s+\/\s*$/i', $content)) {
                $openIndex = null;
                for ($candidate = $index + 1; $candidate < $lineCount; $candidate++) {
                    $nextContent = trim(self::stripComment($lines[$candidate]));
                    if ($nextContent === '') {
                        continue;
                    }
                    if ($nextContent !== '{') {
                        throw new RuntimeException('The aaPanel location / block has an unsupported opening format.');
                    }
                    $openIndex = $candidate;
                    break;
                }
                if ($openIndex === null) {
                    throw new RuntimeException('The aaPanel location / block has no opening brace.');
                }
            } elseif ($serverDepth === 0 && preg_match('/^location\s+\/\s*\{/', $content)) {
                throw new RuntimeException('The aaPanel location / block must use a multi-line format to update WordPress rewrite rules safely.');
            } else {
                $serverDepth += self::braceDelta($lines[$index]);
                continue;
            }

            $blockDepth = 0;
            $closeIndex = null;
            for ($cursor = $openIndex; $cursor < $lineCount; $cursor++) {
                $blockDepth += self::braceDelta($lines[$cursor]);
                if ($blockDepth === 0) {
                    $closeIndex = $cursor;
                    break;
                }
            }
            if ($closeIndex === null) {
                throw new RuntimeException('The aaPanel location / block is incomplete.');
            }
            $blocks[] = [
                'start' => $index,
                'open' => $openIndex,
                'close' => $closeIndex,
            ];
            $index = $closeIndex;
        }

        return $blocks;
    }

    private static function mergeLegacyRootLocation(string $rewriteContents, array $legacyBlockLines): string
    {
        $legacyLocations = self::findRootLocationBlocks($legacyBlockLines);
        if (count($legacyLocations) !== 1) {
            throw new RuntimeException('Could not safely move the existing location / block into the aaPanel URL Rewrite file.');
        }
        $rewriteLines = self::splitLines($rewriteContents);
        $rewriteLocations = self::findRootLocationBlocks($rewriteLines);
        if (count($rewriteLocations) > 1) {
            throw new RuntimeException('Multiple exact location / blocks already exist in the aaPanel URL Rewrite file.');
        }

        if ($rewriteLocations === []) {
            $newline = self::detectLineEnding($rewriteLines);
            if ($rewriteLines !== [] && substr($rewriteLines[count($rewriteLines) - 1], -1) !== "\n") {
                $rewriteLines[count($rewriteLines) - 1] .= $newline;
            }
            if ($rewriteLines !== []) {
                $rewriteLines[] = $newline;
            }
            return implode('', array_merge($rewriteLines, $legacyBlockLines));
        }

        $legacyContent = self::getLocationContentWithoutTryFiles($legacyBlockLines, $legacyLocations[0]);
        $rewriteContent = self::getLocationContentWithoutTryFiles($rewriteLines, $rewriteLocations[0]);
        $legacyMeaningful = self::getMeaningfulLines($legacyContent);
        $rewriteMeaningful = self::getMeaningfulLines($rewriteContent);
        $legacySet = array_values(array_unique($legacyMeaningful));
        $rewriteSet = array_values(array_unique($rewriteMeaningful));
        if ($legacySet !== [] && $rewriteSet !== []
            && array_diff($legacySet, $rewriteSet) !== []
            && array_diff($rewriteSet, $legacySet) !== []) {
            throw new RuntimeException('The vhost and aaPanel URL Rewrite file contain different custom location / directives; merge them manually before retrying.');
        }
        if ($legacySet !== [] && array_diff($rewriteSet, $legacySet) === []) {
            $location = $rewriteLocations[0];
            $rewriteLines = array_merge(
                array_slice($rewriteLines, 0, $location['open'] + 1),
                $legacyContent,
                array_slice($rewriteLines, $location['close'])
            );
        }

        return implode('', $rewriteLines);
    }

    private static function getLocationContentWithoutTryFiles(array $lines, array $location): array
    {
        $content = [];
        $depth = 0;
        for ($index = $location['open'] + 1; $index < $location['close']; $index++) {
            $directive = $depth === 0 ? self::getLineDirective($lines[$index]) : null;
            if ($directive === null || $directive['name'] !== 'try_files') {
                $content[] = $lines[$index];
            }
            $depth += self::braceDelta($lines[$index]);
        }

        return $content;
    }

    private static function getMeaningfulLines(array $lines): array
    {
        $meaningful = [];
        foreach ($lines as $line) {
            $line = trim(self::stripComment($line));
            if ($line !== '') {
                $meaningful[] = $line;
            }
        }

        return $meaningful;
    }

    private static function removeWordPressAdminRewrite(string $body): string
    {
        $lines = self::splitLines($body);
        $output = [];
        $depth = 0;
        foreach ($lines as $line) {
            if ($depth === 0
                && preg_match('/^\s*rewrite\s+\/wp-admin\$\s+[^;]+;/i', self::stripComment($line))) {
                if (!self::isManagedWordPressAdminRewrite($line)) {
                    throw new RuntimeException('A custom /wp-admin rewrite exists in the vhost; move or review it manually before enabling WordPress Rewrite.');
                }
                continue;
            }
            $output[] = $line;
            $depth += self::braceDelta($line);
        }

        return implode('', $output);
    }

    private static function isManagedWordPressAdminRewrite(string $line): bool
    {
        return preg_match(
            '/^\s*rewrite\s+\/wp-admin\$\s+\$scheme:\/\/\$host\$uri\/\s+permanent\s*;/i',
            self::stripComment($line)
        ) === 1;
    }

    private static function detectLineEnding(array $lines): string
    {
        foreach ($lines as $line) {
            if (strpos($line, "\r\n") !== false) {
                return "\r\n";
            }
            if (strpos($line, "\n") !== false) {
                return "\n";
            }
        }

        return "\n";
    }

    private static function buildSslServerBlock(
        string $body,
        bool $hasHttpsListener,
        string $certificatePath,
        string $privateKeyPath,
        string $domain
    ): string {
        $body = self::addWildcardServerName($body, $domain);
        $serverNameFound = false;
        $output = [];
        foreach (self::splitLines($body) as $line) {
            $directive = self::getLineDirective($line);
            if ($directive !== null && in_array($directive['name'], ['ssl_certificate', 'ssl_certificate_key'], true)) {
                continue;
            }
            if ($directive !== null && $directive['name'] === 'listen'
                && preg_match('/(?:^|[\s:])443(?:\s|$)/', $directive['value'])
                && !preg_match('/(?:^|\s)ssl(?:\s|$)/', $directive['value'])) {
                $line = preg_replace('/;\s*$/', ' ssl;', rtrim($line, "\r\n"))
                    . (substr($line, -2) === "\r\n" ? "\r\n" : (substr($line, -1) === "\n" ? "\n" : ''));
                $directive = self::getLineDirective($line);
            }
            if ($directive !== null && $directive['name'] === 'server_name') {
                $serverNameFound = true;
                $indent = preg_match('/^\s*/', $line, $indentMatch) ? $indentMatch[0] : '    ';
                if (!$hasHttpsListener) {
                    $output[] = $indent . "listen 443 ssl;\n";
                    $hasHttpsListener = true;
                }
                $output[] = $indent . 'ssl_certificate ' . $certificatePath . ";\n";
                $output[] = $indent . 'ssl_certificate_key ' . $privateKeyPath . ";\n";
            }
            $output[] = $line;
        }
        if (!$serverNameFound) {
            throw new RuntimeException('The matching aaPanel Nginx server block has no server_name directive.');
        }

        return implode('', $output);
    }

    private static function addWildcardServerName(string $body, string $domain): string
    {
        $lines = self::splitLines($body);
        $serverNameIndex = self::findTopLevelDirectiveIndex($lines, 'server_name');
        if ($serverNameIndex === null) {
            throw new RuntimeException('The matching aaPanel Nginx server block has no server_name directive.');
        }

        $serverNameDirective = self::getLineDirective($lines[$serverNameIndex]);
        if ($serverNameDirective === null) {
            throw new RuntimeException('Could not read the aaPanel vhost server_name directive.');
        }
        $wildcardHostname = '*.' . $domain;
        $serverNames = array_map(
            'strtolower',
            preg_split('/\s+/', trim($serverNameDirective['value'])) ?: []
        );
        if (in_array(strtolower($wildcardHostname), $serverNames, true)) {
            return $body;
        }

        $updatedLine = preg_replace_callback(
            '/^(\s*server_name\s+)([^;]*)(;.*)$/i',
            static function (array $matches) use ($wildcardHostname): string {
                return $matches[1] . rtrim($matches[2]) . ' ' . $wildcardHostname . $matches[3];
            },
            $lines[$serverNameIndex],
            1
        );
        if ($updatedLine === null) {
            throw new RuntimeException('Could not add the wildcard hostname to the aaPanel vhost.');
        }

        $lines[$serverNameIndex] = $updatedLine;
        return implode('', $lines);
    }

    private static function updateForceHttpsBlock(string $body, bool $enabled): string
    {
        $lines = self::splitLines($body);
        $output = [];
        $markerIndent = null;
        $newline = "\n";
        $lineCount = count($lines);
        for ($index = 0; $index < $lineCount; $index++) {
            if (trim($lines[$index]) !== self::FORCE_HTTPS_MARKER) {
                $output[] = $lines[$index];
                continue;
            }

            if ($index + 3 >= $lineCount
                || trim($lines[$index + 1]) !== 'if ($scheme = http) {'
                || trim($lines[$index + 2]) !== 'return 301 https://$host$request_uri;'
                || trim($lines[$index + 3]) !== '}') {
                throw new RuntimeException('The managed Force HTTPS block in the aaPanel vhost was modified; refusing to overwrite it.');
            }
            if ($markerIndent === null) {
                preg_match('/^[ \t]*/', $lines[$index], $indentMatch);
                $markerIndent = $indentMatch[0] ?? '';
                $newline = strpos($lines[$index], "\r\n") !== false ? "\r\n" : "\n";
            }
            $index += 3;
        }

        if (!$enabled) {
            return implode('', $output);
        }

        $serverNameIndex = self::findTopLevelDirectiveIndex($output, 'server_name');
        if ($serverNameIndex === null) {
            throw new RuntimeException('The HTTP server block for Force HTTPS has no server_name directive.');
        }
        if ($markerIndent === null) {
            preg_match('/^[ \t]*/', $output[$serverNameIndex], $indentMatch);
            $markerIndent = $indentMatch[0] ?? '';
            $newline = strpos($output[$serverNameIndex], "\r\n") !== false ? "\r\n" : "\n";
        }

        array_splice($output, $serverNameIndex, 0, [
            $markerIndent . self::FORCE_HTTPS_MARKER . $newline,
            $markerIndent . 'if ($scheme = http) {' . $newline,
            $markerIndent . '    return 301 https://$host$request_uri;' . $newline,
            $markerIndent . '}' . $newline,
        ]);

        return implode('', $output);
    }

    private static function findTopLevelDirectiveIndex(array $lines, string $name): ?int
    {
        $depth = 0;
        foreach ($lines as $index => $line) {
            if ($depth === 0) {
                $directive = self::getLineDirective($line);
                if ($directive !== null && $directive['name'] === $name) {
                    return $index;
                }
            }
            $depth += self::braceDelta($line);
        }

        return null;
    }

    private function validateCertificatePair(string $certificate, string $privateKey, string $domain): void
    {
        if (!function_exists('openssl_x509_read')
            || !function_exists('openssl_pkey_get_private')
            || !function_exists('openssl_x509_check_private_key')
            || !function_exists('openssl_x509_parse')) {
            throw new RuntimeException('The PHP OpenSSL extension is required to validate the Origin Certificate.');
        }

        $certificateData = openssl_x509_read($certificate);
        $keyData = openssl_pkey_get_private($privateKey);
        if ($certificateData === false || $keyData === false
            || !openssl_x509_check_private_key($certificateData, $keyData)) {
            throw new InvalidArgumentException('Cloudflare returned a certificate that does not match its private key.');
        }

        $parsedCertificate = openssl_x509_parse($certificateData);
        $subjectAlternativeNames = (string) ($parsedCertificate['extensions']['subjectAltName'] ?? '');
        preg_match_all('/DNS:([^,\s]+)/i', $subjectAlternativeNames, $matches);
        $coveredHostnames = array_map('strtolower', $matches[1] ?? []);
        if (!in_array($domain, $coveredHostnames, true)
            || !in_array('www.' . $domain, $coveredHostnames, true)
            || !in_array('*.' . $domain, $coveredHostnames, true)) {
            throw new InvalidArgumentException(
                'Cloudflare Origin Certificate does not cover the requested domain, www hostname and wildcard subdomains.'
            );
        }
    }

    private function writeRemoteFile(
        SFTP $sftp,
        SSH2 $ssh,
        string $path,
        string $contents,
        int $permissions,
        string $nonce,
        ?string $secureTemporaryDirectory = null
    ): void {
        $temporaryPath = $secureTemporaryDirectory === null
            ? $path . '.tmp-' . $nonce
            : rtrim($secureTemporaryDirectory, '/') . '/' . basename($path) . '.upload-' . $nonce;
        if (!$sftp->put($temporaryPath, $contents, SFTP::SOURCE_STRING)
            || !$sftp->chmod($permissions, $temporaryPath)) {
            if ($sftp->file_exists($temporaryPath)) {
                $sftp->delete($temporaryPath);
            }
            throw new RuntimeException('Could not upload an SSL file to the aaPanel VPS.');
        }

        $command = 'mv -f -- ' . self::quoteRemoteArgument($temporaryPath)
            . ' ' . self::quoteRemoteArgument($path);
        $output = $ssh->exec($command);
        if ($output === false || $ssh->getExitStatus() !== 0) {
            if ($sftp->file_exists($temporaryPath)) {
                $sftp->delete($temporaryPath);
            }
            throw new RuntimeException('Could not atomically update an SSL file on the aaPanel VPS.');
        }
    }

    private function validateAndReloadNginx(SSH2 $ssh): void
    {
        $command = 'if [ -x /www/server/nginx/sbin/nginx ]; then '
            . 'NGINX=/www/server/nginx/sbin/nginx; '
            . 'elif command -v nginx >/dev/null 2>&1; then NGINX=$(command -v nginx); '
            . 'else echo "Nginx executable was not found"; exit 127; fi; '
            . '"$NGINX" -t && "$NGINX" -s reload';
        $output = $ssh->exec($command);
        if ($output === false || $ssh->getExitStatus() !== 0) {
            $diagnostic = trim((string) $output . "\n" . (string) $ssh->getStdError());
            throw new RuntimeException($diagnostic !== ''
                ? substr($diagnostic, -1000)
                : 'Nginx configuration test or reload failed.');
        }
    }

    private function setAaPanelSsl(
        SFTP $sftp,
        SSH2 $ssh,
        array $profile,
        string $domain,
        string $certificatePath,
        string $privateKeyPath,
        string $secureTemporaryDirectory,
        string $nonce,
        string $certificate,
        string $privateKey
    ): void {
        $this->requestAaPanel(
            $sftp,
            $ssh,
            $profile,
            '/site?action=SetSSL',
            [
                ['name' => 'type', 'value' => '1'],
                ['name' => 'siteName', 'value' => $domain],
                ['name' => 'key', 'file' => $privateKeyPath],
                ['name' => 'csr', 'file' => $certificatePath],
            ],
            $secureTemporaryDirectory,
            'setssl-' . $nonce,
            [
                (string) $profile['api_key'],
                (string) $profile['api_secret'],
                $privateKey,
                $certificate,
            ],
            'aaPanel could not register the Origin Certificate.'
        );
    }

    private function syncAaPanelSslMetadata(
        SFTP $sftp,
        SSH2 $ssh,
        array $profile,
        string $domain,
        string $secureTemporaryDirectory,
        string $nonce,
        string $certificate,
        string $privateKey
    ): void {
        $this->requestAaPanel(
            $sftp,
            $ssh,
            $profile,
            '/site?action=GetSSL',
            [['name' => 'siteName', 'value' => $domain]],
            $secureTemporaryDirectory,
            'getssl-' . $nonce,
            [
                (string) $profile['api_key'],
                (string) $profile['api_secret'],
                $privateKey,
                $certificate,
            ],
            'aaPanel did not confirm the SSL certificate metadata.'
        );
    }

    private function requestAaPanel(
        SFTP $sftp,
        SSH2 $ssh,
        array $profile,
        string $endpoint,
        array $fields,
        string $secureTemporaryDirectory,
        string $requestName,
        array $secrets,
        string $fallbackMessage
    ): void {
        $apiKey = (string) $profile['api_key'];
        $apiSecret = (string) $profile['api_secret'];
        $timestamp = time();
        $requestToken = md5((string) $timestamp . md5($apiSecret));
        // SetSSL/GetSSL are legacy /site actions; the /v2 route returns "module not found".
        $requestUrl = AaPanelClient::buildLegacyRequestUrl((string) $profile['panel_url'], $endpoint);
        $urlParts = parse_url($requestUrl);
        if (!is_array($urlParts) || empty($urlParts['host'])) {
            throw new RuntimeException('The aaPanel API URL is invalid for SSH metadata synchronization.');
        }

        $scheme = (string) ($urlParts['scheme'] ?? 'http');
        $port = (int) ($urlParts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $useIpv6Loopback = filter_var((string) $profile['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $curlConfig = [
            'silent',
            'show-error',
            'request = "POST"',
            'connect-timeout = "10"',
            'max-time = "120"',
            'url = ' . self::quoteCurlConfigValue($requestUrl),
            'header = ' . self::quoteCurlConfigValue('x-http-token: ' . $apiKey),
            'header = "Content-Type: application/x-www-form-urlencoded"',
            'connect-to = ' . self::quoteCurlConfigValue(
                self::buildAaPanelConnectTo((string) $urlParts['host'], $port, $useIpv6Loopback)
            ),
        ];
        foreach (array_merge($fields, [
            ['name' => 'request_time', 'value' => (string) $timestamp],
            ['name' => 'request_token', 'value' => $requestToken],
        ]) as $field) {
            $value = isset($field['file'])
                ? $field['name'] . '@' . $field['file']
                : $field['name'] . '=' . $field['value'];
            $curlConfig[] = 'data-urlencode = ' . self::quoteCurlConfigValue($value);
        }

        $curlConfigPath = $secureTemporaryDirectory . '/aapanel-' . $requestName . '.curl';
        if (!$sftp->put($curlConfigPath, implode("\n", $curlConfig) . "\n", SFTP::SOURCE_STRING)
            || !$sftp->chmod(0600, $curlConfigPath)) {
            if ($sftp->file_exists($curlConfigPath)) {
                $sftp->delete($curlConfigPath);
            }
            throw new RuntimeException('Could not prepare a secure aaPanel metadata request.');
        }

        $responseBody = $ssh->exec(self::buildAaPanelCurlCommand($curlConfigPath, $scheme === 'https'));
        $exitStatus = $ssh->getExitStatus();
        $diagnostic = trim((string) $ssh->getStdError());
        if ($sftp->file_exists($curlConfigPath) && !$sftp->delete($curlConfigPath)) {
            throw new RuntimeException('Could not remove the temporary aaPanel API credentials from the VPS.');
        }
        if ($responseBody === false || $exitStatus !== 0) {
            $message = self::redactAaPanelMessage($diagnostic, array_merge(
                $secrets,
                [
                    (string) ($profile['password'] ?? ''),
                    (string) $profile['panel_url'],
                    $requestUrl,
                ]
            ));
            throw new RuntimeException($message !== ''
                ? 'aaPanel local API request over SSH failed: ' . substr($message, -500)
                : 'aaPanel local API request over SSH failed.');
        }

        try {
            $response = json_decode((string) $responseBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException($fallbackMessage . ' aaPanel returned invalid JSON.', 0, $exception);
        }
        if (!is_array($response)
            || !in_array($response['status'] ?? null, [true, 1, '1'], true)) {
            $message = '';
            if (is_array($response)) {
                foreach (['msg', 'message', 'error'] as $field) {
                    if (isset($response[$field])) {
                        $message = self::extractAaPanelMessage($response[$field]);
                        if ($message !== '') {
                            break;
                        }
                    }
                }
            }
            $message = self::redactAaPanelMessage($message, array_merge(
                $secrets,
                [
                    (string) ($profile['password'] ?? ''),
                    (string) $profile['panel_url'],
                    $requestUrl,
                ]
            ));
            throw new RuntimeException($fallbackMessage . ($message !== '' ? ' ' . substr($message, 0, 400) : ''));
        }
    }

    private static function buildAaPanelConnectTo(string $host, int $port, bool $useIpv6Loopback): string
    {
        $host = trim($host, '[]');
        if (strpos($host, ':') !== false) {
            $host = '[' . $host . ']';
        }
        $loopback = $useIpv6Loopback ? '[::1]' : '127.0.0.1';

        return $host . ':' . $port . ':' . $loopback . ':' . $port;
    }

    private static function buildAaPanelCurlCommand(string $curlConfigPath, bool $useHttps): string
    {
        // The request is pinned to loopback, so only the local panel's TLS certificate check is bypassed.
        return 'curl --disable'
            . ($useHttps ? ' --insecure' : '')
            . ' --config ' . self::quoteRemoteArgument($curlConfigPath);
    }

    private static function extractAaPanelMessage($value, int $depth = 0): string
    {
        if ($depth > 5) {
            return '';
        }
        if (is_string($value)) {
            return trim($value);
        }
        if (!is_array($value)) {
            return '';
        }

        $messages = [];
        foreach (['msg', 'message', 'error', 'detail', 'details', 'info', 'reason'] as $field) {
            if (!array_key_exists($field, $value)) {
                continue;
            }
            $message = self::extractAaPanelMessage($value[$field], $depth + 1);
            if ($message !== '') {
                $messages[] = $message;
            }
        }
        if ($messages === []) {
            foreach ($value as $item) {
                if (!is_string($item) && !is_array($item)) {
                    continue;
                }
                $message = self::extractAaPanelMessage($item, $depth + 1);
                if ($message !== '') {
                    $messages[] = $message;
                }
                if (count($messages) >= 6) {
                    break;
                }
            }
        }

        return implode('; ', array_values(array_unique($messages)));
    }

    private static function redactAaPanelMessage(string $message, array $secrets): string
    {
        $secrets = array_values(array_filter($secrets, static function ($secret): bool {
            return is_string($secret) && $secret !== '';
        }));

        return trim(str_replace($secrets, '[REDACTED]', $message));
    }

    private static function quoteCurlConfigValue(string $value): string
    {
        $value = str_replace(["\\", '"', "\r", "\n"], ["\\\\", '\\"', '', ''], $value);

        return '"' . $value . '"';
    }

    private function verifyDeployedCertificateFiles(
        SFTP $sftp,
        string $certificatePath,
        string $privateKeyPath,
        string $certificate,
        string $privateKey
    ): void {
        $installedCertificate = $sftp->get($certificatePath);
        $installedPrivateKey = $sftp->get($privateKeyPath);
        if (!is_string($installedCertificate)
            || !hash_equals(trim($certificate), trim($installedCertificate))
            || !is_string($installedPrivateKey)
            || !hash_equals(trim($privateKey), trim($installedPrivateKey))) {
            throw new RuntimeException('The SSH deployment did not persist the requested Origin Certificate and private key.');
        }
        if (!$sftp->chmod(0644, $certificatePath) || !$sftp->chmod(0600, $privateKeyPath)) {
            throw new RuntimeException('Could not set secure permissions on the deployed certificate files.');
        }
    }

    private function rollback(
        SFTP $sftp,
        SSH2 $ssh,
        string $configPath,
        string $originalConfig,
        string $certificatePath,
        ?string $oldCertificate,
        string $privateKeyPath,
        ?string $oldPrivateKey,
        string $nonce,
        string $secureTemporaryDirectory,
        ?string $rewritePath,
        ?string $oldRewriteConfig
    ): array {
        $errors = [];
        $restoreOperations = [
            function () use ($sftp, $ssh, $configPath, $originalConfig, $nonce): void {
                $this->writeRemoteFile($sftp, $ssh, $configPath, $originalConfig, 0644, $nonce . 'r');
            },
            function () use ($sftp, $ssh, $rewritePath, $oldRewriteConfig, $nonce): void {
                if ($rewritePath !== null) {
                    $this->restoreFile($sftp, $ssh, $rewritePath, $oldRewriteConfig, 0644, $nonce . 'w');
                }
            },
            function () use ($sftp, $ssh, $certificatePath, $oldCertificate, $nonce): void {
                $this->restoreFile($sftp, $ssh, $certificatePath, $oldCertificate, 0644, $nonce . 'c');
            },
            function () use ($sftp, $ssh, $privateKeyPath, $oldPrivateKey, $nonce, $secureTemporaryDirectory): void {
                $this->restoreFile(
                    $sftp,
                    $ssh,
                    $privateKeyPath,
                    $oldPrivateKey,
                    0600,
                    $nonce . 'k',
                    $secureTemporaryDirectory
                );
            },
        ];
        foreach ($restoreOperations as $restoreOperation) {
            try {
                $restoreOperation();
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }
        try {
            $this->validateAndReloadNginx($ssh);
        } catch (Throwable $exception) {
            $errors[] = 'Could not reload the restored Nginx configuration: ' . $exception->getMessage();
        }

        return $errors;
    }

    private function restoreFile(
        SFTP $sftp,
        SSH2 $ssh,
        string $path,
        ?string $contents,
        int $permissions,
        string $nonce,
        ?string $secureTemporaryDirectory = null
    ): void {
        if ($contents === null) {
            if ($sftp->file_exists($path) && !$sftp->delete($path)) {
                throw new RuntimeException('Could not remove a partially installed SSL file during rollback.');
            }
            return;
        }

        $this->writeRemoteFile($sftp, $ssh, $path, $contents, $permissions, $nonce, $secureTemporaryDirectory);
    }

    private function removePrivateTemporaryDirectory(SFTP $sftp, string $directory, string $nonce): bool
    {
        $temporaryPaths = [
            $directory . '/fullchain.pem.upload-' . $nonce . 'c',
            $directory . '/privkey.pem.upload-' . $nonce . 'k',
            $directory . '/fullchain.pem.upload-' . $nonce . 'f',
            $directory . '/privkey.pem.upload-' . $nonce . 'g',
            $directory . '/aapanel-setssl-' . $nonce . '.curl',
            $directory . '/aapanel-getssl-' . $nonce . '.curl',
        ];
        foreach ($temporaryPaths as $temporaryPath) {
            if ($sftp->file_exists($temporaryPath) && !$sftp->delete($temporaryPath)) {
                return false;
            }
        }

        return !$sftp->is_dir($directory) || $sftp->rmdir($directory);
    }

    private static function findServerBlocks(string $config): array
    {
        $blocks = [];
        $stack = [];
        $quote = null;
        $escaped = false;
        $comment = false;
        $length = strlen($config);

        for ($index = 0; $index < $length; $index++) {
            $character = $config[$index];
            if ($comment) {
                if ($character === "\n") {
                    $comment = false;
                }
                continue;
            }
            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($character === '#') {
                $comment = true;
            } elseif ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif ($character === '{') {
                $prefix = substr($config, max(0, $index - 128), min(128, $index));
                $isServerBlock = preg_match('/\bserver\s*$/i', $prefix) === 1;
                $stack[] = ['open' => $index, 'server' => $isServerBlock];
            } elseif ($character === '}') {
                if ($stack === []) {
                    throw new RuntimeException('The aaPanel Nginx vhost contains unbalanced braces.');
                }
                $opened = array_pop($stack);
                if ($opened['server']) {
                    $blocks[] = ['open' => $opened['open'], 'close' => $index];
                }
            }
        }
        if ($stack !== [] || $quote !== null) {
            throw new RuntimeException('The aaPanel Nginx vhost configuration is incomplete.');
        }

        return $blocks;
    }

    private static function getTopLevelDirectives(string $body): array
    {
        $directives = [];
        $depth = 0;
        foreach (self::splitLines($body) as $line) {
            if ($depth === 0) {
                $directive = self::getLineDirective($line);
                if ($directive !== null) {
                    $directives[] = $directive;
                }
            }
            $depth += self::braceDelta($line);
        }

        return $directives;
    }

    private static function getLineDirective(string $line): ?array
    {
        $line = self::stripComment($line);
        if (preg_match('/^\s*(listen|server_name|ssl_certificate_key|ssl_certificate|try_files|rewrite|include)\s+([^;]+);/i', $line, $matches)) {
            return [
                'name' => strtolower($matches[1]),
                'value' => trim($matches[2]),
            ];
        }

        return null;
    }

    private static function braceDelta(string $line): int
    {
        $delta = 0;
        $quote = null;
        $escaped = false;
        $length = strlen($line);
        for ($index = 0; $index < $length; $index++) {
            $character = $line[$index];
            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($character === '#') {
                break;
            }
            if ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif ($character === '{') {
                $delta++;
            } elseif ($character === '}') {
                $delta--;
            }
        }

        return $delta;
    }

    private static function stripComment(string $line): string
    {
        $quote = null;
        $escaped = false;
        $length = strlen($line);
        for ($index = 0; $index < $length; $index++) {
            $character = $line[$index];
            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }
            } elseif ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif ($character === '#') {
                return substr($line, 0, $index);
            }
        }

        return $line;
    }

    private static function splitLines(string $text): array
    {
        if ($text === '') {
            return [];
        }

        return preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function quoteRemoteArgument(string $argument): string
    {
        return "'" . str_replace("'", "'\\''", $argument) . "'";
    }
}
