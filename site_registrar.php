<?php

declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

use phpseclib3\Net\SSH2;

require_once __DIR__ . '/SiteRegistrar.php';
require_once __DIR__ . '/WpDbCredentialFixer.php';
require_once __DIR__ . '/RedirectMarker.php';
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
if (empty($_SESSION['sr_csrf'])) {
    $_SESSION['sr_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
$authenticated = !empty($_SESSION['sr_authenticated'])
    && (int) ($_SESSION['sr_authenticated_at'] ?? 0) > time() - 3600
    && $passwordConfigured && $secureConnection;
if (!$authenticated) {
    unset($_SESSION['sr_authenticated'], $_SESSION['sr_authenticated_at']);
}

function srEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function srLoadVpsList(string $file): array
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

function srConnect(array $vps, int $timeout): SSH2
{
    if (!class_exists(SSH2::class)) {
        throw new RuntimeException('Thiếu phpseclib. Hãy cài dependencies của Composer.');
    }
    $host = trim((string) ($vps['ip'] ?? ''));
    $username = trim((string) ($vps['username'] ?? ''));
    $password = (string) ($vps['password'] ?? '');
    $key = trim((string) ($vps['ssh_key'] ?? ''));
    $port = (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22);
    if (filter_var($host, FILTER_VALIDATE_IP) === false || $username === '' || $password === '' && $key === '' || $port < 1 || $port > 65535) {
        throw new RuntimeException('VPS thiếu IP, username, password SSH hợp lệ hoặc port hợp lệ.');
    }
    $ssh = new SSH2($host, $port, 10);
    $ssh->setTimeout($timeout);
    $credential = $key !== '' ? \phpseclib3\Crypt\PublicKeyLoader::load((string) file_get_contents($key)) : $password;
    if (!\SshAuthPause::login($ssh, $username, $credential, 'site_registrar')) {
        throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function srRun(SSH2 $ssh, string $script): array
{
    $output = $ssh->exec('printf %s ' . SiteRegistrar::shellQuote(base64_encode($script)) . ' | base64 -d | bash');
    if (!is_string($output)) {
        throw new RuntimeException('Không nhận được kết quả từ VPS.');
    }
    if ($ssh->isTimeout()) {
        throw new RuntimeException('VPS phản hồi quá lâu (timeout).');
    }
    $data = SiteRegistrar::parseOutput($output);
    if (!empty($data['error'])) {
        throw new RuntimeException((string) $data['error']);
    }

    return $data;
}

$vpsList = [];
$message = '';
$error = '';
try {
    $vpsList = srLoadVpsList(__DIR__ . '/vps.json');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
$action = (string) ($_POST['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['scan_json', 'apply_json', 'undo_json', 'db_scan_json', 'db_apply_json', 'db_undo_json'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!hash_equals((string) $_SESSION['sr_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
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
        if ($action === 'scan_json') {
            // Chỉ đọc: CSDL aaPanel, danh sách thư mục /www/wwwroot và file vhost.
            set_time_limit(180);
            $plan = SiteRegistrar::planScan(srRun(srConnect($vps, 120), SiteRegistrar::buildScanScript()));
            $respond(['vps_id' => $vpsId] + $plan);
        }
        if ($action === 'apply_json') {
            set_time_limit(240);
            $dirs = json_decode((string) ($_POST['dirs'] ?? '[]'), true);
            if (!is_array($dirs) || $dirs === [] || count($dirs) > SiteRegistrar::MAX_SITES) {
                throw new RuntimeException('Chưa chọn thư mục nào để đăng ký.');
            }
            foreach ($dirs as $dir) {
                if (!is_string($dir) || !SiteRegistrar::isValidDirName($dir)) {
                    throw new RuntimeException('Tên thư mục không hợp lệ.');
                }
            }
            $ssh = srConnect($vps, 180);
            // Quét lại ngay trước khi ghi: chỉ đăng ký thư mục vẫn ở trạng thái sẵn sàng.
            $sites = SiteRegistrar::selectReady(SiteRegistrar::planScan(srRun($ssh, SiteRegistrar::buildScanScript())), $dirs);
            if ($sites === []) {
                throw new RuntimeException('Không còn thư mục nào sẵn sàng đăng ký. Hãy quét lại.');
            }
            $stamp = SiteRegistrar::newStamp();
            $result = srRun($ssh, SiteRegistrar::buildApplyScript($sites, $stamp));
            $respond(['vps_id' => $vpsId, 'added' => $result['added'] ?? [], 'skipped' => $result['skipped'] ?? [],
                'undo' => $result['undo'] ?? '', 'note' => $result['note'] ?? '', 'stamp' => $stamp]);
        }
        if ($action === 'undo_json') {
            set_time_limit(120);
            $stamp = (string) ($_POST['stamp'] ?? '');
            SiteRegistrar::checkStamp($stamp);
            $result = srRun(srConnect($vps, 90), SiteRegistrar::buildUndoScript($stamp));
            $respond(['vps_id' => $vpsId, 'removed' => $result['removed'] ?? [], 'kept' => $result['kept'] ?? []]);
        }
        if ($action === 'db_scan_json') {
            // Chỉ đọc: wp-config.php của site ngoài WP Toolkit, thử đăng nhập MySQL. Không trả mật khẩu về.
            set_time_limit(300);
            $result = srRun(srConnect($vps, 240), WpDbCredentialFixer::buildScanScript());
            $rows = (array) ($result['rows'] ?? []);
            $respond(['vps_id' => $vpsId, 'rows' => $rows, 'counts' => WpDbCredentialFixer::counts($rows),
                'total_sites' => (int) ($result['total_sites'] ?? 0), 'skipped_toolkit' => (int) ($result['skipped_toolkit'] ?? 0)]);
        }
        if ($action === 'db_apply_json') {
            set_time_limit(300);
            $ids = WpDbCredentialFixer::cleanIds(json_decode((string) ($_POST['ids'] ?? '[]'), true));
            $stamp = SiteRegistrar::newStamp();
            // Script kiểm tra lại từng site trên VPS ngay trước khi sửa.
            $result = srRun(srConnect($vps, 240), WpDbCredentialFixer::buildApplyScript($ids, $stamp));
            $respond(['vps_id' => $vpsId, 'fixed' => $result['fixed'] ?? [], 'skipped' => $result['skipped'] ?? [],
                'undo' => $result['undo'] ?? '', 'note' => $result['note'] ?? '', 'stamp' => $stamp]);
        }
        if ($action === 'db_undo_json') {
            set_time_limit(120);
            $stamp = (string) ($_POST['stamp'] ?? '');
            SiteRegistrar::checkStamp($stamp);
            $result = srRun(srConnect($vps, 90), WpDbCredentialFixer::buildUndoScript($stamp));
            $respond(['vps_id' => $vpsId, 'restored' => $result['restored'] ?? [], 'kept' => $result['kept'] ?? []]);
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
    } elseif (!hash_equals((string) $_SESSION['sr_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        $lockoutUntil = (int) ($_SESSION['sr_lockout_until'] ?? 0);
        if ($lockoutUntil > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $attempts = (int) ($_SESSION['sr_failed_attempts'] ?? 0) + 1;
            $_SESSION['sr_failed_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['sr_lockout_until'] = time() + 900;
                unset($_SESSION['sr_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            } else {
                $error = 'Mật khẩu không đúng.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['sr_authenticated'] = true;
            $_SESSION['sr_authenticated_at'] = time();
            $_SESSION['sr_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['sr_failed_attempts'], $_SESSION['sr_lockout_until']);
            $authenticated = true;
            $message = 'Đăng nhập thành công.';
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['sr_authenticated'], $_SESSION['sr_authenticated_at']);
        $_SESSION['sr_csrf'] = bin2hex(random_bytes(32));
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    }
}

$csrf = (string) $_SESSION['sr_csrf'];
$currentPage = 'site_registrar';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Khôi phục site vào aaPanel</title>
    <style>
        .sr-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .sr-card { max-width: 1400px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .sr-page h1, .sr-page h2, .sr-page h3, .sr-page p, .sr-page label, .sr-page li { color: #fff; }
        .sr-page input[type=search], .sr-page input[type=password], .sr-page select { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .sr-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .sr-page button.small { padding: 4px 9px; margin: 0 4px 0 0; }
        .sr-page button.warn { background: #5a3a12; border-color: #c9953a; }
        .sr-page button:disabled { opacity: .5; cursor: default; }
        .sr-table { width: 100%; margin-top: 12px; border-collapse: collapse; font-size: 14px; }
        .sr-table th, .sr-table td { padding: 6px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; }
        .sr-page code { color: #cfe9d5; overflow-wrap: anywhere; }
        .sr-muted { color: #9fb3a5 !important; font-size: 13px; }
        .sr-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .sr-message { color: #a4ffb2 !important; white-space: pre-wrap; }
        .sr-error { color: #ff9a9a !important; white-space: pre-wrap; }
        .sr-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .sr-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; background: #2f3d33; white-space: nowrap; }
        .sr-badge.on { background: #255a37; }
        .sr-badge.warn { background: #6b4b12; }
        .sr-badge.err { background: #6b1f1f; }
        .sr-vps-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 4px 12px; max-height: 260px; overflow-y: auto; margin: 10px 0; padding: 10px; border: 1px solid #39483d; border-radius: 6px; }
        .sr-vps-item { font-size: 14px; cursor: pointer; }
        .sr-vps-item[hidden] { display: none; }
        @media (max-width: 768px) { .sr-page { margin-left: 0; padding: 16px; } .sr-table { display: block; overflow-x: auto; } }
    </style>
</head>
<body>
<main class="sr-page">
    <section class="sr-card">
        <h1>Khôi phục site vào aaPanel</h1>
        <p>Tìm các thư mục site trong <code>/www/wwwroot</code> chưa có trong danh sách <b>Website</b> của aaPanel
            (thường gặp sau khi chuyển site từ VPS khác) rồi đăng ký lại chúng vào aaPanel.</p>
        <div class="sr-note">Cách làm:
            <ul>
                <li><b>Quét</b> (chỉ đọc): đọc CSDL aaPanel, danh sách thư mục và file vhost nginx/apache để biết thư mục nào đang có vhost trỏ vào.</li>
                <li><b>Đăng ký</b>: chỉ thêm dòng vào bảng <code>sites</code> và <code>domain</code> của aaPanel, lấy tên site, tên miền và cổng từ vhost hiện có.
                    <b>Không sửa vhost, SSL hay file site</b> và không tải lại nginx, nên site không bị gián đoạn. Trước khi ghi, công cụ quét lại để chắc dữ liệu vẫn đúng.</li>
                <li><b>Hoàn tác</b>: mỗi lần đăng ký lưu ID đã thêm vào <code><?= srEscape(SiteRegistrar::BACKUP_DIR) ?>/registered-&lt;ngày-giờ&gt;.json</code> trên VPS; bấm Hoàn tác để xoá đúng các dòng đó.</li>
                <li>Thư mục <b>không có vhost</b> thì thêm bằng aaPanel (Website → Add site, chọn đúng thư mục). Thư mục tên bắt đầu bằng <code>#</code> hoặc <code>.</code>, và <code>default</code>, được bỏ qua.</li>
            </ul></div>

        <?php if (!$passwordConfigured): ?>
            <p class="sr-error">Công cụ chưa bật. Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="sr-error">Hãy truy cập bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="sr-error">Không tìm thấy <code>vendor/autoload.php</code>; SSH chưa khả dụng.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= srEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php else: ?>
            <div class="sr-row" style="justify-content: space-between">
                <h2 style="margin: 0">Chọn VPS</h2>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= srEscape($csrf) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Đăng xuất</button>
                </form>
            </div>
            <div class="sr-row">
                <input type="search" id="sr-vps-filter" placeholder="Lọc theo IP hoặc tên VPS" style="min-width: 260px">
                <button type="button" class="small" id="sr-vps-all">Chọn tất cả</button>
                <button type="button" class="small" id="sr-vps-none">Bỏ chọn</button>
                <label for="sr-concurrency" class="sr-muted">Song song</label>
                <select id="sr-concurrency"><?php foreach ([1, 2, 4, 6, 8] as $n): ?><option value="<?= $n ?>" <?= $n === 4 ? 'selected' : '' ?>><?= $n ?> VPS</option><?php endforeach; ?></select>
            </div>
            <div class="sr-vps-grid">
                <?php foreach ($vpsList as $index => $vps): ?>
                    <?php if (is_array($vps) && !empty($vps['ip'])): ?>
                        <?php $name = RedirectMarker::vpsName($vps);
                        $label = ($name !== '' ? $name . ' - ' : '') . (string) $vps['ip']; ?>
                        <label class="sr-vps-item" data-search="<?= srEscape(strtolower($label)) ?>">
                            <input type="checkbox" class="sr-vps" value="<?= (int) $index ?>" data-label="<?= srEscape($label) ?>">
                            <?= srEscape($label) ?>
                        </label>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <button type="button" id="sr-scan">Quét các VPS đã chọn</button>
            <button type="button" id="sr-apply-all" hidden>Đăng ký tất cả dòng đã chọn</button>
            <span class="sr-muted" id="sr-status"></span>
            <h2>Sửa DB_USER / DB_PASSWORD trong wp-config.php</h2>
            <div class="sr-note">Áp dụng cho site WordPress trong danh sách <b>Website</b> (không phải <b>WP Toolkit</b>). Mục tiêu: mỗi site dùng user MySQL riêng tên = <code>DB_NAME</code>, và mục Database của aaPanel lưu đúng mật khẩu.
                <ul>
                    <li><b>Kiểm tra</b> (chỉ đọc): đọc wp-config.php, thử đăng nhập MySQL bằng thông tin hiện tại. Mật khẩu không bao giờ được gửi về trình duyệt.</li>
                    <li>Database luôn được <b>gắn với site</b> trong aaPanel (cột <code>pid</code>); thiếu bước này WP Toolkit báo “The database bound to the website was not found”.</li>
                    <li>Site có <code>DB_USER</code> = <code>DB_NAME</code> và đăng nhập được: <b>không đụng MySQL và wp-config</b>, chỉ thêm database vào aaPanel, sửa mật khẩu aaPanel lưu cho khớp, và gắn với site.</li>
                    <li>Nếu user tên <code>DB_NAME</code> đăng nhập được bằng mật khẩu aaPanel lưu: chỉ sửa <code>DB_USER</code>/<code>DB_PASSWORD</code> trong wp-config theo aaPanel, <b>không đụng MySQL</b>.</li>
                    <li>Còn lại (ví dụ dùng chung một user): tạo user MySQL tên <code>DB_NAME</code>, hoặc đặt mật khẩu mới cho user đó nếu đã có sẵn mà không wp-config nào dùng; chỉ cấp quyền trên database đó,
                        thử đăng nhập, rồi sửa wp-config (kiểm tra cú pháp PHP, lỗi thì trả lại như cũ) và ghi vào aaPanel. User cũ giữ nguyên.</li>
                    <li>Không sửa nếu: cả wp-config lẫn mật khẩu aaPanel đều không đăng nhập được, user <code>DB_NAME</code> đang được wp-config khác dùng, aaPanel ghi user khác cho database, hoặc database đang gắn với site khác.</li>
                    <li>Sao lưu wp-config.php vào <code><?= srEscape(WpDbCredentialFixer::BACKUP_DIR) ?>/dbfix-&lt;ngày-giờ&gt;/</code> (ngoài thư mục web). <b>Hoàn tác</b>: trả lại wp-config.php, mật khẩu cũ của user MySQL có sẵn, xoá user đã tạo, trả lại dữ liệu aaPanel.</li>
                </ul></div>
            <button type="button" id="sr-db-scan">Kiểm tra wp-config trên các VPS đã chọn</button>
            <span class="sr-muted" id="sr-db-status"></span>
        <?php endif; ?>

        <?php if ($message !== ''): ?><p class="sr-message"><?= srEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="sr-error"><?= srEscape($error) ?></p><?php endif; ?>
    </section>

    <?php if ($authenticated): ?>
        <div id="sr-results"></div>
        <div id="sr-db-results"></div>
    <?php endif; ?>
</main>
<?php if ($authenticated): ?>
<script>
(function () {
    const csrf = <?= json_encode($csrf) ?>;
    const storageKey = 'sr_selected_vps';
    const boxes = Array.from(document.querySelectorAll('.sr-vps'));
    const results = document.getElementById('sr-results');
    const status = document.getElementById('sr-status');
    const scanButton = document.getElementById('sr-scan');
    const applyAll = document.getElementById('sr-apply-all');
    const plans = {};

    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(saved)) { boxes.forEach(function (b) { b.checked = saved.indexOf(b.value) !== -1; }); }
    } catch (e) {}
    function saveSelection() {
        localStorage.setItem(storageKey, JSON.stringify(boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; })));
    }
    boxes.forEach(function (b) { b.addEventListener('change', saveSelection); });
    document.getElementById('sr-vps-filter').addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('.sr-vps-item').forEach(function (item) { item.hidden = q !== '' && item.dataset.search.indexOf(q) === -1; });
    });
    function setVisible(checked) {
        document.querySelectorAll('.sr-vps-item').forEach(function (item) { if (!item.hidden) { item.querySelector('input').checked = checked; } });
        saveSelection();
    }
    document.getElementById('sr-vps-all').addEventListener('click', function () { setVisible(true); });
    document.getElementById('sr-vps-none').addEventListener('click', function () { setVisible(false); });

    function el(tag, text, className) {
        const node = document.createElement(tag);
        if (text !== undefined && text !== null) { node.textContent = text; }
        if (className) { node.className = className; }
        return node;
    }
    async function post(fields) {
        const data = new FormData();
        data.append('csrf_token', csrf);
        Object.keys(fields).forEach(function (k) { data.append(k, fields[k]); });
        const response = await fetch(window.location.pathname, { method: 'POST', body: data, credentials: 'same-origin' });
        const text = await response.text();
        try { return JSON.parse(text); } catch (e) { return { error: 'Phản hồi không hợp lệ (HTTP ' + response.status + '): ' + text.slice(0, 200) }; }
    }

    const STATE = {
        ready: ['Sẵn sàng đăng ký', 'on'], registered: ['Đã đăng ký', 'on'], no_vhost: ['Không có vhost', 'warn'],
        mismatch: ['Vhost trỏ chỗ khác', 'warn'], ambiguous: ['Nhiều vhost', 'warn'], conflict: ['Trùng tên', 'err'], skip: ['Bỏ qua', '']
    };

    function card(id) {
        let section = document.getElementById('sr-vps-' + id);
        if (!section) {
            section = el('section', null, 'sr-card');
            section.id = 'sr-vps-' + id;
            results.appendChild(section);
        }
        return section;
    }
    function readyCount(plan) {
        return plan.rows ? plan.rows.filter(function (r) { return r.state === 'ready'; }).length : 0;
    }

    function render(id, label, data) {
        const section = card(id);
        section.innerHTML = '';
        section.appendChild(el('h3', label));
        if (data.loading) { section.appendChild(el('p', 'Đang quét…', 'sr-muted')); return; }
        if (data.error) { section.appendChild(el('p', data.error, 'sr-error')); return; }
        const c = data.counts;
        section.appendChild(el('p', 'aaPanel có ' + c.registered + ' site · ' + c.dirs + ' thư mục chưa đăng ký · ' + readyCount(data) + ' sẵn sàng'
            + (c.no_vhost ? ' · ' + c.no_vhost + ' không có vhost' : '') + (c.mismatch + c.ambiguous + c.conflict ? ' · ' + (c.mismatch + c.ambiguous + c.conflict) + ' cần xem' : '')
            + (data.webserver ? ' · web: ' + data.webserver : ''), 'sr-muted'));
        if (!data.rows.length) { section.appendChild(el('p', 'Mọi thư mục trong /www/wwwroot đều đã có trong aaPanel.', 'sr-message')); }
        else {
            const table = el('table', null, 'sr-table');
            table.innerHTML = '<thead><tr><th></th><th>Thư mục</th><th>Trạng thái</th><th>Site / tên miền</th><th>PHP</th><th>SSL</th><th>Loại</th><th>Vhost</th><th>Ghi chú</th></tr></thead>';
            const body = el('tbody');
            data.rows.forEach(function (r, i) {
                const tr = el('tr');
                const pick = el('td');
                if (r.state === 'ready') {
                    const box = el('input');
                    box.type = 'checkbox';
                    box.checked = true;
                    box.className = 'sr-pick';
                    box.dataset.dir = r.dir;
                    pick.appendChild(box);
                }
                tr.appendChild(pick);
                tr.appendChild(el('td', r.dir));
                const st = el('td');
                const s = STATE[r.state] || [r.state, ''];
                st.appendChild(el('span', s[0], 'sr-badge ' + s[1]));
                tr.appendChild(st);
                const names = el('td');
                if (r.name) { names.appendChild(el('b', r.name)); }
                (r.domains || []).filter(function (d) { return d !== r.name; }).forEach(function (d) { names.appendChild(el('br')); names.appendChild(el('span', d, 'sr-muted')); });
                tr.appendChild(names);
                tr.appendChild(el('td', r.php ? r.php.replace(/^(\d)(\d)$/, '$1.$2') : ''));
                tr.appendChild(el('td', r.name ? (r.ssl ? 'Có' : 'Không') : ''));
                tr.appendChild(el('td', r.wp ? 'WordPress' : (r.has_index ? 'Web' : 'Trống?')));
                tr.appendChild(el('td', r.conf, 'sr-muted'));
                tr.appendChild(el('td', r.reason || '', r.state === 'ready' ? 'sr-muted' : ''));
                body.appendChild(tr);
            });
            table.appendChild(body);
            section.appendChild(table);
        }
        const actions = el('div', null, 'sr-row');
        if (readyCount(data) > 0) {
            const apply = el('button', 'Đăng ký các dòng đã chọn vào aaPanel');
            apply.type = 'button';
            apply.addEventListener('click', function () { applyVps(id, label, true); });
            actions.appendChild(apply);
        }
        if (data.stamp && !data.undone) {
            const undo = el('button', 'Hoàn tác lần đăng ký ' + data.stamp, 'warn');
            undo.type = 'button';
            undo.addEventListener('click', function () { undoVps(id, label); });
            actions.appendChild(undo);
        }
        actions.appendChild(el('span', data.applyMessage || '', data.applyError ? 'sr-error' : 'sr-message'));
        section.appendChild(actions);
    }

    function picked(id) {
        return Array.from(document.querySelectorAll('#sr-vps-' + id + ' .sr-pick:checked')).map(function (b) { return b.dataset.dir; });
    }

    async function applyVps(id, label, ask) {
        const dirs = picked(id);
        if (!dirs.length) { return; }
        if (ask && !confirm('Đăng ký ' + dirs.length + ' site vào aaPanel trên ' + label + '?\nChỉ thêm vào danh sách Website, không sửa vhost/SSL.')) { return; }
        const plan = plans[id];
        plan.applyMessage = 'Đang đăng ký…';
        plan.applyError = false;
        render(id, label, plan);
        const res = await post({ action: 'apply_json', vps_id: id, dirs: JSON.stringify(dirs) });
        if (res.error) {
            plan.applyMessage = res.error;
            plan.applyError = true;
        } else {
            const added = {};
            (res.added || []).forEach(function (a) { added[a.name] = true; });
            plan.rows.forEach(function (r) { if (r.state === 'ready' && added[r.name]) { r.state = 'registered'; r.reason = 'Đã thêm vào aaPanel'; } });
            const skipped = (res.skipped || []).map(function (s) { return s.name + ' (' + s.reason + ')'; });
            plan.stamp = res.stamp;
            plan.undone = false;
            plan.applyMessage = 'Đã đăng ký ' + (res.added || []).length + ' site.' + (skipped.length ? ' Bỏ qua: ' + skipped.join(', ') + '.' : '')
                + ' File hoàn tác: ' + res.undo + (res.note ? '\n' + res.note : '');
            plan.applyError = skipped.length > 0 || !!res.note;
        }
        render(id, label, plan);
        refreshApplyAll();
    }

    async function undoVps(id, label) {
        const plan = plans[id];
        if (!confirm('Xoá khỏi aaPanel các site vừa đăng ký trên ' + label + ' (lần ' + plan.stamp + ')?\nThư mục, vhost và SSL vẫn giữ nguyên.')) { return; }
        const res = await post({ action: 'undo_json', vps_id: id, stamp: plan.stamp });
        if (res.error) {
            plan.applyMessage = res.error;
            plan.applyError = true;
        } else {
            plan.undone = true;
            const removed = {};
            (res.removed || []).forEach(function (n) { removed[n] = true; });
            plan.rows.forEach(function (r) { if (r.state === 'registered' && removed[r.name]) { r.state = 'ready'; r.reason = 'Đã hoàn tác'; } });
            plan.applyMessage = 'Đã hoàn tác ' + (res.removed || []).length + ' site.'
                + ((res.kept || []).length ? ' Giữ lại (đã bị sửa trong aaPanel): ' + res.kept.join(', ') + '.' : '');
            plan.applyError = (res.kept || []).length > 0;
        }
        render(id, label, plan);
        refreshApplyAll();
    }

    function refreshApplyAll() {
        applyAll.hidden = !Object.keys(plans).some(function (id) { return readyCount(plans[id]) > 0; });
    }

    applyAll.addEventListener('click', async function () {
        const ids = Object.keys(plans).filter(function (id) { return readyCount(plans[id]) > 0; });
        const total = ids.reduce(function (n, id) { return n + picked(id).length; }, 0);
        if (!total || !confirm('Đăng ký ' + total + ' site vào aaPanel trên ' + ids.length + ' VPS?')) { return; }
        applyAll.disabled = true;
        for (const id of ids) { await applyVps(id, plans[id].label, false); }
        applyAll.disabled = false;
    });

    scanButton.addEventListener('click', async function () {
        const chosen = boxes.filter(function (b) { return b.checked; });
        if (!chosen.length) { status.textContent = 'Hãy chọn ít nhất một VPS.'; return; }
        scanButton.disabled = true;
        applyAll.hidden = true;
        results.innerHTML = '';
        Object.keys(plans).forEach(function (k) { delete plans[k]; });
        const queue = chosen.map(function (b) { return { id: b.value, label: b.dataset.label }; });
        queue.forEach(function (q) { plans[q.id] = { label: q.label, loading: true }; render(q.id, q.label, plans[q.id]); });
        let done = 0;
        const limit = Number(document.getElementById('sr-concurrency').value) || 4;
        status.textContent = 'Đang quét 0/' + queue.length + ' VPS…';
        async function worker() {
            while (queue.length) {
                const q = queue.shift();
                const res = await post({ action: 'scan_json', vps_id: q.id });
                plans[q.id] = res.error ? { label: q.label, error: res.error } : { label: q.label, rows: res.rows, counts: res.counts, webserver: res.webserver };
                render(q.id, q.label, plans[q.id]);
                done++;
                status.textContent = 'Đã quét ' + done + '/' + chosen.length + ' VPS';
                refreshApplyAll();
            }
        }
        await Promise.all(Array.from({ length: Math.min(limit, queue.length) }, worker));
        status.textContent = 'Quét xong ' + chosen.length + ' VPS. Kiểm tra các dòng đã chọn rồi bấm Đăng ký.';
        scanButton.disabled = false;
    });
    // ---- Sửa DB_USER / DB_PASSWORD ----
    const dbResults = document.getElementById('sr-db-results');
    const dbStatus = document.getElementById('sr-db-status');
    const dbScanButton = document.getElementById('sr-db-scan');
    const dbPlans = {};
    const DB_STATE = { ready: ['Cần sửa', 'warn'], ok: ['Đã đúng', 'on'], fixed: ['Đã sửa', 'on'], blocked: ['Không sửa được', 'err'] };
    function dbCard(id) {
        let section = document.getElementById('sr-db-' + id);
        if (!section) { section = el('section', null, 'sr-card'); section.id = 'sr-db-' + id; dbResults.appendChild(section); }
        return section;
    }
    function dbRender(id, label, data) {
        const section = dbCard(id);
        section.innerHTML = '';
        section.appendChild(el('h3', 'wp-config · ' + label));
        if (data.loading) { section.appendChild(el('p', 'Đang kiểm tra…', 'sr-muted')); return; }
        if (data.error) { section.appendChild(el('p', data.error, 'sr-error')); return; }
        const rows = data.rows || [];
        const c = { ready: 0, ok: 0, blocked: 0, fixed: 0 };
        rows.forEach(function (r) { c[r.state] = (c[r.state] || 0) + 1; });
        section.appendChild(el('p', rows.length + ' site WordPress ngoài WP Toolkit · ' + c.ready + ' cần sửa · ' + c.ok + ' đã đúng · '
            + c.blocked + ' không sửa được' + (c.fixed ? ' · ' + c.fixed + ' đã sửa' : '') + ' · bỏ qua ' + data.skipped_toolkit + ' site WP Toolkit', 'sr-muted'));
        if (rows.length) {
            const table = el('table', null, 'sr-table');
            table.innerHTML = '<thead><tr><th></th><th>Site</th><th>Trạng thái</th><th>DB_NAME</th><th>DB_USER hiện tại</th><th>aaPanel Database</th><th>Việc sẽ làm / ghi chú</th></tr></thead>';
            const body = el('tbody');
            rows.forEach(function (r) {
                const tr = el('tr');
                const pick = el('td');
                if (r.state === 'ready') {
                    const box = el('input');
                    box.type = 'checkbox'; box.checked = true; box.className = 'sr-db-pick'; box.dataset.id = r.id;
                    pick.appendChild(box);
                }
                tr.appendChild(pick);
                const name = el('td'); name.appendChild(el('b', r.name)); name.appendChild(el('br')); name.appendChild(el('span', r.path, 'sr-muted'));
                tr.appendChild(name);
                const st = el('td'); const s = DB_STATE[r.state] || [r.state, '']; st.appendChild(el('span', s[0], 'sr-badge ' + s[1])); tr.appendChild(st);
                tr.appendChild(el('td', r.db_name || ''));
                tr.appendChild(el('td', r.db_user || '', r.user_same ? '' : 'sr-error'));
                tr.appendChild(el('td', !r.db_name ? '' : (!r.in_panel ? 'Chưa có' : (r.pw_same ? 'Mật khẩu khớp' : 'Mật khẩu khác') + (r.bound ? '' : ' · chưa gắn site'))));
                tr.appendChild(el('td', r.reason || '', 'sr-muted'));
                body.appendChild(tr);
            });
            table.appendChild(body);
            section.appendChild(table);
        }
        const actions = el('div', null, 'sr-row');
        if (c.ready > 0) {
            const apply = el('button', 'Sửa wp-config các dòng đã chọn');
            apply.type = 'button';
            apply.addEventListener('click', function () { dbApply(id, label); });
            actions.appendChild(apply);
        }
        if (data.stamp && !data.undone) {
            const undo = el('button', 'Hoàn tác lần sửa ' + data.stamp, 'warn');
            undo.type = 'button';
            undo.addEventListener('click', function () { dbUndo(id, label); });
            actions.appendChild(undo);
        }
        actions.appendChild(el('span', data.message || '', data.isError ? 'sr-error' : 'sr-message'));
        section.appendChild(actions);
    }
    async function dbApply(id, label) {
        const ids = Array.from(document.querySelectorAll('#sr-db-' + id + ' .sr-db-pick:checked')).map(function (b) { return Number(b.dataset.id); });
        if (!ids.length) { return; }
        if (!confirm('Sửa DB_USER/DB_PASSWORD trong wp-config.php của ' + ids.length + ' site trên ' + label + '?\nSite dùng user chung sẽ được tạo user MySQL riêng; site đã đúng user chỉ cập nhật aaPanel.\nCó sao lưu và hoàn tác được.')) { return; }
        const plan = dbPlans[id];
        plan.message = 'Đang sửa…'; plan.isError = false; dbRender(id, label, plan);
        const res = await post({ action: 'db_apply_json', vps_id: id, ids: JSON.stringify(ids) });
        if (res.error) { plan.message = res.error; plan.isError = true; }
        else {
            const fixed = {};
            (res.fixed || []).forEach(function (f) { fixed[f.id] = f; });
            plan.rows.forEach(function (r) { if (fixed[r.id]) { r.state = 'fixed'; r.reason = 'Đã xong: ' + fixed[r.id].reason + (fixed[r.id].note ? ' — ' + fixed[r.id].note : ''); r.user_same = true; r.in_panel = true; r.pw_same = true; r.bound = true; } });
            const skipped = (res.skipped || []).map(function (s) { return s.name + ' (' + s.reason + ')'; });
            if ((res.fixed || []).length) { plan.stamp = res.stamp; plan.undone = false; }
            plan.message = 'Đã sửa ' + (res.fixed || []).length + ' site.' + (skipped.length ? ' Bỏ qua: ' + skipped.join(', ') + '.' : '')
                + (res.undo ? ' File hoàn tác: ' + res.undo : '') + (res.note ? '\n' + res.note : '');
            plan.isError = skipped.length > 0 || !!res.note;
        }
        dbRender(id, label, plan);
    }
    async function dbUndo(id, label) {
        const plan = dbPlans[id];
        if (!confirm('Hoàn tác lần sửa ' + plan.stamp + ' trên ' + label + '?\nTrả lại wp-config.php cũ, mật khẩu cũ của user MySQL, xoá user đã tạo, trả lại dữ liệu aaPanel.')) { return; }
        const res = await post({ action: 'db_undo_json', vps_id: id, stamp: plan.stamp });
        if (res.error) { plan.message = res.error; plan.isError = true; }
        else {
            plan.undone = true;
            const back = {};
            (res.restored || []).forEach(function (n) { back[n] = true; });
            plan.rows.forEach(function (r) { if (r.state === 'fixed' && back[r.name]) { r.state = 'blocked'; r.reason = 'Đã hoàn tác, hãy kiểm tra lại'; } });
            const kept = (res.kept || []).map(function (k) { return k.name + ' (' + k.reason + ')'; });
            plan.message = 'Đã hoàn tác ' + (res.restored || []).length + ' site.' + (kept.length ? ' Giữ nguyên: ' + kept.join(', ') + '.' : '');
            plan.isError = kept.length > 0;
        }
        dbRender(id, label, plan);
    }
    dbScanButton.addEventListener('click', async function () {
        const chosen = boxes.filter(function (b) { return b.checked; });
        if (!chosen.length) { dbStatus.textContent = 'Hãy chọn ít nhất một VPS.'; return; }
        dbScanButton.disabled = true;
        dbResults.innerHTML = '';
        Object.keys(dbPlans).forEach(function (k) { delete dbPlans[k]; });
        const queue = chosen.map(function (b) { return { id: b.value, label: b.dataset.label }; });
        queue.forEach(function (q) { dbPlans[q.id] = { loading: true }; dbRender(q.id, q.label, dbPlans[q.id]); });
        let done = 0;
        const limit = Number(document.getElementById('sr-concurrency').value) || 4;
        dbStatus.textContent = 'Đang kiểm tra 0/' + chosen.length + ' VPS…';
        async function worker() {
            while (queue.length) {
                const q = queue.shift();
                const res = await post({ action: 'db_scan_json', vps_id: q.id });
                dbPlans[q.id] = res.error ? { error: res.error } : { rows: res.rows || [], skipped_toolkit: res.skipped_toolkit || 0 };
                dbRender(q.id, q.label, dbPlans[q.id]);
                done++;
                dbStatus.textContent = 'Đã kiểm tra ' + done + '/' + chosen.length + ' VPS';
            }
        }
        await Promise.all(Array.from({ length: Math.min(limit, queue.length) }, worker));
        dbStatus.textContent = 'Kiểm tra xong ' + chosen.length + ' VPS.';
        dbScanButton.disabled = false;
    });
})();
</script>
<?php endif; ?>
</body>
</html>
