<?php
declare(strict_types=1);

final class MiniWpRunLogger
{
    private string $directory;
    private string $documentRoot;
    private string $runId;

    public function __construct(?string $directory = null, ?string $runId = null)
    {
        $documentRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if ($documentRoot === false || !is_dir($documentRoot)) {
            throw new RuntimeException('Could not determine the website document root for secure run logging.');
        }
        $this->documentRoot = rtrim($documentRoot, DIRECTORY_SEPARATOR);

        $directory = $directory ?? (dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '.mini-wp-toolkit'
            . DIRECTORY_SEPARATOR . 'logs');
        if (!$this->isAbsolutePath($directory)) {
            throw new RuntimeException('MINI_WP_LOG_DIR must be an absolute path outside the website document root.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the private installation log directory.');
        }
        $resolvedDirectory = realpath($directory);
        if ($resolvedDirectory === false || !is_dir($resolvedDirectory)) {
            throw new RuntimeException('Could not resolve the installation log directory.');
        }
        $this->assertOutsideDocumentRoot($resolvedDirectory);
        if (!chmod($resolvedDirectory, 0700)) {
            throw new RuntimeException('Could not restrict access to the installation log directory.');
        }

        $this->directory = $resolvedDirectory;
        $this->runId = $runId ?? bin2hex(random_bytes(16));
    }

    public function getRunId(): string
    {
        return $this->runId;
    }

    public function write(string $level, string $event, array $context = [], array $secrets = []): void
    {
        $record = [
            'timestamp' => gmdate('c'),
            'run_id' => $this->runId,
            'level' => $level,
            'event' => $event,
        ];
        foreach ($context as $key => $value) {
            if (is_string($value)) {
                $record[$key] = $this->redact($value, $secrets);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $record[$key] = $value;
            }
        }

        $filePath = $this->directory . DIRECTORY_SEPARATOR . 'install-' . gmdate('Y-m-d') . '.jsonl';
        if (is_link($filePath)) {
            throw new RuntimeException('The installation log file must not be a symbolic link.');
        }
        $handle = fopen($filePath, 'ab');
        if ($handle === false) {
            throw new RuntimeException('Could not open the installation log file.');
        }

        try {
            if (!chmod($filePath, 0600)) {
                throw new RuntimeException('Could not restrict access to the installation log file.');
            }
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Could not lock the installation log file.');
            }
            $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            $written = 0;
            $length = strlen($json);
            while ($written < $length) {
                $count = fwrite($handle, substr($json, $written));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('Could not write the installation log entry.');
                }
                $written += $count;
            }
            if (!fflush($handle)) {
                throw new RuntimeException('Could not flush the installation log entry.');
            }
            if (!chmod($filePath, 0600)) {
                throw new RuntimeException('Could not restrict access to the installation log file.');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function redact(string $value, array $secrets): string
    {
        $secrets = array_values(array_filter($secrets, static function ($secret): bool {
            return is_string($secret) && $secret !== '';
        }));
        if ($secrets !== []) {
            $value = str_replace($secrets, '[REDACTED]', $value);
        }

        $value = preg_replace(
            '/(--(?:dbpass|admin_password)=)(?:\'[^\']*\'|"[^"]*"|[^\s]+)/i',
            '$1[REDACTED]',
            $value
        ) ?? $value;
        $value = preg_replace(
            '/((?:authorization\s*:\s*bearer|x-http-token\s*:)\s*)[^\s,;]+/i',
            '$1[REDACTED]',
            $value
        ) ?? $value;

        return substr($value, 0, 2000);
    }

    private function assertOutsideDocumentRoot(string $path): void
    {
        $root = $this->documentRoot;
        $prefix = $root . DIRECTORY_SEPARATOR;
        if (strcasecmp($path, $root) === 0
            || strncasecmp($path, $prefix, strlen($prefix)) === 0) {
            throw new RuntimeException('Installation logs must be stored outside the website document root.');
        }
    }

    private function isAbsolutePath(string $path): bool
    {
        return substr($path, 0, strlen(DIRECTORY_SEPARATOR)) === DIRECTORY_SEPARATOR
            || preg_match('/^[a-z]:[\\\\\/]/i', $path) === 1
            || substr($path, 0, 2) === '\\\\';
    }
}
