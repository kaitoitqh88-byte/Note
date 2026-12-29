<?php

declare(strict_types=1);

/**
 * Tự xoá site mất DNS (tuỳ chọn "Tự xoá site mất DNS" của trang 4.20). site_monitor_run.php gọi sau mỗi lượt kiểm tra.
 *
 *   php site_dns_cleanup.php                       xoá các site đủ điều kiện (chỉ khi tuỳ chọn đang bật)
 *   php site_dns_cleanup.php --dry-run             chỉ in site đủ điều kiện, không thay đổi gì
 *   php site_dns_cleanup.php --dry-run --all       như trên nhưng bỏ qua số ngày chờ
 *   (có cleanup_request.json do nút "Xoá ngay" trên trang ghi: xoá các site trong đó, không chờ đủ ngày)
 *   --worker=ID,…   (nội bộ) xử lý các site của một VPS cho "Xoá ngay"
 *   --ip=IP          chỉ một VPS          --data-dir=DIR   thư mục dữ liệu khác
 *
 * Site chỉ bị xoá khi mọi domain của nó là NXDOMAIN ở cả Google và Cloudflare DNS, và đã sao lưu đủ file + database
 * (SiteDecommissioner, bản sao lưu ở /www/backup/site_decommission/ trên VPS). Không đụng tới Cloudflare.
 */

use phpseclib3\Net\SSH2;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Chỉ chạy được từ dòng lệnh.\n");
}

require_once __DIR__ . '/SshAuthPause.php';
require_once __DIR__ . '/SiteMonitor.php';
require_once __DIR__ . '/SiteDecommissioner.php';
require_once __DIR__ . '/includes/tool_env.php';
require_once __DIR__ . '/vendor/autoload.php';
date_default_timezone_set(toolEnv('TIMEZONE', 'Asia/Ho_Chi_Minh') ?: 'Asia/Ho_Chi_Minh');

const SC_BUDGET = 600;    // giây; site còn lại để đợt sau
const SC_MAX_ERRORS = 3;  // dừng đợt sau số lỗi liên tiếp này
const SC_PARALLEL = 5;    // số VPS xử lý cùng lúc khi "Xoá ngay"

function scConnect(array $vps): SSH2
{
    $ssh = new SSH2(trim((string) $vps['ip']), (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22), 10);
    $ssh->setTimeout(840);
    if (!SshAuthPause::login($ssh, trim((string) ($vps['username'] ?? '')), (string) ($vps['password'] ?? ''), 'site_dns_cleanup')) {
        throw new RuntimeException(SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function scRun(SSH2 $ssh, string $script): string
{
    $output = $ssh->exec('printf %s ' . base64_encode($script) . ' | base64 -d | bash');
    if (!is_string($output) || $ssh->isTimeout()) {
        throw new RuntimeException('VPS phản hồi quá lâu.');
    }

    return $output;
}

/** Kiểm tra lại rồi sao lưu và xoá một site. Trả về [kết quả, chi tiết]; kết quả: deleted | skipped | ready (chạy thử). */
function scProcess(SSH2 $ssh, string $domain, array $protected, bool $dryRun): array
{
    $domain = SiteDecommissioner::normalizeDomain($domain);
    $inspect = SiteDecommissioner::parseMarkerJson(scRun($ssh, SiteDecommissioner::buildInspectScript($domain)));
    if (isset($inspect['error'])) {
        throw new RuntimeException((string) $inspect['error']);
    }
    if (empty($inspect['found'])) {
        return ['skipped', 'Không còn site trong aaPanel'];
    }
    $hosts = array_values(array_unique(array_filter(array_map([SiteDecommissioner::class, 'normalizeDomain'],
        SiteDecommissioner::siteHosts($inspect['site'], (array) ($inspect['domains'] ?? []))))));
    $hosts = array_values(array_unique(array_merge([$domain], $hosts)));
    foreach ($hosts as $host) {
        if (SiteDecommissioner::isProtected($host, $protected)) {
            return ['skipped', 'Domain được bảo vệ hoặc được bỏ qua: ' . $host];
        }
    }
    $alive = array_keys(array_filter(SiteMonitor::nxdomain($hosts), static fn ($gone) => !$gone));
    if ($alive !== []) {
        return ['skipped', 'Domain của site vẫn tồn tại: ' . implode(', ', array_slice($alive, 0, 5))];
    }
    $blockers = SiteDecommissioner::sourceBlockers($inspect, $domain, $hosts);
    if ($blockers !== []) {
        return ['skipped', implode(' ', $blockers)];
    }
    $site = ['id' => (int) $inspect['site']['id'], 'name' => (string) $inspect['site']['name'], 'path' => (string) $inspect['site']['path']];
    $databases = SiteDecommissioner::siteDatabases($site['id'], (array) ($inspect['databases'] ?? []));
    if ($dryRun) {
        return ['ready', $site['path'] . ', ' . count($databases) . ' database'];
    }
    $backup = SiteDecommissioner::parseBackupOutput(scRun($ssh,
        SiteDecommissioner::buildBackupScript($site['path'], $site['name'], 'archive', $databases, SiteDecommissioner::newStamp())));
    if (!SiteDecommissioner::backupIsComplete($backup, count($databases))) {
        throw new RuntimeException('Sao lưu chưa đủ nên không xoá: ' . ($backup['error'] !== '' ? $backup['error'] : implode('; ', $backup['db_errors'])));
    }
    $deleted = SiteDecommissioner::parseMarkerJson(scRun($ssh, SiteDecommissioner::buildDeleteScript($site, 'archive')));
    if (isset($deleted['error']) || empty($deleted['deleted'])) {
        throw new RuntimeException(($deleted['error'] ?? 'aaPanel chưa xoá được site') . ' (bản sao lưu: ' . $backup['dest'] . ')');
    }

    return ['deleted', 'Sao lưu: ' . $backup['dest']
        . (empty($deleted['databases_left']) ? '' : '. Database còn sót: ' . implode(', ', (array) $deleted['databases_left']))
        . (empty($deleted['path_exists']) ? '' : '. Thư mục còn sót: ' . $site['path'])];
}

/** Xử lý lần lượt các site (đã xếp theo VPS). $stop: trả về true thì dừng. */
function scProcessAll(PDO $db, array $candidates, array $protected, bool $dryRun, bool $save, callable $stop): array
{
    $vpsByIp = array_column((array) json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents(__DIR__ . '/vps.json')), true), null, 'ip');
    $gone = SiteMonitor::nxdomain(array_values(array_unique(array_column($candidates, 'domain'))), $dnsErrors);
    $done = ['deleted' => [], 'error' => []];
    $errors = 0;
    $ssh = null;
    $connected = '';
    foreach ($candidates as $row) {
        if ($errors >= SC_MAX_ERRORS || $stop()) {
            break;
        }
        try {
            if (isset($dnsErrors[$row['domain']])) {
                [$result, $detail] = ['skipped', 'Chưa hỏi được DNS: ' . $dnsErrors[$row['domain']]];
            } elseif (!$gone[$row['domain']]) {
                [$result, $detail] = ['skipped', 'Domain vẫn tồn tại, chỉ thiếu bản ghi hoặc DNS lỗi'];
            } else {
                if ($connected !== $row['ip']) {
                    $connected = '';
                    $ssh = scConnect($vpsByIp[$row['ip']] ?? []);
                    $connected = $row['ip'];
                }
                [$result, $detail] = scProcess($ssh, $row['domain'], $protected, $dryRun);
                $errors = 0;
            }
        } catch (Throwable $e) {
            [$result, $detail] = ['error', $e->getMessage()];
            $connected = '';
            $errors++;
        }
        echo $row['ip'] . "\t" . $row['domain'] . "\t" . $result . "\t" . $detail . "\n";
        if ($save) {
            SiteMonitor::logCleanup($db, $row['ip'], $row['domain'], $result, $detail, time());
        }
        if ($result === 'deleted') {
            SiteMonitor::removeSite($db, (int) $row['id']);
        }
        if (isset($done[$result])) {
            $done[$result][] = $row;
        }
    }

    return $done;
}

function scNotify(array $deleted, array $failed): void
{
    if ($deleted === [] && $failed === []) {
        return;
    }
    $list = static fn (array $rows) => implode("\n", array_map(static fn ($r) => '• ' . $r['domain'] . ' [' . $r['ip'] . ']', array_slice($rows, 0, 25)))
        . (count($rows) > 25 ? "\n… và " . (count($rows) - 25) . ' site khác' : '');
    $text = trim(($deleted !== [] ? '🗑 Đã sao lưu và xoá site mất DNS (' . count($deleted) . ")\n" . $list($deleted) : '')
        . ($failed !== [] ? "\n⚠️ Không xoá được (" . count($failed) . ")\n" . $list($failed) : ''));
    $sent = CpuMonitor::sendTelegram(CpuMonitor::telegramSettings('toolEnv'), $text);
    echo $sent === '' ? "Đã gửi Telegram.\n" : 'Telegram: ' . $sent . "\n";
}

/** Chạy các nhóm id bằng tiến trình con, tối đa SC_PARALLEL cùng lúc (mỗi nhóm là một VPS). */
function scRunWorkers(array $groups, string $dir): void
{
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $running = [];
    while ($groups !== [] || $running !== []) {
        while ($groups !== [] && count($running) < SC_PARALLEL) {
            $proc = proc_open([PHP_BINARY, __FILE__, '--worker=' . implode(',', array_shift($groups)), '--data-dir=' . $dir],
                [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, __DIR__, null, ['bypass_shell' => true]);
            if (is_resource($proc)) {
                $running[] = $proc;
            }
        }
        usleep(200000);
        foreach ($running as $key => $proc) {
            if (!proc_get_status($proc)['running']) {
                proc_close($proc);
                unset($running[$key]);
            }
        }
    }
}

$options = getopt('', ['dry-run', 'all', 'ip:', 'data-dir:', 'worker:']);
$dryRun = isset($options['dry-run']);
$dir = (string) ($options['data-dir'] ?? SiteMonitor::storageDir());
$config = SiteMonitor::loadConfig($dir);
CpuMonitor::ensureStorage($dir);
$start = time();
$protected = array_merge(SiteDecommissioner::protectedDomains(toolEnv('SITE_DECOMMISSION_PROTECTED')), $config['ignore']);
$requestFile = $dir . '/cleanup_request.json';
$stopFile = $dir . '/cleanup.stop';

// Tiến trình con của "Xoá ngay": chỉ nhận site có trong yêu cầu đang chạy.
if (isset($options['worker'])) {
    $request = CpuMonitor::readJson($requestFile);
    if (empty($request['running'])) {
        exit("Không có yêu cầu xoá ngay đang chạy.\n");
    }
    $db = SiteMonitor::openDb($dir);
    $ids = array_map('intval', explode(',', (string) $options['worker']));
    $rows = array_values(array_filter(SiteMonitor::cleanupCandidates($db, $config, $start, true), static fn ($r) => in_array((int) $r['id'], $ids, true)
        && ($request['sites'][$r['id']] ?? '') === $r['ip'] . '|' . $r['domain']));
    scProcessAll($db, $rows, $protected, !empty($request['dry']), true, static function () use ($stopFile): bool {
        clearstatcache();
        return is_file($stopFile);
    });
    exit(0);
}

$request = $dryRun ? [] : CpuMonitor::readJson($requestFile);
// Yêu cầu "Xoá ngay" từ trang web, chỉ có hiệu lực 10 phút nếu chưa chạy.
$manual = isset($request['sites']) && empty($request['running']) && empty($request['end']) && $start - (int) ($request['time'] ?? 0) < 600;
if (!$dryRun && !$manual && (!$config['autodelete'] || !$config['enabled'] || isset($options['all']))) {
    exit("Tự xoá đang tắt (hoặc dùng --all mà không có --dry-run).\n");
}
if (!$dryRun) {
    $lock = fopen($dir . '/cleanup.lock', 'c');
    // Trang web thăm dò khoá này trong chốc lát nên thử lại vài lần.
    for ($try = 0; $lock !== false && !($locked = flock($lock, LOCK_EX | LOCK_NB)) && $try < 10; $try++) {
        usleep(200000);
    }
    if (empty($locked)) {
        exit("Đợt xoá trước chưa xong, bỏ qua.\n");
    }
}
$db = SiteMonitor::openDb($dir);

if ($manual) {
    @unlink($stopFile);
    CpuMonitor::writeJson($requestFile, ['running' => true, 'start' => $start] + $request);
    $groups = [];
    foreach ($request['sites'] as $id => $key) {
        $groups[explode('|', $key)[0]][] = (int) $id;
    }
    $results = static function () use ($db, $start): array {
        $query = $db->prepare('SELECT ip, domain, result FROM cleanup WHERE time >= ? ORDER BY id');
        $query->execute([$start]);
        return $query->fetchAll();
    };
    $of = static fn (string $result) => array_values(array_filter($results(), static fn ($r) => $r['result'] === $result));
    // Chưa từng xoá thành công: thử từng site một cho tới khi một site xong; lỗi thì dừng hẳn.
    $abort = false;
    while ((int) $db->query("SELECT COUNT(*) FROM cleanup WHERE result = 'deleted'")->fetchColumn() === 0 && $groups !== [] && !is_file($stopFile)) {
        $ip = array_key_first($groups);
        scRunWorkers([[array_shift($groups[$ip])]], $dir);
        if ($groups[$ip] === []) {
            unset($groups[$ip]);
        }
        if ($abort = $of('error') !== []) {
            break;
        }
        clearstatcache();
    }
    if (!$abort) {
        scRunWorkers(array_values($groups), $dir);
    }
    CpuMonitor::writeJson($requestFile, ['running' => false, 'end' => time(), 'aborted' => $abort, 'start' => $start] + $request);
    if ($config['telegram'] && empty($request['dry'])) {
        scNotify($of('deleted'), $of('error'));
    }
    exit(0);
}

$candidates = SiteMonitor::cleanupCandidates($db, $config, $start, isset($options['all']));
if (isset($options['ip'])) {
    $candidates = array_values(array_filter($candidates, static fn ($r) => $r['ip'] === $options['ip']));
}
if (!$dryRun) {
    $candidates = array_slice($candidates, 0, SiteMonitor::cleanupQuota($db, $config, $start));
}
$done = scProcessAll($db, $candidates, $protected, $dryRun, !$dryRun, static function () use ($start, $dryRun, $dir): bool {
    // Người dùng có thể tắt giữa chừng.
    return time() - $start > SC_BUDGET || !$dryRun && !SiteMonitor::loadConfig($dir)['autodelete'];
});
if (!$dryRun && $config['telegram']) {
    scNotify($done['deleted'], $done['error']);
}
