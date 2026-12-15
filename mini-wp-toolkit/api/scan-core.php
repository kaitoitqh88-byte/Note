<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (!miniWpIsSecureRequest()) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'HTTPS is required.']);
    exit;
}

session_start();
$sessionToken = $_SESSION['mini_wp_csrf'] ?? '';
if (!is_string($sessionToken) || $sessionToken === ''
    || !hash_equals($sessionToken, (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Session expired. Reload the page and try again.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['status' => 'error', 'message' => 'POST is required.']);
    exit;
}
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    http_response_code(415);
    echo json_encode(['status' => 'error', 'message' => 'Content-Type application/json is required.']);
    exit;
}

session_write_close();
set_time_limit(0);

try {
    $requestBody = (string) file_get_contents('php://input');
    if (strlen($requestBody) > 4096) {
        throw new InvalidArgumentException('Request body is too large.');
    }
    $payload = json_decode($requestBody, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !is_string($payload['vps_id'] ?? null)) {
        throw new InvalidArgumentException('Select a VPS to scan.');
    }

    $action = $payload['action'] ?? null;
    if (!in_array($action, ['discover', 'scan_all'], true)) {
        throw new InvalidArgumentException('Invalid scan action.');
    }

    $profile = (new VpsProfileRepository())->getProfile($payload['vps_id']);
    $webRoot = rtrim(miniWpEnv('AAPANEL_WEBROOT', '/www/wwwroot') ?? '/www/wwwroot', '/');
    $wpCli = new RemoteWpCli(
        $profile['ip'],
        $profile['ssh_port'],
        $profile['username'],
        $profile['password'],
        miniWpEnv('WP_CLI_BINARY', 'wp') ?? 'wp',
        $webRoot
    );

    if ($action === 'discover') {
        $sites = $wpCli->findWordPressSites();
        echo json_encode([
            'status' => $sites === [] ? 'no_sites' : 'listed',
            'sites' => $sites,
            'message' => $sites === []
                ? 'Không tìm thấy cài đặt WordPress nào trong thư mục website.'
                : 'Tìm thấy ' . count($sites) . ' website WordPress.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $sitePath = $payload['site'] ?? null;
    if (!is_string($sitePath) || $sitePath === '' || strlen($sitePath) > 4096) {
        throw new InvalidArgumentException('A WordPress site path is required.');
    }

    try {
        $phpFindings = $wpCli->scanPhpFiles($sitePath);
        $structure = $wpCli->scanWordPressStructure($sitePath);
        $rootIndexTypes = $phpFindings[0]['types'] ?? [];
        $structure['root_index_types'] = $rootIndexTypes;
        $structureIssueCount = count($rootIndexTypes);
        if (!$structure['root_index_exists']) {
            $structureIssueCount++;
        }
        if ($structure['root_images_directory_exists']) {
            $structureIssueCount++;
        }
        $highRisk = $structure['root_images_directory_exists'];
        $php = [
            'status' => $structureIssueCount === 0 ? 'clean' : 'issues',
            'risk_level' => $highRisk ? 'high' : ($structureIssueCount > 0 ? 'review' : 'normal'),
            'message' => $highRisk
                ? 'NGUY CƠ CAO: phát hiện thư mục images ở thư mục gốc; cần kiểm tra thủ công.'
                : ($structureIssueCount === 0
                    ? 'Không phát hiện dấu hiệu bất thường trong index.php gốc.'
                    : 'Cần kiểm tra index.php gốc hoặc xác nhận file này tồn tại.'),
            'findings' => $phpFindings,
            'structure' => $structure,
        ];
    } catch (Throwable $exception) {
        $php = ['status' => 'error', 'message' => $exception->getMessage(), 'findings' => []];
    }

    $hasError = $php['status'] === 'error';
    $hasIssues = $php['status'] === 'issues';
    echo json_encode([
        'status' => $hasError ? 'error' : ($hasIssues ? 'issues' : 'clean'),
        'site' => $sitePath,
        'message' => $php['message'],
        'php' => $php,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (JsonException $exception) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Request body must be valid JSON.']);
} catch (Throwable $exception) {
    http_response_code(502);
    error_log('WordPress site scan failed: ' . $exception->getMessage());
    echo json_encode([
        'status' => 'error',
        'message' => $exception->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
