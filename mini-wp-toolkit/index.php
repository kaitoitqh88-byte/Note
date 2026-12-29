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
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        #sidebarNav .collapse {
            visibility: visible;
        }

        #sidebarNav .submenu {
            max-height: 0;
            overflow: hidden;
            transition: max-height 0.3s ease;
        }

        #sidebarNav .submenu.show {
            max-height: 4000px;
        }

        @media (min-width: 992px) {
            body {
                padding-left: 280px;
            }
        }

        @media (min-width: 992px) {
            #sidebarToggle {
                display: none;
            }
        }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100">
    <?php
    $currentPage = 'mini-wp-toolkit';
    include __DIR__ . '/../includes/main_navigation.php';
    ?>
    <button id="sidebarToggle" type="button" aria-controls="sidebarNav" aria-expanded="false"
        aria-label="Mở menu chính"
        class="fixed left-4 top-4 z-[1100] rounded-lg border border-emerald-400 bg-slate-900 px-3 py-2 text-emerald-300 shadow-lg">
        <i class="fas fa-bars" aria-hidden="true"></i>
    </button>
    <main class="mx-auto max-w-3xl px-5 pb-12 pt-20 lg:py-12">
        <header class="mb-8">
            <p class="text-sm font-semibold uppercase tracking-[0.25em] text-cyan-400">aaPanel + WP-CLI</p>
            <h1 class="mt-3 text-3xl font-bold">Mini WP Toolkit</h1>
            <p class="mt-2 text-slate-400">aaPanel API tạo website/database; WP-CLI qua SSH cài WordPress. Mỗi dòng là một domain.</p>
        </header>

        <nav aria-label="Điều hướng Mini WP Toolkit" class="mb-8 flex flex-wrap gap-2 rounded-xl border border-slate-800 bg-slate-900 p-3">
            <a href="#scan-section" class="rounded-lg px-3 py-2 text-sm text-slate-300 transition hover:bg-slate-800 hover:text-cyan-300">Quét website</a>
            <a href="#update-core-section" class="rounded-lg px-3 py-2 text-sm text-slate-300 transition hover:bg-slate-800 hover:text-cyan-300">Cập nhật WordPress</a>
            <a href="#wp-cron-section" class="rounded-lg px-3 py-2 text-sm text-slate-300 transition hover:bg-slate-800 hover:text-cyan-300">WP-Cron</a>
            <a href="#migrate-section" class="rounded-lg px-3 py-2 text-sm text-slate-300 transition hover:bg-slate-800 hover:text-cyan-300">Migrate Site</a>
            <a href="#origin-ssl-section" class="rounded-lg px-3 py-2 text-sm text-slate-300 transition hover:bg-slate-800 hover:text-cyan-300">Origin Certificate</a>
            <a href="#force-https-option" class="rounded-lg px-3 py-2 text-sm text-slate-300 transition hover:bg-slate-800 hover:text-cyan-300">Force HTTPS</a>
            <a href="#install-form" class="rounded-lg px-3 py-2 text-sm text-slate-300 transition hover:bg-slate-800 hover:text-cyan-300">Cài WordPress</a>
        </nav>

        <section id="scan-section" class="mb-8 scroll-mt-6 rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-xl">
            <h2 class="text-xl font-semibold">Quét website WordPress</h2>
            <p class="mt-2 text-sm text-slate-400">Tự tìm các cài đặt WordPress, chỉ kiểm tra dấu hiệu bất thường trong <code>index.php</code> ở thư mục gốc và phát hiện thư mục <code>images</code> tại thư mục gốc.</p>
            <form id="scan-form" class="mt-5 space-y-4">
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">VPS cần quét</span>
                    <select name="vps_ids[]" multiple required size="5" <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                        <?php foreach ($vpsProfiles as $profile): ?>
                            <option value="<?= htmlspecialchars($profile['id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($profile['label'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="mt-1 block text-xs text-slate-500">Chọn một hoặc nhiều VPS; giữ Ctrl (Windows/Linux) hoặc Command (Mac) để chọn nhiều mục.</span>
                </label>
                <button id="scan-button" type="submit" <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                    class="rounded-xl bg-emerald-400 px-5 py-3 font-semibold text-slate-950 transition hover:bg-emerald-300 disabled:cursor-not-allowed disabled:opacity-50">
                    Quét index.php gốc trên tất cả website
                </button>
                <p class="text-xs leading-relaxed text-amber-300">
                    Kiểm tra chỉ đọc. Có thư mục <code>images</code> ngay thư mục gốc được đánh dấu nguy cơ cao để kiểm tra thủ công; kết quả không tự khẳng định website bị xâm nhập.
                </p>
                <div id="scan-result" class="hidden space-y-3" role="status" aria-live="polite"></div>
            </form>
        </section>

        <section id="update-core-section" class="mb-8 scroll-mt-6 rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-xl">
            <h2 class="text-xl font-semibold">Cập nhật phiên bản WordPress</h2>
            <p class="mt-2 text-sm text-slate-400">Tìm website, kiểm tra bản cập nhật và cập nhật WordPress bằng WP-CLI trên VPS đã chọn.</p>
            <form id="update-core-form" class="mt-5 space-y-4">
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">VPS aaPanel</span>
                    <select id="update-vps-id" name="vps_id" required <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                        <option value="">Chọn VPS từ danh sách đã lưu</option>
                        <?php foreach ($vpsProfiles as $profile): ?>
                            <option value="<?= htmlspecialchars($profile['id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($profile['label'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button id="discover-update-sites-button" type="button" <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                    class="rounded-lg border border-cyan-700 px-4 py-2 text-sm font-semibold text-cyan-300 transition hover:bg-cyan-950 disabled:cursor-not-allowed disabled:opacity-50">
                    Tìm website WordPress
                </button>
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">Website cần cập nhật</span>
                    <select id="update-site-path" name="site" required disabled
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                        <option value="">Hãy tìm website trước</option>
                    </select>
                </label>
                <div class="flex flex-wrap gap-3">
                    <button id="check-core-button" type="button" disabled
                        class="rounded-xl border border-emerald-700 px-5 py-3 font-semibold text-emerald-300 transition hover:bg-emerald-950 disabled:cursor-not-allowed disabled:opacity-50">
                        Kiểm tra phiên bản
                    </button>
                    <button id="run-core-update-button" type="submit" disabled
                        class="rounded-xl bg-amber-400 px-5 py-3 font-semibold text-slate-950 transition hover:bg-amber-300 disabled:cursor-not-allowed disabled:opacity-50">
                        Cập nhật WordPress mới nhất
                    </button>
                </div>
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">Phiên bản đích tùy chọn</span>
                    <input id="update-target-version" name="target_version" type="text" placeholder="Để trống để cập nhật bản mới nhất"
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                    <span class="mt-1 block text-xs text-slate-500">Ví dụ: 6.7.2. Để trống để WP-CLI chọn bản phát hành mới nhất.</span>
                </label>
                <p class="text-xs leading-relaxed text-amber-300">
                    Nên sao lưu file và database trước khi cập nhật. Công cụ sẽ kiểm tra lại phiên bản sau khi chạy WP-CLI.
                </p>
                <div id="update-core-result" class="hidden rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm" role="status" aria-live="polite"></div>
            </form>
        </section>

        <section id="wp-cron-section" class="mb-8 scroll-mt-6 rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-xl">
            <h2 class="text-xl font-semibold">Bật/tắt WP-Cron</h2>
            <p class="mt-2 text-sm text-slate-400">Quản lý hằng số <code>DISABLE_WP_CRON</code> trong cấu hình website qua WP-CLI.</p>
            <form id="wp-cron-form" class="mt-5 space-y-4">
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">VPS aaPanel</span>
                    <select id="wp-cron-vps-id" name="vps_id" required <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                        <option value="">Chọn VPS từ danh sách đã lưu</option>
                        <?php foreach ($vpsProfiles as $profile): ?>
                            <option value="<?= htmlspecialchars($profile['id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($profile['label'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button id="discover-wp-cron-sites-button" type="button" <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                    class="rounded-lg border border-cyan-700 px-4 py-2 text-sm font-semibold text-cyan-300 transition hover:bg-cyan-950 disabled:cursor-not-allowed disabled:opacity-50">
                    Tìm website WordPress
                </button>
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">Website (chọn một hoặc nhiều)</span>
                    <select id="wp-cron-site-path" name="sites[]" multiple required size="8" disabled
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                        <option value="" disabled>Hãy tìm website trước</option>
                    </select>
                    <span class="mt-1 block text-xs text-slate-500">Giữ Ctrl (Windows/Linux) hoặc Command (Mac) để chọn nhiều website. Không giới hạn tổng số site; tối đa 5 site được xử lý đồng thời.</span>
                </label>
                <div class="flex flex-wrap gap-3">
                    <button id="check-wp-cron-button" type="button" disabled
                        class="rounded-xl border border-emerald-700 px-5 py-3 font-semibold text-emerald-300 transition hover:bg-emerald-950 disabled:cursor-not-allowed disabled:opacity-50">
                        Kiểm tra trạng thái
                    </button>
                    <button id="disable-wp-cron-button" type="button" disabled
                        class="rounded-xl bg-amber-400 px-5 py-3 font-semibold text-slate-950 transition hover:bg-amber-300 disabled:cursor-not-allowed disabled:opacity-50">
                        Disable WP-Cron
                    </button>
                    <button id="enable-wp-cron-button" type="button" disabled
                        class="rounded-xl border border-cyan-700 px-5 py-3 font-semibold text-cyan-300 transition hover:bg-cyan-950 disabled:cursor-not-allowed disabled:opacity-50">
                        Bật lại WP-Cron
                    </button>
                </div>
                <p class="text-xs leading-relaxed text-amber-300">
                    Khi tắt WP-Cron, các tác vụ định kỳ của WordPress có thể không chạy tự động. Hãy cấu hình cron hệ thống gọi <code>wp-cron.php</code> theo lịch nếu website cần chạy lịch nền.
                </p>
                <div id="wp-cron-result" class="hidden rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm" role="status" aria-live="polite"></div>
            </form>
        </section>

        <section id="migrate-section" class="mb-8 scroll-mt-6 rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-xl">
            <h2 class="text-xl font-semibold">Migrate Site giữa các VPS aaPanel</h2>
            <p class="mt-2 text-sm text-slate-400">Di chuyển toàn bộ file WordPress và database từ VPS nguồn sang VPS đích qua SSH/SFTP. Domain có thể giữ nguyên hoặc đổi sang domain mới.</p>
            <form id="migrate-form" class="mt-5 space-y-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="block">
                        <span class="mb-2 block text-sm font-medium">VPS nguồn</span>
                        <select name="source_vps_id" required <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                            <option value="">Chọn VPS nguồn</option>
                            <?php foreach ($vpsProfiles as $profile): ?>
                                <option value="<?= htmlspecialchars($profile['id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($profile['label'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-2 block text-sm font-medium">VPS đích</span>
                        <select name="destination_vps_id" required <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                            <option value="">Chọn VPS đích</option>
                            <?php foreach ($vpsProfiles as $profile): ?>
                                <option value="<?= htmlspecialchars($profile['id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($profile['label'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="block">
                        <span class="mb-2 block text-sm font-medium">Domain nguồn</span>
                        <input name="source_domain" type="text" required placeholder="old.example.com"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                    </label>
                    <label class="block">
                        <span class="mb-2 block text-sm font-medium">Domain đích</span>
                        <input name="destination_domain" type="text" required placeholder="new.example.com"
                            class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                    </label>
                </div>
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">Phiên bản PHP trên VPS đích</span>
                    <select name="php_version" required
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                        <?php foreach ($availablePhpVersions as $version => $label): ?>
                            <option value="<?= htmlspecialchars((string) $version, ENT_QUOTES, 'UTF-8') ?>" <?= (string) $version === $defaultPhpVersion ? 'selected' : '' ?>>
                                <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="flex items-center gap-2 text-sm text-rose-300">
                    <input name="replace_existing" type="checkbox" value="1"
                        class="h-4 w-4 rounded border-slate-600 bg-slate-950 text-rose-400 focus:ring-cyan-400">
                    Thay thế site/database aaPanel có tên domain đích khớp chính xác
                </label>
                <p class="text-xs leading-relaxed text-amber-300">
                    Migration chỉ bắt đầu nếu tìm thấy WordPress trên nguồn. Database và file sẽ được tạo bản sao; nếu chọn thay thế, document root và database Toolkit khớp chính xác trên đích có thể bị xóa.
                </p>
                <button id="migrate-button" type="submit" <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                    class="rounded-xl bg-violet-500 px-5 py-3 font-semibold text-slate-950 transition hover:bg-violet-300 disabled:cursor-not-allowed disabled:opacity-50">
                    Bắt đầu Migrate
                </button>
                <div id="migrate-result" class="hidden whitespace-pre-line rounded-xl border p-4 text-sm" role="status" aria-live="polite"></div>
            </form>
        </section>

        <section id="origin-ssl-section" class="mb-8 scroll-mt-6 rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-xl">
            <h2 class="text-xl font-semibold">Tạo và cài Cloudflare Origin Certificate</h2>
            <p class="mt-2 text-sm text-slate-400">Cấp chứng chỉ qua SSH/SFTP, đăng ký metadata aaPanel qua API cục bộ trên VPS, sau đó kiểm tra và reload Nginx.</p>
            <form id="origin-ssl-form" class="mt-5 space-y-4">
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">VPS aaPanel</span>
                    <select name="vps_id" required <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                        <option value="">Chọn VPS từ danh sách đã lưu</option>
                        <?php foreach ($vpsProfiles as $profile): ?>
                            <option value="<?= htmlspecialchars($profile['id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($profile['label'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="mt-1 block text-xs text-slate-500">VPS profile cần SSH root, aaPanel API key và URL panel (API secret tùy chọn). API chỉ được gọi cục bộ qua SSH để đồng bộ metadata; không kết nối HTTPS công khai tới aaPanel.</span>
                </label>
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">Danh sách website đã có trên aaPanel</span>
                    <textarea name="domains" rows="4" required placeholder="example.com&#10;shop.example.com"
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400"></textarea>
                    <span class="mt-1 block text-xs text-slate-500">Mỗi dòng một domain gốc, không thêm www. Chứng chỉ tự bao gồm domain, www và *.[domain]; tối đa 20 website mỗi lần chạy.</span>
                </label>
                <label class="block">
                    <span class="mb-2 block text-sm font-medium">Cloudflare API Token</span>
                    <input name="cloudflare_api_token" type="password" autocomplete="new-password"
                        <?= $cloudflareTokenSaved ? '' : 'required' ?>
                        placeholder="<?= $cloudflareTokenSaved ? 'Để trống để dùng token đã lưu' : 'Cần quyền Zone → SSL and Certificates → Edit' ?>"
                        class="w-full rounded-xl border border-slate-700 bg-slate-950 px-4 py-3 outline-none focus:border-cyan-400">
                    <?php if ($cloudflareTokenSaved): ?>
                        <span class="mt-2 block text-xs text-emerald-400">Đã có Cloudflare API Token được lưu trên server.</span>
                    <?php endif; ?>
                </label>
                <label class="flex items-center gap-2 text-sm text-slate-300">
                    <input name="save_cloudflare_token" type="checkbox" value="1"
                        class="h-4 w-4 rounded border-slate-600 bg-slate-950 text-cyan-400 focus:ring-cyan-400">
                    Lưu token đã nhập trên server để dùng lần sau
                </label>
                <label id="force-https-option" class="scroll-mt-6 flex items-center gap-2 text-sm text-slate-300">
                    <input name="force_https" type="checkbox" value="1"
                        class="h-4 w-4 rounded border-slate-600 bg-slate-950 text-cyan-400 focus:ring-cyan-400">
                    Bật Force HTTPS (chuyển HTTP sang HTTPS)
                </label>
                <p class="text-xs leading-relaxed text-slate-500">
                    Chỉ bật sau khi cài SSL qua SSH và kiểm tra/reload Nginx thành công; sau đó Nginx chuyển HTTP sang HTTPS bằng mã 301. Nếu cài SSL thất bại, Force HTTPS không được bật. Bỏ chọn sẽ gỡ redirect do Toolkit quản lý; các cấu hình redirect tự thêm khác không bị thay đổi.
                </p>
                <label class="flex items-center gap-2 text-sm text-slate-300">
                    <input name="wordpress_rewrite" type="checkbox" value="1"
                        class="h-4 w-4 rounded border-slate-600 bg-slate-950 text-cyan-400 focus:ring-cyan-400">
                    Cập nhật Rewrite rule cho WordPress
                </label>
                <p class="text-xs leading-relaxed text-slate-500">
                    Khi chọn, cập nhật file URL Rewrite của aaPanel (/www/server/panel/vhost/rewrite/&lt;domain&gt;.conf). Nếu vhost có location / cũ, công cụ chuyển block đó sang file Rewrite và giữ các directive hiện có; bỏ chọn sẽ không thay đổi Rewrite.
                </p>
                <p class="text-xs leading-relaxed text-amber-300">
                    Chỉ dùng cho HTTPS giữa Cloudflare và origin, không được trình duyệt tin cậy trực tiếp. Đảm bảo Cloudflare proxy đang bật và đặt SSL/TLS mode thành Full (strict). Chứng chỉ gồm domain, www và wildcard *.[domain] (subdomain một cấp); thời hạn 15 năm.
                </p>
                <button id="origin-ssl-button" type="submit" <?= $vpsProfiles === [] ? 'disabled' : '' ?>
                    class="rounded-xl bg-cyan-500 px-5 py-3 font-semibold text-slate-950 transition hover:bg-cyan-300 disabled:cursor-not-allowed disabled:opacity-50">
                    Tạo và cài Origin Certificate cho website
                </button>
                <div id="origin-ssl-result" class="hidden rounded-xl border p-4 text-sm" role="status" aria-live="polite"></div>
            </form>
        </section>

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
        const scanForm = document.getElementById('scan-form');
        const scanButton = document.getElementById('scan-button');
        const scanResult = document.getElementById('scan-result');
        const originSslForm = document.getElementById('origin-ssl-form');
        const originSslButton = document.getElementById('origin-ssl-button');
        const originSslResult = document.getElementById('origin-ssl-result');
        const migrateForm = document.getElementById('migrate-form');
        const migrateButton = document.getElementById('migrate-button');
        const migrateResult = document.getElementById('migrate-result');
        const updateCoreForm = document.getElementById('update-core-form');
        const updateVpsId = document.getElementById('update-vps-id');
        const discoverUpdateSitesButton = document.getElementById('discover-update-sites-button');
        const updateSitePath = document.getElementById('update-site-path');
        const checkCoreButton = document.getElementById('check-core-button');
        const runCoreUpdateButton = document.getElementById('run-core-update-button');
        const updateTargetVersion = document.getElementById('update-target-version');
        const updateCoreResult = document.getElementById('update-core-result');
        const wpCronVpsId = document.getElementById('wp-cron-vps-id');
        const discoverWpCronSitesButton = document.getElementById('discover-wp-cron-sites-button');
        const wpCronSitePath = document.getElementById('wp-cron-site-path');
        const checkWpCronButton = document.getElementById('check-wp-cron-button');
        const disableWpCronButton = document.getElementById('disable-wp-cron-button');
        const enableWpCronButton = document.getElementById('enable-wp-cron-button');
        const wpCronResult = document.getElementById('wp-cron-result');
        scanForm.addEventListener('submit', (event) => {
            event.preventDefault();
            runSiteScan();
        });
        originSslForm.addEventListener('submit', (event) => {
            event.preventDefault();
            installOriginCertificate();
        });
        migrateForm.addEventListener('submit', (event) => {
            event.preventDefault();
            migrateSite();
        });
        discoverUpdateSitesButton.addEventListener('click', discoverUpdateSites);
        checkCoreButton.addEventListener('click', checkCoreUpdates);
        updateCoreForm.addEventListener('submit', (event) => {
            event.preventDefault();
            updateWordPressCore();
        });
        updateVpsId.addEventListener('change', () => {
            updateSitePath.replaceChildren(new Option('Hãy tìm website trước', ''));
            updateSitePath.disabled = true;
            checkCoreButton.disabled = true;
            runCoreUpdateButton.disabled = true;
        });
        updateSitePath.addEventListener('change', () => {
            const enabled = updateSitePath.value !== '';
            checkCoreButton.disabled = !enabled;
            runCoreUpdateButton.disabled = !enabled;
        });
        discoverWpCronSitesButton.addEventListener('click', discoverWpCronSites);
        checkWpCronButton.addEventListener('click', checkWpCronStatus);
        disableWpCronButton.addEventListener('click', () => setWpCronDisabled(true));
        enableWpCronButton.addEventListener('click', () => setWpCronDisabled(false));
        wpCronVpsId.addEventListener('change', resetWpCronSites);
        wpCronSitePath.addEventListener('change', () => {
            const enabled = getSelectedWpCronSites().length > 0;
            wpCronResult.classList.add('hidden');
            checkWpCronButton.disabled = !enabled;
            disableWpCronButton.disabled = !enabled;
            enableWpCronButton.disabled = !enabled;
        });

        async function updateApiRequest(payload) {
            const response = await fetch('api/update-core.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content
                },
                body: JSON.stringify(payload)
            });
            const result = await response.json();
            if (!response.ok || result.status === 'error') {
                throw new Error(result.message || `Yêu cầu thất bại (HTTP ${response.status}).`);
            }
            return result;
        }

        async function discoverUpdateSites() {
            if (!updateVpsId.value) {
                updateCoreResult.textContent = 'Hãy chọn VPS trước.';
                updateCoreResult.className = 'rounded-xl border border-amber-800 bg-slate-950 p-4 text-sm text-amber-300';
                updateCoreResult.classList.remove('hidden');
                return;
            }

            discoverUpdateSitesButton.disabled = true;
            updateCoreResult.textContent = 'Đang tìm website WordPress trên VPS...';
            updateCoreResult.className = 'rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm text-slate-300';
            updateCoreResult.classList.remove('hidden');

            try {
                const result = await updateApiRequest({
                    action: 'discover',
                    vps_id: updateVpsId.value
                });
                updateSitePath.replaceChildren();
                if (result.sites.length === 0) {
                    updateSitePath.add(new Option('Không tìm thấy website', ''));
                    updateSitePath.disabled = true;
                    checkCoreButton.disabled = true;
                    runCoreUpdateButton.disabled = true;
                    throw new Error(result.message);
                }
                updateSitePath.disabled = false;
                updateSitePath.add(new Option('Chọn website', ''));
                for (const site of result.sites) {
                    updateSitePath.add(new Option(site, site));
                }
                updateCoreResult.textContent = result.message;
            } catch (error) {
                updateCoreResult.textContent = error.message;
                updateCoreResult.className = 'rounded-xl border border-rose-800 bg-slate-950 p-4 text-sm text-rose-300';
            } finally {
                discoverUpdateSitesButton.disabled = false;
            }
        }

        async function checkCoreUpdates() {
            if (!updateVpsId.value || !updateSitePath.value) return;
            checkCoreButton.disabled = true;
            updateCoreResult.textContent = 'Đang kiểm tra phiên bản WordPress...';
            updateCoreResult.className = 'rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm text-slate-300';
            updateCoreResult.classList.remove('hidden');

            try {
                const result = await updateApiRequest({
                    action: 'status',
                    vps_id: updateVpsId.value,
                    site: updateSitePath.value
                });
                if (result.available_updates.length === 0) {
                    updateCoreResult.textContent = `Đang dùng WordPress ${result.current_version}. Không có bản cập nhật mới.`;
                    updateCoreResult.className = 'rounded-xl border border-emerald-800 bg-slate-950 p-4 text-sm text-emerald-300';
                } else {
                    const lines = result.available_updates.map((update) =>
                        `${update.package || 'WordPress'} ${update.version || ''} (${update.status || 'available'})`
                    );
                    updateCoreResult.textContent = `Phiên bản hiện tại: ${result.current_version}\nBản cập nhật có sẵn:\n${lines.join('\n')}`;
                    updateCoreResult.className = 'rounded-xl border border-amber-800 bg-slate-950 p-4 text-sm text-amber-300';
                }
            } catch (error) {
                updateCoreResult.textContent = error.message;
                updateCoreResult.className = 'rounded-xl border border-rose-800 bg-slate-950 p-4 text-sm text-rose-300';
            } finally {
                checkCoreButton.disabled = false;
            }
        }

        async function updateWordPressCore() {
            if (!updateVpsId.value || !updateSitePath.value) return;
            const targetLabel = updateTargetVersion.value.trim()
                ? `phiên bản ${updateTargetVersion.value.trim()}`
                : 'phiên bản mới nhất';
            if (!window.confirm(`Bạn có chắc muốn cập nhật WordPress tại ${updateSitePath.value} lên ${targetLabel}?`)) {
                return;
            }
            runCoreUpdateButton.disabled = true;
            updateCoreResult.textContent = 'Đang cập nhật WordPress bằng WP-CLI...';
            updateCoreResult.className = 'rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm text-slate-300';
            updateCoreResult.classList.remove('hidden');

            try {
                const payload = {
                    action: 'update',
                    vps_id: updateVpsId.value,
                    site: updateSitePath.value,
                    target_version: updateTargetVersion.value.trim() || null
                };
                const result = await updateApiRequest(payload);
                updateCoreResult.textContent = `${result.message}${result.command_output ? `\n\n${result.command_output}` : ''}`;
                updateCoreResult.className = result.changed
                    ? 'rounded-xl border border-emerald-800 bg-slate-950 p-4 text-sm text-emerald-300'
                    : 'rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm text-slate-300';
            } catch (error) {
                updateCoreResult.textContent = error.message;
                updateCoreResult.className = 'rounded-xl border border-rose-800 bg-slate-950 p-4 text-sm text-rose-300';
            } finally {
                runCoreUpdateButton.disabled = false;
            }
        }

        function resetWpCronSites() {
            wpCronSitePath.replaceChildren(new Option('Hãy tìm website trước', '', true, true));
            wpCronSitePath.disabled = true;
            checkWpCronButton.disabled = true;
            disableWpCronButton.disabled = true;
            enableWpCronButton.disabled = true;
            wpCronResult.classList.add('hidden');
        }

        function getSelectedWpCronSites() {
            return Array.from(wpCronSitePath.selectedOptions)
                .map((option) => option.value)
                .filter((site) => site !== '');
        }

        async function wpCronApiRequest(payload) {
            const response = await fetch('api/wp-cron.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content
                },
                body: JSON.stringify(payload)
            });
            const result = await response.json();
            if (!response.ok || result.status === 'error') {
                throw new Error(result.message || `Yêu cầu thất bại (HTTP ${response.status}).`);
            }
            return result;
        }

        async function discoverWpCronSites() {
            if (!wpCronVpsId.value) {
                wpCronResult.textContent = 'Hãy chọn VPS trước.';
                wpCronResult.className = 'rounded-xl border border-amber-800 bg-slate-950 p-4 text-sm text-amber-300';
                wpCronResult.classList.remove('hidden');
                return;
            }

            discoverWpCronSitesButton.disabled = true;
            resetWpCronSites();
            wpCronResult.textContent = 'Đang tìm website WordPress trên VPS...';
            wpCronResult.className = 'rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm text-slate-300';
            wpCronResult.classList.remove('hidden');
            try {
                const result = await wpCronApiRequest({
                    action: 'discover',
                    vps_id: wpCronVpsId.value
                });
                wpCronSitePath.replaceChildren();
                if (result.sites.length === 0) {
                    wpCronSitePath.add(new Option('Không tìm thấy website', '', true, true));
                    wpCronSitePath.disabled = true;
                    throw new Error(result.message);
                }
                wpCronSitePath.disabled = false;
                for (const site of result.sites) {
                    wpCronSitePath.add(new Option(site, site));
                }
                wpCronResult.textContent = result.message;
                wpCronResult.className = 'rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm text-slate-300';
            } catch (error) {
                wpCronResult.textContent = error.message;
                wpCronResult.className = 'rounded-xl border border-rose-800 bg-slate-950 p-4 text-sm text-rose-300';
            } finally {
                discoverWpCronSitesButton.disabled = false;
            }
        }

        function createWpCronProgress(total) {
            wpCronResult.replaceChildren();
            const summary = document.createElement('p');
            summary.className = 'font-semibold text-cyan-300';
            summary.textContent = `Đang xử lý 0/${total}: 0 thành công, 0 lỗi.`;
            const progress = document.createElement('progress');
            progress.className = 'mt-2 h-2 w-full accent-cyan-400';
            progress.max = total;
            progress.value = 0;
            progress.setAttribute('aria-label', `Tiến độ xử lý WP-Cron: 0/${total}`);
            const siteResults = document.createElement('div');
            siteResults.className = 'mt-3 space-y-2';
            wpCronResult.className = 'rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm';
            wpCronResult.classList.remove('hidden');
            wpCronResult.append(summary, progress);
            wpCronResult.append(siteResults);
            return {summary, progress, siteResults};
        }

        function appendWpCronResult(progressView, item, state, total) {
            state.completed++;
            if (item.status === 'error') {
                state.failed++;
            } else {
                state.succeeded++;
            }
            progressView.summary.textContent = state.completed === total
                ? `Hoàn tất ${state.completed}/${total}: ${state.succeeded} thành công, ${state.failed} lỗi.`
                : `Đang xử lý ${state.completed}/${total}: ${state.succeeded} thành công, ${state.failed} lỗi.`;
            progressView.summary.className = `font-semibold ${state.failed > 0 ? 'text-amber-300' : 'text-cyan-300'}`;
            progressView.progress.value = state.completed;
            progressView.progress.setAttribute('aria-label', `Tiến độ xử lý WP-Cron: ${state.completed}/${total}`);
            wpCronResult.className = state.failed > 0
                ? 'rounded-xl border border-amber-800 bg-slate-950 p-4 text-sm'
                : 'rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm';
            const card = document.createElement('article');
            card.className = item.status === 'error'
                ? 'rounded-lg border border-rose-800 bg-slate-900 p-3 text-rose-300'
                : 'rounded-lg border border-slate-700 bg-slate-900 p-3 text-slate-300';
            const siteName = document.createElement('p');
            siteName.className = 'break-all font-semibold';
            siteName.textContent = item.site;
            const siteMessage = document.createElement('p');
            siteMessage.className = 'mt-1';
            siteMessage.textContent = item.message;
            card.append(siteName, siteMessage);
            progressView.siteResults.append(card);
        }

        async function processWpCronSites(action, sites, disabled = null) {
            const concurrency = Math.min(5, sites.length);
            const progressView = createWpCronProgress(sites.length);
            const state = {completed: 0, succeeded: 0, failed: 0};
            let nextIndex = 0;

            const worker = async () => {
                while (nextIndex < sites.length) {
                    const index = nextIndex++;
                    let item;
                    try {
                        const payload = {
                            action,
                            vps_id: wpCronVpsId.value,
                            sites: [sites[index]]
                        };
                        if (action === 'set') {
                            payload.disabled = disabled;
                        }
                        const response = await wpCronApiRequest(payload);
                        const resultItem = response.results && response.results[0];
                        if (!resultItem) {
                            throw new Error('The server returned no result for this website.');
                        }
                        item = resultItem;
                    } catch (error) {
                        item = {
                            site: sites[index],
                            status: 'error',
                            message: error.message
                        };
                    }
                    appendWpCronResult(progressView, item, state, sites.length);
                }
            };

            await Promise.all(Array.from({length: concurrency}, () => worker()));
        }

        async function checkWpCronStatus() {
            const sites = getSelectedWpCronSites();
            if (!wpCronVpsId.value || sites.length === 0) return;
            checkWpCronButton.disabled = true;
            disableWpCronButton.disabled = true;
            enableWpCronButton.disabled = true;
            wpCronResult.className = 'rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm text-slate-300';
            wpCronResult.classList.remove('hidden');
            try {
                await processWpCronSites('status', sites);
            } catch (error) {
                wpCronResult.textContent = error.message;
                wpCronResult.className = 'rounded-xl border border-rose-800 bg-slate-950 p-4 text-sm text-rose-300';
            } finally {
                checkWpCronButton.disabled = false;
                const enabled = getSelectedWpCronSites().length > 0;
                disableWpCronButton.disabled = !enabled;
                enableWpCronButton.disabled = !enabled;
            }
        }

        async function setWpCronDisabled(disabled) {
            const sites = getSelectedWpCronSites();
            if (!wpCronVpsId.value || sites.length === 0) return;
            const changeLabel = disabled ? 'vô hiệu hóa' : 'bật lại';
            if (!window.confirm(`Bạn có chắc muốn ${changeLabel} WP-Cron cho ${sites.length} website đã chọn?`)) {
                return;
            }

            checkWpCronButton.disabled = true;
            disableWpCronButton.disabled = true;
            enableWpCronButton.disabled = true;
            wpCronResult.className = 'rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm text-slate-300';
            wpCronResult.classList.remove('hidden');
            try {
                await processWpCronSites('set', sites, disabled);
            } catch (error) {
                wpCronResult.textContent = error.message;
                wpCronResult.className = 'rounded-xl border border-rose-800 bg-slate-950 p-4 text-sm text-rose-300';
            } finally {
                checkWpCronButton.disabled = false;
                const enabled = getSelectedWpCronSites().length > 0;
                disableWpCronButton.disabled = !enabled;
                enableWpCronButton.disabled = !enabled;
            }
        }

        async function migrateSite() {
            migrateButton.disabled = true;
            migrateResult.className = 'whitespace-pre-line rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm text-slate-300';
            migrateResult.textContent = 'Đang sao lưu, truyền dữ liệu và import WordPress sang VPS đích...';
            migrateResult.classList.remove('hidden');

            try {
                const payload = Object.fromEntries(new FormData(migrateForm).entries());
                if (payload.source_vps_id === payload.destination_vps_id
                    && payload.source_domain === payload.destination_domain) {
                    throw new Error('VPS nguồn và domain nguồn trùng VPS/domain đích. Hãy nhập website đích khác hoặc một VPS khác.');
                }
                const response = await fetch('api/migrate.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content
                    },
                    body: JSON.stringify(payload)
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.error || `Yêu cầu thất bại (HTTP ${response.status}).`);
                }
                migrateResult.className = 'whitespace-pre-line rounded-xl border border-emerald-700 bg-emerald-950/50 p-4 text-sm text-emerald-300';
                migrateResult.textContent = `✓ ${result.message}
Nguồn: ${result.result.source_domain}
Đích: ${result.result.destination_domain}
Document root: ${result.result.destination_path}
Database: ${result.result.database_name}`;
            } catch (error) {
                migrateResult.className = 'whitespace-pre-line rounded-xl border border-rose-700 bg-rose-950/50 p-4 text-sm text-rose-300';
                migrateResult.textContent = `Không thể migration: ${error.message}`;
            } finally {
                migrateButton.disabled = false;
            }
        }

        async function installOriginCertificate() {
            originSslButton.disabled = true;
            originSslResult.className = 'rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm text-slate-300';
            originSslResult.textContent = 'Đang cấp chứng chỉ và cài lần lượt cho các website...';
            originSslResult.classList.remove('hidden');

            try {
                const payload = Object.fromEntries(new FormData(originSslForm).entries());
                const response = await fetch('api/install-origin-ssl.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content
                    },
                    body: JSON.stringify(payload)
                });
                const result = await response.json();
                if (!Array.isArray(result.results) || result.results.length === 0) {
                    throw new Error(result.error || `Yêu cầu thất bại (HTTP ${response.status}).`);
                }

                const successfulSites = result.results.filter((site) => site.success).length;
                originSslResult.className = result.success
                    ? 'whitespace-pre-line rounded-xl border border-emerald-700 bg-emerald-950/50 p-4 text-sm text-emerald-300'
                    : successfulSites > 0
                        ? 'whitespace-pre-line rounded-xl border border-amber-700 bg-amber-950/50 p-4 text-sm text-amber-300'
                        : 'whitespace-pre-line rounded-xl border border-rose-700 bg-rose-950/50 p-4 text-sm text-rose-300';
                const siteResults = result.results.map((site) => {
                    if (!site.success) {
                        return `✗ ${site.domain}: ${site.error || 'Không rõ lỗi.'}`;
                    }

                    const rewriteDetails = site.files.rewrite_path
                        ? `; URL Rewrite ${site.files.rewrite_path}${site.files.rewrite_backup_path ? `; backup Rewrite ${site.files.rewrite_backup_path}` : ''}`
                        : '';
                    const metadataStatus = site.files.aapanel_metadata_synced
                        ? 'metadata aaPanel đã đồng bộ'
                        : 'đã bỏ qua đồng bộ metadata aaPanel';
                    return `✓ ${site.domain}: SSL đã cài qua SSH; ${metadataStatus}; hết hạn ${site.expires_on || 'xem trong Cloudflare'}; certificate ${site.files.certificate_path}; backup ${site.files.config_backup_path}${rewriteDetails}.${site.warning ? ` Cảnh báo: ${site.warning}` : ''}`;
                });
                if (result.token_save_error) {
                    siteResults.push(`Không lưu được Cloudflare API Token: ${result.token_save_error}`);
                }
                originSslResult.textContent = [result.message, ...siteResults].join('\n');
            } catch (error) {
                originSslResult.className = 'rounded-xl border border-rose-700 bg-rose-950/50 p-4 text-sm text-rose-300';
                originSslResult.textContent = `Không thể hoàn tất yêu cầu Origin Certificate: ${error.message}`;
            } finally {
                originSslForm.elements.cloudflare_api_token.value = '';
                originSslButton.disabled = false;
            }
        }

        async function runSiteScan() {
            const outputContainer = scanResult;
            scanButton.disabled = true;
            outputContainer.replaceChildren();
            outputContainer.classList.remove('hidden');
            outputContainer.className = 'space-y-3 rounded-xl border border-slate-700 bg-slate-950 p-4 text-sm text-slate-300';
            const summary = document.createElement('p');
            summary.textContent = 'Đang tìm website WordPress trên các VPS đã chọn...';
            outputContainer.append(summary);

            try {
                const vpsSelect = scanForm.querySelector('select[name="vps_ids[]"]');
                const selectedVps = Array.from(vpsSelect.selectedOptions).map((option) => ({
                    id: option.value,
                    label: option.textContent.trim()
                }));
                if (selectedVps.length === 0) {
                    throw new Error('Hãy chọn ít nhất một VPS để quét.');
                }
                const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
                const sites = [];
                let discoveryErrors = 0;
                for (const vps of selectedVps) {
                    const group = document.createElement('section');
                    group.className = 'space-y-2 rounded-lg border border-slate-700 bg-slate-900 p-3';
                    const heading = document.createElement('h3');
                    heading.className = 'font-semibold text-cyan-300';
                    heading.textContent = `VPS: ${vps.label}`;
                    const groupStatus = document.createElement('p');
                    groupStatus.className = 'text-slate-400';
                    groupStatus.textContent = 'Đang tìm website WordPress...';
                    const progressLabel = document.createElement('p');
                    progressLabel.className = 'text-sm text-slate-400';
                    progressLabel.textContent = 'Tiến độ quét: đang tìm website...';
                    const progressBar = document.createElement('progress');
                    progressBar.className = 'h-2 w-full accent-cyan-400';
                    progressBar.max = 1;
                    progressBar.value = 0;
                    progressBar.setAttribute('aria-label', `Tiến độ quét VPS ${vps.label}`);
                    const groupResults = document.createElement('div');
                    groupResults.className = 'space-y-2';
                    group.append(heading, groupStatus, progressLabel, progressBar, groupResults);
                    outputContainer.append(group);

                    try {
                        const discoveryResponse = await fetch('api/scan-core.php', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-Token': csrfToken
                            },
                            body: JSON.stringify({action: 'discover', vps_id: vps.id})
                        });
                        const discovery = await discoveryResponse.json();
                        if (!discoveryResponse.ok || discovery.status === 'error') {
                            throw new Error(discovery.message || `Không thể tìm website (HTTP ${discoveryResponse.status}).`);
                        }

                        const vpsSites = discovery.sites || [];
                        groupStatus.textContent = vpsSites.length > 0
                            ? `Tìm thấy ${vpsSites.length} website WordPress.`
                            : (discovery.message || 'Không tìm thấy website WordPress.');
                        if (vpsSites.length === 0) {
                            groupStatus.className = 'text-amber-300';
                            progressLabel.textContent = 'Tiến độ quét: không có website để quét.';
                            progressBar.hidden = true;
                        } else {
                            progressBar.max = vpsSites.length;
                            progressLabel.textContent = `Tiến độ quét: 0/${vpsSites.length} website`;
                            const progress = {
                                completed: 0,
                                total: vpsSites.length,
                                clean: 0,
                                label: progressLabel,
                                bar: progressBar,
                                resultContainer: groupResults
                            };
                            for (const site of vpsSites) {
                                sites.push({
                                    site,
                                    vpsId: vps.id,
                                    resultContainer: groupResults,
                                    progress
                                });
                            }
                        }
                    } catch (error) {
                        discoveryErrors++;
                        groupStatus.className = 'text-rose-300';
                        groupStatus.textContent = `Không thể tìm website: ${error.message}`;
                        progressLabel.textContent = 'Tiến độ quét: chưa bắt đầu do lỗi tìm website.';
                        progressBar.hidden = true;
                    }
                }

                if (sites.length === 0) {
                    summary.textContent = discoveryErrors > 0
                        ? `Không tìm thấy website; ${discoveryErrors}/${selectedVps.length} VPS gặp lỗi khi tìm site.`
                        : `Không tìm thấy website WordPress trên ${selectedVps.length} VPS đã chọn.`;
                    return;
                }

                const concurrency = 3;
                let nextIndex = 0;
                let completed = 0;
                const totals = {clean: 0, issues: 0, error: 0};
                summary.textContent = `Tìm thấy ${sites.length} website trên ${selectedVps.length} VPS. Đang quét tối đa ${concurrency} site cùng lúc...`;

                const appendSiteResult = (site, resultContainer) => {
                    const statusClasses = {
                        clean: 'border-emerald-800 text-emerald-300',
                        issues: 'border-amber-800 text-amber-300',
                        error: 'border-rose-800 text-rose-300'
                    };
                    const card = document.createElement('article');
                    const cardStatusClass = site.php && site.php.risk_level === 'high'
                        ? 'border-rose-700 text-rose-300'
                        : (statusClasses[site.status] || statusClasses.error);
                    card.className = `rounded-lg border bg-slate-900 p-3 ${cardStatusClass}`;
                    const siteName = document.createElement('p');
                    siteName.className = 'break-all font-semibold';
                    siteName.textContent = site.site;
                    const isHighRisk = site.php && site.php.risk_level === 'high';
                    const resultLabel = document.createElement('p');
                    resultLabel.className = isHighRisk
                        ? 'mt-2 font-bold text-rose-300'
                        : (site.status === 'clean'
                            ? 'mt-2 font-semibold text-emerald-300'
                            : (site.status === 'issues'
                                ? 'mt-2 font-semibold text-amber-300'
                                : 'mt-2 font-semibold text-rose-300'));
                    resultLabel.textContent = isHighRisk
                        ? 'Kết quả kiểm tra: NGUY CƠ CAO'
                        : (site.status === 'clean'
                            ? 'Kết quả kiểm tra: SẠCH'
                            : (site.status === 'issues'
                                ? 'Kết quả kiểm tra: CẦN KIỂM TRA'
                                : 'Kết quả kiểm tra: LỖI'));
                    const siteStatus = document.createElement('p');
                    siteStatus.className = 'mt-1';
                    siteStatus.textContent = site.message;
                    card.append(siteName, resultLabel, siteStatus);
                    if (site.php) {
                        const phpStatus = document.createElement('p');
                        phpStatus.className = `mt-2 ${site.php.risk_level === 'high' ? 'font-bold text-rose-300' : ''}`;
                        phpStatus.textContent = `File PHP: ${site.php.message}`;
                        card.append(phpStatus);
                        if (site.php.structure) {
                            const rootIndexStatus = document.createElement('p');
                            rootIndexStatus.className = 'mt-2';
                            const rootTypes = site.php.structure.root_index_types || [];
                            rootIndexStatus.textContent = site.php.structure.root_index_exists
                                ? (rootTypes.length > 0
                                    ? `index.php gốc: phát hiện dấu hiệu ${rootTypes.join(', ')}`
                                    : 'index.php gốc: không phát hiện dấu hiệu bất thường')
                                : 'index.php gốc: không tìm thấy file';
                            card.append(rootIndexStatus);

                            const imagesStatus = document.createElement('p');
                            imagesStatus.className = `mt-1 ${site.php.structure.root_images_directory_exists ? 'font-bold text-rose-300' : 'text-slate-400'}`;
                            imagesStatus.textContent = site.php.structure.root_images_directory_exists
                                ? 'NGUY CƠ CAO: phát hiện thư mục images ở thư mục gốc'
                                : 'Không phát hiện thư mục images ở thư mục gốc';
                            card.append(imagesStatus);
                        }
                    }
                    if (site.php && site.php.findings) {
                        const typeLabels = {
                            phar: 'PHAR/archive marker',
                            encoder: 'Dấu hiệu PHP encoder',
                            obfuscation: 'Dấu hiệu obfuscation'
                        };
                        for (const finding of site.php.findings) {
                            const findingLine = document.createElement('p');
                            findingLine.className = 'mt-2 break-all font-mono text-xs text-amber-200';
                            findingLine.textContent = `${finding.file} — ${finding.types.map((type) => typeLabels[type] || type).join(', ')}`;
                            card.append(findingLine);
                        }
                    }
                    resultContainer.append(card);
                };

                const scanNextSite = async () => {
                    while (nextIndex < sites.length) {
                        const site = sites[nextIndex++];
                        let result;
                        try {
                            const response = await fetch('api/scan-core.php', {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'X-CSRF-Token': csrfToken
                                },
                                body: JSON.stringify({action: 'scan_all', vps_id: site.vpsId, site: site.site})
                            });
                            result = await response.json();
                            if (!response.ok && result.status !== 'error') {
                                result = {
                                    site: site.site,
                                    status: 'error',
                                    message: `Yêu cầu thất bại (HTTP ${response.status}).`
                                };
                            } else if (!result.site) {
                                result.site = site.site;
                            }
                        } catch (error) {
                            result = {site: site.site, status: 'error', message: error.message};
                        }

                        completed++;
                        const resultStatus = ['clean', 'issues', 'error'].includes(result.status)
                            ? result.status
                            : 'error';
                        result.status = resultStatus;
                        totals[resultStatus]++;
                        if (resultStatus === 'clean') {
                            site.progress.clean++;
                        } else {
                            appendSiteResult(result, site.resultContainer);
                        }
                        site.progress.completed++;
                        site.progress.bar.value = site.progress.completed;
                        site.progress.label.textContent = `Tiến độ quét: ${site.progress.completed}/${site.progress.total} website${site.progress.completed === site.progress.total ? ' (hoàn tất)' : ''}`;
                        if (site.progress.completed === site.progress.total && site.progress.clean > 0) {
                            const hiddenCleanSummary = document.createElement('p');
                            hiddenCleanSummary.className = 'text-xs text-slate-400';
                            hiddenCleanSummary.textContent = site.progress.clean === site.progress.total
                                ? `Không có website nguy cơ hoặc lỗi; đã ẩn ${site.progress.clean} website sạch.`
                                : `Đã ẩn ${site.progress.clean} website sạch.`;
                            site.progress.resultContainer.append(hiddenCleanSummary);
                        }
                        summary.textContent = `Đã quét ${completed}/${sites.length} website trên ${selectedVps.length} VPS (tối đa ${concurrency} site cùng lúc).`;
                    }
                };

                await Promise.all(Array.from(
                    {length: Math.min(concurrency, sites.length)},
                    () => scanNextSite()
                ));
                summary.textContent = `Hoàn tất ${completed} website trên ${selectedVps.length} VPS: ${totals.issues} cần kiểm tra, ${totals.error} lỗi, ${totals.clean} sạch (đã ẩn)${discoveryErrors > 0 ? `; ${discoveryErrors} VPS lỗi khi tìm site` : ''}.`;
            } catch (error) {
                outputContainer.className = 'space-y-3 rounded-xl border border-rose-700 bg-rose-950/50 p-4 text-sm text-rose-300';
                outputContainer.textContent = `Không thể hoàn tất quét: ${error.message}`;
            } finally {
                scanButton.disabled = false;
            }
        }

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
