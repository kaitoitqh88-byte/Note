<?php

declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

use phpseclib3\Net\SSH2;

require_once __DIR__ . '/WpToolkitMigrator.php';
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

session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Strict',
]);
session_start();

if (empty($_SESSION['wtm_csrf'])) {
    $_SESSION['wtm_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
$authenticated = !empty($_SESSION['wtm_authenticated'])
    && (int) ($_SESSION['wtm_authenticated_at'] ?? 0) > time() - 3600
    && $passwordConfigured && $secureConnection;
if (!$authenticated) {
    unset($_SESSION['wtm_authenticated'], $_SESSION['wtm_authenticated_at']);
}

function wtmEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function wtmLoadVpsList(string $file): array
{
    if (!is_file($file) || !is_readable($file)) {
        throw new RuntimeException('Không tìm thấy hoặc không đọc được vps.json.');
    }
    $contents = (string) file_get_contents($file);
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

function wtmConnect(array $vps, int $timeout): SSH2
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
    $ssh->setTimeout($timeout);
    if (!\SshAuthPause::login($ssh, $username, $password, 'wp_toolkit_migrator')) {
        throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function wtmRun(SSH2 $ssh, string $script): string
{
    $output = $ssh->exec('printf %s ' . WpToolkitMigrator::shellQuote(base64_encode($script)) . ' | base64 -d | bash');
    if (!is_string($output)) {
        throw new RuntimeException('Không nhận được kết quả từ VPS.');
    }
    if ($ssh->isTimeout()) {
        throw new RuntimeException('VPS phản hồi quá lâu (timeout).');
    }

    return $output;
}

$vpsList = [];
$message = '';
$error = '';
try {
    $vpsList = wtmLoadVpsList(__DIR__ . '/vps.json');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}

// API JSON cho trang: list_json (quét một VPS) và migrate_json (chuyển site trên một VPS).
$postAction = (string) ($_POST['action'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($postAction, ['list_json', 'migrate_json'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (int $status, array $payload): void {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    };
    $vpsId = (string) ($_POST['vps_id'] ?? '');
    if (!hash_equals((string) $_SESSION['wtm_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $respond(403, ['error' => 'Phiên không hợp lệ. Hãy tải lại trang.']);
    }
    if (!$authenticated) {
        $respond(401, ['error' => 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang và đăng nhập.']);
    }
    if ($error !== '' || $vpsId === '' || !ctype_digit($vpsId) || !is_array($vpsList[(int) $vpsId] ?? null)) {
        $respond(400, ['error' => $error !== '' ? $error : 'VPS không hợp lệ.']);
    }
    session_write_close();
    try {
        $vps = $vpsList[(int) $vpsId];
        if ($postAction === 'list_json') {
            set_time_limit(120);
            $data = WpToolkitMigrator::parseOutput(wtmRun(wtmConnect($vps, 90), WpToolkitMigrator::buildListScript()));
            $respond(200, ['vps_id' => $vpsId] + $data);
        }
        $siteIds = $_POST['site_ids'] ?? [];
        $script = WpToolkitMigrator::buildMigrateScript(is_array($siteIds) ? $siteIds : []);
        set_time_limit(960);
        $data = WpToolkitMigrator::parseOutput(wtmRun(wtmConnect($vps, 930), $script));
        $data['message'] = WpToolkitMigrator::messageToText($data['message'] ?? '');
        $respond(200, ['vps_id' => $vpsId] + $data);
    } catch (Throwable $exception) {
        $respond(200, ['vps_id' => $vpsId, 'error' => $exception->getMessage()]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$passwordConfigured) {
        $error = 'Công cụ chưa bật. Hãy cấu hình VPS_DNS_TOOL_PASSWORD dài ít nhất 16 ký tự trong .env.';
    } elseif (!$secureConnection) {
        $error = 'Hãy truy cập bằng HTTPS trước khi đăng nhập.';
    } elseif (!hash_equals((string) $_SESSION['wtm_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($postAction === 'login') {
        $lockoutUntil = (int) ($_SESSION['wtm_lockout_until'] ?? 0);
        if ($lockoutUntil > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $attempts = (int) ($_SESSION['wtm_failed_attempts'] ?? 0) + 1;
            $_SESSION['wtm_failed_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['wtm_lockout_until'] = time() + 900;
                unset($_SESSION['wtm_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            } else {
                $error = 'Mật khẩu không đúng.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['wtm_authenticated'] = true;
            $_SESSION['wtm_authenticated_at'] = time();
            $_SESSION['wtm_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['wtm_failed_attempts'], $_SESSION['wtm_lockout_until']);
            $authenticated = true;
            $message = 'Đăng nhập thành công.';
        }
    } elseif ($postAction === 'logout') {
        unset($_SESSION['wtm_authenticated'], $_SESSION['wtm_authenticated_at']);
        $_SESSION['wtm_csrf'] = bin2hex(random_bytes(32));
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    }
}

$csrf = (string) $_SESSION['wtm_csrf'];
$currentPage = 'wp_toolkit_migrator';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chuyển site sang WP Toolkit</title>
    <style>
        .wtm-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .wtm-card { max-width: 1300px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .wtm-page h1, .wtm-page h2, .wtm-page p, .wtm-page label, .wtm-page li { color: #fff; }
        .wtm-page input, .wtm-page select { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .wtm-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .wtm-page button:disabled { opacity: .5; cursor: default; }
        .wtm-page button.small { padding: 4px 9px; margin: 0; }
        .wtm-table { width: 100%; margin-top: 14px; border-collapse: collapse; font-size: 14px; }
        .wtm-table th, .wtm-table td { padding: 7px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; }
        .wtm-page code { color: #cfe9d5; overflow-wrap: anywhere; }
        .wtm-muted { color: #9fb3a5 !important; font-size: 13px; }
        .wtm-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .wtm-message { color: #a4ffb2 !important; white-space: pre-wrap; }
        .wtm-error { color: #ff9a9a !important; white-space: pre-wrap; }
        .wtm-row { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; }
        .wtm-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; background: #2f3d33; }
        .wtm-badge.on { background: #255a37; }
        .wtm-badge.warn { background: #6b4b12; }
        .wtm-badge.err { background: #6b1f1f; }
        .wtm-vps-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 4px 12px; max-height: 260px; overflow-y: auto; margin: 10px 0; padding: 10px; border: 1px solid #39483d; border-radius: 6px; }
        .wtm-vps-item { font-size: 14px; cursor: pointer; }
        .wtm-vps-item[hidden] { display: none; }
        #wtm-log li { margin-bottom: 4px; white-space: pre-wrap; }
        @media (max-width: 768px) {
            .wtm-page { margin-left: 0; padding: 16px; }
            .wtm-table { display: block; overflow-x: auto; }
        }
    </style>
</head>
<body>
<main class="wtm-page">
    <section class="wtm-card">
        <h1>Chuyển website sang WP Toolkit (aaPanel)</h1>
        <p>Tìm các website WordPress đang nằm ở mục <b>Website</b> của aaPanel nhưng chưa có trong <b>WP Toolkit</b>,
            rồi chuyển sang WP Toolkit trên nhiều VPS cùng lúc.</p>
        <div class="wtm-note">
            Công cụ gọi đúng chức năng “Migrate from Website” có sẵn trong aaPanel 8 (không sửa file website, không đổi nginx hay database WordPress).
            Trước mỗi lần chuyển, database của panel được sao lưu thành <code><?= wtmEscape(WpToolkitMigrator::PANEL_DB) ?>.bak-wptk-&lt;thời gian&gt;</code>.
            Sau khi chuyển, công cụ kiểm tra lại từng site đã thành <code>WP2</code> và có bản ghi WP Toolkit chưa.
            aaPanel chỉ chuyển được site có database (theo <code>DB_NAME</code> trong wp-config) đã <b>gắn với website</b> trong mục Database; site chưa gắn sẽ không được chọn sẵn.
        </div>

        <?php if (!$passwordConfigured): ?>
            <p class="wtm-error">Công cụ chưa bật. Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="wtm-error">Hãy truy cập trang này bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="wtm-error">Không tìm thấy <code>vendor/autoload.php</code>; SSH chưa khả dụng.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= wtmEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php else: ?>
            <div class="wtm-row" style="justify-content: space-between">
                <h2 style="margin: 0">Chọn VPS cần quét</h2>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= wtmEscape($csrf) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Đăng xuất</button>
                </form>
            </div>
            <div class="wtm-row">
                <input type="search" id="wtm-vps-filter" placeholder="Lọc theo IP hoặc tên VPS" style="min-width: 260px">
                <button type="button" class="small" id="wtm-vps-all">Chọn tất cả</button>
                <button type="button" class="small" id="wtm-vps-none">Bỏ chọn</button>
                <label for="wtm-concurrency" class="wtm-muted">Chạy song song</label>
                <select id="wtm-concurrency"><?php foreach ([1, 2, 4, 6, 8] as $n): ?><option value="<?= $n ?>" <?= $n === 4 ? 'selected' : '' ?>><?= $n ?> VPS</option><?php endforeach; ?></select>
            </div>
            <div class="wtm-vps-grid">
                <?php foreach ($vpsList as $index => $vps): ?>
                    <?php if (is_array($vps) && !empty($vps['ip'])): ?>
                        <?php $label = trim((string) ($vps['info'] ?? $vps['name'] ?? ''));
                        $label = ($label !== '' ? $label . ' - ' : '') . (string) $vps['ip']; ?>
                        <label class="wtm-vps-item" data-search="<?= wtmEscape(strtolower($label)) ?>">
                            <input type="checkbox" class="wtm-vps" value="<?= (int) $index ?>" data-label="<?= wtmEscape($label) ?>" data-ip="<?= wtmEscape((string) $vps['ip']) ?>">
                            <?= wtmEscape($label) ?>
                        </label>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <button type="button" id="wtm-scan">Quét các VPS đã chọn</button>
            <span class="wtm-muted" id="wtm-scan-status"></span>
        <?php endif; ?>

        <?php if ($message !== ''): ?><p class="wtm-message"><?= wtmEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="wtm-error"><?= wtmEscape($error) ?></p><?php endif; ?>
    </section>

    <?php if ($authenticated): ?>
        <section class="wtm-card" id="wtm-result" hidden>
            <h2>Website có thể chuyển sang WP Toolkit (<span id="wtm-count">0</span>)</h2>
            <p class="wtm-muted" id="wtm-summary"></p>
            <div class="wtm-row">
                <input type="search" id="wtm-site-filter" placeholder="Lọc website hoặc VPS" style="min-width: 260px">
            </div>
            <table class="wtm-table">
                <thead><tr><th><input type="checkbox" id="wtm-check-all" title="Chọn tất cả site đang hiện"></th><th>VPS</th><th>Website</th><th>Thư mục</th><th>WordPress</th><th>Database</th><th>Trạng thái</th></tr></thead>
                <tbody id="wtm-body"></tbody>
            </table>
            <button type="button" id="wtm-migrate" disabled>Chuyển các site đã chọn sang WP Toolkit</button>
            <span class="wtm-muted" id="wtm-migrate-status"></span>
            <h2>Nhật ký</h2>
            <ul id="wtm-log"></ul>
        </section>
    <?php endif; ?>
</main>
<script>
(function () {
    const scanButton = document.getElementById('wtm-scan');
    if (!scanButton) {
        return;
    }
    const csrf = <?= json_encode($csrf) ?>;
    const storageKey = 'wtm_selected_vps';
    const boxes = Array.from(document.querySelectorAll('input.wtm-vps'));
    const scanStatus = document.getElementById('wtm-scan-status');
    const result = document.getElementById('wtm-result');
    const body = document.getElementById('wtm-body');
    const log = document.getElementById('wtm-log');
    const siteFilter = document.getElementById('wtm-site-filter');
    const checkAll = document.getElementById('wtm-check-all');
    const migrateButton = document.getElementById('wtm-migrate');
    const migrateStatus = document.getElementById('wtm-migrate-status');
    let rows = [];
    let busy = false;

    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(saved)) { boxes.forEach(function (b) { b.checked = saved.indexOf(b.value) !== -1; }); }
    } catch (e) { /* bỏ qua lựa chọn đã lưu bị hỏng */ }
    function saveSelection() {
        localStorage.setItem(storageKey, JSON.stringify(boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; })));
    }
    boxes.forEach(function (b) { b.addEventListener('change', saveSelection); });
    document.getElementById('wtm-vps-filter').addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('.wtm-vps-item').forEach(function (item) {
            item.hidden = q !== '' && item.dataset.search.indexOf(q) === -1;
        });
    });
    function setVisible(checked) {
        document.querySelectorAll('.wtm-vps-item').forEach(function (item) {
            if (!item.hidden) { item.querySelector('input').checked = checked; }
        });
        saveSelection();
    }
    document.getElementById('wtm-vps-all').addEventListener('click', function () { setVisible(true); });
    document.getElementById('wtm-vps-none').addEventListener('click', function () { setVisible(false); });

    function el(tag, text, className) {
        const node = document.createElement(tag);
        if (text !== undefined && text !== null) { node.textContent = String(text); }
        if (className) { node.className = className; }
        return node;
    }
    function addLog(text, isError) {
        log.appendChild(el('li', new Date().toLocaleTimeString('vi-VN') + '  ' + text, isError ? 'wtm-error' : 'wtm-message'));
    }
    async function post(fields) {
        const data = new FormData();
        data.append('csrf_token', csrf);
        Object.keys(fields).forEach(function (k) {
            [].concat(fields[k]).forEach(function (v) { data.append(k, v); });
        });
        const response = await fetch(window.location.pathname, { method: 'POST', body: data, credentials: 'same-origin' });
        const text = await response.text();
        let json;
        try { json = JSON.parse(text); } catch (e) { throw new Error('Phản hồi không phải JSON (HTTP ' + response.status + ')'); }
        if (json.error) { throw new Error(json.error); }
        return json;
    }
    async function runPool(items, task) {
        const concurrency = parseInt(document.getElementById('wtm-concurrency').value, 10) || 4;
        const queue = items.slice();
        async function worker() {
            while (queue.length > 0) { await task(queue.shift()); }
        }
        const workers = [];
        for (let i = 0; i < Math.min(concurrency, items.length); i++) { workers.push(worker()); }
        await Promise.all(workers);
    }

    function visibleRows() {
        const q = siteFilter.value.trim().toLowerCase();
        return rows.filter(function (r) {
            return q === '' || r.name.toLowerCase().indexOf(q) !== -1 || r.vpsLabel.toLowerCase().indexOf(q) !== -1;
        });
    }
    function updateButton() {
        const n = rows.filter(function (r) { return r.checked && r.state === 'pending'; }).length;
        migrateButton.disabled = busy || n === 0;
        migrateButton.textContent = 'Chuyển ' + n + ' site đã chọn sang WP Toolkit';
    }
    function render() {
        const visible = visibleRows();
        body.replaceChildren();
        visible.forEach(function (r) {
            const tr = el('tr');
            const cb = el('td');
            if (r.state === 'pending') {
                const input = document.createElement('input');
                input.type = 'checkbox';
                input.checked = r.checked;
                input.disabled = busy;
                input.addEventListener('change', function () { r.checked = input.checked; updateButton(); });
                cb.appendChild(input);
            }
            tr.appendChild(cb);
            tr.appendChild(el('td', r.vpsIp, 'wtm-muted'));
            const site = el('td');
            site.appendChild(el('code', r.name));
            tr.appendChild(site);
            tr.appendChild(el('td', r.path, 'wtm-muted'));
            tr.appendChild(el('td', r.wp_version ? r.wp_version : (r.has_config ? '?' : 'Không thấy wp-config.php'), r.has_config ? '' : 'wtm-error'));
            const db = el('td');
            if (!r.db_name) {
                db.appendChild(el('span', 'Không đọc được DB_NAME', 'wtm-badge err'));
            } else {
                db.appendChild(el('code', r.db_name));
                db.appendChild(document.createElement('br'));
                if (!r.db_in_panel) {
                    db.appendChild(el('span', 'Không có trong mục Database của aaPanel', 'wtm-badge err'));
                } else if (!r.db_bound) {
                    db.appendChild(el('span', r.db_bound_to ? 'Đang gắn với site ID ' + r.db_bound_to : 'Chưa gắn với website', 'wtm-badge warn'));
                } else {
                    db.appendChild(el('span', 'Đã gắn', 'wtm-badge on'));
                }
                if (r.db_in_panel && !r.db_user_match) {
                    db.appendChild(el('div', 'DB_USER trong wp-config (' + r.db_user + ') khác user aaPanel', 'wtm-muted'));
                }
            }
            tr.appendChild(db);
            const st = el('td');
            const badges = {
                pending: ['Chưa chuyển', ''],
                running: ['Đang chuyển…', 'warn'],
                done: ['Đã ở WP Toolkit', 'on'],
                failed: ['Lỗi', 'err']
            };
            st.appendChild(el('span', badges[r.state][0], 'wtm-badge ' + badges[r.state][1]));
            if (r.detail) { st.appendChild(el('div', r.detail, 'wtm-muted')); }
            tr.appendChild(st);
            body.appendChild(tr);
        });
        document.getElementById('wtm-count').textContent = visible.length + ' / ' + rows.length;
        checkAll.disabled = busy;
        updateButton();
    }
    siteFilter.addEventListener('input', render);
    checkAll.addEventListener('change', function () {
        visibleRows().forEach(function (r) { if (r.state === 'pending') { r.checked = checkAll.checked; } });
        render();
    });

    scanButton.addEventListener('click', async function () {
        const selected = boxes.filter(function (b) { return b.checked; });
        if (selected.length === 0) { scanStatus.textContent = 'Hãy chọn ít nhất một VPS.'; return; }
        rows = [];
        log.replaceChildren();
        result.hidden = false;
        busy = true;
        scanButton.disabled = true;
        let done = 0;
        let totalWp2 = 0;
        render();
        scanStatus.textContent = 'Đang quét 0 / ' + selected.length + ' VPS…';
        await runPool(selected, async function (box) {
            try {
                const json = await post({ action: 'list_json', vps_id: box.value });
                totalWp2 += json.wp2_count || 0;
                (json.eligible || []).forEach(function (s) {
                    rows.push({
                        vpsId: box.value, vpsLabel: box.dataset.label, vpsIp: box.dataset.ip,
                        id: s.id, name: s.name, path: s.path, wp_version: s.wp_version, has_config: s.has_config,
                        db_name: s.db_name || '', db_user: s.db_user || '', db_in_panel: !!s.db_in_panel, db_bound: !!s.db_bound,
                        db_user_match: !!s.db_user_match, db_bound_to: s.db_bound_to || null,
                        checked: !!s.has_config && !!s.db_bound, state: 'pending', detail: ''
                    });
                });
                addLog(box.dataset.label + ': ' + (json.eligible || []).length + ' site có thể chuyển, ' + (json.wp2_count || 0) + ' site đã ở WP Toolkit.');
            } catch (e) {
                addLog(box.dataset.label + ': ' + e.message, true);
            }
            done++;
            scanStatus.textContent = 'Đang quét ' + done + ' / ' + selected.length + ' VPS…';
            render();
        });
        busy = false;
        scanButton.disabled = false;
        scanStatus.textContent = 'Đã quét xong ' + selected.length + ' VPS.';
        document.getElementById('wtm-summary').textContent = rows.length + ' site có thể chuyển · ' + totalWp2 + ' site đã ở WP Toolkit trên các VPS đã quét.';
        render();
    });

    migrateButton.addEventListener('click', async function () {
        const chosen = rows.filter(function (r) { return r.checked && r.state === 'pending'; });
        if (chosen.length === 0) { return; }
        const byVps = {};
        chosen.forEach(function (r) { (byVps[r.vpsId] = byVps[r.vpsId] || []).push(r); });
        const groups = Object.keys(byVps).map(function (k) { return byVps[k]; });
        if (!confirm('Chuyển ' + chosen.length + ' site trên ' + groups.length + ' VPS sang WP Toolkit?')) { return; }
        busy = true;
        scanButton.disabled = true;
        chosen.forEach(function (r) { r.state = 'running'; r.detail = ''; });
        render();
        let done = 0;
        migrateStatus.textContent = 'Đang chuyển 0 / ' + groups.length + ' VPS…';
        await runPool(groups, async function (group) {
            const label = group[0].vpsLabel;
            try {
                const json = await post({ action: 'migrate_json', vps_id: group[0].vpsId, 'site_ids[]': group.map(function (r) { return r.id; }) });
                const states = {};
                (json.sites || []).forEach(function (s) { states[s.id] = s; });
                let ok = 0;
                group.forEach(function (r) {
                    const s = states[r.id];
                    if (s && s.migrated) { r.state = 'done'; r.checked = false; ok++; }
                    else { r.state = 'failed'; r.detail = s ? (s.msg || 'Vẫn là ' + (s.project_type || '?')) : 'Bị bỏ qua (không còn trong danh sách chuyển được)'; }
                });
                addLog(label + ': chuyển thành công ' + ok + ' / ' + group.length + ' site.'
                    + '\nSao lưu panel DB: ' + (json.backup || '?'), ok !== group.length);
            } catch (e) {
                group.forEach(function (r) { r.state = 'failed'; r.detail = e.message; });
                addLog(label + ': ' + e.message, true);
            }
            done++;
            migrateStatus.textContent = 'Đang chuyển ' + done + ' / ' + groups.length + ' VPS…';
            render();
        });
        busy = false;
        scanButton.disabled = false;
        const okCount = chosen.filter(function (r) { return r.state === 'done'; }).length;
        migrateStatus.textContent = 'Xong: ' + okCount + ' / ' + chosen.length + ' site đã vào WP Toolkit.';
        render();
    });
})();
</script>
</body>
</html>
