<?php
require_once __DIR__ . '/SshAuthPause.php';
session_start();

require_once __DIR__ . '/vendor/autoload.php';

use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;

function loadAaPanelScannerVpsList($file)
{
    if (!is_file($file) || !is_readable($file)) {
        return [];
    }

    $contents = file_get_contents($file);
    if (!is_string($contents)) {
        return [];
    }

    if (strncmp($contents, "\xEF\xBB\xBF", 3) === 0) {
        $contents = substr($contents, 3);
    }

    $servers = json_decode($contents, true);
    return is_array($servers) ? array_values($servers) : [];
}

function quoteAaPanelRemoteArgument($value)
{
    return "'" . str_replace("'", "'\\''", $value) . "'";
}

$vpsList = loadAaPanelScannerVpsList(__DIR__ . '/vps.json');
$availableVpsIds = [];
foreach ($vpsList as $index => $vps) {
    if (is_array($vps)
        && filter_var((string) ($vps['ip'] ?? ''), FILTER_VALIDATE_IP) !== false
        && !empty($vps['username'])
        && !empty($vps['password'])) {
        $availableVpsIds[] = $index;
    }
}
if (!isset($_SESSION['aapanel_scan_csrf'])) {
    $_SESSION['aapanel_scan_csrf'] = bin2hex(random_bytes(32));
}

$selectedVpsId = '';
$baseDirectory = '/www/wwwroot';
$scanOutput = '';
$scanError = '';
$cleanupWarning = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedVpsId = (string) ($_POST['vps_id'] ?? '');
    $baseDirectory = trim((string) ($_POST['base_directory'] ?? '/www/wwwroot'));

    try {
        $submittedToken = (string) ($_POST['csrf_token'] ?? '');
        if (!hash_equals($_SESSION['aapanel_scan_csrf'], $submittedToken)) {
            throw new RuntimeException('Phiên biểu mẫu không hợp lệ. Hãy tải lại trang và thử lại.');
        }
        // Nhả khóa session trước khi chạy lâu, nếu không các trang khác dùng chung session sẽ chờ ở session_start().
        session_write_close();

        if (!ctype_digit($selectedVpsId) || !in_array((int) $selectedVpsId, $availableVpsIds, true)) {
            throw new InvalidArgumentException('Vui lòng chọn VPS hợp lệ trong danh sách.');
        }
        if ($baseDirectory === '' || $baseDirectory === '/' || $baseDirectory[0] !== '/'
            || preg_match('/[\x00-\x1F]/', $baseDirectory)) {
            throw new InvalidArgumentException('Đường dẫn thư mục cần quét phải là đường dẫn tuyệt đối hợp lệ.');
        }

        $vps = $vpsList[(int) $selectedVpsId];
        $host = (string) ($vps['ip'] ?? '');
        $username = (string) ($vps['username'] ?? '');
        $password = (string) ($vps['password'] ?? '');
        $port = (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22);

        if (filter_var($host, FILTER_VALIDATE_IP) === false || $username === '' || $password === '') {
            throw new InvalidArgumentException('VPS được chọn thiếu IP, username hoặc password SSH hợp lệ.');
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Cổng SSH phải nằm trong khoảng 1 đến 65535.');
        }

        $scriptPath = __DIR__ . '/scan_all_aapanel_sites.py';
        if (!is_readable($scriptPath)) {
            throw new RuntimeException('Không tìm thấy hoặc không đọc được scan_all_aapanel_sites.py.');
        }
        $scriptContents = file_get_contents($scriptPath);
        if (!is_string($scriptContents)) {
            throw new RuntimeException('Không đọc được scan_all_aapanel_sites.py trên máy chạy ứng dụng.');
        }

        set_time_limit(0);
        $ssh = new SSH2($host, $port, 15);
        $ssh->setTimeout(1800);
        if (!\SshAuthPause::login($ssh, $username, $password, 'aapanel_site_scanner')) {
            throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại với VPS đã chọn.'));
        }

        $sftp = new SFTP($host, $port, 15);
        if (!\SshAuthPause::login($sftp, $username, $password, 'aapanel_site_scanner')) {
            throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SFTP thất bại với VPS đã chọn.'));
        }

        $remoteScriptPath = '/tmp/aapanel-site-scan-' . bin2hex(random_bytes(12)) . '.py';
        $uploaded = false;
        try {
            if (!$sftp->put($remoteScriptPath, $scriptContents, SFTP::SOURCE_STRING)) {
                throw new RuntimeException('Không thể tải script lên VPS qua SFTP.');
            }
            $uploaded = true;
            if (!$sftp->chmod(0600, $remoteScriptPath)) {
                throw new RuntimeException('Không thể giới hạn quyền đọc file script tạm trên VPS.');
            }

            $command = 'python3 ' . quoteAaPanelRemoteArgument($remoteScriptPath)
                . ' ' . quoteAaPanelRemoteArgument($baseDirectory)
                . ' "$HOME/.aapanel_scan_reports" 2>&1; scan_status=$?; '
                . 'printf "\\n__AAPANEL_SCAN_EXIT__=%s\\n" "$scan_status"; exit "$scan_status"';
            $remoteOutput = $ssh->exec($command);
            if (!is_string($remoteOutput)) {
                throw new RuntimeException('Không nhận được kết quả chạy script từ VPS.');
            }
            if (!preg_match('/__AAPANEL_SCAN_EXIT__=(\d+)\s*$/', trim($remoteOutput), $exitMatch)) {
                throw new RuntimeException(
                    'Không đọc được trạng thái kết thúc từ VPS. Kết quả nhận được: ' . trim($remoteOutput)
                );
            }

            $scanOutput = trim((string) preg_replace(
                '/(?:\r?\n)?__AAPANEL_SCAN_EXIT__=\d+\s*$/',
                '',
                trim($remoteOutput)
            ));
            if ((int) $exitMatch[1] !== 0) {
                throw new RuntimeException('Script kết thúc với lỗi trên VPS.' . ($scanOutput !== '' ? "\n" . $scanOutput : ''));
            }
        } finally {
            if ($uploaded && !$sftp->delete($remoteScriptPath)) {
                $cleanupWarning = 'Không xóa được file script tạm trên VPS: ' . $remoteScriptPath;
            }
        }
    } catch (Throwable $exception) {
        $scanError = $exception->getMessage();
    }
}

$currentPage = 'aapanel_site_scanner';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quét website aaPanel qua SSH</title>
    <style>
        .scanner-page { margin-left: 300px; padding: 32px; color: #00ff88; background: #000; min-height: 100vh; }
        .scanner-card { max-width: 900px; padding: 24px; border: 1px solid #00ff88; border-radius: 12px; background: #050805; }
        .scanner-card label { display: block; margin: 16px 0 6px; }
        .scanner-card input, .scanner-card select { width: 100%; padding: 10px; color: #00ff88; background: #000; border: 1px solid #00ff88; border-radius: 6px; }
        .scanner-card button { margin-top: 20px; padding: 10px 18px; color: #000; background: #00ff88; border: 0; border-radius: 6px; font-weight: bold; cursor: pointer; }
        .scanner-result { margin-top: 20px; padding: 14px; white-space: pre-wrap; overflow-wrap: anywhere; border: 1px solid #00ff88; background: #000; }
        .scanner-error { color: #ff7777; border-color: #ff7777; }
        .scanner-note { color: #b7d7c4; }
        @media (max-width: 768px) { .scanner-page { margin-left: 0; padding: 20px; } }
    </style>
</head>
<body>
<main class="scanner-page">
    <section class="scanner-card">
        <h1>Quét toàn bộ website aaPanel qua SSH</h1>
        <p class="scanner-note">
            Script được tải lên thư mục tạm, chạy trên VPS bằng Python 3 rồi tự xóa.
            Báo cáo được lưu trong <code>~/.aapanel_scan_reports</code> của tài khoản SSH.
            Nên dùng tài khoản có quyền đọc thư mục website, thường là root.
        </p>
        <?php if ($availableVpsIds === []): ?>
            <div class="scanner-result scanner-error">
                Không có VPS với IP và thông tin SSH hợp lệ. Hãy kiểm tra VPS Manager trước.
            </div>
        <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['aapanel_scan_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                <label for="vps_id">VPS đã lưu</label>
                <select id="vps_id" name="vps_id" required>
                    <option value="">-- Chọn VPS --</option>
                    <?php foreach ($availableVpsIds as $index): ?>
                        <?php $vps = $vpsList[$index]; ?>
                        <option value="<?= (int) $index ?>" <?= $selectedVpsId === (string) $index ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string) $vps['ip'] . ' - ' . (string) ($vps['info'] ?? $vps['username']), ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="base_directory">Thư mục chứa các website</label>
                <input id="base_directory" name="base_directory" type="text" value="<?= htmlspecialchars($baseDirectory, ENT_QUOTES, 'UTF-8') ?>" required>

                <p class="scanner-note">Mặc định aaPanel: <code>/www/wwwroot</code>. Cần Python 3 trên VPS.</p>
                <button type="submit">Chạy quét qua SSH</button>
            </form>
        <?php endif; ?>

        <?php if ($scanError !== ''): ?>
            <pre class="scanner-result scanner-error"><?= htmlspecialchars($scanError, ENT_QUOTES, 'UTF-8') ?></pre>
        <?php elseif ($scanOutput !== ''): ?>
            <pre class="scanner-result"><?= htmlspecialchars($scanOutput, ENT_QUOTES, 'UTF-8') ?></pre>
        <?php endif; ?>
        <?php if ($cleanupWarning !== ''): ?>
            <pre class="scanner-result scanner-error"><?= htmlspecialchars($cleanupWarning, ENT_QUOTES, 'UTF-8') ?></pre>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
