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
    if (strlen($requestBody) > 100000) {
        throw new InvalidArgumentException('Request body is too large.');
    }
    $payload = json_decode($requestBody, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !is_string($payload['vps_id'] ?? null)) {
        throw new InvalidArgumentException('Select a VPS.');
    }

    $action = $payload['action'] ?? null;
    if (!in_array($action, ['discover', 'status', 'set'], true)) {
        throw new InvalidArgumentException('Invalid WP-Cron action.');
    }

    $profile = (new VpsProfileRepository())->getSshProfile($payload['vps_id']);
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

    $sitePaths = $payload['sites'] ?? null;
    if (!is_array($sitePaths) || $sitePaths === []) {
        throw new InvalidArgumentException('Select at least one WordPress site.');
    }
    if (count($sitePaths) > 20) {
        throw new InvalidArgumentException('Select no more than 20 WordPress sites per request.');
    }

    foreach ($sitePaths as $sitePath) {
        if (!is_string($sitePath) || trim($sitePath) === '' || strlen($sitePath) > 4096) {
            throw new InvalidArgumentException('A WordPress site path is invalid.');
        }
    }
    $sitePaths = array_values(array_unique($sitePaths));

    $disabledValue = null;
    if ($action === 'set') {
        $disabledValue = $payload['disabled'] ?? null;
        if (!is_bool($disabledValue)) {
            throw new InvalidArgumentException('Choose whether WP-Cron should be disabled.');
        }
    }

    $results = [];
    foreach ($sitePaths as $sitePath) {
        try {
            $cronStatus = $action === 'status'
                ? $wpCli->getWpCronStatus($sitePath)
                : $wpCli->setWpCronDisabled($sitePath, $disabledValue);
            $results[] = [
                'site' => $sitePath,
                'status' => 'ok',
                'configured' => $cronStatus['configured'],
                'disabled' => $cronStatus['disabled'],
                'message' => $action === 'status'
                    ? ($cronStatus['disabled']
                        ? 'WP-Cron đang bị vô hiệu hóa.'
                        : 'WP-Cron đang được bật.')
                    : ($cronStatus['disabled']
                        ? 'Đã vô hiệu hóa WP-Cron.'
                        : 'Đã bật lại WP-Cron.'),
            ];
        } catch (Throwable $exception) {
            error_log('WP-Cron action failed for a site: ' . $exception->getMessage());
            $results[] = [
                'site' => $sitePath,
                'status' => 'error',
                'message' => $exception->getMessage(),
            ];
        }
    }

    $errorCount = count(array_filter($results, static function (array $result): bool {
        return $result['status'] === 'error';
    }));
    echo json_encode([
        'status' => 'completed',
        'success_count' => count($results) - $errorCount,
        'error_count' => $errorCount,
        'results' => $results,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException | JsonException $exception) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(502);
    error_log('WP-Cron setting failed: ' . $exception->getMessage());
    echo json_encode([
        'status' => 'error',
        'message' => $exception->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
