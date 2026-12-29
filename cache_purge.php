<?php

declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

use phpseclib3\Net\SSH2;

require_once __DIR__ . '/CachePurger.php';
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
if (empty($_SESSION['cp_csrf'])) {
    $_SESSION['cp_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
$authenticated = !empty($_SESSION['cp_authenticated'])
    && (int) ($_SESSION['cp_authenticated_at'] ?? 0) > time() - 3600
    && $passwordConfigured && $secureConnection;
if (!$authenticated) {
    unset($_SESSION['cp_authenticated'], $_SESSION['cp_authenticated_at']);
}

function cpEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function cpLoadVpsList(string $file): array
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

function cpConnect(array $vps, int $timeout): SSH2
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
    if (!\SshAuthPause::login($ssh, $username, $password, 'cache_purge')) {
        throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function cpRun(SSH2 $ssh, string $script): string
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

$vpsList = [];
$vpsError = '';
try {
    $vpsList = cpLoadVpsList(__DIR__ . '/vps.json');
} catch (Throwable $exception) {
    $vpsError = $exception->getMessage();
}

$action = (string) ($_POST['action'] ?? '');
$jsonActions = ['vps_json', 'cf_json'];
$error = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, $jsonActions, true)) {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!hash_equals((string) $_SESSION['cp_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $respond(['error' => 'Phiên không hợp lệ. Hãy tải lại trang.']);
    }
    if (!$authenticated) {
        $respond(['error' => 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang.']);
    }
    // Nhả khóa session trước khi chạy lâu, nếu không các trang khác dùng chung session sẽ chờ ở session_start().
    session_write_close();
    $dry = filter_var($_POST['dry'] ?? '0', FILTER_VALIDATE_BOOLEAN);
    try {
        if ($action === 'vps_json') {
            $index = (int) ($_POST['vps'] ?? -1);
            if (!isset($vpsList[$index]) || !is_array($vpsList[$index])) {
                throw new RuntimeException('VPS không tồn tại.');
            }
            $domains = [];
            foreach ((array) ($_POST['domains'] ?? []) as $raw) {
                $domain = SiteDecommissioner::normalizeDomain((string) $raw);
                if ($domain !== '') {
                    $domains[$domain] = $domain;
                }
            }
            $domains = array_values($domains);
            if (count($domains) > CachePurger::MAX_DOMAINS) {
                throw new RuntimeException('Tối đa ' . CachePurger::MAX_DOMAINS . ' domain mỗi lần.');
            }
            $options = CachePurger::normalizeOptions((array) ($_POST['opts'] ?? []));
            $script = CachePurger::buildScript($domains, $options, $dry);
            $parsed = CachePurger::parseOutput(cpRun(cpConnect($vpsList[$index], 900), $script));
            $parsed['ip'] = (string) ($vpsList[$index]['ip'] ?? '');
            $respond($parsed);
        }

        // cf_json: xoá toàn bộ cache Cloudflare của zone chứa domain.
        $domain = SiteDecommissioner::normalizeDomain((string) ($_POST['domain'] ?? ''));
        if ($domain === '') {
            throw new RuntimeException('Domain không hợp lệ.');
        }
        require_once __DIR__ . '/config.php';
        require_once __DIR__ . '/CloudflareAPI.php';
        $api = new CloudflareAPI();
        $zoneId = (string) $api->getZoneIdByDomain($domain);
        if ($zoneId === '') {
            $respond(['domain' => $domain, 'status' => 'nozone', 'zone' => '', 'note' => 'Domain không có zone trên Cloudflare']);
        }
        $zone = $api->getZone($zoneId, false);
        $zoneName = strtolower((string) ($zone['result']['name'] ?? ''));
        if ($dry) {
            $respond(['domain' => $domain, 'status' => 'dry', 'zone' => $zoneName, 'note' => 'Chạy thử: sẽ xoá toàn bộ cache của zone ' . $zoneName]);
        }
        $response = $api->purgeCache($zoneId);
        if (!empty($response['success'])) {
            $respond(['domain' => $domain, 'status' => 'ok', 'zone' => $zoneName, 'note' => 'Đã xoá toàn bộ cache Cloudflare của zone ' . $zoneName]);
        }
        $detail = '';
        if (isset($response['errors'][0]['message'])) {
            $detail = (string) $response['errors'][0]['message'];
        } elseif (is_string($response['error'] ?? null)) {
            $detail = (string) $response['error'];
        }
        $respond(['domain' => $domain, 'status' => 'error', 'zone' => $zoneName, 'note' => 'Cloudflare từ chối: ' . ($detail !== '' ? $detail : 'lỗi không rõ')]);
    } catch (Throwable $exception) {
        $respond(['error' => $exception->getMessage()]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$passwordConfigured) {
        $error = 'Công cụ chưa bật. Hãy cấu hình VPS_DNS_TOOL_PASSWORD dài ít nhất 16 ký tự trong .env.';
    } elseif (!$secureConnection) {
        $error = 'Hãy truy cập bằng HTTPS trước khi đăng nhập.';
    } elseif (!hash_equals((string) $_SESSION['cp_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        $lockoutUntil = (int) ($_SESSION['cp_lockout_until'] ?? 0);
        if ($lockoutUntil > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $attempts = (int) ($_SESSION['cp_failed_attempts'] ?? 0) + 1;
            $_SESSION['cp_failed_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['cp_lockout_until'] = time() + 900;
                unset($_SESSION['cp_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            } else {
                $error = 'Mật khẩu không đúng.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['cp_authenticated'] = true;
            $_SESSION['cp_authenticated_at'] = time();
            $_SESSION['cp_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['cp_failed_attempts'], $_SESSION['cp_lockout_until']);
            $authenticated = true;
            $message = 'Đăng nhập thành công.';
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['cp_authenticated'], $_SESSION['cp_authenticated_at']);
        $_SESSION['cp_csrf'] = bin2hex(random_bytes(32));
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    }
}

$csrf = (string) $_SESSION['cp_csrf'];
$currentPage = 'cache_purge';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Xóa cache website (VPS + Cloudflare)</title>
    <style>
        .cp-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .cp-card { max-width: 1400px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .cp-page h1, .cp-page h2, .cp-page h3, .cp-page p, .cp-page label, .cp-page li { color: #fff; }
        .cp-page input, .cp-page textarea { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .cp-page textarea { width: 100%; min-height: 130px; font-family: Consolas, monospace; }
        .cp-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .cp-page button.danger { background: #8c2525; border-color: #e27d7d; }
        .cp-page button:disabled { opacity: .5; cursor: default; }
        .cp-page code { color: #cfe9d5; overflow-wrap: anywhere; }
        .cp-muted { color: #9fb3a5 !important; font-size: 13px; }
        .cp-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .cp-message { color: #a4ffb2 !important; }
        .cp-error { color: #ff9a9a !important; white-space: pre-wrap; }
        .cp-row { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 18px; margin: 8px 0; }
        .cp-box { border: 1px solid #39483d; border-radius: 6px; padding: 8px 12px; }
        .cp-box legend { color: #cfe9d5; font-size: 13px; padding: 0 4px; }
        .cp-vps { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 4px 14px; max-height: 220px; overflow-y: auto; }
        .cp-table { width: 100%; margin-top: 12px; border-collapse: collapse; font-size: 13px; }
        .cp-table th, .cp-table td { padding: 6px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; overflow-wrap: anywhere; }
        .cp-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; background: #2f3d33; white-space: nowrap; }
        .cp-badge.ok { background: #255a37; }
        .cp-badge.error { background: #6b1f1f; }
        .cp-badge.dry { background: #6b4b12; }
        @media (max-width: 768px) { .cp-page { margin-left: 0; padding: 16px; } .cp-table { display: block; overflow-x: auto; } }
    </style>
</head>
<body>
<main class="cp-page">
    <section class="cp-card">
        <h1>Xóa cache website: VPS + Cloudflare</h1>
        <p>Chọn VPS và (tuỳ chọn) dán danh sách domain. Công cụ có thể làm các việc sau, bật/tắt riêng từng việc:</p>
        <ul>
            <li><b>Cache FastCGI/Proxy của nginx</b>: đọc <code>fastcgi_cache_path</code> trong vhost của site và xoá nội dung thư mục đó.</li>
            <li><b>Cache WordPress</b>: xoá nội dung <code>wp-content/cache</code> (WP Rocket, W3 Total Cache, WP Super Cache...).</li>
            <li><b>Reload nginx</b> (và tuỳ chọn reload PHP-FPM để xoá OPcache).</li>
            <li><b>Cloudflare</b>: Purge Everything cho zone của từng domain.</li>
        </ul>
        <div class="cp-note">Chỉ xoá <b>cache</b>, không đụng tới source, database hay cấu hình. Thư mục cache nginx phải nằm trong
            <code>/dev/shm</code>, <code>/var/cache/nginx</code> hoặc <code>/www/server/nginx/*cache*</code>, đường dẫn lạ bị bỏ qua.
            Nếu nhiều site dùng chung một thư mục cache thì cache của các site đó cùng bị xoá.
            Nên bấm <b>Chạy thử</b> trước để xem số file và dung lượng sẽ bị xoá.</div>

        <?php if ($message !== ''): ?><p class="cp-message"><?= cpEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="cp-error"><?= cpEscape($error) ?></p><?php endif; ?>

        <?php if (!$passwordConfigured): ?>
            <p class="cp-error">Công cụ chưa bật. Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="cp-error">Hãy truy cập bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="cp-error">Không tìm thấy <code>vendor/autoload.php</code>; SSH chưa khả dụng.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= cpEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php elseif ($vpsError !== ''): ?>
            <p class="cp-error"><?= cpEscape($vpsError) ?></p>
        <?php else: ?>
            <div class="cp-row" style="justify-content: space-between">
                <h2 style="margin: 0">Phạm vi</h2>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= cpEscape($csrf) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Đăng xuất</button>
                </form>
            </div>

            <label for="cp-domains">Danh sách domain (để trống = <b>mọi site</b> trên các VPS đã chọn)</label>
            <textarea id="cp-domains" placeholder="example.com&#10;https://www.example2.net/" spellcheck="false"></textarea>

            <fieldset class="cp-box" style="margin-top: 10px">
                <legend>VPS (<?= count($vpsList) ?>)</legend>
                <div class="cp-row"><label><input type="checkbox" id="cp-vps-all"> Chọn tất cả</label></div>
                <div class="cp-vps">
                    <?php foreach ($vpsList as $i => $vps): ?>
                        <?php if (!is_array($vps)) { continue; } ?>
                        <label><input type="checkbox" class="cp-vps-item" value="<?= (int) $i ?>"> <?= cpEscape((string) ($vps['ip'] ?? '?')) ?></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <div class="cp-row">
                <fieldset class="cp-box">
                    <legend>Trên VPS</legend>
                    <label><input type="checkbox" class="cp-opt" value="fastcgi" checked> Cache FastCGI nginx</label>
                    <label><input type="checkbox" class="cp-opt" value="wordpress" checked> Cache WordPress</label>
                    <label><input type="checkbox" class="cp-opt" value="reload_nginx" checked> Reload nginx</label>
                    <label><input type="checkbox" class="cp-opt" value="reload_php"> Reload PHP-FPM (OPcache)</label>
                </fieldset>
                <fieldset class="cp-box">
                    <legend>Cloudflare</legend>
                    <label><input type="checkbox" id="cp-cf" checked> Purge Everything cho zone của domain</label>
                </fieldset>
            </div>
            <p class="cp-muted">Khi để trống danh sách domain, các domain trên VPS được lấy từ vhost nginx rồi mới purge Cloudflare, mỗi zone chỉ purge một lần.</p>

            <div class="cp-row">
                <button type="button" id="cp-dry">Chạy thử (không xoá gì)</button>
                <button type="button" id="cp-run" class="danger">Xoá cache</button>
                <button type="button" id="cp-stop" disabled>Dừng</button>
                <span id="cp-status" class="cp-muted"></span>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($authenticated && $vpsError === ''): ?>
        <section class="cp-card">
            <h3>Kết quả</h3>
            <table class="cp-table">
                <thead><tr><th>Nơi chạy</th><th>Domain</th><th>Loại</th><th>Trạng thái</th><th>File</th><th>Dung lượng</th><th>Ghi chú</th></tr></thead>
                <tbody id="cp-results"></tbody>
            </table>
        </section>
    <?php endif; ?>
</main>
<?php if ($authenticated && $vpsError === ''): ?>
<script>
(() => {
    const csrf = <?= json_encode($csrf) ?>;
    const $ = (id) => document.getElementById(id);
    const KIND = {fastcgi: 'FastCGI nginx', wordpress: 'WordPress', nginx: 'Reload nginx', php: 'Reload PHP-FPM', site: 'Site', cloudflare: 'Cloudflare'};
    const STATUS = {ok: 'Đã xoá', dry: 'Chạy thử', none: 'Không có', shared: 'Dùng chung', skipped: 'Bỏ qua', missing: 'Không thấy', error: 'Lỗi', nozone: 'Không có zone'};
    let busy = false;
    let stopRequested = false;

    $('cp-vps-all').addEventListener('change', (event) => {
        document.querySelectorAll('.cp-vps-item').forEach((box) => { box.checked = event.target.checked; });
    });

    function formatKb(kb) {
        if (!kb) return '0';
        return kb >= 1024 * 1024 ? (kb / 1024 / 1024).toFixed(2) + ' GB' : kb >= 1024 ? (kb / 1024).toFixed(1) + ' MB' : kb + ' KB';
    }

    function addRow(where, domain, kind, status, files, kb, note, dry) {
        const row = document.createElement('tr');
        const cells = [where, domain, KIND[kind] || kind, null, files ? String(files) : '', kb ? formatKb(kb) : '', note];
        cells.forEach((value, index) => {
            const cell = document.createElement('td');
            if (index === 3) {
                const badge = document.createElement('span');
                const shown = dry && status === 'ok' ? 'dry' : status;
                badge.className = 'cp-badge ' + (shown === 'ok' ? 'ok' : shown === 'error' ? 'error' : shown === 'dry' ? 'dry' : '');
                badge.textContent = STATUS[shown] || shown;
                cell.append(badge);
            } else {
                cell.textContent = value || '';
            }
            row.append(cell);
        });
        $('cp-results').append(row);
    }

    async function post(action, data) {
        const body = new URLSearchParams({action, csrf_token: csrf});
        for (const [key, value] of Object.entries(data)) {
            if (Array.isArray(value)) value.forEach((v) => body.append(key + '[]', v));
            else if (value && typeof value === 'object') for (const [k, v] of Object.entries(value)) body.append(key + '[' + k + ']', v ? '1' : '0');
            else body.append(key, value);
        }
        const response = await fetch(location.pathname, {method: 'POST', body, credentials: 'same-origin'});
        const text = await response.text();
        try { return JSON.parse(text); } catch (e) { throw new Error('Phản hồi không hợp lệ (HTTP ' + response.status + ')'); }
    }

    async function run(dry) {
        if (busy) return;
        const vpsIndexes = [...document.querySelectorAll('.cp-vps-item:checked')].map((box) => box.value);
        const useCf = $('cp-cf').checked;
        const domains = $('cp-domains').value.split(/[\s,;]+/).filter(Boolean);
        const opts = {};
        document.querySelectorAll('.cp-opt').forEach((box) => { opts[box.value] = box.checked; });
        const vpsActive = vpsIndexes.length > 0 && Object.values(opts).some(Boolean);
        if (!vpsActive && !(useCf && domains.length)) {
            $('cp-status').textContent = 'Hãy chọn ít nhất một VPS, hoặc nhập domain để purge Cloudflare.';
            return;
        }
        if (!dry) {
            const scope = domains.length ? domains.length + ' domain' : 'MỌI site';
            if (!confirm('Xoá cache của ' + scope + ' trên ' + vpsIndexes.length + ' VPS' + (useCf ? ' và purge Cloudflare' : '') + '?')) return;
        }
        busy = true; stopRequested = false;
        ['cp-dry', 'cp-run'].forEach((id) => { $(id).disabled = true; });
        $('cp-stop').disabled = false;
        $('cp-results').replaceChildren();
        const allDomains = new Set(domains);
        const doneZones = new Set();
        let totalFiles = 0, totalKb = 0;

        for (const index of vpsIndexes) {
            if (stopRequested || !vpsActive) break;
            const label = document.querySelector('.cp-vps-item[value="' + index + '"]').parentElement.textContent.trim();
            $('cp-status').textContent = 'Đang xử lý VPS ' + label + '...';
            try {
                const result = await post('vps_json', {vps: index, domains, opts, dry: dry ? '1' : '0'});
                if (result.error) throw new Error(result.error);
                (result.domains || []).forEach((d) => allDomains.add(d));
                (result.rows || []).forEach((r) => addRow(label, r.domain === '-' ? '' : r.domain, r.kind, r.status, r.files, r.kb, r.note, dry));
                totalFiles += result.files || 0; totalKb += result.kb || 0;
                if (!result.complete) addRow(label, '', 'site', 'error', 0, 0, 'Script trên VPS chưa chạy hết, kiểm tra lại kết quả.', dry);
            } catch (e) {
                addRow(label, '', 'site', 'error', 0, 0, e.message, dry);
            }
        }

        if (useCf && !stopRequested) {
            let n = 0;
            for (const domain of allDomains) {
                if (stopRequested) break;
                n++;
                $('cp-status').textContent = 'Cloudflare ' + n + '/' + allDomains.size + ': ' + domain;
                try {
                    const result = await post('cf_json', {domain, dry: dry ? '1' : '0'});
                    if (result.error) throw new Error(result.error);
                    if (result.zone && doneZones.has(result.zone)) {
                        addRow('Cloudflare', domain, 'cloudflare', 'shared', 0, 0, 'Zone ' + result.zone + ' đã xử lý ở domain trước', dry);
                    } else {
                        if (result.zone && result.status !== 'error') doneZones.add(result.zone);
                        addRow('Cloudflare', domain, 'cloudflare', result.status === 'dry' ? 'ok' : result.status, 0, 0, result.note, result.status === 'dry' || dry);
                    }
                } catch (e) {
                    addRow('Cloudflare', domain, 'cloudflare', 'error', 0, 0, e.message, dry);
                }
            }
        }

        $('cp-status').textContent = (stopRequested ? 'Đã dừng. ' : 'Xong. ') + (dry ? 'Sẽ xoá ' : 'Đã xoá ') + totalFiles + ' file cache (' + formatKb(totalKb) + ') trên VPS.';
        busy = false;
        ['cp-dry', 'cp-run'].forEach((id) => { $(id).disabled = false; });
        $('cp-stop').disabled = true;
    }

    $('cp-dry').addEventListener('click', () => run(true));
    $('cp-run').addEventListener('click', () => run(false));
    $('cp-stop').addEventListener('click', () => { stopRequested = true; $('cp-status').textContent = 'Đang dừng sau bước hiện tại...'; });
})();
</script>
<?php endif; ?>
</body>
</html>
