<?php
declare(strict_types=1);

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

        if (!$this->ssh->login($username, $password)) {
            throw new RuntimeException('SSH authentication failed for the selected VPS profile.');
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

    public function runCommand(string $sitePath, array $arguments): string
    {
        if (strpos($sitePath, $this->webRoot . '/') !== 0
            || !preg_match('/^[a-z0-9.-]+$/', substr($sitePath, strlen($this->webRoot) + 1))) {
            throw new InvalidArgumentException('The remote WordPress path is invalid.');
        }
        if ($arguments === []) {
            throw new InvalidArgumentException('A WP-CLI command is required.');
        }
        foreach ($arguments as $argument) {
            if (!is_string($argument) || strpos($argument, "\0") !== false) {
                throw new InvalidArgumentException('WP-CLI arguments must be strings without null bytes.');
            }
        }

        $command = 'cd ' . escapeshellarg($sitePath)
            . ' && ' . escapeshellarg($this->binary)
            . ' --no-color';
        $command = 'test -d ' . escapeshellarg($sitePath)
            . ' && ' . $command;
        if ($this->username === 'root') {
            $command .= ' --allow-root';
        }
        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        $this->ssh->setTimeout($this->timeout);
        $output = $this->ssh->exec($command);
        $exitStatus = $this->ssh->getExitStatus();

        if ($output === false || ($exitStatus !== null && $exitStatus !== 0)) {
            $message = trim((string) $output);
            if ($message === '') {
                $message = 'Remote WP-CLI command failed with exit code ' . (string) $exitStatus . '.';
            }
            throw new RuntimeException(substr($message, -1000));
        }

        return trim((string) $output);
    }
}
