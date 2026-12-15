<?php
$configFile = 'vps.json';$cacheFile = 'vps_info.json';

$vpsList = [];
if (file_exists($configFile)) {
    $vpsList = json_decode(file_get_contents($configFile), true);
}

$cacheList = [];
if (file_exists($cacheFile)) {
    $cacheList = json_decode(file_get_contents($cacheFile), true);
}
?>

<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <title>Quản lý VPS aaPanel - Trạng thái hệ thống</title>
    <link rel="icon" type="image/x-icon" href="https://cdn-icons-png.flaticon.com/512/1006/1006771.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
</head>
<body class="bg-light">
    <div class="container my-5">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h2>🖥️ Quản lý trạng thái VPS & Lưu lượng mạng</h2>
            <div>
                <span id="countdown-text" class="text-muted me-2">Tự động cập nhật sau: <strong id="timer">300</strong>s</span>
                <button class="btn btn-sm btn-outline-info me-1" onclick="testTelegram()">🧪 Test Telegram</button>
                <button class="btn btn-sm btn-outline-secondary" onclick="loadAllVpsData()">🔄 Làm mới tất cả</button>
            </div>
        </div>

        <div id="cpu-alert-box" class="alert alert-danger d-none mb-4" role="alert">
            ⚠️ **Cảnh báo hệ thống:** Phát hiện VPS có mức sử dụng **CPU vượt quá 90%**! Vui lòng kiểm tra ngay.
        </div>

        <table class="table table-bordered table-striped bg-white shadow-sm align-middle">
            <thead class="table-dark">
                <tr>
                    <th>IP VPS</th>
                    <th>Trạng thái</th>
                    <th>CPU</th>
                    <th>RAM</th>
                    <th>Ổ cứng (Disk /)</th>
                    <th>Traffic (RX / TX)</th>
                    <th>Số lượng Site</th>
                    <th>Thao tác</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($vpsList)): ?>
                    <?php foreach ($vpsList as $index =>$vps): ?>
                        <?php 
                            $cache = isset($cacheList[$index]) ? $cacheList[$index] : [];
                            $status = isset($cache['status']) ? $cache['status'] : 'pending';$cpuVal = isset($cache['cpu']) ? floatval($cache['cpu']) : 0;
                            $hasHighCpu = ($status == 'online' &&$cpuVal > 90);

                            $cpu = isset($cache['cpu']) ? $cache['cpu'] . '\%' : '--';$ram = isset($cache['ram_total']) ? "Đã dùng: {$cache['ram_used']} GB / {$cache['ram_total']} GB ({$cache['ram_percent']}%)" : '--';
                            $disk = isset($cache['disk_size']) ? "Đã dùng: {$cache['disk_used']} / {$cache['disk_size']} ({$cache['disk_percent']})" : '--';
                            
                            $trafficRx = isset($cache['traffic_rx']) ?$cache['traffic_rx'] : '--';
                            $trafficTx = isset($cache['traffic_tx']) ? $cache['traffic_tx'] : '--';$sites = isset($cache['sites']) ?$cache['sites'] : '--';
                        ?>
                        <tr id="vps-row-<?= $index ?>" class="<?= $hasHighCpu ? 'table-danger' : '' ?>">
                            <td>
                                <strong><?= htmlspecialchars($vps['ip']) ?></strong><br>
                                <small class="text-muted"><a href="<?= $vps['info'] ?>" target="_blank">Mở aaPanel</a></small>
                            </td>
                            <td>
                                <?php if ($status == 'online'): ?>
                                    <span class="badge bg-success">Online (Cache)</span>
                                <?php elseif ($status == 'offline'): ?>
                                    <span class="badge bg-danger">Offline (Cache)</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">Đang chờ...</span>
                                <?php endif; ?>
                            </td>
                            <td class="cpu-cell">
                                <span class="cpu-val badge <?= $hasHighCpu ? 'bg-danger fs-6' : 'bg-secondary' ?>"><?= $cpu ?></span>
                                <?php if ($hasHighCpu): ?>
                                    <div class="text-danger small mt-1 fw-bold">⚠️ Quá tải (>90%)</div>
                                <?php endif; ?>
                            </td>
                            <td class="ram-val"><?= $ram ?></td>
                            <td class="disk-val"><?= $disk ?></td>
                            <td class="traffic-val">
                                <span class="text-success" title="Lưu lượng tải xuống (RX)">⬇️ <?= $trafficRx ?></span><br>
                                <span class="text-primary" title="Lưu lượng tải lên (TX)">⬆️ <?= $trafficTx ?></span>
                            </td>
                            <td class="site-val">
                                <?php if ($sites !== '--'): ?>
                                    <span class="badge bg-primary"><?= $sites ?> sites</span>
                                <?php else: ?>
                                    --
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="<?= $vps['info'] ?>" target="_blank" class="btn btn-sm btn-outline-primary mb-1">Truy cập</a>
                                <button class="btn btn-sm btn-outline-secondary mb-1" onclick="refreshSingleVps(<?= $index ?>)" title="Làm mới VPS này">🔄 Làm mới</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="8" class="text-center">Chưa có thông tin VPS trong file `vps.json`.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <script>
        const totalVps = <?= count($vpsList) ?>;
        const AUTO_REFRESH_TIME = 300; // 5 phút = 300 giây
        let countdownTimer = AUTO_REFRESH_TIME;
        let intervalId = null;

        async function testTelegram() {
            try {
                const btn = event.target;
                const oldText = btn.innerText;
                btn.innerText = 'Đang gửi...';
                btn.disabled = true;

                const response = await fetch('test_telegram.php');
                const result = await response.json();

                alert(result.message);
                btn.innerText = oldText;
                btn.disabled = false;
            } catch (error) {
                alert('Lỗi kết nối tới máy chủ khi test Telegram!');
                const btn = event.target;
                btn.innerText = '🧪 Test Telegram';
                btn.disabled = false;
            }
        }

        function checkGlobalCpuWarning() {
            const rows = document.querySelectorAll('tbody tr');
            let hasOverload = false;
            rows.forEach(row => {
                if (row.classList.contains('table-danger')) {
                    hasOverload = true;
                }
            });

            const alertBox = document.getElementById('cpu-alert-box');
            if (alertBox) {
                if (hasOverload) {
                    alertBox.classList.remove('d-none');
                } else {
                    alertBox.classList.add('d-none');
                }
            }
        }

        async function fetchVpsData(index) {
            const row = document.getElementById(`vps-row-${index}`);
            if (!row) return;

            try {
                const response = await fetch(`get_vps_status.php?index=${index}`);
                const data = await response.json();

                if (data.status === 'online') {
                    row.children[1].innerHTML = '<span class="badge bg-success">Online</span>';
                    
                    const cpuVal = parseFloat(data.cpu);
                    const cpuCell = row.querySelector('.cpu-cell');
                    
                    if (cpuVal > 90) {
                        row.classList.add('table-danger');
                        cpuCell.innerHTML = `<span class="cpu-val badge bg-danger fs-6">${data.cpu}%</span><div class="text-danger small mt-1 fw-bold">⚠️ Quá tải (>90%)</div>`;
                    } else {
                        row.classList.remove('table-danger');
                        cpuCell.innerHTML = `<span class="cpu-val badge bg-dark">${data.cpu}%</span>`;
                    }

                    row.querySelector('.ram-val').innerText = `Đã dùng: ${data.ram_used} GB / ${data.ram_total} GB (${data.ram_percent}%)`;
                    row.querySelector('.disk-val').innerText = `Đã dùng: ${data.disk_used} / ${data.disk_size} (${data.disk_percent})`;
                    
                    row.querySelector('.traffic-val').innerHTML = `
                        <span class="text-success" title="RX">⬇️ ${data.traffic_rx}</span><br>
                        <span class="text-primary" title="TX">⬆️ ${data.traffic_tx}</span>
                    `;

                    row.querySelector('.site-val').innerHTML = `<span class="badge bg-primary">${data.sites} sites</span>`;
                } else {
                    row.classList.remove('table-danger');
                    row.children[1].innerHTML = `<span class="badge bg-danger" title="${data.error || ''}">Offline / Lỗi</span>`;
                }
            } catch (error) {
                // Giữ nguyên cache cũ
            }

            checkGlobalCpuWarning();
        }

        async function refreshSingleVps(index) {
            const row = document.getElementById(`vps-row-${index}`);
            if (!row) return;

            row.children[1].innerHTML = '<span class="badge bg-secondary">Đang tải...</span>';
            await fetchVpsData(index);
        }

        // Chạy đồng thời tất cả các task AJAX cùng một lúc sử dụng Promise.all
        async function loadAllVpsData() {
            countdownTimer = AUTO_REFRESH_TIME;
            
            if (totalVps > 0) {
                const promises = [];
                for (let i = 0; i < totalVps; i++) {
                    promises.push(fetchVpsData(i));
                }
                await Promise.all(promises);
            }
            checkGlobalCpuWarning();
        }

        function startCountdown() {
            if (intervalId) clearInterval(intervalId);
            
            intervalId = setInterval(() => {
                countdownTimer--;
                const timerEl = document.getElementById('timer');
                if (timerEl) {
                    timerEl.innerText = countdownTimer;
                }

                if (countdownTimer <= 0) {
                    loadAllVpsData();
                }
            }, 1000);
        }

        document.addEventListener("DOMContentLoaded", () => {
            checkGlobalCpuWarning();
            loadAllVpsData();
            startCountdown();
        });
    </script>
</body>
</html>