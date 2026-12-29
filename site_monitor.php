<?php

declare(strict_types=1);

require_once __DIR__ . '/SiteMonitor.php';
require_once __DIR__ . '/SiteDecommissioner.php';
require_once __DIR__ . '/includes/tool_env.php';
date_default_timezone_set(toolEnv('TIMEZONE', 'Asia/Ho_Chi_Minh') ?: 'Asia/Ho_Chi_Minh');

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off';
$remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$isLoopback = $remoteAddress === '::1'
    || filter_var($remoteAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && strpos($remoteAddress, '127.') === 0;

session_set_cookie_params(['httponly' => true, 'secure' => $isHttps, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['sm_csrf'])) {
    $_SESSION['sm_csrf'] = bin2hex(random_bytes(32));
}
$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
// Trang để mở theo dõi lâu: phiên 8 giờ.
$authenticated = (int) ($_SESSION['sm_authenticated_at'] ?? 0) > time() - 28800 && $passwordConfigured && $secureConnection;

function smEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$dir = SiteMonitor::storageDir();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$action = (string) ($_POST['action'] ?? '');
$csrfValid = hash_equals((string) $_SESSION['sm_csrf'], (string) ($_POST['csrf_token'] ?? ''));

// ---- API JSON ----
if ($isPost && in_array($action, ['data', 'run', 'status', 'cleanup_list', 'cleanup_run', 'cleanup_stop', 'cleanup_status'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!$csrfValid || !$authenticated) {
        $respond(['error' => 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang.']);
    }
    session_write_close();
    try {
        CpuMonitor::ensureStorage($dir);
        $run = CpuMonitor::readJson($dir . '/run.json');
        if ($action === 'status') {
            $running = CpuMonitor::isRunning($dir);
            $respond(['now' => time(), 'running' => $running, 'start' => (int) ($run['start'] ?? 0), 'end' => (int) ($run['end'] ?? 0),
                'progress' => $running ? CpuMonitor::readJson($dir . '/progress.json') : []]);
        }
        if (strncmp($action, 'cleanup_', 8) === 0) {
            $db = SiteMonitor::openDb($dir);
            $config = SiteMonitor::loadConfig($dir);
            if ($action === 'cleanup_list') {
                set_time_limit(180);
                $sites = SiteMonitor::cleanupCandidates($db, $config, time(), true);
                $gone = SiteMonitor::nxdomain(array_values(array_unique(array_column($sites, 'domain'))), $dnsErrors);
                if ($dnsErrors !== [] && !in_array(true, $gone, true)) {
                    $respond(['error' => 'Không hỏi được Google/Cloudflare DNS: ' . reset($dnsErrors)]);
                }
                $respond(['unknown' => count($dnsErrors), 'sites' => array_map(static fn ($r) => ['key' => $r['ip'] . '|' . $r['domain'], 'ip' => $r['ip'], 'domain' => $r['domain'],
                    'since' => (int) $r['since'], 'gone' => $gone[$r['domain']]], $sites)]);
            }
            if ($action === 'cleanup_stop') {
                file_put_contents($dir . '/cleanup.stop', '1');
            }
            if ($action === 'cleanup_run') {
                if (($_POST['confirm'] ?? '') !== SiteDecommissioner::CONFIRM_WORD) {
                    $respond(['error' => 'Hãy gõ ' . SiteDecommissioner::CONFIRM_WORD . ' để xác nhận.']);
                }
                if (CpuMonitor::isRunning($dir, 'cleanup.lock')) {
                    $respond(['error' => 'Một đợt xoá khác đang chạy.']);
                }
                $keys = array_flip(array_filter((array) json_decode((string) ($_POST['sites'] ?? ''), true), 'is_string'));
                $chosen = [];
                foreach (SiteMonitor::cleanupCandidates($db, $config, time(), true) as $r) {
                    if (isset($keys[$r['ip'] . '|' . $r['domain']])) {
                        $chosen[(int) $r['id']] = $r['ip'] . '|' . $r['domain'];
                    }
                }
                if ($chosen === []) {
                    $respond(['error' => 'Không có site nào đủ điều kiện trong các site đã chọn.']);
                }
                CpuMonitor::writeJson($dir . '/cleanup_request.json', ['time' => time(), 'sites' => $chosen]);
                $error = CpuMonitor::launchBackground(CpuMonitor::phpCli(toolEnv('CPU_MONITOR_PHP')), __DIR__ . DIRECTORY_SEPARATOR . 'site_dns_cleanup.php');
                if ($error !== '') {
                    @unlink($dir . '/cleanup_request.json');
                    $respond(['error' => $error]);
                }
            }
            $respond(SiteMonitor::cleanupStatus($db, $dir));
        }
        if ($action === 'run') {
            if (!SiteMonitor::loadConfig($dir)['enabled']) {
                $respond(['error' => 'Theo dõi đang tắt. Bật lại trong Cài đặt.']);
            }
            if (!empty($_POST['refresh'])) {
                file_put_contents($dir . '/refresh.flag', '1');
            }
            if (CpuMonitor::isRunning($dir)) {
                $respond(['ok' => true, 'message' => 'Một lượt kiểm tra đang chạy.']);
            }
            // Tự chạy từ trình duyệt: nhiều tab và lịch hệ thống vẫn chỉ 5 phút một lượt.
            if (!empty($_POST['auto']) && !SiteMonitor::isDue((int) ($run['start'] ?? 0), time())) {
                $respond(['ok' => true, 'message' => 'Chưa đến lượt.']);
            }
            $error = CpuMonitor::launchBackground(CpuMonitor::phpCli(toolEnv('CPU_MONITOR_PHP')), __DIR__ . DIRECTORY_SEPARATOR . 'site_monitor_run.php');
            $respond($error === '' ? ['ok' => true, 'message' => 'Đã bắt đầu kiểm tra.'] : ['error' => $error]);
        }
        $respond(SiteMonitor::dashboard(SiteMonitor::openDb($dir), time()) + [
            'now' => time(), 'running' => CpuMonitor::isRunning($dir), 'enabled' => SiteMonitor::loadConfig($dir)['enabled'],
            'ignore' => SiteMonitor::loadConfig($dir)['ignore'],
            'start' => (int) ($run['start'] ?? 0), 'end' => (int) ($run['end'] ?? 0), 'message' => (string) ($run['message'] ?? ''),
        ]);
    } catch (Throwable $e) {
        $respond(['error' => $e->getMessage()]);
    }
}

// ---- Biểu mẫu ----
$message = '';
$error = '';
if ($isPost) {
    if (!$passwordConfigured || !$secureConnection) {
        $error = 'Công cụ chưa sẵn sàng.';
    } elseif (!$csrfValid) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        if ((int) ($_SESSION['sm_lockout_until'] ?? 0) > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $_SESSION['sm_failed_attempts'] = (int) ($_SESSION['sm_failed_attempts'] ?? 0) + 1;
            $error = 'Mật khẩu không đúng.';
            if ($_SESSION['sm_failed_attempts'] >= 5) {
                $_SESSION['sm_lockout_until'] = time() + 900;
                unset($_SESSION['sm_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['sm_authenticated_at'] = time();
            $_SESSION['sm_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['sm_failed_attempts'], $_SESSION['sm_lockout_until']);
            $authenticated = true;
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['sm_authenticated_at']);
        $_SESSION['sm_csrf'] = bin2hex(random_bytes(32));
        $authenticated = false;
    } elseif (!$authenticated) {
        $error = 'Vui lòng đăng nhập.';
    } elseif ($action === 'config') {
        try {
            CpuMonitor::ensureStorage($dir);
            CpuMonitor::writeJson($dir . '/config.json', SiteMonitor::normalizeConfig([
                'enabled' => !empty($_POST['enabled']),
                'telegram' => !empty($_POST['telegram']),
                'describe' => !empty($_POST['describe']),
                'autodelete' => !empty($_POST['autodelete']),
                'delete_days' => $_POST['delete_days'] ?? 3,
                'delete_per_day' => $_POST['delete_per_day'] ?? 100,
                'confirm' => $_POST['confirm'] ?? 2,
                'concurrency' => $_POST['concurrency'] ?? 200,
                'timeout' => $_POST['timeout'] ?? 15,
                'refresh_minutes' => $_POST['refresh_minutes'] ?? 60,
                'ignore' => preg_split('/[\s,]+/', (string) ($_POST['ignore'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
            ]));
            $message = 'Đã lưu cài đặt, áp dụng từ lượt kiểm tra tới.';
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$csrf = (string) $_SESSION['sm_csrf'];
$config = SiteMonitor::loadConfig($dir);
$cleanup = $authenticated ? SiteMonitor::openDb($dir)->query('SELECT * FROM cleanup ORDER BY id DESC LIMIT 100')->fetchAll() : [];
$telegramReady = CpuMonitor::telegramSettings('toolEnv')['ready'];
$php = CpuMonitor::phpCli(toolEnv('CPU_MONITOR_PHP')) ?: 'php';
$script = __DIR__ . DIRECTORY_SEPARATOR . 'site_monitor_run.php';
$command = PHP_OS_FAMILY === 'Windows'
    ? 'schtasks /Create /TN "Site Monitor VPS" /SC MINUTE /MO 5 /F /TR "\"' . preg_replace('/php\.exe$/i', 'php-win.exe', $php) . '\" \"' . $script . '\""'
    : '*/5 * * * * ' . $php . ' ' . $script . ' >/dev/null 2>&1';
$currentPage = 'site_monitor';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Theo dõi trạng thái website</title>
    <style>
        body { margin: 0; background: #101510; }
        .sm-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .sm-card { max-width: 1300px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .sm-page h1, .sm-page h2, .sm-page p, .sm-page label { color: #fff; }
        .sm-page input, .sm-page select, .sm-page textarea { max-width: 100%; box-sizing: border-box; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .sm-page button { padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .sm-page button:disabled { opacity: .5; cursor: default; }
        .sm-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 10px 0; }
        .sm-muted { color: #9fb3a5 !important; font-size: 13px; }
        .sm-error { color: #ff9a9a !important; }
        .sm-message { color: #a4ffb2 !important; }
        .sm-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .sm-note pre { white-space: pre-wrap; overflow-wrap: anywhere; color: #cfe9d5; }
        .sm-stats { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; margin: 14px 0; }
        .sm-page .sm-stat { padding: 10px 12px; text-align: left; border: 1px solid #39483d; border-radius: 8px; background: #101510; }
        .sm-page .sm-stat[aria-pressed="true"] { border-color: #69b57d; background: #21402b; }
        .sm-stat b { display: block; font-size: 22px; }
        .sm-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .sm-table th, .sm-table td { padding: 7px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; overflow-wrap: anywhere; }
        .sm-table .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .sm-table .ip { white-space: nowrap; }
        .sm-table a { color: #a4e0b4; }
        .sm-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; white-space: nowrap; background: #2f3d33; }
        .sm-badge.on { background: #255a37; } .sm-badge.warn { background: #6b4b12; } .sm-badge.err { background: #6b1f1f; }
        .sm-progress { max-width: 900px; margin: 12px 0; }
        .sm-progress progress { width: 100%; height: 14px; accent-color: #69b57d; }
        .sm-settings label { display: block; margin: 10px 0; }
        .sm-card summary { cursor: pointer; }
        @media (max-width: 768px) { .sm-page { margin-left: 0; padding: 16px; } .sm-table { display: block; overflow-x: auto; } }
    </style>
</head>
<body>
<?php include __DIR__ . '/includes/main_navigation.php'; ?>
<main class="sm-page">
    <section class="sm-card">
        <h1>Theo dõi trạng thái website</h1>
        <?php if ($message !== ''): ?><p class="sm-message" role="status"><?= smEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="sm-error" role="alert"><?= smEscape($error) ?></p><?php endif; ?>
        <?php if (!$passwordConfigured): ?>
            <p class="sm-error">Công cụ chưa bật. Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="sm-error">Hãy truy cập bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" class="sm-row">
                <input type="hidden" name="csrf_token" value="<?= smEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php else: ?>
            <p class="sm-muted" id="sm-status" role="status">Đang tải…</p>
            <div class="sm-row">
                <button type="button" id="sm-run">Kiểm tra ngay</button>
                <button type="button" id="sm-refresh">Đọc lại danh sách site và kiểm tra</button>
                <form method="post"><input type="hidden" name="csrf_token" value="<?= smEscape($csrf) ?>"><input type="hidden" name="action" value="logout"><button type="submit">Đăng xuất</button></form>
            </div>
            <div class="sm-row">
                <label><input type="checkbox" id="sm-auto"> Tự chạy từ trình duyệt mỗi <?= SiteMonitor::INTERVAL_MINUTES ?> phút khi trang này đang mở</label>
                <span class="sm-muted" id="sm-next"></span>
            </div>
            <div class="sm-progress" id="sm-progress" hidden>
                <progress id="sm-bar" max="1" aria-label="Tiến độ kiểm tra"></progress>
                <span class="sm-muted" id="sm-progress-text"></span>
            </div>
            <div class="sm-note" id="sm-stale" hidden>
                Hơn 15 phút chưa có lượt kiểm tra nào hoàn tất. Lịch chạy 5 phút/lần có thể chưa được tạo hoặc đã dừng. Lệnh tạo lịch:
                <pre><?= smEscape($command) ?></pre>
            </div>
            <div class="sm-note" id="sm-vps-errors" hidden></div>
            <div class="sm-stats" id="sm-stats"></div>
            <div class="sm-row">
                <input type="search" id="sm-search" placeholder="Tìm domain hoặc lý do" aria-label="Tìm domain hoặc lý do">
                <select id="sm-vps" aria-label="Lọc theo VPS"><option value="">Mọi VPS</option></select>
                <select id="sm-sort" aria-label="Sắp xếp">
                    <option value="since">Mới đổi trạng thái trước</option>
                    <option value="domain">Theo tên domain</option>
                    <option value="ms">Chậm nhất trước</option>
                    <option value="uptime">Uptime thấp nhất trước</option>
                </select>
                <span class="sm-muted" id="sm-count"></span>
            </div>
            <table class="sm-table">
                <thead><tr><th>Domain</th><th>VPS</th><th>Trạng thái</th><th>Chi tiết</th><th class="num">HTTP</th><th class="num">Phản hồi</th><th class="num">Uptime 7 ngày</th><th class="num">Trạng thái này từ</th></tr></thead>
                <tbody id="sm-rows"></tbody>
            </table>
            <div class="sm-row"><button type="button" id="sm-more" hidden>Hiện thêm</button></div>
        <?php endif; ?>
    </section>

    <?php if ($authenticated): ?>
        <section class="sm-card">
            <h2>Sự cố gần đây</h2>
            <p class="sm-muted">Site đang chạy tốt rồi bị lỗi. Site đã hỏng sẵn từ lần đầu theo dõi không nằm ở đây.</p>
            <table class="sm-table">
                <thead><tr><th>Domain</th><th>VPS</th><th>Lý do</th><th>Bắt đầu</th><th>Kết thúc</th></tr></thead>
                <tbody id="sm-incidents"></tbody>
            </table>
        </section>
        <section class="sm-card">
            <h2>Xoá ngay site không phân giải được DNS</h2>
            <p class="sm-muted">Không chờ đủ số ngày. Mỗi site được sao lưu vào <code>/www/backup/site_decommission/</code> trên VPS rồi mới xoá site, thư mục, database và FTP. Domain vẫn còn đăng ký (chỉ thiếu bản ghi) hoặc DNS đang lỗi thì không xoá.</p>
            <div class="sm-row">
                <button type="button" id="sm-del-list">Lấy danh sách</button>
                <button type="button" id="sm-del-stop" hidden>Dừng sau site hiện tại</button>
                <span class="sm-muted" id="sm-del-status" role="status"></span>
            </div>
            <div class="sm-progress" id="sm-del-progress" hidden><progress id="sm-del-bar" max="1" aria-label="Tiến độ xoá"></progress></div>
            <div id="sm-del-pick" hidden>
                <div class="sm-row">
                    <label><input type="checkbox" id="sm-del-all" checked> Chọn tất cả</label>
                    <label>Gõ <code><?= SiteDecommissioner::CONFIRM_WORD ?></code> để xác nhận <input type="text" id="sm-del-confirm" size="6" autocomplete="off"></label>
                    <button type="button" id="sm-del-run" disabled>Xoá ngay</button>
                </div>
                <div style="max-height:420px;overflow:auto"><table class="sm-table">
                    <thead><tr><th>Xoá</th><th>Domain</th><th>VPS</th><th>Mất DNS từ</th></tr></thead>
                    <tbody id="sm-del-rows"></tbody>
                </table></div>
            </div>
            <div id="sm-del-results" hidden style="max-height:420px;overflow:auto"><table class="sm-table">
                <thead><tr><th>Domain</th><th>VPS</th><th>Kết quả</th><th>Chi tiết</th></tr></thead>
                <tbody id="sm-del-log"></tbody>
            </table></div>
        </section>
        <?php if ($cleanup !== []): ?>
        <section class="sm-card">
            <h2>Nhật ký xoá site mất DNS (100 dòng gần nhất)</h2>
            <table class="sm-table">
                <thead><tr><th>Lúc</th><th>Domain</th><th>VPS</th><th>Kết quả</th><th>Chi tiết</th></tr></thead>
                <tbody>
                <?php foreach ($cleanup as $c): ?>
                    <tr><td><?= date('d/m H:i', (int) $c['time']) ?></td><td><?= smEscape($c['domain']) ?></td><td><?= smEscape($c['ip']) ?></td>
                        <td><?= ['deleted' => 'Đã xoá', 'skipped' => 'Giữ lại', 'error' => 'Lỗi'][$c['result']] ?? '' ?></td><td><?= smEscape($c['detail']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
        <?php endif; ?>
        <section class="sm-card">
            <details class="sm-settings">
                <summary>Cài đặt</summary>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= smEscape($csrf) ?>">
                    <input type="hidden" name="action" value="config">
                    <label><input type="checkbox" name="enabled" value="1" <?= $config['enabled'] ? 'checked' : '' ?>> Bật theo dõi</label>
                    <label><input type="checkbox" name="telegram" value="1" <?= $config['telegram'] ? 'checked' : '' ?>> Gửi Telegram khi có site mới lỗi hoặc đổi sang lỗi khác<?= $telegramReady ? '' : ' (chưa cấu hình bot trong .env)' ?></label>
                    <label><input type="checkbox" name="describe" value="1" <?= $config['describe'] ? 'checked' : '' ?>> Ghi trạng thái vào mô tả site trong aaPanel, ví dụ <code>[OK]</code>, <code>[LỖI 522]</code> (giữ nguyên mô tả cũ phía sau; bỏ tick sẽ gỡ nhãn)</label>
                    <label><input type="checkbox" name="autodelete" value="1" <?= $config['autodelete'] ? 'checked' : '' ?>> <strong>Tự xoá site mất DNS</strong>: sao lưu rồi xoá site, thư mục và database khi domain không còn tồn tại</label>
                    <label>Xoá khi mất DNS liên tục <input type="number" name="delete_days" min="1" max="90" value="<?= $config['delete_days'] ?>"> ngày, tối đa <input type="number" name="delete_per_day" min="1" max="500" value="<?= $config['delete_per_day'] ?>"> site mỗi ngày</label>
                    <label>Báo sự cố sau <input type="number" name="confirm" min="1" max="12" value="<?= $config['confirm'] ?>"> lượt liên tiếp</label>
                    <label>Số site kiểm tra cùng lúc <input type="number" name="concurrency" min="5" max="300" value="<?= $config['concurrency'] ?>"></label>
                    <label>Chờ tối đa mỗi site <input type="number" name="timeout" min="5" max="30" value="<?= $config['timeout'] ?>"> giây</label>
                    <label>Đọc lại danh sách site mỗi <input type="number" name="refresh_minutes" min="10" max="1440" value="<?= $config['refresh_minutes'] ?>"> phút</label>
                    <label>Domain không kiểm tra, không tự xoá (mỗi dòng một domain)<br><textarea name="ignore" rows="5" cols="50"><?= smEscape(implode("\n", $config['ignore'])) ?></textarea></label>
                    <button type="submit">Lưu cài đặt</button>
                </form>
            </details>
        </section>
    <?php endif; ?>
</main>
<?php if ($authenticated): ?>
<script>
(function () {
    const csrf = <?= json_encode($csrf) ?>;
    const STATUS = <?= json_encode(SiteMonitor::STATUS, JSON_UNESCAPED_UNICODE) ?>;
    const PAGE = 200;
    const $ = function (id) { return document.getElementById(id); };
    let data = null, filter = 'problem', limit = PAGE, timer = null;
    const INTERVAL = <?= SiteMonitor::INTERVAL_MINUTES * 60 ?>;
    let status = null, clockSkew = 0, launching = false, retryAt = 0;

    // Chỉ gán textContent: tên domain, lý do lấy từ bên ngoài.
    function cell(row, text, className) {
        const td = row.insertCell();
        td.textContent = text;
        if (className) { td.className = className; }
        return td;
    }
    function time(t) { return t ? new Date(t * 1000).toLocaleString('vi-VN', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '—'; }
    function stateOf(s) { return !s.enabled ? 'stopped' : (data.ignore.includes(s.domain) ? 'ignored' : s.state); }
    function label(state) { return state === 'stopped' ? ['Đã dừng trong aaPanel', ''] : state === 'ignored' ? ['Bỏ qua', ''] : STATUS[state] || [state, '']; }
    const FILTERS = [
        ['problem', 'Có vấn đề', function (s) { return s === 'down' || s === 'dns'; }],
        ['all', 'Tất cả', function () { return true; }],
        ['down', 'Lỗi', null], ['dns', 'Không có DNS', null], ['blocked', 'Không xác minh được', null],
        ['up', 'Hoạt động', null], ['redirect', 'Chuyển hướng', null],
        ['off', 'Không kiểm tra', function (s) { return s === 'stopped' || s === 'ignored' || s === 'new'; }]
    ];
    function matcher(key) {
        const f = FILTERS.find(function (x) { return x[0] === key; });
        return f[2] || function (s) { return s === key; };
    }

    function render() {
        if (!data) { return; }
        const stats = $('sm-stats');
        stats.replaceChildren();
        FILTERS.forEach(function (f) {
            const match = matcher(f[0]);
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'sm-stat';
            button.setAttribute('aria-pressed', String(filter === f[0]));
            const count = document.createElement('b');
            count.textContent = data.sites.filter(function (s) { return match(stateOf(s)); }).length;
            button.append(count, f[1]);
            button.addEventListener('click', function () { filter = f[0]; limit = PAGE; render(); });
            stats.append(button);
        });

        const query = $('sm-search').value.trim().toLowerCase(), vps = $('sm-vps').value, sort = $('sm-sort').value, match = matcher(filter);
        const list = data.sites.filter(function (s) {
            return match(stateOf(s)) && (!vps || s.ip === vps) && (!query || (s.domain + ' ' + s.reason).toLowerCase().includes(query));
        });
        list.sort(function (a, b) {
            if (sort === 'ms') { return b.ms - a.ms; }
            if (sort === 'uptime') { return (a.uptime === null ? 101 : a.uptime) - (b.uptime === null ? 101 : b.uptime); }
            if (sort === 'since' && a.since !== b.since) { return b.since - a.since; }
            return a.domain < b.domain ? -1 : a.domain > b.domain ? 1 : 0;
        });
        const body = $('sm-rows');
        body.replaceChildren();
        list.slice(0, limit).forEach(function (s) {
            const row = body.insertRow();
            const link = document.createElement('a');
            link.href = 'https://' + s.domain + '/';
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.textContent = s.domain;
            row.insertCell().append(link);
            cell(row, s.ip, 'ip');
            const badge = document.createElement('span'), text = label(stateOf(s));
            badge.className = 'sm-badge ' + text[1];
            badge.textContent = text[0];
            row.insertCell().append(badge);
            cell(row, s.reason);
            cell(row, s.code || '—', 'num');
            cell(row, s.checked ? s.ms + ' ms' : '—', 'num');
            cell(row, s.uptime === null ? '—' : s.uptime + '%', 'num');
            cell(row, time(s.since), 'num');
        });
        if (list.length === 0) { cell(body.insertRow(), 'Không có site nào khớp bộ lọc.').colSpan = 8; }
        $('sm-count').textContent = 'Hiện ' + Math.min(limit, list.length) + ' / ' + list.length + ' site';
        $('sm-more').hidden = list.length <= limit;
    }

    function renderInfo() {
        const parts = [];
        if (!data.enabled) { parts.push('Theo dõi đang tắt.'); }
        parts.push(data.end ? 'Lượt gần nhất xong ' + time(data.end) + ': ' + data.message : 'Chưa có lượt kiểm tra nào hoàn tất.');
        $('sm-status').textContent = parts.join(' ');
        $('sm-status').className = 'sm-muted';
        $('sm-stale').hidden = !data.enabled || data.running || data.now - data.end < 900;

        const failed = data.vps.filter(function (v) { return v.error; });
        $('sm-vps-errors').hidden = failed.length === 0;
        $('sm-vps-errors').textContent = failed.length ? 'Không đọc được danh sách site (đang dùng danh sách cũ): ' + failed.map(function (v) { return v.ip + ' – ' + v.error; }).join('; ') : '';

        const select = $('sm-vps'), current = select.value;
        select.length = 1;
        data.vps.forEach(function (v) { select.add(new Option(v.ip, v.ip)); });
        select.value = data.vps.some(function (v) { return v.ip === current; }) ? current : '';

        const body = $('sm-incidents');
        body.replaceChildren();
        data.incidents.forEach(function (i) {
            const row = body.insertRow();
            cell(row, i.domain); cell(row, i.ip, 'ip'); cell(row, i.reason); cell(row, time(Number(i.start)));
            cell(row, Number(i.end) ? time(Number(i.end)) : 'Đang lỗi');
        });
        if (data.incidents.length === 0) { cell(body.insertRow(), 'Chưa có sự cố.').colSpan = 5; }
    }

    async function post(fields) {
        const form = new FormData();
        form.append('csrf_token', csrf);
        Object.keys(fields).forEach(function (k) { form.append(k, fields[k]); });
        const response = await fetch(location.pathname, { method: 'POST', body: form });
        const json = await response.json();
        if (json.error) { throw new Error(json.error); }
        return json;
    }
    function fail(e) {
        $('sm-status').textContent = 'Lỗi: ' + e.message;
        $('sm-status').className = 'sm-error';
    }
    async function load() {
        clearTimeout(timer);
        try {
            data = await post({ action: 'data' });
            renderInfo();
            render();
        } catch (e) { fail(e); }
        timer = setTimeout(load, 60000);
    }
    function clock(seconds) { return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0'); }
    function serverNow() { return Math.floor(Date.now() / 1000) + clockSkew; }
    // Hỏi trạng thái nhẹ: 2 giây/lần khi đang chạy, 15 giây/lần khi nghỉ. Chạy xong thì nạp lại bảng.
    let pollTimer = null;
    async function poll() {
        clearTimeout(pollTimer);
        try {
            const before = status;
            status = await post({ action: 'status' });
            clockSkew = status.now - Math.floor(Date.now() / 1000);
            if (status.running) { launching = false; }
            if (before && before.end !== status.end) { launching = false; load(); }
        } catch (e) { fail(e); }
        paint();
        pollTimer = setTimeout(poll, launching || status && status.running ? 2000 : 15000);
    }
    function paint() {
        if (!status) { return; }
        const busy = status.running || launching;
        $('sm-run').disabled = $('sm-refresh').disabled = busy;
        $('sm-progress').hidden = !busy;
        if (busy) {
            const p = status.running ? status.progress : {}, bar = $('sm-bar');
            if (p.total) { bar.value = p.done / p.total; } else { bar.removeAttribute('value'); }
            $('sm-progress-text').textContent = (p.total ? p.step + ' ' + p.done + '/' + p.total : 'Đang khởi động…')
                + (status.running ? ' · đã chạy ' + clock(Math.max(0, serverNow() - status.start)) : '');
        }
        const wait = Math.max(status.start + INTERVAL - serverNow(), retryAt - serverNow());
        const auto = $('sm-auto').checked && data && data.enabled;
        $('sm-next').textContent = !auto || busy ? '' : wait > 0 ? 'Lượt tới sau ' + clock(wait) : 'Đang bắt đầu lượt mới…';
        if (auto && !busy && wait <= 0) { retryAt = serverNow() + 60; run(false, true); }
    }
    async function run(refresh, auto) {
        const fields = { action: 'run' };
        if (refresh) { fields.refresh = '1'; }
        if (auto) { fields.auto = '1'; }
        launching = true;
        paint();
        try {
            await post(fields);
            // Tiến trình nền không lên được sau 20 giây thì mở lại nút.
            setTimeout(function () { if (launching) { launching = false; paint(); } }, 20000);
        } catch (e) {
            launching = false;
            fail(e);
        }
        clearTimeout(pollTimer);
        pollTimer = setTimeout(poll, 1000);
        paint();
    }
    const auto = $('sm-auto');
    try { auto.checked = localStorage.getItem('sm-auto') !== '0'; } catch (e) { auto.checked = true; }
    auto.addEventListener('change', function () {
        try { localStorage.setItem('sm-auto', auto.checked ? '1' : '0'); } catch (e) { /* không lưu được lựa chọn */ }
        paint();
    });
    $('sm-run').addEventListener('click', function () { run(false, false); });
    $('sm-refresh').addEventListener('click', function () { run(true, false); });
    $('sm-more').addEventListener('click', function () { limit += PAGE; render(); });
    ['sm-search', 'sm-vps', 'sm-sort'].forEach(function (id) { $(id).addEventListener('input', function () { limit = PAGE; render(); }); });
    // ---- Xoá ngay site mất DNS ----
    const RESULT = { deleted: 'Đã xoá', skipped: 'Giữ lại', error: 'Lỗi', ready: 'Chạy thử: sẽ xoá' };
    let delTimer = null, delWaiting = 0;
    function delBoxes() { return Array.from($('sm-del-rows').querySelectorAll('input')); }
    function delPaint() {
        const n = delBoxes().filter(function (b) { return b.checked; }).length;
        $('sm-del-run').textContent = 'Xoá ngay ' + n + ' site';
        $('sm-del-run').disabled = n === 0 || $('sm-del-confirm').value.trim() !== 'XOA';
    }
    function delFail(e) { $('sm-del-status').textContent = 'Lỗi: ' + e.message; }
    function delShow(s) {
        const c = s.counts, done = (c.deleted || 0) + (c.skipped || 0) + (c.error || 0) + (c.ready || 0), busy = s.manual && s.busy || delWaiting > 0;
        $('sm-del-list').disabled = busy;
        $('sm-del-stop').hidden = !(s.manual && s.busy);
        $('sm-del-stop').disabled = s.stopping;
        $('sm-del-progress').hidden = !busy;
        $('sm-del-bar').value = s.total ? done / s.total : 0;
        const sum = 'đã xoá ' + (c.deleted || 0) + ', giữ lại ' + (c.skipped || 0) + ', lỗi ' + (c.error || 0);
        if (busy) {
            $('sm-del-status').textContent = delWaiting > 0 ? 'Đang khởi động…' : (s.stopping ? 'Đang dừng… ' : 'Đang xoá ') + done + '/' + s.total + ': ' + sum;
        } else if (s.end) {
            $('sm-del-status').textContent = 'Lần gần nhất xong ' + time(s.end) + ': ' + sum + (done < s.total ? ', chưa xử lý ' + (s.total - done) : '')
                + (s.aborted ? '. Đã dừng vì site đầu tiên bị lỗi.' : '.');
        }
        $('sm-del-results').hidden = s.rows.length === 0;
        const body = $('sm-del-log');
        body.replaceChildren();
        s.rows.forEach(function (r) {
            const row = body.insertRow();
            cell(row, r.domain); cell(row, r.ip, 'ip'); cell(row, RESULT[r.result] || r.result); cell(row, r.detail);
        });
        return busy;
    }
    async function delPoll() {
        clearTimeout(delTimer);
        try {
            const s = await post({ action: 'cleanup_status' });
            delWaiting = s.manual || s.end ? 0 : Math.max(0, delWaiting - 1);
            if (delShow(s)) { delTimer = setTimeout(delPoll, 3000); }
        } catch (e) { delFail(e); }
    }
    $('sm-del-list').addEventListener('click', async function () {
        $('sm-del-list').disabled = true;
        $('sm-del-status').textContent = 'Đang hỏi Google và Cloudflare DNS…';
        try {
            const reply = await post({ action: 'cleanup_list' }), sites = reply.sites, gone = sites.filter(function (s) { return s.gone; });
            const body = $('sm-del-rows');
            body.replaceChildren();
            gone.forEach(function (s) {
                const row = body.insertRow(), box = document.createElement('input');
                box.type = 'checkbox'; box.checked = true; box.value = s.key;
                box.setAttribute('aria-label', 'Xoá ' + s.domain);
                row.insertCell().append(box);
                cell(row, s.domain); cell(row, s.ip, 'ip'); cell(row, time(s.since));
            });
            $('sm-del-all').checked = true;
            $('sm-del-confirm').value = '';
            $('sm-del-pick').hidden = gone.length === 0;
            $('sm-del-status').textContent = gone.length + ' site có thể xoá, ' + (sites.length - gone.length) + ' site giữ lại vì domain vẫn tồn tại hoặc DNS đang lỗi.'
                + (reply.unknown ? ' Trong đó ' + reply.unknown + ' domain chưa hỏi được DNS, hãy lấy lại danh sách.' : '');
            delPaint();
        } catch (e) { delFail(e); }
        $('sm-del-list').disabled = false;
    });
    $('sm-del-all').addEventListener('change', function () { delBoxes().forEach(function (b) { b.checked = $('sm-del-all').checked; }); delPaint(); });
    $('sm-del-rows').addEventListener('change', delPaint);
    $('sm-del-confirm').addEventListener('input', delPaint);
    $('sm-del-run').addEventListener('click', async function () {
        const keys = delBoxes().filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
        if (!confirm('Sao lưu rồi xoá ' + keys.length + ' site khỏi VPS?')) { return; }
        $('sm-del-run').disabled = true;
        try {
            await post({ action: 'cleanup_run', confirm: $('sm-del-confirm').value.trim(), sites: JSON.stringify(keys) });
            $('sm-del-pick').hidden = true;
            delWaiting = 5;
            delPoll();
        } catch (e) { delFail(e); delPaint(); }
    });
    $('sm-del-stop').addEventListener('click', function () { post({ action: 'cleanup_stop' }).then(delPoll, delFail); });
    delPoll();
    setInterval(paint, 1000);
    load();
    poll();
})();
</script>
<?php endif; ?>
</body>
</html>
