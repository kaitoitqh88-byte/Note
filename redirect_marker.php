<?php

declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

use phpseclib3\Net\SSH2;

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
if (empty($_SESSION['rm_csrf'])) {
    $_SESSION['rm_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
$authenticated = !empty($_SESSION['rm_authenticated'])
    && (int) ($_SESSION['rm_authenticated_at'] ?? 0) > time() - 3600
    && $passwordConfigured && $secureConnection;
if (!$authenticated) {
    unset($_SESSION['rm_authenticated'], $_SESSION['rm_authenticated_at']);
}

function rmEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function rmLoadVpsList(string $file): array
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

function rmConnect(array $vps, int $timeout): SSH2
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
    if (!\SshAuthPause::login($ssh, $username, $credential, 'redirect_marker')) {
        throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function rmRun(SSH2 $ssh, string $script): array
{
    $output = $ssh->exec('printf %s ' . RedirectMarker::shellQuote(base64_encode($script)) . ' | base64 -d | bash');
    if (!is_string($output)) {
        throw new RuntimeException('Không nhận được kết quả từ VPS.');
    }
    if ($ssh->isTimeout()) {
        throw new RuntimeException('VPS phản hồi quá lâu (timeout).');
    }
    $data = RedirectMarker::parseOutput($output);
    if (!empty($data['error'])) {
        throw new RuntimeException((string) $data['error']);
    }

    return $data;
}

$vpsList = [];
$message = '';
$error = '';
try {
    $vpsList = rmLoadVpsList(__DIR__ . '/vps.json');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
$action = (string) ($_POST['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['scan_json', 'apply_json'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!hash_equals((string) $_SESSION['rm_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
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
            // Chỉ đọc: CSDL aaPanel, redirect.conf và gọi HTTP trang chủ từng site.
            set_time_limit(300);
            $scan = rmRun(rmConnect($vps, 240), RedirectMarker::buildScanScript());
            $plan = RedirectMarker::planScan($scan, [
                'include_temp' => !empty($_POST['include_temp']),
                'remove_stale' => !empty($_POST['remove_stale']),
            ]);
            $respond(['vps_id' => $vpsId, 'rows' => $plan['rows'], 'counts' => $plan['counts']]);
        }
        if ($action === 'apply_json') {
            set_time_limit(120);
            $raw = json_decode((string) ($_POST['changes'] ?? '[]'), true);
            if (!is_array($raw) || $raw === [] || count($raw) > 2000) {
                throw new RuntimeException('Chưa chọn site nào để ghi mô tả.');
            }
            $changes = [];
            foreach ($raw as $change) {
                $change = is_array($change) ? $change : [];
                $problem = RedirectMarker::validateChange($change);
                if ($problem !== '') {
                    throw new RuntimeException('Site #' . (int) ($change['id'] ?? 0) . ': ' . $problem);
                }
                $changes[] = $change;
            }
            $result = rmRun(rmConnect($vps, 90), RedirectMarker::buildApplyScript($changes, RedirectMarker::newStamp()));
            $respond(['vps_id' => $vpsId, 'updated' => $result['updated'] ?? [], 'skipped' => $result['skipped'] ?? [], 'backup' => $result['backup'] ?? '']);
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
    } elseif (!hash_equals((string) $_SESSION['rm_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        $lockoutUntil = (int) ($_SESSION['rm_lockout_until'] ?? 0);
        if ($lockoutUntil > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $attempts = (int) ($_SESSION['rm_failed_attempts'] ?? 0) + 1;
            $_SESSION['rm_failed_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['rm_lockout_until'] = time() + 900;
                unset($_SESSION['rm_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            } else {
                $error = 'Mật khẩu không đúng.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['rm_authenticated'] = true;
            $_SESSION['rm_authenticated_at'] = time();
            $_SESSION['rm_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['rm_failed_attempts'], $_SESSION['rm_lockout_until']);
            $authenticated = true;
            $message = 'Đăng nhập thành công.';
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['rm_authenticated'], $_SESSION['rm_authenticated_at']);
        $_SESSION['rm_csrf'] = bin2hex(random_bytes(32));
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    }
}

$csrf = (string) $_SESSION['rm_csrf'];
$currentPage = 'redirect_marker';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Đánh dấu site 301 trên aaPanel</title>
    <style>
        .rm-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .rm-card { max-width: 1400px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .rm-page h1, .rm-page h2, .rm-page h3, .rm-page p, .rm-page label, .rm-page li { color: #fff; }
        .rm-page input[type=search], .rm-page input[type=password], .rm-page select { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .rm-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .rm-page button.small { padding: 4px 9px; margin: 0 4px 0 0; }
        .rm-page button:disabled { opacity: .5; cursor: default; }
        .rm-table { width: 100%; margin-top: 12px; border-collapse: collapse; font-size: 14px; }
        .rm-table th, .rm-table td { padding: 6px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; }
        .rm-table td.num, .rm-table th.num { text-align: right; font-variant-numeric: tabular-nums; }
        .rm-page code { color: #cfe9d5; overflow-wrap: anywhere; }
        .rm-muted { color: #9fb3a5 !important; font-size: 13px; }
        .rm-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .rm-message { color: #a4ffb2 !important; white-space: pre-wrap; }
        .rm-error { color: #ff9a9a !important; white-space: pre-wrap; }
        .rm-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .rm-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; background: #2f3d33; white-space: nowrap; }
        .rm-badge.on { background: #255a37; }
        .rm-badge.warn { background: #6b4b12; }
        .rm-badge.err { background: #6b1f1f; }
        .rm-vps-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 4px 12px; max-height: 260px; overflow-y: auto; margin: 10px 0; padding: 10px; border: 1px solid #39483d; border-radius: 6px; }
        .rm-vps-item { font-size: 14px; cursor: pointer; }
        .rm-vps-item[hidden] { display: none; }
        .rm-new { color: #a4ffb2; }
        .rm-del { color: #ffb4b4; text-decoration: line-through; }
        @media (max-width: 768px) { .rm-page { margin-left: 0; padding: 16px; } .rm-table { display: block; overflow-x: auto; } }
    </style>
</head>
<body>
<main class="rm-page">
    <section class="rm-card">
        <h1>Đánh dấu site 301 trên aaPanel</h1>
        <p>Quét các website trong aaPanel của từng VPS, tìm site đang chuyển hướng sang domain khác rồi ghi nhãn vào đầu
            <b>mô tả (Remark/ps)</b> của site, mô tả chỉ còn <code>301</code>, để nhìn danh sách site trong aaPanel là biết site nào đang 301.</p>
        <div class="rm-note">Cách phát hiện:
            <ul>
                <li><b>HTTP</b>: từ chính VPS gọi trang chủ <code>https://site/</code> (qua DNS công khai, nên thấy cả 301 đặt trên Cloudflare: Redirect Rules, Page Rules).
                    Chuyển hướng http→https hoặc sang www/domain phụ của chính site không tính.</li>
                <li><b>aaPanel</b>: chuyển hướng toàn site đang bật trong mục Redirect của site (<code>data/redirect.conf</code>).</li>
            </ul>
            Quét chỉ đọc. Khi bật <b>Tự động ghi mô tả khi quét xong</b>, mỗi VPS quét xong sẽ được ghi mô tả ngay; nếu tắt thì bấm <b>Ghi mô tả</b> mới đổi cột mô tả của các dòng đã chọn; mô tả cũ được sao lưu vào
            <code><?= rmEscape(RedirectMarker::BACKUP_DIR) ?>/ps-&lt;ngày-giờ&gt;.json</code> trên VPS. Không đổi cấu hình site, nginx hay Cloudflare.</div>

        <?php if (!$passwordConfigured): ?>
            <p class="rm-error">Công cụ chưa bật. Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="rm-error">Hãy truy cập bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="rm-error">Không tìm thấy <code>vendor/autoload.php</code>; SSH chưa khả dụng.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= rmEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php else: ?>
            <div class="rm-row" style="justify-content: space-between">
                <h2 style="margin: 0">Chọn VPS</h2>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= rmEscape($csrf) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Đăng xuất</button>
                </form>
            </div>
            <div class="rm-row">
                <input type="search" id="rm-vps-filter" placeholder="Lọc theo IP hoặc tên VPS" style="min-width: 260px">
                <button type="button" class="small" id="rm-vps-all">Chọn tất cả</button>
                <button type="button" class="small" id="rm-vps-none">Bỏ chọn</button>
                <label for="rm-concurrency" class="rm-muted">Song song</label>
                <select id="rm-concurrency"><?php foreach ([1, 2, 4, 6, 8] as $n): ?><option value="<?= $n ?>" <?= $n === 4 ? 'selected' : '' ?>><?= $n ?> VPS</option><?php endforeach; ?></select>
            </div>
            <div class="rm-vps-grid">
                <?php foreach ($vpsList as $index => $vps): ?>
                    <?php if (is_array($vps) && !empty($vps['ip'])): ?>
                        <?php $name = RedirectMarker::vpsName($vps);
                        $label = ($name !== '' ? $name . ' - ' : '') . (string) $vps['ip']; ?>
                        <label class="rm-vps-item" data-search="<?= rmEscape(strtolower($label)) ?>">
                            <input type="checkbox" class="rm-vps" value="<?= (int) $index ?>" data-label="<?= rmEscape($label) ?>">
                            <?= rmEscape($label) ?>
                        </label>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <div class="rm-row">
                <label><input type="checkbox" id="rm-remove-stale" checked> Gỡ nhãn của site không còn chuyển hướng</label>
                <label><input type="checkbox" id="rm-include-temp"> Đánh dấu cả chuyển hướng tạm (302/307)</label>
                <label><input type="checkbox" id="rm-auto-apply" checked> Tự động ghi mô tả khi quét xong</label>
            </div>
            <button type="button" id="rm-scan">Quét các VPS đã chọn</button>
            <button type="button" id="rm-apply-all" hidden>Ghi mô tả tất cả dòng đã chọn</button>
            <span class="rm-muted" id="rm-status"></span>
        <?php endif; ?>

        <?php if ($message !== ''): ?><p class="rm-message"><?= rmEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="rm-error"><?= rmEscape($error) ?></p><?php endif; ?>
    </section>

    <?php if ($authenticated): ?>
        <div id="rm-results"></div>
    <?php endif; ?>
</main>
<?php if ($authenticated): ?>
<script>
(function () {
    const csrf = <?= json_encode($csrf) ?>;
    const storageKey = 'rm_selected_vps';
    const boxes = Array.from(document.querySelectorAll('.rm-vps'));
    const results = document.getElementById('rm-results');
    const status = document.getElementById('rm-status');
    const scanButton = document.getElementById('rm-scan');
    const applyAll = document.getElementById('rm-apply-all');
    const plans = {};
    const autoApply = document.getElementById('rm-auto-apply');
    const autoKey = 'rm_auto_apply';
    if (localStorage.getItem(autoKey) !== null) { autoApply.checked = localStorage.getItem(autoKey) === '1'; }
    autoApply.addEventListener('change', function () { localStorage.setItem(autoKey, autoApply.checked ? '1' : '0'); });

    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(saved)) { boxes.forEach(function (b) { b.checked = saved.indexOf(b.value) !== -1; }); }
    } catch (e) {}
    function saveSelection() {
        localStorage.setItem(storageKey, JSON.stringify(boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; })));
    }
    boxes.forEach(function (b) { b.addEventListener('change', saveSelection); });
    document.getElementById('rm-vps-filter').addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('.rm-vps-item').forEach(function (item) { item.hidden = q !== '' && item.dataset.search.indexOf(q) === -1; });
    });
    function setVisible(checked) {
        document.querySelectorAll('.rm-vps-item').forEach(function (item) { if (!item.hidden) { item.querySelector('input').checked = checked; } });
        saveSelection();
    }
    document.getElementById('rm-vps-all').addEventListener('click', function () { setVisible(true); });
    document.getElementById('rm-vps-none').addEventListener('click', function () { setVisible(false); });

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

    const STATE = { redirect: ['Đang chuyển hướng', 'on'], temporary: ['Chuyển hướng tạm', 'warn'], none: ['Không chuyển hướng', ''], error: ['Không gọi được', 'err'] };
    const CHANGE = { add: 'Thêm nhãn', update: 'Sửa nhãn', remove: 'Gỡ nhãn', none: '' };

    function card(id) {
        let section = document.getElementById('rm-vps-' + id);
        if (!section) {
            section = el('section', null, 'rm-card');
            section.id = 'rm-vps-' + id;
            results.appendChild(section);
        }
        return section;
    }

    function render(id, label, data) {
        const section = card(id);
        section.innerHTML = '';
        const head = el('div', null, 'rm-row');
        head.style.justifyContent = 'space-between';
        head.appendChild(el('h3', label));
        section.appendChild(head);
        if (data.loading) { section.appendChild(el('p', 'Đang quét…', 'rm-muted')); return; }
        if (data.error) { section.appendChild(el('p', data.error, 'rm-error')); return; }
        const c = data.counts;
        section.appendChild(el('p', c.sites + ' site · ' + c.redirect + ' đang chuyển hướng' + (c.temporary ? ' · ' + c.temporary + ' tạm' : '')
            + (c.error ? ' · ' + c.error + ' không gọi được' : '') + ' · ' + c.changes + ' mô tả cần đổi', 'rm-muted'));

        const table = el('table', null, 'rm-table');
        table.innerHTML = '<thead><tr><th></th><th>Site</th><th>Trạng thái</th><th>Đích</th><th>Nguồn</th><th>HTTP</th><th>Mô tả hiện tại → mới</th></tr></thead>';
        const body = el('tbody');
        data.rows.forEach(function (r, i) {
            const tr = el('tr');
            const pick = el('td');
            if (r.change !== 'none') {
                const box = el('input');
                box.type = 'checkbox';
                box.checked = true;
                box.className = 'rm-pick';
                box.dataset.index = String(i);
                pick.appendChild(box);
            }
            tr.appendChild(pick);
            tr.appendChild(el('td', r.name));
            const st = el('td');
            const s = STATE[r.state] || [r.state, ''];
            st.appendChild(el('span', s[0] + (r.code ? ' ' + r.code : ''), 'rm-badge ' + s[1]));
            tr.appendChild(st);
            tr.appendChild(el('td', r.target || ''));
            tr.appendChild(el('td', (r.sources || []).join(' + ')));
            tr.appendChild(el('td', r.chain || '', 'rm-muted'));
            const ps = el('td');
            if (r.change === 'none') {
                ps.appendChild(el('span', r.ps));
            } else {
                ps.appendChild(el('span', CHANGE[r.change] + ': ', 'rm-muted'));
                ps.appendChild(el('span', r.ps, 'rm-del'));
                ps.appendChild(el('br'));
                ps.appendChild(el('span', r.new_ps, 'rm-new'));
            }
            tr.appendChild(ps);
            body.appendChild(tr);
        });
        table.appendChild(body);
        section.appendChild(table);

        const actions = el('div', null, 'rm-row');
        if (c.changes > 0) {
            const apply = el('button', 'Ghi mô tả các dòng đã chọn');
            apply.type = 'button';
            apply.addEventListener('click', function () { applyVps(id, label, true); });
            actions.appendChild(apply);
        }
        actions.appendChild(el('span', data.applyMessage || '', data.applyError ? 'rm-error' : 'rm-message'));
        section.appendChild(actions);
    }

    function picked(id) {
        const plan = plans[id];
        if (!plan || !plan.rows) { return []; }
        return Array.from(document.querySelectorAll('#rm-vps-' + id + ' .rm-pick:checked')).map(function (b) {
            const r = plan.rows[Number(b.dataset.index)];
            return { id: r.id, name: r.name, ps: r.ps, new_ps: r.new_ps };
        });
    }

    async function applyVps(id, label, ask) {
        const changes = picked(id);
        if (!changes.length) { return; }
        if (ask && !confirm('Ghi mô tả cho ' + changes.length + ' site trên ' + label + '?')) { return; }
        const res = await post({ action: 'apply_json', vps_id: id, changes: JSON.stringify(changes) });
        const plan = plans[id];
        if (res.error) {
            plan.applyMessage = res.error;
            plan.applyError = true;
        } else {
            const done = {};
            (res.updated || []).forEach(function (x) { done[x] = true; });
            plan.rows.forEach(function (r) {
                if (done[r.id]) { r.ps = r.new_ps; r.change = 'none'; }
            });
            plan.counts.changes = plan.rows.filter(function (r) { return r.change !== 'none'; }).length;
            plan.applyMessage = 'Đã ghi ' + (res.updated || []).length + ' site'
                + ((res.skipped || []).length ? ', bỏ qua ' + res.skipped.length + ' site (mô tả đã bị đổi từ lúc quét, hãy quét lại)' : '')
                + '. Sao lưu: ' + res.backup;
            plan.applyError = (res.skipped || []).length > 0;
        }
        render(id, label, plan);
        refreshApplyAll();
    }

    function refreshApplyAll() {
        applyAll.hidden = !Object.keys(plans).some(function (id) { return plans[id].counts && plans[id].counts.changes > 0; });
    }

    applyAll.addEventListener('click', async function () {
        const ids = Object.keys(plans).filter(function (id) { return plans[id].counts && plans[id].counts.changes > 0; });
        const total = ids.reduce(function (n, id) { return n + picked(id).length; }, 0);
        if (!total || !confirm('Ghi mô tả cho ' + total + ' site trên ' + ids.length + ' VPS?')) { return; }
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
        const limit = Number(document.getElementById('rm-concurrency').value) || 4;
        status.textContent = 'Đang quét 0/' + queue.length + ' VPS…';
        async function worker() {
            while (queue.length) {
                const q = queue.shift();
                const res = await post({
                    action: 'scan_json', vps_id: q.id,
                    remove_stale: document.getElementById('rm-remove-stale').checked ? '1' : '',
                    include_temp: document.getElementById('rm-include-temp').checked ? '1' : ''
                });
                plans[q.id] = res.error ? { label: q.label, error: res.error } : { label: q.label, rows: res.rows, counts: res.counts };
                render(q.id, q.label, plans[q.id]);
                if (autoApply.checked && !res.error && res.counts && res.counts.changes > 0) {
                    plans[q.id].applyMessage = 'Đang tự động ghi mô tả…';
                    render(q.id, q.label, plans[q.id]);
                    await applyVps(q.id, q.label, false);
                }
                done++;
                status.textContent = 'Đã quét ' + done + '/' + chosen.length + ' VPS';
                refreshApplyAll();
            }
        }
        await Promise.all(Array.from({ length: Math.min(limit, queue.length) }, worker));
        status.textContent = 'Quét xong ' + chosen.length + ' VPS.' + (autoApply.checked ? ' Đã tự động ghi mô tả.' : ' Kiểm tra các dòng đã chọn rồi bấm Ghi mô tả.');
        scanButton.disabled = false;
    });
})();
</script>
<?php endif; ?>
</body>
</html>
