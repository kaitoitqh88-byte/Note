<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('html_errors', '0');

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

session_write_close();
set_time_limit(0);

try {
    $requestBody = (string) file_get_contents('php://input');
    if (strlen($requestBody) > 16384) {
        throw new InvalidArgumentException('Request body is too large.');
    }
    $payload = json_decode($requestBody, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload)
        || !is_string($payload['vps_id'] ?? null)
        || !is_string($payload['domains'] ?? $payload['domain'] ?? null)) {
        throw new InvalidArgumentException('Select a VPS and enter at least one website domain.');
    }

    $domains = OriginCertificateDomainList::parse($payload['domains'] ?? $payload['domain']);
    $apiToken = $payload['cloudflare_api_token'] ?? '';
    $saveTokenValue = $payload['save_cloudflare_token'] ?? '';
    $forceHttpsValue = $payload['force_https'] ?? '';
    $wordpressRewriteValue = $payload['wordpress_rewrite'] ?? '';
    if (!is_string($apiToken)
        || !in_array($saveTokenValue, ['', '1'], true)
        || !in_array($forceHttpsValue, ['', '1'], true)
        || !in_array($wordpressRewriteValue, ['', '1'], true)) {
        throw new InvalidArgumentException('Origin Certificate options are invalid.');
    }
    $forceHttps = $forceHttpsValue === '1';
    $configureWordPressRewrite = $wordpressRewriteValue === '1';

    $tokenStore = new CloudflareTokenStore(miniWpEnv('MINI_WP_CLOUDFLARE_TOKEN_FILE'));
    $apiToken = trim($apiToken);
    if ($apiToken === '') {
        $apiToken = $tokenStore->getToken() ?? '';
    }
    $profileRepository = new VpsProfileRepository();
    $profile = $profileRepository->getProfile($payload['vps_id']);
    $cloudflare = new CloudflareSslClient($apiToken);
    $certificateInstaller = new RemoteOriginCertificateInstaller();
    $results = [];
    $successCount = 0;
    foreach ($domains as $domain) {
        $certificateData = null;
        try {
            $certificateData = $cloudflare->createOriginCertificate([
                $domain,
                'www.' . $domain,
                '*.' . $domain,
            ]);
            $certificate = $certificateData['certificate'];
            $privateKey = $certificateData['private_key'];
            $installedFiles = $certificateInstaller->install(
                $profile,
                $domain,
                $certificate,
                $privateKey,
                $forceHttps,
                $configureWordPressRewrite
            );
            $warnings = array_values(array_filter([
                $installedFiles['metadata_warning'] ?? null,
                $installedFiles['cleanup_warning'] ?? null,
            ], static function ($warning): bool {
                return is_string($warning) && trim($warning) !== '';
            }));
            $results[] = [
                'domain' => $domain,
                'success' => true,
                'hostnames' => [$domain, 'www.' . $domain, '*.' . $domain],
                'expires_on' => is_string($certificateData['expires_on'] ?? null)
                    ? $certificateData['expires_on']
                    : null,
                'files' => $installedFiles,
                'warning' => $warnings === [] ? null : implode(' ', $warnings),
            ];
            $successCount++;
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
            if (is_array($certificateData) && is_string($certificateData['id'] ?? null)) {
                try {
                    $cloudflare->revokeOriginCertificate($certificateData['id']);
                    $error = 'Installation failed; the new Cloudflare certificate was revoked: ' . $error;
                } catch (Throwable $revokeException) {
                    $error = 'Installation failed: ' . $error
                        . ' Automatic certificate revocation also failed: ' . $revokeException->getMessage();
                }
            }
            $results[] = [
                'domain' => $domain,
                'success' => false,
                'error' => $error,
            ];
        } finally {
            if (is_array($certificateData)) {
                unset($certificateData['private_key']);
            }
            unset($certificate, $privateKey, $certificateData);
        }
    }

    $tokenSaveError = null;
    if ($saveTokenValue === '1' && $successCount > 0) {
        try {
            $tokenStore->saveToken($apiToken);
        } catch (Throwable $exception) {
            $tokenSaveError = $exception->getMessage();
        }
    }

    $allSucceeded = $successCount === count($domains) && $tokenSaveError === null;
    if ($allSucceeded) {
        $message = 'Đã cài thành công ' . $successCount . '/' . count($domains) . ' website.';
    } elseif ($successCount === 0) {
        $message = 'Không thể cài Origin Certificate cho website nào.';
    } else {
        $message = 'Đã cài thành công ' . $successCount . '/' . count($domains)
            . ' website; vui lòng kiểm tra các website lỗi bên dưới.';
    }
    if ($forceHttps && $successCount > 0) {
        $message .= ' Force HTTPS đã được bật cho ' . $successCount . ' website cài thành công.';
    }
    if ($configureWordPressRewrite && $successCount > 0) {
        $message .= ' Rewrite WordPress đã được cập nhật.';
    }
    if ($tokenSaveError !== null) {
        $message .= ' Không lưu được Cloudflare API Token: ' . $tokenSaveError;
    }
    http_response_code($allSucceeded ? 200 : ($successCount > 0 ? 207 : 502));
    echo json_encode([
        'success' => $allSucceeded,
        'success_count' => $successCount,
        'total_count' => count($domains),
        'results' => $results,
        'token_save_error' => $tokenSaveError,
        'force_https' => $forceHttps && $successCount > 0,
        'wordpress_rewrite' => $configureWordPressRewrite,
        'message' => $message,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (JsonException $exception) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Request body must be valid JSON.']);
} catch (Throwable $exception) {
    http_response_code(502);
    error_log('Origin SSL installation failed: ' . $exception->getMessage());
    echo json_encode(['success' => false, 'error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
}
