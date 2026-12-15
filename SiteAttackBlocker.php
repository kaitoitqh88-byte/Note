<?php

declare(strict_types=1);

/**
 * Chặn tấn công theo từng website trên VPS aaPanel bằng nginx (không dùng Fail2ban).
 *
 * Cách hoạt động trên VPS:
 *  - 0.site-blocker-core.conf (mức http): xác định IP thật của khách ($sb_client_ip). Nếu request đến từ
 *    dải IP Cloudflare thì lấy CF-Connecting-IP, ngược lại dùng $remote_addr. Header giả mạo gửi thẳng
 *    tới server (không qua Cloudflare) bị bỏ qua.
 *  - 0.site-blocker-<hash>.conf (mức http): geo tra danh sách chặn của site -> biến $sb_block_<hash>.
 *  - site-blocker/<site>.list: danh sách IP/CIDR bị chặn của site.
 *  - site-blocker/<site>.server.conf: được include vào server block của site; trả 403 cho IP bị chặn
 *    và ghi thêm log có IP thật vào /www/wwwlogs/site-blocker/<site>.log.
 *
 * Lớp này chỉ chứa logic thuần (phân tích log, sinh cấu hình, sinh script áp dụng) để kiểm thử được.
 */
final class SiteAttackBlocker
{
    public const VHOST_DIR = '/www/server/panel/vhost/nginx';
    public const DATA_DIR = '/www/server/panel/vhost/nginx/site-blocker';
    public const LOG_DIR = '/www/wwwlogs/site-blocker';
    public const CORE_CONF = '/www/server/panel/vhost/nginx/0.site-blocker-core.conf';
    public const LOGROTATE_CONF = '/etc/logrotate.d/site-blocker';
    public const HOOK_MARK = '# site-blocker-hook';

    public const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    public const DEFAULT_THRESHOLDS = [
        'brute' => 10,
        'scan' => 5,
        'peak_per_minute' => 120,
        'not_found' => 200,
    ];

    private const BRUTE_PATH = '#^/+(?:[^?\s]*/)?(?:wp-login|xmlrpc)\.php(?:\?|$)#i';
    private const SCAN_PATH = '#(?:/\.git/|wp-konfig|(?:\.sql(?:\.gz|\.zip)?|\.env|wp-config\.php[^/?\s]+|\.bak|\.backup|phpinfo\.php)(?:\?|$|/))#i';

    public static function isValidSiteName(string $site): bool
    {
        return strlen($site) <= 253
            && strpos($site, '..') === false
            && preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?$/D', $site) === 1;
    }

    public static function assertSiteName(string $site): void
    {
        if (!self::isValidSiteName($site)) {
            throw new InvalidArgumentException('Tên website không hợp lệ: ' . $site);
        }
    }

    public static function siteVariable(string $site): string
    {
        self::assertSiteName($site);
        return 'sb_block_' . substr(sha1(strtolower($site)), 0, 12);
    }

    /** @return array{list:string,server:string,http:string,vhost:string,realip_log:string,access_log:string} */
    public static function sitePaths(string $site): array
    {
        self::assertSiteName($site);
        $hash = substr(sha1(strtolower($site)), 0, 12);

        return [
            'list' => self::DATA_DIR . '/' . $site . '.list',
            'server' => self::DATA_DIR . '/' . $site . '.server.conf',
            'http' => self::VHOST_DIR . '/0.site-blocker-' . $hash . '.conf',
            'vhost' => self::VHOST_DIR . '/' . $site . '.conf',
            'realip_log' => self::LOG_DIR . '/' . $site . '.log',
            'access_log' => '/www/wwwlogs/' . $site . '.log',
        ];
    }

    /**
     * Đọc một dòng log nginx dạng combined.
     *
     * @return array{ip:string,time:string,minute:string,method:string,path:string,status:int,ua:string}|null
     */
    public static function parseLogLine(string $line): ?array
    {
        $pattern = '/^(\S+) \S+ \S+ \[([^\]]+)\] "(\S+) (\S+)[^"]*" (\d{3}) \S+(?: "[^"]*" "([^"]*)")?/';
        if (preg_match($pattern, $line, $m) !== 1) {
            return null;
        }
        if (filter_var($m[1], FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return [
            'ip' => $m[1],
            'time' => $m[2],
            'minute' => substr($m[2], 0, 17),
            'method' => strtoupper($m[3]),
            'path' => $m[4],
            'status' => (int) $m[5],
            'ua' => $m[6] ?? '',
        ];
    }

    public static function isBruteForce(string $method, string $path): bool
    {
        return $method === 'POST' && preg_match(self::BRUTE_PATH, $path) === 1;
    }

    public static function isSensitiveScan(string $path): bool
    {
        return preg_match(self::SCAN_PATH, $path) === 1;
    }

    /**
     * Phân tích log của một website, trả về thống kê theo IP và các IP nên chặn.
     *
     * @param iterable<string> $lines
     * @param string[] $protectedRanges IP/CIDR không bao giờ được đề xuất chặn
     */
    public static function analyze(iterable $lines, array $protectedRanges = [], array $thresholds = [], int $limit = 100): array
    {
        $thresholds = array_merge(self::DEFAULT_THRESHOLDS, $thresholds);
        $ips = [];
        $minutes = [];
        $total = 0;
        $parsed = 0;
        $cloudflareHits = 0;
        $first = null;
        $last = null;

        foreach ($lines as $line) {
            $line = rtrim((string) $line, "\r\n");
            if ($line === '') {
                continue;
            }
            $total++;
            $entry = self::parseLogLine($line);
            if ($entry === null) {
                continue;
            }
            $parsed++;
            $first = $first ?? $entry['time'];
            $last = $entry['time'];

            $ip = $entry['ip'];
            if (!isset($ips[$ip])) {
                $ips[$ip] = [
                    'ip' => $ip,
                    'requests' => 0,
                    'brute' => 0,
                    'scan' => 0,
                    'not_found' => 0,
                    'peak_per_minute' => 0,
                    'paths' => [],
                    'uas' => [],
                ];
            }
            $stats = &$ips[$ip];
            $stats['requests']++;
            if (self::isBruteForce($entry['method'], $entry['path'])) {
                $stats['brute']++;
            }
            if (self::isSensitiveScan($entry['path'])) {
                $stats['scan']++;
            }
            if ($entry['status'] === 404) {
                $stats['not_found']++;
            }
            $path = strtok($entry['path'], '?');
            $path = $path === false ? $entry['path'] : $path;
            if (isset($stats['paths'][$path]) || count($stats['paths']) < 50) {
                $stats['paths'][$path] = ($stats['paths'][$path] ?? 0) + 1;
            }
            if (isset($stats['uas'][$entry['ua']]) || count($stats['uas']) < 10) {
                $stats['uas'][$entry['ua']] = ($stats['uas'][$entry['ua']] ?? 0) + 1;
            }
            $minuteKey = $ip . '|' . $entry['minute'];
            $minutes[$minuteKey] = ($minutes[$minuteKey] ?? 0) + 1;
            if ($minutes[$minuteKey] > $stats['peak_per_minute']) {
                $stats['peak_per_minute'] = $minutes[$minuteKey];
            }
            unset($stats);
        }

        $result = [];
        foreach ($ips as $ip => $stats) {
            $isCloudflare = self::ipInAnyRange($ip, self::CLOUDFLARE_RANGES);
            if ($isCloudflare) {
                $cloudflareHits += $stats['requests'];
            }
            $reasons = [];
            if ($stats['brute'] >= $thresholds['brute']) {
                $reasons[] = 'Dò mật khẩu WordPress (' . $stats['brute'] . ')';
            }
            if ($stats['scan'] >= $thresholds['scan']) {
                $reasons[] = 'Quét file nhạy cảm (' . $stats['scan'] . ')';
            }
            if ($stats['peak_per_minute'] >= $thresholds['peak_per_minute']) {
                $reasons[] = 'Flood ' . $stats['peak_per_minute'] . ' req/phút';
            }
            if ($stats['not_found'] >= $thresholds['not_found']) {
                $reasons[] = 'Nhiều 404 (' . $stats['not_found'] . ')';
            }
            $protected = $isCloudflare || self::isProtectedIp($ip, $protectedRanges);

            arsort($stats['paths']);
            arsort($stats['uas']);
            $stats['top_paths'] = array_slice($stats['paths'], 0, 5, true);
            $stats['top_ua'] = (string) (array_key_first($stats['uas']) ?? '');
            unset($stats['paths'], $stats['uas']);
            $stats['cloudflare'] = $isCloudflare;
            $stats['protected'] = $protected;
            $stats['reasons'] = $reasons;
            $stats['suggested'] = !$protected && $reasons !== [];
            $stats['score'] = $stats['brute'] * 5 + $stats['scan'] * 5 + $stats['peak_per_minute'] + $stats['not_found'];
            $result[] = $stats;
        }

        usort($result, static function (array $a, array $b): int {
            return [$b['suggested'], $b['score'], $b['requests']] <=> [$a['suggested'], $a['score'], $a['requests']];
        });

        return [
            'total_lines' => $total,
            'parsed_lines' => $parsed,
            'first_time' => $first,
            'last_time' => $last,
            'cloudflare_share' => $parsed > 0 ? $cloudflareHits / $parsed : 0.0,
            'ips' => array_slice($result, 0, $limit),
            'suggested_count' => count(array_filter($result, static fn (array $s): bool => $s['suggested'])),
        ];
    }

    public static function ipInRange(string $ip, string $range): bool
    {
        $parts = explode('/', $range, 2);
        $network = @inet_pton($parts[0]);
        $address = @inet_pton($ip);
        if ($network === false || $address === false || strlen($network) !== strlen($address)) {
            return false;
        }
        $maxBits = strlen($address) * 8;
        $bits = isset($parts[1]) ? (int) $parts[1] : $maxBits;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        if (substr($address, 0, $fullBytes) !== substr($network, 0, $fullBytes)) {
            return false;
        }
        $remaining = $bits % 8;
        if ($remaining === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remaining)) & 0xFF;

        return (ord($address[$fullBytes]) & $mask) === (ord($network[$fullBytes]) & $mask);
    }

    /** @param string[] $ranges */
    public static function ipInAnyRange(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::ipInRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /** IP nội bộ, loopback, Cloudflare hoặc nằm trong whitelist thì không được chặn. */
    public static function isProtectedIp(string $ip, array $protectedRanges = []): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }

        return self::ipInAnyRange($ip, self::CLOUDFLARE_RANGES) || self::ipInAnyRange($ip, $protectedRanges);
    }

    /**
     * Lấy các IP/CIDR hợp lệ từ một chuỗi bất kỳ (vd: dòng ignoreip của Fail2ban, `hostname -I`).
     *
     * @return string[]
     */
    public static function extractRanges(string $text): array
    {
        $ranges = [];
        foreach (preg_split('/[\s,]+/', $text) ?: [] as $token) {
            if ($token === '') {
                continue;
            }
            try {
                $ranges[] = self::normalizeEntry($token, false);
            } catch (InvalidArgumentException $exception) {
                continue;
            }
        }

        return array_values(array_unique($ranges));
    }

    /**
     * Chuẩn hóa một IP hoặc CIDR để đưa vào danh sách chặn.
     * Chặn dải quá rộng (IPv4 rộng hơn /16, IPv6 rộng hơn /32) để tránh chặn nhầm hàng loạt.
     */
    public static function normalizeEntry(string $entry, bool $enforceMinimumPrefix = true): string
    {
        $entry = trim($entry);
        $parts = explode('/', $entry, 2);
        $packed = @inet_pton($parts[0]);
        if ($packed === false) {
            throw new InvalidArgumentException('Không phải IP hoặc CIDR hợp lệ: ' . $entry);
        }
        $isV4 = strlen($packed) === 4;
        $maxBits = $isV4 ? 32 : 128;
        if (!isset($parts[1])) {
            return (string) inet_ntop($packed);
        }
        if (!ctype_digit($parts[1]) || (int) $parts[1] > $maxBits) {
            throw new InvalidArgumentException('Prefix CIDR không hợp lệ: ' . $entry);
        }
        $bits = (int) $parts[1];
        if ($enforceMinimumPrefix && $bits < ($isV4 ? 16 : 32)) {
            throw new InvalidArgumentException('Dải quá rộng (tối thiểu /' . ($isV4 ? 16 : 32) . '): ' . $entry);
        }
        if ($bits === $maxBits) {
            return (string) inet_ntop($packed);
        }
        $bytes = str_split($packed);
        for ($i = 0; $i < count($bytes); $i++) {
            $keep = max(0, min(8, $bits - $i * 8));
            $mask = $keep === 0 ? 0 : ((0xFF << (8 - $keep)) & 0xFF);
            $bytes[$i] = chr(ord($bytes[$i]) & $mask);
        }

        return inet_ntop(implode('', $bytes)) . '/' . $bits;
    }

    /**
     * Kiểm tra một mục chặn có đè lên IP/dải được bảo vệ không (Cloudflare, whitelist, IP nội bộ).
     */
    public static function conflictsWithProtected(string $entry, array $protectedRanges = []): bool
    {
        $parts = explode('/', $entry, 2);
        if (self::isProtectedIp($parts[0], $protectedRanges)) {
            return true;
        }
        if (!isset($parts[1])) {
            return false;
        }
        foreach (array_merge(self::CLOUDFLARE_RANGES, $protectedRanges) as $range) {
            $rangeIp = explode('/', $range, 2)[0];
            if (self::ipInRange($rangeIp, $entry)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string,string> entry => ghi chú */
    public static function parseBlocklist(string $content): array
    {
        $entries = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            if (preg_match('/^\s*([0-9A-Fa-f:.\/]+)\s+1;\s*(?:#\s*(.*))?$/', $line, $m) !== 1) {
                continue;
            }
            try {
                $entries[self::normalizeEntry($m[1], false)] = trim($m[2] ?? '');
            } catch (InvalidArgumentException $exception) {
                continue;
            }
        }

        return $entries;
    }

    /** @param array<string,string> $entries */
    public static function buildBlocklist(array $entries): string
    {
        ksort($entries, SORT_NATURAL);
        $lines = ['# Danh sach chan cua Site Attack Blocker (moi dong: IP hoac CIDR, gia tri 1, ghi chu)'];
        foreach ($entries as $entry => $note) {
            $entry = self::normalizeEntry((string) $entry, false);
            $note = trim(preg_replace('/[\r\n#;{}]+/', ' ', (string) $note) ?? '');
            $lines[] = $entry . ' 1;' . ($note !== '' ? ' # ' . $note : '');
        }

        return implode("\n", $lines) . "\n";
    }

    public static function buildCoreConf(): string
    {
        $geo = '';
        foreach (self::CLOUDFLARE_RANGES as $range) {
            $geo .= '    ' . $range . " 1;\n";
        }

        return "# Site Attack Blocker - xac dinh IP that cua khach (tu dong tao, khong sua tay)\n"
            . "geo \$sb_from_cf {\n    default 0;\n" . $geo . "}\n"
            . "map \"\$sb_from_cf:\$http_cf_connecting_ip\" \$sb_client_ip {\n"
            . "    default \$remote_addr;\n"
            . "    \"~^1:(?<sb_cf_ip>[0-9A-Fa-f:.]+)\$\" \$sb_cf_ip;\n"
            . "}\n"
            . "log_format sb_realip '\$sb_client_ip - \$remote_user [\$time_local] \"\$request\" \$status "
            . "\$body_bytes_sent \"\$http_referer\" \"\$http_user_agent\"';\n";
    }

    public static function buildSiteHttpConf(string $site): string
    {
        $paths = self::sitePaths($site);

        return '# Site Attack Blocker - ' . $site . "\n"
            . 'geo $sb_client_ip $' . self::siteVariable($site) . " {\n"
            . "    default 0;\n"
            . '    include ' . $paths['list'] . ";\n"
            . "}\n";
    }

    public static function buildServerSnippet(string $site): string
    {
        $paths = self::sitePaths($site);

        return '# Site Attack Blocker - ' . $site . "\n"
            . 'if ($' . self::siteVariable($site) . ") { return 403; }\n"
            . 'access_log ' . $paths['realip_log'] . " sb_realip;\n";
    }

    public static function buildLogrotateConf(): string
    {
        return self::LOG_DIR . "/*.log {\n    daily\n    rotate 3\n    maxsize 50M\n    missingok\n"
            . "    notifempty\n    compress\n    delaycompress\n    copytruncate\n}\n";
    }

    public static function hasHook(string $vhostContent): bool
    {
        return strpos($vhostContent, self::HOOK_MARK) !== false;
    }

    /** Chèn dòng include vào đầu mọi server block của vhost. */
    public static function addHook(string $vhostContent, string $site): string
    {
        if (self::hasHook($vhostContent)) {
            return $vhostContent;
        }
        $include = 'include ' . self::sitePaths($site)['server'] . '; ' . self::HOOK_MARK;
        $count = 0;
        $updated = preg_replace(
            '/(?<![A-Za-z0-9_$.-])server(\s*)\{/',
            "server\$1{\n    " . $include . "\n",
            $vhostContent,
            -1,
            $count
        );
        if (!is_string($updated) || $count === 0) {
            throw new RuntimeException('Không tìm thấy server block trong vhost của ' . $site . '.');
        }

        return $updated;
    }

    public static function removeHook(string $vhostContent): string
    {
        $updated = preg_replace('/\n[ \t]*include [^;\n]+; ' . preg_quote(self::HOOK_MARK, '/') . '[ \t]*(?=\n)/', '', $vhostContent);

        return is_string($updated) ? $updated : $vhostContent;
    }

    /**
     * Sinh script bash ghi các file, kiểm tra `nginx -t`, reload; nếu lỗi thì khôi phục toàn bộ file cũ.
     *
     * @param array<string,string|null> $files đường dẫn => nội dung mới (null = xóa file)
     */
    public static function buildApplyScript(array $files): string
    {
        $q = static fn (string $value): string => "'" . str_replace("'", "'\\''", $value) . "'";
        $lines = [
            'set -u',
            'NGX=/www/server/nginx/sbin/nginx; [ -x "$NGX" ] || NGX=$(command -v nginx)',
            '[ -n "$NGX" ] || { echo "__SB_FAIL__ khong tim thay nginx"; exit 1; }',
            'B=$(mktemp -d /tmp/site-blocker-bak.XXXXXX) || exit 1',
            'mkdir -p ' . $q(self::DATA_DIR) . ' ' . $q(self::LOG_DIR),
            'restore() {',
        ];
        $index = 0;
        $backup = [];
        $write = [];
        foreach ($files as $path => $content) {
            $path = (string) $path;
            if ($path === '' || $path[0] !== '/' || strpos($path, '..') !== false) {
                throw new InvalidArgumentException('Đường dẫn file không hợp lệ: ' . $path);
            }
            $qp = $q($path);
            $lines[] = '  if [ -e "$B/' . $index . '" ]; then cp -p "$B/' . $index . '" ' . $qp . '; else rm -f ' . $qp . '; fi';
            $backup[] = 'if [ -e ' . $qp . ' ]; then cp -p ' . $qp . ' "$B/' . $index . '"; fi';
            if ($content === null) {
                $write[] = 'rm -f ' . $qp;
            } else {
                $write[] = 'printf %s ' . $q(base64_encode($content)) . ' | base64 -d > ' . $q($path . '.sbtmp')
                    . ' && mv -f ' . $q($path . '.sbtmp') . ' ' . $qp . ' || { restore; echo "__SB_FAIL__ ghi file loi"; rm -rf "$B"; exit 1; }';
            }
            $index++;
        }
        $lines[] = '  :';
        $lines[] = '}';
        $lines = array_merge($lines, $backup, $write);
        $lines[] = 'if OUT=$("$NGX" -t 2>&1); then';
        $lines[] = '  if "$NGX" -s reload 2>&1; then echo "__SB_OK__"; else restore; "$NGX" -s reload >/dev/null 2>&1; echo "__SB_FAIL__ reload loi"; fi';
        $lines[] = 'else';
        $lines[] = '  restore; echo "$OUT" | tail -n 5; echo "__SB_ROLLBACK__"';
        $lines[] = 'fi';
        $lines[] = 'rm -rf "$B"';

        return implode("\n", $lines) . "\n";
    }

    /** Script đọc tổng quan mọi website: hook, số IP đang chặn, số request / tấn công trong 2 giờ gần nhất. */
    public static function buildOverviewScript(int $tailLines = 10000): string
    {
        $tailLines = max(1000, min(100000, $tailLines));

        return 'export LC_ALL=C' . "\n"
            . 'cd ' . self::VHOST_DIR . ' || exit 1' . "\n"
            . 'H1=$(date +%d/%b/%Y:%H); H2=$(date -d "-1 hour" +%d/%b/%Y:%H)' . "\n"
            . 'for c in *.conf; do' . "\n"
            . '  s=${c%.conf}; case "$s" in 0.*|0-*) continue;; esac' . "\n"
            . '  grep -q server_name "$c" 2>/dev/null || continue' . "\n"
            . '  h=0; grep -q "' . self::HOOK_MARK . '" "$c" && h=1' . "\n"
            . '  b=0; [ -f "site-blocker/$s.list" ] && b=$(grep -c " 1;" "site-blocker/$s.list")' . "\n"
            . '  L="' . self::LOG_DIR . '/$s.log"; [ -s "$L" ] || L="/www/wwwlogs/$s.log"' . "\n"
            . '  if [ ! -f "$L" ]; then printf "%s\t%s\t%s\t-\t0\t0\t0\n" "$s" "$h" "$b"; continue; fi' . "\n"
            . '  tail -n ' . $tailLines . ' "$L" | awk -v s="$s" -v h="$h" -v b="$b" -v l="$L" -v h1="$H1" -v h2="$H2" '
            . "'BEGIN{t=0;br=0;sc=0} index(\$4,h1)||index(\$4,h2){t++; if(\$6==\"\\\"POST\" && \$7 ~ /(wp-login|xmlrpc)\\.php/)br++; "
            . "if(\$7 ~ /(\\.sql|\\.env|\\/\\.git\\/|wp-config\\.php[^\\/? ]|wp-konfig|\\.bak|\\.backup|phpinfo\\.php)/)sc++} "
            . "END{printf \"%s\\t%s\\t%s\\t%s\\t%d\\t%d\\t%d\\n\",s,h,b,l,t,br,sc}'\n"
            . 'done' . "\n";
    }

    /** Script đọc trạng thái một website: vhost, danh sách chặn, IP cần bảo vệ và phần cuối log. */
    public static function buildSiteStateScript(string $site, int $tailLines = 20000): string
    {
        $p = self::sitePaths($site);
        $tailLines = max(1000, min(100000, $tailLines));

        return 'export LC_ALL=C' . "\n"
            . 'echo "__SB_CORE__=$([ -f ' . self::CORE_CONF . ' ] && echo 1 || echo 0)"' . "\n"
            . 'echo "__SB_VHOST__=$(base64 -w0 ' . $p['vhost'] . ' 2>/dev/null)"' . "\n"
            . 'echo "__SB_LIST__=$(base64 -w0 ' . $p['list'] . ' 2>/dev/null)"' . "\n"
            . 'echo "__SB_PROTECT__=$(hostname -I 2>/dev/null) $(grep -h "^ignoreip" /etc/fail2ban/jail.local '
            . '/etc/fail2ban/jail.d/*.local /etc/fail2ban/jail.d/*.conf 2>/dev/null | cut -d= -f2- | tr "\n" " ")"' . "\n"
            . 'L=' . $p['realip_log'] . '; [ -s "$L" ] || L=' . $p['access_log'] . "\n"
            . 'echo "__SB_SOURCE__=$L"' . "\n"
            . 'echo "__SB_LOG__"' . "\n"
            . 'tail -n ' . $tailLines . ' "$L" 2>/dev/null' . "\n";
    }

    /**
     * @return array{core:bool,vhost:?string,list:string,protect:string[],source:string,log_lines:string[]}
     */
    public static function parseSiteState(string $output): array
    {
        $parts = explode("__SB_LOG__\n", $output, 2);
        if (count($parts) !== 2) {
            throw new RuntimeException('Không đọc được trạng thái website từ VPS.');
        }
        $header = [];
        foreach (explode("\n", $parts[0]) as $line) {
            if (preg_match('/^__SB_([A-Z]+)__=(.*)$/', $line, $m) === 1) {
                $header[$m[1]] = $m[2];
            }
        }
        $vhost = ($header['VHOST'] ?? '') !== '' ? base64_decode($header['VHOST'], true) : false;
        $list = ($header['LIST'] ?? '') !== '' ? base64_decode($header['LIST'], true) : '';

        return [
            'core' => ($header['CORE'] ?? '0') === '1',
            'vhost' => is_string($vhost) ? $vhost : null,
            'list' => is_string($list) ? $list : '',
            'protect' => self::extractRanges($header['PROTECT'] ?? ''),
            'source' => $header['SOURCE'] ?? '',
            'log_lines' => preg_split('/\r\n|\r|\n/', $parts[1]) ?: [],
        ];
    }

    /**
     * Danh sách file cần ghi để bật bảo vệ và cập nhật danh sách chặn cho một website.
     *
     * @param array<string,string> $entries
     * @return array<string,string>
     */
    public static function buildInstallFiles(string $site, string $vhostContent, array $entries): array
    {
        $p = self::sitePaths($site);

        return [
            self::CORE_CONF => self::buildCoreConf(),
            self::LOGROTATE_CONF => self::buildLogrotateConf(),
            $p['list'] => self::buildBlocklist($entries),
            $p['http'] => self::buildSiteHttpConf($site),
            $p['server'] => self::buildServerSnippet($site),
            $p['vhost'] => self::addHook($vhostContent, $site),
        ];
    }

    /** @return array<string,string|null> */
    public static function buildUninstallFiles(string $site, string $vhostContent): array
    {
        $p = self::sitePaths($site);

        return [
            $p['vhost'] => self::removeHook($vhostContent),
            $p['server'] => null,
            $p['http'] => null,
            $p['list'] => null,
        ];
    }

    /**
     * Đọc kết quả của buildOverviewScript().
     *
     * @return array<int,array{site:string,hooked:bool,blocked:int,log:string,requests:int,brute:int,scan:int}>
     */
    public static function parseOverview(string $output): array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $cols = explode("\t", $line);
            if (count($cols) !== 7 || !self::isValidSiteName($cols[0])) {
                continue;
            }
            $rows[] = [
                'site' => $cols[0],
                'hooked' => $cols[1] === '1',
                'blocked' => (int) $cols[2],
                'log' => $cols[3],
                'requests' => (int) $cols[4],
                'brute' => (int) $cols[5],
                'scan' => (int) $cols[6],
            ];
        }
        usort($rows, static function (array $a, array $b): int {
            return [$b['brute'] + $b['scan'], $b['requests']] <=> [$a['brute'] + $a['scan'], $a['requests']];
        });

        return $rows;
    }
}
