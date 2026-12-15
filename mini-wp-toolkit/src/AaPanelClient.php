<?php
declare(strict_types=1);

final class AaPanelClient
{
    private string $baseUrl;
    private string $apiKey;
    private string $apiSecret;
    private int $timeout;
    private ?string $caBundlePath;
    private bool $verifyTls;

    public function __construct(
        string $baseUrl,
        string $apiKey,
        ?string $apiSecret = null,
        int $timeout = 30,
        ?string $caBundlePath = null,
        bool $verifyTls = true
    ) {
        $baseUrl = rtrim(trim($baseUrl), '/');
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL) || !in_array((string) parse_url($baseUrl, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new InvalidArgumentException('AAPANEL_API_URL must be a valid HTTP or HTTPS URL.');
        }
        if ($apiKey === '') {
            throw new InvalidArgumentException('AAPANEL_API_KEY is required.');
        }

        $this->baseUrl = $baseUrl;
        $this->apiKey = $apiKey;
        $this->apiSecret = $apiSecret ?? $apiKey;
        $this->timeout = max(5, $timeout);
        $this->caBundlePath = $caBundlePath !== null && trim($caBundlePath) !== ''
            ? trim($caBundlePath)
            : null;
        $this->verifyTls = $verifyTls;
    }

    public function createWebsite(string $domain, string $path, string $phpVersion): array
    {
        $response = $this->request('/site?action=AddSite', [
            'webname' => json_encode([
                'domain' => $domain,
                'domainlist' => [],
                'count' => 0,
            ], JSON_THROW_ON_ERROR),
            'path' => $path,
            'type_id' => '0',
            'version' => $phpVersion,
            'port' => '80',
            'ps' => 'WordPress - ' . $domain,
            'type' => 'PHP',
        ]);

        if (!$this->isSuccessful($response, ['siteStatus'])
            && !$this->hasPositiveNumericField($response, 'siteId')) {
            throw new RuntimeException($this->responseMessage(
                $response,
                'aaPanel did not create the website.',
                [$this->apiKey, $this->apiSecret]
            ));
        }

        return $response;
    }

    public function findExactWebsite(string $domain): ?array
    {
        $sites = $this->findRows('sites', $domain);
        $matchingSites = array_values(array_filter($sites, static function (array $row) use ($domain): bool {
            return isset($row['name']) && strcasecmp((string) $row['name'], $domain) === 0;
        }));
        if (count($matchingSites) > 1) {
            throw new RuntimeException('Multiple aaPanel website records match this domain; refusing an ambiguous migration.');
        }
        return $matchingSites === [] ? null : $matchingSites[0];
    }

    public function removeExistingResources(string $domain, string $databaseName): array
    {
        $sites = $this->findRows('sites', $domain);
        $matchingSites = array_values(array_filter($sites, static function (array $row) use ($domain): bool {
            return isset($row['name']) && strcasecmp((string) $row['name'], $domain) === 0;
        }));
        if (count($matchingSites) > 1) {
            throw new RuntimeException('Multiple aaPanel website records match this domain; refusing to delete an ambiguous resource.');
        }
        if ($matchingSites === []) {
            return [];
        }

        $databases = $this->findRows('databases', $databaseName);
        $matchingDatabases = array_values(array_filter($databases, static function (array $row) use ($databaseName): bool {
            return isset($row['name']) && strcasecmp((string) $row['name'], $databaseName) === 0;
        }));
        if (count($matchingDatabases) > 1) {
            throw new RuntimeException('Multiple aaPanel database records match the generated database name; refusing to delete an ambiguous resource.');
        }

        $databaseId = $matchingDatabases === [] ? null : $this->rowId($matchingDatabases[0], 'database');
        $siteId = $this->rowId($matchingSites[0], 'website');
        $removed = [];
        if ($databaseId !== null) {
            $this->deleteDatabase($databaseId, $databaseName);
            $removed[] = 'database ' . $databaseName;
        }
        if ($siteId !== null) {
            $this->deleteWebsite($siteId, $domain);
            $removed[] = 'website ' . $domain . ' and its document root';
        }

        return $removed;
    }

    public function createDatabase(string $name, string $username, string $password, string $domain): array
    {
        $response = $this->request('/database?action=AddDatabase', [
            'name' => $name,
            'username' => $username,
            'password' => $password,
            'coding' => 'utf8mb4',
            'dataAccess' => '127.0.0.1',
            'ps' => $domain,
        ]);

        if (!$this->isSuccessful($response)) {
            throw new RuntimeException($this->responseMessage(
                $response,
                'aaPanel did not create the database.',
                [$password, $this->apiKey, $this->apiSecret]
            ));
        }

        return $response;
    }

    private function findRows(string $table, string $search): array
    {
        if ($table === 'sites') {
            $response = $this->request('/site?action=get_site_list', [
                'search' => $search,
            ]);
            if (isset($response['status']) && !in_array($response['status'], [0, 1, true], true)) {
                throw new RuntimeException($this->responseMessage(
                    $response,
                    'aaPanel could not list websites.',
                    [$this->apiKey, $this->apiSecret]
                ));
            }

            return $this->extractRows($response, 'sites');
        }

        $rows = [];
        for ($page = 1; $page <= 100; $page++) {
            $response = $this->request('/data?action=getData', [
                'table' => $table,
                'search' => $search,
                'limit' => '100',
                'p' => (string) $page,
                'order' => '',
                'type' => '-1',
            ], true);
            if (isset($response['status']) && !in_array($response['status'], [0, 1, true], true)) {
                throw new RuntimeException($this->responseMessage(
                    $response,
                    'aaPanel could not list ' . $table . ' records.',
                    [$this->apiKey, $this->apiSecret]
                ));
            }

            $pageRows = $this->extractRows($response, $table);
            foreach ($pageRows as $row) {
                if (!is_array($row)) {
                    throw new RuntimeException('aaPanel returned an invalid ' . $table . ' record.');
                }
                $rows[] = $row;
            }
            if (count($pageRows) < 100) {
                return $rows;
            }
        }

        throw new RuntimeException('aaPanel returned too many ' . $table . ' matches; refusing to continue with incomplete results.');
    }

    private function extractRows(array $response, string $table): array
    {
        $emptyListFound = false;
        $roots = [
            $response['message'] ?? null,
            $response['data'] ?? null,
            $response['result'] ?? null,
        ];
        foreach ($roots as $root) {
            $rows = $this->findRowList($root, $emptyListFound);
            if ($rows !== null) {
                return $rows;
            }
        }

        if ($emptyListFound) {
            return [];
        }

        throw new RuntimeException(
            'aaPanel returned an unexpected ' . $table . ' list (response keys: '
            . implode(', ', array_map('strval', array_keys($response)))
            . '; response shape: ' . $this->summarizeResponseShape($response)
            . '; aaPanel result: ' . $this->extractSafeResultText($response) . ').'
        );
    }

    private function findRowList($value, bool &$emptyListFound, int $depth = 0): ?array
    {
        if ($depth > 6) {
            return null;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
                return null;
            }
            try {
                $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                return null;
            }
            return $this->findRowList($decoded, $emptyListFound, $depth + 1);
        }
        if (!is_array($value)) {
            return null;
        }
        if ($value === []) {
            $emptyListFound = true;
            return null;
        }

        $isRowList = true;
        foreach ($value as $row) {
            if (!is_array($row) || !array_key_exists('id', $row) || !array_key_exists('name', $row)) {
                $isRowList = false;
                break;
            }
        }
        if ($isRowList) {
            return array_values($value);
        }

        foreach ($value as $key => $child) {
            if (is_array($child) && $child === []) {
                if (in_array((string) $key, ['data', 'message', 'result', 'rows', 'items', 'list'], true)) {
                    $emptyListFound = true;
                }
                continue;
            }
            $rows = $this->findRowList($child, $emptyListFound, $depth + 1);
            if ($rows !== null) {
                return $rows;
            }
        }

        return null;
    }

    private function summarizeResponseShape($value, string $path = '$', int $depth = 0, array &$parts = []): string
    {
        if (count($parts) >= 12 || $depth > 4) {
            return implode('; ', $parts);
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && strlen($trimmed) <= 4096
                && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
                try {
                    $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        $this->summarizeResponseShape($decoded, $path . '(json)', $depth + 1, $parts);
                        return implode('; ', $parts);
                    }
                } catch (JsonException $exception) {
                    $parts[] = $path . ':string-invalid-json';
                    return implode('; ', $parts);
                }
            }
            $parts[] = $path . ':string';
            return implode('; ', $parts);
        }
        if (!is_array($value)) {
            $parts[] = $path . ':' . gettype($value);
            return implode('; ', $parts);
        }
        if ($value === []) {
            $parts[] = $path . ':empty-array';
            return implode('; ', $parts);
        }

        $keys = array_map('strval', array_slice(array_keys($value), 0, 8));
        $parts[] = $path . ':array[' . implode(',', $keys) . ']';
        foreach ($value as $key => $child) {
            if (is_array($child) || is_string($child)) {
                $this->summarizeResponseShape($child, $path . '.' . (string) $key, $depth + 1, $parts);
            }
            if (count($parts) >= 12) {
                break;
            }
        }

        return implode('; ', $parts);
    }

    private function extractSafeResultText(array $response): string
    {
        $result = $response['message']['result'] ?? null;
        if (!is_string($result) || trim($result) === '') {
            return '[not provided]';
        }

        $result = trim($result);
        try {
            $decoded = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $result = json_encode(
                    $this->sanitizeResponse($decoded),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                ) ?: '[unavailable]';
            }
        } catch (JsonException $exception) {
            $result = preg_replace(
                '/((?:password|token|secret|api.?key)\s*[=:]\s*)[^\s,;]+/i',
                '$1[REDACTED]',
                $result
            ) ?? $result;
        }

        return substr($this->redactResponseSecrets($result, [$this->apiKey, $this->apiSecret]), 0, 300);
    }

    private function deleteDatabase(int $id, string $name): void
    {
        $response = $this->request('/database?action=DeleteDatabase', [
            'id' => (string) $id,
            'name' => $name,
        ]);
        $this->requireSuccessfulDeletion($response, 'database');
    }

    private function deleteWebsite(int $id, string $domain): void
    {
        $response = $this->request('/site?action=DeleteSite', [
            'id' => (string) $id,
            'webname' => $domain,
            'path' => '1',
            'database' => '0',
            'ftp' => '0',
        ]);
        $this->requireSuccessfulDeletion($response, 'website');
    }

    private function requireSuccessfulDeletion(array $response, string $resource): void
    {
        if ($this->isSuccessful($response) || (($response['status'] ?? null) === 0)) {
            return;
        }

        throw new RuntimeException($this->responseMessage(
            $response,
            'aaPanel did not delete the existing ' . $resource . '.',
            [$this->apiKey, $this->apiSecret]
        ));
    }

    private function rowId(array $row, string $resource): int
    {
        if (!isset($row['id']) || !is_numeric($row['id']) || (int) $row['id'] < 1) {
            throw new RuntimeException('aaPanel returned an invalid ID for the matching ' . $resource . '; refusing to delete it.');
        }

        return (int) $row['id'];
    }

    public static function buildRequestUrl(string $baseUrl, string $endpoint): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL)
            || !in_array((string) parse_url($baseUrl, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new InvalidArgumentException('AAPANEL_API_URL must be a valid HTTP or HTTPS URL.');
        }
        if ($endpoint === '' || $endpoint[0] !== '/' || strpos($endpoint, "\0") !== false) {
            throw new InvalidArgumentException('The aaPanel API endpoint is invalid.');
        }

        $path = (string) parse_url($baseUrl, PHP_URL_PATH);
        if (strtolower(basename(rtrim($path, '/'))) !== 'v2') {
            $baseUrl .= '/v2';
        }

        return $baseUrl . $endpoint;
    }

    private function request(string $endpoint, array $data, bool $legacyRoute = false): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The PHP cURL extension is required.');
        }

        $timestamp = time();
        $data['request_time'] = $timestamp;
        $data['request_token'] = md5((string) $timestamp . md5($this->apiSecret));

        $requestUrl = $legacyRoute
            ? self::buildLegacyRequestUrl($this->baseUrl, $endpoint)
            : self::buildRequestUrl($this->baseUrl, $endpoint);
        $handle = curl_init($requestUrl);
        if ($handle === false) {
            throw new RuntimeException('Could not initialize the aaPanel API request.');
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => $this->verifyTls,
            CURLOPT_SSL_VERIFYHOST => $this->verifyTls ? 2 : 0,
            CURLOPT_HTTPHEADER => [
                'x-http-token: ' . $this->apiKey,
                'Content-Type: application/x-www-form-urlencoded',
            ],
        ]);
        $caBundlePath = $this->verifyTls ? $this->resolveCaBundlePath() : null;
        if ($caBundlePath !== null) {
            curl_setopt($handle, CURLOPT_CAINFO, $caBundlePath);
        }

        $body = curl_exec($handle);
        $curlError = curl_error($handle);
        $curlErrorNumber = curl_errno($handle);
        $httpStatus = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if ($body === false) {
            if ($curlErrorNumber === 60) {
                throw new RuntimeException(
                    'aaPanel API TLS certificate verification failed. Configure a trusted CA bundle or, only if you accept the risk, set aapanel_verify_tls to false for the selected VPS profile.'
                );
            }
            throw new RuntimeException('aaPanel API connection failed: ' . $curlError);
        }
        if ($httpStatus < 200 || $httpStatus >= 300) {
            throw new RuntimeException('aaPanel API returned HTTP ' . $httpStatus . ' for ' . $requestUrl . '.');
        }

        try {
            $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('aaPanel API returned invalid JSON.', 0, $exception);
        }
        if (!is_array($response)) {
            throw new RuntimeException('aaPanel API returned an unexpected response.');
        }

        return $response;
    }

    public static function buildLegacyRequestUrl(string $baseUrl, string $endpoint): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL)
            || !in_array((string) parse_url($baseUrl, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new InvalidArgumentException('AAPANEL_API_URL must be a valid HTTP or HTTPS URL.');
        }
        if ($endpoint === '' || $endpoint[0] !== '/' || strpos($endpoint, "\0") !== false) {
            throw new InvalidArgumentException('The aaPanel API endpoint is invalid.');
        }

        $path = (string) parse_url($baseUrl, PHP_URL_PATH);
        if (strtolower(basename(rtrim($path, '/'))) === 'v2') {
            $baseUrl = substr($baseUrl, 0, -3);
        }

        return rtrim($baseUrl, '/') . $endpoint;
    }

    private function resolveCaBundlePath(): ?string
    {
        $configuredPath = $this->caBundlePath ?? getenv('MINI_WP_CA_BUNDLE');
        if ($configuredPath === false || trim($configuredPath) === '') {
            $configuredPath = (string) ini_get('curl.cainfo');
        }
        if (trim($configuredPath) === '') {
            $configuredPath = (string) ini_get('openssl.cafile');
        }
        $configuredPath = trim($configuredPath);

        if ($configuredPath === '') {
            return null;
        }
        if (!is_file($configuredPath) || !is_readable($configuredPath)) {
            throw new RuntimeException(
                'The configured aaPanel TLS CA bundle is missing or unreadable. Check aapanel_ca_bundle, MINI_WP_CA_BUNDLE, curl.cainfo or openssl.cafile.'
            );
        }

        return $configuredPath;
    }

    private function isSuccessful(array $response, array $trueFields = []): bool
    {
        if (isset($response['status']) && in_array($response['status'], [true, 1], true)) {
            return true;
        }

        foreach ($trueFields as $field) {
            if ($this->hasSuccessfulField($response, $field)) {
                return true;
            }
        }

        return isset($response['id']) && is_numeric($response['id']) && (int) $response['id'] > 0;
    }

    private function hasSuccessfulField(array $response, string $field, int $depth = 0): bool
    {
        if ($depth > 6) {
            return false;
        }

        foreach ($response as $key => $value) {
            if ($key === $field && in_array($value, [true, 1, '1', 'true'], true)) {
                return true;
            }
            if (is_array($value) && $this->hasSuccessfulField($value, $field, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    private function hasPositiveNumericField(array $response, string $field, int $depth = 0): bool
    {
        if ($depth > 6) {
            return false;
        }

        foreach ($response as $key => $value) {
            if ($key === $field && is_numeric($value) && (int) $value > 0) {
                return true;
            }
            if (is_array($value) && $this->hasPositiveNumericField($value, $field, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    private function responseMessage(array $response, string $fallback, array $secrets = []): string
    {
        foreach (['msg', 'message', 'error'] as $field) {
            $message = $response[$field] ?? null;
            if (is_string($message) && trim($message) !== '') {
                return substr($this->redactResponseSecrets(trim($message), $secrets), 0, 500);
            }
        }

        $safeResponse = $this->sanitizeResponse($response);
        $encodedResponse = json_encode(
            $safeResponse,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if (!is_string($encodedResponse)) {
            return $fallback;
        }

        return $fallback . ' aaPanel response: '
            . substr($this->redactResponseSecrets($encodedResponse, $secrets), 0, 500);
    }

    private function redactResponseSecrets(string $value, array $secrets): string
    {
        $secrets = array_values(array_filter($secrets, static function ($secret): bool {
            return is_string($secret) && $secret !== '';
        }));

        return $secrets === [] ? $value : str_replace($secrets, '[REDACTED]', $value);
    }

    private function sanitizeResponse(array $response): array
    {
        $safeResponse = [];
        foreach ($response as $key => $value) {
            $keyName = (string) $key;
            if (preg_match('/password|token|secret|api.?key|credential/i', $keyName)) {
                continue;
            }
            if (is_array($value)) {
                $safeResponse[$keyName] = $this->sanitizeResponse($value);
            } elseif (is_string($value)) {
                $safeResponse[$keyName] = substr($value, 0, 300);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $safeResponse[$keyName] = $value;
            }
        }

        return $safeResponse;
    }
}
