<?php

declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

use phpseclib3\Net\SSH2;

require_once __DIR__ . '/CpuDoctor.php';
require_once __DIR__ . '/CpuMonitor.php';
require_once __DIR__ . '/includes/tool_env.php';

$autoloadFile = __DIR__ . '/vendor/autoload.php';
$sshLibraryAvailable = is_file($autoloadFile);
if ($sshLibraryAvailable) {
    require_once $autoloadFile;
}

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off';
$remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$isLoopback = $remoteAddress === '::1'
    || $remoteAddress !== '' && filter_var($remoteAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        && strpos($remoteAddress, '127.') === 0;

// Session riêng: công cụ khác đang chạy lâu và giữ khóa session chung không làm trang này phải chờ.
session_name('CDSESSID');
session_set_cookie_params(['httponly' => true, 'secure' => $isHttps, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['cd_csrf'])) {
    $_SESSION['cd_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
$authenticated = !empty($_SESSION['cd_authenticated'])
    && (int) ($_SESSION['cd_authenticated_at'] ?? 0) > time() - 3600
    && $passwordConfigured && $secureConnection;
if (!$authenticated) {
    unset($_SESSION['cd_authenticated'], $_SESSION['cd_authenticated_at']);
}

function cdEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cdLoadVpsList(string $file): array
{
    if (!is_file($file) || !is_readable($file)) {
        throw new RuntimeException('Không tìm thấy hoặc không đọc được vps.json.');
    }
    $contents = (string) file_get_contents($file);
    if (strncmp($contents, "\xEF\xBB\xBF", 3) === 0) {
        $contents = substr($contents, 3);
    }
    $profiles = json_decode($contents, true);
    if (!is_array($profiles)) {
        throw new RuntimeException('vps.json không hợp lệ.');
    }

    return $profiles;
}

function cdConnect(array $vps): SSH2
{
    if (!class_exists(SSH2::class)) {
        throw new RuntimeException('Thiếu phpseclib. Hãy cài dependencies của Composer.');
    }
    $host = trim((string) ($vps['ip'] ?? ''));
    $username = trim((string) ($vps['username'] ?? ''));
    $password = (string) ($vps['password'] ?? '');
    $port = (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22);
    if (filter_var($host, FILTER_VALIDATE_IP) === false || $username === '' || $password === '' || $port < 1 || $port > 65535) {
        throw new RuntimeException('VPS thiếu IP, username, password SSH hợp lệ hoặc port hợp lệ.');
    }
    $ssh = new SSH2($host, $port, 10);
    $ssh->setTimeout(120);
    if (!\SshAuthPause::login($ssh, $username, $password, 'cpu_doctor')) {
        throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function cdRun(SSH2 $ssh, string $script): string
{
    $quoted = "'" . str_replace("'", "'\\''", base64_encode($script)) . "'";
    $output = $ssh->exec('printf %s ' . $quoted . ' | base64 -d | bash');
    if (!is_string($output)) {
        throw new RuntimeException('Không nhận được kết quả từ VPS.');
    }
    if ($ssh->isTimeout()) {
        throw new RuntimeException('VPS phản hồi quá lâu (timeout). Máy có thể đang quá tải.');
    }

    return $output;
}

function cdDiagnose(SSH2 $ssh, array $vps, int $window): array
{
    $data = CpuDoctor::parseDiagnose(cdRun($ssh, CpuDoctor::buildDiagnoseScript($window)));
    if (!$data['complete']) {
        throw new RuntimeException('Script chẩn đoán không chạy hết (VPS quá tải hoặc thiếu lệnh).');
    }
    $protected = array_merge(
        SiteAttackBlocker::extractRanges((string) ($vps['ip'] ?? '')),
        SiteAttackBlocker::extractRanges(toolEnv('SITE_BLOCKER_WHITELIST'))
    );

    return [$data, CpuDoctor::analyze($data, $protected), $protected];
}

$vpsList = [];
$message = '';
$error = '';
try {
    $vpsList = cdLoadVpsList(__DIR__ . '/vps.json');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
$action = (string) ($_POST['action'] ?? '');
$selectedVpsId = (string) ($_POST['vps_id'] ?? '');
$window = max(1, min(30, (int) ($_POST['window'] ?? CpuDoctor::DEFAULT_WINDOW_MINUTES)));
$validVps = $selectedVpsId !== '' && ctype_digit($selectedVpsId) && is_array($vpsList[(int) $selectedVpsId] ?? null);

// API JSON: chẩn đoán nhanh một VPS cho bảng tổng quan.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'overview_json') {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!hash_equals((string) $_SESSION['cd_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $respond(['error' => 'Phiên không hợp lệ. Hãy tải lại trang.']);
    }
    if (!$authenticated) {
        $respond(['error' => 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang.']);
    }
    if (!$validVps) {
        $respond(['error' => $error !== '' ? $error : 'VPS không hợp lệ.']);
    }
    session_write_close();
    try {
        set_time_limit(180);
        $vps = $vpsList[(int) $selectedVpsId];
        [$data, $analysis] = cdDiagnose(cdConnect($vps), $vps, $window);
        $top = $analysis['groups'][0] ?? null;
        $respond([
            'vps_id' => $selectedVpsId,
            'level' => $analysis['level'],
            'busy' => $analysis['busy'],
            'load' => $data['load'],
            'nproc' => $data['nproc'],
            'mem' => $data['mem'],
            'top' => $top ? $top['name'] . ' ' . $top['cpu'] . '%' : '',
            'requests' => $analysis['total_requests'],
            'suggested' => $analysis['suggested_count'],
            'causes' => array_values(array_map(static fn ($c) => ['title' => $c['title'], 'share' => $c['share'], 'estimated' => $c['estimated'], 'level' => $c['level']],
                array_slice($analysis['causes'], 0, 3))),
            // array_values: array_filter giữ khoá cũ, json_encode sẽ ra object thay vì mảng.
            'findings' => array_values(array_map(static fn ($f) => $f[1], array_filter($analysis['findings'], static fn ($f) => $f[0] !== 'info'))),
        ]);
    } catch (Throwable $exception) {
        $respond(['vps_id' => $selectedVpsId, 'error' => $exception->getMessage()]);
    }
}

// API JSON: xem thông tin (chỉ đọc) cho một khuyến nghị.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'inspect_json') {
    header('Content-Type: application/json; charset=utf-8');
    $payload = ['error' => 'Phiên không hợp lệ hoặc đã hết hạn. Hãy tải lại trang.'];
    if ($authenticated && hash_equals((string) $_SESSION['cd_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        session_write_close();
        try {
            if (!$validVps) {
                throw new RuntimeException('VPS không hợp lệ.');
            }
            set_time_limit(180);
            $script = CpuDoctorActions::buildInspectScript((string) ($_POST['topic'] ?? ''), (string) ($_POST['arg'] ?? ''));
            $payload = ['text' => mb_strcut(cdRun(cdConnect($vpsList[(int) $selectedVpsId]), $script), 0, 60000, 'UTF-8')];
        } catch (Throwable $exception) {
            $payload = ['error' => $exception->getMessage()];
        }
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// API JSON: hẹn giờ JavaScript gọi 5 phút/lần để chạy theo dõi CPU ở nền (cpu_monitor_run.php).
// Không chạy trùng: bỏ qua khi lần trước còn chạy (run.lock) hoặc mới bắt đầu chưa đủ 5 phút (nhiều tab, Task Scheduler).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'monitor_tick') {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!hash_equals((string) $_SESSION['cd_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $respond(['state' => 'error', 'error' => 'Phiên không hợp lệ. Hãy tải lại trang.']);
    }
    if (!$authenticated) {
        $respond(['state' => 'error', 'error' => 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang.']);
    }
    session_write_close();
    $cmDir = CpuMonitor::storageDir();
    $interval = CpuMonitor::INTERVAL_MINUTES * 60;
    $now = time();
    try {
        CpuMonitor::ensureStorage($cmDir);
        $cmConfig = CpuMonitor::loadConfig($cmDir);
        $cmRun = CpuMonitor::readJson($cmDir . '/run.json');
        $start = (int) ($cmRun['start'] ?? 0);
        $state = 'waiting';
        $launchError = '';
        if (!$cmConfig['enabled']) {
            $state = 'disabled';
        } elseif (CpuMonitor::isRunning($cmDir)) {
            $state = 'running';
        } elseif (!empty($_POST['force']) || $now - $start >= $interval - 20) {
            $launchError = CpuMonitor::launchBackground(CpuMonitor::phpCli(toolEnv('CPU_MONITOR_PHP')), __DIR__ . DIRECTORY_SEPARATOR . 'cpu_monitor_run.php');
            $state = $launchError === '' ? 'started' : 'error';
            $start = $launchError === '' ? $now : $start;
        }
        $respond([
            'state' => $state, 'error' => $launchError, 'now' => $now, 'start' => $start,
            'end' => (int) ($cmRun['end'] ?? 0), 'message' => (string) ($cmRun['message'] ?? ''),
            'next' => max($now, $start + $interval) - $now,
        ]);
    } catch (Throwable $exception) {
        $respond(['state' => 'error', 'error' => $exception->getMessage(), 'next' => $interval]);
    }
}

$data = null;
$analysis = null;
$protected = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$passwordConfigured) {
        $error = 'Công cụ chưa bật. Hãy cấu hình VPS_DNS_TOOL_PASSWORD dài ít nhất 16 ký tự trong .env.';
    } elseif (!$secureConnection) {
        $error = 'Hãy truy cập bằng HTTPS trước khi đăng nhập.';
    } elseif (!hash_equals((string) $_SESSION['cd_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        $lockoutUntil = (int) ($_SESSION['cd_lockout_until'] ?? 0);
        if ($lockoutUntil > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $attempts = (int) ($_SESSION['cd_failed_attempts'] ?? 0) + 1;
            $_SESSION['cd_failed_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['cd_lockout_until'] = time() + 900;
                unset($_SESSION['cd_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            } else {
                $error = 'Mật khẩu không đúng.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['cd_authenticated'] = true;
            $_SESSION['cd_authenticated_at'] = time();
            $_SESSION['cd_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['cd_failed_attempts'], $_SESSION['cd_lockout_until']);
            $authenticated = true;
            $message = 'Đăng nhập thành công.';
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['cd_authenticated'], $_SESSION['cd_authenticated_at']);
        $_SESSION['cd_csrf'] = bin2hex(random_bytes(32));
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    } elseif (!$authenticated) {
        $error = 'Vui lòng đăng nhập.';
    } elseif ($action === 'monitor_config') {
        try {
            $ips = ($_POST['monitor_scope'] ?? 'all') === 'selected'
                ? preg_split('/[\s,]+/', (string) ($_POST['monitor_vps'] ?? ''), -1, PREG_SPLIT_NO_EMPTY)
                : [];
            if (($_POST['monitor_scope'] ?? 'all') === 'selected' && $ips === []) {
                throw new RuntimeException('Chưa tick VPS nào ở danh sách phía trên.');
            }
            $config = CpuMonitor::normalizeConfig([
                'enabled' => !empty($_POST['monitor_enabled']),
                'vps' => $ips,
                'high' => $_POST['monitor_high'] ?? 85,
                'window' => $_POST['monitor_window'] ?? 12,
                'min_high' => $_POST['monitor_min_high'] ?? 6,
                'sustained' => $_POST['monitor_sustained'] ?? 3,
                'cooldown' => $_POST['monitor_cooldown'] ?? 60,
                'telegram' => !empty($_POST['monitor_telegram']),
                'diagnose_on_alert' => !empty($_POST['monitor_diagnose']),
                'alert_offline' => !empty($_POST['monitor_offline']),
                'concurrency' => $_POST['monitor_concurrency'] ?? 8,
            ]);
            CpuMonitor::ensureStorage(CpuMonitor::storageDir());
            CpuMonitor::writeJson(CpuMonitor::storageDir() . '/config.json', $config);
            $message = 'Đã lưu cài đặt theo dõi: ' . ($config['vps'] === [] ? 'mọi VPS' : count($config['vps']) . ' VPS')
                . ($config['enabled'] ? '' : ' (đang tắt)') . '.';
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }
    } elseif (!$validVps) {
        $error = 'Vui lòng chọn VPS hợp lệ.';
    } elseif (!in_array($action, ['diagnose', 'block', 'unblock', 'restart_php', 'kill_process', 'kill_query', 'block_bots', 'unblock_bots', 'renice', 'wp_cron', 'wp_cron_undo'], true)) {
        $error = 'Thao tác không hợp lệ.';
    } else {
        // Nhả khóa session trước khi chạy SSH, nếu không mọi request khác của trang sẽ chờ ở session_start() tới khi quá giờ.
        session_write_close();
        try {
            set_time_limit(300);
            $vps = $vpsList[(int) $selectedVpsId];
            $ssh = cdConnect($vps);
            if ($action === 'block' || $action === 'unblock') {
                $entries = array_map('strval', (array) ($_POST['ips'] ?? []));
                foreach (preg_split('/[\s,]+/', (string) ($_POST['manual'] ?? '')) ?: [] as $token) {
                    if (trim($token) !== '') {
                        $entries[] = trim($token);
                    }
                }
                if ($action === 'block') {
                    // Kiểm tra lại whitelist ngay trên VPS trước khi chặn.
                    [$current] = cdDiagnose($ssh, $vps, 1);
                    $guard = array_merge(
                        $current['ignore'],
                        SiteAttackBlocker::extractRanges((string) ($vps['ip'] ?? '')),
                        SiteAttackBlocker::extractRanges(toolEnv('SITE_BLOCKER_WHITELIST'))
                    );
                    foreach ($entries as $entry) {
                        $normalized = SiteAttackBlocker::normalizeEntry($entry);
                        if (SiteAttackBlocker::conflictsWithProtected($normalized, $guard)) {
                            throw new RuntimeException('Không chặn ' . $normalized . ': trùng Cloudflare, IP nội bộ, IP của VPS hoặc whitelist.');
                        }
                    }
                }
                $result = CpuDoctor::parseFirewallOutput(cdRun($ssh, CpuDoctor::buildFirewallScript($action, $entries)));
                if ($result['error'] !== '') {
                    throw new RuntimeException($result['error']);
                }
                $message = ($action === 'block' ? 'Đã chặn ' : 'Đã gỡ chặn ') . count($result['ok']) . ' IP bằng ' . $result['firewall']
                    . ($action === 'block' ? ' và ngắt kết nối đang mở.' : '.')
                    . ($result['failed'] !== [] ? ' Không xử lý được: ' . implode(', ', $result['failed']) : '');
            } elseif ($action === 'restart_php') {
                $version = (string) ($_POST['php_version'] ?? '');
                $output = cdRun($ssh, CpuDoctor::buildRestartPhpScript($version));
                if (strpos($output, '__CD_OK__') === false) {
                    throw new RuntimeException('Khởi động lại PHP ' . $version . ' thất bại: ' . trim(str_replace('__CD_FAIL__', '', $output)));
                }
                $message = 'Đã khởi động lại PHP-FPM ' . $version . '.';
            } elseif ($action === 'kill_process') {
                $script = CpuDoctorActions::buildKillScript((array) ($_POST['pids'] ?? []), !empty($_POST['force']));
                $message = CpuDoctorActions::resultMessage('Đã dừng', 'tiến trình (PID)', CpuDoctorActions::parseResult(cdRun($ssh, $script)));
            } elseif ($action === 'renice') {
                $script = CpuDoctorActions::buildReniceScript((array) ($_POST['pids'] ?? []));
                $message = CpuDoctorActions::resultMessage('Đã giảm ưu tiên', 'tiến trình (PID)', CpuDoctorActions::parseResult(cdRun($ssh, $script)));
            } elseif ($action === 'wp_cron' || $action === 'wp_cron_undo') {
                $site = is_string($_POST['site'] ?? null) ? $_POST['site'] : '';
                $script = CpuDoctorActions::buildWpCronScript($action === 'wp_cron' ? 'enable' : 'undo', $site);
                $message = CpuDoctorActions::resultMessage($action === 'wp_cron' ? 'Đã chuyển wp-cron sang cron hệ thống cho' : 'Đã hoàn tác wp-cron cho', 'website',
                    CpuDoctorActions::parseResult(cdRun($ssh, $script)));
            } elseif ($action === 'kill_query') {
                $script = CpuDoctorActions::buildKillQueryScript((array) ($_POST['queries'] ?? []));
                $message = CpuDoctorActions::resultMessage('Đã dừng', 'truy vấn MySQL (ID)', CpuDoctorActions::parseResult(cdRun($ssh, $script)));
            } elseif ($action === 'block_bots' || $action === 'unblock_bots') {
                // Đọc luật đang có trên VPS để thêm/bớt, không ghi đè luật cũ.
                $rules = CpuDoctorActions::parseBotRules(cdRun($ssh, CpuDoctorActions::BOT_READ_SCRIPT));
                $changes = CpuDoctorActions::planBotRules($action === 'block_bots' ? 'block' : 'unblock', $rules, (array) ($_POST['bots'] ?? []));
                $result = CpuDoctorActions::parseResult(cdRun($ssh, CpuDoctorActions::buildBotApplyScript($changes)));
                $message = CpuDoctorActions::resultMessage($action === 'block_bots' ? 'Đã chặn bot trên' : 'Đã gỡ chặn bot trên', 'website', $result);
            }
            [$data, $analysis, $protected] = cdDiagnose($ssh, $vps, $window);
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }
    }
}

$csrf = (string) $_SESSION['cd_csrf'];
$currentPage = 'cpu_doctor';
include __DIR__ . '/includes/main_navigation.php';
$levelText = ['high' => ['CPU cao', 'err'], 'medium' => ['CPU khá cao', 'warn'], 'normal' => ['Bình thường', 'on']];
$findingClass = ['danger' => 'err', 'warn' => 'warn', 'info' => ''];
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kiểm tra CPU cao</title>
    <style>
        .cd-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .cd-card { max-width: 1300px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .cd-page h1, .cd-page h2, .cd-page h3, .cd-page p, .cd-page label, .cd-page li { color: #fff; }
        .cd-page input, .cd-page select, .cd-page textarea { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .cd-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .cd-page button.danger { background: #8c2525; border-color: #e27d7d; }
        .cd-page button.small { padding: 4px 9px; margin: 0; }
        .cd-page button:disabled { opacity: .5; cursor: default; }
        .cd-table { width: 100%; color: #fff; margin-top: 14px; border-collapse: collapse; font-size: 14px; }
        .cd-table th, .cd-table td { padding: 7px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; }
        .cd-table td.num, .cd-table th.num { text-align: right; font-variant-numeric: tabular-nums; }
        .cd-table tr.hot td { background: #2a1d1d; }
        .cd-page code { color: #cfe9d5; overflow-wrap: anywhere; }
        .cd-muted { color: #9fb3a5 !important; font-size: 13px; }
        .cd-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .cd-message { color: #a4ffb2 !important; white-space: pre-wrap; }
        .cd-error { color: #ff9a9a !important; white-space: pre-wrap; }
        .cd-row { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; }
        .cd-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; background: #2f3d33; }
        .cd-badge.on { background: #255a37; }
        .cd-badge.warn { background: #6b4b12; }
        .cd-badge.err { background: #6b1f1f; }
        .cd-findings li { margin: 6px 0; }
        .cd-findings li.err { color: #ffb3b3; }
        .cd-findings li.warn { color: #ffe0a3; }
        .cd-cause { margin: 8px 0; padding: 8px 12px; border: 1px solid #39483d; border-left: 4px solid #688070; border-radius: 8px; }
        .cd-cause.err { border-left-color: #e27d7d; }
        .cd-cause.warn { border-left-color: #d5a92c; }
        .cd-cause summary { display: flex; align-items: center; gap: 10px; cursor: pointer; }
        .cd-cause-share { min-width: 62px; font-weight: bold; text-align: right; font-variant-numeric: tabular-nums; }
        .cd-cause-bar { flex: 0 0 140px; height: 8px; border-radius: 4px; background: #2f3d33; overflow: hidden; }
        .cd-cause-bar i { display: block; height: 100%; background: #69b57d; }
        .cd-cause.warn .cd-cause-bar i { background: #d5a92c; }
        .cd-cause.err .cd-cause-bar i { background: #e27d7d; }
        .cd-cause ul { margin: 4px 0 8px; padding-left: 22px; font-size: 14px; }
        .cd-cause li { margin: 3px 0; overflow-wrap: anywhere; }
        .cd-actions li { color: #a4ffb2; }
        .cd-do { display: flex; flex-wrap: wrap; gap: 6px; margin: 4px 0 8px; }
        .cd-do form { margin: 0; }
        .cd-link { padding: 4px 9px; color: #fff; border: 1px solid #688070; border-radius: 5px; text-decoration: none; }
        .cd-output { flex-basis: 100%; max-height: 420px; margin: 0; padding: 10px; overflow: auto; color: #e6f2e9; background: #0b0f0b; border: 1px solid #39483d; border-radius: 6px; font-size: 12px; white-space: pre-wrap; overflow-wrap: anywhere; }
        .cd-progress { margin: 10px 0 4px; max-width: 900px; }
        .cd-progress-bar { position: relative; height: 14px; margin-bottom: 6px; border-radius: 7px; background: #2f3d33; overflow: hidden; }
        .cd-progress-bar i { position: absolute; inset: 0 auto 0 0; width: 0; background: #69b57d; transition: width .3s; }
        /* Vạch chạy liên tục khi còn đang xử lý: thấy được trang vẫn đang làm việc. */
        .cd-progress.running .cd-progress-bar::after { content: ""; position: absolute; inset: 0; background: repeating-linear-gradient(-45deg, rgba(255,255,255,.18) 0 10px, transparent 10px 20px); background-size: 28px 28px; animation: cd-stripes 1s linear infinite; }
        .cd-progress.done .cd-progress-bar i { background: #3d8b55; }
        .cd-progress.stopped .cd-progress-bar i { background: #d5a92c; }
        @keyframes cd-stripes { from { background-position: 0 0; } to { background-position: 28px 0; } }
        .cd-spinner { display: inline-block; width: 12px; height: 12px; margin-right: 6px; vertical-align: -1px; border: 2px solid #69b57d; border-right-color: transparent; border-radius: 50%; animation: cd-spin .8s linear infinite; }
        @keyframes cd-spin { to { transform: rotate(360deg); } }
        .cd-busy { position: fixed; left: 0; right: 0; top: 0; z-index: 1000; padding: 10px 16px 12px 316px; background: #172019; border-bottom: 1px solid #285a38; box-shadow: 0 4px 14px rgba(0,0,0,.4); }
        .cd-busy .cd-progress { margin: 6px 0 0; }
        @media (max-width: 768px) { .cd-busy { padding-left: 16px; } }
        .cd-stats { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 10px; margin: 12px 0; }
        .cd-stat { padding: 10px 12px; border: 1px solid #39483d; border-radius: 8px; }
        .cd-stat b { display: block; font-size: 22px; }
        .cd-vps-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 4px 12px; max-height: 260px; overflow-y: auto; margin: 10px 0; padding: 10px; border: 1px solid #39483d; border-radius: 6px; }
        .cd-vps-item { font-size: 14px; cursor: pointer; }
        .cd-vps-item[hidden] { display: none; }
        .cm-spark { display: block; background: #101510; border-radius: 4px; }
        .cm-cmd { margin: 6px 0; padding: 8px 10px; white-space: pre-wrap; overflow-wrap: anywhere; color: #cfe9d5; background: #101510; border: 1px solid #39483d; border-radius: 5px; font-size: 13px; }
        .cm-events { padding-left: 0; list-style: none; }
        .cm-events li { margin: 4px 0; }
        .cm-events summary, .cm-settings > summary { cursor: pointer; }
        .cm-settings { margin-top: 14px; padding: 10px 12px; border: 1px solid #39483d; border-radius: 8px; }
        @media (max-width: 768px) { .cd-page { margin-left: 0; padding: 16px; } .cd-table { display: block; overflow-x: auto; } }
    </style>
</head>
<body>
<main class="cd-page">
    <section class="cd-card">
        <h1>Kiểm tra và xử lý CPU cao</h1>
        <p>Lấy mẫu CPU hiện tại, tìm tiến trình ngốn CPU, truy vấn MySQL chạy lâu và IP đang quét/tấn công các website trong vài phút gần nhất,
            rồi chặn IP đó bằng tường lửa (ufw) và ngắt luôn kết nối đang mở.</p>
        <div class="cd-note">Quét chỉ đọc. IP Cloudflare, IP nội bộ, IP của VPS, <code>ignoreip</code> của Fail2ban và
            <code>SITE_BLOCKER_WHITELIST</code> không bao giờ bị chặn. Luật chặn có ghi chú <code><?= cdEscape(CpuDoctor::BLOCK_COMMENT) ?></code> và gỡ được ở trang chi tiết.</div>

        <?php if (!$passwordConfigured): ?>
            <p class="cd-error">Công cụ chưa bật. Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="cd-error">Hãy truy cập bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="cd-error">Không tìm thấy <code>vendor/autoload.php</code>; SSH chưa khả dụng.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php elseif ($analysis === null): ?>
            <div class="cd-row" style="justify-content: space-between">
                <h2 style="margin: 0">Chọn VPS cần kiểm tra</h2>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Đăng xuất</button>
                </form>
            </div>
            <div class="cd-row">
                <input type="search" id="cd-vps-filter" placeholder="Lọc theo IP hoặc tên VPS" style="min-width: 260px">
                <button type="button" class="small" id="cd-vps-all">Chọn tất cả</button>
                <button type="button" class="small" id="cd-vps-none">Bỏ chọn</button>
                <label for="cd-window" class="cd-muted">Xét log</label>
                <select id="cd-window"><?php foreach ([2, 5, 10, 15] as $n): ?><option value="<?= $n ?>" <?= $n === 5 ? 'selected' : '' ?>><?= $n ?> phút gần nhất</option><?php endforeach; ?></select>
                <label for="cd-concurrency" class="cd-muted">Song song</label>
                <select id="cd-concurrency"><?php foreach ([1, 2, 4, 6, 8, 12, 16] as $n): ?><option value="<?= $n ?>" <?= $n === 4 ? 'selected' : '' ?>><?= $n ?> VPS</option><?php endforeach; ?><option value="0">Tất cả cùng lúc</option></select>
            </div>
            <div class="cd-vps-grid">
                <?php foreach ($vpsList as $index => $vps): ?>
                    <?php if (is_array($vps) && !empty($vps['ip'])): ?>
                        <?php $label = trim((string) ($vps['info'] ?? $vps['name'] ?? ''));
                        $label = ($label !== '' ? $label . ' - ' : '') . (string) $vps['ip']; ?>
                        <label class="cd-vps-item" data-search="<?= cdEscape(strtolower($label)) ?>">
                            <input type="checkbox" class="cd-vps" value="<?= (int) $index ?>" data-label="<?= cdEscape($label) ?>" data-ip="<?= cdEscape((string) $vps['ip']) ?>">
                            <?= cdEscape($label) ?>
                        </label>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <button type="button" id="cd-scan">Kiểm tra các VPS đã chọn</button>
            <button type="button" id="cd-stop" class="danger" hidden>Dừng</button>
            <span class="cd-muted" id="cd-scan-status"></span>
            <div class="cd-progress" id="cd-progress" hidden>
                <div class="cd-progress-bar"><i id="cd-progress-fill"></i></div>
                <div class="cd-row" style="justify-content: space-between">
                    <span id="cd-progress-text"></span>
                    <span class="cd-muted" id="cd-progress-time"></span>
                </div>
                <div class="cd-muted" id="cd-progress-running"></div>
            </div>
        <?php endif; ?>

        <?php if ($message !== ''): ?><p class="cd-message"><?= cdEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="cd-error"><?= cdEscape($error) ?></p><?php endif; ?>
    </section>

    <?php if ($authenticated && $analysis === null): ?>
        <?php
        // ---- Theo dõi CPU thường xuyên (dữ liệu do cpu_monitor_run.php ghi 5 phút/lần) ----
        $cmDir = CpuMonitor::storageDir();
        $cmConfig = CpuMonitor::loadConfig($cmDir);
        $cmRun = CpuMonitor::readJson($cmDir . '/run.json');
        $cmState = CpuMonitor::readJson($cmDir . '/state.json');
        $cmEvents = array_slice(CpuMonitor::readJson($cmDir . '/events.json'), 0, 15);
        $cmNow = time();
        $cmRows = [];
        foreach (CpuMonitor::selectVps($vpsList, $cmConfig) as $cmIndex => $cmVps) {
            $cmIp = (string) $cmVps['ip'];
            $cmHistory = CpuMonitor::readJson(CpuMonitor::historyFile($cmDir, $cmIp));
            $cmRows[] = [
                'index' => $cmIndex, 'ip' => $cmIp, 'name' => CpuMonitor::vpsName($cmVps), 'history' => $cmHistory,
                'e' => CpuMonitor::evaluate($cmHistory, $cmConfig, $cmNow), 'state' => (array) ($cmState[$cmIp] ?? []),
            ];
        }
        $cmOrder = ['sustained' => 0, 'frequent' => 1, 'high' => 2, 'offline' => 3, 'error' => 4, 'normal' => 5, 'nodata' => 6];
        usort($cmRows, static fn ($a, $b) => [$b['state']['alerting'] ?? false, $cmOrder[$a['e']['status']], $b['e']['high_day'], $b['e']['busy'] ?? 0]
            <=> [$a['state']['alerting'] ?? false, $cmOrder[$b['e']['status']], $a['e']['high_day'], $a['e']['busy'] ?? 0]);
        $cmAlerting = count(array_filter($cmRows, static fn ($r) => !empty($r['state']['alerting']) || $r['e']['alerting']));
        $cmLastEnd = (int) ($cmRun['end'] ?? 0);
        $cmStale = $cmLastEnd === 0 || $cmNow - $cmLastEnd > 15 * 60;
        $cmTelegram = CpuMonitor::telegramSettings('toolEnv');
        $cmPhp = PHP_OS_FAMILY === 'Windows'
            ? (preg_match('/php(-win)?\.exe$/i', PHP_BINARY) ? dirname(PHP_BINARY) : PHP_BINDIR) . DIRECTORY_SEPARATOR . 'php-win.exe'
            : (preg_match('#/php[0-9.]*$#', PHP_BINARY) ? PHP_BINARY : '/usr/bin/php');
        $cmScript = __DIR__ . DIRECTORY_SEPARATOR . 'cpu_monitor_run.php';
        $cmKind = ['alert' => ['Cảnh báo', 'err'], 'repeat' => ['Nhắc lại', 'err'], 'recover' => ['Đã hết', 'on'], 'offline' => ['Mất kết nối', 'warn']];
        $cmAgo = static fn (int $t): string => $t > 0 ? CpuDoctor::formatDuration(max(0, $cmNow - $t)) . ' trước' : '—';
        ?>
        <section class="cd-card" id="cm-section">
            <div class="cd-row" style="justify-content: space-between">
                <h2 style="margin: 0">Theo dõi CPU thường xuyên (<?= CpuMonitor::INTERVAL_MINUTES ?> phút/lần)
                    <?php if ($cmAlerting > 0): ?><span class="cd-badge err"><?= $cmAlerting ?> VPS đang cảnh báo</span><?php endif; ?>
                    <?php if (!$cmConfig['enabled']): ?><span class="cd-badge warn">Đang tắt</span><?php endif; ?>
                </h2>
                <span class="cd-muted" id="cm-updated">Cập nhật trang lúc <?= date('H:i:s') ?> · tự làm mới mỗi phút</span>
            </div>
            <p class="cd-muted">Mỗi lần lấy mẫu CPU 3 giây trên từng VPS (chỉ đọc). <b>Cao kéo dài</b>: ≥ <?= $cmConfig['sustained'] ?> lần liên tiếp ≥ <?= $cmConfig['high'] ?>%.
                <b>Cao thường xuyên</b>: ≥ <?= $cmConfig['min_high'] ?>/<?= $cmConfig['window'] ?> lần gần nhất (<?= $cmConfig['window'] * CpuMonitor::INTERVAL_MINUTES ?> phút) ≥ <?= $cmConfig['high'] ?>%.
                Khi cảnh báo, công cụ tự chẩn đoán đầy đủ để ghi nguyên nhân<?= $cmTelegram['ready'] && $cmConfig['telegram'] ? ' và gửi Telegram' : '' ?>; nhắc lại sau <?= $cmConfig['cooldown'] ?> phút nếu vẫn cao.</p>
            <div class="cd-row" style="margin: 8px 0">
                <label><input type="checkbox" id="cm-auto"> Tự chạy từ trình duyệt mỗi <?= CpuMonitor::INTERVAL_MINUTES ?> phút khi trang này đang mở</label>
                <button type="button" class="small" id="cm-run">Chạy ngay</button>
                <span id="cm-tick-status" class="cd-muted"></span>
            </div>

            <?php if ($cmStale): ?>
                <div class="cd-note" id="cm-stale">
                    <?= $cmLastEnd === 0 ? '<b>Chưa chạy lần nào.</b>' : '<b>Lần chạy cuối ' . cdEscape($cmAgo($cmLastEnd)) . ': bộ lập lịch có vẻ đã dừng.</b>' ?>
                    Có 2 cách chạy: bật ô <b>Tự chạy từ trình duyệt</b> ở trên (chỉ chạy khi trang này đang mở),
                    hoặc tạo lịch hệ thống trên máy chủ công cụ (chạy cả khi không mở trang).
                    <?php if (PHP_OS_FAMILY === 'Windows'): ?>
                        Tạo lịch Windows (mở PowerShell/CMD bằng quyền của tài khoản chạy WAMP):
                        <pre class="cm-cmd">schtasks /Create /TN "CPU Monitor VPS" /SC MINUTE /MO <?= CpuMonitor::INTERVAL_MINUTES ?> /F /TR "\"<?= cdEscape($cmPhp) ?>\" \"<?= cdEscape($cmScript) ?>\""</pre>
                        Chạy thử ngay: <code>schtasks /Run /TN "CPU Monitor VPS"</code> hoặc <code><?= cdEscape(dirname($cmPhp) . DIRECTORY_SEPARATOR . 'php.exe') ?> <?= cdEscape($cmScript) ?></code> để xem kết quả trên màn hình.
                    <?php else: ?>
                        Thêm cron:
                        <pre class="cm-cmd">*/<?= CpuMonitor::INTERVAL_MINUTES ?> * * * * <?= cdEscape($cmPhp) ?> <?= cdEscape($cmScript) ?> &gt;&gt; /var/log/cpu-monitor.log 2&gt;&amp;1</pre>
                    <?php endif; ?>
                    Kiểm tra đường dẫn PHP cho đúng máy của bạn.
                </div>
            <?php else: ?>
                <p class="cd-muted" id="cm-last">Lần chạy cuối <?= cdEscape($cmAgo($cmLastEnd)) ?>: <?= cdEscape((string) ($cmRun['message'] ?? '')) ?></p>
            <?php endif; ?>
            <?php if ($cmConfig['telegram'] && !$cmTelegram['ready']): ?>
                <p class="cd-muted">Telegram chưa cấu hình: thêm <code>CPU_MONITOR_TELEGRAM_TOKEN</code> và <code>CPU_MONITOR_TELEGRAM_CHAT_ID</code>
                    (hoặc dùng <code>TELEGRAM_BOT_TOKEN</code> / <code>TELEGRAM_ALLOWED_CHAT_ID</code>) vào <code>.env</code>. Cảnh báo vẫn được ghi ở bảng dưới.</p>
            <?php endif; ?>

            <div id="cm-body">
                <?php if ($cmRows === []): ?>
                    <p class="cd-muted">Không có VPS nào được theo dõi.</p>
                <?php else: ?>
                    <table class="cd-table">
                        <thead><tr><th>VPS</th><th>Trạng thái</th><th class="num">CPU lần cuối</th><th class="num">Cao <?= $cmConfig['window'] * CpuMonitor::INTERVAL_MINUTES ?> phút</th>
                            <th class="num">24 giờ: TB / đỉnh</th><th>Biểu đồ 24 giờ</th><th>Hay ăn CPU lúc cao (24 giờ)</th><th>Nguyên nhân lần cảnh báo</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($cmRows as $r): $e = $r['e']; $st = $r['state']; ?>
                            <tr class="<?= !empty($st['alerting']) || $e['alerting'] ? 'hot' : '' ?>">
                                <td style="white-space: nowrap"><code><?= cdEscape($r["ip"]) ?></code><?php if ($r['name'] !== ''): ?><br><span class="cd-muted"><?= cdEscape($r['name']) ?></span><?php endif; ?></td>
                                <td><span class="cd-badge <?= $e['class'] ?>"><?= cdEscape($e['label']) ?></span>
                                    <?php if (!empty($st['alerting']) && !$e['alerting']): ?><br><span class="cd-muted">chờ về hẳn bình thường</span><?php endif; ?>
                                    <?php if (!empty($st['since']) && $e['status'] !== 'normal'): ?><br><span class="cd-muted">từ <?= cdEscape($cmAgo((int) $st['since'])) ?></span><?php endif; ?>
                                    <?php if ($e['error'] !== ''): ?><br><span class="cd-muted" title="<?= cdEscape($e['error']) ?>"><?= cdEscape(mb_strimwidth($e['error'], 0, 70, '…')) ?></span><?php endif; ?></td>
                                <td class="num"><?= $e['busy'] !== null ? $e['busy'] . '%' : '—' ?>
                                    <?php if ($e['busy'] !== null): ?><br><span class="cd-muted">load <?= $e['load'] ?>/<?= (int) $e['nproc'] ?><?= $e['steal'] >= 5 ? ' · steal ' . $e['steal'] . '%' : '' ?></span><?php endif; ?>
                                    <br><span class="cd-muted"><?= cdEscape($cmAgo((int) $e['last_t'])) ?></span></td>
                                <td class="num"><?= $e['high_window'] ?>/<?= $e['window_size'] ?><?= $e['consecutive'] > 1 ? '<br><span class="cd-muted">' . $e['consecutive'] . ' lần liền</span>' : '' ?></td>
                                <td class="num"><?= $e['avg_day'] !== null ? $e['avg_day'] . '% / ' . $e['peak_day'] . '%' : '—' ?>
                                    <br><span class="cd-muted">cao <?= $e['high_day'] ?>/<?= $e['samples_day'] ?> lần</span></td>
                                <td><?= CpuMonitor::sparkline($r["history"], $cmNow, (float) $cmConfig["high"], 24, 180, 34) ?></td>
                                <td>
                                    <?php foreach ($e['culprits'] as $x): ?><div><?= cdEscape($x['name']) ?> <span class="cd-muted"><?= $x['count'] ?> lần, ~<?= $x['avg'] ?>%</span></div><?php endforeach; ?>
                                    <?php if ($e['sites'] !== []): ?><div class="cd-muted">Website: <?= cdEscape(implode(', ', array_map(static fn ($x) => $x['name'] . ' (' . $x['count'] . ')', $e['sites']))) ?></div><?php endif; ?>
                                    <?php if ($e['culprits'] === [] && $e['top_now'] !== []): ?><span class="cd-muted">Lúc này: <?= cdEscape(implode(', ', array_map(static fn ($x) => $x[0] . ' ' . $x[1] . '%', $e['top_now']))) ?></span><?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($st['causes'])): ?>
                                        <?php foreach ($st['causes'] as $x): ?><div><?= $x['estimated'] ? '≈' : '' ?><?= $x['share'] ?>% <?= cdEscape($x['title']) ?></div><?php endforeach; ?>
                                        <span class="cd-muted"><?= cdEscape($cmAgo((int) ($st['causes_t'] ?? 0))) ?></span>
                                    <?php else: ?><span class="cd-muted">—</span><?php endif; ?>
                                </td>
                                <td>
                                    <form method="post" target="_blank">
                                        <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                                        <input type="hidden" name="vps_id" value="<?= (int) $r['index'] ?>">
                                        <input type="hidden" name="window" value="<?= CpuDoctor::DEFAULT_WINDOW_MINUTES ?>">
                                        <button type="submit" class="small" name="action" value="diagnose">Chi tiết &amp; xử lý</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>

                <?php if ($cmEvents !== []): ?>
                    <h3>Cảnh báo gần đây</h3>
                    <ul class="cm-events">
                        <?php foreach ($cmEvents as $ev): [$kl, $kc] = $cmKind[$ev['kind']] ?? [$ev['kind'], '']; ?>
                            <li><details><summary><span class="cd-muted"><?= cdEscape(date('d/m H:i', (int) $ev['t'])) ?></span>
                                <span class="cd-badge <?= $kc ?>"><?= cdEscape($kl) ?></span> <code><?= cdEscape((string) $ev['ip']) ?></code> <?= cdEscape((string) $ev['name']) ?>
                                <?= $ev['busy'] !== null ? '· ' . cdEscape((string) $ev['busy']) . '%' : '' ?>
                                <span class="cd-muted">· <?= !empty($ev['sent']) ? 'đã gửi Telegram' : cdEscape((string) $ev['send_error']) ?></span></summary>
                                <pre class="cm-cmd"><?= cdEscape((string) $ev['text']) ?></pre>
                                <?php if (!empty($ev['diagnose_error'])): ?><p class="cd-muted">Chẩn đoán lỗi: <?= cdEscape((string) $ev['diagnose_error']) ?></p><?php endif; ?>
                            </details></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <details class="cm-settings">
                <summary>Cài đặt theo dõi</summary>
                <form method="post" id="cm-config">
                    <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                    <input type="hidden" name="action" value="monitor_config">
                    <input type="hidden" name="monitor_vps" id="cm-vps" value="">
                    <p><label><input type="checkbox" name="monitor_enabled" value="1" <?= $cmConfig['enabled'] ? 'checked' : '' ?>> Bật theo dõi</label></p>
                    <p>
                        <label><input type="radio" name="monitor_scope" value="all" <?= $cmConfig['vps'] === [] ? 'checked' : '' ?>> Mọi VPS trong vps.json</label><br>
                        <label><input type="radio" name="monitor_scope" value="selected" <?= $cmConfig['vps'] !== [] ? 'checked' : '' ?>> Chỉ các VPS đang tick ở danh sách “Chọn VPS cần kiểm tra” phía trên</label>
                        <?php if ($cmConfig['vps'] !== []): ?><br><span class="cd-muted">Đang theo dõi <?= count($cmConfig['vps']) ?> VPS: <?= cdEscape(implode(', ', $cmConfig['vps'])) ?>.
                            <button type="button" class="small" id="cm-tick">Tick các VPS này ở trên</button></span><?php endif; ?>
                    </p>
                    <div class="cd-row">
                        <label>CPU cao từ (%)<br><input type="number" name="monitor_high" min="30" max="100" value="<?= $cmConfig['high'] ?>" style="width: 90px"></label>
                        <label>Cao kéo dài: số lần liên tiếp<br><input type="number" name="monitor_sustained" min="1" max="48" value="<?= $cmConfig['sustained'] ?>" style="width: 90px"></label>
                        <label>Cao thường xuyên: số lần cao<br><input type="number" name="monitor_min_high" min="1" max="288" value="<?= $cmConfig['min_high'] ?>" style="width: 90px"></label>
                        <label>trong số lần gần nhất<br><input type="number" name="monitor_window" min="3" max="288" value="<?= $cmConfig['window'] ?>" style="width: 90px"></label>
                        <label>Nhắc lại sau (phút)<br><input type="number" name="monitor_cooldown" min="5" max="1440" value="<?= $cmConfig['cooldown'] ?>" style="width: 90px"></label>
                        <label>Song song<br><input type="number" name="monitor_concurrency" min="1" max="32" value="<?= $cmConfig['concurrency'] ?>" style="width: 90px"></label>
                    </div>
                    <p>
                        <label><input type="checkbox" name="monitor_diagnose" value="1" <?= $cmConfig['diagnose_on_alert'] ? 'checked' : '' ?>> Khi cảnh báo, chẩn đoán đầy đủ để ghi nguyên nhân (thêm ~1 phút, chỉ đọc)</label><br>
                        <label><input type="checkbox" name="monitor_telegram" value="1" <?= $cmConfig['telegram'] ? 'checked' : '' ?>> Gửi Telegram<?= $cmTelegram['ready'] ? '' : ' (chưa cấu hình trong .env)' ?></label><br>
                        <label><input type="checkbox" name="monitor_offline" value="1" <?= $cmConfig['alert_offline'] ? 'checked' : '' ?>> Cảnh báo cả khi VPS không kết nối được 2 lần liền</label>
                    </p>
                    <button type="submit">Lưu cài đặt</button>
                </form>
            </details>
        </section>
    <?php endif; ?>

    <?php if ($authenticated && $analysis === null): ?>
        <section class="cd-card" id="cd-overview" hidden>
            <h2>Kết quả</h2>
            <p class="cd-muted">Sắp xếp VPS CPU cao lên đầu. “Chi tiết & xử lý” mở trong tab mới.</p>
            <table class="cd-table">
                <thead><tr><th>VPS</th><th>Trạng thái</th><th class="num">CPU bận</th><th class="num">Load / nhân</th><th class="num">RAM còn</th><th>Nguyên nhân chính</th><th class="num">IP nghi vấn</th><th>Nhận định</th><th></th></tr></thead>
                <tbody id="cd-body"></tbody>
            </table>
        </section>
    <?php endif; ?>

    <?php if ($authenticated && $analysis !== null && $data !== null): ?>
        <?php $vps = $vpsList[(int) $selectedVpsId]; [$lt, $lc] = $levelText[$analysis['level']]; ?>
        <section class="cd-card">
            <div class="cd-row" style="justify-content: space-between">
                <h2 style="margin: 0">VPS <code><?= cdEscape((string) $vps['ip']) ?></code> <span class="cd-badge <?= $lc ?>"><?= cdEscape($lt) ?></span></h2>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                    <input type="hidden" name="vps_id" value="<?= cdEscape($selectedVpsId) ?>">
                    <input type="hidden" name="window" value="<?= $window ?>">
                    <button type="submit" name="action" value="diagnose">Kiểm tra lại</button>
                </form>
            </div>
            <div class="cd-stats">
                <div class="cd-stat"><span class="cd-muted">CPU bận</span><b><?= $analysis['busy'] ?>%</b>
                    <span class="cd-muted">user <?= $data['cpu']['us'] ?> · sys <?= $data['cpu']['sy'] ?> · iowait <?= $data['cpu']['wa'] ?> · steal <?= $data['cpu']['st'] ?></span></div>
                <div class="cd-stat"><span class="cd-muted">Load (1/5/15 phút)</span><b><?= cdEscape(implode(' / ', $data['load'])) ?></b><span class="cd-muted"><?= (int) $data['nproc'] ?> nhân CPU</span></div>
                <div class="cd-stat"><span class="cd-muted">RAM còn trống</span><b><?= number_format($data['mem']['available']) ?> MB</b><span class="cd-muted">/ <?= number_format($data['mem']['total']) ?> MB · swap dùng <?= number_format($data['swap']['used']) ?> MB</span></div>
                <div class="cd-stat"><span class="cd-muted">Request <?= (int) $data['window'] ?> phút</span><b><?= number_format($analysis['total_requests']) ?></b><span class="cd-muted"><?= count($data['sites']) ?> website có truy cập</span></div>
                <div class="cd-stat"><span class="cd-muted">MySQL</span><b><?= $data['mysql'] ? (int) $data['mysql']['active'] . ' đang chạy' : '—' ?></b><span class="cd-muted"><?= $data['mysql'] ? (int) $data['mysql']['threads'] . ' kết nối' : 'không đọc được' ?></span></div>
            </div>
            <h3>Nguyên nhân làm tăng CPU</h3>
            <?php if ($analysis['causes'] === []): ?>
                <p class="cd-muted">Không có tiến trình hay website nào dùng đáng kể CPU lúc quét<?= $analysis['level'] === 'normal' ? ' (CPU đang bình thường; nếu CPU cao theo đợt, hãy quét lại lúc đang cao)' : '' ?>.</p>
            <?php else: ?>
                <p class="cd-muted">% là phần CPU toàn máy (<?= (int) $data['nproc'] ?> nhân) trong mẫu 2 giây. Phần của từng website (≈) gồm CPU của worker PHP-FPM đang chạy code site đó (đo theo thư mục làm việc) cộng phần còn lại chia theo số request PHP trong <?= (int) $data['window'] ?> phút.</p>
                <div class="cd-causes">
                    <?php foreach ($analysis['causes'] as $i => $c): $cc = $findingClass[$c['level']] ?? ''; ?>
                        <details class="cd-cause <?= $cc ?>" <?= $i < 3 ? 'open' : '' ?>>
                            <summary>
                                <span class="cd-cause-share"><?= $c['estimated'] ? '≈' : '' ?><?= $c['share'] ?>%</span>
                                <span class="cd-cause-bar"><i style="width: <?= max(1, min(100, (int) round($c['share']))) ?>%"></i></span>
                                <b><?= cdEscape($c['title']) ?></b>
                                <?php if ($c['overlap']): ?><span class="cd-muted">(đã tính trong phần các website)</span><?php endif; ?>
                            </summary>
                            <?php if ($c['evidence'] !== []): ?>
                                <div class="cd-muted">Bằng chứng:</div>
                                <ul><?php foreach ($c['evidence'] as $line): ?><li><?= cdEscape($line) ?></li><?php endforeach; ?></ul>
                            <?php endif; ?>
                            <?php if ($c['actions'] !== []): ?>
                                <div class="cd-muted">Nên làm:</div>
                                <ul class="cd-actions"><?php foreach ($c['actions'] as $k => $line): ?>
                                    <li><?= cdEscape($line) ?><?php if (empty($c['buttons'][$k])): ?> <span class="cd-badge">làm tay</span><?php else: ?>
                                        <div class="cd-do">
                                        <?php foreach ($c['buttons'][$k] as $b): ?>
                                            <?php if ($b['type'] === 'link'): ?><a class="cd-link" href="<?= cdEscape($b['href']) ?>"<?= $b['href'][0] === '#' ? '' : ' target="_blank"' ?>><?= cdEscape($b['label']) ?></a>
                                            <?php elseif ($b['type'] === 'inspect'): ?><button type="button" class="small cd-inspect" data-topic="<?= cdEscape($b['topic']) ?>" data-arg="<?= cdEscape($b['arg']) ?>"><?= cdEscape($b['label']) ?></button>
                                            <?php else: ?><form method="post">
                                                <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                                                <input type="hidden" name="vps_id" value="<?= cdEscape($selectedVpsId) ?>">
                                                <input type="hidden" name="window" value="<?= $window ?>">
                                                <?php foreach ($b['fields'] as $field => $values): foreach ((array) $values as $value): ?><input type="hidden" name="<?= cdEscape($field . (is_array($values) ? '[]' : '')) ?>" value="<?= cdEscape((string) $value) ?>"><?php endforeach; endforeach; ?>
                                                <button type="submit" name="action" value="<?= cdEscape($b['action']) ?>" class="small danger" data-confirm="<?= cdEscape($b['confirm']) ?>" onclick="return confirm(this.dataset.confirm)"><?= cdEscape($b['label']) ?></button>
                                            </form><?php endif; ?>
                                        <?php endforeach; ?>
                                        </div><?php endif; ?></li>
                                <?php endforeach; ?></ul>
                            <?php endif; ?>
                        </details>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <h3>Nhận định</h3>
            <ul class="cd-findings">
                <?php foreach ($analysis['findings'] as [$kind, $text]): ?>
                    <li class="<?= $findingClass[$kind] ?? '' ?>"><?= cdEscape($text) ?></li>
                <?php endforeach; ?>
                <?php if ($analysis['findings'] === []): ?><li>Không thấy dấu hiệu bất thường.</li><?php endif; ?>
            </ul>
        </section>

        <section class="cd-card">
            <h3>IP truy cập nhiều trong <?= (int) $data['window'] ?> phút gần nhất</h3>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                <input type="hidden" name="vps_id" value="<?= cdEscape($selectedVpsId) ?>">
                <input type="hidden" name="window" value="<?= $window ?>">
                <table class="cd-table">
                    <thead><tr><th></th><th>IP</th><th class="num">Request</th><th class="num">404</th><th class="num">Dò file</th><th class="num">Dò MK</th><th>Website</th><th>Lý do / URL nhiều nhất</th><th>User-Agent</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($analysis['ips'], 0, 100) as $e): ?>
                        <tr class="<?= $e['suggested'] ? 'hot' : '' ?>">
                            <td>
                                <?php if ($e['blocked']): ?><span class="cd-badge on">Đã chặn</span>
                                <?php elseif ($e['protected']): ?><span class="cd-badge" title="Cloudflare / whitelist / nội bộ"><?= $e['cloudflare'] ? 'Cloudflare' : 'Bảo vệ' ?></span>
                                <?php else: ?><input type="checkbox" name="ips[]" value="<?= cdEscape($e['ip']) ?>" <?= $e['suggested'] ? 'checked' : '' ?>><?php endif; ?>
                            </td>
                            <td><code><?= cdEscape($e['ip']) ?></code></td>
                            <td class="num"><?= number_format($e['requests']) ?></td>
                            <td class="num"><?= number_format($e['not_found']) ?></td>
                            <td class="num"><?= number_format($e['scan']) ?></td>
                            <td class="num"><?= number_format($e['brute']) ?></td>
                            <td><?php foreach (array_slice($e['sites'], 0, 3, true) as $site => $n): ?><code><?= cdEscape((string) $site) ?></code> <span class="cd-muted"><?= (int) $n ?></span><br><?php endforeach; ?>
                                <?php if (count($e['sites']) > 3): ?><span class="cd-muted">+<?= count($e['sites']) - 3 ?> site</span><?php endif; ?></td>
                            <td><?php if ($e['reasons'] !== []): ?><b><?= cdEscape(implode(', ', $e['reasons'])) ?></b><br><?php endif; ?>
                                <span class="cd-muted"><?= (int) $e['top_count'] ?>× <code><?= cdEscape(mb_strimwidth((string) $e['top_path'], 0, 80, '…')) ?></code></span></td>
                            <td class="cd-muted"><?= cdEscape(mb_strimwidth($e['ua'], 0, 70, '…')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($analysis['ips'] === []): ?><tr><td colspan="9" class="cd-muted">Không có IP nào từ 20 request trở lên.</td></tr><?php endif; ?>
                    </tbody>
                </table>
                <p><label for="manual">Thêm IP/CIDR thủ công (mỗi dòng một mục):</label><br>
                    <textarea id="manual" name="manual" rows="2" cols="50" placeholder="1.2.3.4"></textarea></p>
                <button type="submit" name="action" value="block" class="danger" onclick="return confirm('Chặn các IP đã chọn trên toàn VPS (tường lửa) và ngắt kết nối đang mở?')">Chặn IP đã chọn</button>
            </form>
        </section>

        <section class="cd-card">
            <h3>Tiến trình dùng CPU (mẫu 2 giây)</h3>
            <table class="cd-table">
                <thead><tr><th>Nhóm</th><th class="num">% CPU toàn máy</th><th class="num">Số tiến trình</th><th>User</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($analysis['groups'], 0, 12) as $g): ?>
                    <tr class="<?= !$g['known'] && $g['cpu'] >= 10 ? 'hot' : '' ?>"><td><code><?= cdEscape($g['name']) ?></code>
                            <?php if (!$g['known']): ?><span class="cd-badge warn">lạ</span><?php endif; ?></td>
                        <td class="num"><?= $g['cpu'] ?></td><td class="num"><?= (int) $g['count'] ?></td><td class="cd-muted"><?= cdEscape(implode(', ', $g['users'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <details open><summary class="cd-muted">Chi tiết từng tiến trình</summary>
                <form method="post">
                <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                <input type="hidden" name="vps_id" value="<?= cdEscape($selectedVpsId) ?>">
                <input type="hidden" name="window" value="<?= $window ?>">
                <table class="cd-table">
                    <thead><tr><th></th><th class="num">PID</th><th>User</th><th class="num">%CPU (1 nhân)</th><th class="num">%RAM</th><th>Lệnh</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($data['processes'], 0, 40) as $p): $info = $data['pinfo'][$p['pid']] ?? null; $why = CpuDoctorActions::killBlockedReason($p, $info); ?>
                        <tr><td><?php if ($why === ''): ?><input type="checkbox" name="pids[]" value="<?= (int) $p['pid'] ?>:<?= cdEscape($info['start']) ?>" aria-label="Chọn PID <?= (int) $p['pid'] ?>"><?php else: ?><span class="cd-muted" title="Không cho dừng: <?= cdEscape($why) ?>">—</span><?php endif; ?></td><td class="num"><?= (int) $p['pid'] ?></td><td><?= cdEscape($p['user']) ?></td><td class="num"><?= $p['cpu'] ?></td><td class="num"><?= $p['mem'] ?></td><td><code><?= cdEscape($p['command']) ?></code></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="cd-muted">Dấu — : không cho dừng (rê chuột để xem lý do). Dừng tiến trình không xoá nguyên nhân: cron hoặc mã độc có thể chạy lại.</p>
                <label><input type="checkbox" name="force" value="1"> Buộc dừng (SIGKILL) nếu sau 5 giây chưa thoát</label>
                <button type="submit" name="action" value="kill_process" class="danger" onclick="return confirm('Dừng các tiến trình đã chọn? Việc đang chạy dở (backup, cron, request PHP) sẽ bị huỷ.')">Dừng tiến trình đã chọn</button>
                </form>
            </details>
            <?php if ($data['php_versions'] !== []): ?>
                <form method="post" class="cd-row" style="margin-top: 12px">
                    <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                    <input type="hidden" name="vps_id" value="<?= cdEscape($selectedVpsId) ?>">
                    <input type="hidden" name="window" value="<?= $window ?>">
                    <label for="php_version" class="cd-muted">PHP-FPM bị treo / quá tải?</label>
                    <select id="php_version" name="php_version"><?php foreach ($data['php_versions'] as $v): ?><option value="<?= cdEscape($v) ?>">PHP <?= cdEscape($v) ?></option><?php endforeach; ?></select>
                    <button type="submit" name="action" value="restart_php" onclick="return confirm('Khởi động lại PHP-FPM? Các website dùng phiên bản này sẽ gián đoạn vài giây.')">Khởi động lại PHP-FPM</button>
                </form>
            <?php endif; ?>
        </section>

        <?php if ($data['queries'] !== []): ?>
            <section class="cd-card">
                <h3>Truy vấn MySQL đang chạy</h3>
                <form method="post">
                <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                <input type="hidden" name="vps_id" value="<?= cdEscape($selectedVpsId) ?>">
                <input type="hidden" name="window" value="<?= $window ?>">
                <table class="cd-table">
                    <thead><tr><th></th><th class="num">Giây</th><th>Database</th><th>Trạng thái</th><th>Truy vấn</th></tr></thead>
                    <tbody>
                    <?php foreach ($data['queries'] as $q): ?>
                        <tr class="<?= $q['time'] >= 10 ? 'hot' : '' ?>"><td><?php if ($q['hash'] !== ''): ?><input type="checkbox" name="queries[]" value="<?= (int) $q['id'] ?>:<?= cdEscape($q['hash']) ?>" aria-label="Chọn truy vấn <?= (int) $q['id'] ?>"><?php endif; ?></td><td class="num"><?= (int) $q['time'] ?></td><td><code><?= cdEscape($q['db']) ?></code></td>
                            <td class="cd-muted"><?= cdEscape($q['state']) ?></td><td><code><?= cdEscape($q['query']) ?></code></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <button type="submit" name="action" value="kill_query" class="danger" onclick="return confirm('Dừng các truy vấn đã chọn? Trang web đang chờ sẽ báo lỗi; truy vấn ghi dữ liệu (UPDATE, ALTER...) sẽ bị hoàn tác và có thể mất thời gian.')">Dừng truy vấn đã chọn</button>
                </form>
            </section>
        <?php endif; ?>

        <?php
        $botRows = [];
        foreach ($data['sites'] as $s) {
            foreach ($s['agents'] as $agent) {
                $key = $agent['bot'] ? CpuDoctorActions::botKey($agent['name']) : null;
                if ($key !== null && SiteAttackBlocker::isValidSiteName($s['site']) && !in_array($key, $data['bot_rules'][$s['site']] ?? [], true)) {
                    $botRows[] = [$s['site'], $key, $agent['name'], $agent['count'], $s['dynamic']];
                }
            }
        }
        usort($botRows, static fn ($a, $b) => $b[3] <=> $a[3]);
        ?>
        <section class="cd-card">
            <h3>Bot theo User-Agent (<?= (int) $data['window'] ?> phút)</h3>
            <p class="cd-muted">Chặn bằng nginx trên từng website: bot nhận lỗi 403 và không chạm tới PHP. Có sao lưu và tự khôi phục nếu <code>nginx -t</code> báo lỗi.
                Danh sách không có Googlebot/Bingbot (ảnh hưởng SEO), trình duyệt (trùng người dùng thật), curl/python và request không có User-Agent (có thể là cron, webhook).</p>
            <?php if ($botRows === []): ?>
                <p class="cd-muted">Không có bot nào chặn được gọi từ 20 request PHP trở lên.</p>
            <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                <input type="hidden" name="vps_id" value="<?= cdEscape($selectedVpsId) ?>">
                <input type="hidden" name="window" value="<?= $window ?>">
                <table class="cd-table">
                    <thead><tr><th></th><th>Bot</th><th>Website</th><th class="num">Request PHP</th><th class="num">% của website</th><th>Mẫu bị chặn</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($botRows, 0, 100) as [$site, $key, $name, $count, $dynamic]): ?>
                        <tr><td><input type="checkbox" name="bots[]" value="<?= cdEscape($site . '|' . $key) ?>" aria-label="<?= cdEscape($name . ' trên ' . $site) ?>"></td>
                            <td><?= cdEscape($name) ?></td><td><code><?= cdEscape($site) ?></code></td><td class="num"><?= number_format($count) ?></td>
                            <td class="num"><?= round($count * 100 / max(1, $dynamic)) ?>%</td><td><code><?= cdEscape(CpuDoctorActions::BOTS[$key][1]) ?></code></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <button type="submit" name="action" value="block_bots" class="danger" onclick="return confirm('Chặn các bot đã chọn trên website tương ứng? Nginx sẽ được kiểm tra cấu hình và reload.')">Chặn bot đã chọn</button>
            </form>
            <?php endif; ?>
            <?php if (array_filter($data['bot_rules']) !== []): ?>
            <h3>Luật nginx đang áp dụng bởi công cụ này</h3>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                <input type="hidden" name="vps_id" value="<?= cdEscape($selectedVpsId) ?>">
                <input type="hidden" name="window" value="<?= $window ?>">
                <div class="cd-vps-grid">
                    <?php foreach ($data['bot_rules'] as $site => $keys): foreach ($keys as $key): ?>
                        <label class="cd-vps-item"><input type="checkbox" name="bots[]" value="<?= cdEscape($site . '|' . $key) ?>"> <?= cdEscape(CpuDoctorActions::ruleLabel($key)) ?> · <code><?= cdEscape((string) $site) ?></code></label>
                    <?php endforeach; endforeach; ?>
                </div>
                <button type="submit" name="action" value="unblock_bots">Gỡ luật đã chọn</button>
            </form>
            <?php endif; ?>
            <?php if ($data['wp_cron_sites'] !== []): ?>
            <h3>wp-cron chạy bằng cron hệ thống (do công cụ này tạo)</h3>
            <form method="post" class="cd-row">
                <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                <input type="hidden" name="vps_id" value="<?= cdEscape($selectedVpsId) ?>">
                <input type="hidden" name="window" value="<?= $window ?>">
                <select name="site" aria-label="Website"><?php foreach ($data['wp_cron_sites'] as $site): ?><option value="<?= cdEscape($site) ?>"><?= cdEscape($site) ?></option><?php endforeach; ?></select>
                <button type="submit" name="action" value="wp_cron_undo" onclick="return confirm('Bỏ DISABLE_WP_CRON và lịch cron hệ thống của website này?')">Hoàn tác wp-cron</button>
            </form>
            <?php endif; ?>
        </section>

        <section class="cd-card">
            <h3>Top website theo số request (<?= (int) $data['window'] ?> phút)</h3>
            <table class="cd-table">
                <thead><tr><th>Website</th><th class="num">Request</th><th class="num">404</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($data['sites'], 0, 15) as $s): ?>
                    <tr><td><code><?= cdEscape($s['site']) ?></code></td><td class="num"><?= number_format($s['requests']) ?></td><td class="num"><?= number_format($s['not_found']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>

        <section class="cd-card">
            <h3>IP đang chặn bởi công cụ này (<?= count($data['blocked']) ?>) · tường lửa: <?= cdEscape($data['firewall']) ?></h3>
            <?php if ($data['blocked'] === []): ?>
                <p class="cd-muted">Chưa có.</p>
            <?php else: ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= cdEscape($csrf) ?>">
                    <input type="hidden" name="vps_id" value="<?= cdEscape($selectedVpsId) ?>">
                    <input type="hidden" name="window" value="<?= $window ?>">
                    <div class="cd-vps-grid">
                        <?php foreach ($data['blocked'] as $b): ?>
                            <label class="cd-vps-item"><input type="checkbox" name="ips[]" value="<?= cdEscape($b) ?>"> <code><?= cdEscape($b) ?></code></label>
                        <?php endforeach; ?>
                    </div>
                    <button type="submit" name="action" value="unblock">Gỡ chặn mục đã chọn</button>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<script>
// Thao tác gửi form (Kiểm tra lại, Chặn IP, Gỡ chặn, Khởi động lại PHP-FPM) chạy qua SSH và có thể mất
// vài chục giây: hiện thanh tiến trình cố định trên đầu trang kèm thời gian đã chạy.
(function () {
    const labels = {
        diagnose: ['Đang kiểm tra lại VPS', 'SSH vào VPS, lấy mẫu CPU 2 giây, đọc log và MySQL', 60],
        block: ['Đang chặn IP', 'kiểm tra lại whitelist trên VPS, thêm luật tường lửa, ngắt kết nối, rồi chẩn đoán lại', 90],
        unblock: ['Đang gỡ chặn IP', 'xoá luật tường lửa rồi chẩn đoán lại', 75],
        kill_process: ['Đang dừng tiến trình', 'kiểm tra lại đúng tiến trình, gửi tín hiệu dừng, rồi chẩn đoán lại', 80],
        renice: ['Đang giảm ưu tiên tiến trình', 'kiểm tra lại đúng tiến trình, giảm ưu tiên, rồi chẩn đoán lại', 75],
        wp_cron: ['Đang chuyển wp-cron sang cron hệ thống', 'sao lưu và sửa wp-config.php, thêm lịch cron, rồi chẩn đoán lại', 80],
        wp_cron_undo: ['Đang hoàn tác wp-cron', 'trả lại wp-config.php, xoá lịch cron, rồi chẩn đoán lại', 80],
        kill_query: ['Đang dừng truy vấn MySQL', 'kiểm tra lại đúng truy vấn, dừng, rồi chẩn đoán lại', 75],
        block_bots: ['Đang chặn bot', 'ghi luật nginx, kiểm tra cấu hình, reload, rồi chẩn đoán lại', 80],
        unblock_bots: ['Đang gỡ chặn bot', 'sửa luật nginx, kiểm tra cấu hình, reload, rồi chẩn đoán lại', 80],
        restart_php: ['Đang khởi động lại PHP-FPM', 'khởi động lại dịch vụ rồi chẩn đoán lại', 75],
    };
    document.querySelectorAll('form[method="post"]').forEach(function (form) {
        if (form.target === '_blank') { return; }
        form.addEventListener('submit', function (event) {
            const submitter = event.submitter;
            const action = submitter && submitter.name === 'action' ? submitter.value : (form.querySelector('input[name="action"]') || {}).value;
            const info = labels[action];
            if (!info) { return; }
            // Khoá nút sau khi trình duyệt đã lấy dữ liệu form (khoá ngay sẽ làm mất giá trị action của nút).
            setTimeout(function () { document.querySelectorAll('.cd-page button').forEach(function (b) { b.disabled = true; }); }, 0);
            const start = Date.now();
            const box = document.createElement('div');
            box.className = 'cd-busy';
            box.setAttribute('role', 'status');
            const title = document.createElement('div');
            const spinner = document.createElement('span');
            spinner.className = 'cd-spinner';
            const strong = document.createElement('b');
            strong.textContent = info[0];
            const detail = document.createElement('span');
            detail.className = 'cd-muted';
            detail.textContent = ' — ' + info[1] + '…';
            title.append(spinner, strong, detail);
            const progress = document.createElement('div');
            progress.className = 'cd-progress running';
            const bar = document.createElement('div');
            bar.className = 'cd-progress-bar';
            const fill = document.createElement('i');
            bar.appendChild(fill);
            const time = document.createElement('div');
            time.className = 'cd-muted';
            progress.append(bar, time);
            box.append(title, progress);
            document.body.appendChild(box);
            // Không biết chính xác tiến độ phía VPS: thanh tiến gần tới 95% theo thời gian dự kiến,
            // vạch sọc chạy liên tục cho biết trang vẫn đang chờ kết quả.
            function tick() {
                const seconds = Math.round((Date.now() - start) / 1000);
                fill.style.width = Math.min(95, Math.round(95 * (1 - Math.exp(-seconds / info[2])))) + '%';
                time.textContent = 'Đã chạy ' + Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0')
                    + (seconds > info[2] * 2 ? ' · lâu hơn bình thường, VPS có thể đang quá tải; vẫn đang chờ (tối đa 5 phút)' : ' · thường mất dưới ' + info[2] + ' giây');
            }
            tick();
            setInterval(tick, 1000);
        });
    });
    // Nút xem thông tin của khuyến nghị: chỉ đọc, kết quả hiện ngay dưới nút.
    document.querySelectorAll('.cd-inspect').forEach(function (button) {
        button.addEventListener('click', async function () {
            const box = button.closest('.cd-do');
            let output = box.querySelector('.cd-output');
            if (!output) {
                output = document.createElement('pre');
                output.className = 'cd-output';
                box.appendChild(output);
            }
            output.textContent = 'Đang lấy thông tin từ VPS…';
            button.disabled = true;
            const data = new FormData();
            data.append('action', 'inspect_json');
            data.append('csrf_token', <?= json_encode($csrf) ?>);
            data.append('vps_id', <?= json_encode($selectedVpsId, JSON_HEX_TAG) ?>);
            data.append('topic', button.dataset.topic);
            data.append('arg', button.dataset.arg);
            try {
                const response = await fetch(window.location.pathname, { method: 'POST', body: data, credentials: 'same-origin' });
                const result = await response.json();
                output.textContent = result.error ? 'Lỗi: ' + result.error : (result.text.trim() || 'Không có dữ liệu.');
            } catch (error) {
                output.textContent = 'Lỗi: không nhận được kết quả từ máy chủ công cụ.';
            } finally {
                button.disabled = false;
            }
        });
    });
    // Quay lại trang bằng nút Back (trang lấy từ bộ nhớ đệm): bỏ thanh chờ cũ.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) { return; }
        document.querySelectorAll('.cd-busy').forEach(function (n) { n.remove(); });
        document.querySelectorAll('.cd-page button').forEach(function (b) { b.disabled = false; });
    });
})();
</script>
<script>
(function () {
    const scanButton = document.getElementById('cd-scan');
    if (!scanButton) {
        return;
    }
    const csrf = <?= json_encode($csrf) ?>;
    const storageKey = 'cd_selected_vps';
    const boxes = Array.from(document.querySelectorAll('input.cd-vps'));
    const status = document.getElementById('cd-scan-status');
    const overview = document.getElementById('cd-overview');
    const body = document.getElementById('cd-body');
    let rows = [];

    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(saved)) { boxes.forEach(function (b) { b.checked = saved.indexOf(b.value) !== -1; }); }
    } catch (e) { /* bỏ qua */ }
    // Nhớ lựa chọn Song song giữa các lần mở trang.
    const concurrencySelect = document.getElementById('cd-concurrency');
    const savedConcurrency = localStorage.getItem('cd_concurrency');
    if (savedConcurrency !== null && concurrencySelect.querySelector('option[value="' + savedConcurrency + '"]')) {
        concurrencySelect.value = savedConcurrency;
    }
    concurrencySelect.addEventListener('change', function () { localStorage.setItem('cd_concurrency', this.value); });
    function saveSelection() {
        localStorage.setItem(storageKey, JSON.stringify(boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; })));
    }
    boxes.forEach(function (b) { b.addEventListener('change', saveSelection); });
    document.getElementById('cd-vps-filter').addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('.cd-vps-item').forEach(function (item) { item.hidden = q !== '' && item.dataset.search.indexOf(q) === -1; });
    });
    function setVisible(checked) {
        document.querySelectorAll('.cd-vps-item').forEach(function (item) { if (!item.hidden) { item.querySelector('input').checked = checked; } });
        saveSelection();
    }
    document.getElementById('cd-vps-all').addEventListener('click', function () { setVisible(true); });
    document.getElementById('cd-vps-none').addEventListener('click', function () { setVisible(false); });

    function el(tag, text, className) {
        const node = document.createElement(tag);
        if (text !== undefined && text !== null) { node.textContent = String(text); }
        if (className) { node.className = className; }
        return node;
    }
    function hidden(name, value) {
        const input = document.createElement('input');
        input.type = 'hidden'; input.name = name; input.value = value;
        return input;
    }
    const levelOrder = { high: 0, medium: 1, normal: 2, error: 3 };
    const levelBadge = { high: ['CPU cao', 'err'], medium: ['Khá cao', 'warn'], normal: ['Bình thường', 'on'], error: ['Lỗi', 'err'] };
    // VPS đang kiểm tra: vpsId → { label, start, controller }.
    const running = new Map();
    function asList(value) {
        if (Array.isArray(value)) { return value; }
        return value && typeof value === 'object' ? Object.values(value) : [];
    }
    function formatTime(ms) {
        const s = Math.max(0, Math.round(ms / 1000));
        return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    }
    function render() {
        rows.sort(function (a, b) { return (levelOrder[a.level] ?? 3) - (levelOrder[b.level] ?? 3) || (b.busy || 0) - (a.busy || 0); });
        body.replaceChildren();
        running.forEach(function (job) {
            const tr = el('tr');
            tr.appendChild(el('td', job.label, 'cd-muted'));
            const st = el('td');
            st.appendChild(el('span', null, 'cd-spinner'));
            st.appendChild(el('span', 'Đang kiểm tra', 'cd-muted'));
            tr.appendChild(st);
            const td = el('td', null, 'cd-muted');
            td.colSpan = 7;
            td.appendChild(document.createTextNode('Đã chạy '));
            const time = el('span', formatTime(Date.now() - job.start), 'cd-elapsed');
            time.dataset.start = String(job.start);
            td.appendChild(time);
            td.appendChild(document.createTextNode(' — đang SSH, lấy mẫu CPU và đọc log…'));
            tr.appendChild(td);
            body.appendChild(tr);
        });
        rows.forEach(function (r) {
            const tr = el('tr', null, r.level === 'high' ? 'hot' : '');
            tr.appendChild(el('td', r.label, 'cd-muted'));
            const st = el('td');
            const badge = levelBadge[r.level] || ['Không rõ', ''];
            st.appendChild(el('span', badge[0], 'cd-badge ' + badge[1]));
            tr.appendChild(st);
            if (r.level === 'error') {
                const td = el('td', r.error, 'cd-error');
                td.colSpan = 6;
                tr.appendChild(td);
            } else {
                tr.appendChild(el('td', r.busy + '%', 'num'));
                tr.appendChild(el('td', asList(r.load)[0] + ' / ' + r.nproc, 'num'));
                tr.appendChild(el('td', Number((r.mem || {}).available || 0).toLocaleString('vi-VN') + ' MB', 'num'));
                const causeCell = el('td');
                asList(r.causes).forEach(function (c) {
                    const line = el('div', (c.estimated ? '≈' : '') + c.share + '% ' + c.title, c.level === 'danger' ? 'cd-error' : '');
                    causeCell.appendChild(line);
                });
                if (asList(r.causes).length === 0) { causeCell.appendChild(el('div', '—', 'cd-muted')); }
                causeCell.appendChild(el('div', 'Ngốn nhất: ' + (r.top || '—'), 'cd-muted'));
                tr.appendChild(causeCell);
                tr.appendChild(el('td', r.suggested, 'num'));
                const f = el('td', null, 'cd-muted');
                asList(r.findings).forEach(function (t) { f.appendChild(el('div', '• ' + t)); });
                tr.appendChild(f);
            }
            const actionCell = el('td');
            const form = document.createElement('form');
            form.method = 'post'; form.target = '_blank';
            form.appendChild(hidden('csrf_token', csrf));
            form.appendChild(hidden('vps_id', r.vpsId));
            form.appendChild(hidden('window', document.getElementById('cd-window').value));
            form.appendChild(hidden('action', 'diagnose'));
            const button = el('button', 'Chi tiết & xử lý', 'small');
            button.type = 'submit';
            form.appendChild(button);
            actionCell.appendChild(form);
            tr.appendChild(actionCell);
            body.appendChild(tr);
        });
    }

    const progress = document.getElementById('cd-progress');
    const progressFill = document.getElementById('cd-progress-fill');
    const progressText = document.getElementById('cd-progress-text');
    const progressTime = document.getElementById('cd-progress-time');
    const progressRunning = document.getElementById('cd-progress-running');
    const stopButton = document.getElementById('cd-stop');
    const REQUEST_TIMEOUT = 240000; // máy chủ giới hạn 180 giây mỗi VPS
    let scan = null;

    function updateProgress() {
        if (!scan) { return; }
        const total = scan.total;
        const done = rows.length;
        const failed = rows.filter(function (r) { return r.level === 'error' && !r.stopped; }).length;
        const stopped = rows.filter(function (r) { return r.stopped; }).length;
        const waiting = scan.queue.length;
        const percent = total > 0 ? Math.round(done * 100 / total) : 0;
        progressFill.style.width = percent + '%';
        let text = 'Đã xong ' + done + ' / ' + total + ' VPS (' + percent + '%)';
        if (scan.active) {
            text += ' · đang chạy ' + running.size + ' · chờ ' + waiting;
        }
        if (failed > 0) { text += ' · lỗi ' + failed; }
        if (stopped > 0) { text += ' · dừng giữa chừng ' + stopped; }
        if (!scan.active && scan.stopped && done < total) { text += ' · chưa chạy ' + (total - done); }
        progressText.textContent = text;
        const elapsed = Date.now() - scan.start;
        let time = (scan.active ? 'Đã chạy ' : 'Tổng thời gian ') + formatTime(elapsed);
        if (scan.active && done > 0 && done < total) {
            time += ' · còn khoảng ' + formatTime(elapsed / done * (total - done));
        }
        progressTime.textContent = time;
        const names = [];
        running.forEach(function (job) { names.push(job.ip + ' (' + formatTime(Date.now() - job.start) + ')'); });
        progressRunning.textContent = names.length > 0 ? 'Đang kiểm tra: ' + names.join(', ') : '';
        document.querySelectorAll('.cd-elapsed').forEach(function (node) {
            node.textContent = formatTime(Date.now() - parseInt(node.dataset.start, 10));
        });
        document.title = scan.active ? '(' + done + '/' + total + ') Kiểm tra CPU cao' : 'Kiểm tra CPU cao';
    }

    stopButton.addEventListener('click', function () {
        if (!scan || !scan.active) { return; }
        scan.stopped = true;
        scan.queue.length = 0;
        running.forEach(function (job) { job.controller.abort(); });
        status.textContent = 'Đang dừng…';
    });
    window.addEventListener('beforeunload', function (event) {
        if (scan && scan.active) { event.preventDefault(); event.returnValue = ''; }
    });

    scanButton.addEventListener('click', async function () {
        const selected = boxes.filter(function (b) { return b.checked; });
        if (selected.length === 0) { status.textContent = 'Hãy chọn ít nhất một VPS.'; return; }
        // 0 = chạy tất cả VPS đã chọn cùng lúc.
        const chosen = parseInt(concurrencySelect.value, 10);
        const concurrency = chosen === 0 ? selected.length : (chosen || 4);
        // Máy chủ công cụ có thể xếp hàng bớt request khi chạy rất nhiều cùng lúc: nới thời gian chờ tương ứng.
        const timeout = REQUEST_TIMEOUT * Math.max(1, Math.ceil(Math.min(concurrency, selected.length) / 8));
        const windowMinutes = document.getElementById('cd-window').value;
        rows = [];
        running.clear();
        overview.hidden = false;
        scanButton.disabled = true;
        stopButton.hidden = false;
        status.textContent = '';
        scan = { total: selected.length, queue: selected.slice(), start: Date.now(), active: true, stopped: false };
        progress.hidden = false;
        progress.className = 'cd-progress running';
        updateProgress();
        const ticker = setInterval(updateProgress, 1000);
        async function worker() {
            while (scan.queue.length > 0) {
                const box = scan.queue.shift();
                const job = { label: box.dataset.label, ip: box.dataset.ip, start: Date.now(), controller: new AbortController() };
                running.set(box.value, job);
                try { render(); updateProgress(); } catch (e) { console.error('Lỗi hiển thị', e); }
                const timer = setTimeout(function () { job.timedOut = true; job.controller.abort(); }, timeout);
                const data = new FormData();
                data.append('csrf_token', csrf);
                data.append('action', 'overview_json');
                data.append('vps_id', box.value);
                data.append('window', windowMinutes);
                let row;
                try {
                    const response = await fetch(window.location.pathname, { method: 'POST', body: data, credentials: 'same-origin', signal: job.controller.signal });
                    const json = JSON.parse(await response.text());
                    if (json.error) { throw new Error(json.error); }
                    row = json;
                } catch (e) {
                    const message = e.name === 'AbortError'
                        ? (job.timedOut ? 'Quá ' + (timeout / 1000) + ' giây không có kết quả.' : 'Đã dừng.')
                        : e.message;
                    row = { level: 'error', error: message, stopped: e.name === 'AbortError' && !job.timedOut };
                } finally {
                    clearTimeout(timer);
                }
                running.delete(box.value);
                row.vpsId = box.value;
                row.label = box.dataset.label;
                rows.push(row);
                // Lỗi hiển thị không được làm dừng worker: các VPS còn trong hàng đợi vẫn phải chạy tiếp.
                try { render(); updateProgress(); } catch (e) { console.error('Lỗi hiển thị kết quả', row, e); }
            }
        }
        const workers = [];
        for (let i = 0; i < Math.min(concurrency, selected.length); i++) { workers.push(worker()); }
        await Promise.allSettled(workers);
        clearInterval(ticker);
        scan.active = false;
        scanButton.disabled = false;
        stopButton.hidden = true;
        progress.className = 'cd-progress ' + (scan.stopped ? 'stopped' : 'done');
        updateProgress();
        const high = rows.filter(function (r) { return r.level === 'high' || r.level === 'medium'; }).length;
        status.textContent = (scan.stopped ? 'Đã dừng sau ' + rows.length + ' / ' + scan.total : 'Xong ' + scan.total) + ' VPS: ' + high + ' VPS CPU cao.';
    });
})();
</script>
<?php if ($authenticated && $analysis === null): ?>
<script>
// Theo dõi CPU: lưu danh sách VPS đang tick, và tự làm mới bảng theo dõi mỗi phút (không tải lại cả trang).
(function () {
    const section = document.getElementById('cm-section');
    if (!section) { return; }
    const form = document.getElementById('cm-config');
    form.addEventListener('submit', function (event) {
        const ips = Array.from(document.querySelectorAll('.cd-vps:checked')).map(function (c) { return c.dataset.ip; });
        document.getElementById('cm-vps').value = ips.join(',');
        if (form.querySelector('input[name="monitor_scope"]:checked').value === 'selected' && ips.length === 0) {
            event.preventDefault();
            alert('Hãy tick các VPS cần theo dõi ở danh sách "Chọn VPS cần kiểm tra" phía trên.');
        }
    });
    const tick = document.getElementById('cm-tick');
    if (tick) {
        tick.addEventListener('click', function () {
            const ips = <?= json_encode($cmConfig['vps']) ?>;
            document.querySelectorAll('.cd-vps').forEach(function (c) { c.checked = ips.indexOf(c.dataset.ip) !== -1; });
            const grid = document.querySelector('.cd-vps-grid');
            if (grid) { grid.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
        });
    }
    function refreshMonitor(force) {
        const body = document.getElementById('cm-body');
        const stop = document.getElementById('cd-stop');
        // Không làm mới khi đang mở xem chi tiết cảnh báo hay đang quét VPS.
        if (!force && (document.hidden || body.querySelector('details[open]') || (stop && !stop.hidden))) { return; }
        fetch(location.pathname, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const fresh = doc.getElementById('cm-body');
            const updated = doc.getElementById('cm-updated');
            if (fresh) { body.innerHTML = fresh.innerHTML; }
            if (updated) { document.getElementById('cm-updated').textContent = updated.textContent; }
        }).catch(function () {});
    }
    setInterval(refreshMonitor, 60000);

    // Hẹn giờ chạy theo dõi từ trình duyệt: gọi máy chủ chạy cpu_monitor_run.php ở nền mỗi 5 phút.
    // Máy chủ tự bỏ qua nếu lần trước còn chạy hoặc mới chạy chưa đủ 5 phút (mở nhiều tab, đã có Task Scheduler).
    const auto = document.getElementById('cm-auto');
    const runButton = document.getElementById('cm-run');
    const statusText = document.getElementById('cm-tick-status');
    const csrf = <?= json_encode($csrf) ?>;
    let timer = null;
    let nextAt = 0;
    let runningSince = 0;
    let wasRunning = false;
    auto.checked = localStorage.getItem('cm_auto') !== '0';

    function clock(seconds) {
        seconds = Math.max(0, Math.round(seconds));
        return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
    }
    function render() {
        const now = Date.now();
        if (runningSince) {
            statusText.innerHTML = '<span class="cd-spinner"></span>Đang chạy theo dõi… ' + clock((now - runningSince) / 1000);
        } else if (auto.checked && nextAt) {
            statusText.textContent = 'Lần chạy tới sau ' + clock((nextAt - now) / 1000);
        } else if (!auto.checked) {
            statusText.textContent = 'Không tự chạy từ trình duyệt.';
        }
    }
    function schedule(seconds, poll) {
        clearTimeout(timer);
        timer = setTimeout(function () { runTick(poll ? "poll" : false); }, Math.max(5, seconds) * 1000);
    }
    function runTick(force) {
        // force: bấm Chạy ngay; 'poll': đang chờ lần chạy xong (chạy cả khi tắt tự chạy).
        if (force === false && !auto.checked) { return; }
        const data = new FormData();
        data.append('action', 'monitor_tick');
        data.append('csrf_token', csrf);
        if (force === true) { data.append('force', '1'); }
        runButton.disabled = true;
        fetch(location.pathname, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                const running = res.state === 'started' || res.state === 'running';
                if (running) {
                    runningSince = runningSince || (res.state === 'started' ? Date.now() : Date.now() - Math.max(0, res.now - res.start) * 1000);
                    wasRunning = true;
                    schedule(10, true);
                } else {
                    runningSince = 0;
                    nextAt = Date.now() + (res.next || 300) * 1000;
                    if (wasRunning) {
                        // Vừa chạy xong: cập nhật bảng và dòng "Lần chạy cuối".
                        wasRunning = false;
                        const stale = document.getElementById('cm-stale');
                        if (stale) { stale.hidden = true; }
                        const last = document.getElementById('cm-last');
                        if (last) { last.textContent = 'Lần chạy cuối lúc ' + new Date(res.end * 1000).toLocaleTimeString('vi-VN') + ': ' + res.message; }
                        refreshMonitor(true);
                    }
                    if (auto.checked) { schedule(res.next || 300); }
                }
                if (res.state === 'disabled') {
                    statusText.textContent = 'Theo dõi đang tắt trong Cài đặt theo dõi.';
                    nextAt = 0;
                } else if (res.state === 'error') {
                    statusText.textContent = 'Lỗi: ' + res.error;
                    nextAt = 0;
                    if (auto.checked) { schedule(60); }
                } else {
                    render();
                }
            })
            .catch(function () {
                statusText.textContent = 'Không gọi được máy chủ, thử lại sau 1 phút.';
                if (auto.checked) { schedule(60); }
            })
            .finally(function () { runButton.disabled = false; });
    }
    setInterval(function () { if (!statusText.textContent.startsWith('Lỗi') && !statusText.textContent.startsWith('Theo dõi đang tắt')) { render(); } }, 1000);
    auto.addEventListener('change', function () {
        localStorage.setItem('cm_auto', auto.checked ? '1' : '0');
        clearTimeout(timer);
        nextAt = 0;
        render();
        if (auto.checked) { runTick(false); }
    });
    runButton.addEventListener('click', function () { runTick(true); });
    render();
    runTick(false);
})();
</script>
<?php endif; ?>
</body>
</html>
