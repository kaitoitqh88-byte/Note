<?php

declare(strict_types=1);

/**
 * Đọc cấu hình theo thứ tự: biến môi trường thật (getenv, SetEnv của Apache) rồi đến file .env ở thư mục gốc dự án.
 * File .env đã có trong .gitignore và bị chặn tải qua web bằng .htaccess.
 */
function toolEnv(string $name, string $default = ''): string
{
    $value = getenv($name);
    if (is_string($value) && $value !== '') {
        return $value;
    }
    foreach ([$_SERVER[$name] ?? null, $_ENV[$name] ?? null] as $candidate) {
        if (is_string($candidate) && $candidate !== '') {
            return $candidate;
        }
    }

    $values = toolEnvFile(dirname(__DIR__) . '/.env');

    return $values[$name] ?? $default;
}

/** @return array<string,string> */
function toolEnvFile(string $file): array
{
    static $cache = [];
    if (isset($cache[$file])) {
        return $cache[$file];
    }
    $values = [];
    $lines = is_file($file) && is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES) : false;
    foreach ($lines ?: [] as $index => $line) {
        if ($index === 0) {
            $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line;
        }
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $m) !== 1) {
            continue;
        }
        $raw = $m[2];
        if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $raw, $q) === 1) {
            $value = stripcslashes($q[1]);
        } elseif (preg_match("/^'([^']*)'/", $raw, $q) === 1) {
            $value = $q[1];
        } else {
            $value = trim((string) preg_replace('/\s+#.*$/', '', $raw));
        }
        $values[$m[1]] = $value;
    }

    return $cache[$file] = $values;
}
