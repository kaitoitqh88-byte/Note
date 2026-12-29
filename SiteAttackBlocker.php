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
 *  - Chế độ tự động: cron mỗi phút chạy site_blocker_agent.py ngay trên VPS, đọc <site>.auto.json để chặn IP
 *    vượt ngưỡng và gỡ các mục hết hạn. Mục tạm thời có ghi chú bắt đầu bằng "exp=<epoch>".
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
    public const AGENT_FILE = '/usr/local/lib/site-blocker/agent.py';
    public const AGENT_CONFIG = self::DATA_DIR . '/agent.json';
    public const AGENT_CRON = '/etc/cron.d/site-blocker';
    public const AUTO_LOG = self::LOG_DIR . '/_auto.log';
    public const LOCK_FILE = '/run/site-blocker.lock';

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

    /** Cấu hình tự động mặc định; ngưỡng tính trong `window_minutes` phút gần nhất, 0 = tắt tiêu chí đó. */
    public const DEFAULT_AUTO_CONFIG = [
        'enabled' => false,
        'block_minutes' => 60,
        'window_minutes' => 10,
        'thresholds' => self::DEFAULT_THRESHOLDS,
        'whitelist' => [],
    ];

    private const BRUTE_PATH = '#^/+(?:[^?\s]*/)?(?:wp-login|xmlrpc)\.php(?:\?|$)#i';
    /** File tĩnh; giữ giống STATIC_RE trong site_blocker_agent.py và awk trong buildOverviewScript(). */
    private const STATIC_PATH = '#^(?![^?]*\.php)[^?]*\.(?:css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot|mp4|webm|mp3)(?:\?|$)#i';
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

    /** @return array{list:string,server:string,http:string,vhost:string,realip_log:string,access_log:string,auto:string,state:string} */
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
            'auto' => self::DATA_DIR . '/' . $site . '.auto.json',
            'state' => self::DATA_DIR . '/' . $site . '.state.json',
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

    /** File tĩnh tải thành công, không tính vào số request/phút: mở một trang nhiều ảnh dễ vượt ngưỡng flood. */
    public static function isStaticHit(string $method, string $path, int $status): bool
    {
        return in_array($method, ['GET', 'HEAD'], true)
            && in_array($status, [200, 206, 304], true)
            && preg_match(self::STATIC_PATH, $path) === 1;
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
            if (!self::isStaticHit($entry['method'], $entry['path'], $entry['status'])) {
                $minuteKey = $ip . '|' . $entry['minute'];
                $minutes[$minuteKey] = ($minutes[$minuteKey] ?? 0) + 1;
                if ($minutes[$minuteKey] > $stats['peak_per_minute']) {
                    $stats['peak_per_minute'] = $minutes[$minuteKey];
                }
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
            // Dùng chung khóa với tiến trình tự động để hai bên không ghi danh sách chặn cùng lúc.
            'if command -v flock >/dev/null; then exec 9>' . self::LOCK_FILE . '; flock -w 60 9 || { echo "__SB_FAIL__ tien trinh tu dong dang chay, hay thu lai"; rm -rf "$B"; exit 1; }; fi',
            'mkdir -p ' . $q(self::DATA_DIR) . ' ' . $q(self::LOG_DIR) . ' ' . $q(dirname(self::AGENT_FILE)),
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

    /**
     * Đóng gói script thành các lệnh SSH chạy lần lượt; output của script nằm ở lệnh cuối cùng.
     *
     * Không dùng escapeshellarg(): trên Windows hàm này giới hạn 8192 byte. Linux cũng chỉ nhận tối đa 128 KB
     * cho một tham số (sshd chạy `bash -c <lệnh>`), nên script dài được gửi thành nhiều phần vào file tạm.
     *
     * @return string[]
     */
    public static function buildRunCommands(string $script, int $chunkSize = 90000): array
    {
        $encoded = base64_encode($script);
        if (strlen($encoded) <= $chunkSize) {
            return ["printf %s '" . $encoded . "' | base64 -d | bash"];
        }

        $file = '/tmp/site-blocker-run.' . bin2hex(random_bytes(16));
        $commands = [];
        foreach (str_split($encoded, $chunkSize) as $index => $chunk) {
            $commands[] = 'umask 077; printf %s \'' . $chunk . '\' ' . ($index === 0 ? '>' : '>>') . ' ' . $file;
        }
        // Chỉ chạy khi nhận đủ dữ liệu, tránh thực thi một script bị cụt.
        $commands[] = 'if [ "$(wc -c < ' . $file . ')" -eq ' . strlen($encoded) . ' ]; then base64 -d < ' . $file
            . ' | bash; else echo "__SB_FAIL__ script gui len VPS khong du du lieu"; fi; rm -f ' . $file;

        return $commands;
    }

    /** Website được xem là đang bị tấn công, dùng chung cho trang, lịch sử ưu tiên và tự động chặn. */
    public static function isAttacked(array $row): bool
    {
        return $row['brute'] + $row['scan'] >= 10 || $row['peak'] >= self::DEFAULT_THRESHOLDS['peak_per_minute'];
    }

    /** Script đọc tổng quan mọi website: hook, số IP đang chặn, số request / tấn công trong 2 giờ gần nhất. */
    /**
     * @param string[]|null $only chỉ quét các website này (quét ưu tiên); null = mọi website
     * @param string[] $skip bỏ qua các website đã quét ở lượt ưu tiên
     */
    public static function buildOverviewScript(int $tailLines = 10000, ?array $only = null, array $skip = []): string
    {
        array_map([self::class, 'assertSiteName'], array_merge($only ?? [], $skip));
        $files = $only === null ? '*.conf' : implode(' ', array_map(static fn (string $site): string => $site . '.conf', $only));
        $tailLines = max(1000, min(100000, $tailLines));

        return 'export LC_ALL=C' . "\n"
            . 'cd ' . self::VHOST_DIR . ' || exit 1' . "\n"
            . 'H1=$(date +%d/%b/%Y:%H); H2=$(date -d "-1 hour" +%d/%b/%Y:%H)' . "\n"
            . 'for c in ' . $files . '; do' . "\n"
            . '  s=${c%.conf}; case "$s" in 0.*|0-*) continue;; esac' . "\n"
            . ($skip === [] ? '' : '  case "$s" in ' . implode('|', $skip) . ') continue;; esac' . "\n")
            . '  grep -q server_name "$c" 2>/dev/null || continue' . "\n"
            . '  h=0; grep -q "' . self::HOOK_MARK . '" "$c" && h=1' . "\n"
            . '  b=0; [ -f "site-blocker/$s.list" ] && b=$(grep -c " 1;" "site-blocker/$s.list")' . "\n"
            . '  L="' . self::LOG_DIR . '/$s.log"; [ -s "$L" ] || L="/www/wwwlogs/$s.log"' . "\n"
            . '  a=0; grep -q "\"enabled\": *true" "site-blocker/$s.auto.json" 2>/dev/null && a=1' . "\n"
            . '  if [ ! -f "$L" ]; then printf "%s\t%s\t%s\t-\t0\t0\t0\t%s\t0\n" "$s" "$h" "$b" "$a"; continue; fi' . "\n"
            . '  tail -n ' . $tailLines . ' "$L" | awk -v s="$s" -v h="$h" -v b="$b" -v l="$L" -v h1="$H1" -v h2="$H2" -v a="$a" '
            . '\'BEGIN{t=0;br=0;sc=0;pk=0} index($4,h1)||index($4,h2){t++; p=tolower($7); sub(/[?].*/,"",p); '
            . 'if(!(($6=="\"GET" || $6=="\"HEAD") && $9 ~ /^(200|206|304)$/ && p !~ /[.]php/ && p ~ /[.](css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot|mp4|webm|mp3)$/))'
            . '{k=$1 substr($4,1,18); if(++m[k]>pk)pk=m[k]} '
            . 'if($6=="\"POST" && $7 ~ /(wp-login|xmlrpc)\.php/)br++; '
            . "if(\$7 ~ /(\\.sql|\\.env|\\/\\.git\\/|wp-config\\.php[^\\/? ]|wp-konfig|\\.bak|\\.backup|phpinfo\\.php)/)sc++} "
            . "END{printf \"%s\\t%s\\t%s\\t%s\\t%d\\t%d\\t%d\\t%s\\t%d\\n\",s,h,b,l,t,br,sc,a,pk}'\n"
            . 'done' . "\n"
            . 'echo __SB_END__' . "\n";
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
            . 'echo "__SB_NOW__=$(date +%s)"' . "\n"
            . 'echo "__SB_CLIENT__=${SSH_CLIENT%% *}"' . "\n"
            . 'echo "__SB_AUTO__=$(base64 -w0 ' . $p['auto'] . ' 2>/dev/null)"' . "\n"
            . 'echo "__SB_STATE__=$(base64 -w0 ' . $p['state'] . ' 2>/dev/null)"' . "\n"
            . 'echo "__SB_HISTORY__=$(tail -n 20000 ' . self::AUTO_LOG . ' 2>/dev/null | awk -F "\t" -v s=' . $site
            . ' \'$2==s\' | tail -n 50 | base64 -w0)"' . "\n"
            . 'echo "__SB_AGENTENV__=$(command -v python3 >/dev/null && echo 1 || echo 0)$(pgrep -x "cron|crond" >/dev/null && echo 1 || echo 0)"' . "\n"
            . 'L=' . $p['realip_log'] . '; [ -s "$L" ] || L=' . $p['access_log'] . "\n"
            . 'echo "__SB_SOURCE__=$L"' . "\n"
            . 'echo "__SB_LOG__"' . "\n"
            // Nén log trước khi gửi: 20.000 dòng khoảng 4 MB còn vài trăm KB.
            . 'if command -v gzip >/dev/null; then echo "__SB_GZIP__"; tail -n ' . $tailLines . ' "$L" 2>/dev/null | gzip -c | base64 -w0; '
            . 'else tail -n ' . $tailLines . ' "$L" 2>/dev/null; fi' . "\n";
    }

    /**
     * @return array{core:bool,vhost:?string,list:string,protect:string[],source:string,log_lines:string[],now:int,client:string,auto:array,auto_state:array,history:array,has_python:bool,has_cron:bool}
     */
    public static function parseSiteState(string $output): array
    {
        $parts = explode("__SB_LOG__\n", $output, 2);
        if (count($parts) !== 2) {
            throw new RuntimeException('Không đọc được trạng thái website từ VPS.');
        }
        if (strncmp($parts[1], "__SB_GZIP__\n", 12) === 0) {
            $log = @gzdecode((string) base64_decode(trim(substr($parts[1], 12)), true));
            if ($log === false) {
                throw new RuntimeException('Không nhận đủ log từ VPS. Hãy thử lại.');
            }
            $parts[1] = $log;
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
            'now' => (int) ($header['NOW'] ?? 0) ?: time(),
            'client' => self::extractRanges($header['CLIENT'] ?? '')[0] ?? '',
            'auto' => self::parseAutoConfig((string) base64_decode($header['AUTO'] ?? '', true)),
            'auto_state' => (array) (json_decode((string) base64_decode($header['STATE'] ?? '', true), true) ?: []),
            'history' => self::parseHistory((string) base64_decode($header['HISTORY'] ?? '', true)),
            'has_python' => substr($header['AGENTENV'] ?? '', 0, 1) === '1',
            'has_cron' => substr($header['AGENTENV'] ?? '', 1, 1) === '1',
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
            $p['auto'] => null,
            $p['state'] => null,
        ];
    }

    /**
     * File của tiến trình tự động trên VPS. Cần có khi bật tự động hoặc khi có mục chặn tạm thời.
     *
     * @return array<string,string>
     */
    public static function buildAgentFiles(string $agentSource): array
    {
        $strip = static fn (string $pattern): string => substr($pattern, 1, (int) strrpos($pattern, '#') - 1);

        return [
            self::AGENT_FILE => str_replace("\r\n", "\n", $agentSource),
            self::AGENT_CONFIG => json_encode([
                'brute_re' => $strip(self::BRUTE_PATH),
                'scan_re' => $strip(self::SCAN_PATH),
                'cloudflare' => self::CLOUDFLARE_RANGES,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            self::AGENT_CRON => "# Site Attack Blocker - tu dong chan va go chan IP theo tung website\n"
                . "SHELL=/bin/sh\nPATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\n"
                . '* * * * * root python3 ' . self::AGENT_FILE . " >/dev/null 2>&1\n",
        ];
    }

    /**
     * Kiểm tra và chuẩn hóa cấu hình tự động do người dùng nhập.
     *
     * @param array<string,mixed> $input
     */
    public static function normalizeAutoConfig(array $input): array
    {
        $number = static function ($value, int $min, int $max, string $label): int {
            $value = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : '');
            if ($value === '' || !ctype_digit($value) || strlen($value) > 9 || (int) $value < $min || (int) $value > $max) {
                throw new InvalidArgumentException($label . ' phải là số nguyên từ ' . $min . ' đến ' . $max . '.');
            }

            return (int) $value;
        };
        $defaults = self::DEFAULT_AUTO_CONFIG;
        $labels = [
            'brute' => 'Ngưỡng dò mật khẩu', 'scan' => 'Ngưỡng quét file',
            'peak_per_minute' => 'Ngưỡng request/phút', 'not_found' => 'Ngưỡng lỗi 404',
        ];
        $thresholds = [];
        foreach ($labels as $key => $label) {
            $thresholds[$key] = $number($input['thresholds'][$key] ?? $defaults['thresholds'][$key], 0, 100000, $label);
        }
        if (!empty($input['enabled']) && array_sum($thresholds) === 0) {
            throw new InvalidArgumentException('Phải đặt ít nhất một ngưỡng lớn hơn 0.');
        }
        $whitelist = [];
        $raw = $input['whitelist'] ?? [];
        foreach (is_array($raw) ? $raw : (preg_split('/[\s,]+/', (string) $raw) ?: []) as $token) {
            if ($token !== '') {
                $whitelist[] = self::normalizeEntry((string) $token, false);
            }
        }

        return [
            'enabled' => !empty($input['enabled']),
            'block_minutes' => $number($input['block_minutes'] ?? $defaults['block_minutes'], 1, 43200, 'Số phút chặn'),
            'window_minutes' => $number($input['window_minutes'] ?? $defaults['window_minutes'], 1, 60, 'Khoảng phân tích'),
            'thresholds' => $thresholds,
            'whitelist' => array_values(array_unique($whitelist)),
        ];
    }

    /** Đọc <site>.auto.json; file thiếu hoặc hỏng thì trả về cấu hình mặc định (tắt). */
    public static function parseAutoConfig(string $json): array
    {
        $data = json_decode($json, true);
        try {
            return is_array($data) ? self::normalizeAutoConfig($data) + ['saved' => true] : self::DEFAULT_AUTO_CONFIG + ['saved' => false];
        } catch (InvalidArgumentException $exception) {
            return self::DEFAULT_AUTO_CONFIG + ['saved' => false];
        }
    }

    /** @param string[] $protectedRanges IP/CIDR được bảo vệ tại thời điểm lưu, tiến trình tự động không bao giờ chặn */
    public static function buildAutoConfigJson(array $config, array $protectedRanges): string
    {
        $config = self::normalizeAutoConfig($config);
        $config['protect'] = array_values(array_unique(array_merge($protectedRanges, $config['whitelist'])));

        return json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * Script đọc vhost, danh sách chặn và cấu hình tự động của nhiều website trong một lần kết nối.
     *
     * @param string[] $sites
     */
    public static function buildBatchStateScript(array $sites): string
    {
        $script = 'export LC_ALL=C' . "\n"
            . 'echo "__SB_PROTECT__=$(hostname -I 2>/dev/null) $(grep -h "^ignoreip" /etc/fail2ban/jail.local '
            . '/etc/fail2ban/jail.d/*.local /etc/fail2ban/jail.d/*.conf 2>/dev/null | cut -d= -f2- | tr "\n" " ")"' . "\n"
            . 'echo "__SB_CLIENT__=${SSH_CLIENT%% *}"' . "\n"
            . 'echo "__SB_AGENTENV__=$(command -v python3 >/dev/null && echo 1 || echo 0)$(pgrep -x "cron|crond" >/dev/null && echo 1 || echo 0)"' . "\n";
        foreach ($sites as $site) {
            $p = self::sitePaths($site);
            $script .= 'printf "__SB_SITE__\t%s\t%s\t%s\t%s\n" ' . $site . ' "$(base64 -w0 ' . $p['vhost'] . ' 2>/dev/null)" "$(base64 -w0 '
                . $p['list'] . ' 2>/dev/null)" "$(base64 -w0 ' . $p['auto'] . ' 2>/dev/null)"' . "\n";
        }

        return $script . 'echo __SB_END__' . "\n";
    }

    /** @return array{protect:string[],client:string,has_python:bool,has_cron:bool,sites:array<string,array{vhost:string,list:string,auto:array}>} */
    public static function parseBatchState(string $output): array
    {
        if (strpos($output, '__SB_END__') === false) {
            throw new RuntimeException('Không đọc được đầy đủ trạng thái các website từ VPS.');
        }
        $state = ['protect' => [], 'client' => '', 'has_python' => false, 'has_cron' => false, 'sites' => []];
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            if (strncmp($line, "__SB_SITE__\t", 12) === 0) {
                $cols = explode("\t", $line);
                if (count($cols) === 5 && self::isValidSiteName($cols[1])) {
                    $state['sites'][$cols[1]] = [
                        'vhost' => (string) base64_decode($cols[2], true),
                        'list' => (string) base64_decode($cols[3], true),
                        'auto' => self::parseAutoConfig((string) base64_decode($cols[4], true)),
                    ];
                }
            } elseif (preg_match('/^__SB_(PROTECT|CLIENT|AGENTENV)__=(.*)$/', $line, $m) === 1) {
                if ($m[1] === 'PROTECT') {
                    $state['protect'] = self::extractRanges($m[2]);
                } elseif ($m[1] === 'CLIENT') {
                    $state['client'] = self::extractRanges($m[2])[0] ?? '';
                } else {
                    $state['has_python'] = substr($m[2], 0, 1) === '1';
                    $state['has_cron'] = substr($m[2], 1, 1) === '1';
                }
            }
        }

        return $state;
    }

    /**
     * Lập kế hoạch bật tự động cho nhiều website. Không đổi website đã bật, tôn trọng website người dùng đã chủ động tắt.
     *
     * @param array<string,array{vhost:string,list:string,auto:array}> $sites
     * @param string[] $protectedRanges
     * @return array{files:array<string,string>,status:array<string,string>} status: moi | cai-lai | da-bat | da-tat | loi
     */
    public static function planBatchProtect(array $sites, array $protectedRanges, int $blockMinutes, string $clientIp): array
    {
        $files = [];
        $status = [];
        foreach ($sites as $site => $data) {
            $site = (string) $site;
            $config = $data['auto'];
            if ($config['saved'] && !$config['enabled']) {
                $status[$site] = 'da-tat';
                continue;
            }
            if ($config['saved'] && self::hasHook($data['vhost'])) {
                $status[$site] = 'da-bat';
                continue;
            }
            $new = !$config['saved'];
            if ($new) {
                $config = ['enabled' => true, 'block_minutes' => $blockMinutes, 'whitelist' => $clientIp];
            }
            try {
                $siteFiles = self::buildInstallFiles($site, $data['vhost'], self::parseBlocklist($data['list']));
                $siteFiles[self::sitePaths($site)['auto']] = self::buildAutoConfigJson($config, $protectedRanges);
            } catch (InvalidArgumentException | RuntimeException $exception) {
                $status[$site] = 'loi';
                continue;
            }
            $files += $siteFiles;
            $status[$site] = $new ? 'moi' : 'cai-lai';
        }

        return ['files' => $files, 'status' => $status];
    }

    /**
     * Chạy tiến trình tự động ngay (không đợi cron) rồi đếm số IP đang chặn của từng website.
     *
     * @param string[] $sites
     */
    public static function buildAgentRunScript(array $sites): string
    {
        $script = '[ -f ' . self::AGENT_FILE . ' ] && python3 ' . self::AGENT_FILE . " >/dev/null 2>&1\n";
        foreach ($sites as $site) {
            $script .= 'printf "__SB_COUNT__\t%s\t%s\n" ' . $site . ' "$(grep -c " 1;" ' . self::sitePaths($site)['list'] . ' 2>/dev/null)"' . "\n";
        }

        return $script;
    }

    /** @return array<string,int> */
    public static function parseAgentRun(string $output): array
    {
        preg_match_all('/^__SB_COUNT__\t(\S+)\t(\d+)\r?$/m', $output, $matches, PREG_SET_ORDER);

        return array_map('intval', array_column($matches, 2, 1));
    }

    /** Thời điểm hết hạn (epoch) của một mục chặn, null = chặn vĩnh viễn. */
    public static function entryExpiry(string $note): ?int
    {
        return preg_match('/^exp=(\d{10})(?:\s|$)/', $note, $m) === 1 ? (int) $m[1] : null;
    }

    /** Ghi chú của mục chặn tay; $minutes = 0 là vĩnh viễn. $now lấy theo đồng hồ của VPS. */
    public static function buildNote(string $reason, int $minutes, int $now): string
    {
        // Lý do do người dùng gửi lên không được tự đặt thời hạn vì "exp=" chỉ có hiệu lực ở đầu ghi chú.
        return ($minutes > 0 ? 'exp=' . ($now + $minutes * 60) . ' ' : '') . date('Y-m-d H:i', $now) . ' ' . mb_substr($reason, 0, 80);
    }

    /** @param array<string,string> $entries */
    public static function hasTemporaryEntries(array $entries): bool
    {
        foreach ($entries as $note) {
            if (self::entryExpiry($note) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int,array{time:string,kind:string,ip:string,reason:string}> mới nhất trước */
    public static function parseHistory(string $text): array
    {
        $rows = [];
        foreach (explode("\n", $text) as $line) {
            $cols = explode("\t", $line);
            if (count($cols) === 5) {
                $rows[] = ['time' => $cols[0], 'kind' => $cols[2], 'ip' => $cols[3], 'reason' => $cols[4]];
            }
        }

        return array_reverse($rows);
    }

    /**
     * Đọc kết quả của buildOverviewScript().
     *
     * @return array<int,array{site:string,hooked:bool,blocked:int,log:string,requests:int,brute:int,scan:int,auto:bool,peak:int}>
     */
    public static function parseOverview(string $output): array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $cols = explode("\t", $line);
            if (count($cols) !== 9 || !self::isValidSiteName($cols[0])) {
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
                'auto' => $cols[7] === '1',
                'peak' => (int) $cols[8],
            ];
        }
        usort($rows, static function (array $a, array $b): int {
            return [$b['brute'] + $b['scan'], $b['requests']] <=> [$a['brute'] + $a['scan'], $a['requests']];
        });

        return $rows;
    }
}
