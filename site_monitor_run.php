<?php

declare(strict_types=1);

/**
 * Theo dõi trạng thái website trên mọi VPS: chạy 5 phút/lần bằng Task Scheduler (Windows) hoặc cron (Linux).
 *
 *   php site_monitor_run.php                 kiểm tra mọi site, lưu kết quả, cảnh báo
 *   php site_monitor_run.php --no-telegram   như trên nhưng không gửi Telegram
 *   php site_monitor_run.php --refresh       đọc lại danh sách site trên VPS ngay
 *   --data-dir=DIR                           chạy thử với thư mục dữ liệu khác
 *   php site_monitor_run.php --list=N        (nội bộ) đọc danh sách site của VPS thứ N trong vps.json, in JSON
 *   php site_monitor_run.php --describe=N    (nội bộ) ghi trạng thái vào mô tả site trên VPS thứ N, in JSON
 *
 * Chỉ đọc trên VPS, trừ khi bật "Ghi trạng thái vào mô tả" (chỉ đổi cột ps của bảng sites trong aaPanel). Kết quả ở data/site_monitor/, xem tại site_monitor.php.
 */

use phpseclib3\Net\SSH2;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Chỉ chạy được từ dòng lệnh.\n");
}

require_once __DIR__ . '/SshAuthPause.php';
require_once __DIR__ . '/SiteMonitor.php';
require_once __DIR__ . '/includes/tool_env.php';
require_once __DIR__ . '/vendor/autoload.php';
date_default_timezone_set(toolEnv('TIMEZONE', 'Asia/Ho_Chi_Minh') ?: 'Asia/Ho_Chi_Minh');

const SM_SSH_PARALLEL = 8;
const SM_SSH_TIMEOUT = 60;

function smLoadVpsList(): array
{
    $contents = @file_get_contents(__DIR__ . '/vps.json');
    $list = is_string($contents) ? json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', $contents), true) : null;
    if (!is_array($list)) {
        throw new RuntimeException('Không đọc được vps.json hoặc file không hợp lệ.');
    }

    return $list;
}

function smRemote(array $vps, string $script): string
{
    $host = trim((string) ($vps['ip'] ?? ''));
    $username = trim((string) ($vps['username'] ?? ''));
    $password = (string) ($vps['password'] ?? '');
    $port = (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22);
    if ($username === '' || $password === '' || $port < 1 || $port > 65535) {
        throw new RuntimeException('VPS thiếu username, password SSH hoặc port hợp lệ.');
    }
    $ssh = new SSH2($host, $port, 10);
    $ssh->setTimeout(40);
    if (!SshAuthPause::login($ssh, $username, $password, 'site_monitor_run')) {
        throw new RuntimeException(SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }
    $output = $ssh->exec('printf %s ' . base64_encode($script) . ' | base64 -d | bash');
    if (!is_string($output) || $ssh->isTimeout()) {
        throw new RuntimeException('VPS phản hồi quá lâu.');
    }

    return $output;
}

/** Chạy --list hoặc --describe cho nhiều VPS bằng tiến trình con song song: [index => JSON kết quả | ['error' => ...]]. */
function smForEachVps(string $mode, array $indexes, string $dir, callable $progress): array
{
    $total = count($indexes);
    $results = [];
    $running = [];
    while ($indexes !== [] || $running !== []) {
        while ($indexes !== [] && count($running) < SM_SSH_PARALLEL) {
            $index = array_shift($indexes);
            // Ghi ra file tạm: pipe trên Windows không đọc kiểu không chặn được.
            $file = (string) tempnam(sys_get_temp_dir(), 'smo');
            $proc = proc_open([PHP_BINARY, __FILE__, '--' . $mode . '=' . $index, '--data-dir=' . $dir],
                [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $file, 'w'], 2 => ['file', $file, 'a']],
                $pipes, __DIR__, null, ['bypass_shell' => true]);
            if (!is_resource($proc)) {
                @unlink($file);
                $results[$index] = ['error' => 'Không chạy được tiến trình con.'];
                continue;
            }
            $running[$index] = ['proc' => $proc, 'file' => $file, 'start' => time()];
        }
        usleep(100000);
        foreach ($running as $index => $r) {
            $alive = proc_get_status($r['proc'])['running'];
            $late = time() - $r['start'] > SM_SSH_TIMEOUT;
            if ($alive && !$late) {
                continue;
            }
            if ($alive) {
                proc_terminate($r['proc']);
            }
            proc_close($r['proc']);
            $text = (string) file_get_contents($r['file']);
            @unlink($r['file']);
            $json = json_decode(trim($text), true);
            $results[$index] = $alive ? ['error' => 'Quá ' . SM_SSH_TIMEOUT . ' giây không xong.']
                : (is_array($json) ? $json : ['error' => 'Kết quả không hợp lệ: ' . trim(substr($text, 0, 200))]);
            unset($running[$index]);
            $progress($mode === 'list' ? 'Bước 1/3: đọc danh sách site trên VPS' : 'Ghi trạng thái vào mô tả aaPanel, VPS', count($results), $total);
        }
    }

    return $results;
}

$options = getopt('', ['list:', 'describe:', 'no-telegram', 'refresh', 'data-dir:']);

$dir = (string) ($options['data-dir'] ?? SiteMonitor::storageDir());
if (isset($options['list']) || isset($options['describe'])) {
    try {
        $vps = smLoadVpsList()[(int) ($options['list'] ?? $options['describe'])] ?? null;
        $vps = is_array($vps) ? $vps : [];
        if (isset($options['list'])) {
            $result = ['sites' => SiteMonitor::parseList(smRemote($vps, SiteMonitor::buildListScript()))];
        } else {
            $changes = SiteMonitor::pendingTags(SiteMonitor::openDb($dir), trim((string) ($vps['ip'] ?? '')), SiteMonitor::loadConfig($dir));
            $done = $changes === [] ? [] : SiteMonitor::parseDescribe(smRemote($vps, SiteMonitor::buildDescribeScript($changes)));
            $result = ['changes' => $changes, 'done' => $done];
        }
    } catch (Throwable $e) {
        $result = ['error' => $e->getMessage()];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit(0);
}

CpuMonitor::ensureStorage($dir);
$lock = fopen($dir . '/run.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Lần chạy trước chưa xong, bỏ qua.\n";
    exit(0);
}

$started = time();
$run = ['start' => $started] + CpuMonitor::readJson($dir . '/run.json');
CpuMonitor::writeJson($dir . '/run.json', $run);
// Tiến độ cho thanh chạy trên trang, ghi tối đa 1 lần/giây.
$written = 0.0;
$progress = static function (string $step, int $done, int $total) use ($dir, &$written): void {
    if (microtime(true) - $written >= 1 || $done === $total) {
        $written = microtime(true);
        @file_put_contents($dir . '/progress.json', json_encode(['step' => $step, 'done' => $done, 'total' => $total], JSON_UNESCAPED_UNICODE));
    }
};
@unlink($dir . '/progress.json');
$finish = static function (string $message, int $exit = 0) use ($dir, $started, $lock): void {
    CpuMonitor::writeJson($dir . '/run.json', ['start' => $started, 'end' => time(), 'message' => $message]);
    echo $message . "\n";
    flock($lock, LOCK_UN);
    exit($exit);
};

try {
    $config = SiteMonitor::loadConfig($dir);
    if (!$config['enabled']) {
        $finish('Theo dõi đang tắt.');
    }
    if (!SiteMonitor::hasInternet()) {
        $finish('Máy chạy công cụ đang mất mạng, bỏ qua lượt này.', 1);
    }
    $db = SiteMonitor::openDb($dir);

    // 1. Cập nhật danh sách site của các VPS đến hạn.
    $vpsList = [];
    foreach (smLoadVpsList() as $index => $vps) {
        $ip = is_array($vps) ? trim((string) ($vps['ip'] ?? '')) : '';
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && !in_array($ip, $vpsList, true)) {
            $vpsList[$index] = $ip;
        }
    }
    if ($vpsList === []) {
        $finish('vps.json không có VPS hợp lệ.', 1);
    }
    SiteMonitor::dropMissingVps($db, $vpsList);
    $refreshFile = $dir . '/refresh.flag';
    $force = isset($options['refresh']) || is_file($refreshFile);
    @unlink($refreshFile);
    $listed = $db->query('SELECT ip, listed FROM vps')->fetchAll(PDO::FETCH_KEY_PAIR);
    $due = array_filter($vpsList, static fn ($ip) => $force || $started - (int) ($listed[$ip] ?? 0) >= $config['refresh_minutes'] * 60 - 30);
    $listErrors = 0;
    foreach (smForEachVps('list', array_keys($due), $dir, $progress) as $index => $result) {
        if (isset($result['sites'])) {
            SiteMonitor::saveList($db, $vpsList[$index], $result['sites'], $started);
        } else {
            $listErrors++;
            SiteMonitor::saveListError($db, $vpsList[$index], (string) ($result['error'] ?? 'Không rõ lỗi'));
            echo $vpsList[$index] . ': ' . ($result['error'] ?? '') . "\n";
        }
    }

    // 2. Kiểm tra site.
    $rows = [];
    foreach ($db->query('SELECT * FROM sites WHERE enabled = 1')->fetchAll() as $row) {
        if (!in_array($row['domain'], $config['ignore'], true)) {
            $rows[(int) $row['id']] = $row;
        }
    }
    $results = SiteMonitor::checkSites($rows, $config['concurrency'], $config['timeout'], $progress);
    // Mất mạng giữa chừng: kết quả không đáng tin, bỏ cả lượt.
    if (!SiteMonitor::hasInternet()) {
        $finish('Mất mạng trong lúc kiểm tra, bỏ kết quả lượt này.', 1);
    }
    $alerts = SiteMonitor::saveResults($db, $rows, $results, $config['confirm'], time());

    // 3. Ghi trạng thái vào mô tả site trong aaPanel (hoặc gỡ nhãn cũ khi đã tắt), chỉ các VPS có thay đổi.
    $note = '';
    $changed = array_filter($vpsList, static fn ($ip) => SiteMonitor::pendingTags($db, $ip, $config) !== []);
    if ($changed !== []) {
        $tagged = $failed = 0;
        foreach (smForEachVps('describe', array_keys($changed), $dir, $progress) as $index => $result) {
            if (isset($result['done'])) {
                SiteMonitor::saveTags($db, $result['changes'], $result['done']);
                $tagged += count($result['done']);
            } else {
                $failed++;
                echo $vpsList[$index] . ': ' . ($result['error'] ?? '') . "\n";
            }
        }
        $note .= ' Đã cập nhật mô tả ' . $tagged . ' site' . ($failed > 0 ? ', ' . $failed . ' VPS không ghi được' : '') . '.';
    }

    // 4. Cảnh báo: một tin cho cả lượt, chỉ gồm lỗi mới hoặc lỗi khác lần trước.
    if ($alerts['down'] !== [] || $alerts['changed'] !== []) {
        $text = SiteMonitor::formatMessage($alerts['down'], $alerts['changed']);
        echo $text . "\n";
        if ($config['telegram'] && !isset($options['no-telegram'])) {
            $sent = CpuMonitor::sendTelegram(CpuMonitor::telegramSettings('toolEnv'), $text);
            $note .= $sent === '' ? ' Đã gửi Telegram.' : ' Telegram: ' . $sent . '.';
        }
    }
    // 5. Tự xoá site mất DNS: chạy tiến trình riêng, không làm chậm lượt kiểm tra sau.
    if ($config['autodelete'] && !isset($options['data-dir']) && SiteMonitor::cleanupCandidates($db, $config, time()) !== []) {
        $error = CpuMonitor::launchBackground(CpuMonitor::phpCli(toolEnv('CPU_MONITOR_PHP')), __DIR__ . '/site_dns_cleanup.php');
        $note .= $error === '' ? ' Đang xoá site mất DNS ở nền.' : ' Không chạy được phần xoá site: ' . $error;
    }
    $bad = count(array_filter($results, static fn ($r) => SiteMonitor::isProblem($r['state'])));
    $finish(sprintf('%d site, %d có vấn đề, %d mới lỗi, %d đổi lỗi, %d đã chạy lại, %d VPS không đọc được danh sách, %d giây.%s',
        count($results), $bad, count($alerts['down']), count($alerts['changed']), $alerts['recovered'], $listErrors, time() - $started, $note));
} catch (Throwable $e) {
    $finish('Lỗi: ' . $e->getMessage(), 1);
}
