<?php

declare(strict_types=1);

require_once __DIR__ . '/SshAuthPause.php';
require_once __DIR__ . '/SiteCreator.php';
require_once __DIR__ . '/SiteCloneCloudflare.php';
require_once __DIR__ . '/includes/tool_env.php';

use phpseclib3\Net\SSH2;

$sshLibraryAvailable = is_file(__DIR__ . '/vendor/autoload.php');
if ($sshLibraryAvailable) {
    require_once __DIR__ . '/vendor/autoload.php';
}

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off';
$remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$isLoopback = $remoteAddress === '::1'
    || filter_var($remoteAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && strpos($remoteAddress, '127.') === 0;

session_set_cookie_params(['httponly' => true, 'secure' => $isHttps, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['wn_csrf'])) {
    $_SESSION['wn_csrf'] = bin2hex(random_bytes(32));
}
$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
$authenticated = !empty($_SESSION['wn_authenticated'])
    && (int) ($_SESSION['wn_authenticated_at'] ?? 0) > time() - 7200
    && $passwordConfigured && $secureConnection;
if (!$authenticated) {
    unset($_SESSION['wn_authenticated'], $_SESSION['wn_authenticated_at']);
}

function wnEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/** @return array<int,array<string,mixed>> */
function wnVpsList(): array
{
    $contents = is_file(__DIR__ . '/vps.json') ? (string) file_get_contents(__DIR__ . '/vps.json') : '';
    $profiles = json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', $contents), true);
    if (!is_array($profiles)) {
        throw new RuntimeException('Không đọc được vps.json.');
    }

    // Một IP có thể được ghi nhiều lần; chỉ cần kiểm tra một lần.
    $seen = [];

    return array_filter($profiles, static function ($vps) use (&$seen): bool {
        $ip = is_array($vps) ? trim((string) ($vps['ip'] ?? '')) : '';
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || isset($seen[$ip])) {
            return false;
        }
        return $seen[$ip] = true;
    });
}

function wnConnect(array $vps, int $timeout): SSH2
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
    if (!SshAuthPause::login($ssh, $username, $credential, 'site_create')) {
        throw new RuntimeException(SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function wnRun(array $vps, string $script, int $timeout = 90): array
{
    $ssh = wnConnect($vps, $timeout);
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

function wnCloudflare(): SiteCloneCloudflare
{
    $token = is_file(__DIR__ . '/token.txt') ? trim((string) file_get_contents(__DIR__ . '/token.txt')) : '';

    return new SiteCloneCloudflare(SiteCloneCloudflare::httpTransport($token !== '' ? $token : toolEnv('CLOUDFLARE_API_TOKEN')));
}

/** @return array{status:int,location:string,body:string} */
function wnFetch(string $url, array $resolve = []): array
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
function wnResolve(string $domain): array
{
    $data = json_decode(wnFetch('https://dns.google/resolve?type=A&name=' . rawurlencode($domain))['body'], true);
    foreach ((array) ($data['Answer'] ?? []) as $answer) {
        if (filter_var($answer['data'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return [$domain . ':443:' . $answer['data']];
        }
    }

    return [];
}

/** VPS trong danh sách theo số thứ tự. */
function wnVps(array $list, string $id): array
{
    if (!ctype_digit($id) || !isset($list[(int) $id])) {
        throw new RuntimeException('VPS không hợp lệ.');
    }

    return $list[(int) $id];
}

/**
 * Tên miền đã sẵn sàng trên Cloudflare chưa. $ip rỗng thì chỉ trả về DNS hiện tại, chưa so với VPS.
 * @return array{active:bool,message:string,dns:string}
 */
function wnReady(SiteCloneCloudflare $cloudflare, string $domain, string $ip = ''): array
{
    $state = $cloudflare->activation($domain) + ['dns' => ''];
    if (!$state['active']) {
        return $state;
    }
    SiteCloneCloudflare::assertSslMode($cloudflare->sslMode($domain), $domain);
    $state['dns'] = implode(', ', array_map(static function (array $record): string {
        return $record['type'] . ' ' . $record['content'];
    }, $cloudflare->addressRecords($domain)));
    if ($ip !== '' && $state['dns'] !== '' && $state['dns'] !== 'A ' . $ip) {
        throw new RuntimeException($domain . ' đã có DNS khác: ' . $state['dns'] . '. Công cụ không ghi đè.');
    }

    return $state;
}

$error = $message = '';
$vpsList = [];
try {
    $vpsList = wnVpsList();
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
    if (!hash_equals((string) $_SESSION['wn_csrf'], (string) ($_POST['csrf_token'] ?? '')) || !$authenticated) {
        $respond(['error' => 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang.']);
    }
    session_write_close();
    set_time_limit(240);
    try {
        if ($action === 'vps_json') {
            $domains = preg_split('/\s+/', (string) ($_POST['domains'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            $info = wnRun(wnVps($vpsList, (string) ($_POST['vps_id'] ?? '')), SiteCreator::buildInspectScript($domains), 40);
            $respond($info + ['blockers' => SiteCreator::blockers($info)]);
        }
        $domain = SiteCreator::parseDomain((string) ($_POST['domain'] ?? ''));
        if ($action === 'active_json') {
            $respond(wnReady(wnCloudflare(), $domain) + ['domain' => $domain]);
        }
        if ($action === 'check_json') {
            $resolve = wnResolve($domain);
            if ($resolve === []) {
                $respond(['ok' => false, 'message' => 'DNS chưa có hiệu lực']);
            }
            $page = wnFetch('https://' . $domain . '/', $resolve);
            $respond($page['status'] === 0 ? ['ok' => false, 'message' => 'Chưa kết nối HTTPS được, có thể Cloudflare đang cấp chứng chỉ']
                : SiteCreator::judgePage($page['status'], $page['body'], $domain));
        }
        $vps = wnVps($vpsList, (string) ($_POST['vps_id'] ?? ''));
        $ip = trim((string) $vps['ip']);
        switch ($action) {
            case 'create_json':
                // Kiểm tra lại ở máy chủ, không dựa vào trình duyệt.
                $password = (string) ($_POST['new_password'] ?? '');
                SiteCloner301::checkPassword($password);
                $state = wnReady(wnCloudflare(), $domain, $ip);
                if (!$state['active']) {
                    throw new RuntimeException($state['message']);
                }
                $info = wnRun($vps, SiteCreator::buildInspectScript([$domain]), 40);
                $blockers = SiteCreator::blockers($info);
                if ($blockers !== [] && $info['installed'][$domain]['resume'] === '') {
                    throw new RuntimeException('VPS ' . $ip . ' không đặt được site mới: ' . implode(', ', $blockers) . '.');
                }
                $respond(wnRun($vps, SiteCreator::buildCreateScript($domain, $password), 180));
                // no break
            case 'ssl_json':
                $prepared = wnRun($vps, SiteCreator::buildCsrScript($domain));
                if (!empty($prepared['ready'])) {
                    $respond(['message' => 'SSL và Force HTTPS đã có sẵn trên aaPanel, hết hạn ' . $prepared['expires']]);
                }
                $certificate = wnCloudflare()->issueOriginCertificate($domain, (string) $prepared['csr']);
                $result = wnRun($vps, SiteCreator::buildSslScript($domain, $certificate));
                if (empty($result['force_https']) || (int) $result['local_status'] !== 200) {
                    throw new RuntimeException('Đã lưu SSL nhưng kiểm tra chưa đạt: Force HTTPS ' . (empty($result['force_https']) ? 'tắt' : 'bật') . ', trang trả HTTP ' . $result['local_status'] . '.');
                }
                $respond(['message' => 'Đã lưu SSL (hết hạn ' . $result['expires'] . ') và bật Force HTTPS']);
                // no break
            case 'dns_json':
                $respond(['message' => wnCloudflare()->ensureDns($domain, $ip)]);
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
    } elseif (!hash_equals((string) $_SESSION['wn_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        if ((int) ($_SESSION['wn_lockout_until'] ?? 0) > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ít phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $_SESSION['wn_failed_attempts'] = (int) ($_SESSION['wn_failed_attempts'] ?? 0) + 1;
            $error = 'Mật khẩu không đúng.';
            if ($_SESSION['wn_failed_attempts'] >= 5) {
                $_SESSION['wn_lockout_until'] = time() + 900;
                unset($_SESSION['wn_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['wn_authenticated'] = $authenticated = true;
            $_SESSION['wn_authenticated_at'] = time();
            $_SESSION['wn_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['wn_failed_attempts'], $_SESSION['wn_lockout_until']);
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['wn_authenticated'], $_SESSION['wn_authenticated_at']);
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    }
}

$csrf = (string) $_SESSION['wn_csrf'];
$currentPage = 'site_create';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tạo website WordPress mới</title>
    <style>
        .wn-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .wn-card { max-width: 1200px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .wn-page h1, .wn-page h2, .wn-page p, .wn-page label, .wn-page li, .wn-page td, .wn-page th { color: #fff; }
        .wn-page textarea, .wn-page input[type=password], .wn-page select { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .wn-page textarea { width: 100%; font-family: Consolas, monospace; }
        .wn-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .wn-page button.warn { background: #5a3a12; border-color: #c9953a; }
        .wn-page button:disabled { opacity: .5; cursor: default; }
        .wn-page table { width: 100%; margin-top: 12px; border-collapse: collapse; font-size: 14px; }
        .wn-page th, .wn-page td { padding: 6px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; overflow-wrap: anywhere; background: transparent; }
        .wn-page code { color: #cfe9d5; }
        .wn-page .wn-muted { color: #9fb3a5; font-size: 13px; }
        .wn-page .wn-ok { color: #a4ffb2; }
        .wn-page .wn-error { color: #ff9a9a; white-space: pre-wrap; }
        .wn-page .wn-run { color: #ffd97a; }
        .wn-page pre { max-height: 260px; overflow: auto; padding: 10px; color: #cfe9d5; background: #0b0f0b; border-radius: 6px; white-space: pre-wrap; }
        @media (max-width: 768px) { .wn-page { margin-left: 0; padding: 16px; } }
        #wn-sites td { white-space: pre-line; }
    </style>
</head>
<body>
<main class="wn-page">
    <section class="wn-card">
        <h1>Tạo website WordPress mới</h1>
        <p>Cài WordPress trắng cho một hoặc nhiều tên miền trên VPS trống nhiều nhất, lưu SSL và tạo DNS. Tài khoản quản trị tự tạo, bắt đầu bằng <code>admin_</code>.</p>
        <?php if ($message !== ''): ?><p class="wn-ok"><?= wnEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="wn-error"><?= wnEscape($error) ?></p><?php endif; ?>
        <?php if (!$passwordConfigured): ?>
            <p class="wn-error">Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="wn-error">Hãy truy cập bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="wn-error">Chưa cài thư viện SSH (vendor/autoload.php).</p>
        <?php elseif (!$authenticated): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= wnEscape($csrf) ?>">
                <label for="wn-password">Mật khẩu công cụ</label>
                <input id="wn-password" type="password" name="password" required autocomplete="current-password">
                <button type="submit" name="action" value="login">Đăng nhập</button>
            </form>
        <?php else: ?>
            <form id="wn-form">
                <p><label for="wn-domains">Tên miền, mỗi dòng một website</label><br>
                    <textarea id="wn-domains" required spellcheck="false" autocomplete="off" rows="8" placeholder="site-moi-1.com&#10;site-moi-2.com"></textarea></p>
                <p><label for="wn-new-password">Mật khẩu quản trị WordPress, dùng chung cho mọi website trong danh sách</label><br>
                    <input id="wn-new-password" type="password" required autocomplete="new-password" minlength="8" maxlength="72" size="36" pattern="[!#-&amp;\(-\[\]-~]{8,72}"
                        title="8 đến 72 ký tự, không dấu tiếng Việt, không có khoảng trắng, dấu nháy hoặc dấu \">
                    <label><input type="checkbox" id="wn-show-password"> Hiện</label></p>
                <button type="submit" id="wn-plan">Kiểm tra</button>
                <span class="wn-muted">Bước này chỉ đọc: kiểm tra Cloudflare và tìm VPS trống nhất.</span>
            </form>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= wnEscape($csrf) ?>">
                <button type="submit" name="action" value="logout">Đăng xuất</button>
            </form>
            <p id="wn-message" role="status"></p>
        <?php endif; ?>
    </section>
    <?php if ($authenticated): ?>
    <section class="wn-card" id="wn-result" hidden>
        <h2>Kế hoạch</h2>
        <p id="wn-summary"></p>
        <button type="button" id="wn-start" disabled>Tạo website</button>
        <div id="wn-account" hidden>
            <h2>Tài khoản</h2>
            <pre id="wn-account-text"></pre>
            <button type="button" id="wn-copy">Sao chép</button>
        </div>
        <table><thead><tr><th>Tên miền</th><th>VPS</th><th>Kết quả</th></tr></thead><tbody id="wn-sites"></tbody></table>
        <details id="wn-vps-box"><summary>Các VPS đã kiểm tra</summary>
            <table><thead><tr><th>VPS</th><th>Ổ đĩa trống</th><th>RAM trống</th><th>Tải / CPU</th><th>Số site</th><th>Ghi chú</th></tr></thead><tbody id="wn-vps-rows"></tbody></table>
        </details>
    </section>
    <?php endif; ?>
</main>
<?php if ($authenticated): ?>
<script>
(() => {
    const csrf = <?= json_encode($csrf) ?>;
    const servers = <?= json_encode(array_map(static function ($index, array $vps): array { return ['id' => (string) $index, 'ip' => trim((string) $vps['ip'])]; }, array_keys($vpsList), $vpsList)) ?>;
    const maxSites = <?= SiteCreator::MAX_SITES ?>;
    const $ = (id) => document.getElementById(id);
    let sites = [], running = false;
    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
    const gb = (mb) => (mb / 1024).toFixed(1) + ' GB';

    async function call(action, site, extra = {}) {
        const response = await fetch(location.pathname, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action, csrf_token: csrf, domain: site ? site.domain : '', vps_id: site && site.vps ? site.vps.id : '', ...extra }) });
        let data;
        try { data = await response.json(); } catch (e) { throw new Error('Máy chủ trả về dữ liệu không hợp lệ (HTTP ' + response.status + ').'); }
        if (data.error) throw new Error(data.error);
        return data;
    }
    /** Chạy cho nhiều phần tử, mỗi lúc tối đa `limit` việc. */
    async function each(items, limit, work) {
        let next = 0;
        await Promise.all(Array.from({ length: Math.min(limit, items.length) }, async () => { while (next < items.length) await work(items[next++]); }));
    }
    function row(body, cells) {
        const tr = body.insertRow();
        cells.forEach((text) => { tr.insertCell().textContent = text; });
        return tr;
    }
    function show(site, text, kind) {
        site.row.cells[0].textContent = site.domain;
        site.row.cells[1].textContent = site.vps ? site.vps.ip : '';
        site.row.cells[2].textContent = text;
        site.row.cells[2].className = kind ? 'wn-' + kind : '';
    }
    function message(text, kind) { $('wn-message').textContent = text; $('wn-message').className = 'wn-' + kind; }
    function busy(state) {
        running = state;
        $('wn-plan').disabled = $('wn-start').disabled = state;
        $('wn-domains').readOnly = $('wn-new-password').readOnly = state;
    }
    const waiting = () => sites.filter((site) => site.ready && !site.done);
    window.addEventListener('beforeunload', (event) => { if (running) event.preventDefault(); });
    $('wn-domains').addEventListener('input', () => { $('wn-result').hidden = true; });
    $('wn-show-password').addEventListener('change', (event) => { $('wn-new-password').type = event.target.checked ? 'text' : 'password'; });

    async function findServers(wanted) {
        const found = [], domains = wanted.map((site) => site.domain).join('\n');
        await each(servers, 6, async (server) => {
            try { found.push({ ...server, ...await call('vps_json', null, { vps_id: server.id, domains }) }); }
            catch (error) { found.push({ ...server, failed: error.message }); }
            message(`Đang kiểm tra ${found.length}/${servers.length} VPS...`, 'run');
        });
        found.sort((a, b) => (b.free_mb || 0) - (a.free_mb || 0));
        const usable = found.filter((server) => !server.failed), best = usable.find((server) => !server.blockers.length);
        found.forEach((server) => {
            const note = server.failed ? 'Không kiểm tra được: ' + server.failed : server === best ? 'Trống nhiều nhất, được chọn' : server.blockers.join(', ');
            const tr = row($('wn-vps-rows'), server.failed ? [server.ip, '', '', '', '', note] : [server.ip, gb(server.free_mb), gb(server.ram_mb), `${server.load} / ${server.cpus}`, server.sites, note]);
            tr.lastElementChild.className = server === best ? 'wn-ok' : note ? 'wn-error' : '';
        });
        wanted.forEach((site) => {
            const here = (server) => server.installed[site.domain];
            const taken = usable.filter((server) => here(server).exists.length && !here(server).resume);
            const old = usable.find((server) => here(server).resume);
            if (taken.length) return show(site, `Bỏ qua: đã có trên VPS ${taken.map((server) => `${server.ip} (${here(server).exists.join(', ')})`).join('; ')}`, 'error');
            if (!old && !best) return show(site, 'Bỏ qua: không có VPS nào đủ điều kiện, xem bảng bên dưới', 'error');
            site.vps = old || best;
            if (site.dns && site.dns !== 'A ' + site.vps.ip) return show(site, `Bỏ qua: đã có DNS khác (${site.dns}). Xóa bản ghi đó trên Cloudflare nếu không còn dùng.`, 'error');
            site.resume = old ? here(old).resume : '';
            site.ready = true;
            show(site, old ? `Đã tạo ở lượt trước (${site.resume}), sẽ làm tiếp` : 'Sẵn sàng', 'ok');
        });
        return found.length - usable.length;
    }
    $('wn-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const lines = [...new Set($('wn-domains').value.split('\n').map((line) => line.trim().toLowerCase()).filter(Boolean))];
        if (!lines.length) return message('Hãy nhập ít nhất một tên miền.', 'error');
        if (lines.length > maxSites) return message(`Mỗi lượt tối đa ${maxSites} tên miền, đang có ${lines.length}.`, 'error');
        $('wn-sites').textContent = $('wn-vps-rows').textContent = $('wn-summary').textContent = $('wn-account-text').textContent = '';
        $('wn-account').hidden = true; $('wn-result').hidden = false;
        sites = lines.map((domain) => ({ domain, row: row($('wn-sites'), [domain, '', 'Đang kiểm tra Cloudflare...']) }));
        busy(true);
        message('Đang kiểm tra Cloudflare...', 'run');
        try {
            const seen = new Set();
            await each(sites, 4, async (site) => {
                try {
                    const state = await call('active_json', site);
                    if (!state.active) return show(site, 'Bỏ qua: ' + state.message, 'error');
                    site.domain = state.domain; site.dns = state.dns;
                    if (seen.has(site.domain)) return show(site, 'Bỏ qua: tên miền bị trùng', 'error');
                    seen.add(site.domain);
                    site.active = true;
                    show(site, 'Đã active trên Cloudflare, đang tìm VPS...', 'run');
                } catch (error) { show(site, 'Bỏ qua: ' + error.message, 'error'); }
            });
            const wanted = sites.filter((site) => site.active);
            const missed = wanted.length ? await findServers(wanted) : 0;
            const count = waiting().length;
            $('wn-summary').textContent = `Sẵn sàng ${count}/${sites.length} website.` + (missed ? ` ${missed} VPS không kiểm tra được, xem bảng bên dưới.` : '');
            message(count < sites.length ? 'Các tên miền bị bỏ qua: sửa theo hướng dẫn rồi bấm Kiểm tra lại.' : '', count < sites.length ? 'error' : 'ok');
        } catch (error) { message(error.message, 'error'); }
        busy(false);
        $('wn-start').disabled = !waiting().length;
    });
    function showAccounts() {
        $('wn-account-text').textContent = sites.filter((site) => site.user)
            .map((site) => `Domain: https://${site.domain}\nĐăng nhập: https://${site.domain}/wp-login.php\nTài khoản: ${site.user}\nMật khẩu: ${site.password}`).join('\n\n');
        $('wn-account').hidden = false;
    }
    /** Tạo website, SSL, DNS. Phần đã xong ở lần bấm trước không chạy lại. */
    async function build(site, password) {
        if (!site.user) {
            show(site, 'Đang tạo site, database, cài WordPress...', 'run');
            const made = await call('create_json', site, { new_password: password });
            site.user = made.user; site.password = password;
            showAccounts();
        }
        show(site, 'Đang lưu SSL, bật Force HTTPS...', 'run');
        await call('ssl_json', site);
        show(site, 'Đang tạo DNS...', 'run');
        await call('dns_json', site);
        site.built = true;
    }
    async function check(site) {
        // Tên miền vừa active có thể phải chờ Cloudflare cấp chứng chỉ vài phút.
        for (let attempt = 1; ; attempt++) {
            const state = await call('check_json', site);
            if (state.ok) break;
            if (attempt === 30) throw new Error(state.message + '. Website đã tạo xong; hãy chờ thêm khoảng 15 phút rồi mở thử.');
            show(site, `Đã tạo xong, đang chờ mở được từ Internet (${attempt}/30): ${state.message}`, 'run');
            await wait(10000);
        }
        site.done = true;
        show(site, 'Hoàn tất: WordPress, SSL, Force HTTPS, DNS, mở được từ Internet', 'ok');
    }
    $('wn-start').addEventListener('click', async () => {
        if (!$('wn-form').reportValidity()) return;
        const password = $('wn-new-password').value, todo = waiting(), resumed = todo.filter((site) => site.resume && !site.user);
        if (!confirm(`Tạo ${todo.length} website, dùng chung mật khẩu đã nhập?\n\n${todo.map((site) => `${site.domain} → ${site.vps.ip}`).join('\n')}\n\nCông cụ sẽ tạo site, database, cài WordPress, lưu SSL và tạo DNS.`
            + (resumed.length ? `\n\nĐã tạo ở lượt trước, chỉ đặt lại mật khẩu: ${resumed.map((site) => site.domain).join(', ')}.` : ''))) return;
        busy(true);
        const checks = [];
        let index = 0;
        // Tạo lần lượt để không làm quá tải VPS; việc chờ Internet chạy song song.
        for (const site of todo) {
            message(`Đang tạo ${++index}/${todo.length}: ${site.domain}`, 'run');
            try {
                if (!site.built) await build(site, password);
                show(site, 'Đã tạo xong, đang thử từ Internet...', 'run');
                checks.push(check(site).catch((error) => show(site, error.message, 'error')));
            } catch (error) { show(site, error.message, 'error'); }
        }
        message('Đã tạo xong, đang thử các website từ Internet...', 'run');
        await Promise.all(checks);
        const left = waiting().length;
        message(left ? `Xong ${todo.length - left}/${todo.length} website. Sửa lỗi rồi bấm Tạo website lần nữa, phần đã xong sẽ được bỏ qua.` : `Hoàn tất ${todo.length} website.`, left ? 'error' : 'ok');
        busy(false);
        $('wn-start').disabled = !left;
    });
    $('wn-copy').addEventListener('click', async () => {
        const text = $('wn-account-text');
        // Trang mở bằng HTTP không có clipboard: chọn sẵn chữ để bấm Ctrl+C.
        try { await navigator.clipboard.writeText(text.textContent); $('wn-copy').textContent = 'Đã sao chép'; }
        catch (error) { getSelection().selectAllChildren(text); $('wn-copy').textContent = document.execCommand('copy') ? 'Đã sao chép' : 'Bấm Ctrl+C'; }
        setTimeout(() => { $('wn-copy').textContent = 'Sao chép'; }, 2000);
    });
})();
</script>
<?php endif; ?>
</body>
</html>
