<?php

declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

use phpseclib3\Net\SSH2;

require_once __DIR__ . '/VpsCronManager.php';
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

if (empty($_SESSION['vps_cron_csrf'])) {
    $_SESSION['vps_cron_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$authenticated = !empty($_SESSION['vps_cron_authenticated'])
    && (int) ($_SESSION['vps_cron_authenticated_at'] ?? 0) > time() - 3600;
if (!$authenticated) {
    unset($_SESSION['vps_cron_authenticated'], $_SESSION['vps_cron_authenticated_at']);
}

function cronManagerEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function cronManagerLoadVpsList(string $file): array
{
    if (!is_file($file) || !is_readable($file)) {
        throw new RuntimeException('Không tìm thấy hoặc không đọc được vps.json.');
    }

    $contents = file_get_contents($file);
    if (!is_string($contents)) {
        throw new RuntimeException('Không thể đọc vps.json.');
    }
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

function cronManagerConnect(array $vps): SSH2
{
    if (!class_exists(SSH2::class)) {
        throw new RuntimeException('Thiếu phpseclib. Hãy cài dependencies của Composer.');
    }

    $host = trim((string) ($vps['ip'] ?? ''));
    $username = trim((string) ($vps['username'] ?? ''));
    $password = (string) ($vps['password'] ?? '');
    $port = (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22);
    $validHost = filter_var($host, FILTER_VALIDATE_IP) !== false
        || preg_match('/^(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/D', $host) === 1;

    if (!$validHost || $username === '' || $password === '' || $port < 1 || $port > 65535) {
        throw new RuntimeException('VPS thiếu IP/hostname, username, password SSH hợp lệ hoặc port hợp lệ.');
    }

    $ssh = new SSH2($host, $port, 10);
    $ssh->setTimeout(15);
    if (!\SshAuthPause::login($ssh, $username, $password, 'cron_manager')) {
        throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại với VPS đã chọn.'));
    }

    return $ssh;
}

function cronManagerReadRemoteCrontab(SSH2 $ssh): string
{
    $command = "if ! command -v crontab >/dev/null 2>&1; then printf '__CRONTAB_UNAVAILABLE__\\n'; exit 0; fi; "
        . "crontab -l 2>&1; cron_status=$?; printf '\\n__CRONTAB_EXIT__=%s\\n' \"\$cron_status\"";
    $output = $ssh->exec($command);
    if (!is_string($output)) {
        throw new RuntimeException('Không nhận được kết quả crontab qua SSH.');
    }
    if (strpos($output, '__CRONTAB_UNAVAILABLE__') !== false) {
        throw new RuntimeException('VPS không có lệnh crontab.');
    }
    if (!preg_match('/(?:^|\n)__CRONTAB_EXIT__=(\d+)\s*$/', $output, $matches, PREG_OFFSET_CAPTURE)) {
        throw new RuntimeException('Không đọc được trạng thái lệnh crontab trên VPS.');
    }

    $exitCode = (int) $matches[1][0];
    $crontabOutput = substr($output, 0, $matches[0][1]);
    $crontabOutput = preg_replace('/\r?\n$/', '', $crontabOutput);
    $crontabOutput = is_string($crontabOutput) ? $crontabOutput : '';
    $normalized = VpsCronManager::normalizeCrontab($crontabOutput);

    if ($exitCode === 0) {
        return $normalized;
    }
    if ($exitCode === 1 && (trim($normalized) === ''
        || preg_match('/^no crontab for /i', trim($normalized)) === 1)) {
        return '';
    }

    throw new RuntimeException('Không thể đọc crontab: ' . trim($normalized));
}

function cronManagerWriteRemoteCrontab(SSH2 $ssh, string $crontab): void
{
    if (strlen($crontab) > 1024 * 1024) {
        throw new RuntimeException('Crontab vượt quá kích thước cho phép.');
    }

    $encoded = base64_encode($crontab);
    $command = "printf '%s' '" . $encoded . "' | base64 -d | crontab - "
        . "&& printf '\\n__CRONTAB_WRITE_OK__\\n' "
        . "|| printf '\\n__CRONTAB_WRITE_FAILED__\\n'";
    $output = $ssh->exec($command);
    if (!is_string($output) || strpos($output, '__CRONTAB_WRITE_OK__') === false) {
        throw new RuntimeException('Không thể lưu crontab mới lên VPS.');
    }
}

function cronManagerIsValidVpsId(string $vpsId, array $vpsList): bool
{
    return $vpsId !== '' && ctype_digit($vpsId) && array_key_exists((int) $vpsId, $vpsList);
}

$vpsList = [];
$selectedVpsId = '';
$jobs = [];
$snapshotHash = '';
$message = '';
$error = '';
$authenticated = $authenticated && $passwordConfigured && ($isHttps || $isLoopback);
$secureConnection = $isHttps || $isLoopback;

try {
    $vpsList = cronManagerLoadVpsList(__DIR__ . '/vps.json');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedVpsId = (string) ($_POST['vps_id'] ?? '');

    if (!$passwordConfigured) {
        $error = 'Công cụ chưa bật. Hãy cấu hình VPS_DNS_TOOL_PASSWORD dài ít nhất 16 ký tự cho PHP.';
    } elseif (!$secureConnection) {
        $error = 'Hãy truy cập bằng HTTPS trước khi đăng nhập hoặc quản lý cron.';
    } elseif (!hash_equals((string) $_SESSION['vps_cron_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'login') {
            $submittedPassword = (string) ($_POST['password'] ?? '');
            $lockoutUntil = (int) ($_SESSION['vps_cron_lockout_until'] ?? 0);
            if ($lockoutUntil > time()) {
                $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
            } elseif (!hash_equals($toolPassword, $submittedPassword)) {
                usleep(500000);
                $attempts = (int) ($_SESSION['vps_cron_failed_attempts'] ?? 0) + 1;
                $_SESSION['vps_cron_failed_attempts'] = $attempts;
                if ($attempts >= 5) {
                    $_SESSION['vps_cron_lockout_until'] = time() + 900;
                    unset($_SESSION['vps_cron_failed_attempts']);
                    $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
                } else {
                    $error = 'Mật khẩu không đúng.';
                }
            } else {
                session_regenerate_id(true);
                $_SESSION['vps_cron_authenticated'] = true;
                $_SESSION['vps_cron_authenticated_at'] = time();
                $_SESSION['vps_cron_csrf'] = bin2hex(random_bytes(32));
                unset($_SESSION['vps_cron_failed_attempts'], $_SESSION['vps_cron_lockout_until']);
                $authenticated = true;
                $message = 'Đăng nhập thành công.';
            }
        } elseif ($action === 'logout') {
            unset($_SESSION['vps_cron_authenticated'], $_SESSION['vps_cron_authenticated_at']);
            $_SESSION['vps_cron_csrf'] = bin2hex(random_bytes(32));
            $authenticated = false;
            $message = 'Đã đăng xuất.';
        } elseif (!$authenticated) {
            $error = 'Vui lòng đăng nhập để quản lý cron job.';
        } elseif (!cronManagerIsValidVpsId($selectedVpsId, $vpsList)) {
            $error = 'Vui lòng chọn VPS hợp lệ.';
        } elseif (!in_array($action, ['load', 'delete_selected', 'delete_all'], true)) {
            $error = 'Thao tác không hợp lệ.';
        } else {
            // Nhả khóa session trước khi chạy lâu, nếu không các trang khác dùng chung session sẽ chờ ở session_start().
            session_write_close();
            try {
                set_time_limit(60);
                $ssh = cronManagerConnect($vpsList[(int) $selectedVpsId]);
                $crontab = cronManagerReadRemoteCrontab($ssh);
                $currentHash = hash('sha256', $crontab);

                if ($action === 'delete_selected' || $action === 'delete_all') {
                    if (!hash_equals($currentHash, (string) ($_POST['snapshot_hash'] ?? ''))) {
                        throw new RuntimeException('Crontab đã thay đổi. Hãy tải lại danh sách trước khi xóa.');
                    }

                    if ($action === 'delete_all'
                        && !hash_equals('DELETE ALL JOBS', (string) ($_POST['confirmation'] ?? ''))) {
                        throw new RuntimeException('Xác nhận xóa toàn bộ không chính xác.');
                    }

                    if ($action === 'delete_all') {
                        $lineNumbers = array_column(VpsCronManager::getJobs($crontab), 'line_number');
                    } else {
                        $postedLineNumbers = $_POST['line_numbers'] ?? [];
                        if (!is_array($postedLineNumbers) || $postedLineNumbers === []) {
                            throw new RuntimeException('Hãy chọn ít nhất một cron job cần xóa.');
                        }
                        $lineNumbers = [];
                        foreach ($postedLineNumbers as $lineNumber) {
                            if (!is_string($lineNumber) || !ctype_digit($lineNumber) || (int) $lineNumber < 1) {
                                throw new RuntimeException('Danh sách cron job được chọn không hợp lệ.');
                            }
                            $lineNumbers[] = (int) $lineNumber;
                        }
                    }

                    if ($lineNumbers === []) {
                        throw new RuntimeException('Crontab không có cron job để xóa.');
                    }

                    $updatedCrontab = VpsCronManager::removeJobs($crontab, $lineNumbers);
                    cronManagerWriteRemoteCrontab($ssh, $updatedCrontab);
                    $crontab = cronManagerReadRemoteCrontab($ssh);
                    $currentHash = hash('sha256', $crontab);
                    $message = count($lineNumbers) === 1
                        ? 'Đã xóa 1 cron job.'
                        : 'Đã xóa ' . count($lineNumbers) . ' cron job.';
                }

                $jobs = VpsCronManager::getJobs($crontab);
                $snapshotHash = $currentHash;
            } catch (Throwable $exception) {
                $error = $exception->getMessage();
            }
        }
    }
}

$currentPage = 'cron_manager';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quản lý Cron Job VPS</title>
    <style>
        .cron-manager-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .cron-manager-card { max-width: 1150px; padding: 24px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .cron-manager-page h1, .cron-manager-page h2, .cron-manager-page p, .cron-manager-page label { color: #fff; }
        .cron-manager-page input, .cron-manager-page select { max-width: 100%; padding: 9px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .cron-manager-page button { margin: 8px 8px 8px 0; padding: 9px 14px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .cron-manager-page button.danger { background: #8c2525; border-color: #e27d7d; }
        .cron-manager-page button:disabled { opacity: .5; cursor: not-allowed; }
        .cron-manager-table { width: 100%; margin-top: 20px; border-collapse: collapse; }
        .cron-manager-table th, .cron-manager-table td { padding: 10px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; }
        .cron-manager-table code { display: block; color: #fff; white-space: pre-wrap; overflow-wrap: anywhere; }
        .cron-manager-note { margin: 16px 0; padding: 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .cron-manager-message { color: #a4ffb2 !important; }
        .cron-manager-error { color: #ff9a9a !important; }
        .cron-manager-actions { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; }
        .cron-manager-actions label { display: block; margin-bottom: 5px; }
        @media (max-width: 768px) {
            .cron-manager-page { margin-left: 0; padding: 20px; }
            .cron-manager-table { display: block; overflow-x: auto; }
        }
    </style>
</head>
<body>
<main class="cron-manager-page">
    <section class="cron-manager-card">
        <h1>Quản lý Cron Job trên VPS</h1>
        <p>Chỉ quản lý crontab của tài khoản SSH đã chọn. Không chỉnh sửa cron hệ thống trong <code>/etc/cron*</code>.</p>
        <div class="cron-manager-note">
            Xóa toàn bộ sẽ xóa các dòng lịch chạy của user trên VPS đã chọn, nhưng giữ biến môi trường và dòng ghi chú.
            Thao tác này không thể tự khôi phục.
        </div>

        <?php if (!$passwordConfigured): ?>
            <p class="cron-manager-error">Công cụ chưa bật. Hãy cấu hình biến môi trường <code>VPS_DNS_TOOL_PASSWORD</code>
                dài tối thiểu 16 ký tự cho PHP, sau đó tải lại trang.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="cron-manager-error">Hãy truy cập trang này bằng HTTPS để bật công cụ. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="cron-manager-error">Không tìm thấy <code>vendor/autoload.php</code>; SSH chưa khả dụng.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= cronManagerEscape((string) $_SESSION['vps_cron_csrf']) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php else: ?>
            <div class="cron-manager-actions">
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= cronManagerEscape((string) $_SESSION['vps_cron_csrf']) ?>">
                    <input type="hidden" name="action" value="load">
                    <label for="vps_id">VPS cần quản lý</label>
                    <select id="vps_id" name="vps_id" required>
                        <option value="">-- Chọn VPS --</option>
                        <?php foreach ($vpsList as $index => $vps): ?>
                            <?php if (is_array($vps) && !empty($vps['ip'])): ?>
                                <?php
                                $displayName = trim((string) ($vps['name'] ?? ''));
                                $displayLabel = ($displayName !== '' ? $displayName . ' - ' : '')
                                    . (string) $vps['ip'] . ' (' . (string) ($vps['username'] ?? 'root') . ')';
                                ?>
                                <option value="<?= (int) $index ?>" <?= $selectedVpsId === (string) $index ? 'selected' : '' ?>>
                                    <?= cronManagerEscape($displayLabel) ?>
                                </option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit">Tải danh sách cron</button>
                </form>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= cronManagerEscape((string) $_SESSION['vps_cron_csrf']) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Đăng xuất</button>
                </form>
            </div>

            <?php if ($selectedVpsId !== '' && $snapshotHash !== ''): ?>
                <form method="post" id="cron-list-form">
                    <input type="hidden" name="csrf_token" value="<?= cronManagerEscape((string) $_SESSION['vps_cron_csrf']) ?>">
                    <input type="hidden" name="vps_id" value="<?= cronManagerEscape($selectedVpsId) ?>">
                    <input type="hidden" name="snapshot_hash" value="<?= cronManagerEscape($snapshotHash) ?>">
                    <table class="cron-manager-table">
                        <thead>
                        <tr>
                            <th><input type="checkbox" id="select-all" aria-label="Chọn tất cả cron job"></th>
                            <th>Dòng</th>
                            <th>Lịch chạy và lệnh</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php if ($jobs === []): ?>
                            <tr><td colspan="3">Không có cron job nào trong crontab của user này.</td></tr>
                        <?php else: ?>
                            <?php foreach ($jobs as $job): ?>
                                <tr>
                                    <td><input type="checkbox" name="line_numbers[]" value="<?= (int) $job['line_number'] ?>"></td>
                                    <td><?= (int) $job['line_number'] ?></td>
                                    <td><code><?= cronManagerEscape($job['command']) ?></code></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                    <?php if ($jobs !== []): ?>
                        <button class="danger" type="submit" name="action" value="delete_selected"
                            onclick="return confirm('Xóa các cron job đã chọn khỏi crontab của VPS này?')">
                            Xóa các mục đã chọn
                        </button>
                        <button class="danger" type="submit" name="action" value="delete_all"
                            onclick="return confirmDeleteAll()">
                            Xóa toàn bộ cron job của user này
                        </button>
                    <?php endif; ?>
                </form>
            <?php elseif ($selectedVpsId !== ''): ?>
                <p>Hãy nhấn “Tải danh sách cron” để kết nối VPS và xem các job hiện có.</p>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($message !== ''): ?>
            <p class="cron-manager-message"><?= cronManagerEscape($message) ?></p>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <p class="cron-manager-error"><?= cronManagerEscape($error) ?></p>
        <?php endif; ?>
    </section>
</main>
<script>
    const selectAll = document.getElementById('select-all');
    if (selectAll) {
        selectAll.addEventListener('change', function () {
            document.querySelectorAll('input[name="line_numbers[]"]').forEach(function (checkbox) {
                checkbox.checked = selectAll.checked;
            });
        });
    }

    function confirmDeleteAll() {
        const confirmation = prompt('Thao tác sẽ xóa tất cả dòng cron job của user trên VPS đã chọn. Nhập DELETE ALL JOBS để xác nhận:');
        if (confirmation !== 'DELETE ALL JOBS') {
            return false;
        }

        const form = document.getElementById('cron-list-form');
        const field = document.createElement('input');
        field.type = 'hidden';
        field.name = 'confirmation';
        field.value = confirmation;
        form.appendChild(field);
        return true;
    }
</script>
</body>
</html>
