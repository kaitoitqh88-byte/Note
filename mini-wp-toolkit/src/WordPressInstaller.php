<?php
declare(strict_types=1);

final class WordPressInstaller
{
    private AaPanelClient $aaPanel;
    private WpCliInterface $wpCli;
    private string $webRoot;
    private string $phpVersion;

    public function __construct(
        AaPanelClient $aaPanel,
        WpCliInterface $wpCli,
        string $webRoot,
        string $phpVersion
    ) {
        $root = rtrim(trim($webRoot), '/');
        if ($root === '' || $root[0] !== '/' || strpos($root, '..') !== false) {
            throw new InvalidArgumentException('AAPANEL_WEBROOT must be a safe absolute Linux path.');
        }
        if (!preg_match('/^[0-9]{2,3}$/', $phpVersion)) {
            throw new InvalidArgumentException('AAPANEL_PHP_VERSION must contain 2 or 3 digits.');
        }

        $this->aaPanel = $aaPanel;
        $this->wpCli = $wpCli;
        $this->webRoot = $root;
        $this->phpVersion = $phpVersion;
    }

    public function createWebsite(string $domain): void
    {
        $this->aaPanel->createWebsite($domain, $this->sitePath($domain), $this->phpVersion);
    }

    public function removeExistingDomain(string $domain): array
    {
        $databaseName = 'wp_' . substr(hash('sha256', $domain), 0, 13);

        return $this->aaPanel->removeExistingResources($domain, $databaseName);
    }

    public function createDatabase(string $domain, string $password): array
    {
        $suffix = substr(hash('sha256', $domain), 0, 13);
        $databaseName = 'wp_' . $suffix;
        $databaseUser = 'u_' . substr(hash('sha256', 'user:' . $domain), 0, 14);

        $this->aaPanel->createDatabase($databaseName, $databaseUser, $password, $domain);

        return [
            'name' => $databaseName,
            'user' => $databaseUser,
        ];
    }

    public function download(string $domain): void
    {
        $this->wpCli->download($this->sitePath($domain));
    }

    public function createConfig(string $domain, array $database, string $password): void
    {
        $this->wpCli->createConfig(
            $this->sitePath($domain),
            $database['name'],
            $database['user'],
            $password
        );
    }

    public function install(
        string $domain,
        string $adminUser,
        string $adminPassword,
        string $adminEmail
    ): void {
        $title = ucwords(str_replace(['.', '-'], ' ', explode('.', $domain)[0]));
        $this->wpCli->install(
            $this->sitePath($domain),
            'http://' . $domain,
            $title,
            $adminUser,
            $adminPassword,
            $adminEmail
        );
    }

    private function sitePath(string $domain): string
    {
        return $this->webRoot . DIRECTORY_SEPARATOR . $domain;
    }

}
