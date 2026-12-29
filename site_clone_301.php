<?php

declare(strict_types=1);

require_once __DIR__ . '/SshAuthPause.php';
require_once __DIR__ . '/SiteCloner301.php';
require_once __DIR__ . '/SiteCloneCloudflare.php';
require_once __DIR__ . '/includes/tool_env.php';

use phpseclib3\Net\SSH2;

$sshLibraryAvailable = is_file(__DIR__ . '/vendor/autoload.php');
if ($sshLibraryAvailable) {
    require_once __DIR__ . '/vendor/autoload.php';
}

const SC_BACKUP_DIR = __DIR__ . '/data/site_clone_301';

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off';
$remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$isLoopback = $remoteAddress === '::1'
    || filter_var($remoteAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && strpos($remoteAddress, '127.') === 0;

session_set_cookie_params(['httponly' => true, 'secure' => $isHttps, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['sc_csrf'])) {
    $_SESSION['sc_csrf'] = bin2hex(random_bytes(32));
}
$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
$authenticated = !empty($_SESSION['sc_authenticated'])
    && (int) ($_SESSION['sc_authenticated_at'] ?? 0) > time() - 7200
    && $passwordConfigured && $secureConnection;
if (!$authenticated) {
    unset($_SESSION['sc_authenticated'], $_SESSION['sc_authenticated_at']);
}

function scEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/** @return array<int,array<string,mixed>> */
function scVpsList(): array
{
    $contents = is_file(__DIR__ . '/vps.json') ? (string) file_get_contents(__DIR__ . '/vps.json') : '';
    $profiles = json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', $contents), true);
    if (!is_array($profiles)) {
        throw new RuntimeException('Không đọc được vps.json.');
    }

    return array_filter($profiles, static function ($vps): bool {
        return is_array($vps) && filter_var(trim((string) ($vps['ip'] ?? '')), FILTER_VALIDATE_IP) !== false;
    });
}

function scConnect(array $vps, int $timeout): SSH2
{
    $username = trim((string) ($vps['username'] ?? ''));
    $password = (string) ($vps['password'] ?? '');
    $key = trim((string) ($vps['ssh_key'] ?? ''));
    if ($username === '' || $password === '' && $key === '') {
        throw new RuntimeException('VPS thiếu tài khoản hoặc mật khẩu SSH trong vps.json.');
    }
    $ssh = new SSH2(trim((string) $vps['ip']), (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22), 10);
    $ssh->setTimeout($timeout);
    $credential = $key !== '' ? \phpseclib3\Crypt\PublicKeyLoader::load((string) file_get_contents($key)) : $password;
    if (!SshAuthPause::login($ssh, $username, $credential, 'site_clone_301')) {
        throw new RuntimeException(SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function scRun(array $vps, string $script, int $timeout = 90): array
{
    $ssh = scConnect($vps, $timeout);
    $output = $ssh->exec("printf %s '" . base64_encode($script) . "' | base64 -d | bash");
    if (!is_string($output) || $ssh->isTimeout()) {
        throw new RuntimeException('VPS phản hồi quá lâu hoặc không trả kết quả.');
    }
    $data = SiteCloner301::parseOutput($output);
    if (!empty($data['error'])) {
        throw new RuntimeException((string) $data['error']);
    }

    return $data;
}

function scCloudflare(): SiteCloneCloudflare
{
    $token = is_file(__DIR__ . '/token.txt') ? trim((string) file_get_contents(__DIR__ . '/token.txt')) : '';

    return new SiteCloneCloudflare(SiteCloneCloudflare::httpTransport($token !== '' ? $token : toolEnv('CLOUDFLARE_API_TOKEN')));
}

/** VPS được chọn, hoặc VPS có IP trùng bản ghi A của site nguồn. */
function scPickVps(array $list, string $vpsId, string $source, SiteCloneCloudflare $cloudflare): array
{
    if ($vpsId !== '') {
        if (!ctype_digit($vpsId) || !isset($list[(int) $vpsId])) {
            throw new RuntimeException('VPS không hợp lệ.');
        }
        return $list[(int) $vpsId];
    }
    $ips = array_column($cloudflare->addressRecords($source), 'content');
    foreach ($list as $vps) {
        if (in_array(trim((string) $vps['ip']), $ips, true)) {
            return $vps;
        }
    }
    throw new RuntimeException('Không tự tìm được VPS của ' . $source . '. Hãy chọn VPS trong danh sách.');
}

function scSamePlace(array $a, array $b): bool
{
    return trim((string) $a['ip']) === trim((string) $b['ip']);
}

function scPort(array $vps): int
{
    return (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22);
}

/** Kiểm tra VPS nguồn và VPS đích, trả về cùng một dạng kết quả dù cùng hay khác VPS. */
function scInspect(array $vps, array $dest, string $source, string $target): array
{
    if (scSamePlace($vps, $dest)) {
        return scRun($vps, SiteCloner301::buildInspectScript($source, $target));
    }
    $from = scRun($vps, SiteCloner301::buildInspectScript($source, $target, SiteCloner301::PATHS, ['role' => 'source']));
    $to = scRun($dest, SiteCloner301::buildInspectScript($source, $target, SiteCloner301::PATHS, [
        'role' => 'target', 'php' => (string) $from['php'], 'size_mb' => (int) $from['size_mb'], 'host' => trim((string) $vps['ip']), 'port' => scPort($vps),
    ]));
    $to['problems'] = array_merge($from['problems'], $to['problems']);

    return $to;
}

/** Bắt đầu clone. Khác VPS: VPS đích tự kéo dữ liệu từ VPS nguồn bằng khóa SSH tạm bị giới hạn. */
function scStartClone(array $vps, array $dest, string $source, string $target): array
{
    if (scSamePlace($vps, $dest)) {
        return scRun($vps, SiteCloner301::buildStartScript($source, $target));
    }
    $host = trim((string) $vps['ip']);
    $destIp = trim((string) $dest['ip']);
    $key = scRun($dest, SiteCloner301::buildKeyScript($source, $target, $host, scPort($vps)));
    try {
        $gate = scRun($vps, SiteCloner301::buildGrantScript($source, $target, (string) $key['public_key'], [$destIp, (string) $key['ip']]));

        return scRun($dest, SiteCloner301::buildStartScript($source, $target, SiteCloner301::PATHS, [
            'host' => $host, 'port' => scPort($vps), 'host_keys' => $gate['host_keys'],
        ]));
    } catch (Throwable $exception) {
        try {
            scRun($vps, SiteCloner301::buildRevokeScript($source, $target), 30);
        } catch (Throwable $ignored) {
            throw new RuntimeException($exception->getMessage() . ' Khóa SSH tạm ở VPS nguồn chưa gỡ được, sẽ tự hết hạn sau 6 giờ.');
        }
        throw $exception;
    }
}

/** @return array{status:int,location:string,body:string} */
function scFetch(string $url, array $resolve = []): array
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30, CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/140 Safari/537.36', CURLOPT_RESOLVE => $resolve,
    ] + SiteCloneCloudflare::tlsOptions());
    $body = curl_exec($handle);
    $result = ['status' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE), 'location' => (string) curl_getinfo($handle, CURLINFO_REDIRECT_URL), 'body' => (string) $body];
    curl_close($handle);

    return $result;
}

/** Hỏi DNS qua HTTPS vì máy tính có thể còn nhớ kết quả "chưa có bản ghi". */
function scResolve(string $domain): array
{
    $data = json_decode(scFetch('https://dns.google/resolve?type=A&name=' . rawurlencode($domain))['body'], true);
    foreach ((array) ($data['Answer'] ?? []) as $answer) {
        if (filter_var($answer['data'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return [$domain . ':443:' . $answer['data']];
        }
    }

    return [];
}

/** @return array{ok:bool,message:string} */
function scCheckPublic(string $source, string $target): array
{
    $resolve = scResolve($target);
    if ($resolve === []) {
        return ['ok' => false, 'message' => 'DNS của ' . $target . ' chưa có hiệu lực'];
    }
    $page = scFetch('https://' . $target . '/', $resolve);

    return SiteCloner301::judgePage($page['status'], $page['body'], $source, $target);
}

function scBackupFile(string $stamp, string $target): string
{
    SiteCloner301::checkStamp($stamp);
    if (!is_dir(SC_BACKUP_DIR) && !mkdir(SC_BACKUP_DIR, 0700, true) && !is_dir(SC_BACKUP_DIR)) {
        throw new RuntimeException('Không tạo được thư mục lưu luật cũ.');
    }
    foreach (['.htaccess' => "Require all denied\n", '.gitignore' => "*\n"] as $name => $contents) {
        if (!is_file(SC_BACKUP_DIR . '/' . $name)) {
            file_put_contents(SC_BACKUP_DIR . '/' . $name, $contents);
        }
    }

    return SC_BACKUP_DIR . '/' . $stamp . '_' . $target . '.json';
}

function scReadBackup(string $file): array
{
    $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
    if (!is_array($data)) {
        throw new RuntimeException('File lưu luật cũ bị hỏng: ' . basename($file));
    }

    return $data;
}

$error = $message = '';
$vpsList = [];
try {
    $vpsList = scVpsList();
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
$action = (string) ($_POST['action'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

if ($isPost && substr($action, -5) === '_json') {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!hash_equals((string) $_SESSION['sc_csrf'], (string) ($_POST['csrf_token'] ?? '')) || !$authenticated) {
        $respond(['error' => 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang.']);
    }
    session_write_close();
    set_time_limit(240);
    try {
        $task = SiteCloner301::parseTask((string) ($_POST['task'] ?? ''));
        ['source' => $source, 'target' => $target] = $task;
        $codeOnly = ($_POST['code_only'] ?? '') === '1';
        $cloudflare = scCloudflare();
        if ($codeOnly && in_array($action, ['redirect_json', 'undo_json'], true)) {
            throw new RuntimeException('Chế độ chỉ clone code không chuyển 301.');
        }
        if (in_array($action, ['plan_json', 'clone_json', 'status_json', 'password_json', 'ssl_json', 'dns_json'], true)) {
            $vps = scPickVps($vpsList, (string) ($_POST['vps_id'] ?? ''), $source, $cloudflare);
            $destId = (string) ($_POST['dest_id'] ?? '');
            $dest = $destId === '' ? $vps : scPickVps($vpsList, $destId, $source, $cloudflare);
        }
        switch ($action) {
            case 'plan_json':
                // Chỉ đọc: VPS, zone, DNS và luật 301 hiện tại.
                $inspect = scInspect($vps, $dest, $source, $target);
                $problems = (array) $inspect['problems'];
                $dns = '';
                $activation = ['active' => false, 'message' => 'Chưa kiểm tra được Cloudflare.'];
                try {
                    $activation = $cloudflare->activation($target);
                    if (!$activation['active']) {
                        // Chưa active thì Cloudflare không cấp SSL và DNS chưa có tác dụng.
                        $problems[] = $target . ' chưa active trên Cloudflare, xem cách chỉnh ở bước đầu tiên bên dưới.';
                    }
                    SiteCloneCloudflare::assertSslMode($cloudflare->sslMode($target), $target);
                    $records = $cloudflare->addressRecords($target);
                    $dns = implode(', ', array_map(static function (array $record): string { return $record['type'] . ' ' . $record['content']; }, $records));
                    if ($records !== [] && $dns !== 'A ' . trim((string) $dest['ip'])) {
                        $problems[] = $target . ' đã có DNS khác: ' . $dns . '.';
                    }
                } catch (Throwable $exception) {
                    if (strpos($activation['message'], $exception->getMessage()) === false) {
                        $problems[] = $exception->getMessage();
                    }
                }
                if ($inspect['target_exists'] !== [] && !$inspect['target_ready'] && ($inspect['job']['status'] ?? '') !== 'running') {
                    $exists = implode(', ', $inspect['target_exists']);
                    if ($inspect['no_data']) {
                        $problems[] = 'Site mới được tạo bằng bản cũ của công cụ nên chưa có database của site nguồn. Hãy xóa site mới (kèm thư mục và database) trong aaPanel rồi chạy lại.';
                    } else {
                        $problems[] = 'Site mới đã tồn tại nhưng chưa hoàn chỉnh: ' . $exists . '.';
                    }
                }
                $respond(['stamp' => SiteCloner301::newStamp(), 'ip' => trim((string) $vps['ip']), 'dest_ip' => trim((string) $dest['ip']),
                    'vps_id' => (string) array_search($vps, $vpsList, true), 'dns' => $dns, 'problems' => $problems, 'activation' => $activation]
                    + $task + array_intersect_key($inspect, array_flip(['php', 'size_mb', 'free_mb', 'target_ready', 'job'])));
                // no break: $respond kết thúc request
            case 'rule_json':
                $domain = (string) ($_POST['domain'] ?? '');
                if (!in_array($domain, $task['redirects'], true)) {
                    throw new RuntimeException('Tên miền không có trong danh sách.');
                }
                $current = $cloudflare->currentRedirect($domain);
                $respond(['state' => $current['state'], 'target' => $current['target']]);
                // no break
            case 'active_json':
                $respond($cloudflare->activation($target));
                // no break
            case 'clone_json':
                $activation = $cloudflare->activation($target);
                if (!$activation['active']) {
                    throw new RuntimeException($activation['message']);
                }
                $respond(scStartClone($vps, $dest, $source, $target));
                // no break
            case 'status_json':
                $respond(scRun($dest, SiteCloner301::buildStatusScript($source, $target), 30));
                // no break
            case 'password_json':
                $respond(scRun($dest, SiteCloner301::buildPasswordScript($source, $target, (string) ($_POST['new_password'] ?? ''))));
                // no break
            case 'ssl_json':
                $prepared = scRun($dest, SiteCloner301::buildCsrScript($source, $target));
                if (!empty($prepared['ready'])) {
                    $respond(['message' => 'SSL và Force HTTPS đã có sẵn trên aaPanel, hết hạn ' . $prepared['expires']]);
                }
                $certificate = $cloudflare->issueOriginCertificate($target, (string) $prepared['csr']);
                $result = scRun($dest, SiteCloner301::buildSslScript($source, $target, $certificate));
                if (empty($result['force_https']) || (int) $result['local_status'] !== 200) {
                    throw new RuntimeException('Đã lưu SSL nhưng kiểm tra chưa đạt: Force HTTPS ' . (empty($result['force_https']) ? 'tắt' : 'bật') . ', trang trả HTTP ' . $result['local_status'] . '.');
                }
                $respond(['message' => 'Đã lưu SSL (hết hạn ' . $result['expires'] . ') và bật Force HTTPS trên aaPanel, trang trả 200 ngay trên VPS']);
                // no break
            case 'dns_json':
                $respond(['message' => $cloudflare->ensureDns($target, trim((string) $dest['ip']))]);
                // no break
            case 'check_json':
                $respond(scCheckPublic($source, $target));
                // no break
            case 'redirect_json':
                $domain = (string) ($_POST['domain'] ?? '');
                if (!in_array($domain, $task['redirects'], true)) {
                    throw new RuntimeException('Tên miền không có trong danh sách.');
                }
                // Kiểm tra lại ở máy chủ, không dựa vào trình duyệt: site mới chưa chạy thì không đổi 301.
                $check = scCheckPublic($source, $target);
                if (!$check['ok']) {
                    throw new RuntimeException('Site mới chưa sẵn sàng (' . $check['message'] . ') nên chưa đổi 301.');
                }
                $file = scBackupFile((string) ($_POST['stamp'] ?? ''), $target);
                $done = $cloudflare->pointTo($domain, $target, static function (array $entry) use ($file, $domain): void {
                    $entries = scReadBackup($file);
                    $entries[$domain] = $entries[$domain] ?? $entry;
                    if (file_put_contents($file, json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
                        throw new RuntimeException('Không lưu được luật cũ nên chưa đổi 301.');
                    }
                });
                $landed = false;
                for ($attempt = 0; $attempt < 4 && !$landed; $attempt++) {
                    sleep($attempt === 0 ? 1 : 3);
                    $page = scFetch('https://' . $domain . '/kiem-tra-301/?a=1');
                    $landed = $page['status'] === 301 && $page['location'] === 'https://' . $target . '/kiem-tra-301/?a=1';
                }
                $respond(['message' => $done, 'verified' => $landed,
                    'detail' => $landed ? '301 đúng, giữ đường dẫn' : 'HTTP ' . $page['status'] . ' ' . $page['location']]);
                // no break
            case 'undo_json':
                $file = scBackupFile((string) ($_POST['stamp'] ?? ''), $target);
                $entries = scReadBackup($file);
                if ($entries === []) {
                    throw new RuntimeException('Lượt này chưa đổi luật nào.');
                }
                $results = [];
                foreach ($entries as $domain => $entry) {
                    try {
                        $results[$domain] = $cloudflare->undo($entry);
                    } catch (Throwable $exception) {
                        $results[$domain] = 'Lỗi: ' . $exception->getMessage();
                    }
                }
                $respond(['results' => $results]);
                // no break
            default:
                throw new RuntimeException('Yêu cầu không hợp lệ.');
        }
    } catch (Throwable $exception) {
        $respond(['error' => $exception->getMessage()]);
    }
}

if ($isPost) {
    if (!$passwordConfigured || !$secureConnection) {
        $error = 'Công cụ chưa sẵn sàng để đăng nhập.';
    } elseif (!hash_equals((string) $_SESSION['sc_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        if ((int) ($_SESSION['sc_lockout_until'] ?? 0) > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ít phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $_SESSION['sc_failed_attempts'] = (int) ($_SESSION['sc_failed_attempts'] ?? 0) + 1;
            $error = 'Mật khẩu không đúng.';
            if ($_SESSION['sc_failed_attempts'] >= 5) {
                $_SESSION['sc_lockout_until'] = time() + 900;
                unset($_SESSION['sc_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['sc_authenticated'] = $authenticated = true;
            $_SESSION['sc_authenticated_at'] = time();
            $_SESSION['sc_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['sc_failed_attempts'], $_SESSION['sc_lockout_until']);
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['sc_authenticated'], $_SESSION['sc_authenticated_at']);
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    }
}

$csrf = (string) $_SESSION['sc_csrf'];
$currentPage = 'site_clone_301';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Clone site + chuyển 301</title>
    <style>
        .sc-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .sc-card { max-width: 1200px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .sc-page h1, .sc-page h2, .sc-page p, .sc-page label, .sc-page li, .sc-page td, .sc-page th { color: #fff; }
        .sc-page textarea, .sc-page input[type=password], .sc-page select { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .sc-page textarea { width: 100%; min-height: 260px; font-family: Consolas, monospace; }
        .sc-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .sc-page button.warn { background: #5a3a12; border-color: #c9953a; }
        .sc-page button:disabled { opacity: .5; cursor: default; }
        .sc-page table { width: 100%; margin-top: 12px; border-collapse: collapse; font-size: 14px; }
        .sc-page th, .sc-page td { padding: 6px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; overflow-wrap: anywhere; background: transparent; }
        .sc-page code { color: #cfe9d5; }
        .sc-page .sc-muted { color: #9fb3a5; font-size: 13px; }
        .sc-page .sc-ok { color: #a4ffb2; }
        .sc-page .sc-error { color: #ff9a9a; white-space: pre-wrap; }
        .sc-page .sc-run { color: #ffd97a; }
        .sc-page pre { max-height: 260px; overflow: auto; padding: 10px; color: #cfe9d5; background: #0b0f0b; border-radius: 6px; white-space: pre-wrap; }
        @media (max-width: 768px) { .sc-page { margin-left: 0; padding: 16px; } }
        #sc-steps td { white-space: pre-line; }
    </style>
</head>
<body>
<main class="sc-page">
    <section class="sc-card">
        <h1>Clone site + chuyển 301</h1>
        <p>Chép một site WordPress sang tên miền mới, trên cùng VPS hoặc VPS khác, rồi chuyển 301 mọi tên miền cũ về site mới.</p>
        <?php if ($message !== ''): ?><p class="sc-ok"><?= scEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="sc-error"><?= scEscape($error) ?></p><?php endif; ?>
        <?php if (!$passwordConfigured): ?>
            <p class="sc-error">Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="sc-error">Hãy truy cập bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="sc-error">Không tìm thấy <code>vendor/autoload.php</code>.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= scEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="sc-password">Mật khẩu quản trị công cụ</label><br>
                <input id="sc-password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php else: ?>
            <label for="sc-task">Danh sách tên miền</label>
            <p class="sc-muted">Mỗi dòng một tên miền. Ghi <code>(src)</code> sau site nguồn. Tên miền mới nằm dưới dòng <code>301</code>. Tên trùng được bỏ tự động.</p>
            <textarea id="sc-task" spellcheck="false" placeholder="site-cu-1.com&#10;site-cu-2.com&#10;m.site-nguon.com (src)&#10;301&#10;m.site-moi.com"></textarea>
            <p><label for="sc-vps">VPS chứa site nguồn</label>
                <select id="sc-vps"><option value="">Tự tìm theo DNS của site nguồn</option>
                    <?php foreach ($vpsList as $index => $vps): ?><option value="<?= (int) $index ?>"><?= scEscape((string) $vps['ip']) ?></option><?php endforeach; ?>
                </select></p>
            <p><label for="sc-dest">VPS đặt site mới</label>
                <select id="sc-dest"><option value="">Cùng VPS với site nguồn</option>
                    <?php foreach ($vpsList as $index => $vps): ?><option value="<?= (int) $index ?>"><?= scEscape((string) $vps['ip']) ?></option><?php endforeach; ?>
                </select><br>
                <span class="sc-muted">Khác VPS: dữ liệu đi thẳng giữa hai VPS qua SSH, bằng một khóa tạm tự gỡ khi xong.</span></p>
            <p><label><input type="checkbox" id="sc-code-only"> Chỉ clone code</label><br>
                <span class="sc-muted">Clone đầy đủ như bình thường (mã nguồn, database, mật khẩu, SSL, DNS), chỉ bỏ bước chuyển 301.</span></p>
            <button type="button" id="sc-plan">Xem kế hoạch</button>
            <span class="sc-muted">Bước này chỉ đọc, không thay đổi gì.</span>
            <form method="post" style="display:inline; float:right">
                <input type="hidden" name="csrf_token" value="<?= scEscape($csrf) ?>">
                <button type="submit" name="action" value="logout">Đăng xuất</button>
            </form>
            <p id="sc-message" role="status"></p>
        <?php endif; ?>
    </section>
    <?php if ($authenticated): ?>
    <section class="sc-card" id="sc-result" hidden>
        <h2>Kế hoạch</h2>
        <p id="sc-summary"></p>
        <p id="sc-ignored" class="sc-muted"></p>
        <p id="sc-problems" class="sc-error"></p>
        <p id="sc-password-option"><label for="sc-new-password">Mật khẩu quản trị mới cho site mới</label>
            <input id="sc-new-password" type="password" autocomplete="new-password" minlength="8" maxlength="72" pattern="[!#-&amp;\(-\[\]-~]{8,72}"
                title="8 đến 72 ký tự, không dấu tiếng Việt, không có khoảng trắng, dấu nháy hoặc dấu \">
            <label><input type="checkbox" id="sc-show-password"> Hiện</label><br>
            <span class="sc-muted">Để trống thì giữ mật khẩu giống site nguồn.</span></p>
        <button type="button" id="sc-start">Bắt đầu</button>
        <button type="button" id="sc-recheck" hidden>Kiểm tra lại Cloudflare</button>
        <button type="button" id="sc-undo" class="warn" hidden>Hoàn tác các luật 301 vừa đổi</button>
        <div id="sc-account" hidden>
            <h2>Tài khoản site mới</h2>
            <pre id="sc-account-text"></pre>
            <button type="button" id="sc-copy">Sao chép</button>
            <p id="sc-account-note" class="sc-run"></p>
        </div>
        <table><thead><tr><th>Bước</th><th>Kết quả</th></tr></thead><tbody id="sc-steps"></tbody></table>
        <pre id="sc-log" hidden></pre>
        <table id="sc-domain-table"><thead><tr><th>Tên miền cũ</th><th>301 hiện tại</th><th>Kết quả</th></tr></thead><tbody id="sc-domains"></tbody></table>
    </section>
    <?php endif; ?>
</main>
<?php if ($authenticated): ?>
<script>
(() => {
    const csrf = <?= json_encode($csrf) ?>;
    const $ = (id) => document.getElementById(id);
    const steps = { active: 'Kiểm tra tên miền đã active trên Cloudflare', clone: 'Clone mã nguồn và database', password: 'Đổi mật khẩu quản trị', ssl: 'Lưu SSL, bật Force HTTPS trên aaPanel', dns: 'Tạo DNS trên Cloudflare', check: 'Thử site mới từ Internet', redirect: 'Chuyển 301 các tên miền cũ' };
    let plan = null, task = '', vpsId = '', destId = '', codeOnly = false, running = false;
    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    async function call(action, extra = {}) {
        const body = new URLSearchParams({ action, csrf_token: csrf, task, vps_id: vpsId, dest_id: destId, code_only: codeOnly ? '1' : '', stamp: plan ? plan.stamp : '', ...extra });
        const response = await fetch(location.pathname, { method: 'POST', body, credentials: 'same-origin' });
        let data;
        try { data = await response.json(); } catch (e) { throw new Error('Máy chủ trả về dữ liệu không hợp lệ (HTTP ' + response.status + ').'); }
        if (data.error) throw new Error(data.error);
        return data;
    }
    function row(body, id, cells) {
        const tr = body.insertRow();
        cells.forEach((text) => { tr.insertCell().textContent = text; });
        tr.id = id;
    }
    function result(id, text, kind) {
        const cell = $(id).lastElementChild;
        cell.textContent = text;
        cell.className = kind ? 'sc-' + kind : '';
    }
    function busy(state) {
        running = state;
        $('sc-plan').disabled = $('sc-recheck').disabled = $('sc-start').disabled = $('sc-undo').disabled = state;
        $('sc-task').readOnly = $('sc-new-password').readOnly = state;
        $('sc-code-only').disabled = $('sc-vps').disabled = $('sc-dest').disabled = state;
    }
    window.addEventListener('beforeunload', (event) => { if (running) event.preventDefault(); });
    // Danh sách đã sửa thì kế hoạch cũ không còn đúng.
    $('sc-task').addEventListener('input', () => { $('sc-result').hidden = true; });
    $('sc-vps').addEventListener('change', () => { $('sc-result').hidden = true; });
    $('sc-dest').addEventListener('change', () => { $('sc-result').hidden = true; });
    $('sc-code-only').addEventListener('change', () => { $('sc-result').hidden = true; });

    $('sc-plan').addEventListener('click', async () => {
        task = $('sc-task').value; vpsId = $('sc-vps').value; destId = $('sc-dest').value; codeOnly = $('sc-code-only').checked; plan = null;
        busy(true); $('sc-result').hidden = true; $('sc-undo').hidden = true; $('sc-log').hidden = true;
        $('sc-message').className = 'sc-run'; $('sc-message').textContent = 'Đang kiểm tra VPS và Cloudflare...';
        try {
            plan = await call('plan_json');
            vpsId = plan.vps_id; // giữ nguyên VPS nguồn đã tìm thấy cho mọi bước sau
            const other = plan.dest_ip !== plan.ip;
            plan.where = other ? `từ VPS ${plan.ip} sang VPS ${plan.dest_ip}` : `trên VPS ${plan.ip}`;
            plan.warning = other ? `\n\nTrong lúc clone, VPS nguồn ${plan.ip} có thêm một khóa SSH tạm cho ${plan.dest_ip}, chỉ dùng để gửi site này và tự gỡ khi xong.` : '';
            $('sc-summary').textContent = `${plan.source} → ${plan.target}, ${plan.where}, PHP ${plan.php || '?'}, site nguồn ${plan.size_mb} MB, ổ đĩa ${other ? 'VPS đích ' : ''}còn ${plan.free_mb} MB.`
                + (plan.target_ready ? ' Site mới đã có trên VPS nên sẽ bỏ qua bước clone.' : '') + (codeOnly ? ' Không chuyển 301.' : '');
            $('sc-ignored').textContent = plan.ignored.length ? 'Dòng bị bỏ qua vì không phải tên miền: ' + plan.ignored.join(' | ') : '';
            $('sc-problems').textContent = plan.problems.length ? 'Cần xử lý trước:\n- ' + plan.problems.join('\n- ') : '';
            $('sc-steps').textContent = ''; $('sc-domains').textContent = '';
            $('sc-account').hidden = true;
            $('sc-domain-table').hidden = codeOnly;
            const { redirect: redirectLabel, ...withoutRedirect } = steps;
            Object.entries(codeOnly ? withoutRedirect : steps).forEach(([key, label]) => row($('sc-steps'), 'sc-step-' + key, [label, 'Chưa chạy']));
            if (!codeOnly) plan.redirects.forEach((domain, index) => row($('sc-domains'), 'sc-domain-' + index, [domain + (domain === plan.source ? ' (nguồn)' : ''), 'Đang đọc...', '']));
            result('sc-step-active', plan.activation.message, plan.activation.active ? 'ok' : 'error');
            $('sc-recheck').hidden = plan.activation.active;
            $('sc-result').hidden = false; $('sc-message').textContent = '';
            let next = 0;
            await Promise.all([0, 1, 2].map(async () => {
                while (!codeOnly && next < plan.redirects.length) {
                    const index = next++, cell = $('sc-domain-' + index).cells[1];
                    try {
                        const rule = await call('rule_json', { domain: plan.redirects[index] });
                        cell.textContent = rule.state === 'doi' ? rule.target : rule.state === 'moi' ? 'Chưa có, sẽ tạo mới' : 'Luật phức tạp, phải sửa tay';
                    } catch (error) { cell.textContent = error.message; cell.className = 'sc-error'; }
                }
            }));
        } catch (error) { $('sc-message').className = 'sc-error'; $('sc-message').textContent = error.message; }
        busy(false);
        $('sc-start').disabled = !plan || plan.problems.length > 0;
    });

    $('sc-recheck').addEventListener('click', () => $('sc-plan').click());

    async function step(key, work) {
        result('sc-step-' + key, 'Đang chạy...', 'run');
        try { result('sc-step-' + key, await work(), 'ok'); } catch (error) { result('sc-step-' + key, error.message, 'error'); throw error; }
    }
    async function clone() {
        if (plan.target_ready) return 'Đã có sẵn, bỏ qua';
        let job = (await call('clone_json')).job, misses = 0;
        $('sc-log').hidden = false;
        while (job.status === 'running') {
            result('sc-step-clone', 'Đang chạy: ' + (job.step || 'bắt đầu'), 'run');
            await wait(3000);
            // Rớt mạng vài lần không ảnh hưởng việc clone vì nó chạy nền trên VPS.
            try { job = (await call('status_json')).job; misses = 0; } catch (error) { if (++misses > 5) throw error; }
            $('sc-log').textContent = job.log.join('\n');
        }
        if (job.status !== 'done') throw new Error(job.error || 'Clone không thành công.');
        plan.target_ready = true;
        return 'Xong';
    }
    async function check() {
        let last;
        for (let attempt = 0; attempt < 12; attempt++) {
            last = await call('check_json');
            if (last.ok) return last.message;
            result('sc-step-check', 'Đang chờ: ' + last.message, 'run');
            await wait(10000);
        }
        throw new Error('Site mới chưa đạt: ' + last.message + '. Chưa đổi 301 nào.');
    }
    async function redirect() {
        let good = 0;
        const bad = [];
        for (let index = 0; index < plan.redirects.length; index++) {
            const domain = plan.redirects[index], id = 'sc-domain-' + index;
            // Còn tên miền lỗi thì chưa chuyển site nguồn, vì các tên miền đó có thể đang trỏ về nó.
            if (domain === plan.source && bad.length) { result(id, 'Chưa chuyển vì còn tên miền lỗi ở trên', 'error'); bad.push(domain); break; }
            result(id, 'Đang đổi...', 'run');
            try {
                // Hiện nút hoàn tác trước: luật có thể đã đổi dù bước kiểm tra sau đó bị lỗi.
                $('sc-undo').hidden = false;
                const done = await call('redirect_json', { domain });
                result(id, done.message + ' - ' + done.detail, done.verified ? 'ok' : 'error');
                if (done.verified) good++; else bad.push(domain);
            } catch (error) { result(id, error.message, 'error'); bad.push(domain); }
        }
        if (bad.length) throw new Error(`Đúng ${good}/${plan.redirects.length}. Cần xem lại: ${bad.join(', ')}`);
        return `Đã chuyển ${good} tên miền`;
    }
    async function resetPassword(password) {
        const { user, others } = await call('password_json', { new_password: password });
        $('sc-account-text').textContent = `Domain: https://${plan.target}\nTài khoản: ${user}\nMật khẩu: ${password}`;
        $('sc-account-note').textContent = others.length ? 'Tài khoản quản trị khác vẫn dùng mật khẩu của site nguồn: ' + others.join(', ') : '';
        $('sc-account').hidden = false;
        return 'Đã đổi cho tài khoản ' + user;
    }
    $('sc-show-password').addEventListener('change', (event) => { $('sc-new-password').type = event.target.checked ? 'text' : 'password'; });
    $('sc-copy').addEventListener('click', async () => {
        const text = $('sc-account-text');
        // Trang mở bằng HTTP không có clipboard: chọn sẵn chữ để bấm Ctrl+C.
        try { await navigator.clipboard.writeText(text.textContent); $('sc-copy').textContent = 'Đã sao chép'; }
        catch (error) { getSelection().selectAllChildren(text); $('sc-copy').textContent = document.execCommand('copy') ? 'Đã sao chép' : 'Bấm Ctrl+C'; }
        setTimeout(() => { $('sc-copy').textContent = 'Sao chép'; }, 2000);
    });
    $('sc-start').addEventListener('click', async () => {
        const password = $('sc-new-password').value;
        if (password && !$('sc-new-password').reportValidity()) return;
        if (!confirm(`Clone ${plan.source} sang ${plan.target}, ${plan.where}, ${password ? 'đổi mật khẩu quản trị của site mới, ' : ''}lưu SSL và tạo DNS.`
            + (!codeOnly ? `\n\nSau đó chuyển 301 ${plan.redirects.length} tên miền về ${plan.target}, gồm cả site nguồn ${plan.source}.` : '\n\nKhông đổi 301.') + plan.warning)) return;
        busy(true);
        $('sc-message').textContent = '';
        try {
            await step('active', async () => {
                const state = await call('active_json');
                if (!state.active) { $('sc-recheck').hidden = false; throw new Error(state.message); }
                return state.message;
            });
            await step('clone', clone);
            if (password) await step('password', () => resetPassword(password)); else result('sc-step-password', 'Không nhập, giữ nguyên', '');
            await step('ssl', async () => (await call('ssl_json')).message);
            await step('dns', async () => (await call('dns_json')).message);
            await step('check', check);
            if (!codeOnly) await step('redirect', redirect);
            $('sc-message').className = 'sc-ok';
            $('sc-message').textContent = password ? 'Hoàn tất.' : `Hoàn tất. Hãy đổi mật khẩu quản trị WordPress của ${plan.target}, vì đang giống site nguồn.`;
        } catch (error) { $('sc-message').className = 'sc-error'; $('sc-message').textContent = 'Đã dừng. Sửa lỗi rồi bấm Bắt đầu lại, các bước đã xong sẽ được bỏ qua.'; }
        busy(false);
    });
    $('sc-undo').addEventListener('click', async () => {
        if (!confirm('Trả các tên miền cũ về luật 301 trước lượt này? Site mới và DNS của nó được giữ nguyên.')) return;
        busy(true);
        try {
            const { results } = await call('undo_json');
            plan.redirects.forEach((domain, index) => { if (results[domain]) result('sc-domain-' + index, results[domain], /^(Lỗi|Bỏ qua)/.test(results[domain]) ? 'error' : 'ok'); });
        } catch (error) { $('sc-message').className = 'sc-error'; $('sc-message').textContent = error.message; }
        busy(false);
    });
})();
</script>
<?php endif; ?>
</body>
</html>
