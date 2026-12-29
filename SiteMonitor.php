<?php

declare(strict_types=1);

require_once __DIR__ . '/CpuMonitor.php';

/**
 * Theo dõi trạng thái các website trên mọi VPS, 5 phút/lần (chạy bằng site_monitor_run.php, xem tại site_monitor.php).
 *
 * Danh sách site đọc từ CSDL aaPanel của từng VPS qua SSH (chỉ đọc). Mỗi lượt gọi trang chủ của từng site như khách truy cập;
 * site không đạt được gọi lại thẳng vào IP VPS để biết lỗi ở VPS hay ở Cloudflare/DNS.
 * Lưu bằng SQLite: trạng thái hiện tại, bộ đếm theo ngày (tính uptime) và các lần sự cố.
 */
final class SiteMonitor
{
    public const INTERVAL_MINUTES = 5;
    public const KEEP_DAYS = 30;

    public const DEFAULT_CONFIG = [
        'enabled' => true,
        'telegram' => true,
        'describe' => false,     // ghi trạng thái vào mô tả site trong aaPanel
        'confirm' => 2,          // số lượt lỗi liên tiếp mới coi là sự cố
        'concurrency' => 200,
        'timeout' => 15,
        'refresh_minutes' => 60, // đọc lại danh sách site trên VPS
        'ignore' => [],          // domain không kiểm tra
        'autodelete' => false,   // tự xoá site mất DNS (site_dns_cleanup.php)
        'delete_days' => 3,      // mất DNS liên tục số ngày này mới xoá
        'delete_per_day' => 100, // số site xoá tối đa mỗi ngày
    ];

    public const STATUS = [
        'up' => ['Hoạt động', 'on'],
        'redirect' => ['Chuyển hướng', 'on'],
        'blocked' => ['Không xác minh được', 'warn'],
        'down' => ['Lỗi', 'err'],
        'dns' => ['Không có DNS', 'err'],
        'new' => ['Chưa kiểm tra', ''],
    ];

    private const PROBLEM = ['down', 'dns'];

    private const LIST_SCRIPT = <<<'PY'
import sqlite3, json
c = sqlite3.connect("file:/www/server/panel/data/default.db?mode=ro", uri=True, timeout=10)
d = {}
for pid, name in c.execute("SELECT pid, name FROM domain ORDER BY id"):
    d.setdefault(pid, []).append(name)
for i, name, status, ps in c.execute("SELECT id, name, status, ps FROM sites"):
    print(json.dumps({"name": name, "status": str(status), "domains": d.get(i, []), "id": i, "ps": ps or ""}))
print("__SM_DONE__")
PY;

    private const TAG_PATTERN = '\[(?:OK|30[0-9]|MẤT DNS|LỖI [^\]]{1,20}|CHƯA RÕ [0-9]{1,3})\]';
    private const TAGS_PER_RUN = 300; // mỗi VPS mỗi lượt, giới hạn độ dài lệnh SSH; phần còn lại ghi ở lượt sau

    // Chỉ đổi cột ps, giữ phần mô tả sau nhãn. Mô tả gốc của site chưa từng có nhãn được sao lưu trước khi ghi.
    private const DESCRIBE_SCRIPT = <<<'PY'
import sys, os, re, json, time, base64, sqlite3
def emit(d):
    print("__SM_TAGS__" + json.dumps(d)); sys.exit(0)
args = json.loads(base64.b64decode("__ARGS__").decode("utf-8"))
tag_re = re.compile("^" + args["pattern"] + r"\s*")
try:
    conn = sqlite3.connect(args["db"], timeout=15, isolation_level=None)
    conn.execute("BEGIN IMMEDIATE")
    done, writes, backup = [], [], []
    for c in args["changes"]:
        row = conn.execute("SELECT ps FROM sites WHERE id=? AND name=?", (c["panel_id"], c["name"])).fetchone()
        if row is None:
            continue
        old = row[0] or ""
        rest = tag_re.sub("", old, count=1)
        if c["tag"] == "[" + rest.strip() + "]":
            new = rest.strip()
        else:
            new = (c["tag"] + " " + rest).strip() if c["tag"] else rest
        if new != old:
            writes.append((new, c["panel_id"]))
            if rest == old:
                backup.append({"id": c["panel_id"], "name": c["name"], "ps": row[0]})
        done.append(c["id"])
    if backup:
        folder = os.path.join(os.path.dirname(args["db"]), "site_monitor")
        if not os.path.isdir(folder):
            os.makedirs(folder, 0o700)
        with open(os.path.join(folder, "ps-%s.json" % time.strftime("%Y%m%d-%H%M%S")), "w") as fh:
            json.dump({"time": int(time.time()), "sites": backup}, fh, indent=1)
    conn.executemany("UPDATE sites SET ps=? WHERE id=?", writes)
    conn.execute("COMMIT")
except Exception as e:
    emit({"error": "Không ghi được mô tả: %s" % e})
emit({"done": done})
PY;

    // ---- Danh sách site ----

    private static function pythonScript(string $code): string
    {
        return 'export PYTHONIOENCODING=utf-8; PY=/www/server/panel/pyenv/bin/python3; [ -x "$PY" ] || PY=$(command -v python3)' . "\n"
            . '"$PY" - <<\'SM_PY\'' . "\n" . $code . "\nSM_PY\n";
    }
    public static function buildListScript(): string
    {
        return self::pythonScript(self::LIST_SCRIPT);
    }

    /** @return array<int,array{domain:string,enabled:bool,panel_id:int,name:string,tag:string}> */
    public static function parseList(string $output): array
    {
        if (strpos($output, '__SM_DONE__') === false) {
            throw new RuntimeException('Không đọc được danh sách site: ' . trim(substr($output, -200)));
        }
        $sites = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $row = json_decode($line, true);
            if (!is_array($row)) {
                continue;
            }
            $domains = array_values(array_filter(array_map([self::class, 'normalizeDomain'], (array) ($row['domains'] ?? []))));
            $name = self::normalizeDomain((string) ($row['name'] ?? ''));
            // Tên site trong aaPanel có thể không phải domain: khi đó dùng domain đầu tiên đã gắn.
            $domain = $name !== '' && ($domains === [] || in_array($name, $domains, true)) ? $name : ($domains[0] ?? '');
            if ($domain !== '') {
                $sites[$domain] = ['domain' => $domain, 'enabled' => (string) ($row['status'] ?? '1') !== '0',
                    'panel_id' => (int) ($row['id'] ?? 0), 'name' => (string) $row['name'], 'tag' => self::currentTag((string) ($row['ps'] ?? ''))];
            }
        }

        return array_values($sites);
    }

    /** Domain ASCII chữ thường; '' nếu không hợp lệ (IP, wildcard, tên không có dấu chấm). */
    public static function normalizeDomain(string $domain): string
    {
        $domain = mb_strtolower(rtrim(trim($domain), '.'), 'UTF-8');
        if (preg_match('/[^\x00-\x7F]/', $domain) === 1 && function_exists('idn_to_ascii')) {
            $domain = (string) idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }

        return preg_match('/^(?=.{4,253}$)([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/', $domain) === 1 ? $domain : '';
    }

    // ---- Kiểm tra HTTP ----

    /**
     * Gọi nhiều URL song song. $targets: [key => ['url' => ..., 'ip' => IP VPS hoặc '']].
     * Có 'ip': nối thẳng tới IP đó, bỏ kiểm tra chứng chỉ (site sau Cloudflare thường dùng chứng chỉ Origin).
     * Chuyển hướng trong cùng site (http/https, www) được đi theo tối đa 4 lần.
     * $progress(số URL đã xong, tổng) được gọi sau mỗi URL.
     */
    public static function fetchAll(array $targets, int $concurrency, int $timeout, ?callable $progress = null): array
    {
        $results = [];
        $queue = [];
        foreach ($targets as $key => $t) {
            $queue[] = ['key' => $key, 'url' => $t['url'], 'ip' => $t['ip'] ?? '', 'hops' => 0, 'ms' => 0];
        }
        $multi = curl_multi_init();
        $active = [];
        while ($queue !== [] || $active !== []) {
            while ($queue !== [] && count($active) < $concurrency) {
                $job = array_shift($queue);
                $job['size'] = 0;
                $job['headers'] = [];
                $ch = curl_init();
                $id = spl_object_id($ch);
                $active[$id] = $job;
                $options = [
                    CURLOPT_URL => $job['url'],
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
                    CURLOPT_TIMEOUT => $timeout,
                    CURLOPT_ENCODING => '',
                    CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; SiteStatusMonitor/1.0)',
                    CURLOPT_HTTPHEADER => ['Accept: text/html,*/*;q=0.8', 'Cache-Control: no-cache'],
                    CURLOPT_FORBID_REUSE => true,
                    CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$active, $id): int {
                        if (strncmp($line, 'HTTP/', 5) === 0) {
                            $active[$id]['headers'] = [];
                        } elseif (strpos($line, ':') !== false) {
                            [$name, $value] = explode(':', $line, 2);
                            $active[$id]['headers'][strtolower(trim($name))] = trim($value);
                        }
                        return strlen($line);
                    },
                    // Chỉ cần biết trang có nội dung: dừng tải sau 32 KB.
                    CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$active, $id): int {
                        $active[$id]['size'] += strlen($data);
                        return $active[$id]['size'] > 32768 ? 0 : strlen($data);
                    },
                ];
                if (is_file(__DIR__ . '/cacert.pem')) {
                    $options[CURLOPT_CAINFO] = __DIR__ . '/cacert.pem';
                }
                if ($job['ip'] !== '') {
                    $options[CURLOPT_CONNECT_TO] = ['::' . $job['ip'] . ':'];
                    $options[CURLOPT_SSL_VERIFYPEER] = false;
                    $options[CURLOPT_SSL_VERIFYHOST] = 0;
                }
                curl_setopt_array($ch, $options);
                curl_multi_add_handle($multi, $ch);
            }
            curl_multi_exec($multi, $running);
            while ($info = curl_multi_info_read($multi)) {
                $ch = $info['handle'];
                $id = spl_object_id($ch);
                $job = $active[$id];
                $errno = (int) $info['result'];
                if ($errno === CURLE_WRITE_ERROR && $job['size'] > 32768) {
                    $errno = 0; // tự dừng vì đã đủ dữ liệu
                }
                $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $job['ms'] += (int) round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
                $location = $code >= 300 && $code < 400 ? (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL) : '';
                $error = $errno === 0 ? '' : (curl_error($ch) ?: (string) curl_strerror($errno));
                curl_multi_remove_handle($multi, $ch);
                curl_close($ch);
                unset($active[$id], $ch, $info);
                if ($errno === 0 && $location !== '' && self::sameSite($job['url'], $location) && $job['hops'] < 4) {
                    $queue[] = ['key' => $job['key'], 'url' => $location, 'ip' => $job['ip'], 'hops' => $job['hops'] + 1, 'ms' => $job['ms']];
                    continue;
                }
                $results[$job['key']] = [
                    'errno' => $errno, 'error' => $error, 'code' => $code, 'ms' => $job['ms'], 'size' => $job['size'],
                    'location' => $location, 'loop' => $location !== '' && self::sameSite($job['url'], $location),
                    'challenge' => stripos($job['headers']['cf-mitigated'] ?? '', 'challenge') !== false,
                ];
                if ($progress !== null) {
                    $progress(count($results), count($targets));
                }
            }
            if ($active !== [] && curl_multi_select($multi, 0.5) === -1) {
                usleep(20000);
            }
        }
        curl_multi_close($multi);

        return $results;
    }

    public static function sameSite(string $a, string $b): bool
    {
        $host = static fn (string $url): string => (string) preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));

        return $host($a) !== '' && $host($a) === $host($b);
    }

    /** Kết quả một lần gọi => ['state', 'reason']. */
    public static function classify(array $r): array
    {
        // Nameserver của domain không trả lời: curl báo hết thời gian ở bước phân giải ("Resolving timed out" hoặc "Could not resolve host").
        if ($r['errno'] === CURLE_COULDNT_RESOLVE_HOST
            || $r['errno'] === CURLE_OPERATION_TIMEDOUT && preg_match('/resolving timed out|could not resolve/i', $r['error']) === 1) {
            return ['state' => 'dns', 'reason' => 'Domain không phân giải được DNS'];
        }
        if ($r['errno'] !== 0) {
            $label = [
                CURLE_COULDNT_CONNECT => 'Không kết nối được', CURLE_OPERATION_TIMEDOUT => 'Quá thời gian chờ',
                CURLE_SSL_CONNECT_ERROR => 'Lỗi SSL', 60 => 'Chứng chỉ SSL không hợp lệ',
                CURLE_GOT_NOTHING => 'Máy chủ không trả dữ liệu', CURLE_RECV_ERROR => 'Kết nối bị ngắt',
            ][$r['errno']] ?? 'Lỗi kết nối';
            return ['state' => 'down', 'reason' => $label . ($r['error'] !== '' ? ': ' . mb_substr($r['error'], 0, 160) : '')];
        }
        $code = $r['code'];
        if ($r['challenge']) {
            return ['state' => 'blocked', 'reason' => 'Cloudflare yêu cầu xác minh trình duyệt'];
        }
        if (!empty($r['loop'])) {
            return ['state' => 'down', 'reason' => 'Chuyển hướng vòng lặp'];
        }
        if ($code >= 300 && $code < 400) {
            return ['state' => 'redirect', 'reason' => '→ ' . (string) parse_url($r['location'], PHP_URL_HOST)];
        }
        if (in_array($code, [401, 403, 429], true)) {
            return ['state' => 'blocked', 'reason' => 'HTTP ' . $code . ' (bị từ chối)'];
        }
        if ($code >= 200 && $code < 300) {
            return $r['size'] === 0
                ? ['state' => 'down', 'reason' => 'Trang trắng (HTTP ' . $code . ', không có nội dung)']
                : ['state' => 'up', 'reason' => ''];
        }

        return ['state' => 'down', 'reason' => 'HTTP ' . $code . ($code >= 520 && $code <= 530 ? ' (Cloudflare không vào được máy chủ gốc)' : '')];
    }

    /** Gộp kết quả gọi công khai với kết quả gọi thẳng vào VPS (null = không gọi). */
    public static function combine(array $public, ?array $origin): array
    {
        $p = self::classify($public);
        $out = $p + ['code' => $public['code'], 'ms' => $public['ms']];
        if ($origin === null) {
            return $out;
        }
        $o = self::classify($origin);
        $originOk = in_array($o['state'], ['up', 'redirect'], true);
        if ($p['state'] === 'blocked') {
            if ($originOk) {
                $out['state'] = $o['state'];
                $out['code'] = $origin['code'];
                $out['reason'] = $p['reason'] . '; gọi thẳng VPS: bình thường';
            } elseif ($o['state'] === 'down' && $origin['code'] >= 400) {
                $out['state'] = 'down';
                $out['code'] = $origin['code'];
                $out['reason'] = $p['reason'] . '; VPS trả ' . $o['reason'];
            }
        } elseif ($p['state'] === 'down') {
            $out['reason'] .= $originOk ? ' · VPS vẫn chạy (lỗi ở Cloudflare/DNS/SSL)' : ' · gọi thẳng VPS: ' . $o['reason'];
        }

        return $out;
    }

    /**
     * Kiểm tra mọi site. $sites: [id => ['domain', 'ip']]. Domain trùng ở nhiều VPS chỉ gọi công khai một lần.
     * Trả về [id => ['state', 'reason', 'code', 'ms']]. $progress(tên bước, đã xong, tổng).
     */
    public static function checkSites(array $sites, int $concurrency, int $timeout, ?callable $progress = null): array
    {
        $step = static fn (string $name): ?callable => $progress === null ? null
            : static function (int $done, int $total) use ($progress, $name): void { $progress($name, $done, $total); };
        $domains = array_values(array_unique(array_column($sites, 'domain')));
        shuffle($domains); // không dồn request vào cùng một VPS
        $targets = [];
        foreach ($domains as $domain) {
            $targets[$domain] = ['url' => 'https://' . $domain . '/'];
        }
        $public = self::fetchAll($targets, $concurrency, $timeout, $step('Bước 2/3: kiểm tra website'));

        // HTTPS không nối được: có thể site chỉ chạy HTTP.
        $retry = [];
        foreach ($public as $domain => $r) {
            if (in_array($r['errno'], [CURLE_COULDNT_CONNECT, CURLE_SSL_CONNECT_ERROR, 60], true)) {
                $retry[$domain] = ['url' => 'http://' . $domain . '/'];
            }
        }
        $httpOnly = [];
        foreach (self::fetchAll($retry, $concurrency, $timeout) as $domain => $r) {
            if (in_array(self::classify($r)['state'], ['up', 'redirect'], true)) {
                $public[$domain] = $r;
                $httpOnly[$domain] = true;
            }
        }

        $origins = [];
        foreach ($sites as $id => $s) {
            if (in_array(self::classify($public[$s['domain']])['state'], ['down', 'blocked'], true)) {
                $origins[$id] = ['url' => 'https://' . $s['domain'] . '/', 'ip' => $s['ip']];
            }
        }
        $order = array_keys($origins);
        shuffle($order);
        $origin = self::fetchAll(array_replace(array_flip($order), $origins), $concurrency, $timeout, $step('Bước 3/3: gọi thẳng VPS các site lỗi'));

        $out = [];
        foreach ($sites as $id => $s) {
            $out[$id] = self::combine($public[$s['domain']], $origin[$id] ?? null);
            if (isset($httpOnly[$s['domain']])) {
                $out[$id]['reason'] = trim($out[$id]['reason'] . ' (chỉ chạy HTTP, HTTPS lỗi)');
            }
        }

        return $out;
    }

    /** Máy chạy công cụ có mạng không? Mất mạng thì mọi site đều "lỗi", phải bỏ lượt. */
    public static function hasInternet(): bool
    {
        $results = self::fetchAll([
            ['url' => 'https://www.cloudflare.com/cdn-cgi/trace'],
            ['url' => 'https://www.google.com/robots.txt'],
        ], 2, 10);
        foreach ($results as $r) {
            if ($r['errno'] === 0 && $r['code'] > 0) {
                return true;
            }
        }

        return false;
    }

    // ---- Đánh giá ----

    public static function isProblem(string $state): bool
    {
        return in_array($state, self::PROBLEM, true);
    }

    /**
     * Cập nhật trạng thái một site. Trả về [event|null, row mới]; event:
     * down = đang chạy tốt rồi hỏng (cảnh báo), change = vẫn hỏng nhưng lỗi khác lần trước (cảnh báo),
     * baseline = hỏng sẵn từ lần đầu thấy (không cảnh báo), recover = đã chạy lại (không cảnh báo).
     * err = lỗi đã biết của site; err_next, err_count = lỗi mới đang chờ đủ số lượt liên tiếp.
     */
    public static function applyResult(array $row, array $result, int $confirm, int $now): array
    {
        $new = $row;
        if (($row['state'] ?? 'new') !== $result['state']) {
            $new['since'] = $now;
        }
        $new['state'] = $result['state'];
        $new['reason'] = $result['reason'];
        $new['code'] = $result['code'];
        $new['ms'] = $result['ms'];
        $new['checked'] = $now;
        $confirmed = (string) ($row['confirmed'] ?? '');
        $event = null;
        if (self::isProblem($result['state'])) {
            $error = self::descriptionTag($result['state'], $result['code'], $result['reason']);
            $new['fails'] = (int) ($row['fails'] ?? 0) + 1;
            if ($new['fails'] === 1) {
                $new['fail_start'] = $now;
            }
            if ($confirmed !== 'bad' && $new['fails'] >= $confirm) {
                $event = $confirmed === 'ok' ? 'down' : 'baseline';
                $new['confirmed'] = 'bad';
                $new['err'] = $error;
            } elseif ($confirmed === 'bad') {
                $known = (string) ($row['err'] ?? '');
                if ($known === '' || $known === $error) {
                    $new['err'] = $error;
                    $new['err_next'] = '';
                    $new['err_count'] = 0;
                } else {
                    $new['err_count'] = ($row['err_next'] ?? '') === $error ? (int) $row['err_count'] + 1 : 1;
                    $new['err_next'] = $error;
                    if ($new['err_count'] >= $confirm) {
                        $event = 'change';
                        $new['err'] = $error;
                        $new['err_next'] = '';
                        $new['err_count'] = 0;
                    }
                }
            }
        } else {
            $new['err'] = $new['err_next'] = '';
            $new['err_count'] = 0;
            $new['fails'] = 0;
            $new['confirmed'] = 'ok';
            if ($confirmed === 'bad') {
                $event = 'recover';
            }
        }

        return [$event, $new];
    }

    /** Một tin nhắn cho cả lượt. Chỉ gồm lỗi mới và lỗi đã đổi: danh sách ['domain', 'ip', 'reason', 'before']. */
    public static function formatMessage(array $down, array $changed, int $limit = 25): string
    {
        $lines = [];
        $add = static function (string $title, array $items, callable $line) use (&$lines, $limit): void {
            if ($items === []) {
                return;
            }
            $lines[] = $title . ' (' . count($items) . ')';
            foreach (array_slice($items, 0, $limit) as $item) {
                $lines[] = '• ' . $line($item);
            }
            if (count($items) > $limit) {
                $lines[] = '… và ' . (count($items) - $limit) . ' site khác';
            }
        };
        $add('🔴 Website lỗi', $down, static fn ($x) => $x['domain'] . ' [' . $x['ip'] . '] ' . mb_substr($x['reason'], 0, 90));
        $add('🟠 Website đổi lỗi', $changed, static fn ($x) => $x['domain'] . ' [' . $x['ip'] . '] ' . mb_substr($x['reason'], 0, 90) . ' (trước: ' . trim($x['before'], '[]') . ')');

        return implode("\n", $lines);
    }

    public static function normalizeConfig(array $input): array
    {
        $c = array_merge(self::DEFAULT_CONFIG, array_intersect_key($input, self::DEFAULT_CONFIG));
        $c['enabled'] = (bool) $c['enabled'];
        $c['telegram'] = (bool) $c['telegram'];
        $c['describe'] = (bool) $c['describe'];
        $c['autodelete'] = (bool) $c['autodelete'];
        $c['delete_days'] = max(1, min(90, (int) $c['delete_days']));
        $c['delete_per_day'] = max(1, min(500, (int) $c['delete_per_day']));
        $c['confirm'] = max(1, min(12, (int) $c['confirm']));
        $c['concurrency'] = max(5, min(300, (int) $c['concurrency']));
        $c['timeout'] = max(5, min(30, (int) $c['timeout']));
        $c['refresh_minutes'] = max(10, min(1440, (int) $c['refresh_minutes']));
        $c['ignore'] = array_values(array_unique(array_filter(array_map([self::class, 'normalizeDomain'], array_map('strval', (array) $c['ignore'])))));

        return $c;
    }

    /** Trình duyệt được khởi chạy lượt tự động mới? Lượt trước (kể cả do lịch hệ thống) phải bắt đầu đủ 5 phút. */
    public static function isDue(int $lastStart, int $now): bool
    {
        return $now - $lastStart >= self::INTERVAL_MINUTES * 60 - 10;
    }

    // ---- Nhãn trạng thái trong mô tả site (cột ps) của aaPanel ----

    /** Nhãn ngắn cho mô tả, ví dụ [OK], [301], [LỖI 522]. '' = không gắn nhãn. Không chứa giờ để chỉ phải ghi khi trạng thái đổi. */
    public static function descriptionTag(string $state, int $code, string $reason): string
    {
        switch ($state) {
            case 'up':
                return '[OK]';
            case 'redirect':
                return '[' . ($code >= 300 && $code < 310 ? $code : 301) . ']';
            case 'blocked':
                return '[CHƯA RÕ ' . $code . ']';
            case 'dns':
                return '[MẤT DNS]';
            case 'down':
                if ($code >= 400) {
                    return '[LỖI ' . $code . ']';
                }
                foreach (['Trang trắng' => 'trang trắng', 'Chuyển hướng vòng lặp' => 'vòng lặp', 'Quá thời gian' => 'timeout', 'Lỗi SSL' => 'SSL', 'Chứng chỉ SSL' => 'SSL'] as $prefix => $label) {
                    if (strncmp($reason, $prefix, strlen($prefix)) === 0) {
                        return '[LỖI ' . $label . ']';
                    }
                }
                return '[LỖI kết nối]';
        }

        return '';
    }

    /** Nhãn đang có trong mô tả. Mô tả chỉ gồm "301" (công cụ 4.18 ghi) coi như đã có nhãn [301]. */
    public static function currentTag(string $ps): string
    {
        $ps = trim($ps);
        if (preg_match('/^30[1278]$/', $ps) === 1) {
            return '[' . $ps . ']';
        }

        return preg_match('/^' . self::TAG_PATTERN . '/u', $ps, $m) === 1 ? $m[0] : '';
    }

    /**
     * Site có nhãn trong mô tả khác trạng thái đã xác nhận: [['id', 'panel_id', 'name', 'tag']]. Tắt tính năng, site bị bỏ qua
     * hoặc đã dừng: nhãn mong muốn là '' (gỡ nhãn cũ). Lỗi chưa đủ số lượt xác nhận thì chưa đổi nhãn.
     */
    public static function pendingTags(PDO $db, string $ip, array $config): array
    {
        $rows = $db->prepare('SELECT * FROM sites WHERE ip = ? AND panel_id > 0 ORDER BY id');
        $rows->execute([$ip]);
        $pending = [];
        foreach ($rows->fetchAll() as $r) {
            $checked = $config['describe'] && (int) $r['enabled'] === 1 && !in_array($r['domain'], $config['ignore'], true);
            if ($checked && ($r['state'] === 'new' || self::isProblem($r['state']) && $r['confirmed'] !== 'bad')) {
                continue;
            }
            $tag = $checked ? self::descriptionTag($r['state'], (int) $r['code'], $r['reason']) : '';
            // Mô tả "301" của công cụ 4.18 không phải nhãn của công cụ này: không gỡ.
            if ($tag !== $r['tag'] && !($tag === '' && preg_match('/^\[30[1278]\]$/', $r['tag']) === 1 && (int) $r['own_tag'] === 0)) {
                $pending[] = ['id' => (int) $r['id'], 'panel_id' => (int) $r['panel_id'], 'name' => $r['name'], 'tag' => $tag];
            }
        }

        return array_slice($pending, 0, self::TAGS_PER_RUN);
    }

    public static function buildDescribeScript(array $changes, string $panelDb = '/www/server/panel/data/default.db'): string
    {
        $args = base64_encode((string) json_encode(['db' => $panelDb, 'pattern' => self::TAG_PATTERN, 'changes' => $changes], JSON_UNESCAPED_UNICODE));

        return self::pythonScript(str_replace('__ARGS__', $args, self::DESCRIBE_SCRIPT));
    }

    /** @return int[] id các site đã có đúng nhãn */
    public static function parseDescribe(string $output): array
    {
        if (preg_match('/^__SM_TAGS__(\{.*\})$/m', $output, $m) !== 1 || !is_array($json = json_decode($m[1], true))) {
            throw new RuntimeException('Ghi mô tả không xong: ' . trim(substr($output, -200)));
        }
        if (isset($json['error'])) {
            throw new RuntimeException((string) $json['error']);
        }

        return array_map('intval', $json['done']);
    }

    /** Ghi nhận nhãn đã ghi xong lên VPS. */
    public static function saveTags(PDO $db, array $changes, array $doneIds): void
    {
        $db->beginTransaction();
        $update = $db->prepare('UPDATE sites SET tag = ?, own_tag = ? WHERE id = ?');
        foreach ($changes as $c) {
            if (in_array($c['id'], $doneIds, true)) {
                $update->execute([$c['tag'], $c['tag'] === '' ? 0 : 1, $c['id']]);
            }
        }
        $db->commit();
    }

    // ---- Tự xoá site mất DNS ----

    /**
     * Site mất DNS liên tục đủ số ngày: đang bật, vừa được kiểm tra, đủ số lần kiểm tra (máy tắt lâu không tính là đủ ngày),
     * và chưa bị bỏ qua/lỗi trong 24 giờ qua. $all: bỏ các điều kiện thời gian này (chạy thử, xoá ngay).
     */
    public static function cleanupCandidates(PDO $db, array $config, int $now, bool $all = false): array
    {
        $query = $db->prepare("SELECT s.* FROM sites s WHERE s.enabled = 1 AND s.state = 'dns' AND s.confirmed = 'bad' AND s.checked >= ?
            AND NOT EXISTS (SELECT 1 FROM cleanup c WHERE c.ip = s.ip AND c.domain = s.domain AND c.time > ?) ORDER BY s.ip, s.domain");
        $query->execute([$now - 1800, $all ? $now + 86400 : $now - 86400]);
        $days = $config['delete_days'];

        return array_values(array_filter($query->fetchAll(), static fn ($r) => !in_array($r['domain'], $config['ignore'], true)
            && ($all || $r['since'] > 0 && $now - $r['since'] >= $days * 86400 && $r['fails'] >= $days * 50)));
    }

    /** Số site còn được xử lý trong đợt này. Chưa xoá thành công lần nào: chỉ 1 site, để kiểm tra trước. */
    public static function cleanupQuota(PDO $db, array $config, int $now): int
    {
        if ((int) $db->query("SELECT COUNT(*) FROM cleanup WHERE result = 'deleted'")->fetchColumn() === 0) {
            return 1;
        }
        $done = $db->prepare("SELECT COUNT(*) FROM cleanup WHERE result = 'deleted' AND time > ?");
        $done->execute([$now - 86400]);

        return max(0, $config['delete_per_day'] - (int) $done->fetchColumn());
    }

    public static function logCleanup(PDO $db, string $ip, string $domain, string $result, string $detail, int $now): void
    {
        $db->prepare('INSERT INTO cleanup (time, ip, domain, result, detail) VALUES (?, ?, ?, ?, ?)')
            ->execute([$now, $ip, $domain, $result, mb_substr($detail, 0, 500)]);
    }

    /** Tình trạng của lần "Xoá ngay" gần nhất cho trang web. */
    public static function cleanupStatus(PDO $db, string $dir): array
    {
        $request = CpuMonitor::readJson($dir . '/cleanup_request.json');
        $rows = $db->prepare('SELECT time, ip, domain, result, detail FROM cleanup WHERE time >= ? ORDER BY id DESC');
        $rows->execute([(int) ($request['start'] ?? PHP_INT_MAX)]);
        $rows = $rows->fetchAll();

        return ['busy' => CpuMonitor::isRunning($dir, 'cleanup.lock'), 'manual' => !empty($request['running']), 'total' => count($request['sites'] ?? []),
            'end' => (int) ($request['end'] ?? 0), 'aborted' => !empty($request['aborted']), 'stopping' => is_file($dir . '/cleanup.stop'),
            'counts' => array_count_values(array_column($rows, 'result')), 'rows' => array_slice($rows, 0, 500)];
    }

    public static function removeSite(PDO $db, int $id): void
    {
        self::deleteSite($db, $id);
    }

    /** [domain => true nếu cả Google và Cloudflare DNS đều trả NXDOMAIN]. SERVFAIL, còn bản ghi hay nameserver: false.
     *  Không hỏi được (mạng, SSL): cũng false, lý do nằm trong $errors[domain]. */
    public static function nxdomain(array $domains, ?array &$errors = null): array
    {
        $errors = [];
        $ca = self::caBundle();
        $gone = array_fill_keys($domains, true);
        $queue = [];
        foreach ($domains as $domain) {
            $queue[] = [$domain, 'https://dns.google/resolve?type=A&name=' . rawurlencode($domain)];
            $queue[] = [$domain, 'https://cloudflare-dns.com/dns-query?type=A&name=' . rawurlencode($domain)];
        }
        foreach (array_chunk($queue, 40) as $chunk) {
            $multi = curl_multi_init();
            $handles = [];
            foreach ($chunk as [$domain, $url]) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ['accept: application/dns-json']]
                    + ($ca !== '' ? [CURLOPT_CAINFO => $ca] : []));
                curl_multi_add_handle($multi, $ch);
                $handles[] = [$domain, $ch];
            }
            do {
                curl_multi_exec($multi, $active);
                if ($active) {
                    curl_multi_select($multi, 0.5);
                }
            } while ($active);
            // Chỉ curl_multi_info_read mới cho mã lỗi của từng handle.
            $codes = [];
            while ($info = curl_multi_info_read($multi)) {
                $codes[spl_object_id($info['handle'])] = $info['result'];
            }
            foreach ($handles as [$domain, $ch]) {
                $code = $codes[spl_object_id($ch)] ?? 0;
                $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                if ($code !== 0 || $http !== 200) {
                    $errors[$domain] = $code !== 0 ? (string) curl_strerror($code) : 'HTTP ' . $http;
                }
                if (!self::isNxdomain((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) curl_multi_getcontent($ch))) {
                    $gone[$domain] = false;
                }
                curl_multi_remove_handle($multi, $ch);
            }
            curl_multi_close($multi);
        }

        return $gone;
    }

    /** File chứng chỉ gốc cho curl; '' = để curl tự lo. PHP của Apache trong WAMP không đặt curl.cainfo như PHP dòng lệnh. */
    public static function caBundle(): string
    {
        if ((string) ini_get('curl.cainfo') !== '') {
            return '';
        }
        $php = CpuMonitor::phpCli('');
        foreach ([__DIR__ . '/cacert.pem', (string) ini_get('openssl.cafile'), $php !== '' ? dirname($php) . '/extras/ssl/cacert.pem' : ''] as $file) {
            if ($file !== '' && is_file($file)) {
                return $file;
            }
        }

        return '';
    }

    public static function isNxdomain(int $httpCode, string $body): bool
    {
        $json = json_decode($body, true);

        return $httpCode === 200 && is_array($json) && ($json['Status'] ?? null) === 3 && empty($json['Answer']);
    }

    // ---- Lưu trữ ----
    public static function storageDir(): string
    {
        $custom = getenv('SITE_MONITOR_DATA_DIR');

        return is_string($custom) && $custom !== '' ? $custom : __DIR__ . '/data/site_monitor';
    }

    public static function loadConfig(string $dir): array
    {
        return self::normalizeConfig(CpuMonitor::readJson($dir . '/config.json'));
    }

    public static function openDb(string $dir): PDO
    {
        CpuMonitor::ensureStorage($dir);
        $db = new PDO('sqlite:' . $dir . '/site_monitor.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA busy_timeout=10000');
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('CREATE TABLE IF NOT EXISTS sites (
            id INTEGER PRIMARY KEY, ip TEXT NOT NULL, domain TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1,
            state TEXT NOT NULL DEFAULT "new", reason TEXT NOT NULL DEFAULT "", code INTEGER NOT NULL DEFAULT 0, ms INTEGER NOT NULL DEFAULT 0,
            checked INTEGER NOT NULL DEFAULT 0, since INTEGER NOT NULL DEFAULT 0, fails INTEGER NOT NULL DEFAULT 0,
            fail_start INTEGER NOT NULL DEFAULT 0, confirmed TEXT NOT NULL DEFAULT "", UNIQUE (ip, domain))');
        $columns = array_column($db->query('PRAGMA table_info(sites)')->fetchAll(), 'name');
        foreach (['panel_id' => 'INTEGER NOT NULL DEFAULT 0', 'name' => 'TEXT NOT NULL DEFAULT ""', 'tag' => 'TEXT NOT NULL DEFAULT ""', 'own_tag' => 'INTEGER NOT NULL DEFAULT 0',
            'err' => 'TEXT NOT NULL DEFAULT ""', 'err_next' => 'TEXT NOT NULL DEFAULT ""', 'err_count' => 'INTEGER NOT NULL DEFAULT 0'] as $column => $type) {
            if (!in_array($column, $columns, true)) {
                $db->exec('ALTER TABLE sites ADD COLUMN ' . $column . ' ' . $type);
            }
        }
        $db->exec('CREATE TABLE IF NOT EXISTS daily (
            site_id INTEGER NOT NULL, day TEXT NOT NULL, checks INTEGER NOT NULL, bad INTEGER NOT NULL, PRIMARY KEY (site_id, day)) WITHOUT ROWID');
        $db->exec('CREATE TABLE IF NOT EXISTS incidents (
            id INTEGER PRIMARY KEY, site_id INTEGER NOT NULL, start INTEGER NOT NULL, end INTEGER NOT NULL DEFAULT 0,
            alerted INTEGER NOT NULL, reason TEXT NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS incidents_site ON incidents (site_id, end)');
        $db->exec('CREATE TABLE IF NOT EXISTS cleanup (id INTEGER PRIMARY KEY, time INTEGER NOT NULL, ip TEXT NOT NULL, domain TEXT NOT NULL,
            result TEXT NOT NULL, detail TEXT NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS vps (ip TEXT PRIMARY KEY, listed INTEGER NOT NULL DEFAULT 0, error TEXT NOT NULL DEFAULT "")');

        return $db;
    }

    /** Ghi danh sách site mới của một VPS; site không còn trong aaPanel bị xoá cùng lịch sử. */
    public static function saveList(PDO $db, string $ip, array $sites, int $now): void
    {
        $db->beginTransaction();
        $insert = $db->prepare('INSERT INTO sites (ip, domain, enabled, panel_id, name, tag) VALUES (?, ?, ?, ?, ?, ?)
            ON CONFLICT (ip, domain) DO UPDATE SET enabled = excluded.enabled, panel_id = excluded.panel_id, name = excluded.name, tag = excluded.tag');
        $keep = [];
        foreach ($sites as $s) {
            $insert->execute([$ip, $s['domain'], $s['enabled'] ? 1 : 0, $s['panel_id'] ?? 0, $s['name'] ?? '', $s['tag'] ?? '']);
            $keep[$s['domain']] = true;
        }
        $existing = $db->prepare('SELECT id, domain FROM sites WHERE ip = ?');
        $existing->execute([$ip]);
        foreach ($existing->fetchAll() as $row) {
            if (!isset($keep[$row['domain']])) {
                self::deleteSite($db, (int) $row['id']);
            }
        }
        $db->prepare('INSERT OR REPLACE INTO vps (ip, listed, error) VALUES (?, ?, "")')->execute([$ip, $now]);
        $db->commit();
    }

    /** Không đọc được danh sách: giữ danh sách cũ, chỉ ghi lỗi. */
    public static function saveListError(PDO $db, string $ip, string $error): void
    {
        $db->prepare('INSERT INTO vps (ip, error) VALUES (?, ?) ON CONFLICT (ip) DO UPDATE SET error = excluded.error')
            ->execute([$ip, mb_substr($error, 0, 300)]);
    }

    /** Bỏ các VPS không còn trong vps.json. */
    public static function dropMissingVps(PDO $db, array $ips): void
    {
        foreach ($db->query('SELECT ip FROM vps')->fetchAll(PDO::FETCH_COLUMN) as $ip) {
            if (in_array($ip, $ips, true)) {
                continue;
            }
            $db->beginTransaction();
            $ids = $db->prepare('SELECT id FROM sites WHERE ip = ?');
            $ids->execute([$ip]);
            foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
                self::deleteSite($db, (int) $id);
            }
            $db->prepare('DELETE FROM vps WHERE ip = ?')->execute([$ip]);
            $db->commit();
        }
    }

    private static function deleteSite(PDO $db, int $id): void
    {
        foreach (['DELETE FROM sites WHERE id = ?', 'DELETE FROM daily WHERE site_id = ?', 'DELETE FROM incidents WHERE site_id = ?'] as $sql) {
            $db->prepare($sql)->execute([$id]);
        }
    }

    /** Lưu kết quả một lượt; trả về ['down' => [...], 'changed' => [...]] để cảnh báo, 'recovered' => số site đã chạy lại. */
    public static function saveResults(PDO $db, array $rows, array $results, int $confirm, int $now): array
    {
        $alerts = ['down' => [], 'changed' => [], 'recovered' => 0];
        $update = $db->prepare('UPDATE sites SET state=?, reason=?, code=?, ms=?, checked=?, since=?, fails=?, fail_start=?, confirmed=?, err=?, err_next=?, err_count=? WHERE id=?');
        $daily = $db->prepare('INSERT INTO daily (site_id, day, checks, bad) VALUES (?, ?, 1, ?)
            ON CONFLICT (site_id, day) DO UPDATE SET checks = checks + 1, bad = bad + excluded.bad');
        $open = $db->prepare('INSERT INTO incidents (site_id, start, alerted, reason) VALUES (?, ?, ?, ?)');
        $find = $db->prepare('SELECT alerted FROM incidents WHERE site_id = ? AND end = 0 ORDER BY id DESC LIMIT 1');
        $change = $db->prepare('UPDATE incidents SET alerted = 1, reason = ? WHERE site_id = ? AND end = 0');
        $close = $db->prepare('UPDATE incidents SET end = ? WHERE site_id = ? AND end = 0');
        $day = date('Y-m-d', $now);
        $db->beginTransaction();
        foreach ($results as $id => $result) {
            [$event, $r] = self::applyResult($rows[$id], $result, $confirm, $now);
            $update->execute([$r['state'], $r['reason'], $r['code'], $r['ms'], $r['checked'], $r['since'], $r['fails'], $r['fail_start'], $r['confirmed'],
                $r['err'], $r['err_next'], $r['err_count'], $id]);
            $daily->execute([$id, $day, self::isProblem($r['state']) ? 1 : 0]);
            $item = ['domain' => $r['domain'], 'ip' => $r['ip'], 'reason' => $r['reason'], 'before' => $rows[$id]['err']];
            if ($event === 'down' || $event === 'baseline') {
                $open->execute([$id, $r['fail_start'], $event === 'down' ? 1 : 0, $r['reason']]);
                if ($event === 'down') {
                    $alerts['down'][] = $item;
                }
            } elseif ($event === 'change') {
                $change->execute([$r['reason'], $id]);
                $alerts['changed'][] = $item;
            } elseif ($event === 'recover') {
                $find->execute([$id]);
                $incident = $find->fetch();
                $close->execute([$now, $id]);
                if ($incident && (int) $incident['alerted'] === 1) {
                    $alerts['recovered']++;
                }
            }
        }
        $db->prepare('DELETE FROM daily WHERE day < ?')->execute([date('Y-m-d', $now - self::KEEP_DAYS * 86400)]);
        $db->prepare('DELETE FROM incidents WHERE end > 0 AND end < ?')->execute([$now - self::KEEP_DAYS * 86400]);
        $db->commit();

        return $alerts;
    }

    /** Dữ liệu cho trang: site kèm uptime 7 ngày, sự cố gần đây, trạng thái đọc danh sách của VPS. */
    public static function dashboard(PDO $db, int $now): array
    {
        $sites = $db->prepare('SELECT s.id, s.ip, s.domain, s.enabled, s.state, s.reason, s.code, s.ms, s.checked, s.since, s.confirmed,
                SUM(d.checks) AS checks, SUM(d.bad) AS bad
            FROM sites s LEFT JOIN daily d ON d.site_id = s.id AND d.day >= ? GROUP BY s.id ORDER BY s.domain, s.ip');
        $sites->execute([date('Y-m-d', $now - 6 * 86400)]);
        $list = [];
        foreach ($sites->fetchAll() as $s) {
            $checks = (int) $s['checks'];
            $list[] = [
                'ip' => $s['ip'], 'domain' => $s['domain'], 'enabled' => (int) $s['enabled'], 'state' => $s['state'], 'reason' => $s['reason'],
                'code' => (int) $s['code'], 'ms' => (int) $s['ms'], 'checked' => (int) $s['checked'], 'since' => (int) $s['since'],
                'uptime' => $checks > 0 ? floor(($checks - (int) $s['bad']) / $checks * 10000) / 100 : null,
            ];
        }
        $incidents = $db->query('SELECT i.start, i.end, i.reason, s.domain, s.ip FROM incidents i JOIN sites s ON s.id = i.site_id
            WHERE i.alerted = 1 ORDER BY i.start DESC, i.id DESC LIMIT 50')->fetchAll();

        return ['sites' => $list, 'incidents' => $incidents, 'vps' => $db->query('SELECT ip, listed, error FROM vps ORDER BY ip')->fetchAll()];
    }
}
