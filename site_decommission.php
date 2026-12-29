<?php

declare(strict_types=1);
require_once __DIR__ . '/SshAuthPause.php';

use phpseclib3\Net\SSH2;

require_once __DIR__ . '/SiteDecommissioner.php';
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

session_set_cookie_params(['httponly' => true, 'secure' => $isHttps, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['sd_csrf'])) {
    $_SESSION['sd_csrf'] = bin2hex(random_bytes(32));
}

$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = strlen($toolPassword) >= 16;
$secureConnection = $isHttps || $isLoopback;
$authenticated = !empty($_SESSION['sd_authenticated'])
    && (int) ($_SESSION['sd_authenticated_at'] ?? 0) > time() - 3600
    && $passwordConfigured && $secureConnection;
if (!$authenticated) {
    unset($_SESSION['sd_authenticated'], $_SESSION['sd_authenticated_at']);
}
$protectedDomains = SiteDecommissioner::protectedDomains(toolEnv('SITE_DECOMMISSION_PROTECTED'));

function sdEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function sdLoadVpsList(string $file): array
{
    if (!is_file($file) || !is_readable($file)) {
        throw new RuntimeException('Không tìm thấy hoặc không đọc được vps.json.');
    }
    $contents = (string) file_get_contents($file);
    if (strncmp($contents, "\xEF\xBB\xBF", 3) === 0) {
        $contents = substr($contents, 3);
    }
    $profiles = json_decode($contents, true);
    if (!is_array($profiles)) {
        throw new RuntimeException('vps.json không hợp lệ.');
    }

    return $profiles;
}

function sdConnect(array $vps, int $timeout): SSH2
{
    if (!class_exists(SSH2::class)) {
        throw new RuntimeException('Thiếu phpseclib. Hãy cài dependencies của Composer.');
    }
    $host = trim((string) ($vps['ip'] ?? ''));
    $username = trim((string) ($vps['username'] ?? ''));
    $password = (string) ($vps['password'] ?? '');
    $port = (int) ($vps['ssh_port'] ?? $vps['port'] ?? 22);
    if (filter_var($host, FILTER_VALIDATE_IP) === false || $username === '' || $password === '' || $port < 1 || $port > 65535) {
        throw new RuntimeException('VPS thiếu IP, username, password SSH hợp lệ hoặc port hợp lệ.');
    }
    $ssh = new SSH2($host, $port, 10);
    $ssh->setTimeout($timeout);
    if (!\SshAuthPause::login($ssh, $username, $password, 'site_decommission')) {
        throw new RuntimeException(\SshAuthPause::failureMessage('Đăng nhập SSH thất bại.'));
    }

    return $ssh;
}

function sdRun(SSH2 $ssh, string $script): string
{
    $output = $ssh->exec('printf %s ' . SiteDecommissioner::shellQuote(base64_encode($script)) . ' | base64 -d | bash');
    if (!is_string($output)) {
        throw new RuntimeException('Không nhận được kết quả từ VPS.');
    }
    if ($ssh->isTimeout()) {
        throw new RuntimeException('VPS phản hồi quá lâu (timeout).');
    }

    return $output;
}

/** Tạo cURL handle gọi API aaPanel (xác thực request_token + x-http-token như delete_site_ui.php). */
function sdPanelHandle(string $url, string $key, string $endpoint, array $data, int $timeout)
{
    $now = time();
    $data['request_time'] = $now;
    $data['request_token'] = md5($now . md5($key));
    $handle = curl_init($url . $endpoint);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($data),
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => ['x-http-token: ' . $key, 'Content-Type: application/x-www-form-urlencoded'],
    ]);

    return $handle;
}

/**
 * Bảng domain (pid, name) của mọi VPS qua API aaPanel, gọi song song, lưu tạm 10 phút (không chứa mật khẩu).
 * Chỉ dùng để dò VPS khi IP trên Cloudflare không khớp; VPS báo sai khoá được ghi lỗi và không gọi lại trong 10 phút
 * (aaPanel khoá API 1 giờ sau 20 lần xác thực sai liên tiếp).
 * @return array<int, array{domains: array, error: string}>
 */
function sdVpsIndex(array $vpsList, bool $refresh): array
{
    $cacheFile = sys_get_temp_dir() . '/site_decommission_index_' . md5(__DIR__) . '.json';
    if (!$refresh && is_file($cacheFile) && filemtime($cacheFile) > time() - 600) {
        $cached = json_decode((string) file_get_contents($cacheFile), true);
        if (is_array($cached)) {
            return $cached;
        }
    }
    $index = [];
    $pending = [];
    foreach ($vpsList as $i => $vps) {
        $config = is_array($vps) ? SiteDecommissioner::panelConfig($vps) : ['url' => '', 'key' => ''];
        $index[$i] = ['domains' => [], 'error' => ''];
        if ($config['url'] === '' || $config['key'] === '') {
            $index[$i]['error'] = 'Thiếu URL panel hoặc khoá API trong vps.json';
            continue;
        }
        $pending[$i] = $config;
    }
    // Route cũ trước; VPS trả 404 (aaPanel bản mới) thì thử lại với /v2.
    foreach (['/data?action=getData', '/v2/data?action=getData'] as $endpoint) {
        if ($pending === []) {
            break;
        }
        $multi = curl_multi_init();
        $handles = [];
        foreach ($pending as $i => $config) {
            $handle = sdPanelHandle($config['url'], $config['key'], $endpoint, ['table' => 'domain', 'limit' => '10000', 'p' => '1'], 30);
            curl_multi_add_handle($multi, $handle);
            $handles[$i] = $handle;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running && $status === CURLM_OK);
        $retry = [];
        foreach ($handles as $i => $handle) {
            $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $decoded = json_decode((string) curl_multi_getcontent($handle), true);
            if ($code === 404) {
                $retry[$i] = $pending[$i];
                $index[$i]['error'] = 'API aaPanel trả HTTP 404';
            } elseif (!is_array($decoded)) {
                $index[$i]['error'] = 'Không gọi được API aaPanel (' . (curl_error($handle) ?: 'HTTP ' . $code) . ')';
            } elseif (($decoded['status'] ?? null) === false) {
                $index[$i]['error'] = 'API aaPanel: ' . SiteDecommissioner::aaPanelMessage($decoded, 'lỗi không rõ');
            } else {
                $index[$i]['error'] = '';
                $index[$i]['domains'] = array_map(static function (array $row): array {
                    return ['pid' => (int) ($row['pid'] ?? 0), 'name' => (string) ($row['name'] ?? '')];
                }, SiteDecommissioner::extractRows($decoded));
            }
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }
        curl_multi_close($multi);
        $pending = $retry;
    }
    @file_put_contents($cacheFile, json_encode($index), LOCK_EX);

    return $index;
}

/** Đọc site chứa domain trong CSDL aaPanel của một VPS qua SSH (chỉ đọc). */
function sdInspect(array $vps, string $domain): array
{
    $result = SiteDecommissioner::parseMarkerJson(sdRun(sdConnect($vps, 60), SiteDecommissioner::buildInspectScript($domain)));
    if (isset($result['error'])) {
        throw new RuntimeException((string) $result['error']);
    }

    return $result;
}

/**
 * Tìm site chứa domain: thử trước VPS có IP trùng bản ghi A trên Cloudflare, sau đó VPS mà bảng domain
 * (API aaPanel) có chứa domain. Chi tiết site luôn đọc qua SSH.
 * @return array{vps: ?int, inspect: array, errors: list<string>}
 */
function sdLocateSite(string $domain, array $vpsList, array $candidateIndexes, bool $refresh): array
{
    $errors = [];
    $tried = [];
    $check = static function (int $i) use ($domain, $vpsList, &$errors, &$tried): ?array {
        $tried[$i] = true;
        try {
            $inspect = sdInspect($vpsList[$i], $domain);
        } catch (Throwable $exception) {
            $errors[] = ($vpsList[$i]['ip'] ?? '?') . ' (SSH): ' . $exception->getMessage();
            return null;
        }
        return !empty($inspect['found']) ? $inspect : null;
    };
    foreach ($candidateIndexes as $i) {
        $inspect = $check($i);
        if ($inspect !== null) {
            return ['vps' => $i, 'inspect' => $inspect, 'errors' => $errors];
        }
    }
    foreach (sdVpsIndex($vpsList, $refresh) as $i => $entry) {
        if ($entry['error'] !== '') {
            $errors[] = ($vpsList[$i]['ip'] ?? '?') . ': ' . $entry['error'];
            continue;
        }
        if (isset($tried[(int) $i]) || SiteDecommissioner::domainOwnerId($domain, $entry['domains']) === null) {
            continue;
        }
        $inspect = $check((int) $i);
        if ($inspect !== null) {
            return ['vps' => (int) $i, 'inspect' => $inspect, 'errors' => $errors];
        }
    }

    return ['vps' => null, 'inspect' => [], 'errors' => $errors];
}

/** Đọc toàn bộ Redirect Rules (kèm rule) và Page Rules của zone. */
function sdRedirectState(CloudflareAPI $api, string $zoneId): array
{
    $list = $api->getRulesets($zoneId, false);
    if (empty($list['success'])) {
        throw new RuntimeException('Không đọc được Rulesets: ' . (is_string($list['error'] ?? null) ? $list['error'] : 'lỗi Cloudflare'));
    }
    $rulesets = [];
    foreach ($list['result'] ?? [] as $ruleset) {
        if (($ruleset['phase'] ?? '') !== SiteDecommissioner::REDIRECT_PHASE || empty($ruleset['id'])) {
            continue;
        }
        $detail = $api->getRuleset($zoneId, $ruleset['id'], false);
        if (empty($detail['success']) || !is_array($detail['result'] ?? null)) {
            throw new RuntimeException('Không đọc được ruleset ' . $ruleset['id']);
        }
        $rulesets[] = $detail['result'];
    }
    $pageRules = $api->getPageRules($zoneId, false);
    if (empty($pageRules['success'])) {
        throw new RuntimeException('Không đọc được Page Rules: ' . (is_string($pageRules['error'] ?? null) ? $pageRules['error'] : 'lỗi Cloudflare'));
    }

    return [$rulesets, $pageRules['result'] ?? []];
}

function sdDnsRecords(CloudflareAPI $api, string $zoneId): array
{
    $records = $api->getAllDNSRecordsForZone($zoneId, false);
    if (empty($records['success'])) {
        throw new RuntimeException('Không đọc được DNS records của zone.');
    }

    return $records['result'] ?? [];
}

function sdCloudflare(): CloudflareAPI
{
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/CloudflareAPI.php';

    return new CloudflareAPI();
}

/** Lập kế hoạch cho một domain (chỉ đọc). */
function sdBuildPlan(string $domain, array $requested, string $dnsMode, string $backupMode, array $vpsList, array $protected, bool $refresh, bool $scanAllFolders = false): array
{
    $plan = [
        'domain' => $domain, 'zone' => '', 'zone_id' => '', 'dns_mode' => $dnsMode, 'backup_mode' => $backupMode,
        'requested' => $requested, 'created' => time(), 'steps' => [],
    ];
    $step = static function (string $status, string $summary, array $items = []): array {
        return ['status' => $status, 'summary' => $summary, 'items' => $items];
    };
    if (SiteDecommissioner::isProtected($domain, $protected)) {
        foreach (SiteDecommissioner::STEPS as $name) {
            $plan['steps'][$name] = $step('blocked', 'Domain nằm trong danh sách bảo vệ, không được xử lý.');
        }

        return $plan;
    }

    $records = [];
    try {
        $api = sdCloudflare();
        $zoneId = (string) $api->getZoneIdByDomain($domain);
        if ($zoneId !== '') {
            $zone = $api->getZone($zoneId, false);
            $plan['zone_id'] = $zoneId;
            $plan['zone'] = strtolower((string) ($zone['result']['name'] ?? ''));
        }
        if ($plan['zone'] === '') {
            $plan['steps']['redirect'] = $step('nothing', 'Không có zone trên Cloudflare.');
            $plan['steps']['dns'] = $step('nothing', 'Không có zone trên Cloudflare.');
        } else {
            try {
                [$rulesets, $pageRules] = sdRedirectState($api, $zoneId);
                $redirect = SiteDecommissioner::planRedirects($domain, $plan['zone'], $rulesets, $pageRules);
                $items = [];
                foreach ($redirect['rulesets'] as $ruleset) {
                    foreach ($ruleset['remove'] as $label) {
                        $items[] = 'Redirect Rule (' . $ruleset['name'] . '): ' . $label;
                    }
                    if ($ruleset['action'] === 'update') {
                        $items[] = '↳ giữ lại ' . count($ruleset['keep']) . ' rule khác trong ruleset này';
                    }
                }
                foreach ($redirect['page_rules'] as $rule) {
                    $items[] = 'Page Rule: ' . $rule['label'];
                }
                $plan['steps']['redirect'] = $redirect['count'] > 0
                    ? $step('ready', 'Gỡ ' . $redirect['count'] . ' redirect trên zone ' . $plan['zone'], $items)
                    : $step('nothing', 'Không có redirect nào của domain trên zone ' . $plan['zone']);
            } catch (Throwable $exception) {
                $plan['steps']['redirect'] = $step('error', $exception->getMessage());
            }
            try {
                $records = sdDnsRecords($api, $zoneId);
                $dns = SiteDecommissioner::planDns($domain, $plan['zone'], $records, $dnsMode);
                $items = array_map(static function (array $r): string {
                    return $r['type'] . ' ' . $r['name'] . ' → ' . $r['content'];
                }, $dns['records']);
                if ($dns['note'] !== '') {
                    array_unshift($items, $dns['note']);
                }
                if ($dns['mode'] === 'zone') {
                    $plan['steps']['dns'] = $step('ready', 'XOÁ CẢ ZONE ' . $plan['zone'] . ' (' . count($dns['records']) . ' record)', $items);
                } elseif ($dns['records'] !== []) {
                    $plan['steps']['dns'] = $step('ready', 'Xoá ' . count($dns['records']) . ' record trong zone ' . $plan['zone'], $items);
                } else {
                    $plan['steps']['dns'] = $step('nothing', 'Không có record nào của domain', $items);
                }
                $plan['dns_effective'] = $dns['mode'];
            } catch (Throwable $exception) {
                $plan['steps']['dns'] = $step('error', $exception->getMessage());
            }
        }
    } catch (Throwable $exception) {
        $plan['steps']['redirect'] = $step('error', 'Cloudflare: ' . $exception->getMessage());
        $plan['steps']['dns'] = $step('error', 'Cloudflare: ' . $exception->getMessage());
    }

    try {
        $candidates = SiteDecommissioner::vpsIndexesByIp(SiteDecommissioner::originIps($domain, $records), $vpsList);
        $found = sdLocateSite($domain, $vpsList, $candidates, $refresh);
        if ($found['vps'] === null) {
            $plan['steps']['source'] = $found['errors'] === []
                ? $step('nothing', 'Không tìm thấy site trên VPS aaPanel nào trong vps.json.')
                : $step('error', 'Không tìm thấy site; ' . count($found['errors']) . ' VPS không kiểm tra được (xem chi tiết).', $found['errors']);
        } else {
            $vps = $vpsList[$found['vps']];
            $inspect = $found['inspect'];
            $site = ['id' => (int) $inspect['site']['id'], 'name' => (string) $inspect['site']['name'], 'path' => (string) $inspect['site']['path']];
            $hosts = SiteDecommissioner::siteHosts($site, (array) ($inspect['domains'] ?? []));
            $databases = SiteDecommissioner::siteDatabases($site['id'], (array) ($inspect['databases'] ?? []));
            $target = $backupMode === 'move'
                ? 'chuyển thư mục sang ' . SiteDecommissioner::backupDestination($site['name'], 'move', 'YYYYMMDD-HHMMSS') . '/files'
                : 'nén vào ' . SiteDecommissioner::backupDestination($site['name'], 'archive', 'YYYYMMDD-HHMMSS') . '/site.tar.gz';
            $items = [
                'VPS: ' . ($vps['ip'] ?? ''),
                'Site aaPanel #' . $site['id'] . ': ' . $site['name'] . ' (' . ($inspect['site']['project_type'] ?? '?') . ')',
                'Thư mục: ' . $site['path'],
                'Database: ' . ($databases === [] ? 'không có' : implode(', ', array_column($databases, 'name'))),
                'FTP: ' . (empty($inspect['ftps']) ? 'không có' : implode(', ', (array) $inspect['ftps'])),
                'Domain của site: ' . implode(', ', $hosts),
                'Sao lưu trước: ' . $target . ($databases !== [] ? ' + dump database' : ''),
            ];
            $plan['vps'] = $found['vps'];
            $plan['vps_ip'] = (string) ($vps['ip'] ?? '');
            $plan['site'] = $site;
            $plan['databases'] = array_column($databases, 'name');
            $summary = 'Site ' . $site['name'] . ' trên ' . $plan['vps_ip'];
            $blockers = SiteDecommissioner::sourceBlockers($inspect, $domain, $requested);
            $plan['steps']['source'] = $blockers === []
                ? $step('ready', $summary, $items)
                : $step('blocked', $summary . ': ' . implode(' ', $blockers), $items);
        }
    } catch (Throwable $exception) {
        $plan['steps']['source'] = $step('error', $exception->getMessage());
    }

    // Bước xoá thư mục: tìm /www/wwwroot/<domain> trên VPS của site, VPS có IP trùng bản ghi A,
    // hoặc mọi VPS nếu được chọn (dành cho thư mục mồ côi khi DNS/site đã bị gỡ trước đó).
    try {
        $vpsIndexes = [];
        if (isset($plan['vps'])) {
            $vpsIndexes[] = (int) $plan['vps'];
        }
        foreach ($candidates ?? [] as $i) {
            $vpsIndexes[] = (int) $i;
        }
        if ($scanAllFolders) {
            $vpsIndexes = array_merge($vpsIndexes, array_keys(array_filter($vpsList, static fn ($v) => is_array($v) && !empty($v['ip']))));
        }
        $plan['steps']['folder'] = sdPlanFolders($plan, array_values(array_unique($vpsIndexes)), $vpsList, $step);
    } catch (Throwable $exception) {
        $plan['steps']['folder'] = $step('error', $exception->getMessage());
    }
    $plan['steps'] = array_merge(array_fill_keys(SiteDecommissioner::STEPS, null), $plan['steps']);

    return $plan;
}

/** Kích thước dễ đọc từ KB. */
function sdSize(int $kb): string
{
    if ($kb < 0) {
        return '? MB';
    }

    return $kb >= 1048576 ? number_format($kb / 1048576, 1) . ' GB' : number_format($kb / 1024, 1) . ' MB';
}

/** Kế hoạch xoá thư mục (chỉ đọc). Ghi danh sách thư mục được phép xoá vào $plan['folders']. */
function sdPlanFolders(array &$plan, array $vpsIndexes, array $vpsList, callable $step): array
{
    $plan['folders'] = [];
    if ($vpsIndexes === []) {
        return $step('nothing', 'Không xác định được VPS (domain không trỏ về VPS nào trong vps.json). Tick “Tìm thư mục trên mọi VPS” để quét tất cả.');
    }
    $paths = SiteDecommissioner::folderCandidates($plan['domain'], (string) ($plan['site']['path'] ?? ''));
    $items = [];
    $blocked = 0;
    $errors = [];
    foreach ($vpsIndexes as $i) {
        $vps = $vpsList[$i] ?? null;
        if (!is_array($vps)) {
            continue;
        }
        $ip = (string) ($vps['ip'] ?? '');
        try {
            $result = SiteDecommissioner::parseMarkerJson(sdRun(sdConnect($vps, 120), SiteDecommissioner::buildFolderInspectScript($paths, $plan['requested'])));
            if (isset($result['error'])) {
                throw new RuntimeException((string) $result['error']);
            }
        } catch (Throwable $exception) {
            $errors[] = $ip . ': ' . $exception->getMessage();
            continue;
        }
        foreach ((array) ($result['folders'] ?? []) as $info) {
            if (empty($info['exists'])) {
                continue;
            }
            $label = $ip . ':' . $info['path'] . ' (' . sdSize((int) ($info['size_kb'] ?? -1)) . ', ' . (int) ($info['entries'] ?? 0)
                . ' mục, chủ ' . ($info['owner'] ?? '?') . ')';
            $reasons = SiteDecommissioner::folderBlockers($info, (string) ($result['panel_error'] ?? ''), false);
            if ($reasons !== []) {
                $blocked++;
                $items[] = '⛔ ' . $label . ': ' . implode(' ', $reasons);
                continue;
            }
            $later = array_filter((array) ($info['sites'] ?? []), static fn ($s) => !empty($s['ours']));
            $items[] = $label . ($later !== [] ? ' — đang thuộc site aaPanel cần gỡ, chỉ xoá được sau bước Xoá source' : '');
            $plan['folders'][] = ['vps' => $i, 'vps_ip' => $ip, 'path' => (string) $info['path']];
        }
    }
    $target = $plan['backup_mode'] === 'move' ? 'chuyển sang ' . SiteDecommissioner::PENDING_ROOT : 'nén vào ' . SiteDecommissioner::BACKUP_ROOT;
    foreach ($errors as $e) {
        $items[] = 'Không kiểm tra được ' . $e;
    }
    if ($plan['folders'] !== []) {
        array_unshift($items, 'Sao lưu trước: ' . $target . ' (<tên>_dir-<ngày-giờ>), rồi xoá.');

        return $step('ready', 'Xoá ' . count($plan['folders']) . ' thư mục' . ($blocked > 0 ? ' (' . $blocked . ' bị chặn)' : ''), $items);
    }
    if ($blocked > 0) {
        return $step('blocked', $blocked . ' thư mục không được xoá tự động (xem chi tiết).', $items);
    }
    if ($errors !== []) {
        return $step('error', 'Không tìm thấy thư mục; ' . count($errors) . ' VPS không kiểm tra được.', $items);
    }

    return $step('nothing', 'Không có thư mục ' . implode(', ', $paths) . ' trên ' . count($vpsIndexes) . ' VPS đã kiểm tra.');
}

function sdRunFolders(array $plan, array $vpsList): array
{
    $messages = [];
    $ok = true;
    $byVps = [];
    foreach ((array) ($plan['folders'] ?? []) as $folder) {
        $byVps[$folder['vps']][] = $folder;
    }
    foreach ($byVps as $i => $folders) {
        $vps = $vpsList[$i] ?? null;
        if (!is_array($vps) || (string) ($vps['ip'] ?? '') !== $folders[0]['vps_ip']) {
            throw new RuntimeException('vps.json đã thay đổi kể từ lúc xem trước. Hãy xem trước lại.');
        }
        $ip = $folders[0]['vps_ip'];
        $ssh = sdConnect($vps, 840);
        $paths = array_column($folders, 'path');
        // Kiểm tra lại ngay trước khi xoá: lúc này không còn site/cấu hình web nào được phép dùng thư mục.
        $check = SiteDecommissioner::parseMarkerJson(sdRun($ssh, SiteDecommissioner::buildFolderInspectScript($paths, $plan['requested'])));
        if (isset($check['error'])) {
            throw new RuntimeException($ip . ': ' . $check['error']);
        }
        foreach ((array) ($check['folders'] ?? []) as $info) {
            $path = (string) ($info['path'] ?? '');
            if (!in_array($path, $paths, true)) {
                continue;
            }
            if (empty($info['exists'])) {
                $messages[] = $ip . ':' . $path . ' không còn (đã bị xoá, có thể bởi bước Xoá source).';
                continue;
            }
            $reasons = SiteDecommissioner::folderBlockers($info, (string) ($check['panel_error'] ?? ''), true);
            if ($reasons !== []) {
                $ok = false;
                $messages[] = 'KHÔNG xoá ' . $ip . ':' . $path . ': ' . implode(' ', $reasons);
                continue;
            }
            $result = SiteDecommissioner::parseFolderDeleteOutput(sdRun($ssh, SiteDecommissioner::buildFolderDeleteScript($path, $plan['backup_mode'], SiteDecommissioner::newStamp())));
            if ($result['error'] !== '') {
                $ok = false;
                $messages[] = $ip . ':' . $path . ': ' . $result['error'];
            } elseif ($result['gone']) {
                $messages[] = $ip . ':' . $path . ' không còn.';
            } elseif ($result['backup'] !== null) {
                $messages[] = $result['backup']['mode'] === 'move'
                    ? 'Đã chuyển ' . $ip . ':' . $path . ' sang ' . $result['backup']['path'] . ' (xoá tay khi chắc chắn).'
                    : 'Đã nén ' . $ip . ':' . $path . ' vào ' . $result['backup']['path'] . ' (' . number_format($result['backup']['size'] / 1048576, 1) . ' MB) và xoá thư mục.';
            }
        }
    }
    if ($messages === []) {
        $messages[] = 'Không có thư mục nào để xoá.';
    }

    return ['ok' => $ok, 'messages' => $messages];
}

function sdRunRedirect(array $plan): array
{
    $api = sdCloudflare();
    [$rulesets, $pageRules] = sdRedirectState($api, $plan['zone_id']);
    $redirect = SiteDecommissioner::planRedirects($plan['domain'], $plan['zone'], $rulesets, $pageRules);
    $done = [];
    $errors = [];
    $byId = [];
    foreach ($rulesets as $ruleset) {
        $byId[$ruleset['id']] = $ruleset;
    }
    foreach ($redirect['rulesets'] as $item) {
        $result = $item['action'] === 'delete'
            ? $api->deleteRuleset($plan['zone_id'], $item['id'])
            : $api->replaceRulesetRules($plan['zone_id'], $byId[$item['id']], $item['keep']);
        if (!empty($result['success'])) {
            $done[] = 'Đã gỡ ' . count($item['remove']) . ' rule trong ' . $item['name'] . ($item['action'] === 'update' ? ' (giữ ' . count($item['keep']) . ' rule khác)' : '');
        } else {
            $errors[] = $item['name'] . ': ' . ($result['error'] ?? 'lỗi');
        }
    }
    foreach ($redirect['page_rules'] as $rule) {
        $result = $api->deletePageRule($plan['zone_id'], $rule['id']);
        if (!empty($result['success'])) {
            $done[] = 'Đã xoá Page Rule ' . $rule['label'];
        } else {
            $errors[] = 'Page Rule ' . $rule['label'] . ': ' . ($result['error'] ?? 'lỗi');
        }
    }
    if ($redirect['count'] === 0) {
        $done[] = 'Không còn redirect nào để gỡ.';
    }

    return ['ok' => $errors === [], 'messages' => array_merge($done, $errors)];
}

function sdRunDns(array $plan): array
{
    $api = sdCloudflare();
    $records = sdDnsRecords($api, $plan['zone_id']);
    $dns = SiteDecommissioner::planDns($plan['domain'], $plan['zone'], $records, $plan['dns_mode']);
    if ($dns['mode'] !== ($plan['dns_effective'] ?? 'records')) {
        throw new RuntimeException('Kế hoạch DNS đã thay đổi kể từ lúc xem trước. Hãy xem trước lại.');
    }
    if ($dns['mode'] === 'zone') {
        $response = $api->deleteZone($plan['zone_id']);
        if (empty($response['success'])) {
            throw new RuntimeException('Cloudflare không xoá được zone.');
        }

        return ['ok' => true, 'messages' => ['Đã xoá zone ' . $plan['zone'] . ' khỏi Cloudflare (' . count($dns['records']) . ' record).']];
    }
    $deleted = 0;
    $errors = [];
    foreach ($dns['records'] as $record) {
        try {
            $response = $api->deleteDNSRecord($plan['zone_id'], $record['id']);
            if (empty($response['success'])) {
                throw new RuntimeException('Cloudflare trả lỗi');
            }
            $deleted++;
        } catch (Throwable $exception) {
            $errors[] = $record['type'] . ' ' . $record['name'] . ': ' . $exception->getMessage();
        }
    }

    $api->clearCache();

    return ['ok' => $errors === [], 'messages' => array_merge(['Đã xoá ' . $deleted . '/' . count($dns['records']) . ' record.'], $errors)];
}

function sdRunSource(array $plan, array $vpsList): array
{
    $vps = $vpsList[$plan['vps']] ?? null;
    if (!is_array($vps) || (string) ($vps['ip'] ?? '') !== $plan['vps_ip']) {
        throw new RuntimeException('vps.json đã thay đổi kể từ lúc xem trước. Hãy xem trước lại.');
    }
    // Đọc lại CSDL aaPanel để chắc chắn site vẫn đúng như lúc xem trước.
    $ssh = sdConnect($vps, 840);
    $inspect = SiteDecommissioner::parseMarkerJson(sdRun($ssh, SiteDecommissioner::buildInspectScript($plan['domain'])));
    if (isset($inspect['error'])) {
        throw new RuntimeException((string) $inspect['error']);
    }
    if (empty($inspect['found'])) {
        throw new RuntimeException('Không còn thấy site trên aaPanel (có thể đã bị xoá).');
    }
    $site = ['id' => (int) $inspect['site']['id'], 'name' => (string) $inspect['site']['name'], 'path' => (string) $inspect['site']['path']];
    if ($site !== $plan['site']) {
        throw new RuntimeException('Site trên aaPanel đã thay đổi kể từ lúc xem trước. Hãy xem trước lại.');
    }
    $blockers = SiteDecommissioner::sourceBlockers($inspect, $plan['domain'], $plan['requested']);
    if ($blockers !== []) {
        throw new RuntimeException(implode(' ', $blockers));
    }
    $databases = SiteDecommissioner::siteDatabases($site['id'], (array) ($inspect['databases'] ?? []));

    $script = SiteDecommissioner::buildBackupScript($site['path'], $site['name'], $plan['backup_mode'], $databases, SiteDecommissioner::newStamp());
    $backup = SiteDecommissioner::parseBackupOutput(sdRun($ssh, $script));
    if (!SiteDecommissioner::backupIsComplete($backup, count($databases))) {
        $reason = $backup['error'] !== '' ? $backup['error'] : implode('; ', $backup['db_errors']);
        $hint = $backup['site'] !== null && $backup['site']['mode'] === 'move'
            ? ' Thư mục site đã được chuyển sang ' . $backup['site']['path'] . ' (chuyển lại nếu cần).' : '';
        throw new RuntimeException('Sao lưu chưa đầy đủ nên KHÔNG xoá site: ' . $reason . $hint);
    }
    $messages = [];
    if ($backup['site'] !== null) {
        $messages[] = ($backup['site']['mode'] === 'move' ? 'Đã chuyển thư mục sang ' : 'Đã nén site vào ')
            . $backup['site']['path'] . ' (' . number_format($backup['site']['size'] / 1048576, 1) . ' MB)';
    } else {
        $messages[] = 'Thư mục site không tồn tại, bỏ qua sao lưu file.';
    }
    foreach ($backup['databases'] as $db) {
        $messages[] = 'Đã dump database ' . $db['name'] . ' → ' . $db['path'];
    }

    $deleted = SiteDecommissioner::parseMarkerJson(sdRun($ssh, SiteDecommissioner::buildDeleteScript($site, $plan['backup_mode'])));
    if (isset($deleted['error'])) {
        throw new RuntimeException($deleted['error'] . ' (bản sao lưu vẫn nằm ở ' . $backup['dest'] . ')');
    }
    if (empty($deleted['deleted'])) {
        return ['ok' => false, 'messages' => array_merge($messages, ['aaPanel (' . ($deleted['method'] ?? '') . ') chưa xoá được site #' . $site['id']
            . '. Kiểm tra trong aaPanel. Bản sao lưu: ' . $backup['dest']])];
    }
    $messages[] = 'Đã xoá site #' . $site['id'] . ' ' . $site['name'] . ' trong aaPanel (' . ($deleted['method'] ?? '') . ', kèm database và FTP).';
    $ok = true;
    if (!empty($deleted['databases_left'])) {
        $ok = false;
        $messages[] = 'Database còn sót (đã có bản dump, xoá tay trong aaPanel nếu cần): ' . implode(', ', (array) $deleted['databases_left']);
    }
    if ($plan['backup_mode'] === 'archive' && !empty($deleted['path_exists'])) {
        $ok = false;
        $messages[] = 'Thư mục ' . $site['path'] . ' vẫn còn trên VPS (đã có bản nén).';
    }

    return ['ok' => $ok, 'messages' => $messages];
}

$vpsList = [];
$message = '';
$error = '';
try {
    $vpsList = sdLoadVpsList(__DIR__ . '/vps.json');
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
$action = (string) ($_POST['action'] ?? '');
$jsonActions = ['parse_json', 'preview_json', 'run_json'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, $jsonActions, true)) {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!hash_equals((string) $_SESSION['sd_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $respond(['error' => 'Phiên không hợp lệ. Hãy tải lại trang.']);
    }
    if (!$authenticated) {
        $respond(['error' => 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang.']);
    }
    try {
        if ($action === 'parse_json') {
            $parsed = SiteDecommissioner::parseDomainList((string) ($_POST['domains'] ?? ''));
            $_SESSION['sd_plans'] = [];
            $respond($parsed + ['protected' => array_values(array_filter($parsed['domains'], static function (string $d) use ($protectedDomains): bool {
                return SiteDecommissioner::isProtected($d, $protectedDomains);
            }))]);
        }
        if ($action === 'preview_json') {
            // Tìm thư mục trên mọi VPS cần SSH lần lượt vào từng VPS.
            set_time_limit(!empty($_POST['folder_all']) ? 1200 : 300);
            $domain = SiteDecommissioner::normalizeDomain((string) ($_POST['domain'] ?? ''));
            $requested = array_values(array_filter(array_map([SiteDecommissioner::class, 'normalizeDomain'], (array) ($_POST['requested'] ?? []))));
            $dnsMode = in_array($_POST['dns_mode'] ?? '', SiteDecommissioner::DNS_MODES, true) ? (string) $_POST['dns_mode'] : 'records';
            $backupMode = in_array($_POST['backup_mode'] ?? '', SiteDecommissioner::BACKUP_MODES, true) ? (string) $_POST['backup_mode'] : 'archive';
            if ($domain === '') {
                throw new RuntimeException('Domain không hợp lệ.');
            }
            session_write_close();
            $plan = sdBuildPlan($domain, $requested, $dnsMode, $backupMode, $vpsList, $protectedDomains, !empty($_POST['refresh']), !empty($_POST['folder_all']));
            session_start();
            $_SESSION['sd_plans'][$domain] = $plan;
            $respond(['domain' => $domain, 'zone' => $plan['zone'], 'vps_ip' => $plan['vps_ip'] ?? '', 'steps' => $plan['steps']]);
        }
        if ($action === 'run_json') {
            set_time_limit(900);
            $domain = SiteDecommissioner::normalizeDomain((string) ($_POST['domain'] ?? ''));
            $stepName = (string) ($_POST['step'] ?? '');
            if (!hash_equals(SiteDecommissioner::CONFIRM_WORD, (string) ($_POST['confirm'] ?? ''))) {
                throw new RuntimeException('Chưa xác nhận (gõ ' . SiteDecommissioner::CONFIRM_WORD . ').');
            }
            $plan = $_SESSION['sd_plans'][$domain] ?? null;
            if (!is_array($plan) || (int) $plan['created'] < time() - 3600) {
                throw new RuntimeException('Chưa có bản xem trước (hoặc đã quá 1 giờ). Hãy bấm Xem trước lại.');
            }
            if (!in_array($stepName, SiteDecommissioner::runnableSteps($plan), true)) {
                throw new RuntimeException('Bước này không sẵn sàng theo bản xem trước.');
            }
            if (SiteDecommissioner::isProtected($domain, $protectedDomains)) {
                throw new RuntimeException('Domain được bảo vệ.');
            }
            session_write_close();
            if ($stepName === 'redirect') {
                $result = sdRunRedirect($plan);
            } elseif ($stepName === 'dns') {
                $result = sdRunDns($plan);
            } elseif ($stepName === 'folder') {
                $result = sdRunFolders($plan, $vpsList);
            } else {
                $result = sdRunSource($plan, $vpsList);
            }
            $respond(['domain' => $domain, 'step' => $stepName] + $result);
        }
    } catch (Throwable $exception) {
        $respond(['error' => $exception->getMessage()]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$passwordConfigured) {
        $error = 'Công cụ chưa bật. Hãy cấu hình VPS_DNS_TOOL_PASSWORD dài ít nhất 16 ký tự trong .env.';
    } elseif (!$secureConnection) {
        $error = 'Hãy truy cập bằng HTTPS trước khi đăng nhập.';
    } elseif (!hash_equals((string) $_SESSION['sd_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên biểu mẫu không hợp lệ. Hãy tải lại trang.';
    } elseif ($action === 'login') {
        $lockoutUntil = (int) ($_SESSION['sd_lockout_until'] ?? 0);
        if ($lockoutUntil > time()) {
            $error = 'Đăng nhập tạm khóa. Hãy thử lại sau ' . (int) ceil(($lockoutUntil - time()) / 60) . ' phút.';
        } elseif (!hash_equals($toolPassword, (string) ($_POST['password'] ?? ''))) {
            usleep(500000);
            $attempts = (int) ($_SESSION['sd_failed_attempts'] ?? 0) + 1;
            $_SESSION['sd_failed_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['sd_lockout_until'] = time() + 900;
                unset($_SESSION['sd_failed_attempts']);
                $error = 'Đăng nhập tạm khóa 15 phút sau 5 lần nhập sai.';
            } else {
                $error = 'Mật khẩu không đúng.';
            }
        } else {
            session_regenerate_id(true);
            $_SESSION['sd_authenticated'] = true;
            $_SESSION['sd_authenticated_at'] = time();
            $_SESSION['sd_csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['sd_failed_attempts'], $_SESSION['sd_lockout_until']);
            $authenticated = true;
            $message = 'Đăng nhập thành công.';
        }
    } elseif ($action === 'logout') {
        unset($_SESSION['sd_authenticated'], $_SESSION['sd_authenticated_at'], $_SESSION['sd_plans']);
        $_SESSION['sd_csrf'] = bin2hex(random_bytes(32));
        $authenticated = false;
        $message = 'Đã đăng xuất.';
    }
}

$csrf = (string) $_SESSION['sd_csrf'];
$currentPage = 'site_decommission';
include __DIR__ . '/includes/main_navigation.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Gỡ website (301, source, DNS)</title>
    <style>
        .sd-page { margin-left: 300px; padding: 32px; min-height: 100vh; color: #fff; background: #101510; }
        .sd-card { max-width: 1500px; padding: 24px; margin-bottom: 20px; border: 1px solid #285a38; border-radius: 12px; background: #172019; }
        .sd-page h1, .sd-page h2, .sd-page h3, .sd-page p, .sd-page label, .sd-page li, .sd-page summary { color: #fff; }
        .sd-page input, .sd-page select, .sd-page textarea { max-width: 100%; padding: 8px; color: #fff; background: #101510; border: 1px solid #688070; border-radius: 5px; }
        .sd-page textarea { width: 100%; min-height: 150px; font-family: Consolas, monospace; }
        .sd-page button { margin: 6px 6px 6px 0; padding: 8px 13px; color: #fff; background: #255a37; border: 1px solid #69b57d; border-radius: 5px; cursor: pointer; }
        .sd-page button.danger { background: #8c2525; border-color: #e27d7d; }
        .sd-page button:disabled { opacity: .5; cursor: default; }
        .sd-page code { color: #cfe9d5; overflow-wrap: anywhere; }
        .sd-muted { color: #9fb3a5 !important; font-size: 13px; }
        .sd-note { margin: 14px 0; padding: 12px 14px; border-left: 4px solid #d5a92c; background: #272519; }
        .sd-danger-note { border-left-color: #e27d7d; background: #2a1d1d; }
        .sd-message { color: #a4ffb2 !important; }
        .sd-error { color: #ff9a9a !important; white-space: pre-wrap; }
        .sd-row { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 18px; margin: 8px 0; }
        .sd-options fieldset { border: 1px solid #39483d; border-radius: 6px; padding: 8px 12px; }
        .sd-options legend { color: #cfe9d5; font-size: 13px; padding: 0 4px; }
        .sd-table { width: 100%; margin-top: 12px; border-collapse: collapse; font-size: 13px; }
        .sd-table th, .sd-table td { padding: 6px 8px; text-align: left; vertical-align: top; border-bottom: 1px solid #39483d; }
        .sd-table td.step { min-width: 230px; }
        .sd-table ul { margin: 4px 0 0 0; padding-left: 18px; }
        .sd-table li { font-size: 12px; color: #d9e6dc; overflow-wrap: anywhere; }
        .sd-badge { display: inline-block; padding: 1px 7px; border-radius: 9px; font-size: 12px; background: #2f3d33; white-space: nowrap; }
        .sd-badge.ready { background: #255a37; }
        .sd-badge.blocked, .sd-badge.error { background: #6b1f1f; }
        .sd-badge.running { background: #6b4b12; }
        .sd-result { display: block; margin-top: 4px; font-size: 12px; white-space: pre-wrap; overflow-wrap: anywhere; }
        .sd-result.ok { color: #a4ffb2; }
        .sd-result.fail { color: #ff9a9a; }
        .sd-log { max-height: 300px; overflow-y: auto; font-size: 13px; }
        @media (max-width: 768px) { .sd-page { margin-left: 0; padding: 16px; } .sd-table { display: block; overflow-x: auto; } }
    </style>
</head>
<body>
<main class="sd-page">
    <section class="sd-card">
        <h1>Gỡ website: 301, source, thư mục, DNS</h1>
        <p>Dán danh sách website. Với mỗi domain, công cụ có thể làm 4 việc (bật/tắt riêng từng việc):</p>
        <ol>
            <li><b>Gỡ trỏ 301</b>: xoá Redirect Rules (Rulesets) và Page Rules chuyển hướng của domain trên Cloudflare
                (do <code>bulk_redirect_manager.php</code> tạo). Rule của domain khác trong cùng ruleset được giữ nguyên.</li>
            <li><b>Xoá source</b>: tìm site aaPanel chứa domain trên các VPS trong <code>vps.json</code>, <b>sao lưu trước</b>
                (file + dump database), rồi xoá site trong aaPanel cùng database và FTP.</li>
            <li><b>Xoá thư mục</b> (mặc định tắt): xoá thư mục <code>/www/wwwroot/&lt;domain&gt;</code> còn sót sau khi gỡ site, hoặc thư mục
                không thuộc site aaPanel nào. <b>Sao lưu trước</b> như source; thư mục còn được site hay cấu hình web server khác dùng thì không xoá.</li>
            <li><b>Xoá DNS</b>: xoá các DNS record của domain trên Cloudflare, hoặc xoá cả zone nếu chọn.</li>
        </ol>
        <div class="sd-note sd-danger-note">Đây là thao tác <b>xoá không hoàn tác</b> (trừ bản sao lưu source). Bấm <b>Xem trước</b> để thấy chính xác
            từng domain sẽ bị gỡ/xoá gì, nằm trên VPS nào, zone nào — bước này chưa thay đổi gì. Sau đó tick các mục cần chạy,
            gõ <code><?= sdEscape(SiteDecommissioner::CONFIRM_WORD) ?></code> và bấm chạy.
            Domain được bảo vệ (<?= sdEscape(implode(', ', $protectedDomains)) ?>) luôn bị bỏ qua.</div>

        <?php if (!$passwordConfigured): ?>
            <p class="sd-error">Công cụ chưa bật. Hãy cấu hình <code>VPS_DNS_TOOL_PASSWORD</code> dài tối thiểu 16 ký tự trong <code>.env</code>.</p>
        <?php elseif (!$secureConnection): ?>
            <p class="sd-error">Hãy truy cập bằng HTTPS. Chỉ truy cập HTTP từ localhost được cho phép.</p>
        <?php elseif (!$sshLibraryAvailable): ?>
            <p class="sd-error">Không tìm thấy <code>vendor/autoload.php</code>; SSH chưa khả dụng.</p>
        <?php elseif (!$authenticated): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= sdEscape($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label for="password">Mật khẩu quản trị công cụ</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
        <?php else: ?>
            <div class="sd-row" style="justify-content: space-between">
                <h2 style="margin: 0">Danh sách website</h2>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= sdEscape($csrf) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Đăng xuất</button>
                </form>
            </div>
            <textarea id="sd-domains" placeholder="example.com&#10;https://www.example2.net/&#10;sub.example3.org" spellcheck="false"></textarea>
            <div class="sd-row sd-options">
                <fieldset>
                    <legend>Các bước</legend>
                    <label><input type="checkbox" class="sd-step-toggle" value="redirect" checked> 1. Gỡ trỏ 301</label>
                    <label><input type="checkbox" class="sd-step-toggle" value="source" checked> 2. Xoá source</label>
                    <label title="Xoá /www/wwwroot/<domain> còn sót hoặc không thuộc site aaPanel nào"><input type="checkbox" class="sd-step-toggle" value="folder"> 3. Xoá thư mục</label>
                    <label><input type="checkbox" class="sd-step-toggle" value="dns" checked> 4. Xoá DNS</label>
                </fieldset>
                <fieldset>
                    <legend>Sao lưu trước khi xoá source / thư mục</legend>
                    <label><input type="radio" name="sd-backup" value="archive" checked> Nén vào <code><?= sdEscape(SiteDecommissioner::BACKUP_ROOT) ?></code></label><br>
                    <label><input type="radio" name="sd-backup" value="move"> Chuyển thư mục sang <code><?= sdEscape(SiteDecommissioner::PENDING_ROOT) ?></code> (chờ xoá tay)</label>
                </fieldset>
                <fieldset>
                    <legend>Xoá DNS</legend>
                    <label><input type="radio" name="sd-dns" value="records" checked> Chỉ xoá các record của domain</label><br>
                    <label><input type="radio" name="sd-dns" value="zone"> Xoá cả zone (chỉ khi domain là zone gốc)</label>
                </fieldset>
                <label class="sd-muted"><input type="checkbox" id="sd-refresh"> Đọc lại danh sách site từ mọi VPS (bỏ bộ nhớ tạm 10 phút)</label>
                <label class="sd-muted" title="Dùng khi DNS đã bị xoá hoặc domain không còn trỏ về VPS: SSH vào từng VPS trong vps.json để tìm /www/wwwroot/<domain>"><input type="checkbox" id="sd-folder-all"> Tìm thư mục trên mọi VPS (chậm)</label>
            </div>
            <button type="button" id="sd-preview">Xem trước</button>
            <span class="sd-muted" id="sd-preview-status"></span>
        <?php endif; ?>

        <?php if ($message !== ''): ?><p class="sd-message"><?= sdEscape($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="sd-error"><?= sdEscape($error) ?></p><?php endif; ?>
    </section>

    <?php if ($authenticated): ?>
        <section class="sd-card" id="sd-plan-card" hidden>
            <h2 style="margin-top: 0">Xem trước</h2>
            <p class="sd-muted">Ô được tick sẵn khi bước đó có việc để làm. Bỏ tick những gì không muốn chạy. Ô xám: không có gì để làm hoặc bị chặn (đọc lý do).</p>
            <table class="sd-table">
                <thead><tr><th><input type="checkbox" id="sd-all" checked title="Chọn/bỏ tất cả domain"></th><th>Domain</th><th>Zone / VPS</th><th>1. Gỡ trỏ 301</th><th>2. Xoá source</th><th>3. Xoá thư mục</th><th>4. Xoá DNS</th></tr></thead>
                <tbody id="sd-plan"></tbody>
            </table>
            <div class="sd-note sd-danger-note">
                <label for="sd-confirm">Gõ <code><?= sdEscape(SiteDecommissioner::CONFIRM_WORD) ?></code> để xác nhận xoá các mục đã tick:</label>
                <input id="sd-confirm" autocomplete="off" style="width: 90px">
                <button type="button" class="danger" id="sd-run" disabled>Chạy các mục đã chọn</button>
                <button type="button" id="sd-stop" hidden>Dừng sau domain hiện tại</button>
                <span class="sd-muted" id="sd-run-status"></span>
            </div>
            <h3>Nhật ký</h3>
            <ul class="sd-log" id="sd-log"></ul>
        </section>
    <?php endif; ?>
</main>
<?php if ($authenticated): ?>
<script>
(() => {
    const csrf = <?= json_encode($csrf) ?>;
    const confirmWord = <?= json_encode(SiteDecommissioner::CONFIRM_WORD) ?>;
    const STEPS = ['redirect', 'source', 'folder', 'dns'];
    const STEP_LABEL = {redirect: 'Gỡ 301', source: 'Xoá source', folder: 'Xoá thư mục', dns: 'Xoá DNS'};
    const STATUS_LABEL = {ready: 'Sẵn sàng', nothing: 'Không có gì', blocked: 'Bị chặn', error: 'Lỗi đọc'};
    const $ = (id) => document.getElementById(id);
    const plans = new Map();
    let busy = false;
    let stopRequested = false;

    function el(tag, attrs = {}, children = []) {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(attrs)) {
            if (key === 'text') node.textContent = value;
            else if (key === 'class') node.className = value;
            else if (value === true) node.setAttribute(key, '');
            else if (value !== false && value !== null && value !== undefined) node.setAttribute(key, value);
        }
        for (const child of [].concat(children)) if (child) node.append(child);
        return node;
    }

    async function post(action, data) {
        const body = new URLSearchParams({action, csrf_token: csrf});
        for (const [key, value] of Object.entries(data)) {
            if (Array.isArray(value)) value.forEach((v) => body.append(key + '[]', v));
            else body.append(key, value);
        }
        const response = await fetch(location.pathname, {method: 'POST', body, credentials: 'same-origin'});
        const text = await response.text();
        try { return JSON.parse(text); } catch (e) { return {error: 'Phản hồi không hợp lệ (HTTP ' + response.status + '): ' + text.slice(0, 200)}; }
    }

    function log(text, cls = '') {
        const time = new Date().toLocaleTimeString('vi-VN');
        $('sd-log').prepend(el('li', {class: cls ? 'sd-result ' + cls : ''}, [time + ' · ' + text]));
    }

    function enabledSteps() {
        return [...document.querySelectorAll('.sd-step-toggle:checked')].map((c) => c.value);
    }

    function stepCell(domain, step, info) {
        const td = el('td', {class: 'step', id: 'cell-' + step + '-' + domain});
        if (!info) { td.textContent = '—'; return td; }
        const ready = info.status === 'ready';
        const box = el('input', {type: 'checkbox', class: 'sd-task', 'data-domain': domain, 'data-step': step,
            checked: ready && enabledSteps().includes(step), disabled: !ready});
        td.append(el('label', {}, [box, ' ', el('span', {class: 'sd-badge ' + info.status, text: STATUS_LABEL[info.status] || info.status})]));
        td.append(el('div', {text: info.summary}));
        if (info.items && info.items.length) {
            td.append(el('details', {}, [el('summary', {class: 'sd-muted', text: 'Chi tiết (' + info.items.length + ')'}),
                el('ul', {}, info.items.map((item) => el('li', {text: item})))]));
        }
        td.append(el('span', {class: 'sd-result', id: 'res-' + step + '-' + domain}));
        return td;
    }

    function renderRow(domain, plan) {
        const row = el('tr', {id: 'row-' + domain});
        const rowBox = el('input', {type: 'checkbox', class: 'sd-domain', value: domain, checked: !!plan && !plan.error});
        rowBox.addEventListener('change', updateRunButton);
        row.append(el('td', {}, [rowBox]));
        row.append(el('td', {}, [el('b', {text: domain})]));
        if (!plan) {
            row.append(el('td', {colspan: 5, class: 'sd-muted', text: 'Đang xem trước…'}));
        } else if (plan.error) {
            rowBox.checked = false; rowBox.disabled = true;
            row.append(el('td', {colspan: 5, class: 'sd-error', text: plan.error}));
        } else {
            row.append(el('td', {}, [el('div', {text: 'Zone: ' + (plan.zone || '—')}), el('div', {text: 'VPS: ' + (plan.vps_ip || '—')})]));
            STEPS.forEach((step) => row.append(stepCell(domain, step, plan.steps[step])));
        }
        const old = $('row-' + domain);
        if (old) old.replaceWith(row); else $('sd-plan').append(row);
        row.querySelectorAll('.sd-task').forEach((c) => c.addEventListener('change', updateRunButton));
    }

    function selectedTasks() {
        const tasks = [];
        document.querySelectorAll('.sd-domain:checked').forEach((box) => {
            const domain = box.value;
            const steps = STEPS.filter((step) => {
                const c = document.querySelector('.sd-task[data-domain="' + CSS.escape(domain) + '"][data-step="' + step + '"]');
                return c && c.checked && !c.disabled;
            });
            if (steps.length) tasks.push({domain, steps});
        });
        return tasks;
    }

    function updateRunButton() {
        const count = selectedTasks().reduce((n, t) => n + t.steps.length, 0);
        $('sd-run').disabled = busy || count === 0 || $('sd-confirm').value.trim() !== confirmWord;
        $('sd-run').textContent = 'Chạy ' + count + ' mục đã chọn';
    }

    async function preview() {
        if (busy) return;
        busy = true; $('sd-preview').disabled = true; plans.clear();
        $('sd-plan').replaceChildren(); $('sd-confirm').value = ''; updateRunButton();
        const parsed = await post('parse_json', {domains: $('sd-domains').value});
        if (parsed.error) { $('sd-preview-status').textContent = parsed.error; busy = false; $('sd-preview').disabled = false; return; }
        if (parsed.invalid.length) log('Bỏ qua dòng không hợp lệ: ' + parsed.invalid.join(', '), 'fail');
        if (!parsed.domains.length) { $('sd-preview-status').textContent = 'Chưa có domain hợp lệ.'; busy = false; $('sd-preview').disabled = false; return; }
        $('sd-plan-card').hidden = false;
        parsed.domains.forEach((d) => renderRow(d, null));
        const backup = document.querySelector('input[name="sd-backup"]:checked').value;
        const dns = document.querySelector('input[name="sd-dns"]:checked').value;
        let refresh = $('sd-refresh').checked ? '1' : '';
        let done = 0;
        for (const domain of parsed.domains) {
            $('sd-preview-status').textContent = 'Đang xem trước ' + (done + 1) + '/' + parsed.domains.length + ': ' + domain;
            const plan = await post('preview_json', {domain, requested: parsed.domains, dns_mode: dns, backup_mode: backup, refresh,
                folder_all: $('sd-folder-all').checked ? '1' : ''});
            refresh = '';
            plans.set(domain, plan);
            renderRow(domain, plan);
            done++;
        }
        $('sd-preview-status').textContent = 'Xem trước xong ' + done + ' domain. Chưa có gì bị thay đổi.';
        busy = false; $('sd-preview').disabled = false; updateRunButton();
    }

    async function run() {
        const tasks = selectedTasks();
        const count = tasks.reduce((n, t) => n + t.steps.length, 0);
        if (!count || $('sd-confirm').value.trim() !== confirmWord) return;
        const lines = tasks.map((t) => '• ' + t.domain + ': ' + t.steps.map((s) => STEP_LABEL[s]).join(', '));
        if (!window.confirm('XOÁ KHÔNG HOÀN TÁC ' + count + ' mục trên ' + tasks.length + ' domain:\n\n' + lines.slice(0, 30).join('\n')
            + (lines.length > 30 ? '\n…' : '') + '\n\nTiếp tục?')) return;
        busy = true; stopRequested = false; $('sd-stop').disabled = false;
        $('sd-run').disabled = true; $('sd-preview').disabled = true; $('sd-stop').hidden = false;
        document.querySelectorAll('.sd-task, .sd-domain, #sd-all').forEach((c) => c.disabled = true);
        let ok = 0, fail = 0, index = 0;
        for (const task of tasks) {
            if (stopRequested) { log('Đã dừng theo yêu cầu.', 'fail'); break; }
            index++;
            for (const step of task.steps) {
                $('sd-run-status').textContent = 'Domain ' + index + '/' + tasks.length + ': ' + task.domain + ' · ' + STEP_LABEL[step];
                const res = $('res-' + step + '-' + task.domain);
                res.className = 'sd-result'; res.textContent = '⏳ Đang chạy…';
                const r = await post('run_json', {domain: task.domain, step, confirm: $('sd-confirm').value.trim()});
                const success = !r.error && r.ok;
                const text = r.error ? r.error : (r.messages || []).join('\n');
                res.className = 'sd-result ' + (success ? 'ok' : 'fail');
                res.textContent = (success ? '✅ ' : '❌ ') + text;
                log(task.domain + ' · ' + STEP_LABEL[step] + ': ' + (success ? 'xong' : 'lỗi') + ' — ' + text.replace(/\n/g, ' | '), success ? 'ok' : 'fail');
                success ? ok++ : fail++;
            }
        }
        $('sd-run-status').textContent = 'Hoàn tất: ' + ok + ' mục thành công, ' + fail + ' mục lỗi. Bấm Xem trước lại để kiểm tra.';
        $('sd-confirm').value = ''; $('sd-stop').hidden = true;
        busy = false; $('sd-preview').disabled = false; updateRunButton();
    }

    $('sd-preview').addEventListener('click', preview);
    $('sd-run').addEventListener('click', run);
    $('sd-stop').addEventListener('click', () => { stopRequested = true; $('sd-stop').disabled = true; });
    $('sd-confirm').addEventListener('input', updateRunButton);
    $('sd-all').addEventListener('change', (e) => {
        document.querySelectorAll('.sd-domain:not(:disabled)').forEach((c) => c.checked = e.target.checked);
        updateRunButton();
    });
    document.querySelectorAll('.sd-step-toggle').forEach((toggle) => toggle.addEventListener('change', () => {
        document.querySelectorAll('.sd-task[data-step="' + toggle.value + '"]:not(:disabled)').forEach((c) => c.checked = toggle.checked);
        updateRunButton();
    }));
})();
</script>
<?php endif; ?>
</body>
</html>
