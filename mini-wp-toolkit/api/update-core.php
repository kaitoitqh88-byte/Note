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
    if (strlen($requestBody) > 8192) {
        throw new InvalidArgumentException('Request body is too large.');
    }
    $payload = json_decode($requestBody, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !is_string($payload['vps_id'] ?? null)) {
        throw new InvalidArgumentException('Select a VPS.');
    }

    $action = $payload['action'] ?? null;
    if (!in_array($action, ['discover', 'status', 'update'], true)) {
        throw new InvalidArgumentException('Invalid WordPress core update action.');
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
                ? 'Không tìm thấy cài đặt WordPress nào.'
                : 'Tìm thấy ' . count($sites) . ' website WordPress.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $sitePath = $payload['site'] ?? null;
    if (!is_string($sitePath) || $sitePath === '' || strlen($sitePath) > 4096) {
        throw new InvalidArgumentException('A WordPress site path is required.');
    }

    $currentVersion = $wpCli->getCoreVersion($sitePath);

    if ($action === 'status') {
        echo json_encode([
            'status' => 'ok',
            'current_version' => $currentVersion,
            'available_updates' => $wpCli->checkCoreUpdates($sitePath),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $targetVersion = $payload['target_version'] ?? null;
    if ($targetVersion !== null && (!is_string($targetVersion) || trim($targetVersion) === '')) {
        throw new InvalidArgumentException('The target WordPress version is invalid.');
    }
    $targetVersion = is_string($targetVersion) ? trim($targetVersion) : null;

    $beforeVersion = $currentVersion;
    $commandOutput = $wpCli->updateCore($sitePath, $targetVersion);
    $afterVersion = $wpCli->getCoreVersion($sitePath);

    echo json_encode([
        'status' => 'completed',
        'before_version' => $beforeVersion,
        'current_version' => $afterVersion,
        'changed' => $beforeVersion !== $afterVersion,
        'message' => $beforeVersion === $afterVersion
            ? 'WordPress đã ở phiên bản yêu cầu hoặc không có bản cập nhật mới.'
            : 'Đã cập nhật WordPress từ ' . $beforeVersion . ' lên ' . $afterVersion . '.',
        'command_output' => $commandOutput,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException | JsonException $exception) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(502);
    error_log('WordPress core update failed: ' . $exception->getMessage());
    echo json_encode([
        'status' => 'error',
        'message' => $exception->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
