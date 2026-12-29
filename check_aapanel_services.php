<?php

declare(strict_types=1);

use phpseclib3\Net\SSH2;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("This monitor can only be run from the command line.\n");
}

$autoloadFile = __DIR__ . '/vendor/autoload.php';
if (!is_file($autoloadFile)) {
    fwrite(STDERR, "Missing vendor/autoload.php. Run Composer install first.\n");
    exit(1);
}
require_once $autoloadFile;
require_once __DIR__ . '/SshAuthPause.php';

function loadServiceMonitorVpsList(string $file): array
{
    if (!is_file($file) || !is_readable($file)) {
        throw new RuntimeException('vps.json is missing or unreadable.');
    }

    $contents = file_get_contents($file);
    if (!is_string($contents)) {
        throw new RuntimeException('Could not read vps.json.');
    }

    if (strncmp($contents, "\xEF\xBB\xBF", 3) === 0) {
        $contents = substr($contents, 3);
    }

    try {
        $servers = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('vps.json contains invalid JSON.', 0, $exception);
    }

    if (!is_array($servers) || $servers === []) {
        throw new RuntimeException('vps.json must contain a non-empty VPS list.');
    }

    return $servers;
}

function getAaPanelServiceProbeCommand(): string
{
    $command = <<<'SH'
probe_service() {
    if command -v systemctl >/dev/null 2>&1; then
        known=0
        for service in "$@"; do
            state=$(systemctl is-active "$service" 2>/dev/null || true)
            case "$state" in
                active) printf 'active'; return ;;
                inactive|failed|activating|deactivating|reloading|maintenance) known=1 ;;
            esac
        done
        if [ "$known" -eq 1 ]; then
            printf 'inactive'
            return
        fi
    fi

    if command -v service >/dev/null 2>&1; then
        known=0
        for service_name in "$@"; do
            if [ -x "/etc/init.d/$service_name" ]; then
                if service "$service_name" status >/dev/null 2>&1; then
                    printf 'active'
                    return
                fi
                known=1
            fi
        done
        if [ "$known" -eq 1 ]; then printf 'inactive'; else printf 'unknown'; fi
        return
    fi

    printf 'unknown'
}

printf 'nginx=%s\n' "$(probe_service nginx)"
printf 'mysql=%s\n' "$(probe_service mysql mysqld mariadb)"
SH;

    return str_replace(["\r\n", "\r"], "\n", $command);
}

function parseAaPanelServiceProbe(string $output): array
{
    $statuses = ['nginx' => 'unknown', 'mysql' => 'unknown'];
    if (preg_match_all('/^(nginx|mysql)=(active|inactive|unknown)\r?$/m', $output, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            $statuses[$match[1]] = $match[2];
        }
    }

    return $statuses;
}

function isValidMonitorHost(string $host): bool
{
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return true;
    }

    return preg_match(
        '/^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?))*\.?$/D',
        $host
    ) === 1;
}

function checkAaPanelServices(array $vps): array
{
    $host = trim((string) ($vps['ip'] ?? ''));
    $name = trim((string) ($vps['name'] ?? '')) ?: $host;
    $username = trim((string) ($vps['username'] ?? ''));
    $password = (string) ($vps['password'] ?? '');
    $port = (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22);

    $result = [
        'name' => $name,
        'ip' => $host,
        'ssh_status' => 'offline',
        'nginx' => 'unknown',
        'mysql' => 'unknown',
        'error' => '',
    ];

    if (!isValidMonitorHost($host) || $username === '' || $password === '' || $port < 1 || $port > 65535) {
        $result['ssh_status'] = 'invalid_config';
        $result['error'] = 'Thiếu hoặc sai IP/hostname, username, password SSH hoặc port.';
        return $result;
    }

    try {
        $ssh = new SSH2($host, $port, 10);
        $ssh->setTimeout(10);

        // Đăng nhập qua bộ đánh dấu lỗi đăng nhập dùng chung: VPS đang bị đánh dấu thì không mở kết nối.
        if (!SshAuthPause::login($ssh, $username, $password, 'Service monitor')) {
            $result['ssh_status'] = SshAuthPause::lastBlocked() ? 'auth_paused' : 'auth_failed';
            $result['error'] = SshAuthPause::failureMessage('Đăng nhập SSH thất bại.');
            return $result;
        }

        $result['ssh_status'] = 'online';
        $output = $ssh->exec(getAaPanelServiceProbeCommand());
        if (!is_string($output)) {
            $result['error'] = 'Không nhận được kết quả kiểm tra service qua SSH.';
            return $result;
        }

        $statuses = parseAaPanelServiceProbe($output);
        $result['nginx'] = $statuses['nginx'];
        $result['mysql'] = $statuses['mysql'];

        if (strpos($output, 'nginx=') === false || strpos($output, 'mysql=') === false) {
            $result['error'] = 'Kết quả kiểm tra service từ VPS không hợp lệ.';
        }
    } catch (Throwable $exception) {
        $result['error'] = 'Lỗi SSH: ' . $exception->getMessage();
    }

    return $result;
}

function saveAaPanelServiceMonitorCache(string $file, array $data): void
{
    $encoded = json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if (!is_string($encoded)) {
        throw new RuntimeException('Could not encode service monitor results.');
    }

    if (PHP_OS_FAMILY === 'Windows') {
        if (file_put_contents($file, $encoded, LOCK_EX) === false) {
            throw new RuntimeException('Could not write the service monitor cache file.');
        }
        return;
    }

    $temporaryFile = tempnam(dirname($file), '.aapanel-service-monitor-');
    if ($temporaryFile === false) {
        throw new RuntimeException('Could not create a temporary monitor cache file.');
    }

    try {
        if (file_put_contents($temporaryFile, $encoded, LOCK_EX) === false) {
            throw new RuntimeException('Could not write service monitor results.');
        }
        if (!rename($temporaryFile, $file)) {
            throw new RuntimeException('Could not replace the service monitor cache file.');
        }
        if (!chmod($file, 0600)) {
            throw new RuntimeException('Could not restrict permissions on the service monitor cache file.');
        }
    } finally {
        if (is_file($temporaryFile)) {
            @unlink($temporaryFile);
        }
    }
}

// Cho phép nạp các hàm ở trên (để test) mà không chạy vòng kiểm tra bên dưới.
if (defined('AAPANEL_SERVICE_MONITOR_NO_RUN')) {
    return;
}

$lockFile = __DIR__ . '/aapanel_service_monitor.lock';
$lockHandle = fopen($lockFile, 'c');
if ($lockHandle === false) {
    fwrite(STDERR, "Could not open the service monitor lock file.\n");
    exit(1);
}

$exitCode = 0;
try {
    if (!flock($lockHandle, LOCK_EX)) {
        throw new RuntimeException('Could not acquire the service monitor lock.');
    }

    $vpsList = loadServiceMonitorVpsList(__DIR__ . '/vps.json');
    $servers = [];
    $failedChecks = 0;

    foreach ($vpsList as $index => $vps) {
        $key = (string) $index;
        if (!is_array($vps)) {
            $servers[$key] = [
                'name' => sprintf('VPS %d', (int) $index + 1),
                'ip' => '',
                'ssh_status' => 'invalid_config',
                'nginx' => 'unknown',
                'mysql' => 'unknown',
                'error' => 'Thông tin VPS không hợp lệ trong vps.json.',
            ];
        } else {
            $servers[$key] = checkAaPanelServices($vps);
        }

        $server = $servers[$key];
        if ($server['ssh_status'] !== 'online'
            || $server['nginx'] !== 'active'
            || $server['mysql'] !== 'active') {
            $failedChecks++;
        }

        printf(
            "[%s] %s (%s): SSH %s | nginx %s | mysql %s%s\n",
            date('Y-m-d H:i:s'),
            $server['name'],
            $server['ip'] !== '' ? $server['ip'] : 'no IP',
            $server['ssh_status'],
            $server['nginx'],
            $server['mysql'],
            $server['error'] !== '' ? ' | ' . $server['error'] : ''
        );
    }

    saveAaPanelServiceMonitorCache(__DIR__ . '/aapanel_service_status.json', [
        'checked_at' => time(),
        'servers' => $servers,
    ]);

    printf("Completed checks for %d VPS; %d need attention.\n", count($servers), $failedChecks);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    $exitCode = 1;
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}

exit($exitCode);
