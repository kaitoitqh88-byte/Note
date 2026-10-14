<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

if (!miniWpIsSecureRequest()) {
    http_response_code(403);
    exit('HTTPS is required to use Mini WP Toolkit.');
}
session_start();
if (empty($_SESSION['mini_wp_csrf'])) {
    $_SESSION['mini_wp_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['mini_wp_csrf'];
$availablePhpVersions = miniWpPhpVersions();
$defaultPhpVersion = miniWpEnv('AAPANEL_PHP_VERSION', '84') ?? '84';
if (!array_key_exists($defaultPhpVersion, $availablePhpVersions)) {
    $defaultPhpVersion = '84';
}
$vpsProfileError = null;
$cloudflareTokenSaved = false;
try {
    $vpsProfiles = (new VpsProfileRepository())->listProfiles();
} catch (Throwable $exception) {
    $vpsProfiles = [];
    $vpsProfileError = $exception->getMessage();
}
try {
    $cloudflareTokenSaved = (new CloudflareTokenStore(miniWpEnv('MINI_WP_CLOUDFLARE_TOKEN_FILE')))->hasToken();
} catch (Throwable $exception) {
    error_log('Cloudflare token storage is unavailable: ' . $exception->getMessage());
}
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <title>Mini WP Toolkit</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100">
    <main class="mx-auto max-w-3xl px-5 py-12">
        <header class="mb-8">
            <p class="text-sm font-semibold uppercase tracking-[0.25em] text-cyan-400">aaPanel + WP-CLI</p>
            <h1 class="mt-3 text-3xl font-bold">Mini WP Toolkit</h1>
            <p class="mt-2 text-slate-400">aaPanel API tạo website/database; WP-CLI qua SSH cài WordPress. Mỗi dòng là một domain.</p>
        </header>

        <form id="install-form" class="space-y-5 rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-xl">
            <label class="block">
                <span class="mb-2 block text-sm font-medium">VPS triển khai</span>
                <select name="vps_id" required <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                    class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                    <option value="">Chọn VPS từ danh sách đã lưu</option>
                    <?php foreach ($vpsProfiles as $profile): ?>
                        <option value="<?= htmlspecialchars($profile['id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($profile['label'], ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($vpsProfileError !== null): ?>
                    <span class="mt-2 block text-sm text-rose-400"><?= htmlspecialchars($vpsProfileError, ENT_QUOTES, 'UTF-8') ?></span>
                <?php elseif ($vpsProfiles === []): ?>
                    <span class="mt-2 block text-sm text-rose-400">Chưa có VPS hợp lệ trong vps.json.</span>
                <?php else: ?>
                    <span class="mt-1 block text-xs text-slate-500">Lệnh aaPanel và WP-CLI sẽ chạy trên VPS được chọn.</span>
                <?php endif; ?>
            </label>

            <label class="block">
                <span class="mb-2 block text-sm font-medium">Danh sách domain</span>
                <textarea name="domains" rows="4" required placeholder="example.com&#10;shop.example.com"
                    class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400"></textarea>
                <span class="mt-1 block text-xs text-slate-500">Tối đa 20 domain mỗi lần chạy.</span>
                <span class="mt-2 block text-xs leading-relaxed text-amber-300">
                    Site aaPanel có tên domain khớp chính xác sẽ bị xóa cùng toàn bộ document root. Database Toolkit có tên hash khớp chính xác cũng bị xóa nếu tồn tại. Dữ liệu cũ sẽ mất.
                </span>
            </label>

            <label class="block">
                <span class="mb-2 block text-sm font-medium">Phiên bản PHP</span>
                <select name="php_version" required
                    class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                    <?php foreach ($availablePhpVersions as $version => $label): ?>
                        <option value="<?= htmlspecialchars((string) $version, ENT_QUOTES, 'UTF-8') ?>" <?= (string) $version === $defaultPhpVersion ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <span class="mt-1 block text-xs text-slate-500">Chọn phiên bản đã được cài đặt trong aaPanel trên VPS.</span>
            </label>

            <div class="grid gap-5 sm:grid-cols-2">
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">Tên Admin WP</span>
                    <input name="admin_user" value="admin@123" autocomplete="username" required
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                </label>
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">Mật khẩu Admin WP</span>
                    <input name="admin_password" type="password" minlength="12" autocomplete="new-password" required
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                </label>
            </div>

            <label class="block">
                <span class="mb-2 block text-sm font-medium">Email Admin</span>
                <input name="admin_email" type="email" value="kaitoit.qh88@gmail.com" required
                    class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
            </label>

            <section class="space-y-4 rounded-xl border border-slate-700 p-4">
                <label class="flex items-center gap-3">
                    <input id="configure-cloudflare-dns" name="configure_cloudflare_dns" type="checkbox" value="1"
                        class="h-4 w-4 rounded border-slate-600 bg-slate-950 text-cyan-400 focus:ring-cyan-400">
                    <span class="font-medium">Tạo/cập nhật DNS Cloudflare (bỏ qua SSL)</span>
                </label>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div id="cloudflare-token-field" class="hidden sm:col-span-2">
                        <label for="cloudflare-api-token" class="mb-2 block text-sm font-medium">Cloudflare API Token</label>
                        <input id="cloudflare-api-token" name="cloudflare_api_token" type="password" autocomplete="new-password"
                            placeholder="<?= $cloudflareTokenSaved ? 'Để trống để dùng token đã lưu, hoặc nhập token mới' : 'Nhập API Token có quyền Zone Read và Zone DNS Edit' ?>"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                        <?php if ($cloudflareTokenSaved): ?>
                            <span class="mt-2 block text-xs text-emerald-400">Đã có Cloudflare API Token được lưu trên server.</span>
                        <?php endif; ?>
                        <label class="mt-3 flex items-center gap-2 text-sm text-slate-300">
                            <input name="save_cloudflare_token" type="checkbox" value="1"
                                class="h-4 w-4 rounded border-slate-600 bg-slate-950 text-cyan-400 focus:ring-cyan-400">
                            Lưu token đã nhập trên server để dùng lần sau
                        </label>
                    </div>
                </div>
                <p class="text-xs leading-relaxed text-amber-300">
                    Zone ID được tự tìm theo domain. DNS A bật proxy Cloudflare; bước cấu hình SSL được bỏ qua.
                    Token được xác minh trước khi chạy; chỉ lưu sau khi xác minh thành công nếu chọn tùy chọn bên trên.
                    Hãy cấu hình chứng chỉ SSL riêng nếu cần HTTPS.
                </p>
            </section>

            <div>
                <div class="mb-2 flex justify-between text-sm">
                    <span id="progress-label">Sẵn sàng</span>
                    <span id="progress-value">0%</span>
                </div>
                <div class="h-2 overflow-hidden rounded-full bg-slate-800">
                    <div id="progress-bar" class="h-full w-0 rounded-full bg-cyan-400 transition-all duration-300"></div>
                </div>
            </div>

            <button id="submit-button" type="submit"
                <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                class="w-full rounded-xl bg-cyan-500 px-5 py-3 font-semibold text-slate-950 transition hover:bg-cyan-300 disabled:cursor-not-allowed disabled:opacity-50">
                Bắt đầu cài đặt
            </button>
            <section aria-labelledby="run-log-heading" class="space-y-3">
                <div>
                    <h2 id="run-log-heading" class="font-semibold">Nhật ký chạy</h2>
                    <p class="mt-1 text-xs text-slate-500">
                        Theo dõi trực tiếp từng bước. Nhật ký đầy đủ được lưu trên server, ngoài thư mục public.
                    </p>
                    <p id="run-id" class="mt-1 break-all font-mono text-xs text-slate-500"></p>
                </div>
                <ol id="results" aria-live="polite" class="space-y-3 text-sm text-slate-300"></ol>
            </section>
        </form>
    </main>

    <script>
        const form = document.getElementById('install-form');
        const button = document.getElementById('submit-button');
        const progressBar = document.getElementById('progress-bar');
        const progressValue = document.getElementById('progress-value');
        const progressLabel = document.getElementById('progress-label');
        const results = document.getElementById('results');
        const runIdLabel = document.getElementById('run-id');
        const cloudflareToggle = document.getElementById('configure-cloudflare-dns');
        const cloudflareTokenField = document.getElementById('cloudflare-token-field');
        const cloudflareToken = document.getElementById('cloudflare-api-token');
        const cloudflareTokenSaved = <?= $cloudflareTokenSaved ? 'true' : 'false' ?>;

        cloudflareToggle.addEventListener('change', () => {
            cloudflareTokenField.classList.toggle('hidden', !cloudflareToggle.checked);
            cloudflareToken.required = cloudflareToggle.checked && !cloudflareTokenSaved;
            if (!cloudflareToggle.checked) {
                cloudflareToken.value = '';
            }
        });

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            button.disabled = true;
            results.replaceChildren();
            runIdLabel.textContent = '';
            progressBar.style.width = '0%';
            progressValue.textContent = '0%';
            progressLabel.textContent = 'Đang kết nối...';

            const payload = Object.fromEntries(new FormData(form).entries());
            try {
                const response = await fetch('api/install.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content
                    },
                    body: JSON.stringify(payload)
                });
                if (!response.body) {
                    throw new Error('Trình duyệt không hỗ trợ nhận tiến trình cài đặt.');
                }

                const reader = response.body.getReader();
                const decoder = new TextDecoder();
                let pending = '';
                while (true) {
                    const {value, done} = await reader.read();
                    pending += decoder.decode(value || new Uint8Array(), {stream: !done});
                    const lines = pending.split('\n');
                    pending = lines.pop();
                    for (const line of lines) {
                        if (line.trim()) {
                            showEvent(JSON.parse(line));
                        }
                    }
                    if (done) {
                        break;
                    }
                }
                if (pending.trim()) {
                    showEvent(JSON.parse(pending));
                }
                if (!response.ok && results.children.length === 0) {
                    throw new Error(`Yêu cầu thất bại (HTTP ${response.status}).`);
                }
            } catch (error) {
                addResult(error.message, true);
                progressLabel.textContent = 'Có lỗi xảy ra';
            } finally {
                button.disabled = false;
            }
        });

        function showEvent(event) {
            if (event.run_id) {
                runIdLabel.textContent = `Mã phiên log: ${event.run_id}`;
            }
            if (typeof event.progress === 'number') {
                progressBar.style.width = `${event.progress}%`;
                progressValue.textContent = `${event.progress}%`;
            }
            progressLabel.textContent = event.message || event.step || event.status;
            if (event.status === 'step_started' || event.status === 'progress'
                || event.status === 'warning' || event.status === 'error' || event.status === 'completed') {
                addResult(event.message, event.status === 'error', event.command);
            }
        }

        function addResult(message, isError, command = '') {
            const item = document.createElement('li');
            item.className = 'rounded-lg border border-slate-800 bg-slate-950/70 p-3';
            const description = document.createElement('p');
            description.textContent = message;
            description.className = isError ? 'text-rose-400' : 'text-slate-300';
            item.append(description);
            if (command) {
                const commandLabel = document.createElement('span');
                commandLabel.textContent = 'Lệnh / API đã thực thi (đã ẩn thông tin nhạy cảm)';
                commandLabel.className = 'mt-3 block text-xs font-semibold uppercase tracking-wide text-slate-500';
                const commandLine = document.createElement('code');
                commandLine.textContent = command;
                commandLine.className = 'mt-1 block whitespace-pre-wrap break-all rounded bg-slate-900 px-3 py-2 font-mono text-xs text-cyan-200';
                item.append(commandLabel);
                item.append(commandLine);
            }
            results.append(item);
        }
    </script>
</body>
</html>
