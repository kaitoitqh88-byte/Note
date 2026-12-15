<?php
declare(strict_types=1);

final class CloudflareSslClient
{
    private const API_BASE_URL = 'https://api.cloudflare.com/client/v4/';
    private const CURL_PEER_VERIFICATION_ERROR = 60;

    private string $credential;
    private int $timeout;

    public function __construct(
        string $apiToken,
        int $timeout = 30
    ) {
        $apiToken = trim($apiToken);
        if ($apiToken === '') {
            throw new InvalidArgumentException('Enter a Cloudflare API Token.');
        }

        $this->credential = $apiToken;
        $this->timeout = max(5, $timeout);
    }

    public function findZoneForDomain(string $domain): array
    {
        $this->validateDomain($domain);
        $labels = explode('.', strtolower(rtrim($domain, '.')));

        for ($offset = 0, $count = count($labels) - 1; $offset < $count; $offset++) {
            $candidate = implode('.', array_slice($labels, $offset));
            $response = $this->request(
                'GET',
                'zones?' . http_build_query(['name' => $candidate, 'per_page' => 50])
            );
            foreach (($response['result'] ?? []) as $zone) {
                if (is_array($zone) && strcasecmp((string) ($zone['name'] ?? ''), $candidate) === 0) {
                    return $zone;
                }
            }
        }

        throw new RuntimeException('No Cloudflare zone found for ' . $domain . '. Check that the API token can read zones.');
    }

    public function verifyToken(): void
    {
        $response = $this->request('GET', 'user/tokens/verify');
        $status = $response['result']['status'] ?? null;
        if ($status !== 'active') {
            throw new RuntimeException('Cloudflare API Token is not active.');
        }
    }

    public function createOrUpdateARecord(string $zoneId, string $domain, string $serverIp): array
    {
        $this->validateZoneId($zoneId);
        $this->validateDomain($domain);
        if (filter_var($serverIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException('An IPv4 address is required for a Cloudflare A record.');
        }

        $recordsResponse = $this->request(
            'GET',
            'zones/' . rawurlencode($zoneId) . '/dns_records?' . http_build_query([
                'name' => $domain,
                'per_page' => 100,
            ])
        );
        $records = $recordsResponse['result'] ?? [];
        $aRecords = [];

        foreach ($records as $record) {
            if (!is_array($record) || strcasecmp((string) ($record['name'] ?? ''), $domain) !== 0) {
                continue;
            }
            if (($record['type'] ?? '') === 'CNAME') {
                throw new RuntimeException('A CNAME record already exists for ' . $domain . '; replace it before creating an A record.');
            }
            if (($record['type'] ?? '') === 'A') {
                $aRecords[] = $record;
            }
        }

        $recordData = [
            'type' => 'A',
            'name' => $domain,
            'content' => $serverIp,
            'ttl' => 1,
            'proxied' => true,
        ];

        if ($aRecords === []) {
            return $this->request('POST', 'zones/' . rawurlencode($zoneId) . '/dns_records', $recordData);
        }

        $updated = [];
        foreach ($aRecords as $record) {
            $recordId = (string) ($record['id'] ?? '');
            if ($recordId === '') {
                throw new RuntimeException('Cloudflare returned an A record without an ID.');
            }
            $updated[] = $this->request(
                'PUT',
                'zones/' . rawurlencode($zoneId) . '/dns_records/' . rawurlencode($recordId),
                $recordData
            );
        }

        return $updated[0];
    }

    public function setSslMode(string $zoneId, string $mode): array
    {
        $this->validateZoneId($zoneId);
        if (!in_array($mode, ['full', 'strict'], true)) {
            throw new InvalidArgumentException('Cloudflare SSL mode must be full or strict.');
        }

        return $this->request(
            'PATCH',
            'zones/' . rawurlencode($zoneId) . '/settings/ssl',
            ['value' => $mode]
        );
    }

    public function createOriginCertificate(array $hostnames, int $validityDays = 5475): array
    {
        if ($hostnames === [] || count($hostnames) > 200) {
            throw new InvalidArgumentException('Origin Certificate requires between 1 and 200 hostnames.');
        }
        foreach ($hostnames as $hostname) {
            if (!is_string($hostname)) {
                throw new InvalidArgumentException('Origin Certificate hostnames must be strings.');
            }
            $this->validateOriginCertificateHostname($hostname);
        }
        if (!in_array($validityDays, [7, 30, 90, 365, 730, 1095, 5475], true)) {
            throw new InvalidArgumentException('Select a supported Origin Certificate validity period.');
        }
        if (!function_exists('openssl_pkey_new')
            || !function_exists('openssl_pkey_export')
            || !function_exists('openssl_csr_new')
            || !function_exists('openssl_csr_export')) {
            throw new RuntimeException('The PHP OpenSSL extension is required to create an Origin Certificate key.');
        }

        $configPath = tempnam(sys_get_temp_dir(), 'origin-ca-');
        if ($configPath === false) {
            throw new RuntimeException('Could not prepare the Origin Certificate request.');
        }
        try {
            $config = "[ req ]\n"
                . "default_bits = 2048\n"
                . "distinguished_name = req_dn\n"
                . "req_extensions = req_ext\n"
                . "prompt = no\n"
                . "[ req_dn ]\n"
                . "[ req_ext ]\n"
                . "subjectAltName = @alt_names\n"
                . "[ alt_names ]\n";
            foreach (array_values(array_unique($hostnames)) as $index => $hostname) {
                $dnsIndex = $index + 1;
                $config .= 'DNS.' . $dnsIndex . ' = ' . $hostname . "\n";
            }
            if (file_put_contents($configPath, $config, LOCK_EX) === false || !chmod($configPath, 0600)) {
                throw new RuntimeException('Could not prepare the Origin Certificate request.');
            }
            $key = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'private_key_bits' => 2048,
                'config' => $configPath,
            ]);
            if ($key === false || !openssl_pkey_export($key, $privateKey, null, ['config' => $configPath])) {
                throw new RuntimeException('Could not generate the private key for the Origin Certificate.');
            }
            $csr = openssl_csr_new(
                ['commonName' => $hostnames[0]],
                $key,
                ['config' => $configPath, 'req_extensions' => 'req_ext', 'digest_alg' => 'sha256']
            );
            if ($csr === false || !openssl_csr_export($csr, $csrPem)) {
                throw new RuntimeException('Could not generate the Certificate Signing Request.');
            }
        } finally {
            unlink($configPath);
        }

        $response = $this->request('POST', 'certificates', [
            'hostnames' => array_values(array_unique($hostnames)),
            'requested_validity' => $validityDays,
            'request_type' => 'origin-rsa',
            'csr' => $csrPem,
        ]);
        $result = $response['result'] ?? null;
        if (!is_array($result)
            || !is_string($result['certificate'] ?? null)
            || !is_string($result['id'] ?? null)
            || !preg_match('/^[a-f0-9-]{16,64}$/i', $result['id'])
            || trim($result['certificate']) === '') {
            throw new RuntimeException('Cloudflare did not return a valid Origin Certificate.');
        }

        $result['private_key'] = $privateKey;
        return $result;
    }

    public function revokeOriginCertificate(string $certificateId): void
    {
        if (!preg_match('/^[a-f0-9-]{16,64}$/i', $certificateId)) {
            throw new InvalidArgumentException('Cloudflare returned an invalid Origin Certificate ID.');
        }

        $this->request('DELETE', 'certificates/' . rawurlencode($certificateId));
    }

    private function request(string $method, string $path, ?array $payload = null): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The PHP cURL extension is required for Cloudflare API requests.');
        }

        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->credential,
        ];
        $caBundlePath = $this->resolveCaBundlePath();

        $handle = curl_init(self::API_BASE_URL . ltrim($path, '/'));
        if ($handle === false) {
            throw new RuntimeException('Could not initialize the Cloudflare API request.');
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($caBundlePath !== null) {
            curl_setopt($handle, CURLOPT_CAINFO, $caBundlePath);
        }
        if ($payload !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        }

        $body = curl_exec($handle);
        $curlError = curl_error($handle);
        $curlErrorNumber = curl_errno($handle);
        $httpStatus = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if ($body === false) {
            if ($curlErrorNumber === self::CURL_PEER_VERIFICATION_ERROR) {
                throw new RuntimeException(
                    'Cloudflare API TLS certificate verification failed. Configure MINI_WP_CA_BUNDLE with a readable CA bundle PEM file or set curl.cainfo in the active PHP configuration. TLS verification remains enabled.'
                );
            }
            throw new RuntimeException('Cloudflare API connection failed: ' . $curlError);
        }

        try {
            $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Cloudflare API returned invalid JSON.', 0, $exception);
        }
        if (!is_array($response)) {
            throw new RuntimeException('Cloudflare API returned an unexpected response.');
        }
        if ($httpStatus < 200 || $httpStatus >= 300 || empty($response['success'])) {
            $messages = [];
            foreach (($response['errors'] ?? []) as $error) {
                if (is_array($error) && isset($error['message'])) {
                    $messages[] = (string) $error['message'];
                }
            }
            throw new RuntimeException($messages !== []
                ? substr(implode('; ', $messages), 0, 500)
                : 'Cloudflare API request failed with HTTP ' . $httpStatus . '.');
        }

        return $response;
    }

    private function resolveCaBundlePath(): ?string
    {
        $configuredPath = getenv('MINI_WP_CA_BUNDLE');
        if ($configuredPath === false || trim($configuredPath) === '') {
            $configuredPath = (string) ini_get('curl.cainfo');
        }
        if (trim($configuredPath) === '') {
            $configuredPath = (string) ini_get('openssl.cafile');
        }
        $configuredPath = trim($configuredPath);

        if ($configuredPath !== '') {
            if (is_file($configuredPath) && is_readable($configuredPath)) {
                return $configuredPath;
            }
            throw new RuntimeException(
                'The configured TLS CA bundle is missing or unreadable. Check MINI_WP_CA_BUNDLE, curl.cainfo or openssl.cafile.'
            );
        }

        $phpDirectories = [dirname(PHP_BINARY), PHP_BINDIR];
        $extensionDirectory = (string) ini_get('extension_dir');
        if ($extensionDirectory !== '') {
            $phpDirectories[] = dirname($extensionDirectory);
        }
        $candidatePaths = [];
        foreach (array_unique($phpDirectories) as $phpDirectory) {
            $candidatePaths[] = rtrim($phpDirectory, '\\/') . DIRECTORY_SEPARATOR
                . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'cacert.pem';
        }
        $candidatePaths = array_merge($candidatePaths, [
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/ca-bundle.pem',
            '/usr/local/share/certs/ca-root-nss.crt',
        ]);
        foreach ($candidatePaths as $candidatePath) {
            if (is_file($candidatePath) && is_readable($candidatePath)) {
                return $candidatePath;
            }
        }

        return null;
    }

    private function validateZoneId(string $zoneId): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/i', $zoneId)) {
            throw new InvalidArgumentException('Cloudflare Zone ID must be a 32-character hexadecimal ID.');
        }
    }

    private function validateDomain(string $domain): void
    {
        if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/i', $domain)) {
            throw new InvalidArgumentException('Enter a valid domain name for Cloudflare.');
        }
    }

    private function validateOriginCertificateHostname(string $hostname): void
    {
        if (strpos($hostname, '*') !== false) {
            if (strpos($hostname, '*.') !== 0 || substr_count($hostname, '*') !== 1) {
                throw new InvalidArgumentException('Origin Certificate wildcard hostnames must use the *.<domain> format.');
            }
            $hostname = substr($hostname, 2);
        }
        if (filter_var($hostname, FILTER_VALIDATE_IP) !== false) {
            throw new InvalidArgumentException('Cloudflare Origin Certificates cannot include IP addresses.');
        }

        $this->validateDomain($hostname);
    }
}
