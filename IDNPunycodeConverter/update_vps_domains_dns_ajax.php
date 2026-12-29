<?php
declare(strict_types=1);

require_once __DIR__ . '/update_vps_domains_dns.php';

function vpsDnsAjaxHttpsRequest(): bool
{
    return isset($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off' && $_SERVER['HTTPS'] !== '';
}

function vpsDnsAjaxIsLoopback(): bool
{
    $address = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($address === '::1') {
        return true;
    }

    $longAddress = ip2long($address);
    return $longAddress !== false && (($longAddress & 0xff000000) === 0x7f000000);
}

function vpsDnsAjaxSendJson(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function vpsDnsAjaxSnapshot(array $job): array
{
    $updates = $job['updates'] ?? [];
    $samples = [];
    foreach (array_slice($updates, 0, 50) as $update) {
        $samples[] = [
            'domain' => $update['domain'],
            'old_ip' => $update['old_ip'],
            'new_ip' => $update['new_ip'],
        ];
    }

    return [
        'job_id' => $job['job_id'],
        'phase' => $job['phase'],
        'vps_count' => $job['vps_count'] ?? 0,
        'listed_domains' => $job['listed_domains'] ?? 0,
        'unique_domains' => $job['unique_domains'] ?? 0,
        'processed' => $job['processed'] ?? 0,
        'total' => $job['total'] ?? 0,
        'updates_count' => count($updates),
        'unchanged' => $job['unchanged'] ?? 0,
        'missing_zones' => count($job['missing_zones'] ?? []),
        'ambiguous_zones' => count($job['ambiguous_domains'] ?? []),
        'missing_a_records' => count($job['missing_a_records'] ?? []),
        'conflicts' => count($job['conflicts'] ?? []),
        'invalid_domains' => count($job['invalid_domains'] ?? []),
        'apply_index' => $job['apply_index'] ?? null,
        'applied_count' => $job['applied_count'] ?? 0,
        'error' => $job['error'] ?? null,
        'update_samples' => $samples,
    ];
}

function vpsDnsAjaxGetJob(array $input): array
{
    $job = $_SESSION['vps_dns_job'] ?? null;
    if (!is_array($job) || !isset($job['job_id'], $input['job_id']) || !is_string($input['job_id'])
        || !hash_equals((string) $job['job_id'], $input['job_id'])) {
        throw new RuntimeException('Không tìm thấy phiên xử lý. Hãy bắt đầu xem trước lại.');
    }

    return $job;
}

function vpsDnsAjaxPreviewStart(): array
{
    $previousJob = $_SESSION['vps_dns_job'] ?? [];
    if (is_array($previousJob) && ($previousJob['phase'] ?? '') === 'applying') {
        throw new RuntimeException('Đang áp dụng DNS; hãy tiếp tục hoặc đợi tiến trình này kết thúc.');
    }

    $mapPath = __DIR__ . '/vps_domains_map.json';
    $mapHash = hash_file('sha256', $mapPath);
    if ($mapHash === false) {
        throw new RuntimeException('Không thể đọc vps_domains_map.json.');
    }
    $map = vpsDnsLoadAssignments($mapPath);
    if (!hash_equals($mapHash, (string) hash_file('sha256', $mapPath))) {
        throw new RuntimeException('vps_domains_map.json đang thay đổi; hãy tạo lại map và thử lại.');
    }
    $zoneResults = vpsDnsGetAllZones(new CloudflareAPI(null, null, 100, false));
    $ambiguousZones = array_fill_keys($zoneResults['ambiguous_names'], true);

    $_SESSION['vps_dns_job'] = [
        'job_id' => bin2hex(random_bytes(16)),
        'phase' => 'preview',
        'map_hash' => $mapHash,
        'assignments' => $map['assignments'],
        'zones' => $zoneResults['by_name'],
        'ambiguous_zone_names' => $ambiguousZones,
        'conflicts' => $map['conflicts'],
        'invalid_domains' => $map['invalid_domains'],
        'listed_domains' => $map['listed_domains'],
        'unique_domains' => $map['unique_domains'],
        'vps_count' => $map['vps_count'],
        'total' => count($map['assignments']),
        'processed' => 0,
        'updates' => [],
        'unchanged' => 0,
        'missing_zones' => [],
        'ambiguous_domains' => [],
        'missing_a_records' => [],
        'error' => null,
    ];

    return vpsDnsAjaxSnapshot($_SESSION['vps_dns_job']);
}

function vpsDnsAjaxPreviewBatch(array $input): array
{
    $job = vpsDnsAjaxGetJob($input);
    if ($job['phase'] !== 'preview') {
        return vpsDnsAjaxSnapshot($job);
    }

    $api = new CloudflareAPI(null, null, 100, false);
    $assignments = $job['assignments'];
    $domains = array_keys($assignments);
    $end = min($job['processed'] + 20, count($domains));

    try {
        for ($index = $job['processed']; $index < $end; $index++) {
            $domain = $domains[$index];
            $ip = $assignments[$domain];

            if (isset($job['ambiguous_zone_names'][$domain])) {
                $job['ambiguous_domains'][] = $domain;
                $job['processed']++;
                continue;
            }
            if (!isset($job['zones'][$domain])) {
                $job['missing_zones'][] = $domain;
                $job['processed']++;
                continue;
            }

            $records = vpsDnsGetARecords($api, $job['zones'][$domain]['id'], $domain);
            if (!$records) {
                $job['missing_a_records'][] = $domain;
                $job['processed']++;
                continue;
            }

            foreach ($records as $record) {
                if (empty($record['id'])) {
                    throw new RuntimeException('DNS A record thiếu ID cho ' . $domain . '.');
                }

                $currentIp = (string) ($record['content'] ?? '');
                if ($currentIp === $ip) {
                    $job['unchanged']++;
                    continue;
                }

                $recordData = [
                    'type' => 'A',
                    'name' => $domain,
                    'content' => $ip,
                    'ttl' => $record['ttl'] ?? 1,
                ];
                foreach (['proxied', 'comment', 'tags', 'settings'] as $field) {
                    if (array_key_exists($field, $record)) {
                        $recordData[$field] = $record[$field];
                    }
                }

                $job['updates'][] = [
                    'domain' => $domain,
                    'zone_id' => $job['zones'][$domain]['id'],
                    'record_id' => (string) $record['id'],
                    'old_ip' => $currentIp,
                    'new_ip' => $ip,
                    'record_data' => $recordData,
                ];
            }

            $job['processed']++;
            usleep(300000);
        }

        if ($job['processed'] >= $job['total']) {
            $job['phase'] = 'preview_complete';
        }
    } catch (Throwable $e) {
        $job['phase'] = 'failed';
        $job['error'] = $e->getMessage();
    }

    $_SESSION['vps_dns_job'] = $job;
    return vpsDnsAjaxSnapshot($job);
}

function vpsDnsAjaxApplyStart(array $input): array
{
    $job = vpsDnsAjaxGetJob($input);
    if ($job['phase'] !== 'preview_complete') {
        throw new RuntimeException('Cần hoàn tất dry-run trước khi áp dụng.');
    }
    if (!$job['updates']) {
        throw new RuntimeException('Không có DNS record nào cần cập nhật.');
    }

    $mapPath = __DIR__ . '/vps_domains_map.json';
    $mapContent = file_get_contents($mapPath);
    if ($mapContent === false || !hash_equals($job['map_hash'], hash('sha256', $mapContent))) {
        throw new RuntimeException('vps_domains_map.json đã thay đổi sau dry-run. Hãy tạo preview mới.');
    }

    $expected = 'UPDATE ' . count($job['updates']);
    $confirmation = $input['confirmation'] ?? null;
    if (!is_string($confirmation) || !hash_equals($expected, trim($confirmation))) {
        throw new RuntimeException('Xác nhận không khớp; không có DNS record nào được cập nhật.');
    }

    $job['phase'] = 'applying';
    $job['apply_index'] = 0;
    $job['applied_count'] = 0;
    $job['error'] = null;
    $_SESSION['vps_dns_job'] = $job;
    return vpsDnsAjaxSnapshot($job);
}

function vpsDnsAjaxApplyBatch(array $input): array
{
    $job = vpsDnsAjaxGetJob($input);
    if ($job['phase'] !== 'applying') {
        return vpsDnsAjaxSnapshot($job);
    }

    $api = new CloudflareAPI(null, null, 100, false);
    $end = min($job['apply_index'] + 10, count($job['updates']));

    for ($index = $job['apply_index']; $index < $end; $index++) {
        $update = $job['updates'][$index];
        try {
            $response = $api->updateDNSRecordAdvanced(
                $update['zone_id'],
                $update['record_id'],
                $update['record_data']
            );
            if (!is_array($response) || empty($response['success'])) {
                $details = is_array($response)
                    ? json_encode($response['errors'] ?? $response, JSON_UNESCAPED_UNICODE)
                    : 'Phản hồi không hợp lệ';
                throw new RuntimeException((string) $details);
            }
        } catch (Throwable $e) {
            $job['phase'] = 'failed';
            $job['error'] = $update['domain'] . ': ' . $e->getMessage();
            break;
        }

        $job['apply_index']++;
        $job['applied_count']++;
        usleep(300000);
    }

    if ($job['phase'] === 'applying' && $job['apply_index'] >= count($job['updates'])) {
        $job['phase'] = 'complete';
    }

    $_SESSION['vps_dns_job'] = $job;
    return vpsDnsAjaxSnapshot($job);
}

function vpsDnsAjaxRenderPage(string $csrfToken, bool $authenticated, bool $passwordConfigured): void
{
    header('Content-Type: text/html; charset=utf-8');
    $csrfJson = json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    $secureWarning = !vpsDnsAjaxHttpsRequest() && !vpsDnsAjaxIsLoopback();
    ?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cập nhật DNS theo VPS</title>
    <style>
        body { font: 16px/1.5 system-ui, sans-serif; margin: 2rem auto; max-width: 900px; padding: 0 1rem; color: #172033; }
        h1 { margin-bottom: .3rem; }
        .card { border: 1px solid #d5dbea; border-radius: 10px; padding: 1rem; margin: 1rem 0; }
        .warning { color: #8a4b00; background: #fff4d6; padding: .8rem; border-radius: 6px; }
        .error { color: #9c1b1b; white-space: pre-wrap; }
        button { padding: .65rem 1rem; margin: .25rem .4rem .25rem 0; cursor: pointer; }
        button:disabled { cursor: wait; opacity: .6; }
        progress { width: 100%; height: 1.2rem; }
        pre { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 25rem; overflow: auto; }
        label { display: block; margin: .5rem 0; }
        input[type=password] { min-width: 18rem; padding: .5rem; }
        .muted { color: #5d667a; }
    </style>
</head>
<body>
    <h1>Cập nhật DNS theo VPS domain map</h1>
    <p class="muted">Chỉ sửa A record apex đã tồn tại; không tạo record và bỏ qua domain/IP xung đột.</p>
    <?php if ($secureWarning): ?>
        <p class="warning">Trang quản trị DNS yêu cầu HTTPS khi truy cập từ máy khác. Hãy cấu hình HTTPS trước khi đăng nhập.</p>
    <?php endif; ?>
    <?php if (!$passwordConfigured): ?>
        <p class="warning">Chưa bật công cụ: hãy đặt biến môi trường <code>VPS_DNS_TOOL_PASSWORD</code> (ít nhất 16 ký tự) rồi khởi động lại PHP.</p>
    <?php elseif (!$authenticated): ?>
        <section class="card" id="login">
            <h2>Đăng nhập</h2>
            <form id="login-form">
                <label for="password">Mật khẩu công cụ</label>
                <input id="password" type="password" autocomplete="current-password" required>
                <button type="submit">Đăng nhập</button>
            </form>
            <p id="login-error" class="error"></p>
        </section>
    <?php else: ?>
        <section class="card">
            <button id="preview-button">Tạo dry-run / tiếp tục</button>
            <button id="apply-button" disabled>Áp dụng DNS</button>
            <button id="logout-button">Đăng xuất</button>
            <progress id="progress" value="0" max="1"></progress>
            <p id="status">Chưa chạy preview.</p>
            <p id="error" class="error"></p>
        </section>
        <section class="card">
            <h2>Kết quả</h2>
            <pre id="results" class="muted">Chưa có kết quả.</pre>
        </section>
    <?php endif; ?>
    <script>
        let csrfToken = <?php echo $csrfJson; ?>;
        const authenticated = <?php echo $authenticated ? 'true' : 'false'; ?>;
        const passwordConfigured = <?php echo $passwordConfigured ? 'true' : 'false'; ?>;
        let currentJob = null;
        let previewRequestBusy = false;
        let applyRequestBusy = false;

        async function sendAction(action, values = {}) {
            const response = await fetch(window.location.href, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({ action, ...values })
            });
            let result;
            try {
                result = await response.json();
            } catch (error) {
                throw new Error('Phản hồi máy chủ không hợp lệ.');
            }
            if (!response.ok || !result.success) {
                throw new Error(result.error || `HTTP ${response.status}`);
            }
            if (result.csrf_token) csrfToken = result.csrf_token;
            if (result.job) currentJob = result.job;
            return result;
        }

        function renderJob(job) {
            currentJob = job;
            const progress = document.getElementById('progress');
            const status = document.getElementById('status');
            const applyButton = document.getElementById('apply-button');
            if (!progress || !status || !applyButton) return;

            const isPreview = job.phase === 'preview' || job.phase === 'preview_complete';
            const isApplying = job.phase === 'applying' || job.phase === 'complete'
                || (job.phase === 'failed' && job.apply_index !== null);
            const total = Number(job.total || 0);
            const processed = isPreview ? Number(job.processed || 0) : Number(job.applied_count || 0);
            const applyTotal = Number(job.updates_count || 0);
            progress.max = isPreview ? Math.max(total, 1) : Math.max(applyTotal, 1);
            progress.value = isPreview ? processed : (isApplying ? processed : 0);
            status.textContent = isPreview
                ? `Preview: ${processed}/${total}; dự kiến cập nhật ${job.updates_count} A record.`
                : `Trạng thái: ${job.phase}; đã cập nhật ${job.applied_count || 0}/${applyTotal} record.`;

            applyButton.disabled = previewRequestBusy || applyRequestBusy
                || !['preview_complete', 'applying'].includes(job.phase)
                || !job.updates_count;
            applyButton.textContent = job.phase === 'applying' ? 'Tiếp tục áp dụng' : 'Áp dụng DNS';
            const previewButton = document.getElementById('preview-button');
            previewButton.disabled = previewRequestBusy || applyRequestBusy || job.phase === 'applying';
            previewButton.textContent = job.phase === 'preview'
                ? 'Tiếp tục xem trước'
                : 'Tạo dry-run';
            const lines = [
                `VPS: ${job.vps_count || '-'}; domain entries: ${job.listed_domains || '-'}; domain duy nhất: ${job.unique_domains || '-'}`,
                `A record cần cập nhật: ${job.updates_count}; đã đúng: ${job.unchanged}`,
                `Zone thiếu: ${job.missing_zones}; zone trùng tên: ${job.ambiguous_zones}; A record thiếu: ${job.missing_a_records}`,
                `Domain xung đột IP: ${job.conflicts}; domain không hợp lệ: ${job.invalid_domains}`,
                '',
                'Các thay đổi đầu tiên:'
            ];
            for (const item of (job.update_samples || [])) {
                lines.push(`${item.domain}: ${item.old_ip} -> ${item.new_ip}`);
            }
            if (job.updates_count > (job.update_samples || []).length) {
                lines.push(`... còn ${job.updates_count - job.update_samples.length} thay đổi.`);
            }
            const results = document.getElementById('results');
            if (results) results.textContent = lines.join('\n');
            const error = document.getElementById('error');
            if (error) error.textContent = job.error || '';
        }

        async function runPreview() {
            const button = document.getElementById('preview-button');
            previewRequestBusy = true;
            button.disabled = true;
            document.getElementById('error').textContent = '';
            try {
                let job = currentJob && currentJob.phase === 'preview'
                    ? currentJob
                    : (await sendAction('preview_start')).job;
                renderJob(job);
                while (job.phase === 'preview') {
                    job = (await sendAction('preview_batch', { job_id: job.job_id })).job;
                    renderJob(job);
                    if (job.phase === 'failed') throw new Error(job.error || 'Preview thất bại.');
                }
            } catch (error) {
                document.getElementById('error').textContent = error.message;
            } finally {
                previewRequestBusy = false;
                if (currentJob) renderJob(currentJob);
                else button.disabled = false;
            }
        }

        async function runApply() {
            if (!currentJob || !['preview_complete', 'applying'].includes(currentJob.phase)) return;
            try {
                let job = currentJob;
                if (job.phase === 'preview_complete') {
                    const confirmation = prompt(`Xác nhận bằng cách nhập chính xác: UPDATE ${job.updates_count}`);
                    if (confirmation === null) return;
                    job = (await sendAction('apply_start', {
                        job_id: job.job_id,
                        confirmation
                    })).job;
                }
                applyRequestBusy = true;
                renderJob(job);
                while (job.phase === 'applying') {
                    job = (await sendAction('apply_batch', { job_id: job.job_id })).job;
                    renderJob(job);
                    if (job.phase === 'failed') throw new Error(job.error || 'Áp dụng DNS thất bại.');
                }
            } catch (error) {
                document.getElementById('error').textContent = error.message;
            } finally {
                applyRequestBusy = false;
                if (currentJob) renderJob(currentJob);
            }
        }

        if (passwordConfigured && !authenticated) {
            document.getElementById('login-form').addEventListener('submit', async (event) => {
                event.preventDefault();
                const error = document.getElementById('login-error');
                error.textContent = '';
                try {
                    await sendAction('login', { password: document.getElementById('password').value });
                    window.location.reload();
                } catch (exception) {
                    error.textContent = exception.message;
                }
            });
        }

        if (authenticated) {
            document.getElementById('preview-button').addEventListener('click', runPreview);
            document.getElementById('apply-button').addEventListener('click', runApply);
            document.getElementById('logout-button').addEventListener('click', async () => {
                try {
                    await sendAction('logout');
                    window.location.reload();
                } catch (error) {
                    document.getElementById('error').textContent = error.message;
                }
            });
            sendAction('job_status').then((result) => {
                if (result.job) renderJob(result.job);
            }).catch((error) => {
                document.getElementById('error').textContent = error.message;
            });
        }
    </script>
</body>
</html>
    <?php
}

if (PHP_SAPI === 'cli') {
    return;
}

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

$isHttps = vpsDnsAjaxHttpsRequest();
$remoteIsLoopback = vpsDnsAjaxIsLoopback();
if (!$isHttps && !$remoteIsLoopback) {
    http_response_code(403);
    exit('HTTPS is required for remote access.');
}

session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Strict',
]);
session_start();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

require_once dirname(__DIR__) . '/includes/tool_env.php';
$toolPassword = toolEnv('VPS_DNS_TOOL_PASSWORD');
$passwordConfigured = is_string($toolPassword) && strlen($toolPassword) >= 16;
$authenticated = !empty($_SESSION['vps_dns_authenticated']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$passwordConfigured) {
        vpsDnsAjaxSendJson(['success' => false, 'error' => 'Công cụ chưa được cấu hình mật khẩu.'], 503);
    }
    if (!hash_equals((string) $_SESSION['csrf_token'], (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        vpsDnsAjaxSendJson(['success' => false, 'error' => 'CSRF token không hợp lệ.'], 403);
    }

    $body = file_get_contents('php://input');
    if ($body === false || strlen($body) > 16384) {
        vpsDnsAjaxSendJson(['success' => false, 'error' => 'Yêu cầu không hợp lệ hoặc quá lớn.'], 400);
    }
    try {
        $input = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        vpsDnsAjaxSendJson(['success' => false, 'error' => 'JSON không hợp lệ.'], 400);
    }
    if (!is_array($input) || !isset($input['action']) || !is_string($input['action'])) {
        vpsDnsAjaxSendJson(['success' => false, 'error' => 'Thiếu action hợp lệ.'], 400);
    }

    if ($input['action'] === 'login') {
        $password = $input['password'] ?? null;
        if (!is_string($password) || !hash_equals($toolPassword, $password)) {
            usleep(500000);
            vpsDnsAjaxSendJson(['success' => false, 'error' => 'Mật khẩu không đúng.'], 401);
        }
        session_regenerate_id(true);
        $_SESSION['vps_dns_authenticated'] = true;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        vpsDnsAjaxSendJson([
            'success' => true,
            'csrf_token' => $_SESSION['csrf_token'],
        ]);
    }

    if (!$authenticated) {
        vpsDnsAjaxSendJson(['success' => false, 'error' => 'Vui lòng đăng nhập lại.'], 401);
    }

    if ($input['action'] === 'logout') {
        $_SESSION = [];
        session_destroy();
        vpsDnsAjaxSendJson(['success' => true]);
    }

    set_time_limit(60);
    try {
        switch ($input['action']) {
            case 'preview_start':
                $result = vpsDnsAjaxPreviewStart();
                break;
            case 'preview_batch':
                $result = vpsDnsAjaxPreviewBatch($input);
                break;
            case 'apply_start':
                $result = vpsDnsAjaxApplyStart($input);
                break;
            case 'apply_batch':
                $result = vpsDnsAjaxApplyBatch($input);
                break;
            case 'job_status':
                $job = $_SESSION['vps_dns_job'] ?? null;
                $result = is_array($job) ? vpsDnsAjaxSnapshot($job) : null;
                break;
            default:
                vpsDnsAjaxSendJson(['success' => false, 'error' => 'Action không hợp lệ.'], 400);
        }
        vpsDnsAjaxSendJson(['success' => true, 'job' => $result]);
    } catch (Throwable $e) {
        vpsDnsAjaxSendJson(['success' => false, 'error' => $e->getMessage()], 400);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}

vpsDnsAjaxRenderPage((string) $_SESSION['csrf_token'], $authenticated, $passwordConfigured);
