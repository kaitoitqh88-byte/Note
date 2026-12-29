<?php

declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

use phpseclib3\Net\SSH2;

require_once __DIR__ . '/SiteAttackBlocker.php';
require_once __DIR__ . '/SiteAttackHistory.php';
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

if (empty($_SESSION['sab_csrf'])) {
    $_SESSION['sab_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$authenticated = !empty($_SESSION['sab_authenticated'])
    && (int) ($_SESSION['sab_authenticated_at'] ?? 0) > time() - 3600;
if (!$authenticated) {
    unset($_SESSION['sab_authenticated'], $_SESSION['sab_authenticated_at']);
}

function sabEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function sabLoadVpsList(string $file): array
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

function sabConnect(array $vps): SSH2
{
    if (!class_exists(SSH2::class)) {
        throw new RuntimeException('Thiếu phpseclib. Hãy cài dependencies của Composer.');
    }
    $host = trim((string) ($vps['ip'] ?? ''));
    $username = trim((string) ($vps['username'] ?? ''));
    $password = (string) ($vps['password'] ?? '');
    $port = (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22);
    if (filter_var($host, FILTER_VALIDATE_IP) === false || $username === '' || $password === ''
        || $port < 1 || $port > 65535) {
        throw new RuntimeException('VPS thiếu IP, username, password SSH hợp lệ hoặc port hợp lệ.');
    }

    $ssh = new SSH2($host, $port, 10);
    $ssh->setTimeout(120);
    if (!\SshAuthPause::login($ssh, $username, $password, 'site_attack_blocker')) {
        throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại với VPS đã chọn.'));
    }

    return $ssh;
}

function sabRun(SSH2 $ssh, string $script): string
{
    $output = '';
    foreach (SiteAttackBlocker::buildRunCommands($script) as $command) {
        $output = $ssh->exec($command);
    }
    if (!is_string($output)) {
        throw new RuntimeException('Không nhận được kết quả từ VPS.');
    }

    return $output;
}

function sabApply(SSH2 $ssh, array $files): void
{
    $output = sabRun($ssh, SiteAttackBlocker::buildApplyScript($files));
    if (strpos($output, '__SB_OK__') !== false) {
        return;
    }
    if (strpos($output, '__SB_ROLLBACK__') !== false) {
        throw new RuntimeException("nginx -t báo lỗi nên đã khôi phục cấu hình cũ:\n" . trim(str_replace('__SB_ROLLBACK__', '', $output)));
    }

    throw new RuntimeException('Áp dụng cấu hình thất bại: ' . trim($output));
}

/** File của tiến trình tự động trên VPS; báo lỗi sớm nếu VPS thiếu python3 hoặc cron. */
function sabAgentFiles(array $siteState): array
{
    if (!$siteState['has_python'] || !$siteState['has_cron']) {
        throw new RuntimeException('VPS chưa có ' . (!$siteState['has_python'] ? 'python3' : 'dịch vụ cron đang chạy')
            . ' nên không thể tự động chặn và gỡ chặn. Chưa thay đổi gì.');
    }
    $source = file_get_contents(__DIR__ . '/site_blocker_agent.py');
    if (!is_string($source) || $source === '') {
        throw new RuntimeException('Không đọc được site_blocker_agent.py.');
    }

    return SiteAttackBlocker::buildAgentFiles($source);
}

/**
 * Bật tự động chặn cho nhiều website trên một VPS: một lần kết nối, một lần reload nginx.
 *
 * @param string[] $sites
 * @return array<string,array{status:string,blocked:int}>
 */
function sabAutoProtect($ssh, array $vps, array $sites, int $minutes): array
{
    $state = SiteAttackBlocker::parseBatchState(sabRun($ssh, SiteAttackBlocker::buildBatchStateScript($sites)));
    $agentFiles = sabAgentFiles($state);
    $protected = array_values(array_unique(array_merge(
        $state['protect'],
        SiteAttackBlocker::extractRanges((string) $vps['ip']),
        sabWhitelistFromEnv()
    )));
    $plan = SiteAttackBlocker::planBatchProtect($state['sites'], $protected, $minutes, $state['client']);
    if ($plan['files'] !== []) {
        sabApply($ssh, $plan['files'] + $agentFiles);
    }
    $counts = SiteAttackBlocker::parseAgentRun(sabRun($ssh, SiteAttackBlocker::buildAgentRunScript($sites)));
    $result = [];
    foreach ($sites as $site) {
        $result[$site] = ['status' => $plan['status'][$site] ?? 'loi', 'blocked' => $counts[$site] ?? 0];
    }

    return $result;
}

/** @return string[] danh sách tên website hợp lệ từ JSON do trang gửi lên */
function sabSiteList(string $json, int $max): array
{
    $sites = json_decode($json, true);
    if (!is_array($sites) || count($sites) > $max) {
        throw new RuntimeException('Danh sách website không hợp lệ.');
    }
    foreach ($sites as $site) {
        if (!is_string($site) || !SiteAttackBlocker::isValidSiteName($site)) {
            throw new RuntimeException('Danh sách website không hợp lệ.');
        }
    }

    return array_values(array_unique($sites));
}

/**
 * Quét một VPS và nếu được yêu cầu thì bật chặn luôn cho website bị tấn công, dùng chung một kết nối SSH.
 *
 * @param string $scope priority = chỉ website từng bị tấn công, rest = các website còn lại
 * @param string[] $skip website đã quét ở lượt ưu tiên
 */
function sabScan(array $vps, SiteAttackHistory $history, string $scope, array $skip, int $protectMinutes): array
{
    $ip = trim((string) $vps['ip']);
    $known = $history->forVps($ip);
    $only = $scope === 'priority' ? array_map('strval', array_keys($known)) : null;
    if ($only === []) {
        return ['rows' => [], 'priority_count' => 0];
    }
    $ssh = sabConnect($vps);
    $output = sabRun($ssh, SiteAttackBlocker::buildOverviewScript(10000, $only, $skip));
    $complete = strpos($output, '__SB_END__') !== false;
    $rows = SiteAttackBlocker::parseOverview($output);
    foreach ($rows as &$row) {
        $row['attacked'] = SiteAttackBlocker::isAttacked($row);
    }
    unset($row);

    $result = [];
    if (!$complete) {
        $result['warning'] = 'VPS trả lời chậm nên kết quả quét chưa đủ các website.';
    }
    // Website cũ không còn vhost thì bỏ khỏi danh sách ưu tiên, nhưng chỉ khi script đã chạy trọn vẹn.
    $missing = $complete && $only !== null ? array_diff($only, array_column($rows, 'site')) : [];
    try {
        $known = $history->record($ip, $rows, $missing);
    } catch (RuntimeException $exception) {
        $result['warning'] = $exception->getMessage();
    }
    foreach ($rows as &$row) {
        $row['times'] = $known[$row['site']]['times'] ?? 0;
        $row['last'] = $known[$row['site']]['last'] ?? 0;
    }
    unset($row);

    $attacked = array_column(array_filter($rows, static fn (array $row): bool => $row['attacked']), 'site');
    if ($protectMinutes > 0 && $attacked !== []) {
        try {
            $result['protect'] = sabAutoProtect($ssh, $vps, $attacked, $protectMinutes);
        } catch (Throwable $exception) {
            // Lỗi khi bật chặn không được làm mất kết quả quét.
            $result['protect_error'] = $exception->getMessage();
        }
    }

    return $result + ['rows' => $rows, 'priority_count' => count($known)];
}

/** Thời gian còn lại của một mục chặn, dạng dễ đọc. */
function sabRemaining(?int $expiry, int $now): string
{
    if ($expiry === null) {
        return 'Vĩnh viễn';
    }
    $minutes = (int) ceil(($expiry - $now) / 60);
    if ($minutes <= 0) {
        return 'Đang chờ gỡ';
    }

    return 'Còn ' . ($minutes >= 60 ? intdiv($minutes, 60) . ' giờ ' : '') . ($minutes % 60) . ' phút';
}

function sabIsValidVpsId(string $vpsId, array $vpsList): bool
{
    return $vpsId !== '' && ctype_digit($vpsId) && array_key_exists((int) $vpsId, $vpsList);
}

function sabWhitelistFromEnv(): array
{
    $value = toolEnv('SITE_BLOCKER_WHITELIST');

    return SiteAttackBlocker::extractRanges(is_string($value) ? $value : '');
}

$history = new SiteAttackHistory(__DIR__ . '/data/site_attack_blocker/history.json');
$vpsList = [];
$selectedVpsId = (string) ($_POST['vps_id'] ?? '');
$selectedSite = (string) ($_POST['site'] ?? '');
$siteState = null;
$analysis = null;
$blocklist = [];
$protectedRanges = [];
$message = '';
$error = '';
$secureConnection = $isHttps || $isLoopback;
$authenticated = $authenticated && $passwordConfigured && $secureConnection;

try {
    $vpsList = sabLoadVpsList(__DIR__ . '/vps.json');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}

// API JSON: quét tổng quan một VPS. Trang gọi song song cho nhiều VPS đã chọn.
// auto_protect_json: phân tích và bật tự động chặn cho các website bị tấn công vừa quét được trên một VPS.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['overview_json', 'auto_protect_json'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (int $status, array $payload): void {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    };
    $vpsId = (string) ($_POST['vps_id'] ?? '');
    if (!hash_equals((string) $_SESSION['sab_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $respond(403, ['error' => 'Phiên không hợp lệ. Hãy tải lại trang.']);
    }
    if (!$authenticated) {
        $respond(401, ['error' => 'Phiên đăng nhập đã hết hạn.']);
    }
    if ($error !== '' || !sabIsValidVpsId($vpsId, $vpsList)) {
        $respond(400, ['error' => $error !== '' ? $error : 'VPS không hợp lệ.']);
    }
    // Nhả khóa session để các request quét VPS khác chạy song song.
    session_write_close();
    try {
        set_time_limit(300);
        $minutes = (string) ($_POST['block_minutes'] ?? '0');
        if (!ctype_digit($minutes) || strlen($minutes) > 5 || (int) $minutes > 43200) {
            throw new RuntimeException('Số phút chặn phải từ 1 đến 43200.');
        }
        $vps = $vpsList[(int) $vpsId];
        if ($_POST['action'] === 'auto_protect_json') {
            $sites = sabSiteList((string) ($_POST['sites'] ?? ''), 500);
            if ($sites === [] || (int) $minutes < 1) {
                throw new RuntimeException('Thiếu website hoặc số phút chặn.');
            }
            $respond(200, ['vps_id' => $vpsId, 'sites' => sabAutoProtect(sabConnect($vps), $vps, $sites, (int) $minutes)]);
        }
        $scope = ($_POST['scope'] ?? '') === 'priority' ? 'priority' : 'rest';
        $skip = sabSiteList((string) ($_POST['skip'] ?? '[]'), 5000);
        $respond(200, ['vps_id' => $vpsId] + sabScan($vps, $history, $scope, $skip, (int) $minutes));
    } catch (Throwable $exception) {
        $respond(200, ['vps_id' => $vpsId, 'error' => $exception->getMessage()]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if (!$passwordConfigured) {
        $error = 'Công cụ chưa bật. Hãy cấu hình VPS_DNS_TOOL_PASSWORD dài ít nhất 16 ký tự cho PHP.';
    } elseif (!$secureConnection) {
        $error = 'Hãy truy cập bằng HTTPS trước khi đăng nhập.';
    } elseif (!hash_equals((string) $_SESSION['sab_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        $lockoutUntil = (int) ($_SESSION['sab_lockout_until'] ?? 0);
        if ($lockoutUntil > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $attempts = (int) ($_SESSION['sab_failed_attempts'] ?? 0) + 1;
            $_SESSION['sab_failed_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['sab_lockout_until'] = time() + 900;
                unset($_SESSION['sab_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            } else {
                $error = 'Mật khẩu không đúng.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['sab_authenticated'] = true;
            $_SESSION['sab_authenticated_at'] = time();
            $_SESSION['sab_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['sab_failed_attempts'], $_SESSION['sab_lockout_until']);
            $authenticated = true;
            $message = 'Đăng nhập thành công.';
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['sab_authenticated'], $_SESSION['sab_authenticated_at']);
        $_SESSION['sab_csrf'] = bin2hex(random_bytes(32));
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    } elseif (!$authenticated) {
        $error = 'Vui lòng đăng nhập.';
    } elseif (!sabIsValidVpsId($selectedVpsId, $vpsList)) {
        $error = 'Vui lòng chọn VPS hợp lệ.';
    } elseif (!in_array($action, ['analyze', 'block', 'unblock', 'uninstall', 'auto_save'], true)) {
        $error = 'Thao tác không hợp lệ.';
    } elseif (!SiteAttackBlocker::isValidSiteName($selectedSite)) {
        $error = 'Website không hợp lệ.';
    } else {
        // Các thao tác dưới đây không ghi session; nhả khóa để nhiều request ajax chạy song song.
        session_write_close();
        try {
            set_time_limit(180);
            $vps = $vpsList[(int) $selectedVpsId];
            $ssh = sabConnect($vps);

            {
                $siteState = SiteAttackBlocker::parseSiteState(sabRun($ssh, SiteAttackBlocker::buildSiteStateScript($selectedSite)));
                if ($siteState['vhost'] === null) {
                    throw new RuntimeException('Không tìm thấy vhost nginx của ' . $selectedSite . '.');
                }
                $protectedRanges = array_values(array_unique(array_merge(
                    $siteState['protect'],
                    SiteAttackBlocker::extractRanges((string) $vps['ip']),
                    sabWhitelistFromEnv(),
                    $siteState['auto']['whitelist']
                )));
                $blocklist = SiteAttackBlocker::parseBlocklist($siteState['list']);

                if ($action === 'block') {
                    $added = 0;
                    $minutesRaw = (string) ($_POST['block_minutes'] ?? '0');
                    if (!ctype_digit($minutesRaw) || strlen($minutesRaw) > 5 || (int) $minutesRaw > 43200) {
                        throw new RuntimeException('Thời hạn chặn không hợp lệ.');
                    }
                    $minutes = (int) $minutesRaw;
                    $skipped = [];
                    $notes = is_array($_POST['notes'] ?? null) ? $_POST['notes'] : [];
                    $candidates = [];
                    foreach ((array) ($_POST['ips'] ?? []) as $ip) {
                        $candidates[] = [(string) $ip, (string) ($notes[(string) $ip] ?? 'tu phan tich log')];
                    }
                    foreach (preg_split('/[\s,]+/', (string) ($_POST['manual'] ?? '')) ?: [] as $token) {
                        if ($token !== '') {
                            $candidates[] = [$token, 'them tay'];
                        }
                    }
                    foreach ($candidates as [$raw, $note]) {
                        try {
                            $entry = SiteAttackBlocker::normalizeEntry($raw);
                        } catch (InvalidArgumentException $exception) {
                            $skipped[] = $exception->getMessage();
                            continue;
                        }
                        if (SiteAttackBlocker::conflictsWithProtected($entry, $protectedRanges)) {
                            $skipped[] = $entry . ' thuộc Cloudflare, whitelist hoặc IP nội bộ';
                            continue;
                        }
                        // Mục tạm thời được phép ghi đè để đổi thời hạn; mục vĩnh viễn giữ nguyên.
                        if (!isset($blocklist[$entry]) || SiteAttackBlocker::entryExpiry($blocklist[$entry]) !== null) {
                            $blocklist[$entry] = SiteAttackBlocker::buildNote($note, $minutes, $siteState['now']);
                            $added++;
                        }
                    }
                    if (count($blocklist) > 20000) {
                        throw new RuntimeException('Danh sách chặn vượt quá 20.000 mục.');
                    }
                    $files = SiteAttackBlocker::buildInstallFiles($selectedSite, $siteState['vhost'], $blocklist);
                    if (SiteAttackBlocker::hasTemporaryEntries($blocklist)) {
                        $files += sabAgentFiles($siteState);
                    }
                    sabApply($ssh, $files);
                    $message = 'Đã chặn ' . $added . ' mục cho ' . $selectedSite . ($minutes > 0 ? ' trong ' . $minutes . ' phút' : ' vĩnh viễn')
                        . ' (tổng ' . count($blocklist) . ').';
                    if (!SiteAttackBlocker::hasHook($siteState['vhost'])) {
                        $message .= ' Đã bật bảo vệ và bắt đầu ghi log IP thật.';
                    }
                    if ($skipped !== []) {
                        $error = 'Bỏ qua: ' . implode('; ', array_slice($skipped, 0, 10));
                    }
                } elseif ($action === 'unblock') {
                    $removed = 0;
                    foreach ((array) ($_POST['entries'] ?? []) as $entry) {
                        try {
                            $entry = SiteAttackBlocker::normalizeEntry((string) $entry, false);
                        } catch (InvalidArgumentException $exception) {
                            continue;
                        }
                        if (isset($blocklist[$entry])) {
                            unset($blocklist[$entry]);
                            $removed++;
                        }
                    }
                    sabApply($ssh, SiteAttackBlocker::buildInstallFiles($selectedSite, $siteState['vhost'], $blocklist));
                    $message = 'Đã gỡ chặn ' . $removed . ' mục.';
                } elseif ($action === 'auto_save') {
                    $config = SiteAttackBlocker::normalizeAutoConfig([
                        'enabled' => ($_POST['auto_enabled'] ?? '') === '1',
                        'block_minutes' => $_POST['auto_block_minutes'] ?? '',
                        'window_minutes' => $_POST['auto_window_minutes'] ?? '',
                        'thresholds' => is_array($_POST['auto_thresholds'] ?? null) ? $_POST['auto_thresholds'] : [],
                        'whitelist' => is_string($_POST['auto_whitelist'] ?? null) ? $_POST['auto_whitelist'] : '',
                    ]);
                    // IP vừa bỏ khỏi whitelist không còn được bảo vệ, nên tính lại thay vì dùng $protectedRanges cũ.
                    $protectedRanges = array_values(array_unique(array_merge(
                        $siteState['protect'],
                        SiteAttackBlocker::extractRanges((string) $vps['ip']),
                        sabWhitelistFromEnv(),
                        $config['whitelist']
                    )));
                    $files = [];
                    if ($config['enabled'] || SiteAttackBlocker::hasHook($siteState['vhost'])) {
                        foreach (array_keys($blocklist) as $entry) {
                            if (SiteAttackBlocker::conflictsWithProtected((string) $entry, $protectedRanges)) {
                                unset($blocklist[$entry]);
                            }
                        }
                        $files = SiteAttackBlocker::buildInstallFiles($selectedSite, $siteState['vhost'], $blocklist);
                    }
                    if ($config['enabled']) {
                        $files += sabAgentFiles($siteState);
                    }
                    $files[SiteAttackBlocker::sitePaths($selectedSite)['auto']] = SiteAttackBlocker::buildAutoConfigJson($config, $protectedRanges);
                    sabApply($ssh, $files);
                    $message = $config['enabled']
                        ? 'Đã bật tự động cho ' . $selectedSite . ': mỗi phút phân tích log ' . $config['window_minutes']
                            . ' phút gần nhất, chặn IP vượt ngưỡng và tự gỡ sau ' . $config['block_minutes'] . ' phút.'
                        : 'Đã tắt tự động cho ' . $selectedSite . '. Các mục tạm thời đang chặn vẫn được gỡ khi hết hạn.';
                } elseif ($action === 'uninstall') {
                    sabApply($ssh, SiteAttackBlocker::buildUninstallFiles($selectedSite, $siteState['vhost']));
                    $blocklist = [];
                    $message = 'Đã tắt bảo vệ và xóa danh sách chặn của ' . $selectedSite . '.';
                }

                if ($action !== 'analyze') {
                    $siteState = SiteAttackBlocker::parseSiteState(sabRun($ssh, SiteAttackBlocker::buildSiteStateScript($selectedSite)));
                    $blocklist = SiteAttackBlocker::parseBlocklist($siteState['list']);
                }
                $analysis = SiteAttackBlocker::analyze($siteState['log_lines'], $protectedRanges);
            }
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }
    }
}

$csrf = (string) $_SESSION['sab_csrf'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === '1') {
    // Ajax chỉ cần khung chi tiết, không dựng lại menu và danh sách VPS.
    header('Content-Type: text/html; charset=utf-8');
    if ($message !== '') {
        echo '<p class="sab-message">' . sabEscape($message) . '</p>';
    }
    if ($error !== '') {
        echo '<p class="sab-error">' . sabEscape($error) . '</p>';
    }
    if ($authenticated && is_array($siteState) && is_array($analysis)) {
        include __DIR__ . '/includes/site_attack_detail.php';
    }
    exit;
}
$priorityByVps = $authenticated ? $history->all() : [];
$currentPage = 'site_attack_blocker';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chặn tấn công theo Website</title>
    <style>
        .sab-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .sab-card { max-width: 1300px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .sab-page h1, .sab-page h2, .sab-page h3, .sab-page p, .sab-page label, .sab-page li { color: #fff; }
        .sab-page input, .sab-page select, .sab-page textarea { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .sab-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .sab-page button.danger { background: #8c2525; border-color: #e27d7d; }
        .sab-page button.small { padding: 4px 9px; margin: 0; }
        .sab-table { width: 100%; margin-top: 14px; border-collapse: collapse; font-size: 14px; }
        .sab-table th, .sab-table td { color: #fff; padding: 7px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; }
        .sab-table td.num, .sab-table th.num { text-align: right; font-variant-numeric: tabular-nums; }
        .sab-table code, .sab-page code { color: #cfe9d5; overflow-wrap: anywhere; }
        .sab-table tr.hot td { background: #2a1d1d; }
        .sab-muted { color: #9fb3a5 !important; font-size: 13px; }
        .sab-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .sab-message { color: #a4ffb2 !important; white-space: pre-wrap; }
        .sab-error { color: #ff9a9a !important; white-space: pre-wrap; }
        .sab-row { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; }
        #sab-detail { scroll-margin-top: 12px; }
        #sab-detail[aria-busy="true"] { opacity: .55; pointer-events: none; }
        .sab-badge[hidden] { display: none; }
        .sab-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; background: #2f3d33; }
        .sab-badge.on { background: #255a37; }
        .sab-badge.warn { background: #6b4b12; }
        .sab-badge.err { background: #6b1f1f; }
        .sab-vps-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 4px 12px; max-height: 260px; overflow-y: auto; margin: 10px 0; padding: 10px; border: 1px solid #39483d; border-radius: 6px; }
        .sab-vps-item { font-size: 14px; cursor: pointer; }
        .sab-vps-item[hidden] { display: none; }
        #sab-vps-errors li { color: #ff9a9a; }
        @media (max-width: 768px) {
            .sab-page { margin-left: 0; padding: 16px; }
            .sab-table { display: block; overflow-x: auto; }
        }
    </style>
</head>
<body>
<main class="sab-page">
    <section class="sab-card">
        <h1>Chặn tấn công theo từng Website</h1>
        <p>Phân tích log truy cập của từng website trên VPS aaPanel và chặn IP tấn công ngay trong nginx của riêng website đó.
            Không dùng Fail2ban; chặn được cả website chạy sau Cloudflare (dựa trên <code>CF-Connecting-IP</code>).</p>
        <div class="sab-note">
            IP Cloudflare, IP của chính VPS, IP nội bộ và whitelist (<code>ignoreip</code> của Fail2ban, biến
            <code>SITE_BLOCKER_WHITELIST</code>) không bao giờ bị chặn. Mỗi lần áp dụng đều chạy <code>nginx -t</code>;
            nếu lỗi sẽ tự khôi phục cấu hình cũ. Nếu sửa website trong aaPanel làm mất hook, công cụ sẽ báo để cài lại.
        </div>

        <?php if (!$passwordConfigured): ?>
            <p class="sab-error">Công cụ chưa bật. Hãy cấu hình biến môi trường <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự cho PHP.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="sab-error">Hãy truy cập trang này bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="sab-error">Không tìm thấy <code>vendor/autoload.php</code>; SSH chưa khả dụng.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= sabEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php else: ?>
            <div class="sab-row" style="justify-content: space-between">
                <h2 style="margin: 0">Chọn VPS cần quét</h2>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= sabEscape($csrf) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Đăng xuất</button>
                </form>
            </div>
            <div class="sab-row">
                <input type="search" id="sab-vps-filter" placeholder="Lọc theo IP hoặc tên VPS" style="min-width: 260px">
                <button type="button" class="small" id="sab-vps-all">Chọn tất cả</button>
                <button type="button" class="small" id="sab-vps-none">Bỏ chọn</button>
                <label for="sab-concurrency" class="sab-muted">Quét song song</label>
                <select id="sab-concurrency"><?php foreach ([1, 2, 4, 6, 8] as $n): ?><option value="<?= $n ?>" <?= $n === 4 ? 'selected' : '' ?>><?= $n ?> VPS</option><?php endforeach; ?></select>
            </div>
            <div class="sab-vps-grid" id="sab-vps-grid">
                <?php foreach ($vpsList as $index => $vps): ?>
                    <?php if (is_array($vps) && !empty($vps['ip'])): ?>
                        <?php $label = trim((string) ($vps['info'] ?? $vps['name'] ?? ''));
                        $priority = $priorityByVps[trim((string) $vps['ip'])] ?? [];
                        $label = ($label !== '' ? $label . ' - ' : '') . (string) $vps['ip']; ?>
                        <label class="sab-vps-item" data-search="<?= sabEscape(strtolower($label)) ?>">
                            <input type="checkbox" class="sab-vps" value="<?= (int) $index ?>" data-label="<?= sabEscape($label) ?>"
                                data-priority="<?= count($priority) ?>" data-last="<?= $priority === [] ? 0 : max(array_column($priority, 'last')) ?>"
                                <?= $selectedVpsId === (string) $index ? 'checked' : '' ?>>
                            <?= sabEscape($label) ?>
                            <span class="sab-badge warn sab-priority" title="Website từng bị tấn công, được kiểm tra trước" <?= $priority === [] ? 'hidden' : '' ?>><?= count($priority) ?> ưu tiên</span>
                        </label>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <div class="sab-row">
                <label><input type="checkbox" id="sab-auto-protect" checked> Quét xong thì tự phân tích và chặn cho website bị tấn công</label>
                <label>Tự gỡ sau <input type="number" id="sab-auto-minutes" min="1" max="43200" value="60" style="width: 80px"> phút</label>
            </div>
            <p class="sab-muted">Áp dụng cho website có từ 10 lần dò mật khẩu hoặc quét file, hoặc có IP gửi từ 120 request/phút trong 2 giờ gần nhất.
                Công cụ sẽ cài tiến trình tự động, sửa vhost các website đó và reload nginx một lần cho mỗi VPS. Website bạn đã chủ động tắt tự động thì giữ nguyên.</p>
            <button type="button" id="sab-scan">Quét các VPS đã chọn (2 giờ gần nhất)</button>
            <button type="button" id="sab-scan-priority" title="Chỉ kiểm tra các website từng bị tấn công trong <?= SiteAttackHistory::KEEP_DAYS ?> ngày qua">Kiểm tra nhanh site ưu tiên</button>
            <span class="sab-muted" id="sab-scan-status" role="status"></span>
        <?php endif; ?>

        <?php if ($message !== ''): ?><p class="sab-message"><?= sabEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="sab-error"><?= sabEscape($error) ?></p><?php endif; ?>
    </section>

    <?php if ($authenticated): ?>
        <section class="sab-card" id="sab-overview" hidden>
            <h2>Website trên các VPS đã quét (<span id="sab-site-count">0</span>)</h2>
            <p class="sab-muted">Đếm trong 2 giờ gần nhất từ 10.000 dòng log cuối của mỗi site, sắp xếp theo số request tấn công.
                Website từng bị tấn công được lưu <?= SiteAttackHistory::KEEP_DAYS ?> ngày và kiểm tra trước ở các lần quét sau. “Phân tích” mở ngay bên dưới bảng.</p>
            <ul id="sab-vps-errors"></ul>
            <div class="sab-row">
                <input type="search" id="sab-site-filter" placeholder="Lọc website" style="min-width: 260px">
                <label class="sab-muted"><input type="checkbox" id="sab-only-attacked"> Chỉ site có tấn công</label>
            </div>
            <table class="sab-table">
                <thead><tr><th>VPS</th><th>Website</th><th class="num">Request</th><th class="num">Dò mật khẩu</th><th class="num">Quét file</th><th class="num">Đỉnh/phút</th><th>Bảo vệ</th><th>Tự động</th><th class="num">IP đang chặn</th><th>Kết quả</th><th></th></tr></thead>
                <tbody id="sab-overview-body"></tbody>
            </table>
        </section>
    <?php endif; ?>

    <div id="sab-detail" aria-live="polite">
        <?php if ($authenticated && is_array($siteState) && is_array($analysis)) {
            include __DIR__ . '/includes/site_attack_detail.php';
        } ?>
    </div>
</main>
<script>
(function () {
    const scanButton = document.getElementById('sab-scan');
    const scanButtons = [scanButton, document.getElementById('sab-scan-priority')];
    if (!scanButton) {
        return;
    }
    const csrf = <?= json_encode($csrf) ?>;
    const storageKey = 'sab_selected_vps';
    const boxes = Array.from(document.querySelectorAll('input.sab-vps'));
    const status = document.getElementById('sab-scan-status');
    const overview = document.getElementById('sab-overview');
    const body = document.getElementById('sab-overview-body');
    const errors = document.getElementById('sab-vps-errors');
    const siteFilter = document.getElementById('sab-site-filter');
    const onlyAttacked = document.getElementById('sab-only-attacked');
    let rows = [];
    let refreshTimer = 0;

    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(saved) && !boxes.some(function (b) { return b.checked; })) {
            boxes.forEach(function (b) { b.checked = saved.indexOf(b.value) !== -1; });
        }
    } catch (e) { /* bỏ qua lựa chọn đã lưu bị hỏng */ }

    function saveSelection() {
        localStorage.setItem(storageKey, JSON.stringify(boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; })));
    }
    boxes.forEach(function (b) { b.addEventListener('change', saveSelection); });

    document.getElementById('sab-vps-filter').addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('.sab-vps-item').forEach(function (item) {
            item.hidden = q !== '' && item.dataset.search.indexOf(q) === -1;
        });
    });
    function setVisible(checked) {
        document.querySelectorAll('.sab-vps-item').forEach(function (item) {
            if (!item.hidden) { item.querySelector('input').checked = checked; }
        });
        saveSelection();
    }
    document.getElementById('sab-vps-all').addEventListener('click', function () { setVisible(true); });
    document.getElementById('sab-vps-none').addEventListener('click', function () { setVisible(false); });

    function el(tag, text, className) {
        const node = document.createElement(tag);
        if (text !== undefined && text !== null) { node.textContent = String(text); }
        if (className) { node.className = className; }
        return node;
    }
    function hidden(name, value) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        return input;
    }

    function render() {
        const q = siteFilter.value.trim().toLowerCase();
        const visible = rows.filter(function (r) {
            return (q === '' || r.site.toLowerCase().indexOf(q) !== -1 || r.vpsLabel.toLowerCase().indexOf(q) !== -1)
                && (!onlyAttacked.checked || r.brute + r.scan > 0 || isAttacked(r));
        });
        visible.sort(function (a, b) { return b.attacked - a.attacked || (b.brute + b.scan) - (a.brute + a.scan) || b.times - a.times || b.requests - a.requests; });
        body.replaceChildren();
        visible.forEach(function (r) {
            const tr = el('tr', null, isAttacked(r) ? 'hot' : '');
            tr.appendChild(el('td', r.vpsIp, 'sab-muted'));
            const siteCell = el('td');
            siteCell.appendChild(el('code', r.site));
            if (r.times > 0) {
                const badge = el('span', 'Ưu tiên' + (r.times > 1 ? ' · ' + r.times + ' đợt' : ''), 'sab-badge warn');
                badge.title = 'Lần gần nhất bị tấn công: ' + new Date(r.last * 1000).toLocaleString('vi-VN');
                siteCell.append(' ', badge);
            }
            tr.appendChild(siteCell);
            [r.requests, r.brute, r.scan, r.peak].forEach(function (n) { tr.appendChild(el('td', n.toLocaleString('vi-VN'), 'num')); });
            const prot = el('td');
            prot.appendChild(r.hooked ? el('span', 'Đang bật', 'sab-badge on')
                : (r.blocked > 0 ? el('span', 'Mất hook', 'sab-badge warn') : el('span', 'Chưa bật', 'sab-badge')));
            tr.appendChild(prot);
            const auto = el('td');
            auto.appendChild(r.auto ? el('span', 'Đang bật', 'sab-badge on') : el('span', 'Tắt', 'sab-badge'));
            tr.appendChild(auto);
            tr.appendChild(el('td', r.blocked.toLocaleString('vi-VN'), 'num'));
            tr.appendChild(el('td', r.result || '', r.failed ? 'sab-error' : 'sab-muted'));
            const actionCell = el('td');
            const form = document.createElement('form');
            form.method = 'post';
            form.className = 'sab-ajax';
            form.appendChild(hidden('csrf_token', csrf));
            form.appendChild(hidden('vps_id', r.vpsId));
            form.appendChild(hidden('site', r.site));
            form.appendChild(hidden('action', 'analyze'));
            const button = el('button', 'Phân tích', 'small');
            button.type = 'submit';
            form.appendChild(button);
            actionCell.appendChild(form);
            tr.appendChild(actionCell);
            body.appendChild(tr);
        });
        document.getElementById('sab-site-count').textContent = visible.length + ' / ' + rows.length;
    }
    siteFilter.addEventListener('input', render);
    onlyAttacked.addEventListener('change', render);

    function isAttacked(r) { return r.attacked; }

    const autoProtect = document.getElementById('sab-auto-protect');
    const autoMinutes = document.getElementById('sab-auto-minutes');
    const autoLabels = {
        'moi': 'Vừa bật tự động', 'cai-lai': 'Đã cài lại bảo vệ', 'da-bat': 'Đã bật từ trước',
        'da-tat': 'Bỏ qua: bạn đã tắt tự động', 'loi': 'Không bật được: vhost không hợp lệ'
    };
    try {
        autoProtect.checked = localStorage.getItem('sab_auto_protect') !== '0';
        autoMinutes.value = localStorage.getItem('sab_auto_minutes') || '60';
    } catch (e) { /* dùng mặc định */ }
    autoProtect.addEventListener('change', function () { localStorage.setItem('sab_auto_protect', autoProtect.checked ? '1' : '0'); });
    autoMinutes.addEventListener('change', function () { if (autoMinutes.checkValidity()) { localStorage.setItem('sab_auto_minutes', autoMinutes.value); } });

    async function postJson(fields) {
        const data = new FormData();
        data.append('csrf_token', csrf);
        Object.keys(fields).forEach(function (key) { data.append(key, fields[key]); });
        const response = await fetch(window.location.pathname, { method: 'POST', body: data, credentials: 'same-origin' });
        let json;
        try {
            json = await response.json();
        } catch (e) {
            throw new Error('Máy chủ trả lời không hợp lệ (HTTP ' + response.status + ').');
        }
        if (json.error) { throw new Error(json.error); }
        return json;
    }

    // Ghi kết quả bật chặn vào các dòng. Trả về true nếu có website vừa được bật.
    function applyProtect(targets, sites) {
        let fresh = false;
        targets.forEach(function (r) {
            const s = sites[r.site] || { status: 'loi', blocked: 0 };
            r.failed = s.status === 'loi';
            r.blocked = s.blocked;
            if (s.status === 'moi' || s.status === 'cai-lai') { fresh = true; }
            if (s.status !== 'loi' && s.status !== 'da-tat') { r.hooked = true; r.auto = true; }
            // Lần cập nhật sau 90 giây trả về "da-bat"; giữ nhãn "vừa bật" của lượt quét này.
            r.label = r.label && s.status === 'da-bat' ? r.label : autoLabels[s.status];
            r.result = r.label + (s.blocked > 0 ? ', đang chặn ' + s.blocked + ' IP' : (r.auto && !r.failed ? ', chưa có IP vượt ngưỡng' : ''));
        });
        return fresh;
    }
    function failProtect(targets, message) {
        targets.forEach(function (r) { r.failed = true; r.result = 'Lỗi bật chặn: ' + message; });
    }

    /** Chạy fn cho từng phần tử, tối đa n việc cùng lúc. */
    async function pool(items, n, fn) {
        const queue = items.slice();
        await Promise.all(Array.from({ length: Math.min(n, queue.length) }, async function () {
            while (queue.length > 0) { await fn(queue.shift()); }
        }));
    }

    async function scan(priorityOnly) {
        const selected = boxes.filter(function (b) { return b.checked; });
        if (selected.length === 0) {
            status.textContent = 'Hãy chọn ít nhất một VPS.';
            return;
        }
        const protect = autoProtect.checked;
        const minutes = autoMinutes.value;
        if (protect && (!autoMinutes.checkValidity() || minutes === '')) {
            status.textContent = 'Số phút tự gỡ phải từ 1 đến 43200.';
            return;
        }
        // VPS có website bị tấn công gần đây nhất được kiểm tra trước.
        const priority = selected.filter(function (b) { return Number(b.dataset.priority) > 0; })
            .sort(function (a, b) { return Number(b.dataset.last) - Number(a.dataset.last); });
        if (priorityOnly && priority.length === 0) {
            status.textContent = 'Các VPS đã chọn chưa có website ưu tiên nào. Hãy quét đầy đủ trước.';
            return;
        }
        const concurrency = parseInt(document.getElementById('sab-concurrency').value, 10) || 4;
        const refresh = [];
        const failed = new Set();
        const finished = new Map(); // VPS -> promise của lượt ưu tiên
        clearTimeout(refreshTimer);
        rows = [];
        errors.replaceChildren();
        overview.hidden = false;
        scanButtons.forEach(function (b) { b.disabled = true; });
        const total = priorityOnly ? priority.length : selected.length;
        let done = 0;

        async function scanOne(box, scope) {
            const label = box.dataset.label;
            try {
                const json = await postJson({
                    action: 'overview_json', vps_id: box.value, scope: scope, block_minutes: protect ? minutes : '0',
                    skip: JSON.stringify(rows.filter(function (r) { return r.vpsId === box.value; }).map(function (r) { return r.site; }))
                });
                json.rows.forEach(function (r) {
                    r.vpsId = box.value;
                    r.vpsLabel = label;
                    r.vpsIp = label.split(' - ').pop();
                    rows.push(r);
                });
                const targets = json.rows.filter(isAttacked);
                if (json.protect && applyProtect(targets, json.protect)) { refresh.push([box, targets]); }
                if (json.protect_error) { failProtect(targets, json.protect_error); }
                if (json.warning) { errors.appendChild(el('li', label + ': ' + json.warning)); }
                box.dataset.priority = json.priority_count;
                if (targets.length > 0) { box.dataset.last = Math.floor(Date.now() / 1000); }
                const badge = box.parentElement.querySelector('.sab-priority');
                badge.textContent = json.priority_count + ' ưu tiên';
                badge.hidden = json.priority_count === 0;
            } catch (e) {
                failed.add(box);
                errors.appendChild(el('li', label + ': ' + e.message));
            }
            render();
        }

        const jobs = priority.map(function (box) {
            let resolve;
            finished.set(box, new Promise(function (r) { resolve = r; }));
            return async function () { await scanOne(box, 'priority'); resolve(); if (priorityOnly) { done++; } };
        });
        if (!priorityOnly) {
            priority.concat(selected.filter(function (b) { return !finished.has(b); })).forEach(function (box) {
                jobs.push(async function () {
                    await finished.get(box);
                    // VPS đã lỗi ở lượt ưu tiên thì không đăng nhập SSH thêm lần nữa.
                    if (!failed.has(box)) { await scanOne(box, 'rest'); }
                    done++;
                });
            });
        }
        const progress = function () {
            status.textContent = 'Đang quét ' + done + ' / ' + total + ' VPS…' + (priority.length > 0 ? ' Website ưu tiên được kiểm tra trước.' : '');
        };
        progress();
        await pool(jobs, concurrency, async function (job) { await job(); progress(); });
        scanButtons.forEach(function (b) { b.disabled = false; });

        const attacked = rows.filter(isAttacked);
        let summary = (priorityOnly ? 'Đã kiểm tra ' + rows.length + ' website ưu tiên trên ' + total + ' VPS'
            : 'Đã quét xong ' + total + ' VPS, ' + rows.length + ' website')
            + (failed.size ? ', ' + failed.size + ' VPS lỗi. ' : '. ')
            + (attacked.length === 0 ? 'Không có website nào bị tấn công.' : attacked.length + ' website bị tấn công'
                + (protect ? ', ' + attacked.filter(function (r) { return r.auto && !r.failed; }).length + ' website đang được tự động chặn.' : '.'));
        status.textContent = summary;
        if (refresh.length > 0) {
            // Website vừa bật mới bắt đầu ghi IP thật, nên phân tích lại sau 90 giây để có số IP bị chặn.
            status.textContent = summary + ' Tự cập nhật số IP bị chặn sau 90 giây…';
            refreshTimer = setTimeout(async function () {
                scanButtons.forEach(function (b) { b.disabled = true; });
                await pool(refresh, concurrency, async function (item) {
                    try {
                        const json = await postJson({
                            action: 'auto_protect_json', vps_id: item[0].value, block_minutes: minutes,
                            sites: JSON.stringify(item[1].map(function (r) { return r.site; }))
                        });
                        applyProtect(item[1], json.sites);
                    } catch (e) {
                        failProtect(item[1], e.message);
                    }
                    render();
                });
                scanButtons.forEach(function (b) { b.disabled = false; });
                status.textContent = summary + ' Đã cập nhật số IP bị chặn.';
            }, 90000);
        }
    }
    scanButton.addEventListener('click', function () { scan(false); });
    document.getElementById('sab-scan-priority').addEventListener('click', function () { scan(true); });

    // Phân tích, chặn, gỡ chặn, lưu tự động, tắt bảo vệ: gửi ajax và chỉ thay khung chi tiết.
    const detail = document.getElementById('sab-detail');
    let detailRequest = 0;
    async function submitDetail(form, submitter) {
        const data = new FormData(form);
        if (submitter && submitter.name) { data.set(submitter.name, submitter.value); }
        data.set('ajax', '1');
        const request = ++detailRequest;
        const fromTable = !detail.contains(form);
        if (fromTable) {
            detail.replaceChildren(el('p', 'Đang phân tích ' + data.get('site') + '…', 'sab-muted'));
            detail.scrollIntoView({ behavior: 'smooth' });
        }
        detail.setAttribute('aria-busy', 'true');
        let html = '';
        let failure = '';
        try {
            const response = await fetch(window.location.pathname, { method: 'POST', body: data, credentials: 'same-origin' });
            html = await response.text();
            if (!response.ok) { failure = 'Máy chủ báo lỗi HTTP ' + response.status + '.'; }
        } catch (e) {
            failure = 'Không gửi được yêu cầu: ' + e.message;
        }
        if (request !== detailRequest) { return; } // người dùng đã mở website khác
        detail.removeAttribute('aria-busy');
        if (failure !== '') {
            detail.prepend(el('p', failure, 'sab-error'));
        } else {
            const parsed = new DOMParser().parseFromString(html, 'text/html');
            const hasDetail = parsed.getElementById('sab-detail-head') !== null;
            // Lỗi không kèm khung chi tiết (mất SSH, hết phiên) thì giữ nguyên những gì đang xem.
            if (hasDetail || fromTable) { detail.replaceChildren(); }
            detail.querySelectorAll(':scope > p').forEach(function (p) { p.remove(); });
            detail.prepend.apply(detail, Array.from(parsed.body.childNodes));
            const head = document.getElementById('sab-detail-head');
            const row = hasDetail && rows.find(function (r) { return r.vpsId === head.dataset.vps && r.site === head.dataset.site; });
            if (row) {
                row.hooked = head.dataset.hooked === '1';
                row.auto = head.dataset.auto === '1';
                row.blocked = Number(head.dataset.blocked); row.result = '';
                render();
            }
        }
        detail.scrollIntoView({ behavior: 'smooth' });
    }
    document.addEventListener('submit', function (event) {
        if (event.target.matches('.sab-ajax') || detail.contains(event.target)) {
            event.preventDefault();
            submitDetail(event.target, event.submitter);
        }
    });
    document.addEventListener('change', function (event) {
        if (event.target.id === 'sab-select-suggested') {
            detail.querySelectorAll('input.sab-suggested').forEach(function (box) { box.checked = event.target.checked; });
        }
    });
})();

</script>
</body>
</html>
