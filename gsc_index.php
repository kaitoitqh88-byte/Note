<?php

declare(strict_types=1);

require_once __DIR__ . '/GscIndexer.php';
require_once __DIR__ . '/SiteCloneCloudflare.php';
require_once __DIR__ . '/includes/tool_env.php';

function gscEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function gscCloudflare(): SiteCloneCloudflare
{
    $token = is_file(__DIR__ . '/token.txt') ? trim((string) file_get_contents(__DIR__ . '/token.txt')) : '';

    return new SiteCloneCloudflare(SiteCloneCloudflare::httpTransport($token !== '' ? $token : toolEnv('CLOUDFLARE_API_TOKEN')));
}

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

// Google chuyển về đây từ site khác nên trình duyệt không gửi cookie phiên SameSite=Strict.
// Tự tải lại một lần từ chính trang này (trước session_start, kẻo tạo phiên mới đè phiên đang có) thì cookie mới được gửi.
$isOauthReturn = is_string($_GET['state'] ?? null) && (is_string($_GET['code'] ?? null) || is_string($_GET['error'] ?? null));
if ($isOauthReturn && !isset($_GET['resume'])) {
    $query = ['state' => $_GET['state'], 'resume' => '1'];
    foreach (['code', 'error'] as $name) {
        if (is_string($_GET[$name] ?? null)) {
            $query[$name] = $_GET[$name];
        }
    }
    echo '<!DOCTYPE html><meta charset="UTF-8"><title>Đang kết nối...</title><meta http-equiv="refresh" content="0;url=?'
        . gscEscape(http_build_query($query)) . '"><p>Đang hoàn tất kết nối Google...</p>';
    exit;
}

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off';
$remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$isLoopback = $remoteAddress === '::1'
    || $remoteAddress !== '' && filter_var($remoteAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        && strpos($remoteAddress, '127.') === 0;

session_set_cookie_params(['httponly' => true, 'secure' => $isHttps, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['gsc_csrf'])) {
    $_SESSION['gsc_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
$authenticated = !empty($_SESSION['gsc_authenticated'])
    && (int) ($_SESSION['gsc_authenticated_at'] ?? 0) > time() - 14400
    && $passwordConfigured && $secureConnection;
if (!$authenticated) {
    unset($_SESSION['gsc_authenticated'], $_SESSION['gsc_authenticated_at']);
}

$self = (string) ($_SERVER['SCRIPT_NAME'] ?? '/gsc_index.php');
$httpHost = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
// Google không nhận địa chỉ nội bộ như http://cf-tool.dev1 làm redirect URI. Khi đó dùng địa chỉ localhost đã đăng ký
// và người dùng dán lại địa chỉ Google trả về (không cần có máy chủ nào chạy ở localhost:8081).
$pasteBack = !GscIndexer::isRedirectHostAllowed($httpHost, $isHttps);
$redirectUri = $pasteBack ? GscIndexer::LOCAL_REDIRECT_URI : ($isHttps ? 'https://' : 'http://') . $httpHost . $self;
$gsc = null;
$setupError = '';
try {
    $gsc = new GscIndexer(GscIndexer::loadClient(__DIR__ . '/credentials.json'), GscIndexer::storageDir());
} catch (Throwable $exception) {
    $setupError = $exception->getMessage();
}

$action = (string) ($_POST['action'] ?? '');
$csrfValid = hash_equals((string) $_SESSION['gsc_csrf'], (string) ($_POST['csrf_token'] ?? ''));
$message = (string) ($_SESSION['gsc_message'] ?? '');
$error = (string) ($_SESSION['gsc_error'] ?? '');
unset($_SESSION['gsc_message'], $_SESSION['gsc_error']);

$redirectSelf = static function (string $message, string $error = '') use ($self): void {
    $_SESSION['gsc_message'] = $message;
    $_SESSION['gsc_error'] = $error;
    header('Location: ' . $self, true, 303);
    exit;
};

/** Hoàn tất kết nối từ các tham số Google trả về (qua chuyển hướng, hoặc từ địa chỉ người dùng dán lại). */
$finishOauth = static function (array $query) use ($authenticated, $gsc, $redirectUri, $redirectSelf): void {
    if (!$authenticated || $gsc === null) {
        $redirectSelf('', 'Phiên đăng nhập đã hết hạn. Hãy đăng nhập rồi kết nối lại.');
    }
    $expected = (string) ($_SESSION['gsc_oauth_state'] ?? '');
    $state = $query['state'] ?? null;
    if ($expected === '' || !is_string($state) || !hash_equals($expected, $state)) {
        $redirectSelf('', 'Yêu cầu kết nối không khớp với phiên này. Hãy bấm kết nối lại.');
    }
    unset($_SESSION['gsc_oauth_state']);
    if (!is_string($query['code'] ?? null)) {
        $redirectSelf('', 'Google không cấp quyền: ' . (is_string($query['error'] ?? null) ? $query['error'] : 'không rõ lý do'));
    }
    try {
        $gsc->connect($query['code'], $redirectUri);
    } catch (Throwable $exception) {
        $redirectSelf('', $exception->getMessage());
    }
    $redirectSelf('Đã kết nối Google Search Console.');
};

if ($isOauthReturn) {
    $finishOauth($_GET);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['send_json', 'inspect_json'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!$csrfValid) {
        $respond(['error' => 'Phiên không hợp lệ. Hãy tải lại trang.', 'fatal' => true]);
    }
    if (!$authenticated || $gsc === null) {
        $respond(['error' => $setupError ?: 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang.', 'fatal' => true]);
    }
    // Nhả khóa session trước khi chạy lâu, nếu không các trang khác dùng chung session sẽ chờ ở session_start().
    session_write_close();
    set_time_limit(300);
    try {
        $parsed = GscIndexer::parseTargets((string) ($_POST['links'] ?? ''));
        if ($parsed['targets'] === []) {
            throw new RuntimeException('Link không hợp lệ.');
        }
        if ($action === 'send_json') {
            $result = $gsc->sendLinks($parsed['targets'], 'gscCloudflare', ($_POST['retry'] ?? '') === '1');
            foreach ($parsed['invalid'] as $link) {
                $result['rows'][] = ['link' => $link, 'status' => 'error', 'note' => 'Link không hợp lệ.', 'lastCrawl' => '', 'gsc' => ''];
            }
            $respond($result);
        }
        $site = $gsc->findProperty($parsed['targets'][0]['urls']);
        $respond($site === null
            ? ['status' => 'missing', 'note' => 'Site chưa có trong tài khoản GSC này. Bấm "Gửi Google index" để thêm và gửi.']
            : ['status' => 'inspected'] + $gsc->inspect($site['siteUrl'], $site['url']));
    } catch (Throwable $exception) {
        $respond([
            'error' => $exception->getMessage(),
            'fatal' => in_array($exception->getCode(), [GscIndexer::ERR_AUTH, GscIndexer::ERR_SETUP], true),
        ]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$passwordConfigured) {
        $error = 'Công cụ chưa bật. Hãy cấu hình VPS_DNS_TOOL_PASSWORD dài ít nhất 16 ký tự trong .env.';
    } elseif (!$secureConnection) {
        $error = 'Hãy truy cập bằng HTTPS trước khi đăng nhập.';
    } elseif (!$csrfValid) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        $lockoutUntil = (int) ($_SESSION['gsc_lockout_until'] ?? 0);
        if ($lockoutUntil > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $attempts = (int) ($_SESSION['gsc_failed_attempts'] ?? 0) + 1;
            $_SESSION['gsc_failed_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['gsc_lockout_until'] = time() + 900;
                unset($_SESSION['gsc_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            } else {
                $error = 'Mật khẩu không đúng.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['gsc_authenticated'] = true;
            $_SESSION['gsc_authenticated_at'] = time();
            $_SESSION['gsc_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['gsc_failed_attempts'], $_SESSION['gsc_lockout_until']);
            $redirectSelf('Đăng nhập thành công.');
        }
    } elseif (!$authenticated) {
        $error = 'Phiên đăng nhập đã hết hạn. Hãy đăng nhập lại.';
    } elseif ($action === 'logout') {
        unset($_SESSION['gsc_authenticated'], $_SESSION['gsc_authenticated_at']);
        $_SESSION['gsc_csrf'] = bin2hex(random_bytes(32));
        $redirectSelf('Đã đăng xuất.');
    } elseif ($action === 'connect' && $gsc !== null) {
        $_SESSION['gsc_oauth_state'] = bin2hex(random_bytes(32));
        header('Location: ' . $gsc->authUrl($redirectUri, $_SESSION['gsc_oauth_state']), true, 303);
        exit;
    } elseif ($action === 'finish_connect') {
        parse_str((string) parse_url(trim((string) ($_POST['return_url'] ?? '')), PHP_URL_QUERY), $query);
        $finishOauth($query);
    } elseif ($action === 'disconnect' && $gsc !== null) {
        try {
            $gsc->disconnect();
            $redirectSelf('Đã ngắt kết nối: token trên máy này đã được xoá.');
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }
    }
}

$connected = $gsc !== null && $gsc->isConnected();
$showConnect = !$connected || isset($_GET['connect']);
$ready = $authenticated && !$showConnect;
$csrf = (string) $_SESSION['gsc_csrf'];
$currentPage = 'gsc_index';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Gửi lập chỉ mục Google (GSC)</title>
    <style>
        .gsc-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .gsc-card { max-width: 1400px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .gsc-page h1, .gsc-page h2, .gsc-page h3, .gsc-page p, .gsc-page label, .gsc-page li { color: #fff; }
        .gsc-page a { color: #8fd6a2; }
        .gsc-page input, .gsc-page textarea { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .gsc-page textarea { width: 100%; min-height: 150px; font-family: Consolas, monospace; }
        .gsc-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .gsc-page button.plain { background: #2f3d33; border-color: #688070; }
        .gsc-page button:disabled { opacity: .5; cursor: default; }
        .gsc-page code { color: #cfe9d5; overflow-wrap: anywhere; }
        .gsc-page .gsc-muted { color: #9fb3a5; font-size: 13px; }
        .gsc-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .gsc-page .gsc-message { color: #a4ffb2; }
        .gsc-page .gsc-error { color: #ff9a9a; white-space: pre-wrap; }
        .gsc-row { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 18px; margin: 8px 0; }
        .gsc-row form { margin: 0; }
        .gsc-table { width: 100%; color: #fff; margin-top: 12px; border-collapse: collapse; font-size: 13px; }
        .gsc-table td { white-space: pre-line; }
        .gsc-table th, .gsc-table td { padding: 6px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; overflow-wrap: anywhere; }
        .gsc-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; background: #2f3d33; white-space: nowrap; }
        .gsc-badge.ok { background: #255a37; }
        .gsc-badge.error { background: #6b1f1f; }
        .gsc-badge.warn { background: #6b4b12; }
        @media (max-width: 768px) { .gsc-page { margin-left: 0; padding: 16px; } .gsc-table { display: block; overflow-x: auto; } }
    </style>
</head>
<body>
<main class="gsc-page">
    <section class="gsc-card">
        <div class="gsc-row" style="justify-content: space-between">
            <h1 style="margin: 0">Gửi lập chỉ mục Google (Search Console)</h1>
            <?php if ($authenticated): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= gscEscape($csrf) ?>">
                    <?php if ($connected): ?>
                        <a href="?connect=1">Kết nối lại</a>
                        <button type="submit" name="action" value="disconnect" class="plain">Ngắt kết nối Google</button>
                    <?php endif; ?>
                    <button type="submit" name="action" value="logout" class="plain">Đăng xuất</button>
                </form>
            <?php endif; ?>
        </div>
        <p>Nhập link, bấm <b>Gửi Google index</b>. Công cụ chỉ làm với những link bạn nhập.</p>
        <div class="gsc-note">Google không cho công cụ bên ngoài bấm thay nút <b>Yêu cầu lập chỉ mục</b>, nên link được gửi qua sitemap của site;
            Google tự quyết định khi nào index. Link cần gấp: bấm <b>Mở trong GSC</b> ở bảng kết quả rồi bấm <b>Yêu cầu lập chỉ mục</b>.</div>

        <?php if ($message !== ''): ?><p class="gsc-message"><?= gscEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="gsc-error"><?= gscEscape($error) ?></p><?php endif; ?>

        <?php if (!$passwordConfigured): ?>
            <p class="gsc-error">Công cụ chưa bật. Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="gsc-error">Hãy truy cập bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= gscEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php elseif ($showConnect): ?>
            <?php if ($setupError !== ''): ?><p class="gsc-error"><?= gscEscape($setupError) ?></p><?php endif; ?>
            <h2>Kết nối tài khoản Google (làm một lần)</h2>
            <ol>
                <li>Vào <a href="https://console.cloud.google.com/apis/library/searchconsole.googleapis.com" target="_blank" rel="noopener">Google Cloud Console</a>,
                    chọn đúng project của file <code>credentials.json</code> và bật <b>Google Search Console API</b>. Làm tương tự với
                    <a href="https://console.cloud.google.com/apis/library/siteverification.googleapis.com" target="_blank" rel="noopener">Site Verification API</a>.</li>
                <li>Mở <a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">Credentials</a>, chọn OAuth client đang dùng,
                    thêm địa chỉ này vào <b>Authorized redirect URIs</b>:<br><code><?= gscEscape($redirectUri) ?></code></li>
                <li>Bấm nút dưới đây và đăng nhập bằng tài khoản Google đang quản lý các website trong GSC, tích đủ các ô quyền.</li>
            </ol>
            <?php if ($setupError === ''): ?>
                <form method="post"<?= $pasteBack ? ' target="_blank"' : '' ?>>
                    <input type="hidden" name="csrf_token" value="<?= gscEscape($csrf) ?>">
                    <input type="hidden" name="action" value="connect">
                    <button type="submit">Kết nối Google Search Console</button>
                </form>
                <?php if ($pasteBack): ?>
                    <div class="gsc-note">Google mở ở tab mới. Cho phép xong, tab đó chuyển sang địa chỉ <code><?= gscEscape($redirectUri) ?>?...</code>
                        và <b>báo không mở được trang. Đó là bình thường.</b> Hãy chép toàn bộ địa chỉ trên thanh địa chỉ của tab đó và dán vào đây ngay (mã chỉ dùng được trong ít phút).</div>
                    <form method="post" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?= gscEscape($csrf) ?>">
                        <input type="hidden" name="action" value="finish_connect">
                        <label for="return-url">Địa chỉ Google trả về</label><br>
                        <input id="return-url" name="return_url" type="text" style="width: 100%" placeholder="<?= gscEscape($redirectUri) ?>?state=...&amp;code=..." required>
                        <button type="submit">Hoàn tất kết nối</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        <?php else: ?>
            <label for="gsc-targets">Link cần index, mỗi dòng một link</label>
            <textarea id="gsc-targets" placeholder="https://example.com/bai-viet-moi/&#10;https://example.com/" spellcheck="false"></textarea>

            <div class="gsc-row">
                <button type="button" id="gsc-send">Gửi Google index</button>
                <button type="button" id="gsc-inspect" class="plain">Kiểm tra đã index chưa</button>
                <button type="button" id="gsc-stop" class="plain" disabled>Dừng</button>
            </div>
            <p class="gsc-muted">Site chưa có trong GSC sẽ được tự xác minh: thêm một bản ghi TXT của Google vào DNS Cloudflare của đúng domain đó.
                Hãy giữ bản ghi này, xoá đi có thể mất xác minh.</p>
            <p id="gsc-status" class="gsc-muted" role="status"></p>
        <?php endif; ?>
    </section>

    <?php if ($ready): ?>
        <section class="gsc-card">
            <h2 style="margin-top: 0">Kết quả</h2>
            <table class="gsc-table">
                <thead><tr><th style="min-width: 130px">Link</th><th>Trạng thái</th><th style="min-width: 80px">Google thu thập</th><th style="min-width: 210px">Chi tiết</th><th style="min-width: 90px">GSC</th></tr></thead>
                <tbody id="gsc-results"></tbody>
            </table>
        </section>
    <?php endif; ?>
</main>
<?php if ($ready): ?>
<script>
(() => {
    const csrf = <?= json_encode($csrf) ?>;
    const MAX = <?= GscIndexer::MAX_TARGETS ?>;
    const $ = (id) => document.getElementById(id);
    const BATCH = <?= GscIndexer::BATCH ?>;
    const BUTTONS = ['gsc-send', 'gsc-inspect'];
    let busy = false;
    let stopRequested = false;

    async function post(action, data) {
        const body = new URLSearchParams({action, csrf_token: csrf, ...data});
        const response = await fetch(location.pathname, {method: 'POST', body, credentials: 'same-origin'});
        const text = await response.text();
        let json;
        try { json = JSON.parse(text); } catch (e) { throw new Error('Phản hồi không hợp lệ (HTTP ' + response.status + ')'); }
        if (json.error) throw Object.assign(new Error(json.error), {fatal: Boolean(json.fatal)});
        return json;
    }

    function readTargets() {
        return [...new Set($('gsc-targets').value.split(/[\s,;]+/).filter(Boolean))];
    }

    function addRow(name, badge, kind, crawled, detail, link) {
        const row = document.createElement('tr');
        const mark = document.createElement('span');
        mark.className = 'gsc-badge ' + kind;
        mark.textContent = badge;
        const date = crawled ? new Date(crawled) : null;
        [name, mark, date && !isNaN(date) ? date.toLocaleDateString('vi-VN') : '', detail || '', null].forEach((value) => {
            const cell = document.createElement('td');
            if (value) cell.append(value);
            row.append(cell);
        });
        if (link) {
            const a = document.createElement('a');
            a.href = link; a.target = '_blank'; a.rel = 'noopener'; a.textContent = 'Mở trong GSC';
            row.lastChild.append(a);
        }
        $('gsc-results').append(row);
        return row;
    }

    // Mỗi link một dòng; cập nhật lại đúng dòng đó khi có kết quả mới.
    let results = new Map();
    function setResult(link, badge, kind, crawled, detail, gsc) {
        const row = addRow(link, badge, kind, crawled, detail, gsc);
        if (results.has(link)) results.get(link).row.replaceWith(row);
        results.set(link, {row, badge});
    }

    function checkedTargets() {
        const targets = readTargets();
        if (targets.length && targets.length <= MAX) return targets;
        $('gsc-status').textContent = targets.length ? 'Tối đa ' + MAX + ' link mỗi lần.' : 'Hãy nhập ít nhất một link.';
        return null;
    }

    function begin() {
        busy = true; stopRequested = false;
        BUTTONS.forEach((id) => { $(id).disabled = true; });
        $('gsc-stop').disabled = false;
        $('gsc-results').replaceChildren();
        results = new Map();
    }

    function finish(ending) {
        const totals = {};
        results.forEach(({badge}) => { totals[badge] = (totals[badge] || 0) + 1; });
        $('gsc-status').textContent = ending + '. ' + Object.entries(totals).map(([name, count]) => name + ': ' + count).join(' · ');
        busy = false;
        BUTTONS.forEach((id) => { $(id).disabled = false; });
        $('gsc-stop').disabled = true;
    }

    async function pause(seconds, text) {
        for (let left = seconds; left > 0 && !stopRequested; left--) {
            $('gsc-status').textContent = text + ' ' + left + ' giây...';
            await new Promise((resolve) => setTimeout(resolve, 1000));
        }
    }

    // Gom link theo domain: mỗi domain chỉ xác minh và gửi sitemap một lần.
    function groupByDomain(links) {
        const groups = new Map();
        links.forEach((link) => {
            let host = link;
            try { host = new URL(/^[a-z][a-z0-9+.-]*:\/\//i.test(link) ? link : 'https://' + link).hostname; } catch (e) { /* server sẽ báo lỗi */ }
            host = host.toLowerCase().replace(/^www\./, '');
            groups.set(host, [...(groups.get(host) || []), link]);
        });
        return [...groups].map(([host, list]) => ({host, links: list}));
    }

    const SENT = {
        sent: ['Đã gửi', 'ok'], unsure: ['Đã gửi sitemap', 'warn'], indexed: ['Đã index rồi', 'ok'], notlisted: ['Không có trong sitemap', 'warn'], nositemap: ['Không có sitemap', 'warn'],
        pending: ['Chờ xác minh', 'warn'], manual: ['Cần thêm TXT tay', 'warn'], error: ['Lỗi', 'error'],
    };

    async function send() {
        if (busy) return;
        const targets = checkedTargets();
        if (!targets) return;
        let queue = groupByDomain(targets);
        const shown = queue.slice(0, 10).map((g) => g.host + ' (' + g.links.length + ' link)').join('\n') + (queue.length > 10 ? '\n... và ' + (queue.length - 10) + ' domain khác' : '');
        if (!confirm('Gửi ' + targets.length + ' link cho Google?\n\n' + shown + '\n\nSite nào chưa có trong GSC sẽ được thêm một bản ghi TXT xác minh vào DNS Cloudflare.')) return;
        begin();
        let ending = 'Xong';

        for (let round = 0; round < 6 && queue.length && !stopRequested; round++) {
            if (round) await pause(20, 'Chờ DNS cập nhật để xác minh ' + queue.length + ' domain, kiểm tra lại sau');
            const waiting = [];
            for (const {host, links} of queue) {
                for (let i = 0; i < links.length && !stopRequested; i += BATCH) {
                    const batch = links.slice(i, i + BATCH);
                    $('gsc-status').textContent = 'Đang gửi ' + host + ' (' + Math.min(i + BATCH, links.length) + '/' + links.length + ' link)...';
                    try {
                        const r = await post('send_json', {links: batch.join('\n'), retry: round ? '1' : '0'});
                        if (r.status !== 'done') {
                            // Domain chưa xác minh xong thì các link còn lại của nó cũng phải chờ.
                            const rest = links.slice(i);
                            rest.forEach((link) => setResult(link, ...SENT[r.status], '', r.note));
                            if (r.status === 'pending') waiting.push({host, links: rest});
                            break;
                        }
                        r.rows.forEach((row) => setResult(row.link, ...SENT[row.status], row.lastCrawl, [r.note, row.note].filter(Boolean).join('\n'), row.gsc));
                        batch.filter((link) => !r.rows.some((row) => row.link === link)).forEach((link) => setResult(link, 'Trùng link', '', '', 'Giống một link khác trong danh sách.'));
                    } catch (e) {
                        batch.forEach((link) => setResult(link, ...SENT.error, '', e.message));
                        if (e.fatal) { ending = 'Dừng vì lỗi: ' + e.message; stopRequested = true; }
                    }
                }
                if (stopRequested) break;
            }
            queue = waiting;
        }

        if (stopRequested && ending === 'Xong') ending = 'Đã dừng';
        if (!stopRequested && queue.length) ending = 'Còn link chờ xác minh, hãy bấm gửi lại sau ít phút';
        finish(ending);
    }

    async function inspect() {
        if (busy) return;
        const targets = checkedTargets();
        if (!targets) return;
        begin();
        const kinds = {PASS: ['Đã index', 'ok'], PARTIAL: ['Đã index, có cảnh báo', 'warn'], FAIL: ['Lỗi, chưa index', 'error'], NEUTRAL: ['Chưa index', 'warn']};
        let ending = 'Xong';
        for (const [i, link] of targets.entries()) {
            if (stopRequested) break;
            $('gsc-status').textContent = 'Đang kiểm tra ' + (i + 1) + '/' + targets.length + ': ' + link;
            try {
                const r = await post('inspect_json', {links: link});
                if (r.status === 'missing') setResult(link, 'Không có trong GSC', 'warn', '', r.note);
                else setResult(link, ...(kinds[r.verdict] || ['Không rõ', '']), r.lastCrawl, [r.coverage, r.problem].filter(Boolean).join('. '), r.link);
            } catch (e) {
                setResult(link, ...SENT.error, '', e.message);
                if (e.fatal) { ending = 'Dừng vì lỗi: ' + e.message; stopRequested = true; }
            }
        }
        finish(stopRequested && ending === 'Xong' ? 'Đã dừng' : ending);
    }

    $('gsc-send').addEventListener('click', send);
    $('gsc-inspect').addEventListener('click', inspect);
    $('gsc-stop').addEventListener('click', () => { stopRequested = true; $('gsc-status').textContent = 'Đang dừng sau bước hiện tại...'; });
})();
</script>
<?php endif; ?>
</body>
</html>
