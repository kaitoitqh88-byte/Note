<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

require_once __DIR__ . '/src/WpCliInterface.php';
require_once __DIR__ . '/src/AaPanelClient.php';
require_once __DIR__ . '/src/CloudflareSslClient.php';
require_once __DIR__ . '/src/OriginCertificateDomainList.php';
require_once __DIR__ . '/src/CloudflareTokenStore.php';
require_once __DIR__ . '/src/MiniWpRunLogger.php';
require_once __DIR__ . '/src/WpCli.php';
require_once __DIR__ . '/src/RemoteWpCli.php';
require_once __DIR__ . '/src/RemoteOriginCertificateInstaller.php';
require_once __DIR__ . '/src/SiteMigrator.php';
require_once __DIR__ . '/src/VpsProfileRepository.php';
require_once __DIR__ . '/src/WordPressInstaller.php';

function miniWpEnv(string $name, ?string $default = null): ?string
{
    $value = getenv($name);
    return $value === false ? $default : $value;
}

function miniWpEnvBool(string $name, bool $default): bool
{
    $value = getenv($name);
    if ($value === false || trim($value) === '') {
        return $default;
    }

    $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($parsed === null) {
        throw new InvalidArgumentException($name . ' must be set to true or false.');
    }

    return $parsed;
}

function miniWpPhpVersions(): array
{
    return [
        '74' => 'PHP 7.4',
        '80' => 'PHP 8.0',
        '81' => 'PHP 8.1',
        '82' => 'PHP 8.2',
        '83' => 'PHP 8.3',
        '84' => 'PHP 8.4',
        '85' => 'PHP 8.5',
    ];
}

function miniWpIsSecureRequest(): bool
{
    $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || in_array($remoteAddress, ['127.0.0.1', '::1'], true);
}

function miniWpBuildInstaller(string $vpsId, ?string $phpVersion = null): WordPressInstaller
{
    $profileRepository = new VpsProfileRepository();
    $profile = $profileRepository->getProfile($vpsId);
    $webRoot = miniWpEnv('AAPANEL_WEBROOT', '/www/wwwroot');
    $aaPanel = new AaPanelClient(
        $profile['panel_url'],
        $profile['api_key'],
        $profile['api_secret'],
        30,
        $profile['aapanel_ca_bundle'],
        $profile['aapanel_verify_tls'] ?? miniWpEnvBool('AAPANEL_VERIFY_TLS', true)
    );
    $wpCli = new RemoteWpCli(
        $profile['ip'],
        $profile['ssh_port'],
        $profile['username'],
        $profile['password'],
        miniWpEnv('WP_CLI_BINARY', 'wp') ?? 'wp',
        $webRoot ?? '/www/wwwroot'
    );

    return new WordPressInstaller(
        $aaPanel,
        $wpCli,
        $webRoot ?? '/www/wwwroot',
        $phpVersion ?? (miniWpEnv('AAPANEL_PHP_VERSION', '84') ?? '84')
    );
}

function miniWpEmit(array $event): void
{
    echo json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    if (ob_get_level() > 0) {
        ob_flush();
    }
    flush();
}
