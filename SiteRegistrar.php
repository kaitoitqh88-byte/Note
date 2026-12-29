<?php

declare(strict_types=1);

/**
 * Logic thuần (không gọi mạng) cho công cụ "Khôi phục site vào aaPanel".
 *
 * Có những thư mục site trong /www/wwwroot vẫn chạy nhờ vhost nginx/apache có sẵn, nhưng không có trong danh sách
 * Website của aaPanel (thường gặp sau khi chuyển site từ VPS khác sang). Script Python (chỉ đọc) liệt kê các thư mục
 * chưa đăng ký cùng vhost trỏ vào chúng. Lớp này phân loại từng thư mục và lập dòng cần thêm vào bảng sites/domain
 * của aaPanel. Đăng ký chỉ thêm dòng vào CSDL aaPanel, không sửa vhost, SSL hay file site, nên site không bị gián đoạn.
 * Mỗi lần đăng ký lưu danh sách ID đã thêm để hoàn tác.
 */
final class SiteRegistrar
{
    public const MARKER = '__SR_JSON__';
    public const WWWROOT = '/www/wwwroot';
    public const BACKUP_DIR = '/www/server/panel/data/site_registrar';
    public const MAX_SITES = 500;
    public const PANEL_DB = '/www/server/panel/data/default.db';
    /** Thư mục không phải site. */
    private const SKIP_DIRS = ['default', 'cgi-bin', 'phpmyadmin', 'lost+found'];
    private const NAME_PATTERN = '/^(?=.{3,253}$)[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/';

    public static function isValidHost(string $host): bool
    {
        return preg_match(self::NAME_PATTERN, $host) === 1 && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /** Mô tả mặc định của aaPanel cho site: tên miền thay "." bằng "_". */
    public static function defaultPs(string $name): string
    {
        return str_replace('.', '_', $name);
    }

    /** Thư mục có nằm trong (hoặc là) đường dẫn gốc không. */
    public static function isWithin(string $root, string $path): bool
    {
        $root = rtrim($root, '/');
        $path = rtrim($path, '/');

        return $root === $path || strpos($root, $path . '/') === 0;
    }

    /**
     * Danh sách tên miền từ server_name/ServerName/ServerAlias của vhost: bỏ tên không hợp lệ, tên trùng, IP và "_".
     * Tên site đứng đầu.
     */
    public static function domainsFrom(string $name, array $serverNames): array
    {
        $out = [$name];
        foreach ($serverNames as $host) {
            $host = strtolower(rtrim(trim((string) $host), '.'));
            if ($host !== '' && self::isValidHost($host) && !in_array($host, $out, true)) {
                $out[] = $host;
            }
        }

        return $out;
    }

    /** Cổng ghi vào bảng domain: cổng HTTP đầu tiên không phải 443 trong listen, mặc định 80. */
    public static function domainPort(array $listens): int
    {
        foreach ($listens as $listen) {
            if (preg_match('/(?:^|:|\s)(\d{2,5})(?:\s|$)/', ' ' . trim((string) $listen) . ' ', $m)) {
                $port = (int) $m[1];
                if ($port !== 443 && $port > 0 && $port <= 65535 && stripos((string) $listen, 'ssl') === false) {
                    return $port;
                }
            }
        }

        return 80;
    }

    /**
     * Phân loại một thư mục chưa đăng ký.
     * $dir: dir, path, wp, has_index, mtime, confs[] (file, server, root, server_names[], listens[], php, ssl).
     * $registered: names[], domains[] (đều chữ thường).
     * state: ready | no_vhost | mismatch | ambiguous | conflict | skip
     */
    public static function planDir(array $dir, array $registered): array
    {
        $name = (string) ($dir['dir'] ?? '');
        $path = (string) ($dir['path'] ?? (self::WWWROOT . '/' . $name));
        $row = [
            'dir' => $name,
            'path' => $path,
            'wp' => !empty($dir['wp']),
            'has_index' => !empty($dir['has_index']),
            'mtime' => (string) ($dir['mtime'] ?? ''),
            'state' => 'ready',
            'reason' => '',
            'name' => '',
            'domains' => [],
            'port' => 80,
            'php' => '',
            'ssl' => false,
            'conf' => '',
            'server' => '',
        ];
        $skip = static function (string $state, string $reason) use (&$row): array {
            $row['state'] = $state;
            $row['reason'] = $reason;

            return $row;
        };

        if ($name === '' || in_array(strtolower($name), self::SKIP_DIRS, true)) {
            return $skip('skip', 'Thư mục mặc định, không phải site.');
        }
        if ($name[0] === '.' || $name[0] === '#' || preg_match('/[\s#]|\.(bak|old|del|disabled)$/i', $name)) {
            return $skip('skip', 'Tên thư mục có dấu hiệu đã tắt hoặc là bản sao lưu.');
        }

        $confs = array_values(array_filter((array) ($dir['confs'] ?? []), 'is_array'));
        $matching = array_values(array_filter($confs, static function (array $c) use ($path): bool {
            return self::isWithin((string) ($c['root'] ?? ''), $path);
        }));
        if ($matching === []) {
            foreach ($confs as $c) {
                if (strcasecmp(self::confName((string) ($c['file'] ?? '')), $name) === 0) {
                    return $skip('mismatch', 'Vhost ' . $c['file'] . ' trỏ tới ' . ($c['root'] ?? '?') . ', không phải thư mục này.');
                }
            }

            return $skip('no_vhost', 'Không có vhost trỏ vào thư mục này: thêm site bằng aaPanel (chọn đúng thư mục).');
        }
        if (count($matching) > 1) {
            $same = array_values(array_filter($matching, static function (array $c) use ($name): bool {
                return strcasecmp(self::confName((string) ($c['file'] ?? '')), $name) === 0;
            }));
            if (count($same) !== 1) {
                $files = implode(', ', array_map(static function (array $c): string { return (string) ($c['file'] ?? ''); }, $matching));
                return $skip('ambiguous', 'Nhiều vhost cùng trỏ vào thư mục: ' . $files . '.');
            }
            $matching = $same;
        }
        $conf = $matching[0];
        $siteName = strtolower(self::confName((string) ($conf['file'] ?? '')));
        $row['conf'] = (string) ($conf['file'] ?? '');
        $row['server'] = (string) ($conf['server'] ?? 'nginx');
        $row['php'] = (string) ($conf['php'] ?? '');
        $row['ssl'] = !empty($conf['ssl']);
        $row['name'] = $siteName;
        if (!self::isValidHost($siteName)) {
            return $skip('skip', 'Tên vhost "' . $siteName . '" không phải tên miền hợp lệ.');
        }

        $names = array_map('strtolower', (array) ($registered['names'] ?? []));
        $taken = array_map('strtolower', (array) ($registered['domains'] ?? []));
        if (in_array($siteName, $names, true)) {
            return $skip('conflict', 'aaPanel đã có site tên ' . $siteName . ' (trỏ thư mục khác).');
        }
        if (in_array($siteName, $taken, true)) {
            return $skip('conflict', 'Tên miền ' . $siteName . ' đã gắn vào site khác trong aaPanel.');
        }
        $domains = self::domainsFrom($siteName, (array) ($conf['server_names'] ?? []));
        $dropped = array_values(array_intersect($domains, $taken));
        $row['domains'] = array_values(array_diff($domains, $taken));
        $row['port'] = self::domainPort((array) ($conf['listens'] ?? []));
        if ($dropped !== []) {
            $row['reason'] = 'Bỏ tên miền đã thuộc site khác: ' . implode(', ', $dropped) . '.';
        }

        return $row;
    }

    /** Kế hoạch cho một VPS từ kết quả quét. */
    public static function planScan(array $scan): array
    {
        $registered = [
            'names' => (array) ($scan['registered']['names'] ?? []),
            'domains' => (array) ($scan['registered']['domains'] ?? []),
        ];
        $rows = [];
        $claimed = [];
        foreach ((array) ($scan['dirs'] ?? []) as $dir) {
            if (!is_array($dir)) {
                continue;
            }
            $row = self::planDir($dir, $registered);
            // Hai thư mục cùng ra một tên site: chỉ giữ thư mục đầu tiên.
            if ($row['state'] === 'ready') {
                if (isset($claimed[$row['name']])) {
                    $row['state'] = 'conflict';
                    $row['reason'] = 'Tên site ' . $row['name'] . ' trùng với thư mục ' . $claimed[$row['name']] . '.';
                } else {
                    $claimed[$row['name']] = $row['dir'];
                }
            }
            $rows[] = $row;
        }
        $rank = ['ready' => 0, 'no_vhost' => 1, 'mismatch' => 2, 'ambiguous' => 3, 'conflict' => 4, 'skip' => 5];
        usort($rows, static function (array $a, array $b) use ($rank): int {
            return [$rank[$a['state']] ?? 9, $a['dir']] <=> [$rank[$b['state']] ?? 9, $b['dir']];
        });
        $counts = ['dirs' => count($rows), 'registered' => (int) ($scan['registered']['count'] ?? count($registered['names']))];
        foreach (array_keys($rank) as $state) {
            $counts[$state] = 0;
        }
        foreach ($rows as $row) {
            $counts[$row['state']]++;
        }

        return ['rows' => $rows, 'counts' => $counts, 'webserver' => (string) ($scan['webserver'] ?? '')];
    }

    /**
     * Chọn các site sẵn sàng theo danh sách thư mục người dùng chọn (kế hoạch lập lại từ lần quét mới, không tin dữ liệu trình duyệt).
     * @return list<array{name:string,path:string,ps:string,port:int,domains:list<string>}>
     */
    public static function selectReady(array $plan, array $dirs): array
    {
        $wanted = array_flip(array_map('strval', $dirs));
        $out = [];
        foreach ((array) ($plan['rows'] ?? []) as $row) {
            if (($row['state'] ?? '') !== 'ready' || !isset($wanted[$row['dir']]) || $row['domains'] === []) {
                continue;
            }
            $out[] = [
                'name' => $row['name'],
                'path' => $row['path'],
                'ps' => self::defaultPs($row['name']),
                'port' => (int) $row['port'],
                'domains' => array_values($row['domains']),
            ];
        }

        return $out;
    }

    public static function isValidDirName(string $dir): bool
    {
        return $dir !== '' && strlen($dir) <= 255 && strpos($dir, '/') === false && $dir !== '.' && $dir !== '..'
            && !preg_match('/[\x00-\x1F\x7F]/', $dir);
    }

    // ---- Script chạy trên VPS ----

    public static function buildScanScript(): string
    {
        $args = ['wwwroot' => self::WWWROOT, 'skip' => self::SKIP_DIRS];

        return self::pythonWrapper(self::SCAN_PY, base64_encode((string) json_encode($args)));
    }

    public static function buildApplyScript(array $sites, string $stamp, string $db = self::PANEL_DB, string $backupDir = self::BACKUP_DIR): string
    {
        self::checkStamp($stamp);
        $args = ['sites' => array_values($sites), 'db' => $db, 'undo' => $backupDir . '/registered-' . $stamp . '.json'];

        return self::pythonWrapper(self::APPLY_PY, base64_encode((string) json_encode($args, JSON_UNESCAPED_UNICODE)));
    }

    public static function buildUndoScript(string $stamp, string $db = self::PANEL_DB, string $backupDir = self::BACKUP_DIR): string
    {
        self::checkStamp($stamp);
        $args = ['db' => $db, 'undo' => $backupDir . '/registered-' . $stamp . '.json'];

        return self::pythonWrapper(self::UNDO_PY, base64_encode((string) json_encode($args)));
    }

    public static function checkStamp(string $stamp): void
    {
        if (!preg_match('/^\d{8}-\d{6}$/', $stamp)) {
            throw new InvalidArgumentException('Mốc thời gian không hợp lệ.');
        }
    }

    /** Đọc dòng __SR_JSON__ cuối cùng do script Python in ra. */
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

    public static function shellQuote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    private static function confName(string $file): string
    {
        return (string) preg_replace('/\.conf$/', '', basename($file));
    }

    public static function pythonWrapper(string $python, string $argument): string
    {
        return "PY=/www/server/panel/pyenv/bin/python3\n"
            . "[ -x \"\$PY\" ] || PY=\$(command -v python3 2>/dev/null)\n"
            . "if [ -z \"\$PY\" ]; then echo '" . self::MARKER . "{\"error\":\"Không tìm thấy python3 trên VPS\"}'; exit 0; fi\n"
            . "\"\$PY\" - " . self::shellQuote($argument) . " <<'SR_PY_EOF'\n" . $python . "\nSR_PY_EOF\n";
    }

    private const SCAN_PY = <<<'PY'
import sys, os, re, json, base64, sqlite3, glob, time, subprocess
def emit(d):
    sys.stdout.write("__SR_JSON__" + json.dumps(d, ensure_ascii=False, default=str) + "\n")
args = json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))
ROOT = args["wwwroot"]
try:
    conn = sqlite3.connect("file:/www/server/panel/data/default.db?mode=ro", uri=True)
    sites = list(conn.execute("SELECT name, path FROM sites"))
    domains = [r[0].split(":")[0].lower() for r in conn.execute("SELECT name FROM domain")]
except Exception as e:
    emit({"error": "Không đọc được CSDL aaPanel: %s" % e}); sys.exit(0)
reg_paths = [os.path.normpath(p or "") for _, p in sites if p]
def registered(path):
    for p in reg_paths:
        if p == path or path.startswith(p + "/") or p.startswith(path + "/"):
            return True
    return False
def read(f):
    try:
        with open(f, "r", errors="replace") as fh:
            return fh.read()
    except Exception:
        return ""
def strip_comments(text):
    return "\n".join(l.split("#", 1)[0] for l in text.splitlines())
confs = []
for f in sorted(glob.glob("/www/server/panel/vhost/nginx/*.conf")):
    t = strip_comments(read(f))
    roots = re.findall(r"^\s*root\s+([^;\s]+)\s*;", t, re.M)
    if not roots:
        continue
    names = []
    for m in re.findall(r"^\s*server_name\s+([^;]+);", t, re.M):
        names += m.split()
    php = re.search(r"enable-php-(\d+)", t)
    confs.append({"file": os.path.basename(f), "server": "nginx", "root": os.path.normpath(roots[0].strip("\"'")),
                  "server_names": names, "listens": re.findall(r"^\s*listen\s+([^;]+);", t, re.M),
                  "php": php.group(1) if php else "", "ssl": bool(re.search(r"^\s*ssl_certificate\s", t, re.M))})
for f in sorted(glob.glob("/www/server/panel/vhost/apache/*.conf")):
    t = strip_comments(read(f))
    roots = re.findall(r"^\s*DocumentRoot\s+\"?([^\"\s]+)", t, re.M)
    if not roots:
        continue
    names = re.findall(r"^\s*ServerName\s+(\S+)", t, re.M)
    for m in re.findall(r"^\s*ServerAlias\s+(.+)$", t, re.M):
        names += m.split()
    php = re.search(r"php-cgi-(\d+)\.sock", t)
    confs.append({"file": os.path.basename(f), "server": "apache", "root": os.path.normpath(roots[0]),
                  "server_names": names, "listens": re.findall(r"<VirtualHost\s+[^>]*:(\d+)>", t),
                  "php": php.group(1) if php else "", "ssl": "SSLCertificateFile" in t})
dirs = []
try:
    entries = sorted(os.listdir(ROOT))
except Exception as e:
    emit({"error": "Không đọc được %s: %s" % (ROOT, e)}); sys.exit(0)
for d in entries:
    path = os.path.join(ROOT, d)
    if not os.path.isdir(path) or os.path.islink(path) or registered(path):
        continue
    related = [c for c in confs if c["root"] == path or c["root"].startswith(path + "/")
               or os.path.splitext(c["file"])[0].lower() == d.lower()]
    has_index = any(os.path.exists(os.path.join(path, i)) for i in ("index.php", "index.html", "index.htm"))
    dirs.append({"dir": d, "path": path, "wp": os.path.exists(os.path.join(path, "wp-config.php")),
                 "has_index": has_index, "mtime": time.strftime("%Y-%m-%d", time.localtime(os.path.getmtime(path))),
                 "confs": related})
web = ""
for name in ("nginx", "httpd"):
    try:
        if subprocess.run(["pgrep", "-x", name], stdout=subprocess.DEVNULL).returncode == 0:
            web = "nginx" if name == "nginx" else "apache"; break
    except Exception:
        pass
emit({"dirs": dirs, "webserver": web,
      "registered": {"count": len(sites), "names": [n.lower() for n, _ in sites if n], "domains": domains}})
PY;

    private const APPLY_PY = <<<'PY'
import sys, os, json, base64, sqlite3, time
def emit(d):
    sys.stdout.write("__SR_JSON__" + json.dumps(d, ensure_ascii=False, default=str) + "\n")
args = json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))
DB = args["db"]
try:
    os.makedirs(os.path.dirname(args["undo"]), mode=0o700, exist_ok=True)
    conn = sqlite3.connect(DB, timeout=30)
except Exception as e:
    emit({"error": "Không mở được CSDL aaPanel: %s" % e}); sys.exit(0)
now = time.strftime("%Y-%m-%d %H:%M:%S")
added, skipped = [], []
try:
    with conn:
        for s in args["sites"]:
            path = os.path.normpath(s["path"])
            if not os.path.isdir(path):
                skipped.append({"name": s["name"], "reason": "thư mục không còn"}); continue
            if conn.execute("SELECT 1 FROM sites WHERE lower(name)=lower(?) OR path=? OR path=?", (s["name"], path, path + "/")).fetchone():
                skipped.append({"name": s["name"], "reason": "đã có trong aaPanel"}); continue
            taken = [d for d in s["domains"] if conn.execute("SELECT 1 FROM domain WHERE lower(name)=lower(?)", (d,)).fetchone()]
            if s["name"] in taken:
                skipped.append({"name": s["name"], "reason": "tên miền đã thuộc site khác"}); continue
            cur = conn.execute("INSERT INTO sites (name, path, status, ps, addtime, type_id, edate, project_type, project_config, service_type, parent_id, rname) "
                               "VALUES (?, ?, '1', ?, ?, 0, '0000-00-00', 'PHP', '{}', '', 0, '')", (s["name"], path, s["ps"], now))
            sid = cur.lastrowid
            dids = []
            for d in s["domains"]:
                if d in taken:
                    continue
                dids.append(conn.execute("INSERT INTO domain (pid, name, port, addtime) VALUES (?, ?, ?, ?)", (sid, d, int(s["port"]), now)).lastrowid)
            added.append({"id": sid, "name": s["name"], "path": path, "domain_ids": dids})
except Exception as e:
    emit({"error": "Ghi CSDL aaPanel thất bại (không có thay đổi nào): %s" % e}); sys.exit(0)
note = ""
try:
    with open(args["undo"], "w") as fh:
        json.dump({"time": now, "sites": added}, fh, ensure_ascii=False, indent=1)
    os.chmod(args["undo"], 0o600)
except Exception as e:
    note = "Không ghi được file hoàn tác: %s" % e
emit({"added": added, "skipped": skipped, "undo": args["undo"], "note": note})
PY;

    private const UNDO_PY = <<<'PY'
import sys, os, json, base64, sqlite3
def emit(d):
    sys.stdout.write("__SR_JSON__" + json.dumps(d, ensure_ascii=False, default=str) + "\n")
args = json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))
try:
    with open(args["undo"]) as fh:
        data = json.load(fh)
except Exception as e:
    emit({"error": "Không đọc được file hoàn tác: %s" % e}); sys.exit(0)
if data.get("undone"):
    emit({"error": "Lần đăng ký này đã được hoàn tác."}); sys.exit(0)
conn = sqlite3.connect(args["db"], timeout=30)
removed, kept = [], []
try:
    with conn:
        for s in data.get("sites", []):
            # Chỉ xoá dòng vẫn đúng như lúc thêm (cùng id, tên, thư mục).
            cur = conn.execute("DELETE FROM sites WHERE id=? AND name=? AND path=?", (s["id"], s["name"], s["path"]))
            if cur.rowcount == 1:
                for did in s.get("domain_ids", []):
                    conn.execute("DELETE FROM domain WHERE id=? AND pid=?", (did, s["id"]))
                removed.append(s["name"])
            else:
                kept.append(s["name"])
except Exception as e:
    emit({"error": "Hoàn tác thất bại (không có thay đổi nào): %s" % e}); sys.exit(0)
data["undone"] = True
try:
    with open(args["undo"], "w") as fh:
        json.dump(data, fh, ensure_ascii=False, indent=1)
except Exception:
    pass
emit({"removed": removed, "kept": kept})
PY;
}
