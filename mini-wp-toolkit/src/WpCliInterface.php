<?php
declare(strict_types=1);

interface WpCliInterface
{
    public function download(string $sitePath): string;

    public function createConfig(
        string $sitePath,
        string $databaseName,
        string $databaseUser,
        string $databasePassword,
        string $databaseHost = 'localhost'
    ): string;

    public function install(
        string $sitePath,
        string $url,
        string $title,
        string $adminUser,
        string $adminPassword,
        string $adminEmail
    ): string;

    public function runCommand(string $sitePath, array $arguments): string;
}
