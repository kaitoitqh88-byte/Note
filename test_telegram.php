<?php
error_reporting(0);
ini_set('display_errors', 0);
header('Content-Type: application/json');

define('TELEGRAM_TOKEN', '8915185684:AAG-lN7EriwmPO6ABFlF1SJqT64N0n2msUY');
define('TELEGRAM_CHAT_ID', '8471927535');

$message = "🔔 *TEST KẾT NỐI TELEGRAM BOT*\n\nHệ thống quản lý VPS aaPanel đang hoạt động tốt và kết nối Bot thành công! ✅";

$url = "https://api.telegram.org/bot" . TELEGRAM_TOKEN . "/sendMessage";
$data = [
    'chat_id' => TELEGRAM_CHAT_ID,
    'text' => $message,
    'parse_mode' => 'Markdown'
];

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($ch, CURLOPT_POST, 1);
curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_TIMEOUT, 5);
$response = curl_exec($ch);
$err = curl_error($ch);
curl_close($ch);

if ($err) {
    echo json_encode(['success' => false, 'message' => 'Lỗi kết nối cURL: ' . $err]);
} else {
    $result = json_decode($response, true);
    if (isset($result['ok']) && $result['ok'] === true) {
        echo json_encode(['success' => true, 'message' => 'Gửi tin nhắn test thành công! Hãy kiểm tra Telegram của bạn.']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Telegram API từ chối: ' . ($result['description'] ?? 'Lỗi không xác định')]);
    }
}