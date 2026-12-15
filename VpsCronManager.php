<?php

declare(strict_types=1);

final class VpsCronManager
{
    public static function normalizeCrontab(string $crontab): string
    {
        return str_replace(["\r\n", "\r"], "\n", $crontab);
    }

    public static function getJobs(string $crontab): array
    {
        $jobs = [];
        $lines = explode("\n", self::normalizeCrontab($crontab));

        foreach ($lines as $index => $line) {
            if (self::isJobLine($line)) {
                $jobs[] = [
                    'line_number' => $index + 1,
                    'command' => trim($line),
                ];
            }
        }

        return $jobs;
    }

    public static function removeJobs(string $crontab, array $lineNumbers): string
    {
        $selectedLines = [];
        foreach ($lineNumbers as $lineNumber) {
            if (!is_int($lineNumber) || $lineNumber < 1) {
                throw new InvalidArgumentException('Cron line numbers must be positive integers.');
            }
            $selectedLines[$lineNumber] = true;
        }

        $lines = explode("\n", self::normalizeCrontab($crontab));
        $remainingLines = [];
        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;
            if (isset($selectedLines[$lineNumber]) && self::isJobLine($line)) {
                unset($selectedLines[$lineNumber]);
                continue;
            }
            $remainingLines[] = $line;
        }

        if ($selectedLines !== []) {
            throw new InvalidArgumentException('One or more selected cron jobs are no longer present.');
        }

        return implode("\n", $remainingLines);
    }

    private static function isJobLine(string $line): bool
    {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            return false;
        }

        if (preg_match('/^@[A-Za-z]+\s+\S/', $line) === 1) {
            return true;
        }

        return preg_match(
            '/^(?:[A-Za-z0-9*\/,\-]+\s+){5}\S/',
            $line
        ) === 1;
    }
}
