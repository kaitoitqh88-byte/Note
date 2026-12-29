<?php

declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

use phpseclib3\Net\SSH2;

require_once __DIR__ . '/WebshellScanner.php';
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

session_set_cookie_params(['httponly' => true, 'secure' => $isHttps, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['ws_csrf'])) {
    $_SESSION['ws_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
$authenticated = !empty($_SESSION['ws_authenticated'])
    && (int) ($_SESSION['ws_authenticated_at'] ?? 0) > time() - 3600
    && $passwordConfigured && $secureConnection;
if (!$authenticated) {
    unset($_SESSION['ws_authenticated'], $_SESSION['ws_authenticated_at']);
}

function wsEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function wsLoadVpsList(string $file): array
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

function wsConnect(array $vps, int $timeout): SSH2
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
    $ssh->setTimeout($timeout);
    if (!\SshAuthPause::login($ssh, $username, $password, 'webshell_scanner')) {
        throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function wsRun(SSH2 $ssh, string $script): string
{
    $output = $ssh->exec('printf %s ' . WebshellScanner::shellQuote(base64_encode($script)) . ' | base64 -d | bash');
    if (!is_string($output)) {
        throw new RuntimeException('Không nhận được kết quả từ VPS.');
    }
    if ($ssh->isTimeout()) {
        throw new RuntimeException('VPS phản hồi quá lâu (timeout).');
    }

    return $output;
}

/** Đẩy dữ liệu lớn lên VPS theo từng phần (lệnh SSH bị giới hạn độ dài một tham số ~128KB). */
function wsUpload(SSH2 $ssh, string $data): string
{
    $path = WebshellScanner::newUploadPath();
    $ssh->exec('umask 077; mkdir -p ' . WebshellScanner::shellQuote(WebshellScanner::JOB_ROOT) . ' && : > ' . WebshellScanner::shellQuote($path));
    foreach (str_split(base64_encode($data), WebshellScanner::UPLOAD_CHUNK) as $chunk) {
        $ssh->exec('printf %s ' . WebshellScanner::shellQuote($chunk) . ' >> ' . WebshellScanner::shellQuote($path));
        if ($ssh->isTimeout()) {
            throw new RuntimeException('VPS phản hồi quá lâu khi tải nội dung lên.');
        }
    }

    return $path;
}

/** Đọc file trên VPS rồi tính bản đã làm sạch. */
function wsCleanPlan(SSH2 $ssh, string $path): array
{
    $fetch = WebshellScanner::parseFetch(wsRun($ssh, WebshellScanner::buildFetchScript($path)));
    if ($fetch['error'] !== '') {
        throw new RuntimeException($fetch['error']);
    }
    $clean = WebshellScanner::cleanContent((string) $fetch['body'], $path);

    return [$fetch, $clean];
}

$vpsList = [];
$message = '';
$error = '';
try {
    $vpsList = wsLoadVpsList(__DIR__ . '/vps.json');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
$action = (string) ($_POST['action'] ?? '');
$jsonActions = ['start_json', 'poll_json', 'cancel_json', 'preview_json', 'quarantine_json', 'restore_json', 'delete_json', 'purge_json', 'clean_preview_json', 'clean_json'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, $jsonActions, true)) {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!hash_equals((string) $_SESSION['ws_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $respond(['error' => 'Phiên không hợp lệ. Hãy tải lại trang.']);
    }
    if (!$authenticated) {
        $respond(['error' => 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang.']);
    }
    $vpsId = (string) ($_POST['vps_id'] ?? '');
    if ($vpsId === '' || !ctype_digit($vpsId) || !is_array($vpsList[(int) $vpsId] ?? null)) {
        $respond(['error' => $error !== '' ? $error : 'VPS không hợp lệ.']);
    }
    session_write_close();
    $vps = $vpsList[(int) $vpsId];
    try {
        if ($action === 'start_json') {
            // Khởi chạy quét nền trên VPS rồi trả về ngay; trình duyệt sẽ hỏi tiến độ bằng poll_json.
            set_time_limit(90);
            $job = WebshellScanner::newJobId();
            $r = WebshellScanner::parseJobOutput(wsRun(wsConnect($vps, 60), WebshellScanner::buildStartScript((int) ($_POST['days'] ?? 0), $job)));
            if ($r['error'] !== '') {
                throw new RuntimeException($r['error']);
            }
            if ($r['busy'] !== '') {
                $respond(['vps_id' => $vpsId, 'job' => $r['busy'], 'attached' => true]);
            }
            if ($r['started'] !== $job) {
                throw new RuntimeException('Không khởi chạy được lượt quét trên VPS.');
            }
            $respond(['vps_id' => $vpsId, 'job' => $job, 'attached' => false]);
        }
        if ($action === 'poll_json') {
            set_time_limit(90);
            $job = (string) ($_POST['job'] ?? '');
            $known = (int) ($_POST['known_size'] ?? -1);
            $r = WebshellScanner::parseJobOutput(wsRun(wsConnect($vps, 60), WebshellScanner::buildPollScript($job, $known)));
            if ($r['error'] !== '') {
                throw new RuntimeException($r['error']);
            }
            if (!$r['polled']) {
                throw new RuntimeException('Không đọc được tiến độ quét.');
            }
            $payload = [
                'vps_id' => $vpsId, 'job' => $job, 'running' => $r['running'], 'size' => $r['size'],
                'progress' => ['done' => $r['done_sites'], 'total' => $r['total_sites'], 'current' => $r['current']],
                'changed' => $r['output'] !== null,
            ];
            if ($r['output'] !== null) {
                $data = WebshellScanner::parseScan(WebshellScanner::completeLines($r['output'], $r['running']));
                if ($data['error'] !== '') {
                    throw new RuntimeException($data['error']);
                }
                if (!$r['running'] && !$data['complete']) {
                    throw new RuntimeException('Lượt quét đã dừng giữa chừng (VPS khởi động lại hoặc tiến trình bị tắt).');
                }
                $analysis = WebshellScanner::analyze($data);
                $payload += [
                    'complete' => $data['complete'], 'level' => $analysis['level'], 'counts' => $analysis['counts'],
                    'scanned' => $data['files'], 'site_count' => $data['total_sites'], 'sites' => $analysis['sites'],
                    'files' => $analysis['files'], 'batches' => $data['batches'],
                ];
            }
            $respond($payload);
        }
        if ($action === 'cancel_json') {
            set_time_limit(90);
            $r = WebshellScanner::parseActionOutput(wsRun(wsConnect($vps, 60), WebshellScanner::buildCancelScript((string) ($_POST['job'] ?? ''))));
            $respond(['vps_id' => $vpsId, 'cancelled' => $r['done']]);
        }
        if ($action === 'preview_json') {
            set_time_limit(120);
            $preview = WebshellScanner::parsePreview(wsRun(wsConnect($vps, 60), WebshellScanner::buildPreviewScript((string) ($_POST['path'] ?? ''))));
            if ($preview['error'] !== '') {
                throw new RuntimeException($preview['error']);
            }
            $respond(['vps_id' => $vpsId, 'preview' => $preview]);
        }
        if ($action === 'quarantine_json') {
            set_time_limit(600);
            $paths = array_map('strval', (array) ($_POST['paths'] ?? []));
            $result = WebshellScanner::parseActionOutput(wsRun(wsConnect($vps, 540), WebshellScanner::buildQuarantineScript($paths)));
            if ($result['error'] !== '') {
                throw new RuntimeException($result['error']);
            }
            $respond(['vps_id' => $vpsId, 'result' => $result]);
        }
        if ($action === 'delete_json') {
            set_time_limit(600);
            $paths = array_map('strval', (array) ($_POST['paths'] ?? []));
            $result = WebshellScanner::parseActionOutput(wsRun(wsConnect($vps, 540), WebshellScanner::buildDeleteScript($paths)));
            if ($result['error'] !== '') {
                throw new RuntimeException($result['error']);
            }
            $respond(['vps_id' => $vpsId, 'result' => $result]);
        }
        if ($action === 'purge_json') {
            set_time_limit(120);
            $result = WebshellScanner::parseActionOutput(wsRun(wsConnect($vps, 90), WebshellScanner::buildPurgeScript((string) ($_POST['batch'] ?? ''))));
            if ($result['error'] !== '') {
                throw new RuntimeException($result['error']);
            }
            $respond(['vps_id' => $vpsId, 'purged' => $result['done']]);
        }
        if ($action === 'clean_preview_json') {
            set_time_limit(180);
            $path = (string) ($_POST['path'] ?? '');
            [$fetch, $clean] = wsCleanPlan(wsConnect($vps, 120), $path);
            $respond(['vps_id' => $vpsId, 'path' => $path, 'sha256' => $fetch['sha256'], 'stat' => $fetch['stat'],
                'size_after' => strlen($clean['content']), 'removed' => $clean['removed'], 'residual' => $clean['residual'],
                'only_malware' => $clean['only_malware'], 'cleanable' => $clean['error'] === '' && $clean['changed'], 'message' => $clean['error']]);
        }
        if ($action === 'clean_json') {
            set_time_limit(300);
            $path = (string) ($_POST['path'] ?? '');
            $expected = (string) ($_POST['sha256'] ?? '');
            $ssh = wsConnect($vps, 240);
            // Tính lại trên máy chủ công cụ, không nhận nội dung từ trình duyệt.
            [$fetch, $clean] = wsCleanPlan($ssh, $path);
            if (!hash_equals($fetch['sha256'], $expected)) {
                throw new RuntimeException('File đã thay đổi kể từ lúc xem trước. Hãy bấm Làm sạch lại.');
            }
            if ($clean['error'] !== '' || !$clean['changed']) {
                throw new RuntimeException($clean['error'] !== '' ? $clean['error'] : 'Không có gì để làm sạch.');
            }
            $upload = wsUpload($ssh, $clean['content']);
            $script = WebshellScanner::buildCleanWriteScript($path, $fetch['sha256'], $upload, hash('sha256', $clean['content']));
            $result = WebshellScanner::parseActionOutput(wsRun($ssh, $script));
            if ($result['error'] !== '') {
                throw new RuntimeException($result['error']);
            }
            $respond(['vps_id' => $vpsId, 'result' => $result, 'removed' => count($clean['removed'])]);
        }
        if ($action === 'restore_json') {
            set_time_limit(600);
            $result = WebshellScanner::parseActionOutput(wsRun(wsConnect($vps, 540), WebshellScanner::buildRestoreScript((string) ($_POST['batch'] ?? ''))));
            if ($result['error'] !== '') {
                throw new RuntimeException($result['error']);
            }
            $respond(['vps_id' => $vpsId, 'result' => $result]);
        }
    } catch (Throwable $exception) {
        $respond(['vps_id' => $vpsId, 'error' => $exception->getMessage()]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$passwordConfigured) {
        $error = 'Công cụ chưa bật. Hãy cấu hình VPS_DNS_TOOL_PASSWORD dài ít nhất 16 ký tự trong .env.';
    } elseif (!$secureConnection) {
        $error = 'Hãy truy cập bằng HTTPS trước khi đăng nhập.';
    } elseif (!hash_equals((string) $_SESSION['ws_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        $lockoutUntil = (int) ($_SESSION['ws_lockout_until'] ?? 0);
        if ($lockoutUntil > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $attempts = (int) ($_SESSION['ws_failed_attempts'] ?? 0) + 1;
            $_SESSION['ws_failed_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['ws_lockout_until'] = time() + 900;
                unset($_SESSION['ws_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            } else {
                $error = 'Mật khẩu không đúng.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['ws_authenticated'] = true;
            $_SESSION['ws_authenticated_at'] = time();
            $_SESSION['ws_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['ws_failed_attempts'], $_SESSION['ws_lockout_until']);
            $authenticated = true;
            $message = 'Đăng nhập thành công.';
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['ws_authenticated'], $_SESSION['ws_authenticated_at']);
        $_SESSION['ws_csrf'] = bin2hex(random_bytes(32));
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    }
}

$csrf = (string) $_SESSION['ws_csrf'];
$currentPage = 'webshell_scanner';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quét webshell</title>
    <style>
        .ws-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .ws-card { max-width: 1400px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .ws-page h1, .ws-page h2, .ws-page h3, .ws-page p, .ws-page label, .ws-page li { color: #fff; }
        .ws-page input, .ws-page select { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .ws-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .ws-page button.danger { background: #8c2525; border-color: #e27d7d; }
        .ws-page button.small { padding: 4px 9px; margin: 0 4px 0 0; }
        .ws-page button:disabled { opacity: .5; cursor: default; }
        .ws-table { width: 100%; margin-top: 12px; border-collapse: collapse; font-size: 14px; }
        .ws-table th, .ws-table td { padding: 6px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; }
        .ws-table td.num, .ws-table th.num { text-align: right; font-variant-numeric: tabular-nums; }
        .ws-table tr.hot td { background: #2a1d1d; }
        .ws-page code { color: #cfe9d5; overflow-wrap: anywhere; }
        .ws-muted { color: #9fb3a5 !important; font-size: 13px; }
        .ws-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .ws-message { color: #a4ffb2 !important; white-space: pre-wrap; }
        .ws-error { color: #ff9a9a !important; white-space: pre-wrap; }
        .ws-row { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; }
        .ws-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; background: #2f3d33; white-space: nowrap; }
        .ws-badge.on { background: #255a37; }
        .ws-badge.warn { background: #6b4b12; }
        .ws-badge.err { background: #6b1f1f; }
        .ws-vps-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 4px 12px; max-height: 260px; overflow-y: auto; margin: 10px 0; padding: 10px; border: 1px solid #39483d; border-radius: 6px; }
        .ws-vps-item { font-size: 14px; cursor: pointer; }
        .ws-vps-item[hidden] { display: none; }
        .ws-match { display: block; max-width: 520px; font-size: 12px; color: #ffd6a8 !important; }
        .ws-preview { max-height: 420px; overflow: auto; padding: 10px; font-size: 12px; white-space: pre-wrap; overflow-wrap: anywhere; color: #e8e8e8; background: #0b0f0b; border: 1px solid #39483d; border-radius: 6px; }
        .ws-log li { font-size: 13px; }
        .ws-removed { max-height: 160px; margin: 4px 0 10px; color: #ffb4b4; border-color: #6b1f1f; }
        .ws-bar { width: 150px; height: 8px; margin-top: 4px; border-radius: 4px; background: #2f3d33; overflow: hidden; }
        .ws-bar span { display: block; height: 100%; background: #69b57d; }
        @media (max-width: 768px) { .ws-page { margin-left: 0; padding: 16px; } .ws-table { display: block; overflow-x: auto; } }
    </style>
</head>
<body>
<main class="ws-page">
    <section class="ws-card">
        <h1>Quét webshell các website</h1>
        <p>Quét file PHP trong <code><?= wsEscape(WebshellScanner::WEB_ROOT) ?></code> của từng VPS theo các dấu hiệu webshell đã biết
            (PHAR ngụy trang, eval mã hoá, chạy lệnh từ request, tên shell quen thuộc…), PHP trong thư mục <code>uploads</code>,
            file PHP lạ ở thư mục gốc WordPress và cấu hình <code>auto_prepend_file</code>.</p>
        <div class="ws-note">Quét chỉ đọc, chạy ưu tiên thấp (nice/ionice). Kết quả là gợi ý: hãy bấm “Xem” để kiểm tra nội dung trước khi xử lý.
            <ul>
                <li><b>Cách ly</b>: chuyển file vào <code><?= wsEscape(WebshellScanner::QUARANTINE_ROOT) ?>/&lt;ngày-giờ&gt;/</code>, có thể khôi phục.</li>
                <li><b>Làm sạch</b>: dành cho file hợp lệ bị chèn mã độc. Gỡ các câu lệnh độc (xem trước từng đoạn bị gỡ), kiểm tra cú pháp PHP,
                    lưu bản gốc vào kho cách ly để khôi phục, tự trả lại bản gốc nếu trang chủ lỗi 5xx sau khi sửa.</li>
                <li><b>Xoá vĩnh viễn</b>: xoá hẳn file (chỉ ghi nhật ký vào <code>DELETED.log</code>), không khôi phục được. Dùng cho webshell nguyên khối đã kiểm tra.</li>
            </ul>
            Mỗi thao tác đều so mã HTTP trang chủ trước/sau.</div>

        <?php if (!$passwordConfigured): ?>
            <p class="ws-error">Công cụ chưa bật. Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="ws-error">Hãy truy cập bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="ws-error">Không tìm thấy <code>vendor/autoload.php</code>; SSH chưa khả dụng.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= wsEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php else: ?>
            <div class="ws-row" style="justify-content: space-between">
                <h2 style="margin: 0">Chọn VPS cần quét</h2>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= wsEscape($csrf) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Đăng xuất</button>
                </form>
            </div>
            <div class="ws-row">
                <input type="search" id="ws-vps-filter" placeholder="Lọc theo IP hoặc tên VPS" style="min-width: 260px">
                <button type="button" class="small" id="ws-vps-all">Chọn tất cả</button>
                <button type="button" class="small" id="ws-vps-none">Bỏ chọn</button>
                <label for="ws-days" class="ws-muted">Phạm vi</label>
                <select id="ws-days">
                    <option value="0">Toàn bộ file</option>
                    <option value="1">File thay đổi 1 ngày qua</option>
                    <option value="7">File thay đổi 7 ngày qua</option>
                    <option value="30">File thay đổi 30 ngày qua</option>
                </select>
                <label for="ws-concurrency" class="ws-muted">Song song</label>
                <select id="ws-concurrency"><?php foreach ([1, 2, 3, 4] as $n): ?><option value="<?= $n ?>" <?= $n === 2 ? 'selected' : '' ?>><?= $n ?> VPS</option><?php endforeach; ?></select>
            </div>
            <div class="ws-vps-grid">
                <?php foreach ($vpsList as $index => $vps): ?>
                    <?php if (is_array($vps) && !empty($vps['ip'])): ?>
                        <?php $label = trim((string) ($vps['info'] ?? $vps['name'] ?? ''));
                        $label = ($label !== '' ? $label . ' - ' : '') . (string) $vps['ip']; ?>
                        <label class="ws-vps-item" data-search="<?= wsEscape(strtolower($label)) ?>">
                            <input type="checkbox" class="ws-vps" value="<?= (int) $index ?>" data-label="<?= wsEscape($label) ?>" data-ip="<?= wsEscape((string) $vps['ip']) ?>">
                            <?= wsEscape($label) ?>
                        </label>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <button type="button" id="ws-scan">Quét các VPS đã chọn</button>
            <span class="ws-muted" id="ws-scan-status"></span>
            <p class="ws-muted">Quét chạy nền trên VPS (ưu tiên thấp), mỗi VPS chỉ một lượt cùng lúc; trang này cập nhật tiến độ vài giây một lần.</p>
        <?php endif; ?>

        <?php if ($message !== ''): ?><p class="ws-message"><?= wsEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="ws-error"><?= wsEscape($error) ?></p><?php endif; ?>
    </section>

    <?php if ($authenticated): ?>
        <section class="ws-card" id="ws-overview" hidden>
            <div class="ws-row" style="justify-content: space-between">
                <h2 style="margin: 0">Tổng quan</h2>
                <button type="button" class="small danger" id="ws-cancel-all" hidden>Dừng tất cả</button>
            </div>
            <p class="ws-muted">Quét chạy nền trên từng VPS. Có thể đóng tab hoặc tải lại trang: công cụ sẽ tự theo dõi tiếp và hiện kết quả dần theo từng website.</p>
            <table class="ws-table">
                <thead><tr><th>VPS</th><th>Trạng thái</th><th>Tiến độ</th><th class="num">File đã quét</th><th class="num">Nguy hiểm</th><th class="num">Nghi vấn</th><th class="num">Thấp</th><th>Website bị nhiễm</th><th></th></tr></thead>
                <tbody id="ws-summary"></tbody>
            </table>
        </section>
        <div id="ws-details"></div>
        <section class="ws-card" id="ws-preview-card" hidden>
            <div class="ws-row" style="justify-content: space-between">
                <h3 style="margin: 0" id="ws-preview-title">Nội dung file</h3>
                <button type="button" class="small" id="ws-preview-close">Đóng</button>
            </div>
            <p class="ws-muted" id="ws-preview-meta"></p>
            <pre class="ws-preview" id="ws-preview-body"></pre>
        </section>
        <section class="ws-card" id="ws-clean-card" hidden>
            <div class="ws-row" style="justify-content: space-between">
                <h3 style="margin: 0" id="ws-clean-title">Làm sạch file</h3>
                <button type="button" class="small" id="ws-clean-close">Đóng</button>
            </div>
            <p class="ws-muted" id="ws-clean-meta"></p>
            <div id="ws-clean-body"></div>
            <button type="button" class="danger" id="ws-clean-apply" hidden>Áp dụng làm sạch</button>
            <span class="ws-muted" id="ws-clean-status"></span>
        </section>
    <?php endif; ?>
</main>
<script>
(function () {
    const scanButton = document.getElementById('ws-scan');
    if (!scanButton) {
        return;
    }
    const csrf = <?= json_encode($csrf) ?>;
    const storageKey = 'ws_selected_vps';
    const boxes = Array.from(document.querySelectorAll('input.ws-vps'));
    const status = document.getElementById('ws-scan-status');
    const overview = document.getElementById('ws-overview');
    const summary = document.getElementById('ws-summary');
    const details = document.getElementById('ws-details');
    const previewCard = document.getElementById('ws-preview-card');
    let results = {};

    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(saved)) { boxes.forEach(function (b) { b.checked = saved.indexOf(b.value) !== -1; }); }
    } catch (e) { /* bỏ qua */ }
    function saveSelection() {
        localStorage.setItem(storageKey, JSON.stringify(boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; })));
    }
    boxes.forEach(function (b) { b.addEventListener('change', saveSelection); });
    document.getElementById('ws-vps-filter').addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('.ws-vps-item').forEach(function (item) { item.hidden = q !== '' && item.dataset.search.indexOf(q) === -1; });
    });
    function setVisible(checked) {
        document.querySelectorAll('.ws-vps-item').forEach(function (item) { if (!item.hidden) { item.querySelector('input').checked = checked; } });
        saveSelection();
    }
    document.getElementById('ws-vps-all').addEventListener('click', function () { setVisible(true); });
    document.getElementById('ws-vps-none').addEventListener('click', function () { setVisible(false); });
    document.getElementById('ws-preview-close').addEventListener('click', function () { previewCard.hidden = true; });
    const cleanCard = document.getElementById('ws-clean-card');
    const cleanApply = document.getElementById('ws-clean-apply');
    const cleanStatus = document.getElementById('ws-clean-status');
    let cleanTarget = null;
    document.getElementById('ws-clean-close').addEventListener('click', function () { cleanCard.hidden = true; cleanTarget = null; });

    function el(tag, text, className) {
        const node = document.createElement(tag);
        if (text !== undefined && text !== null) { node.textContent = String(text); }
        if (className) { node.className = className; }
        return node;
    }
    async function post(fields) {
        const data = new FormData();
        data.append('csrf_token', csrf);
        Object.keys(fields).forEach(function (k) {
            const v = fields[k];
            if (Array.isArray(v)) { v.forEach(function (x) { data.append(k + '[]', x); }); } else { data.append(k, v); }
        });
        const response = await fetch(window.location.pathname, { method: 'POST', body: data, credentials: 'same-origin' });
        const text = await response.text();
        let json;
        try { json = JSON.parse(text); } catch (e) { throw new Error('Phản hồi không hợp lệ (HTTP ' + response.status + ').'); }
        if (json.error) { throw new Error(json.error); }
        return json;
    }
    function fmtTime(epoch) {
        if (!epoch) { return ''; }
        const d = new Date(epoch * 1000);
        return d.toLocaleString('vi-VN', { hour12: false });
    }
    function fmtSize(n) {
        return n >= 1024 ? (n / 1024).toFixed(1) + ' KB' : n + ' B';
    }
    const sevBadge = { high: ['Nguy hiểm', 'err'], medium: ['Nghi vấn', 'warn'], low: ['Thấp', ''] };
    const levelBadge = { high: ['Có webshell', 'err'], medium: ['Có file nghi vấn', 'warn'], clean: ['Sạch', 'on'], error: ['Lỗi', 'err'], running: ['Đang quét…', ''], starting: ['Đang khởi chạy…', ''] };
    const levelOrder = { high: 0, medium: 1, running: 2, starting: 3, clean: 4, error: 5 };

    function progressCell(r) {
        const td = el('td', null, 'ws-muted');
        const p = r.progress || { done: 0, total: 0, current: '' };
        if (r.level === 'running' || r.level === 'starting') {
            td.appendChild(el('div', r.level === 'starting' ? 'Đang khởi chạy…' : (p.total ? 'Site ' + p.done + ' / ' + p.total + (p.current ? ' · ' + p.current : '') : 'Đang chuẩn bị…')));
            const bar = el('div', null, 'ws-bar');
            const fill = el('span');
            fill.style.width = (p.total ? Math.round(p.done * 100 / p.total) : 0) + '%';
            bar.appendChild(fill);
            td.appendChild(bar);
        } else if (r.level !== 'error') {
            td.textContent = (r.site_count || p.total || 0) + ' site';
        }
        return td;
    }

    function renderSummary() {
        summary.replaceChildren();
        Object.values(results).sort(function (a, b) {
            return levelOrder[a.level] - levelOrder[b.level] || ((b.counts || {}).high || 0) - ((a.counts || {}).high || 0);
        }).forEach(function (r) {
            const tr = el('tr', null, (r.counts || {}).high > 0 ? 'hot' : '');
            tr.appendChild(el('td', r.label, 'ws-muted'));
            const st = el('td');
            let badge = levelBadge[r.level];
            if (r.level === 'running' && (r.counts || {}).high > 0) { badge = ['Đang quét · đã thấy webshell', 'err']; }
            st.appendChild(el('span', badge[0], 'ws-badge ' + badge[1]));
            tr.appendChild(st);
            if (r.level === 'error') {
                const td = el('td', r.error || '', 'ws-error');
                td.colSpan = 6;
                tr.appendChild(td);
            } else {
                tr.appendChild(progressCell(r));
                const c = r.counts || { high: 0, medium: 0, low: 0 };
                tr.appendChild(el('td', (r.scanned || 0).toLocaleString('vi-VN'), 'num'));
                tr.appendChild(el('td', c.high, 'num'));
                tr.appendChild(el('td', c.medium, 'num'));
                tr.appendChild(el('td', c.low, 'num'));
                const sitesTd = el('td');
                Object.keys(r.sites || {}).slice(0, 6).forEach(function (s) {
                    sitesTd.appendChild(el('code', s));
                    sitesTd.appendChild(el('span', ' ' + r.sites[s] + ' file  ', 'ws-muted'));
                });
                if (Object.keys(r.sites || {}).length > 6) { sitesTd.appendChild(el('span', '+' + (Object.keys(r.sites).length - 6) + ' site', 'ws-muted')); }
                tr.appendChild(sitesTd);
            }
            const act = el('td');
            if (r.level === 'running' && r.job) {
                const stop = el('button', 'Dừng', 'small danger'); stop.type = 'button';
                stop.addEventListener('click', function () { cancel(r); });
                act.appendChild(stop);
            }
            tr.appendChild(act);
            summary.appendChild(tr);
        });
        cancelAll.hidden = !Object.values(results).some(function (r) { return r.level === 'running'; });
    }

    async function preview(r, path) {
        previewCard.hidden = false;
        document.getElementById('ws-preview-title').textContent = r.ip + ' · ' + path;
        document.getElementById('ws-preview-meta').textContent = 'Đang tải…';
        document.getElementById('ws-preview-body').textContent = '';
        previewCard.scrollIntoView({ behavior: 'smooth' });
        try {
            const json = await post({ action: 'preview_json', vps_id: r.vpsId, path: path });
            const p = json.preview;
            document.getElementById('ws-preview-meta').textContent = fmtSize(p.stat.size) + ' · sửa ' + p.stat.mtime + ' · đổi trạng thái ' + p.stat.ctime
                + ' · ' + p.stat.owner + ' · quyền ' + p.stat.mode + ' · sha256 ' + p.sha256 + ' (hiển thị tối đa 6000 byte đầu)';
            document.getElementById('ws-preview-body').textContent = p.head;
        } catch (e) {
            document.getElementById('ws-preview-meta').textContent = e.message;
        }
    }

    function httpLog(r, res) {
        res.http.forEach(function (x) {
            r.log.unshift('Trang chủ ' + x.site + ': HTTP ' + x.before + ' → ' + x.after + (x.before !== x.after ? '  ⚠ khác trước, hãy kiểm tra site.' : ''));
        });
    }

    async function cleanPreview(r, f) {
        cleanTarget = null;
        cleanCard.hidden = false;
        cleanApply.hidden = true;
        cleanApply.disabled = false;
        cleanStatus.textContent = '';
        const body = document.getElementById('ws-clean-body');
        body.replaceChildren();
        document.getElementById('ws-clean-title').textContent = 'Làm sạch · ' + r.ip + ' · ' + f.path;
        document.getElementById('ws-clean-meta').textContent = 'Đang đọc file và phân tích…';
        cleanCard.scrollIntoView({ behavior: 'smooth' });
        try {
            const json = await post({ action: 'clean_preview_json', vps_id: r.vpsId, path: f.path });
            document.getElementById('ws-clean-meta').textContent = fmtSize(json.stat.size) + ' → ' + fmtSize(json.size_after)
                + ' · sửa ' + json.stat.mtime + ' · ' + json.stat.owner + ' · quyền ' + json.stat.mode + ' · sha256 ' + json.sha256;
            if (json.message) { body.appendChild(el('p', json.message, json.cleanable ? 'ws-message' : 'ws-error')); }
            if (json.removed.length > 0) {
                body.appendChild(el('p', 'Sẽ gỡ ' + json.removed.length + ' đoạn:'));
                json.removed.forEach(function (x) {
                    body.appendChild(el('div', 'Dòng ' + x.line + ' · ' + x.reason, 'ws-muted'));
                    body.appendChild(el('pre', x.text, 'ws-preview ws-removed'));
                });
            }
            if (json.residual.length > 0) {
                const ul = el('ul');
                json.residual.forEach(function (x) { ul.appendChild(el('li', 'Dòng ' + x.line + ': ' + x.reason, 'ws-error')); });
                body.appendChild(el('p', 'Dấu hiệu chưa gỡ được:', 'ws-error'));
                body.appendChild(ul);
            }
            if (json.cleanable) {
                cleanTarget = { r: r, f: f, sha256: json.sha256, count: json.removed.length };
                cleanApply.hidden = false;
            }
        } catch (e) {
            document.getElementById('ws-clean-meta').textContent = e.message;
        }
    }

    cleanApply.addEventListener('click', async function () {
        const t = cleanTarget;
        if (!t) { return; }
        if (!confirm('Gỡ ' + t.count + ' đoạn mã độc khỏi ' + t.f.path + ' trên ' + t.r.ip + '? Bản gốc được lưu vào kho cách ly để khôi phục.')) { return; }
        cleanApply.disabled = true;
        cleanStatus.textContent = 'Đang làm sạch…';
        try {
            const json = await post({ action: 'clean_json', vps_id: t.r.vpsId, path: t.f.path, sha256: t.sha256 });
            const res = json.result;
            const r = t.r;
            r.log = r.log || [];
            httpLog(r, res);
            res.failed.forEach(function (x) { r.log.unshift('Không làm sạch được ' + x[0] + ': ' + x[1]); });
            if (res.ok.length > 0) {
                r.log.unshift('Đã làm sạch ' + t.f.path + ' (gỡ ' + json.removed + ' đoạn, bản gốc ở đợt ' + res.batch + ').');
                r.files = r.files.filter(function (x) { return x.path !== t.f.path; });
                if (res.batch) { r.batches = [{ name: res.batch, count: 1, kind: 'clean' }].concat(r.batches || []); }
                cleanStatus.textContent = 'Đã làm sạch.';
                cleanTarget = null;
                cleanApply.hidden = true;
            } else {
                cleanStatus.textContent = res.failed.length > 0 ? res.failed[0][1] : 'Không làm sạch được.';
            }
            renderDetail(r);
        } catch (e) {
            cleanStatus.textContent = e.message;
            cleanApply.disabled = false;
        }
    });

    function renderDetail(r) {
        let card = document.getElementById('ws-detail-' + r.vpsId);
        if (!card) {
            card = el('section', null, 'ws-card');
            card.id = 'ws-detail-' + r.vpsId;
            details.appendChild(card);
        }
        card.replaceChildren();
        card.hidden = !(r.files && (r.files.length > 0 || (r.batches || []).length > 0));
        if (card.hidden) { return; }
        const head = el('div', null, 'ws-row');
        head.style.justifyContent = 'space-between';
        const h = el('h2', 'VPS ' + r.label);
        h.style.margin = '0';
        head.appendChild(h);
        card.appendChild(head);

        if (r.files.length > 0) {
            const filter = el('div', null, 'ws-row');
            const selHigh = el('button', 'Chọn file nguy hiểm', 'small'); selHigh.type = 'button';
            const selNone = el('button', 'Bỏ chọn', 'small'); selNone.type = 'button';
            filter.appendChild(selHigh); filter.appendChild(selNone);
            card.appendChild(filter);

            const table = el('table', null, 'ws-table');
            const thead = el('thead');
            const hr = el('tr');
            ['', 'Mức', 'Website', 'File', 'Dấu hiệu', 'Kích thước', 'Ngày sửa / đổi', ''].forEach(function (t) { hr.appendChild(el('th', t)); });
            thead.appendChild(hr);
            table.appendChild(thead);
            const tbody = el('tbody');
            const checks = [];
            r.files.forEach(function (f) {
                const tr = el('tr', null, f.severity === 'high' ? 'hot' : '');
                const c = el('td');
                if (f.quarantinable) {
                    const box = document.createElement('input');
                    box.type = 'checkbox'; box.value = f.path; box.dataset.sev = f.severity;
                    r.checked = r.checked || {};
                    box.checked = f.path in r.checked ? r.checked[f.path] : f.severity === 'high';
                    box.addEventListener('change', function () { r.checked[f.path] = box.checked; });
                    checks.push(box);
                    c.appendChild(box);
                }
                tr.appendChild(c);
                const sev = el('td');
                sev.appendChild(el('span', sevBadge[f.severity][0], 'ws-badge ' + sevBadge[f.severity][1]));
                tr.appendChild(sev);
                tr.appendChild(el('td', f.site));
                const fileTd = el('td');
                fileTd.appendChild(el('code', f.rel));
                tr.appendChild(fileTd);
                const why = el('td');
                f.reasons.forEach(function (t) { why.appendChild(el('div', t)); });
                if (f.match) { why.appendChild(el('code', f.match, 'ws-match')); }
                tr.appendChild(why);
                tr.appendChild(el('td', f.size ? fmtSize(f.size) : '', 'num'));
                const dates = el('td', null, 'ws-muted');
                dates.appendChild(el('div', fmtTime(f.mtime)));
                dates.appendChild(el('div', fmtTime(f.ctime)));
                tr.appendChild(dates);
                const act = el('td');
                const view = el('button', 'Xem', 'small'); view.type = 'button';
                view.addEventListener('click', function () { preview(r, f.path); });
                act.appendChild(view);
                const cl = el('button', 'Làm sạch', 'small'); cl.type = 'button';
                cl.title = 'Gỡ đoạn mã độc chèn vào file, giữ phần mã hợp lệ';
                cl.addEventListener('click', function () { cleanPreview(r, f); });
                act.appendChild(cl);
                tr.appendChild(act);
                tbody.appendChild(tr);
            });
            table.appendChild(tbody);
            card.appendChild(table);
            selHigh.addEventListener('click', function () { checks.forEach(function (b) { b.checked = b.dataset.sev === 'high'; r.checked[b.value] = b.checked; }); });
            selNone.addEventListener('click', function () { checks.forEach(function (b) { b.checked = false; r.checked[b.value] = false; }); });

            const q = el('button', 'Cách ly file đã chọn', 'danger'); q.type = 'button';
            const d = el('button', 'Xoá vĩnh viễn file đã chọn', 'danger'); d.type = 'button';
            const qStatus = el('span', '', 'ws-muted');
            card.appendChild(q); card.appendChild(d); card.appendChild(qStatus);
            async function removeSelected(mode) {
                const paths = checks.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
                if (paths.length === 0) { qStatus.textContent = 'Chưa chọn file nào.'; return; }
                if (mode === 'delete') {
                    const answer = prompt('XOÁ VĨNH VIỄN ' + paths.length + ' file trên ' + r.ip + ', không khôi phục được.\n'
                        + paths.slice(0, 8).join('\n') + (paths.length > 8 ? '\n…' : '') + '\n\nGõ XOA để xác nhận:');
                    if (answer === null || answer.trim().toUpperCase() !== 'XOA') { qStatus.textContent = 'Đã huỷ xoá.'; return; }
                } else if (!confirm('Chuyển ' + paths.length + ' file trên ' + r.ip + ' vào kho cách ly? File không bị xoá và có thể khôi phục.')) {
                    return;
                }
                q.disabled = true; d.disabled = true;
                qStatus.textContent = mode === 'delete' ? 'Đang xoá…' : 'Đang cách ly…';
                try {
                    const json = await post({ action: mode === 'delete' ? 'delete_json' : 'quarantine_json', vps_id: r.vpsId, paths: paths });
                    const res = json.result;
                    r.files = r.files.filter(function (f) { return res.ok.indexOf(f.path) === -1; });
                    r.log = r.log || [];
                    if (mode === 'delete') {
                        r.log.unshift('Đã xoá vĩnh viễn ' + res.ok.length + ' file.');
                    } else {
                        if (res.batch) { r.batches = [{ name: res.batch, count: res.ok.length, kind: 'quarantine' }].concat(r.batches || []); }
                        r.log.unshift('Đã cách ly ' + res.ok.length + ' file vào đợt ' + (res.batch || '—') + '.');
                    }
                    res.failed.forEach(function (x) { r.log.unshift('Không ' + (mode === 'delete' ? 'xoá' : 'cách ly') + ' được ' + x[0] + ': ' + x[1]); });
                    httpLog(r, res);
                    renderDetail(r);
                } catch (e) {
                    qStatus.textContent = e.message;
                    q.disabled = false; d.disabled = false;
                }
            }
            q.addEventListener('click', function () { removeSelected('move'); });
            d.addEventListener('click', function () { removeSelected('delete'); });
        }

        if ((r.log || []).length > 0) {
            const ul = el('ul', null, 'ws-log');
            r.log.forEach(function (t) { ul.appendChild(el('li', t, t.indexOf('⚠') !== -1 || t.indexOf('Không') === 0 ? 'ws-error' : 'ws-message')); });
            card.appendChild(ul);
        }

        if ((r.batches || []).length > 0) {
            card.appendChild(el('h3', 'Kho cách ly trên VPS này (file đã cách ly và bản gốc trước khi làm sạch)'));
            const t = el('table', null, 'ws-table');
            const tb = el('tbody');
            r.batches.forEach(function (b) {
                const tr = el('tr');
                tr.appendChild(el('td', b.name));
                tr.appendChild(el('td', b.kind === 'clean' ? 'Bản gốc trước khi làm sạch' : 'Cách ly'));
                tr.appendChild(el('td', b.count + ' file', 'ws-muted'));
                const td = el('td');
                const btn = el('button', 'Khôi phục đợt này', 'small'); btn.type = 'button';
                btn.addEventListener('click', async function () {
                    if (!confirm(b.kind === 'clean'
                        ? 'Ghi đè bản đã làm sạch bằng bản gốc (còn mã độc) của đợt ' + b.name + ' trên ' + r.ip + '?'
                        : 'Đưa ' + b.count + ' file của đợt ' + b.name + ' về chỗ cũ trên ' + r.ip + '?')) { return; }
                    btn.disabled = true;
                    try {
                        const json = await post({ action: 'restore_json', vps_id: r.vpsId, batch: b.name });
                        const res = json.result;
                        r.log = r.log || [];
                        r.log.unshift('Đã khôi phục ' + res.ok.length + ' file của đợt ' + b.name + '.');
                        res.failed.forEach(function (x) { r.log.unshift('Không khôi phục được ' + x[0] + ': ' + x[1]); });
                        r.batches = r.batches.filter(function (x) { return x.name !== b.name || res.failed.length > 0; });
                        renderDetail(r);
                    } catch (e) {
                        btn.disabled = false;
                        alert(e.message);
                    }
                });
                td.appendChild(btn);
                const purge = el('button', 'Xoá vĩnh viễn', 'small danger'); purge.type = 'button';
                purge.addEventListener('click', async function () {
                    if (!confirm('Xoá vĩnh viễn đợt ' + b.name + ' (' + b.count + ' file) khỏi kho cách ly trên ' + r.ip + '? Không khôi phục được nữa.')) { return; }
                    purge.disabled = true;
                    try {
                        await post({ action: 'purge_json', vps_id: r.vpsId, batch: b.name });
                        r.log = r.log || [];
                        r.log.unshift('Đã xoá vĩnh viễn đợt ' + b.name + ' khỏi kho cách ly.');
                        r.batches = r.batches.filter(function (x) { return x.name !== b.name; });
                        renderDetail(r);
                    } catch (e) {
                        purge.disabled = false;
                        alert(e.message);
                    }
                });
                td.appendChild(purge);
                tr.appendChild(td);
                tb.appendChild(tr);
            });
            t.appendChild(tb);
            card.appendChild(t);
        }
    }

    const jobsKey = 'ws_jobs';
    const cancelAll = document.getElementById('ws-cancel-all');
    const sleep = function (ms) { return new Promise(function (res) { setTimeout(res, ms); }); };
    let polling = false;

    function saveJobs() {
        const jobs = {};
        Object.values(results).forEach(function (r) {
            if (r.job) { jobs[r.vpsId] = { job: r.job, label: r.label, ip: r.ip, done: r.level !== 'running' && r.level !== 'starting' }; }
        });
        localStorage.setItem(jobsKey, JSON.stringify(jobs));
    }

    // Chạy fn cho từng phần tử, tối đa `limit` request cùng lúc.
    async function pool(items, limit, fn) {
        const queue = items.slice();
        const workers = [];
        for (let i = 0; i < Math.min(limit, queue.length); i++) {
            workers.push((async function () { while (queue.length > 0) { await fn(queue.shift()); } })());
        }
        await Promise.all(workers);
    }

    function applyPoll(r, json) {
        r.progress = json.progress;
        r.size = json.size;
        if (json.changed) {
            ['counts', 'scanned', 'site_count', 'sites', 'files', 'batches'].forEach(function (k) { r[k] = json[k]; });
            r.analysisLevel = json.level;
            renderDetail(r);
        }
        r.level = json.running ? 'running' : (r.analysisLevel || 'clean');
    }

    async function pollOnce(r) {
        try {
            const json = await post({ action: 'poll_json', vps_id: r.vpsId, job: r.job, known_size: r.size === undefined ? -1 : r.size });
            applyPoll(r, json);
        } catch (e) {
            r.failures = (r.failures || 0) + 1;
            // Lỗi mạng/SSH tạm thời: thử lại vài lần trước khi báo lỗi.
            if (r.failures >= 4 || /Không còn lượt quét|dừng giữa chừng/.test(e.message)) {
                r.level = 'error';
                r.error = e.message;
            }
            return;
        }
        r.failures = 0;
    }

    async function pollLoop() {
        if (polling) { return; }
        polling = true;
        const concurrency = parseInt(document.getElementById('ws-concurrency').value, 10) || 2;
        while (true) {
            const active = Object.values(results).filter(function (r) { return r.level === 'running' && r.job; });
            if (active.length === 0) { break; }
            await pool(active, Math.max(concurrency, 2), pollOnce);
            renderSummary();
            saveJobs();
            const done = Object.values(results).filter(function (r) { return r.level !== 'running' && r.level !== 'starting'; }).length;
            status.textContent = 'Đã xong ' + done + ' / ' + Object.keys(results).length + ' VPS…';
            await sleep(4000);
        }
        polling = false;
        scanButton.disabled = false;
        const infected = Object.values(results).filter(function (r) { return r.level === 'high'; }).length;
        status.textContent = 'Xong ' + Object.keys(results).length + ' VPS: ' + infected + ' VPS có webshell.';
        saveJobs();
    }

    async function cancel(r) {
        if (!confirm('Dừng lượt quét trên ' + r.ip + '?')) { return; }
        try {
            await post({ action: 'cancel_json', vps_id: r.vpsId, job: r.job });
            r.level = 'error';
            r.error = 'Đã dừng quét.';
        } catch (e) {
            alert(e.message);
        }
        renderSummary();
        saveJobs();
    }
    cancelAll.addEventListener('click', async function () {
        const active = Object.values(results).filter(function (r) { return r.level === 'running'; });
        if (!confirm('Dừng ' + active.length + ' lượt quét đang chạy?')) { return; }
        await pool(active, 4, async function (r) {
            try { await post({ action: 'cancel_json', vps_id: r.vpsId, job: r.job }); r.level = 'error'; r.error = 'Đã dừng quét.'; } catch (e) { /* giữ nguyên */ }
        });
        renderSummary();
        saveJobs();
    });

    scanButton.addEventListener('click', async function () {
        const selected = boxes.filter(function (b) { return b.checked; });
        if (selected.length === 0) { status.textContent = 'Hãy chọn ít nhất một VPS.'; return; }
        const days = document.getElementById('ws-days').value;
        results = {};
        details.replaceChildren();
        overview.hidden = false;
        scanButton.disabled = true;
        selected.forEach(function (b) { results[b.value] = { vpsId: b.value, label: b.dataset.label, ip: b.dataset.ip, level: 'starting' }; });
        renderSummary();
        status.textContent = 'Đang khởi chạy quét trên ' + selected.length + ' VPS…';
        await pool(selected, 4, async function (box) {
            const r = results[box.value];
            try {
                const json = await post({ action: 'start_json', vps_id: box.value, days: days });
                r.job = json.job;
                r.level = 'running';
            } catch (e) {
                r.level = 'error';
                r.error = e.message;
            }
            renderSummary();
        });
        saveJobs();
        pollLoop();
    });

    // Tải lại trang: theo dõi tiếp các lượt quét đã lưu.
    try {
        const saved = JSON.parse(localStorage.getItem(jobsKey) || '{}');
        const ids = Object.keys(saved).filter(function (id) { return saved[id] && saved[id].job; });
        if (ids.length > 0) {
            overview.hidden = false;
            ids.forEach(function (id) {
                results[id] = { vpsId: id, job: saved[id].job, label: saved[id].label, ip: saved[id].ip, level: 'running' };
            });
            renderSummary();
            scanButton.disabled = true;
            status.textContent = 'Đang tải lại kết quả lượt quét trước…';
            pollLoop();
        }
    } catch (e) { /* bỏ qua */ }
})();
</script>
</body>
</html>
