<?php

declare(strict_types=1);

require_once __DIR__ . '/SshAuthPause.php';

function readServiceMonitorJson(string $file): array
{
    if (!is_file($file) || !is_readable($file)) {
        return [];
    }

    $contents = file_get_contents($file);
    if (!is_string($contents)) {
        return [];
    }

    $data = json_decode($contents, true);
    return is_array($data) ? $data : [];
}

function escapeServiceMonitorHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function renderServiceStatus(string $status): string
{
    $labels = [
        'active' => ['Đang chạy', 'status-active'],
        'inactive' => ['Đã dừng', 'status-inactive'],
        'unknown' => ['Không xác định', 'status-unknown'],
    ];
    $label = $labels[$status] ?? $labels['unknown'];

    return '<span class="status-badge ' . $label[1] . '">' . $label[0] . '</span>';
}

$vpsList = readServiceMonitorJson(__DIR__ . '/vps.json');
$cache = readServiceMonitorJson(__DIR__ . '/aapanel_service_status.json');
$cachedServers = is_array($cache['servers'] ?? null) ? $cache['servers'] : [];
$sshLoginMarks = SshAuthPause::activeMarks();
uasort($sshLoginMarks, static function (array $a, array $b): int {
    return $b['failed_at'] <=> $a['failed_at'];
});
$checkedAt = isset($cache['checked_at']) ? (int) $cache['checked_at'] : 0;
$isStale = $checkedAt === 0 || time() - $checkedAt > 360;
$isWindows = PHP_OS_FAMILY === 'Windows';
$currentPage = 'aapanel_service_monitor';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>aaPanel - Trạng thái Nginx và MySQL</title>
    <style>
        .service-monitor-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .service-monitor-card { max-width: 1100px; padding: 24px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .service-monitor-page h1, .service-monitor-page h2 { color: #fff; }
        .service-monitor-page p { color: #fff; }
        .service-monitor-table { width: 100%; margin: 20px 0; border-collapse: collapse; }
        .service-monitor-table th, .service-monitor-table td { padding: 12px; text-align: left; border-bottom: 1px solid #304136; vertical-align: top; }
        .service-monitor-table th { color: #fff; }
        .status-badge { display: inline-block; padding: 4px 9px; border-radius: 999px; font-size: 13px; font-weight: 700; white-space: nowrap; }
        .status-active { color: #fff; background: #278044; }
        .status-inactive { color: #fff; background: #c94343; }
        .status-unknown { color: #fff; background: #68716b; }
        .connection-state { font-weight: 700; }
        .connection-online { color: #fff; }
        .connection-offline, .connection-invalid { color: #fff; }
        .monitor-note { padding: 14px; border-left: 4px solid #43b86b; background: #202c23; overflow-wrap: anywhere; }
        .monitor-error { margin-top: 6px; color: #fff !important; }
        code { color: #fff; }
        @media (max-width: 768px) {
            .service-monitor-page { margin-left: 0; padding: 20px; }
            .service-monitor-table { display: block; overflow-x: auto; }
        }
    </style>
</head>
<body>
<main class="service-monitor-page">
    <section class="service-monitor-card">
        <h1>Kiểm tra service aaPanel</h1>
        <p>Trạng thái SSH, Nginx và MySQL/MariaDB trên các VPS được lấy từ <code>vps.json</code>.</p>
        <p>
            Lần kiểm tra gần nhất:
            <strong><?= $checkedAt > 0 ? escapeServiceMonitorHtml(date('d/m/Y H:i:s', $checkedAt)) : 'Chưa có dữ liệu' ?></strong>
            <?= $isStale ? '<span class="status-badge status-unknown">Dữ liệu chưa cập nhật</span>' : '' ?>
        </p>

        <?php if ($vpsList === []): ?>
            <p class="monitor-error">Không đọc được danh sách VPS hoặc vps.json đang trống.</p>
        <?php else: ?>
            <table class="service-monitor-table">
                <thead>
                <tr>
                    <th>VPS</th>
                    <th>Kết nối SSH</th>
                    <th>Nginx</th>
                    <th>MySQL / MariaDB</th>
                    <th>Ghi chú</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($vpsList as $index => $vps): ?>
                    <?php
                    $vps = is_array($vps) ? $vps : [];
                    $server = is_array($cachedServers[(string) $index] ?? null)
                        ? $cachedServers[(string) $index]
                        : [];
                    $ip = (string) ($vps['ip'] ?? $server['ip'] ?? '');
                    $name = (string) ($vps['name'] ?? $server['name'] ?? sprintf('VPS %d', (int) $index + 1));
                    $sshStatus = (string) ($server['ssh_status'] ?? 'pending');
                    $sshLabels = [
                        'online' => 'Đã kết nối',
                        'invalid_config' => 'Thiếu cấu hình',
                        'offline' => 'Mất kết nối',
                        'auth_failed' => 'Sai mật khẩu',
                        'auth_paused' => 'Tạm dừng (sai mật khẩu)',
                    ];
                    $sshLabel = $sshLabels[$sshStatus] ?? 'Chưa chạy';
                    $sshClass = $sshStatus === 'online'
                        ? 'connection-online'
                        : (in_array($sshStatus, ['offline', 'invalid_config', 'auth_failed', 'auth_paused'], true) ? 'connection-offline' : '');
                    ?>
                    <tr>
                        <td><strong><?= escapeServiceMonitorHtml($name) ?></strong><br><small><?= escapeServiceMonitorHtml($ip) ?></small></td>
                        <td><span class="connection-state <?= $sshClass ?>"><?= escapeServiceMonitorHtml($sshLabel) ?></span></td>
                        <td><?= renderServiceStatus((string) ($server['nginx'] ?? 'unknown')) ?></td>
                        <td><?= renderServiceStatus((string) ($server['mysql'] ?? 'unknown')) ?></td>
                        <td>
                            <?php if (!empty($server['error'])): ?>
                                <span class="monitor-error"><?= escapeServiceMonitorHtml((string) $server['error']) ?></span>
                            <?php elseif (!isset($cachedServers[(string) $index])): ?>
                                Chờ lần chạy cron đầu tiên.
                            <?php else: ?>
                                &mdash;
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <h2 style="margin-top: 28px">VPS bị đánh dấu lỗi đăng nhập SSH</h2>
        <p>Mọi công cụ trong dự án đánh dấu VPS khi đăng nhập SSH sai tài khoản/mật khẩu, rồi tạm không thử lại để fail2ban trên VPS
            không chặn IP máy này. Sửa mật khẩu trong <code>vps.json</code> thì công cụ thử lại ngay; nếu không, dấu tự hết hạn
            sau <?= (int) round(SshAuthPause::pauseSeconds() / 3600) ?> giờ (<code>SSH_LOGIN_FAIL_PAUSE_HOURS</code> trong <code>.env</code>).</p>
        <?php if ($sshLoginMarks === []): ?>
            <p>Không có VPS nào đang bị đánh dấu.</p>
        <?php else: ?>
            <table class="service-monitor-table">
                <thead>
                <tr>
                    <th>VPS</th>
                    <th>Tài khoản</th>
                    <th>Công cụ phát hiện</th>
                    <th>Số lần sai</th>
                    <th>Lần sai gần nhất</th>
                    <th>Tạm dừng tới</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($sshLoginMarks as $mark): ?>
                    <tr>
                        <td><strong><?= escapeServiceMonitorHtml($mark['host']) ?></strong><?= $mark['port'] !== 22 ? ':' . (int) $mark['port'] : '' ?></td>
                        <td><?= escapeServiceMonitorHtml($mark['username']) ?></td>
                        <td><?= escapeServiceMonitorHtml($mark['source'] !== '' ? $mark['source'] : '—') ?></td>
                        <td><?= (int) $mark['count'] ?></td>
                        <td><?= escapeServiceMonitorHtml(date('d/m/Y H:i', $mark['failed_at'])) ?></td>
                        <td><span class="status-badge status-inactive"><?= escapeServiceMonitorHtml(date('d/m/Y H:i', $mark['until'])) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <div class="monitor-note">
            <strong>Lên lịch kiểm tra mỗi 3 phút:</strong>
            <?php if ($isWindows): ?>
                tạo tác vụ Windows Task Scheduler chạy trực tiếp <code>php-win.exe</code> (không mở cửa sổ console) với script
                <code>check_aapanel_services.php</code>, đặt thư mục bắt đầu là thư mục ứng dụng và trigger lặp mỗi 3 phút.
            <?php else: ?>
                thêm cron trên máy chạy ứng dụng, thay đường dẫn bằng vị trí thực tế của file:
                <br><code>*/3 * * * * php /duong-dan-ung-dung/check_aapanel_services.php</code>
            <?php endif; ?>
            <br>Dashboard tự tải lại dữ liệu mỗi 30 giây; VPS cần cho phép SSH và user cần quyền đọc trạng thái service.
        </div>
    </section>
</main>
<script>
    window.setTimeout(function () {
        window.location.reload();
    }, 30000);
</script>
</body>
</html>
