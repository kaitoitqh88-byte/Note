<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/SshAuthPause.php';

use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;

final class SiteMigrator
{
    public function migrate(
        array $sourceProfile,
        array $destinationProfile,
        string $sourceDomain,
        string $destinationDomain,
        string $phpVersion,
        bool $replaceExisting,
        string $webRoot,
        string $wpBinary
    ): array {
        $this->validateDomain($sourceDomain, 'Source');
        $this->validateDomain($destinationDomain, 'Destination');
        if (!preg_match('/^[0-9]{2,3}$/', $phpVersion)) {
            throw new InvalidArgumentException('Select a supported PHP version.');
        }

        $root = rtrim(trim($webRoot), '/');
        if ($root === '' || $root[0] !== '/' || strpos($root, '..') !== false) {
            throw new InvalidArgumentException('AAPANEL_WEBROOT must be a safe absolute Linux path.');
        }

        $source = $this->connect($sourceProfile);
        $destination = $this->connect($destinationProfile);
        $sourcePath = $root . '/' . $sourceDomain;
        $destinationPath = $root . '/' . $destinationDomain;
        $this->validateRemoteSitePath($sourcePath, $root);
        $this->validateRemoteSitePath($destinationPath, $root);

        $nonce = bin2hex(random_bytes(10));
        $remoteArchive = '/tmp/mini-wp-migrate-' . $nonce . '.tar.gz';
        $remoteSql = '/tmp/mini-wp-migrate-' . $nonce . '.sql';
        $localDirectory = sys_get_temp_dir() . '/mini-wp-migrate-' . $nonce;
        if (!mkdir($localDirectory, 0700, true) && !is_dir($localDirectory)) {
            throw new RuntimeException('Could not create a temporary migration directory.');
        }
        $localArchive = $localDirectory . '/site.tar.gz';
        $localSql = $localDirectory . '/database.sql';

        try {
            $this->runRemote(
                $source['ssh'],
                'test -d ' . $this->quote($sourcePath)
                    . ' && test -f ' . $this->quote($sourcePath . '/wp-includes/version.php')
            );

            $this->runRemote(
                $source['ssh'],
                'cd ' . $this->quote($sourcePath)
                    . ' && ' . $this->quote($wpBinary)
                    . ' --allow-root --no-color db export ' . $this->quote($remoteSql)
                    . ' --add-drop-table'
            );
            $this->runRemote(
                $source['ssh'],
                'test -f ' . $this->quote($remoteSql)
                    . ' && tar --exclude="./wp-config.php" --exclude="./wp-content/cache"'
                    . ' -czf ' . $this->quote($remoteArchive)
                    . ' -C ' . $this->quote($root) . ' ' . $this->quote($sourceDomain)
            );

            if (!$source['sftp']->get($remoteArchive, $localArchive)
                || !$source['sftp']->get($remoteSql, $localSql)
                || !is_file($localArchive) || !is_file($localSql)) {
                throw new RuntimeException('Could not download the WordPress files or database backup from the source VPS.');
            }
            @chmod($localArchive, 0600);
            @chmod($localSql, 0600);

            $destinationAaPanel = new AaPanelClient(
                (string) $destinationProfile['panel_url'],
                (string) $destinationProfile['api_key'],
                (string) $destinationProfile['api_secret'],
                30,
                (string) $destinationProfile['aapanel_ca_bundle'],
                $destinationProfile['aapanel_verify_tls'] ?? true
            );
            if ($replaceExisting) {
                $destinationDatabaseName = 'wp_' . substr(hash('sha256', $destinationDomain), 0, 13);
                $destinationAaPanel->removeExistingResources($destinationDomain, $destinationDatabaseName);
            } else {
                $existing = $destinationAaPanel->findExactWebsite($destinationDomain);
                if ($existing !== null) {
                    throw new RuntimeException(
                        'The destination domain already exists on aaPanel. Enable replacement to remove it before migration.'
                    );
                }
            }

            $destinationAaPanel->createWebsite($destinationDomain, $destinationPath, $phpVersion);
            $databasePassword = bin2hex(random_bytes(24));
            $databaseName = 'wp_' . substr(hash('sha256', $destinationDomain), 0, 13);
            $databaseUser = 'u_' . substr(hash('sha256', 'user:' . $destinationDomain), 0, 14);
            $destinationAaPanel->createDatabase(
                $databaseName,
                $databaseUser,
                $databasePassword,
                $destinationDomain
            );

            $destinationArchive = '/tmp/mini-wp-migrate-' . $nonce . '.tar.gz';
            $destinationSql = '/tmp/mini-wp-migrate-' . $nonce . '.sql';
            if (!$destination['sftp']->put($destinationArchive, $localArchive, SFTP::SOURCE_LOCAL_FILE)
                || !$destination['sftp']->put($destinationSql, $localSql, SFTP::SOURCE_LOCAL_FILE)
                || !$destination['sftp']->chmod(0600, $destinationArchive)
                || !$destination['sftp']->chmod(0600, $destinationSql)) {
                throw new RuntimeException('Could not upload the migration backup to the destination VPS.');
            }

            $this->runRemote(
                $destination['ssh'],
                'mkdir -p ' . $this->quote($destinationPath)
                    . ' && tar -xzf ' . $this->quote($destinationArchive)
                    . ' -C ' . $this->quote($destinationPath) . ' --strip-components=1'
            );
            $this->runRemote(
                $destination['ssh'],
                'cd ' . $this->quote($destinationPath)
                    . ' && ' . $this->quote($wpBinary)
                    . ' --allow-root --no-color config create'
                    . ' --dbname=' . $this->quote($databaseName)
                    . ' --dbuser=' . $this->quote($databaseUser)
                    . ' --dbpass=' . $this->quote($databasePassword)
                    . ' --dbhost=localhost --dbprefix=wp_ --dbcharset=utf8mb4 --skip-check'
            );
            $this->runRemote(
                $destination['ssh'],
                'cd ' . $this->quote($destinationPath)
                    . ' && ' . $this->quote($wpBinary)
                    . ' --allow-root --no-color db import ' . $this->quote($destinationSql)
            );
            if (strcasecmp($sourceDomain, $destinationDomain) !== 0) {
                $this->runRemote(
                    $destination['ssh'],
                    'cd ' . $this->quote($destinationPath)
                        . ' && ' . $this->quote($wpBinary)
                        . ' --allow-root --no-color search-replace'
                        . ' ' . $this->quote($sourceDomain)
                        . ' ' . $this->quote($destinationDomain)
                        . ' --all-tables --precise'
                );
            }
            $this->runRemote(
                $destination['ssh'],
                'cd ' . $this->quote($destinationPath)
                    . ' && ' . $this->quote($wpBinary)
                    . ' --allow-root --no-color option update home '
                    . $this->quote('https://' . $destinationDomain)
                    . ' && ' . $this->quote($wpBinary)
                    . ' --allow-root --no-color option update siteurl '
                    . $this->quote('https://' . $destinationDomain)
                    . ' && rm -f ' . $this->quote($destinationArchive)
                    . ' ' . $this->quote($destinationSql)
            );

            return [
                'source_domain' => $sourceDomain,
                'destination_domain' => $destinationDomain,
                'destination_path' => $destinationPath,
                'database_name' => $databaseName,
            ];
        } finally {
            $this->runQuiet($source['ssh'], 'rm -f ' . $this->quote($remoteArchive) . ' ' . $this->quote($remoteSql));
            @unlink($localArchive);
            @unlink($localSql);
            @rmdir($localDirectory);
        }
    }

    private function connect(array $profile): array
    {
        $host = (string) ($profile['ip'] ?? '');
        $username = (string) ($profile['username'] ?? 'root');
        $password = (string) ($profile['password'] ?? '');
        $port = (int) ($profile['ssh_port'] ?? 22);
        if (filter_var($host, FILTER_VALIDATE_IP) === false || $password === '') {
            throw new InvalidArgumentException('The selected VPS profile does not have valid SSH credentials.');
        }
        $ssh = new SSH2($host, $port, 15);
        $ssh->setTimeout(600);
        if (!\SshAuthPause::login($ssh, $username, $password, 'SiteMigrator')) {
            throw new RuntimeException(\SshAuthPause::failureMessage('SSH authentication failed for the selected VPS profile.'));
        }
        $sftp = new SFTP($host, $port, 15);
        $sftp->setTimeout(600);
        if (!\SshAuthPause::login($sftp, $username, $password, 'SiteMigrator')) {
            throw new RuntimeException(\SshAuthPause::failureMessage('SFTP authentication failed for the selected VPS profile.'));
        }
        return ['ssh' => $ssh, 'sftp' => $sftp];
    }

    private function runRemote(SSH2 $ssh, string $command): string
    {
        $output = $ssh->exec($command);
        $exitCode = $ssh->getExitStatus();
        if ($output === false || ($exitCode !== null && $exitCode !== 0)) {
            $detail = trim((string) $ssh->getStdError());
            if ($detail === '') {
                $detail = trim((string) $output);
            }
            throw new RuntimeException(
                'Remote migration command failed.'
                . ($detail !== '' ? ' ' . substr($detail, -1000) : '')
            );
        }
        return (string) $output;
    }

    private function runQuiet(SSH2 $ssh, string $command): void
    {
        try {
            $ssh->exec($command);
        } catch (Throwable $exception) {
        }
    }

    private function validateDomain(string $domain, string $label): void
    {
        if (strlen($domain) > 253
            || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/i', $domain)) {
            throw new InvalidArgumentException($label . ' domain is invalid.');
        }
    }

    private function validateRemoteSitePath(string $path, string $root): void
    {
        if (strpos($path, $root . '/') !== 0 || strpos($path, '..') !== false
            || strpos($path, '//') !== false || !preg_match('#^[a-zA-Z0-9._/-]+$#', $path)) {
            throw new InvalidArgumentException('The remote website path is invalid.');
        }
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
