<?php

declare(strict_types=1);

require_once __DIR__ . '/CpuMonitor.php';
require_once __DIR__ . '/SiteDecommissioner.php';

/**
 * Nhận link người dùng nhập và gửi cho Google lập chỉ mục qua Search Console (trang gsc_index.php, xem sendLinks()).
 * Chỉ làm với những link người dùng nhập, không có thao tác nào chạy trên toàn bộ tài khoản.
 *
 * Không dùng Indexing API: Google chỉ cho phép API đó với trang JobPosting và livestream (BroadcastEvent).
 * Với website thường, cách chính thức là gửi sitemap; "Yêu cầu lập chỉ mục" từng URL chỉ bấm được trong giao diện GSC.
 *
 * Mọi lệnh gọi mạng đi qua hai callable truyền vào constructor để test không cần mạng:
 *   $http(method, url, headers, body) và $fetch(url), đều trả về ['code' => int, 'body' => string, 'url' => string, 'error' => string].
 */
final class GscIndexer
{
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const WEBMASTERS_URL = 'https://www.googleapis.com/webmasters/v3/sites';
    public const INSPECT_URL = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';
    public const VERIFY_URL = 'https://www.googleapis.com/siteVerification/v1';
    public const SCOPE = 'https://www.googleapis.com/auth/webmasters';
    public const VERIFY_SCOPE = 'https://www.googleapis.com/auth/siteverification.verify_only';
    /** Redirect URI dùng khi trang mở ở địa chỉ Google không chấp nhận (xem isRedirectHostAllowed()). */
    public const LOCAL_REDIRECT_URI = 'http://cf-tool.dev1/gsc_index.php';
    public const MAX_TARGETS = 2000;
    public const MAX_SITEMAPS = 10;
    /** Số link tối đa trong một lần gọi sendLinks(), để mỗi request không chạy quá lâu. */
    public const BATCH = 10;
    private const MANUAL_HINT = "\nHãy bấm Mở trong GSC rồi bấm Yêu cầu lập chỉ mục.";
    private const FETCH_LIMIT = 5 * 1024 * 1024;
    /** Thử lần lượt khi robots.txt không khai báo sitemap: Rank Math/Yoast, WordPress mặc định, tên thông dụng. */
    public const SITEMAP_NAMES = ['sitemap_index.xml', 'wp-sitemap.xml', 'sitemap.xml'];
    /** Mã lỗi của exception khiến việc chạy tiếp các site còn lại là vô ích. */
    public const ERR_AUTH = 401;
    public const ERR_SETUP = 412;

    /** @var array{client_id:string,client_secret:string} */
    private $client;
    /** @var string */
    private $dir;
    /** @var callable */
    private $http;
    /** @var callable */
    private $fetch;

    public function __construct(array $client, string $dir, ?callable $http = null, ?callable $fetch = null)
    {
        $this->client = $client;
        $this->dir = $dir;
        $this->http = $http ?? [self::class, 'curlHttp'];
        $this->fetch = $fetch ?? [self::class, 'curlFetch'];
    }

    // ---- Cấu hình và đăng nhập Google ----

    /** @return array{client_id:string,client_secret:string} */
    public static function loadClient(string $file): array
    {
        $json = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $client = is_array($json) ? ($json['web'] ?? null) : null;
        if (!is_array($client) || empty($client['client_id']) || empty($client['client_secret'])) {
            throw new RuntimeException('Thiếu credentials.json hợp lệ (OAuth Client ID loại "Web application" của Google Cloud).', self::ERR_SETUP);
        }

        return ['client_id' => (string) $client['client_id'], 'client_secret' => (string) $client['client_secret']];
    }

    /** Google chỉ nhận redirect URI là localhost, hoặc https với tên miền có đuôi công khai. */
    public static function isRedirectHostAllowed(string $httpHost, bool $isHttps): bool
    {
        $host = strtolower((string) preg_replace('/:\d+$/', '', $httpHost));
        if (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            return true;
        }

        return $isHttps && preg_match('/\.(?!(?:test|local|localhost|internal|lan|home|example|invalid)$)(?:[a-z]{2,}|xn--[a-z0-9-]+)$/', $host) === 1;
    }

    public function authUrl(string $redirectUri, string $state): string
    {
        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => $this->client['client_id'],
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => self::SCOPE . ' ' . self::VERIFY_SCOPE,
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(string $code, string $redirectUri): void
    {
        $token = $this->tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri]);
        if (!in_array(self::SCOPE, explode(' ', (string) ($token['scope'] ?? '')), true)) {
            throw new RuntimeException('Bạn chưa cấp quyền Search Console. Hãy kết nối lại và tích đủ ô quyền.', self::ERR_AUTH);
        }
        if (empty($token['refresh_token'])) {
            throw new RuntimeException('Google không trả về refresh token. Hãy kết nối lại.', self::ERR_AUTH);
        }
        $this->saveToken((string) $token['refresh_token'], $token);
        $this->forgetSites();
    }

    public function isConnected(): bool
    {
        return !empty($this->readJson('token.json')['refresh_token']);
    }

    /** Chỉ xoá token trên máy này. Không thu hồi ở Google vì sẽ làm mất luôn quyền Drive của xoa_backup_ggd.php (chung OAuth client). */
    public function disconnect(): void
    {
        $file = $this->dir . '/token.json';
        if (is_file($file) && !unlink($file)) {
            throw new RuntimeException('Không xoá được token Google.');
        }
        $this->forgetSites();
    }

    private function accessToken(bool $forceRefresh = false): string
    {
        $token = $this->readJson('token.json');
        if (empty($token['refresh_token'])) {
            throw new RuntimeException('Chưa kết nối tài khoản Google.', self::ERR_AUTH);
        }
        if (!$forceRefresh && !empty($token['access_token']) && (int) ($token['expires_at'] ?? 0) > time() + 60) {
            return (string) $token['access_token'];
        }
        $new = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => (string) $token['refresh_token']]);
        $this->saveToken((string) ($new['refresh_token'] ?? $token['refresh_token']), $new);

        return (string) $new['access_token'];
    }

    private function tokenRequest(array $params): array
    {
        $response = ($this->http)('POST', self::TOKEN_URL, ['Content-Type: application/x-www-form-urlencoded'], http_build_query($params + $this->client));
        $json = json_decode((string) $response['body'], true);
        if ((int) $response['code'] === 200 && is_array($json) && !empty($json['access_token'])) {
            return $json;
        }
        if ((int) $response['code'] === 0) {
            throw new RuntimeException('Không kết nối được tới Google: ' . $response['error']);
        }
        $error = is_array($json) ? (string) ($json['error'] ?? '') : '';
        if ($error === 'invalid_grant') {
            throw new RuntimeException('Quyền truy cập Google đã hết hạn hoặc bị thu hồi. Hãy bấm "Kết nối lại".', self::ERR_AUTH);
        }
        $detail = is_array($json) ? (string) ($json['error_description'] ?? $error) : '';
        throw new RuntimeException('Google từ chối đăng nhập (HTTP ' . $response['code'] . '): ' . $detail, self::ERR_AUTH);
    }

    private function saveToken(string $refreshToken, array $token): void
    {
        $this->writeJson('token.json', [
            'refresh_token' => $refreshToken,
            'access_token' => (string) $token['access_token'],
            'expires_at' => time() + (int) ($token['expires_in'] ?? 0),
        ]);
    }

    // ---- Search Console API ----

    /** @return list<array{siteUrl:string,permissionLevel:string}> */
    public function sites(int $maxAge = 600): array
    {
        $cache = $this->readJson('sites.json');
        if ((int) ($cache['time'] ?? 0) > time() - $maxAge && is_array($cache['sites'] ?? null)) {
            return $cache['sites'];
        }
        $sites = [];
        foreach ((array) ($this->api('GET', self::WEBMASTERS_URL)['siteEntry'] ?? []) as $entry) {
            $siteUrl = (string) ($entry['siteUrl'] ?? '');
            if (self::propertyScope($siteUrl) !== null) {
                $sites[] = ['siteUrl' => $siteUrl, 'permissionLevel' => (string) ($entry['permissionLevel'] ?? '')];
            }
        }
        $this->writeJson('sites.json', ['time' => time(), 'sites' => $sites]);

        return $sites;
    }

    /** Property chứa một trong các URL. Không thấy trong danh sách nhớ tạm thì hỏi lại Google, vì có thể vừa thêm tay trong GSC. */
    public function findProperty(array $urls): ?array
    {
        return self::matchProperty($urls, $this->sites()) ?? self::matchProperty($urls, $this->sites(30));
    }

    /** Nội dung bản ghi TXT Google yêu cầu để chứng minh sở hữu domain. */
    public function verificationTxt(string $domain): string
    {
        $token = (string) ($this->api('POST', self::VERIFY_URL . '/token', self::verificationSite($domain) + ['verificationMethod' => 'DNS_TXT'])['token'] ?? '');
        if (preg_match('/^[\x21\x23-\x7e]{10,255}$/', $token) !== 1) {
            throw new RuntimeException('Google trả về mã xác minh không hợp lệ.');
        }

        return $token;
    }

    /**
     * Nhờ Google kiểm tra bản ghi TXT, đạt thì thêm property sc-domain vào GSC.
     * @return string '' nếu xong, ngược lại là lý do Google chưa chấp nhận (thường do DNS chưa cập nhật, thử lại sau)
     */
    public function confirmOwnership(string $domain): string
    {
        try {
            $this->api('POST', self::VERIFY_URL . '/webResource?verificationMethod=DNS_TXT', self::verificationSite($domain));
        } catch (RuntimeException $exception) {
            if ($exception->getCode() === 400) {
                return $exception->getMessage();
            }
            throw $exception;
        }
        $this->api('PUT', self::WEBMASTERS_URL . '/' . rawurlencode('sc-domain:' . $domain));
        $this->forgetSites();

        return '';
    }

    /**
     * Gửi các link của MỘT domain cho Google: domain chưa có trong GSC thì xác minh trước, link nào đã index thì bỏ qua,
     * còn lại thì gửi sitemap và kiểm tra link có thật sự nằm trong sitemap không.
     * @param list<array{input:string,urls:list<string>}> $targets từ parseTargets()
     * @param callable():SiteCloneCloudflare $cloudflare @param bool $retry TXT đã tạo ở lượt trước, chỉ hỏi lại Google
     * @return array{status:string,note:string,rows:list<array<string,string>>} status: done | pending (chờ DNS) | manual (cần thêm TXT tay)
     */
    public function sendLinks(array $targets, callable $cloudflare, bool $retry = false): array
    {
        $domains = [];
        foreach ($targets as $target) {
            $domains[SiteDecommissioner::normalizeDomain($target['urls'][0])] = true;
        }
        if (count($domains) !== 1 || count($targets) > self::BATCH) {
            throw new RuntimeException('Mỗi lần chỉ gửi tối đa ' . self::BATCH . ' link của cùng một domain.');
        }
        $domain = (string) key($domains);

        $links = [];
        $added = null;
        foreach ($targets as $target) {
            $site = $this->findProperty($target['urls']);
            if ($site === null) {
                if ($added === null) {
                    $owner = $this->ensureOwnership($domain, $cloudflare, $retry);
                    if ($owner['status'] !== 'verified') {
                        return $owner + ['rows' => []];
                    }
                    $added = ['siteUrl' => 'sc-domain:' . $domain, 'permissionLevel' => 'siteOwner'];
                }
                $site = $added + ['url' => $target['urls'][0]];
            }
            $links[] = $site + ['input' => $target['input']];
        }

        $rows = [];
        $sent = [];
        foreach ($links as $link) {
            $rows[] = ['link' => $link['input']] + $this->sendLink($link, $sent);
        }

        return ['status' => 'done', 'note' => $added === null ? '' : 'Đã xác minh và thêm ' . $domain . ' vào GSC.', 'rows' => $rows];
    }

    /** @param array<string,array> $sent sitemap đã gửi trong lượt này, theo property và origin */
    private function sendLink(array $link, array &$sent): array
    {
        $isSitemap = self::isSitemapUrl($link['url']);
        $row = ['status' => 'sent', 'note' => '', 'lastCrawl' => '', 'gsc' => ''];
        $state = '';
        if (!$isSitemap) {
            try {
                $info = $this->inspect($link['siteUrl'], $link['url']);
                $row['lastCrawl'] = $info['lastCrawl'];
                $row['gsc'] = $info['link'];
                $state = implode('. ', array_filter([$info['coverage'], $info['problem']]));
                if (in_array($info['verdict'], ['PASS', 'PARTIAL'], true)) {
                    return ['status' => 'indexed', 'note' => $state] + $row;
                }
            } catch (RuntimeException $exception) {
                self::rethrowFatal($exception);
                $state = 'Không đọc được trạng thái: ' . $exception->getMessage();
            }
        }
        $state = $state === '' ? '' : "\nHiện tại: " . $state;
        if ($link['permissionLevel'] === 'siteRestrictedUser') {
            return ['status' => 'error', 'note' => 'Tài khoản chỉ có quyền Hạn chế với site này, không gửi được.' . $state] + $row;
        }

        $key = $link['siteUrl'] . '|' . ($isSitemap ? $link['url'] : (string) parse_url($link['url'], PHP_URL_HOST));
        if (!isset($sent[$key])) {
            $sent[$key] = $this->sendSitemaps($link['url'], $link['siteUrl'], !$isSitemap);
        }
        $result = $sent[$key];
        if ($result['sitemaps'] === []) {
            return ['status' => $result['failed'] ? 'error' : 'nositemap', 'note' => $result['note'] . self::MANUAL_HINT . $state] + $row;
        }
        if ($isSitemap) {
            return ['note' => 'Đã gửi sitemap này.'] + $row;
        }
        if (isset($result['urls'][self::linkKey($link['url'])])) {
            return ['note' => 'Đã gửi sitemap có chứa link này.' . $state] + $row;
        }
        if (!$result['complete']) {
            return ['status' => 'unsure', 'note' => 'Đã gửi sitemap, nhưng chưa đọc hết nên không chắc link có trong đó.' . $state] + $row;
        }

        return ['status' => 'notlisted', 'note' => 'Sitemap của site không có link này, nên Google chưa nhận được link.' . self::MANUAL_HINT . $state] + $row;
    }

    /** @return array{sitemaps:list<string>,note:string,failed:bool,urls:array<string,true>,complete:bool} */
    private function sendSitemaps(string $url, string $siteUrl, bool $readUrls): array
    {
        $found = $this->findSitemaps($url, $siteUrl);
        $sent = [];
        $note = $found['note'];
        foreach ($found['sitemaps'] as $sitemap) {
            try {
                $this->submitSitemap($siteUrl, $sitemap);
                $sent[] = $sitemap;
            } catch (RuntimeException $exception) {
                self::rethrowFatal($exception);
                $note = $exception->getMessage();
            }
        }

        return ['sitemaps' => $sent, 'note' => $note, 'failed' => $found['sitemaps'] !== []]
            + ($readUrls && $sent !== [] ? $this->sitemapUrls($sent, $siteUrl) : ['urls' => [], 'complete' => false]);
    }

    private static function rethrowFatal(RuntimeException $exception): void
    {
        if (in_array($exception->getCode(), [self::ERR_AUTH, self::ERR_SETUP], true)) {
            throw $exception;
        }
    }

    /** @return array{status:string,note:string} status: verified | pending | manual */
    private function ensureOwnership(string $domain, callable $cloudflare, bool $retry): array
    {
        $manual = '';
        if (!$retry) {
            $txt = $this->verificationTxt($domain);
            try {
                if ($cloudflare()->ensureTxt($domain, $txt)) {
                    // Không hỏi Google ngay: nếu Google tra DNS quá sớm, kết quả "không có" bị nhớ tạm nhiều phút.
                    return ['status' => 'pending', 'note' => 'Site chưa có trong GSC. Đã thêm TXT xác minh vào Cloudflare, chờ DNS cập nhật.'];
                }
            } catch (RuntimeException $exception) {
                // Có thể người dùng đã thêm TXT tay ở nơi quản lý DNS khác, nên vẫn hỏi Google bên dưới.
                $manual = $exception->getMessage() . "\nSite chưa có trong GSC. Hãy tự thêm bản ghi TXT cho " . $domain
                    . ' với nội dung: ' . $txt . "\nrồi bấm gửi lại.";
            }
        }
        $problem = $this->confirmOwnership($domain);
        if ($problem === '') {
            return ['status' => 'verified', 'note' => ''];
        }

        return $manual !== '' ? ['status' => 'manual', 'note' => $manual]
            : ['status' => 'pending', 'note' => 'Google chưa thấy bản ghi TXT xác minh. ' . $problem];
    }

    private static function verificationSite(string $domain): array
    {
        return ['site' => ['type' => 'INET_DOMAIN', 'identifier' => $domain]];
    }

    public function submitSitemap(string $siteUrl, string $sitemap): void
    {
        $this->api('PUT', self::sitemapEndpoint($siteUrl, $sitemap));
    }

    /** @return array<string,string> */
    public function inspect(string $siteUrl, string $url): array
    {
        $json = $this->api('POST', self::INSPECT_URL, ['inspectionUrl' => $url, 'siteUrl' => $siteUrl, 'languageCode' => 'vi']);
        $result = (array) ($json['inspectionResult'] ?? []);
        $index = (array) ($result['indexStatusResult'] ?? []);
        $link = (string) ($result['inspectionResultLink'] ?? '');

        return [
            'verdict' => (string) ($index['verdict'] ?? ''),
            'coverage' => (string) ($index['coverageState'] ?? ''),
            'lastCrawl' => (string) ($index['lastCrawlTime'] ?? ''),
            'problem' => self::indexProblem($index),
            'link' => strpos($link, 'https://search.google.com/') === 0 ? $link : '',
        ];
    }

    private static function sitemapEndpoint(string $siteUrl, string $sitemap): string
    {
        return self::WEBMASTERS_URL . '/' . rawurlencode($siteUrl) . '/sitemaps/' . rawurlencode($sitemap);
    }

    private function api(string $method, string $url, ?array $payload = null): array
    {
        $body = $payload === null ? '' : (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        $response = [];
        foreach ([false, true] as $forceRefresh) {
            $headers = ['Authorization: Bearer ' . $this->accessToken($forceRefresh)];
            if ($payload !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            $response = ($this->http)($method, $url, $headers, $body);
            if ((int) $response['code'] !== 401) {
                break;
            }
        }
        $code = (int) $response['code'];
        $json = json_decode((string) $response['body'], true);
        if ($code >= 200 && $code < 300) {
            return is_array($json) ? $json : [];
        }
        if ($code === 0) {
            throw new RuntimeException('Không kết nối được tới Google: ' . $response['error']);
        }
        $error = is_array($json) && is_array($json['error'] ?? null) ? $json['error'] : [];
        $detail = (string) ($error['message'] ?? 'không rõ lỗi');
        if ($code === 401) {
            throw new RuntimeException('Google không chấp nhận phiên đăng nhập. Hãy bấm "Kết nối lại".', self::ERR_AUTH);
        }
        $reasons = array_merge(array_column((array) ($error['errors'] ?? []), 'reason'), array_column((array) ($error['details'] ?? []), 'reason'));
        if (array_intersect(['accessNotConfigured', 'SERVICE_DISABLED'], $reasons) !== []) {
            throw new RuntimeException('Chưa bật API cần thiết trong Google Cloud project. Google báo: ' . $detail, self::ERR_SETUP);
        }
        if (array_intersect(['ACCESS_TOKEN_SCOPE_INSUFFICIENT', 'insufficientPermissions'], $reasons) !== []) {
            throw new RuntimeException('Kết nối Google hiện tại thiếu quyền cho việc này. Hãy bấm "Kết nối lại" và tích đủ các ô quyền.', self::ERR_AUTH);
        }
        if ($code === 429 || array_intersect(['quotaExceeded', 'rateLimitExceeded', 'userRateLimitExceeded'], $reasons) !== []) {
            throw new RuntimeException('Hết hạn mức của Google: ' . $detail);
        }
        throw new RuntimeException('Google báo lỗi (HTTP ' . $code . '): ' . $detail, $code);
    }

    // ---- Danh sách nhập và ghép với property trong GSC ----

    /**
     * Mỗi dòng là domain (example.com) hoặc URL đầy đủ. Domain trần chưa biết là https/www hay không nên giữ nhiều ứng viên.
     * @return array{targets: list<array{input:string,urls:list<string>}>, invalid: list<string>}
     */
    public static function parseTargets(string $text): array
    {
        $targets = [];
        $invalid = [];
        foreach (preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $input) {
            $urls = self::candidateUrls($input);
            if ($urls === []) {
                $invalid[$input] = $input;
            } elseif (!isset($targets[$urls[0]])) {
                $targets[$urls[0]] = ['input' => $input, 'urls' => $urls];
            }
        }

        return ['targets' => array_values($targets), 'invalid' => array_values($invalid)];
    }

    /** @return list<string> */
    private static function candidateUrls(string $input): array
    {
        if (strncmp($input, 'sc-domain:', 10) === 0) {
            $input = substr($input, 10);
        }
        $hasScheme = preg_match('#^[a-z][a-z0-9+.-]*://#i', $input) === 1;
        $url = self::normalizeUrl($hasScheme ? $input : 'https://' . $input);
        if ($url === '') {
            return [];
        }
        if ($hasScheme || parse_url($url, PHP_URL_PATH) !== '/' || strpos($url, '?') !== false) {
            return [$url];
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        $other = strpos($host, 'www.') === 0 ? substr($host, 4) : 'www.' . $host;

        return ['https://' . $host . '/', 'https://' . $other . '/', 'http://' . $host . '/', 'http://' . $other . '/'];
    }

    /** URL http(s) với host ASCII viết thường, không có #fragment; '' nếu không hợp lệ. */
    public static function normalizeUrl(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $rawHost = (string) ($parts['host'] ?? '');
        $domain = SiteDecommissioner::normalizeDomain($rawHost);
        if (!in_array($scheme, ['http', 'https'], true) || $domain === '' || filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            return '';
        }
        $port = isset($parts['port']) && $parts['port'] !== ($scheme === 'https' ? 443 : 80) ? ':' . $parts['port'] : '';
        $rest = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $rest = (string) preg_replace_callback('/[^\x21-\x7e]/', static function (array $m): string {
            return rawurlencode($m[0]);
        }, $rest);

        return $scheme . '://' . (stripos($rawHost, 'www.') === 0 ? 'www.' : '') . $domain . $port . $rest;
    }

    /** Phạm vi của property: ['domain', host] hoặc ['prefix', url]; null nếu không phải website. */
    private static function propertyScope(string $siteUrl): ?array
    {
        if (strncmp($siteUrl, 'sc-domain:', 10) === 0) {
            $url = self::normalizeUrl('https://' . substr($siteUrl, 10) . '/');

            return $url === '' ? null : ['domain', (string) parse_url($url, PHP_URL_HOST)];
        }
        $url = self::normalizeUrl($siteUrl);

        return $url === '' ? null : ['prefix', $url];
    }

    public static function isInside(string $url, string $siteUrl): bool
    {
        $url = self::normalizeUrl($url);
        $scope = self::propertyScope($siteUrl);
        if ($url === '' || $scope === null) {
            return false;
        }
        if ($scope[0] === 'prefix') {
            return strpos($url, $scope[1]) === 0;
        }

        return SiteDecommissioner::isWithinZone((string) parse_url($url, PHP_URL_HOST), $scope[1]);
    }

    /**
     * Chọn property chứa URL. Thử từng ứng viên theo thứ tự; trong một ứng viên thì ưu tiên property cụ thể nhất (dài nhất).
     * @param list<string> $urls @param list<array{siteUrl:string,permissionLevel:string}> $sites
     * @return array{siteUrl:string,permissionLevel:string,url:string}|null
     */
    public static function matchProperty(array $urls, array $sites): ?array
    {
        foreach ($urls as $url) {
            $best = null;
            foreach ($sites as $site) {
                if ($site['permissionLevel'] === 'siteUnverifiedUser' || !self::isInside($url, $site['siteUrl'])) {
                    continue;
                }
                if ($best === null || self::specificity($site['siteUrl']) > self::specificity($best['siteUrl'])) {
                    $best = $site;
                }
            }
            if ($best !== null) {
                return $best + ['url' => $url];
            }
        }

        return null;
    }

    private static function specificity(string $siteUrl): int
    {
        return strlen($siteUrl) + (strncmp($siteUrl, 'sc-domain:', 10) === 0 ? 0 : 10000);
    }

    // ---- Tìm sitemap ----

    /**
     * Tìm sitemap thật sự tải được và nằm trong property.
     * @return array{sitemaps: list<string>, note: string}
     */
    public function findSitemaps(string $url, string $siteUrl): array
    {
        if (self::isSitemapUrl($url)) {
            // Người dùng chỉ đích danh sitemap: gửi luôn, kể cả khi tường lửa chặn máy này tải thử.
            return ['sitemaps' => [$url], 'note' => 'Sitemap nhập tay, không tải thử'];
        }
        $scope = self::propertyScope($siteUrl);
        $origin = (string) preg_replace('#^(https?://[^/]+/).*$#', '$1', $url);
        $base = $scope !== null && $scope[0] === 'prefix' ? (string) preg_replace('#[^/]*$#', '', $scope[1]) : $origin;

        $robots = ($this->fetch)($origin . 'robots.txt');
        if ((int) $robots['code'] === 0) {
            return ['sitemaps' => [], 'note' => 'Không truy cập được website: ' . $robots['error']];
        }
        $listed = (int) $robots['code'] === 200 ? self::robotsSitemaps((string) $robots['body']) : [];
        $listed = array_slice(array_values(array_filter($listed, static function (string $candidate) use ($siteUrl): bool {
            return self::isInside($candidate, $siteUrl);
        })), 0, self::MAX_SITEMAPS);

        $found = [];
        $problem = '';
        foreach ($listed as $candidate) {
            $final = $this->checkSitemap($candidate, $siteUrl, $problem);
            if ($final !== '') {
                $found[$final] = $final;
            }
        }
        if ($found !== []) {
            return ['sitemaps' => array_values($found), 'note' => 'Lấy từ robots.txt'];
        }
        foreach (self::SITEMAP_NAMES as $name) {
            if (in_array($base . $name, $listed, true)) {
                continue;
            }
            $final = $this->checkSitemap($base . $name, $siteUrl, $problem);
            if ($final !== '') {
                return ['sitemaps' => [$final], 'note' => 'Tự tìm thấy'];
            }
        }

        return ['sitemaps' => [], 'note' => 'Không tìm thấy sitemap. ' . $problem];
    }

    private static function isSitemapUrl(string $url): bool
    {
        return preg_match('/\.xml(\.gz)?$/i', (string) parse_url($url, PHP_URL_PATH)) === 1;
    }

    /** Khoá so sánh link, bỏ qua khác biệt http/https, www và dấu / cuối. */
    private static function linkKey(string $url): string
    {
        return rtrim((string) preg_replace('#^https?://(www\.)?#', '', $url), '/');
    }

    /**
     * Đọc các link trong sitemap, kể cả sitemap con.
     * @return array{urls:array<string,true>,complete:bool} complete=false nếu chưa đọc được hết
     */
    public function sitemapUrls(array $sitemaps, string $siteUrl, int $maxFetch = 40, int $maxSeconds = 45): array
    {
        $deadline = time() + $maxSeconds;
        $queue = array_values($sitemaps);
        $seen = array_fill_keys($queue, true);
        $urls = [];
        $complete = true;
        for ($index = 0; $index < count($queue); $index++) {
            if ($index >= $maxFetch || time() >= $deadline) {
                $complete = false;
                break;
            }
            $response = ($this->fetch)($queue[$index]);
            $body = (string) $response['body'];
            if (strncmp($body, "\x1f\x8b", 2) === 0) {
                $body = (string) @gzdecode($body, 4 * self::FETCH_LIMIT);
            }
            if ((int) $response['code'] !== 200 || $body === '' || strlen((string) $response['body']) > self::FETCH_LIMIT) {
                $complete = false;
            }
            $isIndex = preg_match('/<(?:[a-z0-9]+:)?sitemapindex[\s>]/i', substr($body, 0, 20000)) === 1;
            preg_match_all('#<(?:[a-z0-9]+:)?loc>\s*(?:<!\[CDATA\[)?\s*([^<\]]+)#i', $body, $matches);
            foreach ($matches[1] as $loc) {
                $url = self::normalizeUrl(html_entity_decode(trim($loc), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                if ($url === '') {
                    continue;
                }
                if (!$isIndex) {
                    $urls[self::linkKey($url)] = true;
                } elseif (!isset($seen[$url]) && self::isInside($url, $siteUrl)) {
                    $seen[$url] = true;
                    $queue[] = $url;
                }
            }
        }

        return ['urls' => $urls, 'complete' => $complete];
    }

    /** @return list<string> */
    public static function robotsSitemaps(string $robots): array
    {
        preg_match_all('/^\s*sitemap\s*:\s*(\S+)/im', $robots, $matches);
        $urls = [];
        foreach ($matches[1] as $raw) {
            $url = self::normalizeUrl($raw);
            if ($url !== '') {
                $urls[$url] = $url;
            }
        }

        return array_values($urls);
    }

    /** Trả về URL cuối cùng nếu đúng là sitemap trong property, ngược lại '' và ghi lý do vào $problem (giữ lý do rõ nhất). */
    private function checkSitemap(string $url, string $siteUrl, string &$problem): string
    {
        $response = ($this->fetch)($url);
        $code = (int) $response['code'];
        $final = self::normalizeUrl((string) $response['url']);
        if ($code !== 0 && $final !== '' && !self::isInside($final, $siteUrl)) {
            $problem = 'Website đang chuyển hướng sang ' . preg_replace('#^(https?://[^/]+).*$#', '$1', $final) . ', nằm ngoài property này.';

            return '';
        }
        if ($code !== 200) {
            if ($code === 403 || $code === 429 || $code === 503) {
                $problem = 'Website chặn máy này (HTTP ' . $code . '), có thể do Cloudflare. Hãy nhập thẳng URL sitemap để gửi.';
            } elseif ($problem === '') {
                $problem = $code === 0 ? 'Lỗi kết nối: ' . $response['error'] : 'Đã thử các tên thông dụng, HTTP ' . $code . '.';
            }

            return '';
        }
        $body = (string) $response['body'];
        $isGzip = strncmp($body, "\x1f\x8b", 2) === 0;
        if (!$isGzip && preg_match('/<(?:[a-z0-9]+:)?(?:urlset|sitemapindex)[\s>]/i', substr($body, 0, 20000)) !== 1) {
            if ($problem === '') {
                $problem = 'Trang trả về không phải sitemap XML.';
            }

            return '';
        }

        return $final;
    }

    // ---- Diễn giải kết quả ----

    /** Lý do kỹ thuật khiến trang không vào chỉ mục, '' nếu không có. */
    public static function indexProblem(array $index): string
    {
        $problems = [];
        $indexing = [
            'BLOCKED_BY_META_TAG' => 'Trang có thẻ meta noindex',
            'BLOCKED_BY_HTTP_HEADER' => 'Trang có header X-Robots-Tag: noindex',
            'BLOCKED_BY_ROBOTS_TXT' => 'robots.txt chặn Google',
        ];
        $fetch = [
            'SOFT_404' => 'Google coi là soft 404', 'BLOCKED_ROBOTS_TXT' => 'robots.txt chặn Google', 'NOT_FOUND' => 'Trang trả về 404',
            'ACCESS_DENIED' => 'Trang đòi đăng nhập (401)', 'ACCESS_FORBIDDEN' => 'Trang chặn Googlebot (403)',
            'SERVER_ERROR' => 'Trang lỗi máy chủ (5xx)', 'REDIRECT_ERROR' => 'Lỗi chuyển hướng',
            'BLOCKED_4XX' => 'Trang trả về lỗi 4xx', 'INTERNAL_CRAWL_ERROR' => 'Google lỗi khi tải trang', 'INVALID_URL' => 'URL không hợp lệ',
        ];
        $problems[] = $indexing[$index['indexingState'] ?? ''] ?? '';
        $problems[] = $fetch[$index['pageFetchState'] ?? ''] ?? '';
        if (($index['robotsTxtState'] ?? '') === 'DISALLOWED') {
            $problems[] = 'robots.txt chặn Google';
        }
        $google = (string) ($index['googleCanonical'] ?? '');
        $user = (string) ($index['userCanonical'] ?? '');
        if ($google !== '' && $user !== '' && $google !== $user) {
            $problems[] = 'Google chọn canonical khác: ' . $google;
        }

        return implode('; ', array_unique(array_filter($problems)));
    }

    // ---- Lưu trữ ----

    public static function storageDir(): string
    {
        $custom = getenv('GSC_DATA_DIR');

        return is_string($custom) && $custom !== '' ? $custom : __DIR__ . '/data/gsc';
    }

    private function forgetSites(): void
    {
        if (is_file($this->dir . '/sites.json')) {
            unlink($this->dir . '/sites.json');
        }
    }

    private function readJson(string $name): array
    {
        $file = $this->dir . '/' . $name;
        $json = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($json) ? $json : [];
    }

    private function writeJson(string $name, array $data): void
    {
        CpuMonitor::ensureStorage($this->dir);
        $file = $this->dir . '/' . $name;
        $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temp, (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
            throw new RuntimeException('Không ghi được vào ' . $this->dir . '.');
        }
        @chmod($temp, 0600);
        if (!rename($temp, $file)) {
            @unlink($temp);
            throw new RuntimeException('Không ghi được ' . $name . '.');
        }
    }

    // ---- Mạng ----

    private static function curlBase(): array
    {
        $options = [
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if (is_file(__DIR__ . '/cacert.pem')) {
            $options[CURLOPT_CAINFO] = __DIR__ . '/cacert.pem';
        }

        return $options;
    }

    private static function curlHttp(string $method, string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        // PUT không có nội dung vẫn phải gửi Content-Length: 0, nếu không Google trả về 411.
        curl_setopt_array($ch, self::curlBase() + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
        ] + ($method === 'GET' ? [] : [CURLOPT_POSTFIELDS => $body]));
        $result = curl_exec($ch);

        return [
            'code' => is_string($result) ? (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) : 0,
            'body' => is_string($result) ? $result : '',
            'url' => $url,
            'error' => curl_error($ch),
        ];
    }

    private static function curlFetch(string $url): array
    {
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, self::curlBase() + [
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; SitemapCheck/1.0)',
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
                $body .= $chunk;

                return strlen($body) > self::FETCH_LIMIT ? 0 : strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch) !== false || curl_errno($ch) === CURLE_WRITE_ERROR && strlen($body) > self::FETCH_LIMIT;

        return [
            'code' => $ok ? (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) : 0,
            'body' => $body,
            'url' => (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
            'error' => $ok ? '' : curl_error($ch),
        ];
    }
}
