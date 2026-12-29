<?php

declare(strict_types=1);

/**
 * Logic thuần (không gọi mạng) cho công cụ "Đánh dấu site 301 trên aaPanel".
 *
 * Trên mỗi VPS, script Python (chỉ đọc) liệt kê các site trong CSDL aaPanel, đọc cấu hình chuyển hướng
 * của aaPanel (data/redirect.conf) và gọi thử HTTP trang chủ từng site (đi qua DNS công khai, nên thấy cả
 * 301 đặt trên Cloudflare). Lớp này phân loại kết quả và đề xuất mô tả (cột ps) mới dạng
 * "301" (chỉ ghi mã). Ghi mô tả chỉ đổi cột ps, có sao lưu giá trị cũ trên VPS.
 */
final class RedirectMarker
{
    public const MARKER = '__RM_JSON__';
    public const BACKUP_DIR = '/www/server/panel/data/redirect_marker';
    public const PERMANENT = [301, 308];
    public const TEMPORARY = [302, 307];
    public const MAX_PS_LENGTH = 250;
    /** Nhãn kiểu cũ ở đầu mô tả: [301→host] mô tả hoặc [301->host] mô tả. */
    private const OLD_MARK_PATTERN = '/^\[(30[1278])\s*(?:→|->)\s*([^\]\s]+)\]\s*/u';

    // ---- Nhãn trong mô tả ----
    // Mô tả của site đang chuyển hướng chỉ là mã: "301" (hoặc "302"/"307"/"308" khi bật chuyển hướng tạm).

    /** @return array{code:int,target:string}|null */
    public static function parseMark(string $ps): ?array
    {
        $ps = trim($ps);
        if (preg_match('/^30[1278]$/', $ps)) {
            return ['code' => (int) $ps, 'target' => ''];
        }
        if (preg_match(self::OLD_MARK_PATTERN, $ps, $m)) {
            return ['code' => (int) $m[1], 'target' => $m[2]];
        }

        return null;
    }

    /** Phần mô tả còn lại sau khi bỏ nhãn ("301" → "", "[301→x] abc" → "abc"). */
    public static function stripMark(string $ps): string
    {
        if (preg_match('/^\s*30[1278]\s*$/', $ps)) {
            return '';
        }

        return (string) preg_replace(self::OLD_MARK_PATTERN, '', $ps, 1);
    }

    public static function buildPs(int $code): string
    {
        return (string) $code;
    }

    /** Mô tả mặc định của aaPanel cho site: tên miền thay "." bằng "_". */
    public static function defaultPs(string $name): string
    {
        return str_replace('.', '_', $name);
    }

    /** Mô tả khi gỡ nhãn: phần còn lại của mô tả kiểu cũ, hoặc mô tả mặc định của aaPanel. */
    public static function unmarkedPs(string $ps, string $name): string
    {
        $rest = trim(self::stripMark($ps));

        return $rest !== '' ? mb_substr($rest, 0, self::MAX_PS_LENGTH) : self::defaultPs($name);
    }

    // ---- Host ----

    /** Host trần để so sánh: chữ thường, bỏ www., bỏ dấu chấm cuối. */
    public static function bareHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = rtrim($host, '.');

        return strpos($host, 'www.') === 0 ? substr($host, 4) : $host;
    }

    public static function urlHost(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'http://' . ltrim($url, '/');
        }
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? strtolower(rtrim($host, '.')) : '';
    }

    /** Nhãn đích hiển thị trong mô tả: host (bỏ www.) và đường dẫn nếu không phải trang chủ. */
    public static function targetLabel(string $url): string
    {
        $host = self::urlHost($url);
        if ($host === '' || !preg_match('/^[a-z0-9.-]+$/', $host)) {
            return '';
        }
        $label = self::bareHost($host);
        $path = (string) (parse_url(preg_match('#^[a-z]+://#i', $url) ? $url : 'http://' . $url, PHP_URL_PATH) ?? '');
        $path = rtrim($path, '/');
        if ($path !== '') {
            $label .= mb_substr($path, 0, 60);
        }

        return (string) preg_replace('/[\s\]\[]/u', '', $label);
    }

    // ---- Phân loại ----

    /**
     * Chuyển hướng toàn site được cấu hình trong aaPanel (redirect.conf) cho site này.
     * @return array{code:int,target:string}|null
     */
    public static function panelRedirect(array $entries, string $siteName): ?array
    {
        foreach ($entries as $entry) {
            if (!is_array($entry) || (string) ($entry['sitename'] ?? '') !== $siteName) {
                continue;
            }
            if (empty($entry['type'])) {
                continue; // đang tắt
            }
            $kind = (string) ($entry['domainorpath'] ?? 'domain');
            $path = trim((string) ($entry['redirectpath'] ?? ''));
            if ($kind === 'path' && $path !== '' && $path !== '/') {
                continue; // chỉ chuyển một đường dẫn, không phải cả site
            }
            $target = (string) ($entry['tourl'] ?? '');
            if (self::urlHost($target) === '') {
                continue;
            }
            $code = (int) ($entry['redirecttype'] ?? 301);

            return ['code' => in_array($code, [301, 302, 307, 308], true) ? $code : 301, 'target' => $target];
        }

        return null;
    }

    /**
     * Bước chuyển hướng HTTP đầu tiên rời khỏi các host của site.
     * $hops: [[code, redirect_url, error], ...] theo thứ tự đã gọi.
     * @return array{state:string,code:int,target:string,chain:string}
     *   state: redirect (ra host khác) | none (trả nội dung) | error (không gọi được)
     */
    public static function httpOutcome(array $hops, array $siteHosts): array
    {
        $own = array_map([self::class, 'bareHost'], $siteHosts);
        $chain = [];
        $result = ['state' => 'error', 'code' => 0, 'target' => '', 'chain' => ''];
        foreach ($hops as $hop) {
            $code = (int) ($hop[0] ?? 0);
            $location = (string) ($hop[1] ?? '');
            $error = (string) ($hop[2] ?? '');
            $chain[] = $code > 0 ? (string) $code : ($error !== '' ? 'lỗi' : '000');
            if ($code === 0) {
                continue; // thử bước kế (ví dụ https lỗi thì đã thử http)
            }
            if ($code >= 300 && $code < 400 && $location !== '') {
                $host = self::urlHost($location);
                if ($host !== '' && !in_array(self::bareHost($host), $own, true)) {
                    $result = ['state' => 'redirect', 'code' => $code, 'target' => $location, 'chain' => ''];
                    break;
                }
                continue; // http→https hoặc www trong cùng site
            }
            $result = ['state' => 'none', 'code' => $code, 'target' => '', 'chain' => ''];
            break;
        }
        $result['chain'] = implode(' → ', $chain);

        return $result;
    }

    /**
     * Kế hoạch cho một site.
     * $site: id, name, ps, hosts[], hops[], (redirects của aaPanel truyền riêng).
     * $options: include_temp (đánh dấu cả 302/307), remove_stale (gỡ nhãn site không còn chuyển hướng).
     */
    public static function planSite(array $site, array $panelEntries, array $options = []): array
    {
        $name = (string) ($site['name'] ?? '');
        $ps = (string) ($site['ps'] ?? '');
        $hosts = array_values(array_filter(array_map('strval', (array) ($site['hosts'] ?? [])))) ?: [$name];
        $includeTemp = !empty($options['include_temp']);
        $removeStale = !array_key_exists('remove_stale', $options) || !empty($options['remove_stale']);

        $http = self::httpOutcome((array) ($site['hops'] ?? []), $hosts);
        $panel = self::panelRedirect($panelEntries, $name);
        $sources = [];
        $code = 0;
        $target = '';
        if ($http['state'] === 'redirect') {
            $sources[] = 'HTTP';
            $code = $http['code'];
            $target = $http['target'];
        }
        if ($panel !== null) {
            $sources[] = 'aaPanel';
            if ($code === 0) {
                $code = $panel['code'];
                $target = $panel['target'];
            }
        }

        $state = 'none';
        if ($code > 0) {
            $state = in_array($code, self::PERMANENT, true) || $includeTemp ? 'redirect' : 'temporary';
        } elseif ($http['state'] === 'error') {
            $state = 'error';
        }

        $label = $code > 0 ? self::targetLabel($target) : '';
        $existing = self::parseMark($ps);
        $newPs = $ps;
        $change = 'none';
        if ($state === 'redirect') {
            $newPs = self::buildPs($code);
            if ($newPs !== $ps) {
                $change = $existing === null ? 'add' : 'update';
            }
        } elseif (($state === 'none' || $state === 'temporary') && $existing !== null && $removeStale) {
            $newPs = self::unmarkedPs($ps, $name);
            $change = 'remove';
        }

        return [
            'id' => (int) ($site['id'] ?? 0),
            'name' => $name,
            'ps' => $ps,
            'state' => $state,
            'code' => $code,
            'target' => $target,
            'label' => $label,
            'sources' => $sources,
            'chain' => $http['chain'],
            'http_code' => $http['code'],
            'new_ps' => $newPs,
            'change' => $change,
        ];
    }

    /** Kế hoạch cho cả VPS từ kết quả quét. */
    public static function planScan(array $scan, array $options = []): array
    {
        $entries = (array) ($scan['redirects'] ?? []);
        $rows = [];
        foreach ((array) ($scan['sites'] ?? []) as $site) {
            if (is_array($site)) {
                $rows[] = self::planSite($site, $entries, $options);
            }
        }
        usort($rows, static function (array $a, array $b): int {
            $rank = ['add' => 0, 'update' => 1, 'remove' => 2, 'none' => 3];
            return [$rank[$a['change']], $a['state'] === 'redirect' ? 0 : 1, $a['name']]
                <=> [$rank[$b['change']], $b['state'] === 'redirect' ? 0 : 1, $b['name']];
        });
        $counts = ['sites' => count($rows), 'redirect' => 0, 'temporary' => 0, 'error' => 0, 'changes' => 0];
        foreach ($rows as $row) {
            if (isset($counts[$row['state']])) {
                $counts[$row['state']]++;
            }
            if ($row['change'] !== 'none') {
                $counts['changes']++;
            }
        }

        return ['rows' => $rows, 'counts' => $counts];
    }

    /**
     * Kiểm tra một thay đổi gửi từ trình duyệt trước khi ghi: mô tả mới phải là mã chuyển hướng ("301") hoặc mô tả trả lại khi gỡ nhãn.
     * @return string lỗi ('' = hợp lệ)
     */
    public static function validateChange(array $change): string
    {
        $id = (int) ($change['id'] ?? 0);
        $old = (string) ($change['ps'] ?? '');
        $new = (string) ($change['new_ps'] ?? '');
        if ($id <= 0) {
            return 'ID site không hợp lệ.';
        }
        if ($new === '' || mb_strlen($new) > self::MAX_PS_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $new)) {
            return 'Mô tả mới không hợp lệ.';
        }
        // Đánh dấu: mô tả mới chỉ là mã chuyển hướng.
        if (preg_match('/^30[1278]$/', $new)) {
            return $new !== $old ? '' : 'Mô tả không đổi.';
        }
        // Gỡ nhãn: mô tả cũ phải là nhãn, mô tả mới là phần còn lại hoặc mô tả mặc định của aaPanel.
        if (self::parseMark($old) === null) {
            return 'Mô tả mới không khớp mô tả cũ.';
        }

        return $new === self::unmarkedPs($old, (string) ($change['name'] ?? '')) ? '' : 'Mô tả mới không khớp mô tả cũ.';
    }

    // ---- Script chạy trên VPS ----

    public static function buildScanScript(int $workers = 16, int $timeout = 8): string
    {
        $args = ['workers' => max(1, min(32, $workers)), 'timeout' => max(3, min(20, $timeout))];

        return self::pythonWrapper(self::SCAN_PY, base64_encode((string) json_encode($args)));
    }

    /** $changes: [{id, ps, new_ps}] đã qua validateChange. */
    public static function buildApplyScript(array $changes, string $stamp): string
    {
        if (!preg_match('/^\d{8}-\d{6}$/', $stamp)) {
            throw new InvalidArgumentException('Mốc thời gian không hợp lệ.');
        }
        $items = [];
        foreach ($changes as $change) {
            $items[] = ['id' => (int) $change['id'], 'ps' => (string) $change['ps'], 'new_ps' => (string) $change['new_ps']];
        }
        $args = ['changes' => $items, 'backup' => self::BACKUP_DIR . '/ps-' . $stamp . '.json'];

        return self::pythonWrapper(self::APPLY_PY, base64_encode((string) json_encode($args, JSON_UNESCAPED_UNICODE)));
    }

    /** Đọc dòng __RM_JSON__ cuối cùng do script Python in ra. */
    public static function parseOutput(string $output): array
    {
        $found = null;
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (strpos($line, self::MARKER) === 0) {
                $found = $line;
            }
        }
        if ($found === null) {
            $text = trim((string) preg_replace('/\s+/', ' ', $output));
            return ['error' => 'Không đọc được kết quả từ VPS: ' . mb_substr($text, 0, 300)];
        }
        $data = json_decode(substr($found, strlen(self::MARKER)), true);

        return is_array($data) ? $data : ['error' => 'Kết quả từ VPS không phải JSON hợp lệ.'];
    }

    public static function newStamp(): string
    {
        return date('Ymd-His');
    }

    public static function vpsName(array $vps): string
    {
        // Trường info thường chứa URL đăng nhập aaPanel: không hiển thị.
        foreach (['name', 'info'] as $key) {
            $value = trim((string) ($vps[$key] ?? ''));
            if ($value !== '' && !preg_match('#^[a-z]+://|/#i', $value)) {
                return mb_substr($value, 0, 60);
            }
        }

        return '';
    }

    public static function shellQuote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    private static function pythonWrapper(string $python, string $argument): string
    {
        return "PY=/www/server/panel/pyenv/bin/python3\n"
            . "[ -x \"\$PY\" ] || PY=\$(command -v python3 2>/dev/null)\n"
            . "if [ -z \"\$PY\" ]; then echo '" . self::MARKER . "{\"error\":\"Không tìm thấy python3 trên VPS\"}'; exit 0; fi\n"
            . "\"\$PY\" - " . self::shellQuote($argument) . " <<'RM_PY_EOF'\n" . $python . "\nRM_PY_EOF\n";
    }

    private const SCAN_PY = <<<'PY'
import sys, json, base64, sqlite3, subprocess
from concurrent.futures import ThreadPoolExecutor
try:
    from urllib.parse import urlsplit
except ImportError:
    from urlparse import urlsplit
def emit(d):
    sys.stdout.write("__RM_JSON__" + json.dumps(d, ensure_ascii=False, default=str) + "\n")
args = json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))
def bare(h):
    h = (h or "").strip().lower().rstrip(".")
    return h[4:] if h.startswith("www.") else h
try:
    conn = sqlite3.connect("file:/www/server/panel/data/default.db?mode=ro", uri=True)
    conn.row_factory = sqlite3.Row
    sites = [dict(r) for r in conn.execute("SELECT id, name, ps, status FROM sites")]
    hosts = {}
    for d in conn.execute("SELECT pid, name FROM domain"):
        hosts.setdefault(d["pid"], []).append(d["name"].split(":")[0])
except Exception as e:
    emit({"error": "Không đọc được CSDL aaPanel: %s" % e}); sys.exit(0)
redirects = []
try:
    with open("/www/server/panel/data/redirect.conf") as fh:
        data = json.load(fh)
    if isinstance(data, list):
        redirects = data
except Exception:
    pass
def curl(url):
    try:
        out = subprocess.run(["curl", "-s", "-o", "/dev/null", "-m", str(args["timeout"]),
                              "-A", "Mozilla/5.0 (compatible; RedirectMarker)",
                              "-w", "%{http_code} %{redirect_url}", url],
                             stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=args["timeout"] + 5)
        text = out.stdout.decode("utf-8", "replace").strip()
        code, _, loc = text.partition(" ")
        return [int(code) if code.isdigit() else 0, loc.strip(), "" if out.returncode == 0 else "curl %d" % out.returncode]
    except Exception as e:
        return [0, "", str(e)]
def check(site):
    name = site["name"]
    own = set(bare(h) for h in hosts.get(site["id"], []) + [name])
    hops = []
    url = "https://%s/" % name
    for attempt in range(6):
        hop = curl(url)
        hops.append(hop)
        if hop[0] == 0:
            if attempt == 0:
                url = "http://%s/" % name
                continue
            break
        if 300 <= hop[0] < 400 and hop[1]:
            host = (urlsplit(hop[1]).hostname or "").lower()
            if bare(host) in own:
                url = hop[1]
                continue
        break
    return hops
with ThreadPoolExecutor(max_workers=args["workers"]) as pool:
    results = list(pool.map(check, sites))
out = []
for site, hops in zip(sites, results):
    out.append({"id": site["id"], "name": site["name"], "ps": site["ps"] or "", "status": site["status"],
                "hosts": sorted(set([site["name"]] + hosts.get(site["id"], []))), "hops": hops})
emit({"sites": out, "redirects": redirects})
PY;

    private const APPLY_PY = <<<'PY'
import sys, os, json, base64, sqlite3, time
def emit(d):
    sys.stdout.write("__RM_JSON__" + json.dumps(d, ensure_ascii=False, default=str) + "\n")
args = json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))
DB = "/www/server/panel/data/default.db"
try:
    conn = sqlite3.connect(DB, timeout=15)
    conn.row_factory = sqlite3.Row
except Exception as e:
    emit({"error": "Không mở được CSDL aaPanel: %s" % e}); sys.exit(0)
backup = []
for c in args["changes"]:
    row = conn.execute("SELECT id, name, ps FROM sites WHERE id=?", (c["id"],)).fetchone()
    if row is not None:
        backup.append({"id": row["id"], "name": row["name"], "ps": row["ps"]})
try:
    os.makedirs(os.path.dirname(args["backup"]), mode=0o700, exist_ok=True)
    with open(args["backup"], "w") as fh:
        json.dump({"time": int(time.time()), "sites": backup}, fh, ensure_ascii=False, indent=1)
except Exception as e:
    emit({"error": "Không ghi được bản sao lưu mô tả: %s" % e}); sys.exit(0)
updated, skipped = [], []
try:
    with conn:
        for c in args["changes"]:
            cur = conn.execute("UPDATE sites SET ps=? WHERE id=? AND ps=?", (c["new_ps"], c["id"], c["ps"]))
            if cur.rowcount == 1:
                updated.append(c["id"])
            else:
                skipped.append(c["id"])
except Exception as e:
    emit({"error": "Ghi mô tả thất bại: %s" % e}); sys.exit(0)
emit({"updated": updated, "skipped": skipped, "backup": args["backup"]})
PY;
}
