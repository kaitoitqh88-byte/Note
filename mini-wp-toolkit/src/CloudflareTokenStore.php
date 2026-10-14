<?php
declare(strict_types=1);

final class CloudflareTokenStore
{
    private string $filePath;
    private string $documentRoot;

    public function __construct(?string $filePath = null, ?string $documentRoot = null)
    {
        $documentRoot = $documentRoot ?? (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
        $resolvedDocumentRoot = realpath($documentRoot);
        if ($resolvedDocumentRoot === false || !is_dir($resolvedDocumentRoot)) {
            throw new RuntimeException('Could not determine the website document root for secure token storage.');
        }
        $this->documentRoot = rtrim($resolvedDocumentRoot, DIRECTORY_SEPARATOR);

        if ($filePath === null || trim($filePath) === '') {
            $storageDirectory = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '.mini-wp-toolkit';
            $filePath = $storageDirectory . DIRECTORY_SEPARATOR . 'cloudflare-token.json';
        } elseif (!$this->isAbsolutePath($filePath)) {
            throw new RuntimeException('MINI_WP_CLOUDFLARE_TOKEN_FILE must be an absolute path outside the website document root.');
        }

        $this->filePath = $filePath;
        $this->assertOutsideDocumentRoot(dirname($this->filePath));
    }

    public function hasToken(): bool
    {
        return is_file($this->filePath) && is_readable($this->filePath);
    }

    public function getToken(): ?string
    {
        if (!$this->hasToken()) {
            return null;
        }

        $contents = file_get_contents($this->filePath);
        if ($contents === false) {
            throw new RuntimeException('Could not read the saved Cloudflare API Token.');
        }
        $data = json_decode($contents, true);
        $token = is_array($data) ? ($data['token'] ?? null) : null;
        if (!is_string($token) || trim($token) === '') {
            throw new RuntimeException('The saved Cloudflare API Token file is invalid.');
        }

        return trim($token);
    }

    public function saveToken(string $token): void
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 8192) {
            throw new InvalidArgumentException('Enter a valid Cloudflare API Token to save.');
        }

        $directory = dirname($this->filePath);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the private Cloudflare token storage directory.');
        }
        $this->assertOutsideDocumentRoot($directory);

        $json = json_encode(['token' => $token], JSON_THROW_ON_ERROR);
        if (file_put_contents($this->filePath, $json, LOCK_EX) === false) {
            throw new RuntimeException('Could not save the Cloudflare API Token on the server.');
        }
        if (!chmod($this->filePath, 0600)) {
            throw new RuntimeException('Could not restrict access to the saved Cloudflare API Token file.');
        }
    }

    private function assertOutsideDocumentRoot(string $path): void
    {
        $resolved = realpath($path);
        $candidate = rtrim($resolved !== false ? $resolved : $path, DIRECTORY_SEPARATOR);
        $root = $this->documentRoot;
        $prefix = $root . DIRECTORY_SEPARATOR;

        if (strcasecmp($candidate, $root) === 0 || strncasecmp($candidate, $prefix, strlen($prefix)) === 0) {
            throw new RuntimeException('Cloudflare token storage must be outside the website document root.');
        }
    }

    private function isAbsolutePath(string $path): bool
    {
        return substr($path, 0, strlen(DIRECTORY_SEPARATOR)) === DIRECTORY_SEPARATOR
            || preg_match('/^[a-z]:[\\\\\/]/i', $path) === 1
            || substr($path, 0, 2) === '\\\\';
    }
}
