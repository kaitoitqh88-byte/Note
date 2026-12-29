<?php

declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

/**
 * Theo dõi CPU các VPS: chạy 5 phút/lần bằng Task Scheduler (Windows) hoặc cron (Linux).
 *
 *   php cpu_monitor_run.php                 lấy mẫu mọi VPS đang theo dõi, đánh giá, cảnh báo
 *   php cpu_monitor_run.php --no-telegram   như trên nhưng không gửi Telegram
 *   --vps-file=FILE --data-dir=DIR          chạy thử với danh sách VPS / thư mục dữ liệu khác
 *   php cpu_monitor_run.php --probe=N       (nội bộ) lấy mẫu VPS thứ N trong vps.json, in JSON
 *   php cpu_monitor_run.php --diagnose=N    (nội bộ) chẩn đoán đầy đủ bằng CpuDoctor, in JSON
 *
 * Chỉ đọc trên VPS. Kết quả lưu ở data/cpu_monitor/, xem tại cpu_doctor.php.
 */

use phpseclib3\Net\SSH2;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Chỉ chạy được từ dòng lệnh.\n");
}

require_once __DIR__ . '/CpuMonitor.php';
require_once __DIR__ . '/includes/tool_env.php';

$autoloadFile = __DIR__ . '/vendor/autoload.php';
if (!is_file($autoloadFile)) {
    fwrite(STDERR, "Thiếu vendor/autoload.php. Hãy chạy composer install.\n");
    exit(1);
}
require_once $autoloadFile;
date_default_timezone_set(toolEnv('TIMEZONE', 'Asia/Ho_Chi_Minh') ?: 'Asia/Ho_Chi_Minh');

function cmLoadVpsList(): array
{
    $file = $GLOBALS['cmVpsFile'];
    if (!is_file($file) || !is_readable($file)) {
        throw new RuntimeException('Không tìm thấy hoặc không đọc được vps.json.');
    }
    $contents = (string) file_get_contents($file);
    if (strncmp($contents, "\xEF\xBB\xBF", 3) === 0) {
        $contents = substr($contents, 3);
    }
    $list = json_decode($contents, true);
    if (!is_array($list)) {
        throw new RuntimeException('vps.json không hợp lệ.');
    }

    return $list;
}

function cmConnect(array $vps, int $timeout): SSH2
{
    $host = trim((string) ($vps['ip'] ?? ''));
    $username = trim((string) ($vps['username'] ?? ''));
    $password = (string) ($vps['password'] ?? '');
    $port = (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22);
    $key = trim((string) ($vps['ssh_key'] ?? ''));
    if (filter_var($host, FILTER_VALIDATE_IP) === false || $username === '' || $password === '' && $key === '' || $port < 1 || $port > 65535) {
        throw new RuntimeException('VPS thiếu IP, username, password SSH hợp lệ hoặc port hợp lệ.');
    }
    $ssh = new SSH2($host, $port, 10);
    $ssh->setTimeout($timeout);
    $credential = $key !== '' ? \phpseclib3\Crypt\PublicKeyLoader::load((string) file_get_contents($key)) : $password;
    if (!\SshAuthPause::login($ssh, $username, $credential, 'cpu_monitor_run')) {
        throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function cmRun(SSH2 $ssh, string $script): string
{
    $quoted = "'" . str_replace("'", "'\\''", base64_encode($script)) . "'";
    $output = $ssh->exec('printf %s ' . $quoted . ' | base64 -d | bash');
    if (!is_string($output)) {
        throw new RuntimeException('Không nhận được kết quả từ VPS.');
    }
    if ($ssh->isTimeout()) {
        throw new RuntimeException('VPS phản hồi quá lâu (timeout).');
    }

    return $output;
}

/** Chạy tiến trình con song song: [index => JSON đã giải mã | ['error' => ...]]. */
function cmRunChildren(string $mode, array $indexes, int $concurrency, int $timeout): array
{
    $results = [];
    $queue = array_values($indexes);
    $running = [];
    while ($queue !== [] || $running !== []) {
        while ($queue !== [] && count($running) < $concurrency) {
            $index = array_shift($queue);
            $pipes = [];
            $proc = proc_open([PHP_BINARY, __FILE__, '--' . $mode . '=' . $index, '--vps-file=' . $GLOBALS['cmVpsFile']], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
            if (!is_resource($proc)) {
                $results[$index] = ['error' => 'Không chạy được tiến trình con.'];
                continue;
            }
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $running[$index] = ['proc' => $proc, 'pipes' => $pipes, 'out' => '', 'err' => '', 'start' => time()];
        }
        usleep(100000);
        foreach ($running as $index => &$r) {
            $r['out'] .= (string) stream_get_contents($r['pipes'][1]);
            $r['err'] .= (string) stream_get_contents($r['pipes'][2]);
            $status = proc_get_status($r['proc']);
            $timedOut = time() - $r['start'] > $timeout;
            if ($status['running'] && !$timedOut) {
                continue;
            }
            if ($timedOut && $status['running']) {
                proc_terminate($r['proc']);
                $results[$index] = ['error' => 'Quá ' . $timeout . ' giây không xong (VPS quá tải hoặc mạng chậm).'];
            } else {
                $r['out'] .= (string) stream_get_contents($r['pipes'][1]);
                $json = json_decode(trim($r['out']), true);
                $results[$index] = is_array($json) ? $json : ['error' => 'Kết quả không hợp lệ: ' . trim(substr($r['err'] . $r['out'], 0, 300))];
            }
            fclose($r['pipes'][1]);
            fclose($r['pipes'][2]);
            proc_close($r['proc']);
            unset($running[$index]);
        }
        unset($r);
    }

    return $results;
}

$options = getopt('', ['probe:', 'diagnose:', 'no-telegram', 'vps-file:', 'data-dir:']);
// --vps-file / --data-dir: chạy thử với danh sách VPS và thư mục dữ liệu khác.
$cmVpsFile = (string) ($options['vps-file'] ?? __DIR__ . '/vps.json');

// ---- Tiến trình con ----
if (isset($options['probe']) || isset($options['diagnose'])) {
    $mode = isset($options['probe']) ? 'probe' : 'diagnose';
    $index = (int) $options[$mode];
    try {
        $vps = cmLoadVpsList()[$index] ?? null;
        if (!is_array($vps)) {
            throw new RuntimeException('Không có VPS #' . $index);
        }
        if ($mode === 'probe') {
            $ssh = cmConnect($vps, 30);
            $result = CpuMonitor::parseProbe(cmRun($ssh, CpuMonitor::buildProbeScript()), time());
        } else {
            $ssh = cmConnect($vps, 150);
            $data = CpuDoctor::parseDiagnose(cmRun($ssh, CpuDoctor::buildDiagnoseScript(CpuDoctor::DEFAULT_WINDOW_MINUTES)));
            if (!$data['complete']) {
                throw new RuntimeException('Script chẩn đoán không chạy hết.');
            }
            $analysis = CpuDoctor::analyze($data, SiteAttackBlocker::extractRanges((string) $vps['ip']));
            $result = ['busy' => $analysis['busy'], 'causes' => CpuMonitor::summarizeCauses($analysis)];
        }
    } catch (Throwable $e) {
        $result = ['t' => time(), 'error' => $e->getMessage()];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit(0);
}

// ---- Lần chạy chính ----
$dir = (string) ($options['data-dir'] ?? CpuMonitor::storageDir());
CpuMonitor::ensureStorage($dir);
$lock = fopen($dir . '/run.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Lần chạy trước chưa xong, bỏ qua.\n";
    exit(0);
}

$started = time();
// Ghi giờ bắt đầu ngay (giữ kết quả lần trước) để trang và tab khác không khởi chạy trùng.
CpuMonitor::writeJson($dir . '/run.json', array_merge(CpuMonitor::readJson($dir . '/run.json'), ['start' => $started]));
$config = CpuMonitor::loadConfig($dir);
$run = ['start' => $started, 'end' => 0, 'count' => 0, 'ok' => 0, 'errors' => 0, 'alerts' => 0, 'message' => ''];
if (!$config['enabled']) {
    $run['end'] = time();
    $run['message'] = 'Theo dõi đang tắt.';
    CpuMonitor::writeJson($dir . '/run.json', $run);
    echo $run['message'] . "\n";
    exit(0);
}

try {
    $vpsList = cmLoadVpsList();
} catch (Throwable $e) {
    $run['end'] = time();
    $run['message'] = $e->getMessage();
    CpuMonitor::writeJson($dir . '/run.json', $run);
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

$selected = CpuMonitor::selectVps($vpsList, $config);
$samples = cmRunChildren('probe', array_keys($selected), $config['concurrency'], 60);
$now = time();
$state = CpuMonitor::readJson($dir . '/state.json');
$pending = [];
foreach ($selected as $index => $vps) {
    $ip = (string) $vps['ip'];
    $sample = $samples[$index] ?? ['error' => 'Không có kết quả.'];
    if (isset($sample['error'])) {
        $sample = ['t' => $now, 'error' => (string) $sample['error']];
        $run['errors']++;
    } else {
        $run['ok']++;
    }
    $file = CpuMonitor::historyFile($dir, $ip);
    $history = CpuMonitor::appendSample(CpuMonitor::readJson($file), $sample, $now, $config['keep_hours']);
    CpuMonitor::writeJson($file, $history);

    $evaluation = CpuMonitor::evaluate($history, $config, $now);
    [$kind, $state[$ip]] = CpuMonitor::decideAlert((array) ($state[$ip] ?? []), $evaluation, $config, $now);
    if ($kind !== null) {
        $pending[$index] = ['kind' => $kind, 'ip' => $ip, 'name' => CpuMonitor::vpsName($vps), 'evaluation' => $evaluation];
    }
    printf("%-16s %-22s %s\n", $ip, $evaluation['label'], isset($sample['error']) ? $sample['error'] : $sample['busy'] . '%');
}
$run['count'] = count($selected);

// Chẩn đoán nguyên nhân cho VPS vừa cảnh báo (song song, chỉ đọc).
$diagnose = $config['diagnose_on_alert']
    ? array_keys(array_filter($pending, static fn ($p) => in_array($p['kind'], ['alert', 'repeat'], true)))
    : [];
$diagnosed = $diagnose === [] ? [] : cmRunChildren('diagnose', $diagnose, $config['concurrency'], 240);
foreach ($diagnosed as $index => $result) {
    $ip = $pending[$index]['ip'];
    if (!isset($result['error'])) {
        $state[$ip]['causes'] = $result['causes'];
        $state[$ip]['causes_t'] = time();
    }
}

$telegram = CpuMonitor::telegramSettings('toolEnv');
$sendTelegram = $config['telegram'] && !isset($options['no-telegram']);
$events = CpuMonitor::readJson($dir . '/events.json');
foreach ($pending as $index => $p) {
    $causes = in_array($p['kind'], ['alert', 'repeat'], true) ? (array) ($state[$p['ip']]['causes'] ?? []) : [];
    $text = CpuMonitor::formatMessage($p['kind'], $p['name'], $p['ip'], $p['evaluation'], $causes, $config);
    $sent = $sendTelegram ? CpuMonitor::sendTelegram($telegram, $text) : 'không gửi (Telegram tắt)';
    array_unshift($events, [
        't' => time(), 'ip' => $p['ip'], 'name' => $p['name'], 'kind' => $p['kind'], 'status' => $p['evaluation']['status'],
        'busy' => $p['evaluation']['busy'], 'text' => $text, 'sent' => $sent === '', 'send_error' => $sent,
        'diagnose_error' => (string) ($diagnosed[$index]['error'] ?? ''),
    ]);
    $run['alerts']++;
    echo "\n" . $text . "\n" . ($sent === '' ? '(đã gửi Telegram)' : '(' . $sent . ')') . "\n";
}
CpuMonitor::writeJson($dir . '/events.json', array_slice($events, 0, 300));

// Bỏ trạng thái của VPS không còn theo dõi.
$selectedIps = array_map(static fn ($v) => (string) $v['ip'], $selected);
$state = array_intersect_key($state, array_flip($selectedIps));
CpuMonitor::writeJson($dir . '/state.json', $state);

$run['end'] = time();
$run['message'] = sprintf('%d VPS, %d lỗi, %d cảnh báo, %d giây.', $run['count'], $run['errors'], $run['alerts'], $run['end'] - $started);
CpuMonitor::writeJson($dir . '/run.json', $run);
echo "\n" . $run['message'] . "\n";
flock($lock, LOCK_UN);
