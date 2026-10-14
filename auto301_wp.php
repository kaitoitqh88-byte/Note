<?php
declare(strict_types=1);

require_once __DIR__ . '/mini-wp-toolkit/bootstrap.php';
require_once __DIR__ . '/Auto301WordPressController.php';

if (!miniWpIsSecureRequest()) {
    http_response_code(403);
    exit('HTTPS is required for the Cloudflare token and VPS provisioning credentials.');
}
session_start();
if (empty($_SESSION['auto301_wp_csrf'])) {
    $_SESSION['auto301_wp_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['auto301_wp_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $isStream = isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/x-ndjson') !== false;
    header('Content-Type: ' . ($isStream ? 'application/x-ndjson' : 'application/json') . '; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Accel-Buffering: no');

    try {
        if (!hash_equals($csrfToken, (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
            http_response_code(403);
            throw new RuntimeException('Session expired. Refresh this page and try again.');
        }
        if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
            http_response_code(415);
            throw new RuntimeException('Content-Type application/json is required.');
        }
        $body = (string) file_get_contents('php://input');
        if (strlen($body) > 16384) {
            http_response_code(413);
            throw new RuntimeException('Request body is too large.');
        }
        $request = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($request)) {
            throw new InvalidArgumentException('Request must be a JSON object.');
        }

        $action = (string) ($request['action'] ?? '');
        if ($action === 'load_accounts') {
            echo json_encode([
                'success' => true,
                'accounts' => Auto301WordPressController::cloudflareAccounts((string) ($request['cf_token'] ?? '')),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit;
        }

        $controller = new Auto301WordPressController((string) ($request['vps_id'] ?? ''));
        if ($action === 'test') {
            $result = $controller->testConnections(
                (string) ($request['cf_token'] ?? ''),
                (string) ($request['account_id'] ?? ''),
                (string) ($request['web_server'] ?? '')
            );
            echo json_encode(['success' => true, 'result' => $result], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            exit;
        }

        if ($action !== 'install' || !$isStream) {
            http_response_code(400);
            throw new InvalidArgumentException('Unsupported action.');
        }

        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        ob_implicit_flush(true);
        session_write_close();

        $emit = static function (string $status, string $message, array $extra = []): void {
            echo json_encode(array_merge([
                'status' => $status,
                'time' => date('H:i:s'),
                'message' => $message,
            ], $extra), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            flush();
        };

        try {
            $controller->install($request, $emit);
        } catch (Throwable $exception) {
            $message = str_replace(
                array_filter([
                    (string) ($request['cf_token'] ?? ''),
                    (string) ($request['admin_password'] ?? ''),
                ]),
                '[redacted]',
                $exception->getMessage()
            );
            $emit('error', substr($message, 0, 1000));
        }
        exit;
    } catch (JsonException $exception) {
        http_response_code(400);
        $message = 'Request body contains invalid JSON.';
    } catch (Throwable $exception) {
        $message = $exception->getMessage();
    }

    $errorResponse = ['success' => false, 'error' => $message];
    if ($isStream) {
        echo json_encode([
            'status' => 'error',
            'time' => date('H:i:s'),
            'message' => $message,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    } else {
        echo json_encode($errorResponse, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    exit;
}

$vpsProfiles = Auto301WordPressController::listVpsProfiles();
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <title>Auto 301 All In One — Tạo WordPress</title>
    <link rel="icon" type="image/x-icon" href="assets/favicon.ico">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="assets/css/rpg-shooter-theme.css" rel="stylesheet">
    <style>
        :root { color-scheme: dark; --wp-accent: #00ff78; --wp-panel: rgba(8, 14, 12, .96); }
        body { min-height: 100vh; padding: 20px 24px 36px 304px; background: #050706; color: #d9ffe7; font-family: Roboto, sans-serif; }
        .wp-shell { max-width: 1440px; margin: auto; }
        .wp-card { background: var(--wp-panel); border: 1px solid rgba(0,255,120,.32); border-radius: 14px; box-shadow: 0 8px 32px #0008, 0 0 20px #00ff780c; }
        .wp-card-title { color: var(--wp-accent); font-weight: 700; letter-spacing: .02em; }
        .wp-label { color: #a9cdb6; font-size: .88rem; font-weight: 600; margin-bottom: .45rem; }
        .form-control, .form-select { background-color: #0b110e !important; color: #e4ffec !important; border-color: #315541 !important; }
        .form-control:focus, .form-select:focus { border-color: var(--wp-accent) !important; box-shadow: 0 0 0 .2rem #00ff7824 !important; }
        .form-select option { background: #0b110e; }
        .nav-tabs { border-bottom-color: #254633; gap: .25rem; overflow-x: auto; flex-wrap: nowrap; }
        .nav-tabs .nav-link { color: #a9cdb6; border-color: transparent; white-space: nowrap; }
        .nav-tabs .nav-link:hover { color: #fff; border-color: #254633 #254633 transparent; }
        .nav-tabs .nav-link.active { color: var(--wp-accent); background: #0d1711; border-color: #315541 #315541 #0d1711; }
        .btn-check-vps { border: 1px solid #3aa5ff; color: #75c4ff; background: #092038; }
        .btn-check-vps:hover { color: #fff; background: #1266a9; }
        .btn-install { border: 0; color: #03140a; background: linear-gradient(135deg, #31ff91, #00c968); font-weight: 800; }
        .btn-install:hover { color: #03140a; filter: brightness(1.08); }
        .console { min-height: 190px; max-height: 350px; overflow: auto; background: #020403; color: #e4ffe9; border: 1px solid #293a2e; border-radius: 10px; padding: 14px; font: 13px/1.6 "Roboto Mono", monospace; }
        .console-line { overflow-wrap: anywhere; }
        .console-time { color: #7d8d81; }
        .console-ok { color: #62ff9e; }
        .console-error { color: #ff8585; }
        .console-info { color: #aad9ff; }
        .notice { color: #a8b7ad; font-size: .82rem; }
        @media (max-width: 900px) { body { padding: 18px 12px; } }
    </style>
</head>
<body>
<?php
$currentPage = 'auto301_wp';
include __DIR__ . '/includes/main_navigation.php';
?>
<main class="wp-shell">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
        <div>
            <div class="small text-success text-uppercase fw-bold" style="letter-spacing:.2em">Auto 301 All In One</div>
            <h1 class="h3 mb-0 mt-1">Tạo WordPress Site</h1>
        </div>
        <span class="badge rounded-pill text-bg-dark border border-success-subtle px-3 py-2"><i class="fa-solid fa-shield-halved me-2 text-success"></i>Protected provisioning</span>
    </div>

    <section class="wp-card p-3 p-lg-4 mb-4" aria-label="API và VPS profiles">
        <div class="row g-3 align-items-end">
            <div class="col-12 col-lg-5">
                <label class="wp-label" for="cfToken"><i class="fa-brands fa-cloudflare me-1"></i>Cloudflare API Token</label>
                <input class="form-control" id="cfToken" type="password" autocomplete="off" placeholder="Nhập token có quyền Zone/DNS">
            </div>
            <div class="col-12 col-md-6 col-lg-3">
                <label class="wp-label" for="cfAccount">CF Account</label>
                <select class="form-select" id="cfAccount" disabled>
                    <option value="">Nhập token rồi tải account</option>
                </select>
            </div>
            <div class="col-12 col-md-6 col-lg-3">
                <label class="wp-label" for="headerVps">VPS Profile</label>
                <select class="form-select vps-select" id="headerVps">
                    <?php if ($vpsProfiles === []): ?>
                        <option value="">Không có VPS profile hợp lệ</option>
                    <?php else: foreach ($vpsProfiles as $profile): ?>
                        <option value="<?= htmlspecialchars($profile['id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($profile['label'], ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; endif; ?>
                </select>
            </div>
            <div class="col-12 col-lg-1 d-grid">
                <button class="btn btn-check-vps" id="loadAccounts" type="button" title="Tải Cloudflare Accounts"><i class="fa-solid fa-rotate"></i></button>
            </div>
        </div>
        <div class="notice mt-3">Token chỉ được gửi trực tiếp đến controller qua HTTPS và không được lưu vào hồ sơ hay log.</div>
    </section>

    <nav aria-label="Auto 301 tabs" class="mb-4">
        <ul class="nav nav-tabs">
            <li class="nav-item"><a class="nav-link" href="add_domain_cf.php">CF Domains &amp; DNS</a></li>
            <li class="nav-item"><a class="nav-link" href="add_domain_cf.php">Add Domains</a></li>
            <li class="nav-item"><a class="nav-link" href="bulk_redirect_manager.php">301 Redirect</a></li>
            <li class="nav-item"><a class="nav-link active" aria-current="page" href="auto301_wp.php">Tạo WP</a></li>
            <li class="nav-item"><a class="nav-link" href="wp_vps_wordpress_installer.php">Clone Site</a></li>
            <li class="nav-item"><a class="nav-link" href="bulk_redirect_manager.php">301 All in One</a></li>
            <li class="nav-item"><a class="nav-link" href="aapneel_vps_status.php">VPS Monitor</a></li>
        </ul>
    </nav>

    <section class="wp-card p-3 p-lg-4 mb-4">
        <h2 class="h5 wp-card-title mb-4"><i class="fa-brands fa-wordpress me-2"></i>Tạo WordPress Site</h2>
        <form id="installForm">
            <div class="row g-3">
                <div class="col-12 col-lg-6">
                    <label class="wp-label" for="targetDomain">Tên miền đích</label>
                    <input class="form-control" id="targetDomain" name="domain" type="text" placeholder="example.com" required autocomplete="off">
                    <div class="form-text text-secondary">Domain phải có Zone sẵn trong Cloudflare Account đã chọn.</div>
                </div>
                <div class="col-12 col-lg-6">
                    <label class="wp-label" for="deployVps">VPS triển khai</label>
                    <select class="form-select vps-select" id="deployVps" name="vps_id" required>
                        <?php if ($vpsProfiles === []): ?>
                            <option value="">Thêm VPS Profile trước khi cài</option>
                        <?php else: foreach ($vpsProfiles as $profile): ?>
                            <option value="<?= htmlspecialchars($profile['id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($profile['label'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; endif; ?>
                    </select>
                </div>
                <div class="col-12 col-md-6">
                    <label class="wp-label" for="webServer">Web Server đã cài trên VPS</label>
                    <select class="form-select" id="webServer" name="web_server">
                        <option value="nginx">Nginx</option>
                        <option value="apache">Apache</option>
                        <option value="openlitespeed">OpenLiteSpeed</option>
                    </select>
                    <div class="form-text text-secondary">aaPanel tạo vhost bằng web server đang cấu hình tại panel; lựa chọn này dùng để kiểm tra server/SSL.</div>
                </div>
                <div class="col-12 col-md-6">
                    <label class="wp-label" for="adminEmail">Email Admin WP</label>
                    <input class="form-control" id="adminEmail" name="admin_email" type="email" placeholder="admin@example.com" required>
                </div>
                <div class="col-12 col-md-6">
                    <label class="wp-label" for="adminUser">Tên Admin WP</label>
                    <input class="form-control" id="adminUser" name="admin_user" type="text" value="wpadmin" maxlength="60" required autocomplete="username">
                </div>
                <div class="col-12">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" id="configureSsl" name="configure_ssl" type="checkbox">
                        <label class="form-check-label" for="configureSsl">Tự động cấu hình SSL</label>
                    </div>
                    <div class="row g-3 align-items-end">
                        <div class="col-12 col-md-6">
                            <label class="wp-label" for="sslMethod">Phương thức chứng chỉ</label>
                            <select class="form-select" id="sslMethod" name="ssl_method" disabled>
                                <option value="letsencrypt">Let's Encrypt (Nginx / Apache)</option>
                                <option value="origin" disabled>Cloudflare Origin Certificate (chưa hỗ trợ)</option>
                            </select>
                        </div>
                        <div class="col-12 col-md-6">
                            <div class="form-check form-switch">
                                <input class="form-check-input" id="generatePassword" name="generate_password" type="checkbox" checked>
                                <label class="form-check-label" for="generatePassword">Tạo mật khẩu Admin WP ngẫu nhiên</label>
                            </div>
                            <input class="form-control mt-2" id="adminPassword" name="admin_password" type="password" minlength="12" autocomplete="new-password" placeholder="Tối thiểu 12 ký tự" disabled>
                        </div>
                    </div>
                    <p class="notice mt-3 mb-0">Let's Encrypt yêu cầu Certbot đã cài, domain trỏ được về VPS và HTTP port 80 truy cập được. SSL tự động hiện hỗ trợ Nginx/Apache; nếu tắt SSL, OpenLiteSpeed vẫn có thể cài WordPress.</p>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2 mt-4">
                <button class="btn btn-check-vps px-4" id="testConnection" type="button"><i class="fa-solid fa-plug-circle-check me-2"></i>Test Kết nối VPS/API</button>
                <button class="btn btn-install btn-lg px-4" id="startInstall" type="submit" <?= $vpsProfiles === [] ? 'disabled' : '' ?>><i class="fa-solid fa-rocket me-2"></i>Bắt đầu cài đặt</button>
            </div>
        </form>
    </section>

    <section class="wp-card p-3 p-lg-4">
        <div class="d-flex align-items-center justify-content-between mb-3">
            <h2 class="h6 wp-card-title mb-0"><i class="fa-solid fa-terminal me-2"></i>Clone/Install Progress_Log</h2>
            <button class="btn btn-sm btn-outline-secondary" id="clearLog" type="button">Xóa log</button>
        </div>
        <div class="progress mb-3" role="progressbar" aria-label="Installation progress" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar bg-success" id="progressBar" style="width:0%">0%</div>
        </div>
        <div class="console" id="console" aria-live="polite" aria-relevant="additions">
            <div class="console-line console-info">[<?= date('H:i:s') ?>] System ready. Nhập Cloudflare token, chọn account/VPS rồi bắt đầu.</div>
        </div>
    </section>
</main>
<script>
(() => {
    const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    const tokenInput = document.getElementById('cfToken');
    const accountSelect = document.getElementById('cfAccount');
    const consoleBox = document.getElementById('console');
    const progressBar = document.getElementById('progressBar');
    const testButton = document.getElementById('testConnection');
    const installButton = document.getElementById('startInstall');
    let busy = false;

    document.querySelectorAll('.vps-select').forEach((select) => {
        select.addEventListener('change', () => {
            document.querySelectorAll('.vps-select').forEach((other) => {
                if (other !== select) other.value = select.value;
            });
        });
    });

    document.getElementById('generatePassword').addEventListener('change', (event) => {
        const password = document.getElementById('adminPassword');
        password.disabled = event.target.checked;
        password.required = !event.target.checked;
        if (event.target.checked) password.value = '';
    });
    document.getElementById('configureSsl').addEventListener('change', (event) => {
        document.getElementById('sslMethod').disabled = !event.target.checked;
    });
    document.getElementById('clearLog').addEventListener('click', () => consoleBox.replaceChildren());

    function addLog(message, kind = 'info') {
        const line = document.createElement('div');
        line.className = `console-line console-${kind}`;
        const time = document.createElement('span');
        time.className = 'console-time';
        time.textContent = `[${new Date().toLocaleTimeString()}] `;
        line.append(time, document.createTextNode(message));
        consoleBox.append(line);
        consoleBox.scrollTop = consoleBox.scrollHeight;
    }

    function setProgress(percent) {
        const safe = Math.max(0, Math.min(100, Number(percent) || 0));
        progressBar.style.width = `${safe}%`;
        progressBar.textContent = `${safe}%`;
        progressBar.setAttribute('aria-valuenow', String(safe));
    }

    async function postJson(payload) {
        const response = await fetch('auto301_wp.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken},
            body: JSON.stringify(payload),
            credentials: 'same-origin'
        });
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error(data.error || `Request failed (${response.status}).`);
        return data;
    }

    document.getElementById('loadAccounts').addEventListener('click', async () => {
        if (!tokenInput.value.trim()) {
            addLog('Nhập Cloudflare API Token trước.', 'error');
            tokenInput.focus();
            return;
        }
        addLog('Đang tải Cloudflare Accounts...');
        accountSelect.disabled = true;
        try {
            const data = await postJson({action: 'load_accounts', cf_token: tokenInput.value.trim()});
            accountSelect.replaceChildren(new Option('Chọn Cloudflare Account', ''));
            data.accounts.forEach((account) => {
                accountSelect.add(new Option(account.name, account.id));
            });
            accountSelect.disabled = data.accounts.length === 0;
            addLog(`Đã tải ${data.accounts.length} Cloudflare Account.`, 'ok');
        } catch (error) {
            addLog(error.message, 'error');
        }
    });

    testButton.addEventListener('click', async () => {
        if (busy) return;
        busy = true;
        testButton.disabled = true;
        try {
            const data = await postJson({
                action: 'test',
                cf_token: tokenInput.value.trim(),
                account_id: accountSelect.value,
                vps_id: document.getElementById('deployVps').value,
                web_server: document.getElementById('webServer').value
            });
            addLog(`Cloudflare ${data.result.cloudflare}; aaPanel ${data.result.aapanel}; SSH ${data.result.ssh}; ${data.result.web_server} đã sẵn sàng.`, 'ok');
        } catch (error) {
            addLog(error.message, 'error');
        } finally {
            busy = false;
            testButton.disabled = false;
        }
    });

    document.getElementById('installForm').addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy) return;
        if (!accountSelect.value) {
            addLog('Tải và chọn Cloudflare Account trước khi cài.', 'error');
            return;
        }
        busy = true;
        installButton.disabled = true;
        testButton.disabled = true;
        setProgress(0);
        addLog('⏳ Bắt đầu cài đặt WordPress...', 'info');

        const payload = Object.fromEntries(new FormData(event.currentTarget).entries());
        payload.action = 'install';
        payload.cf_token = tokenInput.value.trim();
        payload.account_id = accountSelect.value;
        payload.vps_id = document.getElementById('deployVps').value;
        payload.configure_ssl = document.getElementById('configureSsl').checked;
        payload.generate_password = document.getElementById('generatePassword').checked;

        try {
            const response = await fetch('auto301_wp.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/x-ndjson',
                    'X-CSRF-Token': csrfToken
                },
                credentials: 'same-origin',
                body: JSON.stringify(payload)
            });
            if (!response.body) throw new Error('Trình duyệt không hỗ trợ nhận tiến trình trực tiếp.');

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            let pending = '';
            while (true) {
                const {value, done} = await reader.read();
                pending += decoder.decode(value || new Uint8Array(), {stream: !done});
                const lines = pending.split('\n');
                pending = lines.pop();
                for (const rawLine of lines) {
                    if (rawLine.trim()) handleEvent(JSON.parse(rawLine));
                }
                if (done) break;
            }
            if (pending.trim()) handleEvent(JSON.parse(pending));
        } catch (error) {
            addLog(error.message, 'error');
        } finally {
            busy = false;
            installButton.disabled = false;
            testButton.disabled = false;
        }
    });

    function handleEvent(event) {
        const kind = event.status === 'error' ? 'error' : (event.status === 'completed' ? 'ok' : 'info');
        addLog(event.message || event.status, kind);
        if (typeof event.progress === 'number') setProgress(event.progress);
        if (event.status === 'completed') {
            if (event.admin_password) {
                addLog(`Admin WP: ${event.admin_user} | Mật khẩu tạo tự động: ${event.admin_password}`, 'ok');
                addLog(`Admin URL: ${event.admin_url}`, 'ok');
            }
        }
    }
})();
</script>
</body>
</html>
