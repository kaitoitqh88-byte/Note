<?php

declare(strict_types=1);

/**
 * Phần Cloudflare của công cụ clone + 301: tìm zone, tạo DNS, cấp chứng chỉ Origin, đổi và hoàn tác luật 301.
 * Chỉ sửa luật có điều kiện đúng bằng tên miền đang xử lý; không đụng các luật khác trong zone.
 */
final class SiteCloneCloudflare
{
    public const PHASE = 'http_request_dynamic_redirect';

    /** @var callable(string,string,?array):array */
    private $transport;
    /** @var array<string,array<string,mixed>> */
    private array $zones = [];

    /** @param callable(string,string,?array):array $transport (method, path, body) => phần "result" */
    public function __construct(callable $transport)
    {
        $this->transport = $transport;
    }

    public static function httpTransport(string $token): callable
    {
        if ($token === '') {
            throw new RuntimeException('Chưa có token Cloudflare (token.txt).');
        }

        return static function (string $method, string $path, ?array $body = null) use ($token): array {
            $handle = curl_init('https://api.cloudflare.com/client/v4/' . $path);
            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 40,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
            ] + self::tlsOptions();
            if ($body !== null) {
                $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            curl_setopt_array($handle, $options);
            $raw = curl_exec($handle);
            $error = curl_error($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            curl_close($handle);
            if ($raw === false) {
                throw new RuntimeException('Không kết nối được Cloudflare: ' . $error);
            }
            $data = json_decode((string) $raw, true);
            if ($status >= 400 || !is_array($data) || empty($data['success']) && $status !== 204) {
                if ($status === 204) {
                    return [];
                }
                $messages = array_map(static function ($item): string { return (string) ($item['message'] ?? ''); }, (array) ($data['errors'] ?? []));
                throw new RuntimeException('Cloudflare báo lỗi: ' . (trim(implode('; ', $messages)) ?: 'HTTP ' . $status), $status);
            }

            return (array) ($data['result'] ?? []);
        };
    }

    /** Dùng kho chứng chỉ của php.ini nếu có, không thì của hệ điều hành; luôn kiểm tra TLS. */
    public static function tlsOptions(): array
    {
        foreach ([ini_get('curl.cainfo'), ini_get('openssl.cafile')] as $file) {
            if (is_string($file) && $file !== '' && is_file($file)) {
                return [CURLOPT_CAINFO => $file];
            }
        }

        return PHP_OS_FAMILY === 'Windows' ? [CURLOPT_SSL_OPTIONS => 16] : []; // 16 = CURLSSLOPT_NATIVE_CA
    }

    /** @return array{id:string,name:string,status:string,paused:bool,name_servers:array<int,string>} */
    public function zone(string $domain): array
    {
        if (isset($this->zones[$domain])) {
            return $this->zones[$domain];
        }
        $labels = explode('.', $domain);
        for ($index = 0; $index <= count($labels) - 2; $index++) {
            $name = implode('.', array_slice($labels, $index));
            $found = $this->call('GET', 'zones?name=' . rawurlencode($name));
            if (isset($found[0]['id'])) {
                return $this->zones[$domain] = ['id' => (string) $found[0]['id'], 'name' => $name, 'status' => (string) ($found[0]['status'] ?? ''),
                    'paused' => !empty($found[0]['paused']), 'name_servers' => array_map('strval', (array) ($found[0]['name_servers'] ?? []))];
            }
        }
        throw new RuntimeException('Không tìm thấy ' . $domain . ' trong tài khoản Cloudflare của token này.');
    }

    /**
     * Tên miền đã dùng được Cloudflare chưa; chưa thì nói rõ phải chỉnh gì.
     * @param null|callable(string):array<int,string> $lookup đọc nameserver đang dùng thật ngoài Internet
     * @return array{active:bool,message:string}
     */
    public function activation(string $domain, ?callable $lookup = null): array
    {
        try {
            $zone = $this->zone($domain);
        } catch (RuntimeException $exception) {
            if (strpos($exception->getMessage(), 'Không tìm thấy') !== 0) {
                throw $exception; // lỗi mạng hoặc token, không phải thiếu tên miền
            }
            return ['active' => false, 'message' => $exception->getMessage()
                . "\nCách chỉnh: thêm tên miền vào Cloudflare (Add a domain), rồi đổi nameserver ở nơi mua tên miền theo hướng dẫn của Cloudflare."];
        }
        $name = $zone['name'];
        if ($zone['paused']) {
            return ['active' => false, 'message' => $name . " đang bị tạm dừng (Paused) trên Cloudflare.\nCách chỉnh: mở " . $name . ' trên Cloudflare → Overview → Enable Cloudflare on Site.'];
        }
        if ($zone['status'] === 'active') {
            return ['active' => true, 'message' => $name . ' đã active trên Cloudflare'];
        }
        $lookup = $lookup ?? static function (string $name): array {
            return array_column(@dns_get_record($name, DNS_NS) ?: [], 'target');
        };
        $clean = static function (array $servers): array {
            $servers = array_map(static function ($server): string { return strtolower(rtrim((string) $server, '.')); }, $servers);
            sort($servers);
            return $servers;
        };
        $wanted = $clean($zone['name_servers']);
        $current = $clean($lookup($name));
        $message = $name . ' chưa active trên Cloudflare (trạng thái: ' . ($zone['status'] ?: 'không rõ') . ').';
        if ($wanted !== [] && $wanted === $current) {
            return ['active' => false, 'message' => $message . "\nNameserver đã đổi đúng. Hãy bấm Check nameservers now trên Cloudflare, chờ active rồi kiểm tra lại."];
        }

        return ['active' => false, 'message' => $message
            . "\nCách chỉnh: vào nơi mua tên miền, đổi nameserver thành:\n  " . ($wanted === [] ? '(xem trong Cloudflare → Overview)' : implode("\n  ", $wanted))
            . "\nNameserver hiện tại: " . ($current === [] ? 'không đọc được' : implode(', ', $current))
            . "\nNếu tên miền đang bật DNSSEC ở nơi mua thì tắt trước khi đổi."];
    }

    /** @return array<int,array<string,mixed>> */
    public function addressRecords(string $domain): array
    {
        $records = $this->call('GET', 'zones/' . $this->zone($domain)['id'] . '/dns_records?name=' . rawurlencode($domain));

        return array_values(array_filter($records, static function (array $record): bool {
            return in_array($record['type'] ?? '', ['A', 'AAAA', 'CNAME'], true);
        }));
    }

    public function sslMode(string $domain): string
    {
        return (string) ($this->call('GET', 'zones/' . $this->zone($domain)['id'] . '/settings/ssl')['value'] ?? '');
    }

    /** Force HTTPS ở VPS + SSL "flexible"/"off" ở Cloudflare gây chuyển hướng vòng lặp, nên phải chặn trước. */
    public static function assertSslMode(string $mode, string $domain): void
    {
        if (!in_array($mode, ['full', 'strict', 'origin_pull'], true)) {
            throw new RuntimeException('SSL của ' . $domain . ' trên Cloudflare đang là "' . $mode . '". Hãy đổi sang Full hoặc Full (strict) trước.');
        }
    }

    /** @return string mô tả việc đã làm */
    public function ensureDns(string $domain, string $ip): string
    {
        $zone = $this->zone($domain);
        if ($zone['status'] !== 'active') {
            throw new RuntimeException('Zone ' . $zone['name'] . ' chưa active trên Cloudflare (' . $zone['status'] . ').');
        }
        self::assertSslMode($this->sslMode($domain), $domain);
        $records = $this->addressRecords($domain);
        if ($records !== []) {
            if (count($records) === 1 && $records[0]['type'] === 'A' && $records[0]['content'] === $ip) {
                if (empty($records[0]['proxied'])) {
                    throw new RuntimeException('Bản ghi A của ' . $domain . ' đúng IP nhưng chưa bật proxy. Hãy bật đám mây cam trên Cloudflare.');
                }
                return 'DNS đã có sẵn và đúng IP';
            }
            throw new RuntimeException($domain . ' đã có DNS khác: ' . implode(', ', array_map(static function (array $record): string {
                return $record['type'] . ' ' . $record['content'];
            }, $records)) . '. Công cụ không ghi đè.');
        }
        $this->call('POST', 'zones/' . $zone['id'] . '/dns_records', ['type' => 'A', 'name' => $domain, 'content' => $ip, 'ttl' => 1, 'proxied' => true]);

        return 'Đã tạo A ' . $domain . ' → ' . $ip . ' (bật proxy)';
    }

    /** Thêm một bản ghi TXT nếu chưa có; không sửa, không xoá các TXT khác (SPF, DKIM...). @return bool true nếu vừa tạo mới */
    public function ensureTxt(string $domain, string $value): bool
    {
        $zone = $this->zone($domain);
        if ($zone['status'] !== 'active') {
            throw new RuntimeException('Zone ' . $zone['name'] . ' chưa active trên Cloudflare (' . $zone['status'] . ').');
        }
        foreach ($this->call('GET', 'zones/' . $zone['id'] . '/dns_records?type=TXT&per_page=100&name=' . rawurlencode($domain)) as $record) {
            if (trim((string) ($record['content'] ?? ''), '"') === $value) {
                return false;
            }
        }
        $this->call('POST', 'zones/' . $zone['id'] . '/dns_records', ['type' => 'TXT', 'name' => $domain, 'content' => '"' . $value . '"', 'ttl' => 1]);

        return true;
    }

    public function issueOriginCertificate(string $domain, string $csr): string
    {
        $result = $this->call('POST', 'certificates', [
            'hostnames' => [$domain, '*.' . $domain], 'requested_validity' => 5475, 'request_type' => 'origin-rsa', 'csr' => $csr,
        ]);
        if (empty($result['certificate'])) {
            throw new RuntimeException('Cloudflare không trả về chứng chỉ Origin.');
        }

        return (string) $result['certificate'];
    }

    /**
     * Luật 301 hiện tại của một tên miền.
     * @return array{state:string,target:string,ruleset_id:string,rule:?array<string,mixed>} state: moi | doi | phuc-tap
     */
    public function currentRedirect(string $domain): array
    {
        $zoneId = $this->zone($domain)['id'];
        foreach ($this->call('GET', 'zones/' . $zoneId . '/rulesets') as $summary) {
            if (($summary['kind'] ?? '') !== 'zone' || ($summary['phase'] ?? '') !== self::PHASE) {
                continue;
            }
            $ruleset = $this->call('GET', 'zones/' . $zoneId . '/rulesets/' . $summary['id']);

            return ['ruleset_id' => (string) $summary['id']] + self::matchRule((array) ($ruleset['rules'] ?? []), $domain);
        }

        return ['state' => 'moi', 'target' => '', 'ruleset_id' => '', 'rule' => null];
    }

    /** @return array{state:string,target:string,rule:?array<string,mixed>} */
    public static function matchRule(array $rules, string $domain): array
    {
        $exact = $complex = [];
        foreach ($rules as $rule) {
            if (($rule['action'] ?? '') !== 'redirect' || empty($rule['enabled'])) {
                continue;
            }
            $expression = trim((string) ($rule['expression'] ?? ''));
            if (preg_match('/^\(?\s*http\.host\s+eq\s+"' . preg_quote($domain, '/') . '"\s*\)?$/', $expression) === 1) {
                $exact[] = $rule;
            } elseif ($expression === 'true' || preg_match('/(?<![a-z0-9.-])' . preg_quote($domain, '/') . '(?![a-z0-9.-])/i', $expression) === 1) {
                $complex[] = $rule;
            }
        }
        if ($complex !== [] || count($exact) > 1) {
            return ['state' => 'phuc-tap', 'target' => '', 'rule' => null];
        }
        if ($exact === []) {
            return ['state' => 'moi', 'target' => '', 'rule' => null];
        }

        return ['state' => 'doi', 'target' => self::targetHost($exact[0]), 'rule' => $exact[0]];
    }

    public static function targetHost(array $rule): string
    {
        $url = $rule['action_parameters']['from_value']['target_url'] ?? [];

        return preg_match('#https?://([a-z0-9.-]+)#i', (string) ($url['value'] ?? $url['expression'] ?? ''), $match) === 1 ? strtolower($match[1]) : '';
    }

    /** @return array<string,mixed> */
    public static function redirectRule(string $domain, string $target): array
    {
        return [
            'action' => 'redirect',
            'expression' => '(http.host eq "' . $domain . '")',
            'description' => '301 ' . $domain . ' -> ' . $target,
            'enabled' => true,
            'action_parameters' => ['from_value' => [
                'status_code' => 301,
                'preserve_query_string' => true,
                'target_url' => ['expression' => 'concat("https://' . $target . '", http.request.uri.path)'],
            ]],
        ];
    }

    /**
     * Đổi 301 của một tên miền. $remember được gọi TRƯỚC khi sửa với bản ghi đủ để hoàn tác.
     * @param callable(array<string,mixed>):void $remember
     */
    public function pointTo(string $domain, string $target, callable $remember): string
    {
        $current = $this->currentRedirect($domain);
        if ($current['state'] === 'phuc-tap') {
            throw new RuntimeException('Có luật chuyển hướng phức tạp cho tên miền này. Hãy sửa tay trên Cloudflare.');
        }
        if ($current['state'] === 'doi' && $current['target'] === $target) {
            return 'Đã trỏ đúng từ trước';
        }
        $zoneId = $this->zone($domain)['id'];
        $base = 'zones/' . $zoneId . '/rulesets/';
        $remember(['domain' => $domain, 'zone_id' => $zoneId, 'ruleset_id' => $current['ruleset_id'], 'rule' => $current['rule'], 'target' => $target]);
        $rule = self::redirectRule($domain, $target);
        if ($current['state'] === 'doi') {
            $this->call('PATCH', $base . $current['ruleset_id'] . '/rules/' . $current['rule']['id'], $rule);

            return 'Đổi từ ' . ($current['target'] !== '' ? $current['target'] : 'đích cũ');
        }
        if ($current['ruleset_id'] !== '') {
            $this->call('POST', $base . $current['ruleset_id'] . '/rules', $rule);
        } else {
            $this->call('PUT', $base . 'phases/' . self::PHASE . '/entrypoint', ['rules' => [$rule]]);
        }

        return 'Tạo luật 301 mới';
    }

    /** Trả một tên miền về luật trước khi đổi. Chỉ làm khi luật hiện tại vẫn là luật công cụ đã đặt. */
    public function undo(array $entry): string
    {
        $domain = (string) $entry['domain'];
        $current = $this->currentRedirect($domain);
        if ($current['state'] !== 'doi' || $current['target'] !== $entry['target']) {
            return 'Bỏ qua: luật đã bị thay đổi sau đó';
        }
        $path = 'zones/' . $this->zone($domain)['id'] . '/rulesets/' . $current['ruleset_id'] . '/rules/' . $current['rule']['id'];
        if (!is_array($entry['rule'] ?? null)) {
            $this->call('DELETE', $path);

            return 'Đã xóa luật 301 mới tạo';
        }
        $this->call('PATCH', $path, array_intersect_key($entry['rule'], array_flip(['action', 'action_parameters', 'expression', 'description', 'enabled'])));

        return 'Đã trả về ' . self::targetHost($entry['rule']);
    }

    private function call(string $method, string $path, ?array $body = null): array
    {
        return ($this->transport)($method, $path, $body);
    }
}
