<?php

declare(strict_types=1);

use phpseclib3\Net\SSH2;

require_once __DIR__ . '/SiteAttackBlocker.php';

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

session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Strict',
]);
session_start();

if (empty($_SESSION['sab_csrf'])) {
    $_SESSION['sab_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = getenv('VPS_DNS_TOOL_PASSWORD');
if (!is_string($toolPassword) || $toolPassword === '') {
    $toolPassword = (string) ($_SERVER['VPS_DNS_TOOL_PASSWORD'] ?? $_ENV['VPS_DNS_TOOL_PASSWORD'] ?? '');
}
$passwordConfigured = strlen($toolPassword) >= 16;
$authenticated = !empty($_SESSION['sab_authenticated'])
    && (int) ($_SESSION['sab_authenticated_at'] ?? 0) > time() - 3600;
if (!$authenticated) {
    unset($_SESSION['sab_authenticated'], $_SESSION['sab_authenticated_at']);
}

function sabEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function sabLoadVpsList(string $file): array
{
    if (!is_file($file) || !is_readable($file)) {
        throw new RuntimeException('Không tìm thấy hoặc không đọc được vps.json.');
    }
    $contents = file_get_contents($file);
    if (!is_string($contents)) {
        throw new RuntimeException('Không thể đọc vps.json.');
    }
    if (strncmp($contents, "\xEF\xBB\xBF", 3) === 0) {
        $contents = substr($contents, 3);
    }
    try {
        $profiles = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('vps.json không hợp lệ.', 0, $exception);
    }
    if (!is_array($profiles)) {
        throw new RuntimeException('vps.json phải chứa danh sách VPS.');
    }

    return $profiles;
}

function sabConnect(array $vps): SSH2
{
    if (!class_exists(SSH2::class)) {
        throw new RuntimeException('Thiếu phpseclib. Hãy cài dependencies của Composer.');
    }
    $host = trim((string) ($vps['ip'] ?? ''));
    $username = trim((string) ($vps['username'] ?? ''));
    $password = (string) ($vps['password'] ?? '');
    $port = (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22);
    if (filter_var($host, FILTER_VALIDATE_IP) === false || $username === '' || $password === ''
        || $port < 1 || $port > 65535) {
        throw new RuntimeException('VPS thiếu IP, username, password SSH hợp lệ hoặc port hợp lệ.');
    }

    $ssh = new SSH2($host, $port, 10);
    $ssh->setTimeout(120);
    if (!$ssh->login($username, $password)) {
        throw new RuntimeException('Đăng nhập SSH thất bại với VPS đã chọn.');
    }

    return $ssh;
}

function sabRun(SSH2 $ssh, string $script): string
{
    $command = 'printf %s ' . escapeshellarg(base64_encode($script)) . ' | base64 -d | bash';
    $output = $ssh->exec($command);
    if (!is_string($output)) {
        throw new RuntimeException('Không nhận được kết quả từ VPS.');
    }

    return $output;
}

function sabApply(SSH2 $ssh, array $files): void
{
    $output = sabRun($ssh, SiteAttackBlocker::buildApplyScript($files));
    if (strpos($output, '__SB_OK__') !== false) {
        return;
    }
    if (strpos($output, '__SB_ROLLBACK__') !== false) {
        throw new RuntimeException("nginx -t báo lỗi nên đã khôi phục cấu hình cũ:\n" . trim(str_replace('__SB_ROLLBACK__', '', $output)));
    }

    throw new RuntimeException('Áp dụng cấu hình thất bại: ' . trim($output));
}

function sabIsValidVpsId(string $vpsId, array $vpsList): bool
{
    return $vpsId !== '' && ctype_digit($vpsId) && array_key_exists((int) $vpsId, $vpsList);
}

function sabWhitelistFromEnv(): array
{
    $value = getenv('SITE_BLOCKER_WHITELIST');

    return SiteAttackBlocker::extractRanges(is_string($value) ? $value : '');
}

$vpsList = [];
$selectedVpsId = (string) ($_POST['vps_id'] ?? '');
$selectedSite = (string) ($_POST['site'] ?? '');
$siteState = null;
$analysis = null;
$blocklist = [];
$protectedRanges = [];
$message = '';
$error = '';
$secureConnection = $isHttps || $isLoopback;
$authenticated = $authenticated && $passwordConfigured && $secureConnection;

try {
    $vpsList = sabLoadVpsList(__DIR__ . '/vps.json');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}

// API JSON: quét tổng quan một VPS. Trang gọi song song cho nhiều VPS đã chọn.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'overview_json') {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (int $status, array $payload): void {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    };
    $vpsId = (string) ($_POST['vps_id'] ?? '');
    if (!hash_equals((string) $_SESSION['sab_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $respond(403, ['error' => 'Phiên không hợp lệ. Hãy tải lại trang.']);
    }
    if (!$authenticated) {
        $respond(401, ['error' => 'Phiên đăng nhập đã hết hạn.']);
    }
    if ($error !== '' || !sabIsValidVpsId($vpsId, $vpsList)) {
        $respond(400, ['error' => $error !== '' ? $error : 'VPS không hợp lệ.']);
    }
    // Nhả khóa session để các request quét VPS khác chạy song song.
    session_write_close();
    try {
        set_time_limit(180);
        $rows = SiteAttackBlocker::parseOverview(sabRun(sabConnect($vpsList[(int) $vpsId]), SiteAttackBlocker::buildOverviewScript()));
        $respond(200, ['vps_id' => $vpsId, 'rows' => $rows]);
    } catch (Throwable $exception) {
        $respond(200, ['vps_id' => $vpsId, 'error' => $exception->getMessage()]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if (!$passwordConfigured) {
        $error = 'Công cụ chưa bật. Hãy cấu hình VPS_DNS_TOOL_PASSWORD dài ít nhất 16 ký tự cho PHP.';
    } elseif (!$secureConnection) {
        $error = 'Hãy truy cập bằng HTTPS trước khi đăng nhập.';
    } elseif (!hash_equals((string) $_SESSION['sab_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        $lockoutUntil = (int) ($_SESSION['sab_lockout_until'] ?? 0);
        if ($lockoutUntil > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $attempts = (int) ($_SESSION['sab_failed_attempts'] ?? 0) + 1;
            $_SESSION['sab_failed_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['sab_lockout_until'] = time() + 900;
                unset($_SESSION['sab_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            } else {
                $error = 'Mật khẩu không đúng.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['sab_authenticated'] = true;
            $_SESSION['sab_authenticated_at'] = time();
            $_SESSION['sab_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['sab_failed_attempts'], $_SESSION['sab_lockout_until']);
            $authenticated = true;
            $message = 'Đăng nhập thành công.';
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['sab_authenticated'], $_SESSION['sab_authenticated_at']);
        $_SESSION['sab_csrf'] = bin2hex(random_bytes(32));
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    } elseif (!$authenticated) {
        $error = 'Vui lòng đăng nhập.';
    } elseif (!sabIsValidVpsId($selectedVpsId, $vpsList)) {
        $error = 'Vui lòng chọn VPS hợp lệ.';
    } elseif (!in_array($action, ['analyze', 'block', 'unblock', 'uninstall'], true)) {
        $error = 'Thao tác không hợp lệ.';
    } elseif (!SiteAttackBlocker::isValidSiteName($selectedSite)) {
        $error = 'Website không hợp lệ.';
    } else {
        try {
            set_time_limit(180);
            $vps = $vpsList[(int) $selectedVpsId];
            $ssh = sabConnect($vps);

            {
                $siteState = SiteAttackBlocker::parseSiteState(sabRun($ssh, SiteAttackBlocker::buildSiteStateScript($selectedSite)));
                if ($siteState['vhost'] === null) {
                    throw new RuntimeException('Không tìm thấy vhost nginx của ' . $selectedSite . '.');
                }
                $protectedRanges = array_values(array_unique(array_merge(
                    $siteState['protect'],
                    SiteAttackBlocker::extractRanges((string) $vps['ip']),
                    sabWhitelistFromEnv()
                )));
                $blocklist = SiteAttackBlocker::parseBlocklist($siteState['list']);

                if ($action === 'block') {
                    $added = 0;
                    $skipped = [];
                    $notes = is_array($_POST['notes'] ?? null) ? $_POST['notes'] : [];
                    $candidates = [];
                    foreach ((array) ($_POST['ips'] ?? []) as $ip) {
                        $candidates[] = [(string) $ip, (string) ($notes[(string) $ip] ?? 'tu phan tich log')];
                    }
                    foreach (preg_split('/[\s,]+/', (string) ($_POST['manual'] ?? '')) ?: [] as $token) {
                        if ($token !== '') {
                            $candidates[] = [$token, 'them tay'];
                        }
                    }
                    foreach ($candidates as [$raw, $note]) {
                        try {
                            $entry = SiteAttackBlocker::normalizeEntry($raw);
                        } catch (InvalidArgumentException $exception) {
                            $skipped[] = $exception->getMessage();
                            continue;
                        }
                        if (SiteAttackBlocker::conflictsWithProtected($entry, $protectedRanges)) {
                            $skipped[] = $entry . ' thuộc Cloudflare, whitelist hoặc IP nội bộ';
                            continue;
                        }
                        if (!isset($blocklist[$entry])) {
                            $blocklist[$entry] = date('Y-m-d H:i') . ' ' . mb_substr($note, 0, 80);
                            $added++;
                        }
                    }
                    if (count($blocklist) > 20000) {
                        throw new RuntimeException('Danh sách chặn vượt quá 20.000 mục.');
                    }
                    sabApply($ssh, SiteAttackBlocker::buildInstallFiles($selectedSite, $siteState['vhost'], $blocklist));
                    $message = 'Đã chặn thêm ' . $added . ' mục cho ' . $selectedSite . ' (tổng ' . count($blocklist) . ').';
                    if (!SiteAttackBlocker::hasHook($siteState['vhost'])) {
                        $message .= ' Đã bật bảo vệ và bắt đầu ghi log IP thật.';
                    }
                    if ($skipped !== []) {
                        $error = 'Bỏ qua: ' . implode('; ', array_slice($skipped, 0, 10));
                    }
                } elseif ($action === 'unblock') {
                    $removed = 0;
                    foreach ((array) ($_POST['entries'] ?? []) as $entry) {
                        try {
                            $entry = SiteAttackBlocker::normalizeEntry((string) $entry, false);
                        } catch (InvalidArgumentException $exception) {
                            continue;
                        }
                        if (isset($blocklist[$entry])) {
                            unset($blocklist[$entry]);
                            $removed++;
                        }
                    }
                    sabApply($ssh, SiteAttackBlocker::buildInstallFiles($selectedSite, $siteState['vhost'], $blocklist));
                    $message = 'Đã gỡ chặn ' . $removed . ' mục.';
                } elseif ($action === 'uninstall') {
                    sabApply($ssh, SiteAttackBlocker::buildUninstallFiles($selectedSite, $siteState['vhost']));
                    $blocklist = [];
                    $message = 'Đã tắt bảo vệ và xóa danh sách chặn của ' . $selectedSite . '.';
                }

                if ($action !== 'analyze') {
                    $siteState = SiteAttackBlocker::parseSiteState(sabRun($ssh, SiteAttackBlocker::buildSiteStateScript($selectedSite)));
                    $blocklist = SiteAttackBlocker::parseBlocklist($siteState['list']);
                }
                $analysis = SiteAttackBlocker::analyze($siteState['log_lines'], $protectedRanges);
            }
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }
    }
}

$csrf = (string) $_SESSION['sab_csrf'];
$currentPage = 'site_attack_blocker';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chặn tấn công theo Website</title>
    <style>
        .sab-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .sab-card { max-width: 1300px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .sab-page h1, .sab-page h2, .sab-page h3, .sab-page p, .sab-page label, .sab-page li { color: #fff; }
        .sab-page input, .sab-page select, .sab-page textarea { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .sab-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .sab-page button.danger { background: #8c2525; border-color: #e27d7d; }
        .sab-page button.small { padding: 4px 9px; margin: 0; }
        .sab-table { width: 100%; margin-top: 14px; border-collapse: collapse; font-size: 14px; }
        .sab-table th, .sab-table td { padding: 7px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; }
        .sab-table td.num, .sab-table th.num { text-align: right; font-variant-numeric: tabular-nums; }
        .sab-table code, .sab-page code { color: #cfe9d5; overflow-wrap: anywhere; }
        .sab-table tr.hot td { background: #2a1d1d; }
        .sab-muted { color: #9fb3a5 !important; font-size: 13px; }
        .sab-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .sab-message { color: #a4ffb2 !important; white-space: pre-wrap; }
        .sab-error { color: #ff9a9a !important; white-space: pre-wrap; }
        .sab-row { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; }
        .sab-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; background: #2f3d33; }
        .sab-badge.on { background: #255a37; }
        .sab-badge.warn { background: #6b4b12; }
        .sab-badge.err { background: #6b1f1f; }
        .sab-vps-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 4px 12px; max-height: 260px; overflow-y: auto; margin: 10px 0; padding: 10px; border: 1px solid #39483d; border-radius: 6px; }
        .sab-vps-item { font-size: 14px; cursor: pointer; }
        .sab-vps-item[hidden] { display: none; }
        #sab-vps-errors li { color: #ff9a9a; }
        @media (max-width: 768px) {
            .sab-page { margin-left: 0; padding: 16px; }
            .sab-table { display: block; overflow-x: auto; }
        }
    </style>
</head>
<body>
<main class="sab-page">
    <section class="sab-card">
        <h1>Chặn tấn công theo từng Website</h1>
        <p>Phân tích log truy cập của từng website trên VPS aaPanel và chặn IP tấn công ngay trong nginx của riêng website đó.
            Không dùng Fail2ban; chặn được cả website chạy sau Cloudflare (dựa trên <code>CF-Connecting-IP</code>).</p>
        <div class="sab-note">
            IP Cloudflare, IP của chính VPS, IP nội bộ và whitelist (<code>ignoreip</code> của Fail2ban, biến
            <code>SITE_BLOCKER_WHITELIST</code>) không bao giờ bị chặn. Mỗi lần áp dụng đều chạy <code>nginx -t</code>;
            nếu lỗi sẽ tự khôi phục cấu hình cũ. Nếu sửa website trong aaPanel làm mất hook, công cụ sẽ báo để cài lại.
        </div>

        <?php if (!$passwordConfigured): ?>
            <p class="sab-error">Công cụ chưa bật. Hãy cấu hình biến môi trường <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự cho PHP.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="sab-error">Hãy truy cập trang này bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="sab-error">Không tìm thấy <code>vendor/autoload.php</code>; SSH chưa khả dụng.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= sabEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php else: ?>
            <div class="sab-row" style="justify-content: space-between">
                <h2 style="margin: 0">Chọn VPS cần quét</h2>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= sabEscape($csrf) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Đăng xuất</button>
                </form>
            </div>
            <div class="sab-row">
                <input type="search" id="sab-vps-filter" placeholder="Lọc theo IP hoặc tên VPS" style="min-width: 260px">
                <button type="button" class="small" id="sab-vps-all">Chọn tất cả</button>
                <button type="button" class="small" id="sab-vps-none">Bỏ chọn</button>
                <label for="sab-concurrency" class="sab-muted">Quét song song</label>
                <select id="sab-concurrency"><?php foreach ([1, 2, 4, 6, 8] as $n): ?><option value="<?= $n ?>" <?= $n === 4 ? 'selected' : '' ?>><?= $n ?> VPS</option><?php endforeach; ?></select>
            </div>
            <div class="sab-vps-grid" id="sab-vps-grid">
                <?php foreach ($vpsList as $index => $vps): ?>
                    <?php if (is_array($vps) && !empty($vps['ip'])): ?>
                        <?php $label = trim((string) ($vps['info'] ?? $vps['name'] ?? ''));
                        $label = ($label !== '' ? $label . ' - ' : '') . (string) $vps['ip']; ?>
                        <label class="sab-vps-item" data-search="<?= sabEscape(strtolower($label)) ?>">
                            <input type="checkbox" class="sab-vps" value="<?= (int) $index ?>" data-label="<?= sabEscape($label) ?>"
                                <?= $selectedVpsId === (string) $index ? 'checked' : '' ?>>
                            <?= sabEscape($label) ?>
                        </label>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <button type="button" id="sab-scan">Quét các VPS đã chọn (2 giờ gần nhất)</button>
            <span class="sab-muted" id="sab-scan-status"></span>
        <?php endif; ?>

        <?php if ($message !== ''): ?><p class="sab-message"><?= sabEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="sab-error"><?= sabEscape($error) ?></p><?php endif; ?>
    </section>

    <?php if ($authenticated): ?>
        <section class="sab-card" id="sab-overview" hidden>
            <h2>Website trên các VPS đã quét (<span id="sab-site-count">0</span>)</h2>
            <p class="sab-muted">Đếm trong 2 giờ gần nhất từ 10.000 dòng log cuối của mỗi site, sắp xếp theo số request tấn công.
                “Phân tích” mở trong tab mới để giữ bảng này.</p>
            <ul id="sab-vps-errors"></ul>
            <div class="sab-row">
                <input type="search" id="sab-site-filter" placeholder="Lọc website" style="min-width: 260px">
                <label class="sab-muted"><input type="checkbox" id="sab-only-attacked"> Chỉ site có tấn công</label>
            </div>
            <table class="sab-table">
                <thead><tr><th>VPS</th><th>Website</th><th class="num">Request</th><th class="num">Dò mật khẩu</th><th class="num">Quét file</th><th>Bảo vệ</th><th class="num">IP đang chặn</th><th></th></tr></thead>
                <tbody id="sab-overview-body"></tbody>
            </table>
        </section>
    <?php endif; ?>

    <?php if ($authenticated && is_array($siteState) && is_array($analysis)): ?>
        <?php $hooked = $siteState['vhost'] !== null && SiteAttackBlocker::hasHook($siteState['vhost']);
        $usingRealIpLog = strpos($siteState['source'], SiteAttackBlocker::LOG_DIR . '/') === 0; ?>
        <section class="sab-card">
            <p class="sab-muted">VPS: <code><?= sabEscape((string) ($vpsList[(int) $selectedVpsId]['ip'] ?? '')) ?></code></p>
            <h2><?= sabEscape($selectedSite) ?>
                <?php if ($hooked): ?><span class="sab-badge on">Bảo vệ đang bật</span>
                <?php else: ?><span class="sab-badge">Chưa bật bảo vệ</span><?php endif; ?></h2>
            <p class="sab-muted">Nguồn log: <code><?= sabEscape($siteState['source']) ?></code> ·
                <?= number_format($analysis['parsed_lines']) ?> dòng ·
                từ <?= sabEscape((string) $analysis['first_time']) ?> đến <?= sabEscape((string) $analysis['last_time']) ?> ·
                <?= $analysis['suggested_count'] ?> IP được đề xuất chặn</p>

            <?php if (!$hooked && count($blocklist) > 0): ?>
                <p class="sab-error">Website có danh sách chặn nhưng vhost đã mất hook (thường do sửa website trong aaPanel). Bấm “Chặn IP đã chọn” để cài lại.</p>
            <?php endif; ?>
            <?php if ($analysis['cloudflare_share'] > 0.5 && !$usingRealIpLog): ?>
                <div class="sab-note">Log này chủ yếu là IP Cloudflare (<?= (int) round($analysis['cloudflare_share'] * 100) ?>%), nên chưa thấy IP thật của kẻ tấn công.
                    Bấm “Bật bảo vệ” để bắt đầu ghi log IP thật vào <code><?= sabEscape(SiteAttackBlocker::LOG_DIR) ?>/</code>, rồi phân tích lại sau vài phút.</div>
            <?php endif; ?>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= sabEscape($csrf) ?>">
                <input type="hidden" name="vps_id" value="<?= sabEscape($selectedVpsId) ?>">
                <input type="hidden" name="site" value="<?= sabEscape($selectedSite) ?>">
                <table class="sab-table">
                    <thead><tr><th><input type="checkbox" id="sab-select-suggested" title="Chọn các IP đề xuất"></th><th>IP</th><th class="num">Request</th><th class="num">Đỉnh/phút</th><th class="num">Dò MK</th><th class="num">Quét</th><th class="num">404</th><th>Lý do / URL nhiều nhất</th><th>User-Agent</th></tr></thead>
                    <tbody>
                    <?php foreach ($analysis['ips'] as $ip): ?>
                        <?php $alreadyBlocked = isset($blocklist[$ip['ip']]); ?>
                        <tr class="<?= $ip['suggested'] && !$alreadyBlocked ? 'hot' : '' ?>">
                            <td>
                                <?php if ($ip['protected']): ?><span class="sab-badge" title="Cloudflare / whitelist / nội bộ">Bảo vệ</span>
                                <?php elseif ($alreadyBlocked): ?><span class="sab-badge on">Đã chặn</span>
                                <?php else: ?>
                                    <input type="checkbox" name="ips[]" value="<?= sabEscape($ip['ip']) ?>" class="<?= $ip['suggested'] ? 'sab-suggested' : '' ?>" <?= $ip['suggested'] ? 'checked' : '' ?>>
                                    <input type="hidden" name="notes[<?= sabEscape($ip['ip']) ?>]" value="<?= sabEscape(implode(', ', $ip['reasons'])) ?>">
                                <?php endif; ?>
                            </td>
                            <td><code><?= sabEscape($ip['ip']) ?></code></td>
                            <td class="num"><?= number_format($ip['requests']) ?></td>
                            <td class="num"><?= number_format($ip['peak_per_minute']) ?></td>
                            <td class="num"><?= number_format($ip['brute']) ?></td>
                            <td class="num"><?= number_format($ip['scan']) ?></td>
                            <td class="num"><?= number_format($ip['not_found']) ?></td>
                            <td>
                                <?php if ($ip['reasons'] !== []): ?><b><?= sabEscape(implode(', ', $ip['reasons'])) ?></b><br><?php endif; ?>
                                <?php foreach ($ip['top_paths'] as $path => $count): ?>
                                    <span class="sab-muted"><?= (int) $count ?>× <code><?= sabEscape(mb_strimwidth((string) $path, 0, 70, '…')) ?></code></span><br>
                                <?php endforeach; ?>
                            </td>
                            <td class="sab-muted"><?= sabEscape(mb_strimwidth($ip['top_ua'], 0, 60, '…')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p><label for="manual">Thêm IP/CIDR thủ công (mỗi dòng một mục, CIDR tối thiểu /16 cho IPv4):</label><br>
                    <textarea id="manual" name="manual" rows="3" cols="50" placeholder="1.2.3.4&#10;5.6.7.0/24"></textarea></p>
                <button type="submit" name="action" value="block" onclick="return confirm('Chặn các IP đã chọn cho website này?')"><?= $hooked ? 'Chặn IP đã chọn' : 'Bật bảo vệ và chặn IP đã chọn' ?></button>
                <button type="submit" name="action" value="analyze">Phân tích lại</button>
            </form>
        </section>

        <section class="sab-card">
            <h3>Danh sách đang chặn (<?= count($blocklist) ?>)</h3>
            <?php if ($blocklist === []): ?>
                <p class="sab-muted">Chưa chặn IP nào cho website này.</p>
            <?php else: ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= sabEscape($csrf) ?>">
                    <input type="hidden" name="vps_id" value="<?= sabEscape($selectedVpsId) ?>">
                    <input type="hidden" name="site" value="<?= sabEscape($selectedSite) ?>">
                    <table class="sab-table">
                        <thead><tr><th></th><th>IP / CIDR</th><th>Ghi chú</th></tr></thead>
                        <tbody>
                        <?php foreach ($blocklist as $entry => $note): ?>
                            <tr><td><input type="checkbox" name="entries[]" value="<?= sabEscape((string) $entry) ?>"></td>
                                <td><code><?= sabEscape((string) $entry) ?></code></td>
                                <td class="sab-muted"><?= sabEscape($note) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <button type="submit" name="action" value="unblock">Gỡ chặn mục đã chọn</button>
                </form>
            <?php endif; ?>
            <?php if ($hooked): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= sabEscape($csrf) ?>">
                    <input type="hidden" name="vps_id" value="<?= sabEscape($selectedVpsId) ?>">
                    <input type="hidden" name="site" value="<?= sabEscape($selectedSite) ?>">
                    <button class="danger" type="submit" name="action" value="uninstall"
                        onclick="return confirm('Tắt bảo vệ: gỡ hook khỏi vhost và xóa toàn bộ danh sách chặn của website này?')">Tắt bảo vệ website này</button>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<script>
(function () {
    const scanButton = document.getElementById('sab-scan');
    if (!scanButton) {
        return;
    }
    const csrf = <?= json_encode($csrf) ?>;
    const storageKey = 'sab_selected_vps';
    const boxes = Array.from(document.querySelectorAll('input.sab-vps'));
    const status = document.getElementById('sab-scan-status');
    const overview = document.getElementById('sab-overview');
    const body = document.getElementById('sab-overview-body');
    const errors = document.getElementById('sab-vps-errors');
    const siteFilter = document.getElementById('sab-site-filter');
    const onlyAttacked = document.getElementById('sab-only-attacked');
    let rows = [];

    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(saved) && !boxes.some(function (b) { return b.checked; })) {
            boxes.forEach(function (b) { b.checked = saved.indexOf(b.value) !== -1; });
        }
    } catch (e) { /* bỏ qua lựa chọn đã lưu bị hỏng */ }

    function saveSelection() {
        localStorage.setItem(storageKey, JSON.stringify(boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; })));
    }
    boxes.forEach(function (b) { b.addEventListener('change', saveSelection); });

    document.getElementById('sab-vps-filter').addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('.sab-vps-item').forEach(function (item) {
            item.hidden = q !== '' && item.dataset.search.indexOf(q) === -1;
        });
    });
    function setVisible(checked) {
        document.querySelectorAll('.sab-vps-item').forEach(function (item) {
            if (!item.hidden) { item.querySelector('input').checked = checked; }
        });
        saveSelection();
    }
    document.getElementById('sab-vps-all').addEventListener('click', function () { setVisible(true); });
    document.getElementById('sab-vps-none').addEventListener('click', function () { setVisible(false); });

    function el(tag, text, className) {
        const node = document.createElement(tag);
        if (text !== undefined && text !== null) { node.textContent = String(text); }
        if (className) { node.className = className; }
        return node;
    }
    function hidden(name, value) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        return input;
    }

    function render() {
        const q = siteFilter.value.trim().toLowerCase();
        const visible = rows.filter(function (r) {
            return (q === '' || r.site.toLowerCase().indexOf(q) !== -1 || r.vpsLabel.toLowerCase().indexOf(q) !== -1)
                && (!onlyAttacked.checked || r.brute + r.scan > 0);
        });
        visible.sort(function (a, b) { return (b.brute + b.scan) - (a.brute + a.scan) || b.requests - a.requests; });
        body.replaceChildren();
        visible.forEach(function (r) {
            const tr = el('tr', null, r.brute + r.scan >= 50 ? 'hot' : '');
            tr.appendChild(el('td', r.vpsIp, 'sab-muted'));
            const siteCell = el('td');
            siteCell.appendChild(el('code', r.site));
            tr.appendChild(siteCell);
            [r.requests, r.brute, r.scan].forEach(function (n) { tr.appendChild(el('td', n.toLocaleString('vi-VN'), 'num')); });
            const prot = el('td');
            prot.appendChild(r.hooked ? el('span', 'Đang bật', 'sab-badge on')
                : (r.blocked > 0 ? el('span', 'Mất hook', 'sab-badge warn') : el('span', 'Chưa bật', 'sab-badge')));
            tr.appendChild(prot);
            tr.appendChild(el('td', r.blocked.toLocaleString('vi-VN'), 'num'));
            const actionCell = el('td');
            const form = document.createElement('form');
            form.method = 'post';
            form.target = '_blank';
            form.appendChild(hidden('csrf_token', csrf));
            form.appendChild(hidden('vps_id', r.vpsId));
            form.appendChild(hidden('site', r.site));
            form.appendChild(hidden('action', 'analyze'));
            const button = el('button', 'Phân tích', 'small');
            button.type = 'submit';
            form.appendChild(button);
            actionCell.appendChild(form);
            tr.appendChild(actionCell);
            body.appendChild(tr);
        });
        document.getElementById('sab-site-count').textContent = visible.length + ' / ' + rows.length;
    }
    siteFilter.addEventListener('input', render);
    onlyAttacked.addEventListener('change', render);

    async function scanOne(box) {
        const data = new FormData();
        data.append('csrf_token', csrf);
        data.append('action', 'overview_json');
        data.append('vps_id', box.value);
        const label = box.dataset.label;
        const ip = label.split(' - ').pop();
        try {
            const response = await fetch(window.location.pathname, { method: 'POST', body: data, credentials: 'same-origin' });
            const json = await response.json();
            if (json.error) { throw new Error(json.error); }
            json.rows.forEach(function (r) {
                r.vpsId = box.value;
                r.vpsLabel = label;
                r.vpsIp = ip;
                rows.push(r);
            });
        } catch (e) {
            errors.appendChild(el('li', label + ': ' + e.message));
        }
    }

    scanButton.addEventListener('click', async function () {
        const selected = boxes.filter(function (b) { return b.checked; });
        if (selected.length === 0) {
            status.textContent = 'Hãy chọn ít nhất một VPS.';
            return;
        }
        const concurrency = parseInt(document.getElementById('sab-concurrency').value, 10) || 4;
        rows = [];
        errors.replaceChildren();
        overview.hidden = false;
        scanButton.disabled = true;
        let done = 0;
        const queue = selected.slice();
        status.textContent = 'Đang quét 0 / ' + selected.length + ' VPS…';
        async function worker() {
            while (queue.length > 0) {
                await scanOne(queue.shift());
                done++;
                status.textContent = 'Đang quét ' + done + ' / ' + selected.length + ' VPS…';
                render();
            }
        }
        const workers = [];
        for (let i = 0; i < Math.min(concurrency, selected.length); i++) { workers.push(worker()); }
        await Promise.all(workers);
        scanButton.disabled = false;
        status.textContent = 'Đã quét xong ' + selected.length + ' VPS, ' + rows.length + ' website'
            + (errors.children.length ? ', ' + errors.children.length + ' VPS lỗi.' : '.');
    });
})();

    const sabSelect = document.getElementById('sab-select-suggested');
    if (sabSelect) {
        sabSelect.checked = true;
        sabSelect.addEventListener('change', function () {
            document.querySelectorAll('input.sab-suggested').forEach(function (box) { box.checked = sabSelect.checked; });
        });
    }
</script>
</body>
</html>
