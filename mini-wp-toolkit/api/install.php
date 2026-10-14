<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

function miniWpDisplayCommand(
    string $step,
    string $domain,
    ?array $database,
    array $vpsProfile,
    string $adminUser,
    string $adminEmail,
    string $phpVersion
): string {
    if ($step === 'cloudflare_dns') {
        return 'Cloudflare API: GET /zones?name=<zone> -> GET /zones/{zone_id}/dns_records?name='
            . $domain . ' -> POST/PUT /zones/{zone_id}/dns_records (A, proxied=true)';
    }
    $webRoot = rtrim(miniWpEnv('AAPANEL_WEBROOT', '/www/wwwroot') ?? '/www/wwwroot', '/');
    $sitePath = $webRoot . '/' . $domain;
    if ($step === 'replace_existing') {
        $databaseName = 'wp_' . substr(hash('sha256', $domain), 0, 13);
        $siteListUrl = AaPanelClient::buildRequestUrl($vpsProfile['panel_url'], '/site?action=get_site_list');
        $databaseListUrl = AaPanelClient::buildLegacyRequestUrl($vpsProfile['panel_url'], '/data?action=getData');
        $deleteDatabaseUrl = AaPanelClient::buildRequestUrl($vpsProfile['panel_url'], '/database?action=DeleteDatabase');
        $deleteSiteUrl = AaPanelClient::buildRequestUrl($vpsProfile['panel_url'], '/site?action=DeleteSite');
        return 'aaPanel API (destructive; exact matches only): POST ' . $siteListUrl
            . ' (search=' . $domain . ') -> POST ' . $databaseListUrl
            . ' (table=databases, search=' . $databaseName . ') -> POST ' . $deleteDatabaseUrl
            . ' (generated database id/name) -> POST ' . $deleteSiteUrl
            . ' (exact domain id/name, path=1; deletes document root)';
    }
    if ($step === 'create_site') {
        $url = AaPanelClient::buildRequestUrl($vpsProfile['panel_url'], '/site?action=AddSite');
        return 'aaPanel API: POST ' . $url . ' (domain=' . $domain
            . ', path=' . $sitePath . ', type=PHP, version=' . $phpVersion . ', port=80)';
    }
    if ($step === 'create_database') {
        $databaseName = 'wp_' . substr(hash('sha256', $domain), 0, 13);
        $databaseUser = 'u_' . substr(hash('sha256', 'user:' . $domain), 0, 14);
        $url = AaPanelClient::buildRequestUrl($vpsProfile['panel_url'], '/database?action=AddDatabase');
        return 'aaPanel API: POST ' . $url . ' (name=' . $databaseName
            . ', username=' . $databaseUser . ', password=[REDACTED], coding=utf8mb4, dataAccess=127.0.0.1)';
    }
    if (!in_array($step, ['download', 'create_config', 'install'], true)) {
        throw new InvalidArgumentException('Unknown installation step.');
    }

    $binary = miniWpEnv('WP_CLI_BINARY', 'wp') ?? 'wp';
    $arguments = [];
    if ($step === 'download') {
        $arguments = ['core', 'download'];
    } elseif ($step === 'create_config') {
        if ($database === null) {
            throw new LogicException('Database details are required to display the configuration command.');
        }
        $arguments = [
            'config',
            'create',
            '--dbname=' . $database['name'],
            '--dbuser=' . $database['user'],
            '--dbpass=[REDACTED]',
            '--dbhost=localhost',
            '--dbprefix=wp_',
            '--dbcharset=utf8mb4',
            '--skip-check',
        ];
    } else {
        $title = ucwords(str_replace(['.', '-'], ' ', explode('.', $domain)[0]));
        $arguments = [
            'core',
            'install',
            '--url=http://' . $domain,
            '--title=' . $title,
            '--admin_user=' . $adminUser,
            '--admin_password=[REDACTED]',
            '--admin_email=' . $adminEmail,
            '--skip-email',
        ];
    }

    $quote = static function (string $value): string {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    };
    $command = 'test -d ' . $quote($sitePath)
        . ' && cd ' . $quote($sitePath)
        . ' && ' . $quote($binary) . ' --no-color';
    if (($vpsProfile['username'] ?? '') === 'root') {
        $command .= ' --allow-root';
    }
    $command .= ' ' . implode(' ', array_map($quote, $arguments));

    return 'WP-CLI (SSH): ' . $command;
}

if (!miniWpIsSecureRequest()) {
    http_response_code(403);
    header('Content-Type: application/x-ndjson; charset=utf-8');
    miniWpEmit(['status' => 'error', 'step' => 'request', 'message' => 'HTTPS is required.']);
    exit;
}
session_start();
$sessionToken = $_SESSION['mini_wp_csrf'] ?? '';
if (!is_string($sessionToken) || $sessionToken === ''
    || !hash_equals($sessionToken, (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    http_response_code(403);
    header('Content-Type: application/x-ndjson; charset=utf-8');
    miniWpEmit(['status' => 'error', 'step' => 'request', 'message' => 'Session expired. Reload the page and try again.']);
    exit;
}

header('Content-Type: application/x-ndjson; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Accel-Buffering: no');

while (ob_get_level() > 0) {
    ob_end_flush();
}
ob_implicit_flush(true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    miniWpEmit(['status' => 'error', 'step' => 'request', 'message' => 'POST is required.']);
    exit;
}
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    http_response_code(415);
    miniWpEmit(['status' => 'error', 'step' => 'request', 'message' => 'Content-Type application/json is required.']);
    exit;
}

set_time_limit(0);
session_write_close();

$cloudflareSecrets = [];
$logger = null;
$runId = bin2hex(random_bytes(16));
$logSecrets = [];
try {
    $logger = new MiniWpRunLogger(miniWpEnv('MINI_WP_LOG_DIR'), $runId);
    $logger->write('info', 'run_started', ['message' => 'Installation request received.']);
    $requestBody = (string) file_get_contents('php://input');
    if (strlen($requestBody) > 16384) {
        throw new InvalidArgumentException('Request body is too large.');
    }
    $payload = json_decode($requestBody, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) {
        throw new InvalidArgumentException('Request body must be a JSON object.');
    }

    $rawDomains = $payload['domains'] ?? null;
    $vpsId = $payload['vps_id'] ?? null;
    $phpVersion = $payload['php_version'] ?? null;
    $adminUser = $payload['admin_user'] ?? null;
    $adminPassword = $payload['admin_password'] ?? null;
    $adminEmail = $payload['admin_email'] ?? null;
    $configureCloudflareValue = $payload['configure_cloudflare_dns'] ?? '';
    if (!in_array($configureCloudflareValue, ['', '1'], true)) {
        throw new InvalidArgumentException('Invalid Cloudflare DNS option.');
    }
    $configureCloudflareSsl = $configureCloudflareValue === '1';

    if (!is_string($rawDomains) || !is_string($vpsId) || !is_string($phpVersion) || !is_string($adminUser)
        || !is_string($adminPassword) || !is_string($adminEmail)) {
        throw new InvalidArgumentException('All form fields are required.');
    }
    if (!array_key_exists($phpVersion, miniWpPhpVersions())) {
        throw new InvalidArgumentException('Select a supported PHP version.');
    }

    $domains = array_values(array_unique(array_filter(array_map(
        static function (string $domain): string {
            return strtolower(trim($domain));
        },
        preg_split('/\R/', $rawDomains) ?: []
    ), static function (string $domain): bool {
        return $domain !== '';
    })));

    if ($domains === [] || count($domains) > 20) {
        throw new InvalidArgumentException('Enter between 1 and 20 domain names.');
    }
    foreach ($domains as $domain) {
        if (strlen($domain) > 253
            || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/', $domain)) {
            throw new InvalidArgumentException('Invalid domain name: ' . $domain);
        }
    }
    $vpsProfile = (new VpsProfileRepository())->getProfile($vpsId);
    $vpsProfile['aapanel_verify_tls'] = $vpsProfile['aapanel_verify_tls']
        ?? miniWpEnvBool('AAPANEL_VERIFY_TLS', true);
    $logSecrets = array_merge($cloudflareSecrets, [
        $adminPassword,
        $vpsProfile['password'],
        $vpsProfile['api_key'],
        $vpsProfile['api_secret'],
    ]);
    if (!preg_match('/^[A-Za-z0-9_.@-]{1,60}$/', $adminUser)) {
        throw new InvalidArgumentException('Admin username may contain letters, numbers, dots, underscores, @, and hyphens.');
    }
    if (strlen($adminPassword) < 12 || strlen($adminPassword) > 128 || strpos($adminPassword, "\0") !== false) {
        throw new InvalidArgumentException('WordPress admin password must be 12 to 128 characters.');
    }
    if (strlen($adminEmail) > 254 || filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException('Enter a valid admin email address.');
    }

    $cloudflare = null;
    $apiToken = '';
    $saveCloudflareToken = false;
    if ($configureCloudflareSsl) {
        $apiToken = $payload['cloudflare_api_token'] ?? '';
        if (!is_string($apiToken)) {
            throw new InvalidArgumentException('Cloudflare API Token must be a text value.');
        }
        $apiToken = trim($apiToken);
        $saveTokenValue = $payload['save_cloudflare_token'] ?? '';
        if (!in_array($saveTokenValue, ['', '1'], true)) {
            throw new InvalidArgumentException('Invalid Cloudflare token save option.');
        }
        $saveCloudflareToken = $saveTokenValue === '1';
        $tokenStore = new CloudflareTokenStore(miniWpEnv('MINI_WP_CLOUDFLARE_TOKEN_FILE'));
        if ($apiToken === '') {
            $apiToken = $tokenStore->getToken() ?? '';
        }
        $cloudflareSecrets = $apiToken === '' ? [] : [$apiToken];
        $logSecrets = array_merge($logSecrets, $cloudflareSecrets);
        $cloudflare = new CloudflareSslClient($apiToken);
    }

    $logger->write('info', 'request_validated', [
        'domains' => implode(', ', $domains),
        'domain_count' => count($domains),
        'vps_ip' => $vpsProfile['ip'],
        'php_version' => $phpVersion,
        'aapanel_tls_verification' => $vpsProfile['aapanel_verify_tls'],
    ], $logSecrets);
    if (!$vpsProfile['aapanel_verify_tls']) {
        $logger->write('warning', 'aapanel_tls_verification_disabled', [
            'vps_ip' => $vpsProfile['ip'],
            'message' => 'aaPanel TLS certificate and hostname verification are disabled for this VPS profile.',
        ], $logSecrets);
        miniWpEmit([
            'status' => 'warning',
            'message' => 'CẢNH BÁO: Xác minh chứng chỉ TLS aaPanel đang tắt cho VPS này.',
            'run_id' => $runId,
        ]);
    }

    $steps = [
        'cloudflare_dns' => 'Creating or updating proxied Cloudflare A record',
        'replace_existing' => 'Removing any existing matching aaPanel website and generated database',
        'create_site' => 'Creating aaPanel website',
        'create_database' => 'Creating MySQL database',
        'download' => 'Downloading WordPress',
        'create_config' => 'Creating wp-config.php',
        'install' => 'Installing WordPress',
    ];
    if (!$configureCloudflareSsl) {
        unset($steps['cloudflare_dns']);
    }
    $totalSteps = count($domains) * count($steps) + ($configureCloudflareSsl ? 1 : 0);
    $completedSteps = 0;

    miniWpEmit([
        'status' => 'started',
        'total' => count($domains),
        'progress' => 0,
        'message' => 'Installation started.',
        'run_id' => $runId,
    ]);

    if ($configureCloudflareSsl) {
        $cloudflareVerifyCommand = 'Cloudflare API: GET /user/tokens/verify';
        $cloudflareVerifyStartedAt = microtime(true);
        $logger->write('info', 'step_started', [
            'step' => 'cloudflare_token',
            'command' => $cloudflareVerifyCommand,
        ], $logSecrets);
        miniWpEmit([
            'status' => 'step_started',
            'step' => 'cloudflare_token',
            'message' => 'Verifying Cloudflare API Token.',
            'command' => $cloudflareVerifyCommand,
            'run_id' => $runId,
        ]);
        try {
            $cloudflare->verifyToken();
        } catch (Throwable $exception) {
            $message = str_replace($cloudflareSecrets, '[redacted]', $exception->getMessage());
            $logger->write('error', 'step_failed', [
                'step' => 'cloudflare_token',
                'command' => $cloudflareVerifyCommand,
                'message' => substr($message, 0, 1000),
                'duration_ms' => (int) round((microtime(true) - $cloudflareVerifyStartedAt) * 1000),
            ], $logSecrets);
            miniWpEmit([
                'status' => 'error',
                'step' => 'cloudflare_token',
                'message' => substr($message, 0, 1000),
                'command' => $cloudflareVerifyCommand,
                'progress' => 0,
                'run_id' => $runId,
            ]);
            exit;
        }
        if ($saveCloudflareToken) {
            $tokenStore->saveToken($apiToken);
        }
        $completedSteps++;
        $cloudflareVerifyDuration = (int) round((microtime(true) - $cloudflareVerifyStartedAt) * 1000);
        $logger->write('info', 'step_completed', [
            'step' => 'cloudflare_token',
            'command' => $cloudflareVerifyCommand,
            'duration_ms' => $cloudflareVerifyDuration,
        ], $logSecrets);
        miniWpEmit([
            'status' => 'progress',
            'step' => 'cloudflare_token',
            'message' => 'Cloudflare API Token verified and active.',
            'command' => $cloudflareVerifyCommand,
            'progress' => (int) floor(($completedSteps / $totalSteps) * 100),
            'run_id' => $runId,
        ]);
    }

    $installer = miniWpBuildInstaller($vpsId, $phpVersion);

    foreach ($domains as $index => $domain) {
        $database = null;
        $databasePassword = bin2hex(random_bytes(24));
        foreach ($steps as $step => $label) {
            $command = miniWpDisplayCommand(
                $step,
                $domain,
                $database,
                $vpsProfile,
                $adminUser,
                $adminEmail,
                $phpVersion
            );
            $stepStartedAt = microtime(true);
            $logger->write('info', 'step_started', [
                'domain' => $domain,
                'step' => $step,
                'command' => $command,
            ], $logSecrets);
            miniWpEmit([
                'status' => 'step_started',
                'domain' => $domain,
                'step' => $step,
                'site' => $index + 1,
                'total' => count($domains),
                'message' => $label . ' — running for ' . $domain . '.',
                'command' => $command,
                'run_id' => $runId,
            ]);
            try {
                $stepResult = null;
                switch ($step) {
                    case 'cloudflare_dns':
                        $zone = $cloudflare->findZoneForDomain($domain);
                        $zoneId = (string) ($zone['id'] ?? '');
                        if ($zoneId === '') {
                            throw new RuntimeException('Cloudflare returned a zone without an ID.');
                        }
                        $cloudflare->createOrUpdateARecord($zoneId, $domain, $vpsProfile['ip']);
                        break;
                    case 'replace_existing':
                        $removedResources = $installer->removeExistingDomain($domain);
                        $stepResult = $removedResources === []
                            ? 'No existing exact-match website or generated database was found.'
                            : 'Removed existing resources: ' . implode(', ', $removedResources) . '.';
                        break;
                    case 'create_site':
                        $installer->createWebsite($domain);
                        break;
                    case 'create_database':
                        $database = $installer->createDatabase($domain, $databasePassword);
                        break;
                    case 'download':
                        $installer->download($domain);
                        break;
                    case 'create_config':
                        $installer->createConfig($domain, $database, $databasePassword);
                        break;
                    case 'install':
                        $installer->install($domain, $adminUser, $adminPassword, $adminEmail);
                        break;
                }
            } catch (Throwable $exception) {
                $message = $exception->getMessage();
                $message = str_replace(
                    array_merge([$databasePassword, $adminPassword], $cloudflareSecrets),
                    '[redacted]',
                    $message
                );
                $stepDuration = (int) round((microtime(true) - $stepStartedAt) * 1000);
                $logger->write('error', 'step_failed', [
                    'domain' => $domain,
                    'step' => $step,
                    'command' => $command,
                    'message' => substr($message, 0, 1000),
                    'duration_ms' => $stepDuration,
                ], $logSecrets);
                miniWpEmit([
                    'status' => 'error',
                    'domain' => $domain,
                    'step' => $step,
                    'message' => substr($message, 0, 1000),
                    'command' => $command,
                    'progress' => (int) floor(($completedSteps / $totalSteps) * 100),
                    'run_id' => $runId,
                ]);
                exit;
            }

            $completedSteps++;
            $stepDuration = (int) round((microtime(true) - $stepStartedAt) * 1000);
            $logger->write('info', 'step_completed', [
                'domain' => $domain,
                'step' => $step,
                'command' => $command,
                'result' => $stepResult,
                'duration_ms' => $stepDuration,
            ], $logSecrets);
            miniWpEmit([
                'status' => 'progress',
                'domain' => $domain,
                'step' => $step,
                'site' => $index + 1,
                'total' => count($domains),
                'message' => ($stepResult ?? $label . ' completed') . ' (' . $domain . ').',
                'command' => $command,
                'progress' => (int) floor(($completedSteps / $totalSteps) * 100),
                'run_id' => $runId,
            ]);
        }
    }

    $logger->write('info', 'run_completed', [
        'domain_count' => count($domains),
        'message' => 'All WordPress sites were installed successfully.',
    ], $logSecrets);
    miniWpEmit([
        'status' => 'completed',
        'progress' => 100,
        'message' => 'All WordPress sites were installed successfully.',
        'run_id' => $runId,
    ]);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    if ($logger instanceof MiniWpRunLogger) {
        try {
            $logger->write('warning', 'request_rejected', ['message' => $exception->getMessage()], $logSecrets);
        } catch (Throwable $logException) {
            error_log('Mini WP installation logging failed: ' . $logException->getMessage());
        }
    }
    miniWpEmit([
        'status' => 'error',
        'step' => 'validation',
        'message' => $exception->getMessage(),
        'run_id' => $runId,
    ]);
} catch (JsonException $exception) {
    http_response_code(400);
    if ($logger instanceof MiniWpRunLogger) {
        try {
            $logger->write('warning', 'request_rejected', ['message' => 'Request body contains invalid JSON.']);
        } catch (Throwable $logException) {
            error_log('Mini WP installation logging failed: ' . $logException->getMessage());
        }
    }
    miniWpEmit([
        'status' => 'error',
        'step' => 'validation',
        'message' => 'Request body contains invalid JSON.',
        'run_id' => $runId,
    ]);
} catch (Throwable $exception) {
    $exceptionMessage = str_replace($cloudflareSecrets, '[redacted]', $exception->getMessage());
    error_log(substr($exceptionMessage, 0, 1000));
    if ($logger instanceof MiniWpRunLogger) {
        try {
            $logger->write('error', 'run_failed', ['message' => $exceptionMessage], $logSecrets);
        } catch (Throwable $logException) {
            error_log('Mini WP installation logging failed: ' . $logException->getMessage());
        }
    }
    $message = substr($exceptionMessage, 0, 500);
    miniWpEmit([
        'status' => 'error',
        'step' => 'setup',
        'message' => $message !== '' ? $message : 'Installation could not start. Check the PHP error log and server configuration.',
        'run_id' => $runId,
    ]);
}
