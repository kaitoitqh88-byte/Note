s<?php
require_once __DIR__ . '/SshAuthPause.php';
// Chỉ cho phép chạy từ dòng lệnh (CLI) hoặc Cronjob để bảo mật
if (php_sapi_name() !== 'cli') {
    die("Chỉ cho phép chạy qua dòng lệnh CLI!");
}

error_reporting(0);
ini_set('display_errors', 0);

require __DIR__ . '/vendor/autoload.php';
use phpseclib3\Net\SSH2;

$configFile = __DIR__ . '/vps.json';$cacheFile = __DIR__ . '/vps_info.json';

// Cấu hình Telegram Bot
define('TELEGRAM_TOKEN', '8915185684:AAG-lN7EriwmPO6ABFlF1SJqT64N0n2msUY');
define('TELEGRAM_CHAT_ID', '8471927535');

function sendTelegramAlert($message) {$url = "https://api.telegram.org/bot" . TELEGRAM_TOKEN . "/sendMessage";
    $data = [
        'chat_id' => TELEGRAM_CHAT_ID,
        'text' => $message,
        'parse_mode' => 'Markdown'
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL,$url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS,$data);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_exec($ch);
    curl_close($ch);
}

if (!file_exists($configFile)) {
    exit("File vps.json không tồn tại!\n");
}

$vpsList = json_decode(file_get_contents($configFile), true);$cacheList = [];
if (file_exists($cacheFile)) {
    $cacheList = json_decode(file_get_contents($cacheFile), true);
}

echo "--- Bắt đầu quét " . count($vpsList) . " VPS lúc " . date('Y-m-d H:i:s') . " ---\n";

foreach ($vpsList as $index =>$vps) {
    $ip =$vps['ip'];
    $port = isset($vps['port']) && !empty($vps['port']) ?$vps['port'] : 22;
    $username =$vps['username'];
    $password =$vps['password'];

    $oldCache = isset($cacheList[$index]) ? $cacheList[$index] : [];
    $oldStatus = isset($oldCache['status']) ? $oldCache['status'] : '';$oldCpu = isset($oldCache['cpu']) ? floatval($oldCache['cpu']) : 0;

    $ssh = new SSH2($ip,$port, 5);

    if (!\SshAuthPause::login($ssh, $username,$password, 'monitor')) {
        $cacheList[$index] = [
            'ip' => $ip,
            'status' => 'offline',
            'error' => \SshAuthPause::failureMessage('SSH Authentication Failed'),
            'last_update' => time()
        ];
        
        if ($oldStatus !== 'offline') {
            sendTelegramAlert("🚨 *CẢNH BÁO MẤT KẾT NỐI VPS*\n\n- IP: `{$ip}`\n- Trạng thái: Lỗi kết nối SSH / Offline");
        }
        echo "[-] VPS {$ip}: Offline\n";
        continue;
    }

    // 1. RAM
    $ramOutput =$ssh->exec("free -m | grep Mem");
    $ramTotal = $ramUsed =$ramPercent = 0;
    if (preg_match('/Mem:\s+(\d+)\s+(\d+)/', $ramOutput, $matches)) {$ramTotal = round($matches[1] / 1024, 2);$ramUsed = round($matches[2] / 1024, 2);$ramPercent = round(($matches[2] /$matches[1]) * 100, 1);
    }

    // 2. Disk
    $diskOutput =$ssh->exec("df -h / | tail -n 1");
    $diskSize = $diskUsed =$diskPercent = "N/A";
    if (preg_match('/([0-9\.]+[A-Z])\s+([0-9\.]+[A-Z])\s+([0-9\.]+%)/', $diskOutput,$matches)) {
        $diskSize =$matches[1];
        $diskUsed =$matches[2];
        $diskPercent =$matches[3];
    }

    // 3. CPU
    $cpuOutput =$ssh->exec("top -bn1 | grep 'Cpu(s)'");
    $cpuPercent = 0;
    if (preg_match('/,\s*([0-9\.]+)\s*id/', $cpuOutput,$matches)) {
        $cpuPercent = round(100 -$matches[1], 1);
    }

    // 4. Số lượng site chuẩn từ sqlite aaPanel
    $siteOutput =$ssh->exec("python3 -c \"import sqlite3; conn = sqlite3.connect('/www/server/panel/data/default.db'); print(conn.execute('SELECT count(*) FROM sites').fetchone()[0])\" 2>/dev/null");
    $sites = is_numeric(trim($siteOutput)) ? intval(trim($siteOutput)) : 0;

    // Xử lý khi quá tải CPU (> 90%)
    if ($cpuPercent > 90) {$ssh->exec("for v in 73 74 80 81 82 83 84; do systemctl restart php-fpm-\$v 2>/dev/null; done");
    }

    $cacheData = [
        'ip' => $ip,
        'status' => 'online',
        'cpu' => $cpuPercent,
        'ram_total' => $ramTotal,
        'ram_used' => $ramUsed,
        'ram_percent' => $ramPercent,
        'disk_size' => $diskSize,
        'disk_used' => $diskUsed,
        'disk_percent' => $diskPercent,
        'sites' => $sites,
        'last_update' => time()
    ];

    $cacheList[$index] =$cacheData;

    // Gửi cảnh báo Telegram khi CPU vượt 90%
    if ($cpuPercent > 90 &&$oldCpu <= 90) {
        sendTelegramAlert("🔥 *CẢNH BÁO QUÁ TẢI CPU & TỰ ĐỘNG XỬ LÝ*\n\n- IP: `{$ip}`\n- Mức CPU: *{$cpuPercent}%* (>90%)\n- RAM: {$ramPercent}\%\n- Số Sites: {$sites}\n\n⚙️ *Hành động tự động:* Đã chạy lệnh restart PHP-FPM (7.3 đến 8.4).");
    }

    if ($oldStatus === 'offline') {
        sendTelegramAlert("✅ *THÔNG BÁO KHÔI PHỤC VPS*\n\n- IP: `{$ip}`\n- Trạng thái: Đã kết nối trở lại bình thường.");
    }

    echo "[+] VPS {$ip}: CPU {$cpuPercent}% | RAM {$ramPercent}\% \vert{} Sites {$sites}\n";
}

// Lưu toàn bộ cache vào file
file_put_contents($cacheFile, json_encode($cacheList, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "--- Hoàn tất quá trình quét ---\n";
 