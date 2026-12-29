<?php
declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

require_once __DIR__ . '/vendor/autoload.php';

use phpseclib3\Net\SSH2;

final class Auto301WordPressController
{
    private array $vps;
    private string $apiKey;
    private string $apiSecret;
    private string $panelUrl;
    private ?SSH2 $ssh = null;
    private array $secrets = [];

    public function __construct(string $vpsId)
    {
        if (!ctype_digit($vpsId)) {
            throw new InvalidArgumentException('VPS profile is invalid.');
        }

        $rawProfiles = @file_get_contents(__DIR__ . '/vps.json');
        if ($rawProfiles === false) {
            throw new RuntimeException('Cannot read saved VPS profiles.');
        }
        if (strncmp($rawProfiles, "\xEF\xBB\xBF", 3) === 0) {
            $rawProfiles = substr($rawProfiles, 3);
        }
        $profiles = json_decode($rawProfiles, true);
        $this->vps = is_array($profiles) && isset($profiles[(int) $vpsId]) && is_array($profiles[(int) $vpsId])
            ? $profiles[(int) $vpsId]
            : [];

        $ip = trim((string) ($this->vps['ip'] ?? ''));
        $username = trim((string) ($this->vps['username'] ?? ''));
        $password = (string) ($this->vps['password'] ?? '');
        $this->apiKey = trim((string) (
            $this->vps['aapanel_keyapi']
            ?? $this->vps['api_key']
            ?? $this->vps['x_http_token']
            ?? $this->vps['api_token']
            ?? ''
        ));
        $this->apiSecret = trim((string) ($this->vps['aapanel_api_secret'] ?? $this->vps['api_secret'] ?? ''));
        if ($this->apiSecret === '') {
            $this->apiSecret = $this->apiKey;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP) === false || $username === '' || $password === '') {
            throw new RuntimeException('Selected VPS profile must have a valid IP, SSH username, and SSH password.');
        }
        if ($this->apiKey === '') {
            throw new RuntimeException('Selected VPS profile has no aaPanel API key.');
        }

        $configuredPanel = trim((string) (
            $this->vps['aapanel_api_url']
            ?? $this->vps['aapanel_url']
            ?? $this->vps['panel_url']
            ?? $this->vps['info']
            ?? ''
        ));
        if ($configuredPanel === '' || !preg_match('#^https?://#i', $configuredPanel)) {
            if (preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/i', $configuredPanel)) {
                $configuredPanel = 'http://' . $configuredPanel;
            } else {
                $configuredPanel = 'http://' . $ip . ':8888';
            }
        }
        $parts = parse_url($configuredPanel);
        if (!is_array($parts) || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            throw new RuntimeException('The aaPanel URL in the VPS profile is invalid.');
        }
        $this->panelUrl = rtrim($configuredPanel, '/');
    }

    public static function listVpsProfiles(): array
    {
        $rawProfiles = @file_get_contents(__DIR__ . '/vps.json');
        if ($rawProfiles === false) {
            return [];
        }
        if (strncmp($rawProfiles, "\xEF\xBB\xBF", 3) === 0) {
            $rawProfiles = substr($rawProfiles, 3);
        }
        $profiles = json_decode($rawProfiles, true);
        if (!is_array($profiles)) {
            return [];
        }

        $result = [];
        foreach ($profiles as $id => $profile) {
            if (!is_array($profile) || filter_var((string) ($profile['ip'] ?? ''), FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $label = trim((string) ($profile['name'] ?? $profile['info'] ?? ''));
            if (preg_match('#^https?://#i', $label)) {
                $label = '';
            }
            if ($label === '') {
                $label = 'VPS ' . $profile['ip'];
            } else {
                $label .= ' (' . $profile['ip'] . ')';
            }
            $result[] = ['id' => (string) $id, 'label' => $label];
        }

        return $result;
    }

    public static function cloudflareAccounts(string $token): array
    {
        $response = self::cloudflareRequest($token, 'GET', 'accounts?per_page=50');
        return array_values(array_map(static function (array $account): array {
            return [
                'id' => (string) ($account['id'] ?? ''),
                'name' => (string) ($account['name'] ?? 'Cloudflare account'),
            ];
        }, array_filter($response['result'] ?? [], static function ($account): bool {
            return is_array($account) && !empty($account['id']);
        })));
    }

    public function testConnections(string $token, string $accountId, string $webServer): array
    {
        if (!in_array($webServer, ['nginx', 'apache', 'openlitespeed'], true)) {
            throw new InvalidArgumentException('Select a supported web server.');
        }
        $accounts = self::cloudflareAccounts($token);
        if (!$this->hasAccount($accounts, $accountId)) {
            throw new RuntimeException('The selected Cloudflare account is not accessible with this token.');
        }

        $panel = $this->aaPanelRequest('/system?action=GetSystemTotal', []);
        if (!isset($panel['memTotal']) && !$this->aaPanelSucceeded($panel)) {
            throw new RuntimeException($this->aaPanelMessage($panel, 'aaPanel API connection test failed.'));
        }
        $this->connectSsh();
        $this->assertWebServerAvailable($webServer);

        return [
            'cloudflare' => 'Connected',
            'aapanel' => isset($panel['memTotal']) || !empty($panel['status']) ? 'Connected' : 'Responded',
            'ssh' => 'Connected',
            'web_server' => $webServer,
        ];
    }

    public function install(array $input, callable $emit): void
    {
        $domain = strtolower(trim((string) ($input['domain'] ?? '')));
        $accountId = trim((string) ($input['account_id'] ?? ''));
        $token = trim((string) ($input['cf_token'] ?? ''));
        $webServer = trim((string) ($input['web_server'] ?? ''));
        $sslMethod = trim((string) ($input['ssl_method'] ?? 'none'));
        $adminUser = trim((string) ($input['admin_user'] ?? 'wpadmin'));
        $adminEmail = trim((string) ($input['admin_email'] ?? ''));
        $adminPassword = (string) ($input['admin_password'] ?? '');
        $generatePassword = !empty($input['generate_password']);
        $configureSsl = !empty($input['configure_ssl']);

        if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/', $domain)) {
            throw new InvalidArgumentException('Enter a valid target domain.');
        }
        if ($token === '' || $accountId === '') {
            throw new InvalidArgumentException('Enter a Cloudflare API token and select an account.');
        }
        if (!in_array($webServer, ['nginx', 'apache', 'openlitespeed'], true)) {
            throw new InvalidArgumentException('Select a supported web server.');
        }
        if ($configureSsl && !in_array($sslMethod, ['letsencrypt', 'origin'], true)) {
            throw new InvalidArgumentException('Select a supported SSL certificate method.');
        }
        if ($configureSsl && $sslMethod === 'letsencrypt' && $webServer === 'openlitespeed') {
            throw new InvalidArgumentException('Automatic Let’s Encrypt setup is not enabled for OpenLiteSpeed in this version.');
        }
        if (!preg_match('/^[A-Za-z0-9_.@-]{1,60}$/', $adminUser)) {
            throw new InvalidArgumentException('Admin username may contain letters, numbers, dots, underscores, @, and hyphens.');
        }
        if (filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false || strlen($adminEmail) > 254) {
            throw new InvalidArgumentException('Enter a valid admin email.');
        }
        if ($generatePassword) {
            $adminPassword = bin2hex(random_bytes(10)) . 'aA!';
        } elseif (strlen($adminPassword) < 12 || strlen($adminPassword) > 128 || strpos($adminPassword, "\0") !== false) {
            throw new InvalidArgumentException('Admin password must be 12 to 128 characters.');
        }
        $this->secrets[] = $adminPassword;
        if ($configureSsl && $sslMethod === 'origin') {
            throw new InvalidArgumentException('Cloudflare Origin Certificate issuance is not enabled yet. Choose Let’s Encrypt for Nginx/Apache or turn SSL off.');
        }

        $totalSteps = $configureSsl ? 9 : 8;
        $completedSteps = 0;
        $advance = static function (string $message) use ($emit, $totalSteps, &$completedSteps): void {
            $completedSteps++;
            $emit('progress', $message, [
                'progress' => (int) floor(($completedSteps / $totalSteps) * 95),
            ]);
        };

        $advance('Cloudflare account and domain are being checked.');
        $accounts = self::cloudflareAccounts($token);
        if (!$this->hasAccount($accounts, $accountId)) {
            throw new RuntimeException('The selected Cloudflare account is not accessible with this token.');
        }
        $zone = $this->findZone($token, $accountId, $domain);
        if ($configureSsl && ($zone['status'] ?? '') !== 'active') {
            throw new RuntimeException('Activate the Cloudflare zone and point its nameservers before requesting Let’s Encrypt.');
        }

        $advance('Checking SSH, aaPanel API and selected web server.');
        $this->connectSsh();
        $this->assertWebServerAvailable($webServer);
        $this->aaPanelRequest('/system?action=GetSystemTotal', []);

        $path = '/www/wwwroot/' . $domain;
        $this->runRemote('test ! -e ' . escapeshellarg($path) . ' && test ! -L ' . escapeshellarg($path) . ' || { echo "Target website path already exists"; exit 17; }');

        $advance('Creating or updating Cloudflare A records.');
        $this->upsertARecord($token, $zone['id'], $domain, (string) $this->vps['ip']);
        $this->upsertARecord($token, $zone['id'], 'www.' . $domain, (string) $this->vps['ip']);

        $phpVersion = getenv('AAPANEL_PHP_VERSION') ?: '74';
        if (!preg_match('/^[0-9]{2,3}$/', $phpVersion)) {
            throw new RuntimeException('AAPANEL_PHP_VERSION must be a two- or three-digit version code.');
        }
        $databaseName = 'wp' . substr(hash('sha256', $domain), 0, 10);
        $databaseUser = 'u' . substr(hash('sha256', 'user:' . $domain), 0, 10);
        $databasePassword = bin2hex(random_bytes(16));
        $this->secrets[] = $databasePassword;

        $advance('Creating aaPanel virtual host.');
        $siteResponse = $this->aaPanelRequest('/site?action=AddSite', [
            'webname' => json_encode([
                'domain' => $domain,
                'domainlist' => ['www.' . $domain],
                'count' => 1,
            ], JSON_THROW_ON_ERROR),
            'path' => $path,
            'type_id' => '0',
            'version' => $phpVersion,
            'port' => '80',
            'ps' => 'Auto 301 WordPress - ' . $domain,
            'type' => 'PHP',
        ]);
        if (!$this->aaPanelSucceeded($siteResponse, ['siteStatus'])) {
            throw new RuntimeException($this->aaPanelMessage($siteResponse, 'aaPanel could not create the virtual host.'));
        }

        $advance('Creating MySQL database.');
        $databaseResponse = $this->aaPanelRequest('/database?action=AddDatabase', [
            'name' => $databaseName,
            'username' => $databaseUser,
            'password' => $databasePassword,
            'coding' => 'utf8mb4',
            'dataAccess' => '127.0.0.1',
            'ps' => $domain,
        ]);
        if (!$this->aaPanelSucceeded($databaseResponse)) {
            throw new RuntimeException($this->aaPanelMessage($databaseResponse, 'aaPanel could not create the database.'));
        }

        $advance('Downloading WordPress core via WP-CLI.');
        $allowRoot = trim((string) ($this->vps['username'] ?? '')) === 'root' ? ' --allow-root' : '';
        $this->runRemote('command -v wp >/dev/null 2>&1 || { echo "WP-CLI executable not found"; exit 127; }');
        $this->runRemote('test -d ' . escapeshellarg($path) . ' || { echo "aaPanel site directory not found"; exit 2; }');
        $this->runRemote('wp --path=' . escapeshellarg($path) . $allowRoot . ' core download --force');

        $advance('Creating wp-config.php.');
        $this->runRemote(
            'wp --path=' . escapeshellarg($path) . $allowRoot
            . ' config create --dbname=' . escapeshellarg($databaseName)
            . ' --dbuser=' . escapeshellarg($databaseUser)
            . ' --dbpass=' . escapeshellarg($databasePassword)
            . ' --dbhost=localhost --dbprefix=wp_ --dbcharset=utf8mb4 --skip-check'
        );

        $advance('Installing WordPress core.');
        $siteUrl = 'http://' . $domain;
        $siteTitle = ucwords(str_replace(['.', '-'], ' ', explode('.', $domain)[0]));
        $this->runRemote(
            'wp --path=' . escapeshellarg($path) . $allowRoot
            . ' core install --url=' . escapeshellarg($siteUrl)
            . ' --title=' . escapeshellarg($siteTitle)
            . ' --admin_user=' . escapeshellarg($adminUser)
            . ' --admin_password=' . escapeshellarg($adminPassword)
            . ' --admin_email=' . escapeshellarg($adminEmail)
            . ' --skip-email'
        );

        if ($configureSsl) {
            $advance('Requesting and configuring Let’s Encrypt SSL.');
            $plugin = $webServer === 'nginx' ? '--nginx' : '--apache';
            $this->runRemote(
                'command -v certbot >/dev/null 2>&1 || { echo "Certbot is not installed on this VPS"; exit 127; }'
            );
            $this->runRemote(
                'certbot ' . $plugin
                . ' -d ' . escapeshellarg($domain)
                . ' -d ' . escapeshellarg('www.' . $domain)
                . ' --non-interactive --agree-tos --redirect'
                . ' --email ' . escapeshellarg($adminEmail)
            );
            $siteUrl = 'https://' . $domain;
            $this->runRemote(
                'wp --path=' . escapeshellarg($path) . $allowRoot
                . ' option update home ' . escapeshellarg($siteUrl)
            );
            $this->runRemote(
                'wp --path=' . escapeshellarg($path) . $allowRoot
                . ' option update siteurl ' . escapeshellarg($siteUrl)
            );
        }

        $emit('completed', 'WordPress installation completed for ' . $domain . '.', [
            'progress' => 100,
            'domain' => $domain,
            'admin_url' => $siteUrl . '/wp-admin/',
            'admin_user' => $adminUser,
            'admin_password' => $generatePassword ? $adminPassword : null,
            'web_server' => $webServer,
            'ssl' => $configureSsl ? 'letsencrypt' : 'disabled',
        ]);
    }

    private function connectSsh(): void
    {
        $this->ssh = new SSH2((string) $this->vps['ip'], (int) ($this->vps['ssh_port'] ?? 22), 15);
        $this->ssh->setTimeout(1200);
        if (!\SshAuthPause::login($this->ssh, (string) $this->vps['username'], (string) $this->vps['password'], 'Auto301WordPressController')) {
            throw new RuntimeException(\SshAuthPause::failureMessage('SSH authentication failed for the selected VPS profile.'));
        }
    }

    private function assertWebServerAvailable(string $webServer): void
    {
        $tests = [
            'nginx' => [
                'installed' => '(command -v nginx >/dev/null 2>&1 || test -x /www/server/nginx/sbin/nginx)',
                'active' => '(pgrep -x nginx >/dev/null 2>&1 || systemctl is-active --quiet nginx)',
            ],
            'apache' => [
                'installed' => '(command -v apache2 >/dev/null 2>&1 || command -v httpd >/dev/null 2>&1 || test -x /www/server/apache/bin/httpd)',
                'active' => '(pgrep -x apache2 >/dev/null 2>&1 || pgrep -x httpd >/dev/null 2>&1 || systemctl is-active --quiet apache2 || systemctl is-active --quiet httpd)',
            ],
            'openlitespeed' => [
                'installed' => 'test -x /usr/local/lsws/bin/lshttpd',
                'active' => '(pgrep -f "^/usr/local/lsws/bin/lshttpd" >/dev/null 2>&1 || systemctl is-active --quiet lsws)',
            ],
        ][$webServer];
        $this->runRemote($tests['installed'] . ' || { echo ' . escapeshellarg(ucfirst($webServer) . ' is not installed') . '; exit 127; }');
        $this->runRemote($tests['active'] . ' || { echo ' . escapeshellarg(ucfirst($webServer) . ' is not active; verify aaPanel uses this web server') . '; exit 1; }');
    }

    private function runRemote(string $command): string
    {
        if (!$this->ssh instanceof SSH2) {
            $this->connectSsh();
        }
        $output = $this->ssh->exec($command);
        $exitStatus = $this->ssh->getExitStatus();
        if ($output === false || ($exitStatus !== null && $exitStatus !== 0)) {
            $message = trim((string) $output);
            if ($message === '') {
                $message = 'Remote command failed on the selected VPS.';
            }
            foreach ($this->secrets as $secret) {
                if ($secret !== '') {
                    $message = str_replace($secret, '[redacted]', $message);
                }
            }
            throw new RuntimeException(substr($message, -1000));
        }

        return (string) $output;
    }

    private function aaPanelRequest(string $endpoint, array $data): array
    {
        $timestamp = time();
        $data['request_time'] = $timestamp;
        $data['request_token'] = md5((string) $timestamp . md5($this->apiSecret));
        $handle = curl_init($this->panelUrl . $endpoint);
        if ($handle === false) {
            throw new RuntimeException('Could not initialize the aaPanel API request.');
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'x-http-token: ' . $this->apiKey,
                'Content-Type: application/x-www-form-urlencoded',
            ],
        ]);
        $body = curl_exec($handle);
        $curlError = curl_error($handle);
        $httpStatus = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if ($body === false) {
            throw new RuntimeException('aaPanel API connection failed: ' . $curlError);
        }
        if ($httpStatus < 200 || $httpStatus >= 300) {
            throw new RuntimeException('aaPanel API returned HTTP ' . $httpStatus . '.');
        }
        $response = json_decode($body, true);
        if (!is_array($response)) {
            throw new RuntimeException('aaPanel API returned invalid JSON.');
        }

        return $response;
    }

    private static function cloudflareRequest(string $token, string $method, string $path, ?array $payload = null): array
    {
        if ($token === '') {
            throw new InvalidArgumentException('Cloudflare API token is required.');
        }
        $handle = curl_init('https://api.cloudflare.com/client/v4/' . ltrim($path, '/'));
        if ($handle === false) {
            throw new RuntimeException('Could not initialize the Cloudflare API request.');
        }
        $headers = [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ];
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($payload !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        }
        $body = curl_exec($handle);
        $curlError = curl_error($handle);
        $httpStatus = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if ($body === false) {
            throw new RuntimeException('Cloudflare API connection failed: ' . $curlError);
        }
        $response = json_decode($body, true);
        if (!is_array($response)) {
            throw new RuntimeException('Cloudflare API returned invalid JSON.');
        }
        if ($httpStatus < 200 || $httpStatus >= 300 || empty($response['success'])) {
            $messages = [];
            foreach (($response['errors'] ?? []) as $error) {
                if (is_array($error) && isset($error['message'])) {
                    $messages[] = (string) $error['message'];
                }
            }
            throw new RuntimeException($messages ? substr(implode('; ', $messages), 0, 500) : 'Cloudflare API request failed.');
        }

        return $response;
    }

    private function findZone(string $token, string $accountId, string $domain): array
    {
        $query = http_build_query([
            'name' => $domain,
            'account.id' => $accountId,
            'per_page' => 50,
        ]);
        $response = self::cloudflareRequest($token, 'GET', 'zones?' . $query);
        foreach (($response['result'] ?? []) as $zone) {
            if (is_array($zone)
                && strtolower((string) ($zone['name'] ?? '')) === $domain
                && (string) ($zone['account']['id'] ?? '') === $accountId) {
                return $zone;
            }
        }

        throw new RuntimeException('The domain must already exist as a zone in the selected Cloudflare account.');
    }

    private function upsertARecord(string $token, string $zoneId, string $name, string $ip): void
    {
        $query = http_build_query(['name' => $name, 'per_page' => 100]);
        $response = self::cloudflareRequest($token, 'GET', 'zones/' . rawurlencode($zoneId) . '/dns_records?' . $query);
        $records = $response['result'] ?? [];
        $aRecords = array_values(array_filter($records, static function ($record): bool {
            return is_array($record) && ($record['type'] ?? '') === 'A';
        }));
        foreach ($records as $record) {
            if (is_array($record) && ($record['type'] ?? '') === 'CNAME') {
                throw new RuntimeException('A CNAME record already exists for ' . $name . '; resolve the DNS conflict first.');
            }
        }

        if ($aRecords === []) {
            self::cloudflareRequest($token, 'POST', 'zones/' . rawurlencode($zoneId) . '/dns_records', [
                'type' => 'A',
                'name' => $name,
                'content' => $ip,
                'ttl' => 1,
                'proxied' => true,
            ]);
            return;
        }

        foreach ($aRecords as $record) {
            self::cloudflareRequest(
                $token,
                'PUT',
                'zones/' . rawurlencode($zoneId) . '/dns_records/' . rawurlencode((string) $record['id']),
                [
                    'type' => 'A',
                    'name' => $name,
                    'content' => $ip,
                    'ttl' => 1,
                    'proxied' => true,
                ]
            );
        }
    }

    private function hasAccount(array $accounts, string $accountId): bool
    {
        foreach ($accounts as $account) {
            if (($account['id'] ?? '') === $accountId) {
                return true;
            }
        }

        return false;
    }

    private function aaPanelSucceeded(array $response, array $trueFields = []): bool
    {
        if (isset($response['status']) && in_array($response['status'], [true, 1], true)) {
            return true;
        }
        foreach ($trueFields as $field) {
            if (!empty($response[$field])) {
                return true;
            }
        }
        return isset($response['id']) && is_numeric($response['id']) && (int) $response['id'] > 0;
    }

    private function aaPanelMessage(array $response, string $fallback): string
    {
        $message = $response['msg'] ?? $response['message'] ?? null;
        return is_string($message) && $message !== '' ? substr($message, 0, 500) : $fallback;
    }
}
