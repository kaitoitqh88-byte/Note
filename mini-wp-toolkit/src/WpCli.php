<?php
declare(strict_types=1);

final class WpCli implements WpCliInterface
{
    private string $binary;
    private int $timeout;

    public function __construct(string $binary = 'wp', int $timeout = 300)
    {
        if ($binary === '') {
            throw new InvalidArgumentException('WP_CLI_BINARY must not be empty.');
        }

        $this->binary = $binary;
        $this->timeout = max(10, $timeout);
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
        $realPath = realpath($sitePath);
        if ($realPath === false || !is_dir($realPath)) {
            throw new RuntimeException('The WordPress site directory does not exist.');
        }
        if ($arguments === []) {
            throw new InvalidArgumentException('A WP-CLI command is required.');
        }
        foreach ($arguments as $argument) {
            if (!is_string($argument) || strpos($argument, "\0") !== false) {
                throw new InvalidArgumentException('WP-CLI arguments must be strings without null bytes.');
            }
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            array_merge([$this->binary, '--no-color'], $arguments),
            $descriptors,
            $pipes,
            $realPath,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start WP-CLI.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $startedAt = time();

        do {
            $stdout .= stream_get_contents($pipes[1]);
            $stderr .= stream_get_contents($pipes[2]);
            $status = proc_get_status($process);

            if ($status['running'] && time() - $startedAt > $this->timeout) {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                throw new RuntimeException('WP-CLI command timed out.');
            }
            if ($status['running']) {
                usleep(100000);
            }
        } while ($status['running']);

        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = $status['exitcode'];
        $closedExitCode = proc_close($process);
        if ($exitCode === -1) {
            $exitCode = $closedExitCode;
        }

        if ($exitCode !== 0) {
            $errorOutput = trim($stderr !== '' ? $stderr : $stdout);
            if ($errorOutput === '') {
                $errorOutput = 'WP-CLI exited with code ' . $exitCode . '.';
            }
            throw new RuntimeException(substr($errorOutput, 0, 1000));
        }

        return trim($stdout);
    }
}
