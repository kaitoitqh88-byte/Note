<?php

declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

use phpseclib3\Net\SSH2;

require_once __DIR__ . '/MimeConfigurator.php';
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
if (empty($_SESSION['mc_csrf'])) {
    $_SESSION['mc_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
$authenticated = !empty($_SESSION['mc_authenticated'])
    && (int) ($_SESSION['mc_authenticated_at'] ?? 0) > time() - 3600
    && $passwordConfigured && $secureConnection;
if (!$authenticated) {
    unset($_SESSION['mc_authenticated'], $_SESSION['mc_authenticated_at']);
}

function mcEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function mcLoadVpsList(string $file): array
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

function mcConnect(array $vps, int $timeout): SSH2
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
    if (!\SshAuthPause::login($ssh, $username, $password, 'mime_config')) {
        throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function mcRun(SSH2 $ssh, string $script): string
{
    $output = $ssh->exec('printf %s ' . SiteDecommissioner::shellQuote(base64_encode($script)) . ' | base64 -d | bash');
    if (!is_string($output)) {
        throw new RuntimeException('Không nhận được kết quả từ VPS.');
    }
    if ($ssh->isTimeout()) {
        throw new RuntimeException('VPS phản hồi quá lâu (timeout).');
    }

    return $output;
}

/**
 * Gọi thẳng domain từ ngoài vào để xem Content-Type thật của file CSS, JS và ảnh mẫu.
 * Thêm tham số ngẫu nhiên để Cloudflare không trả cache cũ, nên kết quả phản ánh server gốc (origin).
 */
function mcHttpTest(string $domain): array
{
    $rows = [];
    $ip = gethostbyname($domain);
    if ($ip === $domain || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return [['domain' => $domain, 'kind' => 'public', 'status' => 'unknown', 'detail' => 'Không phân giải được domain ra IP công khai', 'note' => '']];
    }
    $responses = [];
    foreach ([MimeConfigurator::TEST_PATH, MimeConfigurator::TEST_JS_PATH, MimeConfigurator::TEST_IMG_PATH] as $path) {
        $cache = '';
        $handle = curl_init('https://' . $domain . $path . '?mc=' . bin2hex(random_bytes(4)));
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Accept-Encoding: identity'],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$cache): int {
                if (stripos($line, 'cf-cache-status:') === 0) {
                    $cache = trim(substr($line, 16));
                }
                return strlen($line);
            },
        ]);
        curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $type = (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
        $failure = curl_error($handle);
        curl_close($handle);
        if ($code === 0) {
            $rows[] = ['domain' => $domain, 'kind' => 'public', 'status' => 'unknown', 'detail' => $path . ': không kết nối được' . ($failure !== '' ? ' (' . $failure . ')' : ''), 'note' => ''];
            continue;
        }
        $responses[] = ['path' => $path, 'code' => $code, 'type' => $type];
        $status = MimeConfigurator::judgeResponse($path, $code, $type);
        $note = $status === 'unknown' ? 'Không có file mẫu này trên site nên chưa kết luận được.' : '';
        $rows[] = ['domain' => $domain, 'kind' => 'public', 'status' => $status, 'detail' => $path . ' → HTTP ' . $code . ' ' . ($type !== '' ? $type : '(không có Content-Type)'), 'note' => trim($note . ($cache !== '' ? ' Cloudflare: ' . $cache : ''))];
    }

    $diagnosis = MimeConfigurator::diagnose($responses);
    if ($diagnosis === 'none') {
        $rows[] = ['domain' => $domain, 'kind' => 'diagnosis', 'status' => 'error',
            'detail' => 'Mọi file tĩnh (CSS, JS, ảnh) đều trả application/octet-stream: nginx ở server gốc không có mapping Content-Type nào.',
            'note' => 'Thường do mime.types rỗng/hỏng hoặc nginx.conf không include nó. Bấm "Sửa Content-Type" để ghi lại file chuẩn.'];
    } elseif ($diagnosis === 'partial') {
        $rows[] = ['domain' => $domain, 'kind' => 'diagnosis', 'status' => 'error',
            'detail' => 'Chỉ một số loại file sai Content-Type, các loại khác đúng.',
            'note' => 'Thường do thiếu mapping cho loại đó trong mime.types hoặc vhost của site ghi đè types/default_type. Xem mục "Vhost ghi đè".'];
    } elseif ($diagnosis === 'ok') {
        $rows[] = ['domain' => $domain, 'kind' => 'diagnosis', 'status' => 'ok', 'detail' => 'Content-Type của CSS, JS và ảnh đều đúng.', 'note' => ''];
    }

    return $rows;
}

/**
 * Tìm VPS đang chứa site: thử VPS có IP trùng bản ghi A trên Cloudflare trước, không ra thì dò lần lượt các VPS còn lại.
 * @return array{index: ?int, ssh: ?SSH2, notes: list<string>}
 */
function mcLocateVps(string $domain, array $vpsList): array
{
    $notes = [];
    $candidates = [];
    try {
        require_once __DIR__ . '/config.php';
        require_once __DIR__ . '/CloudflareAPI.php';
        $api = new CloudflareAPI();
        $zoneId = (string) $api->getZoneIdByDomain($domain);
        if ($zoneId !== '') {
            $records = $api->getAllDNSRecordsForZone($zoneId, false);
            if (!empty($records['success'])) {
                $candidates = SiteDecommissioner::vpsIndexesByIp(SiteDecommissioner::originIps($domain, $records['result'] ?? []), $vpsList);
            }
        } else {
            $notes[] = 'Domain không có zone trên Cloudflare, sẽ dò trên các VPS.';
        }
    } catch (Throwable $exception) {
        $notes[] = 'Không đọc được Cloudflare: ' . $exception->getMessage();
    }
    $order = array_merge($candidates, array_diff(array_keys($vpsList), $candidates));
    foreach ($order as $index) {
        if (!isset($vpsList[$index]) || !is_array($vpsList[$index])) {
            continue;
        }
        try {
            $ssh = mcConnect($vpsList[$index], 30);
            if (trim(mcRun($ssh, MimeConfigurator::buildLocateScript($domain))) === 'FOUND') {
                return ['index' => (int) $index, 'ssh' => $ssh, 'notes' => $notes];
            }
        } catch (Throwable $exception) {
            $notes[] = ($vpsList[$index]['ip'] ?? '?') . ': ' . $exception->getMessage();
        }
    }

    return ['index' => null, 'ssh' => null, 'notes' => $notes];
}

$vpsList = [];
$vpsError = '';
try {
    $vpsList = mcLoadVpsList(__DIR__ . '/vps.json');
} catch (Throwable $exception) {
    $vpsError = $exception->getMessage();
}

$action = (string) ($_POST['action'] ?? '');
$jsonActions = ['mc_domain'];
$error = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, $jsonActions, true)) {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(0);
    $respond = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!hash_equals((string) $_SESSION['mc_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $respond(['error' => 'Phiên không hợp lệ. Hãy tải lại trang.']);
    }
    if (!$authenticated) {
        $respond(['error' => 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang.']);
    }
    // Nhả khóa session trước khi chạy lâu, nếu không các trang khác dùng chung session sẽ chờ ở session_start().
    session_write_close();
    try {
        $domain = SiteDecommissioner::normalizeDomain((string) ($_POST['domain'] ?? ''));
        if ($domain === '' || MimeConfigurator::cleanDomains([$domain]) === []) {
            throw new RuntimeException('Domain không hợp lệ.');
        }
        $apply = filter_var($_POST['apply'] ?? '0', FILTER_VALIDATE_BOOLEAN);
        $out = ['domain' => $domain, 'rows' => [], 'vps' => '', 'vps_index' => null, 'applied' => false, 'zone' => '', 'errors' => 0];
        $add = static function (array $rows) use (&$out): void {
            foreach ($rows as $row) {
                $row['domain'] = $row['domain'] ?? '';
                $out['rows'][] = $row;
                if (($row['status'] ?? '') === 'error') {
                    $out['errors']++;
                }
            }
        };

        // 1) Khách truy cập đang thấy gì.
        $before = mcHttpTest($domain);
        $add($before);

        // 2) Tìm VPS chứa site rồi kiểm tra / sửa cấu hình ở đó.
        $located = mcLocateVps($domain, $vpsList);
        foreach ($located['notes'] as $note) {
            $add([['domain' => $domain, 'kind' => 'locate', 'status' => 'warn', 'detail' => $note, 'note' => '']]);
        }
        if ($located['index'] === null) {
            $add([['domain' => $domain, 'kind' => 'locate', 'status' => 'error', 'detail' => 'Không tìm thấy VPS nào có vhost của domain này trong vps.json', 'note' => '']]);
            $respond($out);
        }
        $out['vps_index'] = $located['index'];
        $out['vps'] = (string) ($vpsList[$located['index']]['ip'] ?? '');
        $add([['domain' => $domain, 'kind' => 'locate', 'status' => 'ok', 'detail' => 'Site nằm trên VPS ' . $out['vps'], 'note' => '']]);

        $alreadyApplied = in_array((string) $located['index'], array_map('strval', (array) ($_POST['done_vps'] ?? [])), true);
        if ($apply && !$alreadyApplied) {
            $parsedExtras = MimeConfigurator::parseExtras((string) ($_POST['extras'] ?? ''));
            if ($parsedExtras['invalid'] !== []) {
                throw new RuntimeException("Mapping thêm không hợp lệ:\n" . implode("\n", $parsedExtras['invalid']));
            }
            $script = MimeConfigurator::buildApplyScript(
                [$domain],
                $parsedExtras['extras'],
                filter_var($_POST['fix_include'] ?? '1', FILTER_VALIDATE_BOOLEAN),
                true
            );
            $result = MimeConfigurator::parseOutput(mcRun($located['ssh'], $script));
            $add($result['rows']);
            $out['applied'] = $result['complete'] && $result['errors'] === 0;
            if (!$result['complete']) {
                $add([['domain' => $domain, 'kind' => 'vps', 'status' => 'error', 'detail' => 'Script trên VPS chưa chạy hết', 'note' => 'Kiểm tra lại trạng thái trên VPS.']]);
            }
        } else {
            if ($apply) {
                $add([['domain' => $domain, 'kind' => 'vps', 'status' => 'skipped', 'detail' => 'VPS này đã được áp dụng ở domain trước trong cùng lượt', 'note' => '']]);
            }
            $result = MimeConfigurator::parseOutput(mcRun($located['ssh'], MimeConfigurator::buildCheckScript([$domain])));
            $add($result['rows']);
        }

        // 3) Purge Cloudflare (nếu bật) rồi kiểm tra lại như khách truy cập.
        if ($apply && filter_var($_POST['purge'] ?? '0', FILTER_VALIDATE_BOOLEAN)) {
            try {
                $api = new CloudflareAPI();
                $zoneId = (string) $api->getZoneIdByDomain($domain);
                if ($zoneId === '') {
                    $add([['domain' => $domain, 'kind' => 'cloudflare', 'status' => 'skipped', 'detail' => 'Domain không có zone trên Cloudflare', 'note' => '']]);
                } else {
                    $zone = $api->getZone($zoneId, false);
                    $out['zone'] = strtolower((string) ($zone['result']['name'] ?? ''));
                    if ($out['zone'] !== '' && in_array($out['zone'], (array) ($_POST['done_zones'] ?? []), true)) {
                        $add([['domain' => $domain, 'kind' => 'cloudflare', 'status' => 'ok', 'detail' => 'Zone ' . $out['zone'] . ' đã purge ở domain trước', 'note' => '']]);
                    } else {
                        $purge = $api->purgeCache($zoneId);
                        if (!empty($purge['success'])) {
                            $add([['domain' => $domain, 'kind' => 'cloudflare', 'status' => 'ok', 'detail' => 'Đã purge toàn bộ cache zone ' . $out['zone'], 'note' => '']]);
                        } else {
                            $detail = isset($purge['errors'][0]['message']) ? (string) $purge['errors'][0]['message'] : 'lỗi không rõ';
                            $add([['domain' => $domain, 'kind' => 'cloudflare', 'status' => 'error', 'detail' => 'Cloudflare từ chối purge: ' . $detail, 'note' => '']]);
                        }
                    }
                }
            } catch (Throwable $exception) {
                $add([['domain' => $domain, 'kind' => 'cloudflare', 'status' => 'error', 'detail' => 'Purge Cloudflare thất bại: ' . $exception->getMessage(), 'note' => '']]);
            }
        }
        if ($apply) {
            foreach (mcHttpTest($domain) as $row) {
                $row['kind'] = 'public_after';
                $add([$row]);
            }
        }
        $respond($out);
    } catch (Throwable $exception) {
        $respond(['error' => $exception->getMessage()]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$passwordConfigured) {
        $error = 'Công cụ chưa bật. Hãy cấu hình VPS_DNS_TOOL_PASSWORD dài ít nhất 16 ký tự trong .env.';
    } elseif (!$secureConnection) {
        $error = 'Hãy truy cập bằng HTTPS trước khi đăng nhập.';
    } elseif (!hash_equals((string) $_SESSION['mc_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        $lockoutUntil = (int) ($_SESSION['mc_lockout_until'] ?? 0);
        if ($lockoutUntil > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $attempts = (int) ($_SESSION['mc_failed_attempts'] ?? 0) + 1;
            $_SESSION['mc_failed_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['mc_lockout_until'] = time() + 900;
                unset($_SESSION['mc_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            } else {
                $error = 'Mật khẩu không đúng.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['mc_authenticated'] = true;
            $_SESSION['mc_authenticated_at'] = time();
            $_SESSION['mc_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['mc_failed_attempts'], $_SESSION['mc_lockout_until']);
            $authenticated = true;
            $message = 'Đăng nhập thành công.';
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['mc_authenticated'], $_SESSION['mc_authenticated_at']);
        $_SESSION['mc_csrf'] = bin2hex(random_bytes(32));
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    }
}

$csrf = (string) $_SESSION['mc_csrf'];
$currentPage = 'mime_config';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kiểm tra và sửa Content-Type theo domain</title>
    <style>
        .mc-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .mc-card { max-width: 1400px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .mc-page h1, .mc-page h2, .mc-page h3, .mc-page p, .mc-page label, .mc-page li { color: #fff; }
        .mc-page input, .mc-page textarea { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .mc-page textarea { width: 100%; min-height: 110px; font-family: Consolas, monospace; }
        .mc-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .mc-page button.danger { background: #8c2525; border-color: #e27d7d; }
        .mc-page button:disabled { opacity: .5; cursor: default; }
        .mc-page code { color: #cfe9d5; overflow-wrap: anywhere; }
        .mc-muted { color: #9fb3a5 !important; font-size: 13px; }
        .mc-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .mc-message { color: #a4ffb2 !important; }
        .mc-error { color: #ff9a9a !important; white-space: pre-wrap; }
        .mc-row { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 18px; margin: 8px 0; }
        .mc-box { border: 1px solid #39483d; border-radius: 6px; padding: 8px 12px; }
        .mc-box legend { color: #cfe9d5; font-size: 13px; padding: 0 4px; }
        .mc-table { width: 100%; margin-top: 12px; border-collapse: collapse; font-size: 13px; }
        .mc-table th, .mc-table td { padding: 6px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; overflow-wrap: anywhere; }
        .mc-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; background: #2f3d33; white-space: nowrap; }
        .mc-badge.ok { background: #255a37; }
        .mc-badge.error { background: #6b1f1f; }
        .mc-badge.warn, .mc-badge.unknown { background: #6b4b12; }
        @media (max-width: 768px) { .mc-page { margin-left: 0; padding: 16px; } .mc-table { display: block; overflow-x: auto; } }
    </style>
</head>
<body>
<main class="mc-page">
    <section class="mc-card">
        <h1>Kiểm tra và sửa Content-Type theo domain</h1>
        <p>Dùng khi CSS/JS hiển thị sai vì nginx trả <code>application/octet-stream</code> thay cho <code>text/css</code>.
            Chỉ cần dán domain, công cụ tự làm các bước sau:</p>
        <p class="mc-muted">Kể cả trường hợp <code>mime.types</code> bị rỗng (nginx không có mapping nào, cả ảnh cũng trả <code>octet-stream</code>): tool chẩn đoán riêng và báo số mapping trong file.</p>
        <ol>
            <li><b>Kiểm tra</b>: gọi thẳng domain (bỏ qua cache Cloudflare để thấy server gốc), lấy một file CSS, một file JS và một ảnh mẫu rồi xem Content-Type và chẩn đoán nguyên nhân.</li>
            <li><b>Tự tìm VPS</b> chứa site (theo bản ghi A trên Cloudflare, không ra thì dò vhost nginx trên các VPS trong <code>vps.json</code>)
                và kiểm tra <code>mime.types</code>, <code>nginx.conf</code>, vhost ghi đè, <code>nginx -t</code> ở đó.</li>
            <li><b>Sửa</b> (nút đỏ): sao lưu rồi ghi lại <code>mime.types</code> chuẩn, <code>nginx -t</code>, reload nginx;
                lỗi thì tự khôi phục. Sau đó purge Cloudflare (tuỳ chọn) và kiểm tra lại như khách truy cập.</li>
        </ol>
        <div class="mc-note">File mẫu là <code><?= mcEscape(MimeConfigurator::TEST_PATH) ?></code> và <code><?= mcEscape(MimeConfigurator::TEST_JS_PATH) ?></code>, <code><?= mcEscape(MimeConfigurator::TEST_IMG_PATH) ?></code> (có sẵn ở mọi site WordPress).
            Site không phải WordPress sẽ báo "chưa rõ" ở bước gọi từ ngoài, nhưng cấu hình trên VPS vẫn được kiểm tra đầy đủ.
            Nhiều domain cùng một VPS chỉ được sửa một lần.</div>

        <?php if ($message !== ''): ?><p class="mc-message"><?= mcEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="mc-error"><?= mcEscape($error) ?></p><?php endif; ?>

        <?php if (!$passwordConfigured): ?>
            <p class="mc-error">Công cụ chưa bật. Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="mc-error">Hãy truy cập bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="mc-error">Không tìm thấy <code>vendor/autoload.php</code>; SSH chưa khả dụng.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= mcEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php elseif ($vpsError !== ''): ?>
            <p class="mc-error"><?= mcEscape($vpsError) ?></p>
        <?php else: ?>
            <div class="mc-row" style="justify-content: space-between">
                <h2 style="margin: 0">Domain</h2>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= mcEscape($csrf) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Đăng xuất</button>
                </form>
            </div>

            <textarea id="mc-domains" placeholder="m.meritbet411.com&#10;example.com" spellcheck="false"></textarea>

            <label for="mc-extras" style="display:block; margin-top:10px">Mapping thêm khi sửa (tuỳ chọn, mỗi dòng <code>đuôi mime</code>, ví dụ <code>webp image/webp</code>)</label>
            <textarea id="mc-extras" style="min-height: 60px" spellcheck="false"></textarea>

            <div class="mc-row">
                <fieldset class="mc-box">
                    <legend>Khi sửa</legend>
                    <label><input type="checkbox" id="mc-fix-include" checked> Thêm <code>include mime.types;</code> nếu thiếu</label>
                    <label><input type="checkbox" id="mc-cf" checked> Purge Cloudflare của domain</label>
                </fieldset>
            </div>

            <div class="mc-row">
                <button type="button" id="mc-check">Kiểm tra (chỉ đọc)</button>
                <button type="button" id="mc-apply" class="danger">Sửa Content-Type</button>
                <span id="mc-status" class="mc-muted"></span>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($authenticated && $vpsError === ''): ?>
        <section class="mc-card">
            <h3>Kết quả</h3>
            <table class="mc-table">
                <thead><tr><th>Domain</th><th>VPS</th><th>Mục</th><th>Trạng thái</th><th>Chi tiết</th><th>Ghi chú</th></tr></thead>
                <tbody id="mc-results"></tbody>
            </table>
        </section>
    <?php endif; ?>
</main>
<?php if ($authenticated && $vpsError === ''): ?>
<script>
(() => {
    const csrf = <?= json_encode($csrf) ?>;
    const $ = (id) => document.getElementById(id);
    const KIND = {public: 'Khách truy cập thấy (trước)', public_after: 'Khách truy cập thấy (sau khi sửa)', locate: 'Tìm VPS', diagnosis: 'Chẩn đoán', mime_entries: 'Số mapping trong mime.types', mime_file: 'File mime.types',
        mime_css: 'Mapping .css', mime_js: 'Mapping .js', include: 'include mime.types', default_type: 'default_type', override: 'Vhost ghi đè',
        nginx_test: 'nginx -t', backup: 'Sao lưu', write: 'Ghi mime.types', rollback: 'Khôi phục', reload: 'Reload nginx', test: 'Thử từ chính VPS',
        cloudflare: 'Cloudflare', vps: 'VPS'};
    const STATUS = {ok: 'OK', error: 'Lỗi', warn: 'Cảnh báo', unknown: 'Chưa rõ', skipped: 'Bỏ qua'};
    let busy = false;

    function addRow(domain, vps, row) {
        const tr = document.createElement('tr');
        [domain, vps, KIND[row.kind] || row.kind, null, row.detail, row.note].forEach((value, index) => {
            const td = document.createElement('td');
            if (index === 3) {
                const badge = document.createElement('span');
                badge.className = 'mc-badge ' + row.status;
                badge.textContent = STATUS[row.status] || row.status;
                td.append(badge);
            } else {
                td.textContent = value || '';
            }
            tr.append(td);
        });
        $('mc-results').append(tr);
    }

    async function post(data) {
        const body = new URLSearchParams({action: 'mc_domain', csrf_token: csrf});
        for (const [key, value] of Object.entries(data)) {
            if (Array.isArray(value)) value.forEach((v) => body.append(key + '[]', v));
            else body.append(key, value);
        }
        const response = await fetch(location.pathname, {method: 'POST', body, credentials: 'same-origin'});
        const text = await response.text();
        try { return JSON.parse(text); } catch (e) { throw new Error('Phản hồi không hợp lệ (HTTP ' + response.status + ')'); }
    }

    async function run(apply) {
        if (busy) return;
        const domains = [...new Set($('mc-domains').value.split(/[\s,;]+/).filter(Boolean))];
        if (!domains.length) { $('mc-status').textContent = 'Hãy nhập ít nhất một domain.'; return; }
        if (apply && !confirm('Sửa Content-Type cho ' + domains.length + ' domain? Với mỗi VPS, mime.types được sao lưu rồi ghi lại và nginx được reload.')) return;
        busy = true;
        ['mc-check', 'mc-apply'].forEach((id) => { $(id).disabled = true; });
        $('mc-results').replaceChildren();
        const doneVps = [];
        const doneZones = [];
        let failures = 0;

        for (let i = 0; i < domains.length; i++) {
            $('mc-status').textContent = (apply ? 'Đang sửa ' : 'Đang kiểm tra ') + (i + 1) + '/' + domains.length + ': ' + domains[i] + ' (tìm VPS có thể mất vài chục giây)...';
            try {
                const data = {domain: domains[i], apply: apply ? '1' : '0', done_vps: doneVps, done_zones: doneZones};
                if (apply) {
                    data.extras = $('mc-extras').value;
                    data.fix_include = $('mc-fix-include').checked ? '1' : '0';
                    data.purge = $('mc-cf').checked ? '1' : '0';
                }
                const result = await post(data);
                if (result.error) throw new Error(result.error);
                (result.rows || []).forEach((row) => addRow(result.domain, result.vps, row));
                if (result.errors) failures++;
                if (result.applied && result.vps_index !== null) doneVps.push(String(result.vps_index));
                if (result.zone) doneZones.push(result.zone);
            } catch (e) {
                failures++;
                addRow(domains[i], '', {kind: 'vps', status: 'error', detail: e.message, note: ''});
            }
        }

        $('mc-status').textContent = failures ? 'Xong, ' + failures + ' domain có mục lỗi. Xem bảng kết quả.' : 'Xong, không có lỗi.';
        busy = false;
        ['mc-check', 'mc-apply'].forEach((id) => { $(id).disabled = false; });
    }

    $('mc-check').addEventListener('click', () => run(false));
    $('mc-apply').addEventListener('click', () => run(true));
})();
</script>
<?php endif; ?>
</body>
</html>
