<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (!miniWpIsSecureRequest()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'HTTPS is required.']);
    exit;
}

session_start();
$sessionToken = $_SESSION['mini_wp_csrf'] ?? '';
if (!is_string($sessionToken) || $sessionToken === ''
    || !hash_equals($sessionToken, (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Session expired. Reload the page and try again.']);
    exit;
}
session_write_close();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'error' => 'POST is required.']);
    exit;
}
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    http_response_code(415);
    echo json_encode(['success' => false, 'error' => 'Content-Type application/json is required.']);
    exit;
}

set_time_limit(0);

try {
    $requestBody = (string) file_get_contents('php://input');
    if (strlen($requestBody) > 8192) {
        throw new InvalidArgumentException('Request body is too large.');
    }
    $payload = json_decode($requestBody, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) {
        throw new InvalidArgumentException('Request body must be a JSON object.');
    }

    foreach (['source_vps_id', 'destination_vps_id', 'source_domain', 'destination_domain', 'php_version'] as $field) {
        if (!is_string($payload[$field] ?? null) || trim((string) $payload[$field]) === '') {
            throw new InvalidArgumentException('Complete all migration fields.');
        }
    }
    $replaceValue = $payload['replace_existing'] ?? '';
    if (!in_array($replaceValue, ['', '1'], true)) {
        throw new InvalidArgumentException('Invalid replacement option.');
    }

    $repository = new VpsProfileRepository();
    $sourceProfile = $repository->getProfile(trim((string) $payload['source_vps_id']));
    $destinationProfile = $repository->getProfile(trim((string) $payload['destination_vps_id']));
    $sourceProfile['aapanel_verify_tls'] = $sourceProfile['aapanel_verify_tls']
        ?? miniWpEnvBool('AAPANEL_VERIFY_TLS', true);
    $destinationProfile['aapanel_verify_tls'] = $destinationProfile['aapanel_verify_tls']
        ?? miniWpEnvBool('AAPANEL_VERIFY_TLS', true);

    $result = (new SiteMigrator())->migrate(
        $sourceProfile,
        $destinationProfile,
        strtolower(trim((string) $payload['source_domain'])),
        strtolower(trim((string) $payload['destination_domain'])),
        trim((string) $payload['php_version']),
        $replaceValue === '1',
        miniWpEnv('AAPANEL_WEBROOT', '/www/wwwroot') ?? '/www/wwwroot',
        miniWpEnv('WP_CLI_BINARY', 'wp') ?? 'wp'
    );

    echo json_encode([
        'success' => true,
        'message' => 'Migration completed successfully.',
        'result' => $result,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException | JsonException $exception) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(502);
    error_log('WordPress site migration failed: ' . $exception->getMessage());
    echo json_encode([
        'success' => false,
        'error' => $exception->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
