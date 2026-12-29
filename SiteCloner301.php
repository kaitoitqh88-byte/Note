<?php

declare(strict_types=1);

/**
 * Clone một site WordPress sang tên miền mới trên cùng VPS hoặc VPS khác (aaPanel) rồi chuyển 301 các tên miền cũ về site mới.
 *
 * Lớp này chỉ gồm: đọc danh sách công việc, tạo script chạy trên VPS, đọc kết quả. Không tự mở kết nối.
 * Xem SITE_CLONE_301.md để biết từng bước làm gì.
 */
final class SiteCloner301
{
    public const MARKER = '__SC_JSON__';
    public const JOB_ROOT = '/root/site-clone-301';
    public const MAX_DOMAINS = 200;

    /** @var array<string,string> đường dẫn trên VPS; test thay bằng thư mục tạm */
    public const PATHS = [
        'panel' => '/www/server/panel',
        'wwwroot' => '/www/wwwroot',
        'nginx' => '/www/server/nginx/sbin/nginx',
        'mysql_bin' => '/www/server/mysql/bin',
        'php_root' => '/www/server/php',
        'job_root' => self::JOB_ROOT,
        'auth_keys' => '/root/.ssh/authorized_keys',
        'ssh_dir' => '/etc/ssh',
    ];

    public static function isDomain(string $value): bool
    {
        return strlen($value) <= 253
            && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/', $value) === 1;
    }

    /**
     * Đọc danh sách: mỗi dòng một tên miền, site nguồn có "(src)", dòng "301" ngăn cách, tên miền dưới "301" là site mới.
     * @return array{source:string,target:string,redirects:string[],ignored:string[]} redirects gồm cả site nguồn, để sau cùng
     */
    public static function parseTask(string $text): array
    {
        $sources = $before = $after = $ignored = [];
        $seenSeparator = false;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim((string) preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{00A0}]/u', ' ', $line));
            if ($line === '') {
                continue;
            }
            if (preg_match('/^301\s*:?$/', $line) === 1) {
                if ($seenSeparator) {
                    throw new InvalidArgumentException('Danh sách có nhiều hơn một dòng "301". Hãy chạy từng nhóm một.');
                }
                $seenSeparator = true;
                continue;
            }
            $isSource = preg_match('/\(\s*src\s*\)/i', $line) === 1;
            $host = strtolower(trim((string) preg_replace('/\(\s*src\s*\)/i', '', $line)));
            $host = (string) preg_replace('#^https?://#', '', $host);
            $host = rtrim((string) preg_replace('#/.*$#', '', $host), '.');
            if (!self::isDomain($host)) {
                $ignored[] = $line;
                continue;
            }
            if ($isSource) {
                $sources[$host] = true;
            }
            if ($seenSeparator) {
                $after[$host] = true;
            } else {
                $before[$host] = true;
            }
        }
        if (!$seenSeparator) {
            throw new InvalidArgumentException('Thiếu dòng "301" ngăn giữa các tên miền cũ và site mới.');
        }
        if (count($sources) !== 1) {
            throw new InvalidArgumentException($sources === []
                ? 'Chưa đánh dấu site nguồn. Thêm "(src)" sau tên miền nguồn.'
                : 'Có nhiều site nguồn: ' . implode(', ', array_keys($sources)) . '. Chỉ được đánh dấu một.');
        }
        if (count($after) !== 1) {
            throw new InvalidArgumentException($after === []
                ? 'Chưa có site mới. Ghi tên miền mới ở dưới dòng "301".'
                : 'Có ' . count($after) . ' tên miền dưới dòng "301". Mỗi lần chỉ clone sang một site mới.');
        }
        $source = (string) array_key_first($sources);
        $target = (string) array_key_first($after);
        if ($source === $target || isset($before[$target])) {
            throw new InvalidArgumentException('Site mới ' . $target . ' trùng với một tên miền cũ trong danh sách.');
        }
        unset($before[$source]);
        // Site nguồn chuyển sau cùng: nếu có lỗi giữa chừng thì các tên miền cũ vẫn còn nơi để về.
        $redirects = array_map('strval', array_keys($before));
        $redirects[] = $source;
        if (count($redirects) > self::MAX_DOMAINS) {
            throw new InvalidArgumentException('Tối đa ' . self::MAX_DOMAINS . ' tên miền mỗi lần.');
        }

        return ['source' => $source, 'target' => $target, 'redirects' => $redirects, 'ignored' => $ignored];
    }

    /**
     * Các cặp thay thế trong database. Tên miền nguồn dạng gốc (abc.com) chỉ thay khi đứng đầu host,
     * để không đổi nhầm tên miền phụ như m.abc.com.
     * @return array<int, array{0:string,1:string}>
     */
    public static function replacements(string $source, string $target, string $wwwroot = '/www/wwwroot'): array
    {
        if (substr_count($source, '.') > 1) {
            return [[$source, $target]];
        }
        $pairs = [];
        foreach (['//', '\/\/', '%2F%2F'] as $slashes) {
            $pairs[] = [$slashes . 'www.' . $source, $slashes . $target];
            $pairs[] = [$slashes . $source, $slashes . $target];
        }
        $pairs[] = [$wwwroot . '/' . $source, $wwwroot . '/' . $target];

        return $pairs;
    }

    public static function newStamp(): string
    {
        return date('ymd-His') . '-' . bin2hex(random_bytes(3));
    }

    public static function checkStamp(string $stamp): void
    {
        if (preg_match('/^\d{6}-\d{6}-[a-f0-9]{6}$/', $stamp) !== 1) {
            throw new InvalidArgumentException('Mã lượt chạy không hợp lệ.');
        }
    }

    /**
     * $extra['role']: both (cùng VPS) | source | target. Với target cần thêm php, size_mb, host, port của bên nguồn.
     */
    public static function buildInspectScript(string $source, string $target, array $paths = self::PATHS, array $extra = []): string
    {
        return self::python(self::COMMON_PY . self::INSPECT_PY, self::arguments($source, $target, $paths) + $extra + ['role' => 'both']);
    }

    /** Clone sang VPS khác, bước 1 (chạy ở VPS đích): tạo khóa SSH dùng một lần. */
    public static function buildKeyScript(string $source, string $target, string $host, int $port, array $paths = self::PATHS): string
    {
        return self::python(self::COMMON_PY . self::KEY_PY, self::arguments($source, $target, $paths) + ['host' => $host, 'port' => $port]);
    }

    /**
     * Bước 2 (chạy ở VPS nguồn): cho khóa đó chạy đúng một lệnh gửi site, chỉ từ IP của VPS đích, hết hạn sau 6 giờ.
     * @param string[] $ips
     */
    public static function buildGrantScript(string $source, string $target, string $publicKey, array $ips, array $paths = self::PATHS): string
    {
        $publicKey = trim($publicKey);
        if (preg_match('#^ssh-ed25519 [A-Za-z0-9+/=]+$#D', $publicKey) !== 1) {
            throw new InvalidArgumentException('Khóa SSH tạm không hợp lệ.');
        }
        $ips = array_values(array_unique($ips));
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                throw new InvalidArgumentException('IP của VPS đích không hợp lệ.');
            }
        }
        if ($ips === []) {
            throw new InvalidArgumentException('Thiếu IP của VPS đích.');
        }

        return self::python(self::COMMON_PY . self::GRANT_PY, self::arguments($source, $target, $paths) + [
            'public_key' => $publicKey, 'ips' => $ips,
            'send' => base64_encode(self::COMMON_PY . self::SEND_PY),
        ]);
    }

    /** Gỡ khóa tạm ở VPS nguồn khi chưa khởi động được bước clone. */
    public static function buildRevokeScript(string $source, string $target, array $paths = self::PATHS): string
    {
        return self::python(self::COMMON_PY . "revoke()\nemit({\"revoked\": True})\n", self::arguments($source, $target, $paths));
    }

    /** $remote: host, port, host_keys của VPS nguồn khi clone sang VPS khác. Ghi script clone vào VPS rồi chạy nền, để đóng trình duyệt hay đứt SSH không làm hỏng việc giữa chừng. */
    public static function buildStartScript(string $source, string $target, array $paths = self::PATHS, array $remote = []): string
    {
        $arguments = self::arguments($source, $target, $paths) + ['remote' => $remote === [] ? null : $remote];
        $arguments['job'] = base64_encode(self::COMMON_PY . self::CLONE_PY);

        return self::python(self::COMMON_PY . self::START_PY, $arguments);
    }

    public static function buildStatusScript(string $source, string $target, array $paths = self::PATHS): string
    {
        return self::python(self::COMMON_PY . self::STATUS_PY, self::arguments($source, $target, $paths));
    }

    public static function buildCsrScript(string $source, string $target, array $paths = self::PATHS): string
    {
        return self::python(self::COMMON_PY . self::CSR_PY, self::arguments($source, $target, $paths));
    }

    public static function buildSslScript(string $source, string $target, string $certificate, array $paths = self::PATHS): string
    {
        if (strpos($certificate, '-----BEGIN CERTIFICATE-----') === false) {
            throw new InvalidArgumentException('Chứng chỉ nhận từ Cloudflare không hợp lệ.');
        }

        return self::python(
            self::COMMON_PY . self::SSL_PY,
            self::arguments($source, $target, $paths) + ['certificate' => trim($certificate) . "\n"]
        );
    }

    /**
     * Đổi mật khẩu quản trị WordPress của site mới. Chỉ gửi bản băm lên VPS, không gửi mật khẩu.
     * WordPress mọi phiên bản đều nhận bcrypt và tự băm lại theo kiểu của nó khi đăng nhập.
     */
    public static function buildPasswordScript(string $source, string $target, string $password, array $paths = self::PATHS): string
    {
        self::checkPassword($password);

        return self::python(
            self::COMMON_PY . self::PASSWORD_PY,
            self::arguments($source, $target, $paths) + ['hash' => password_hash($password, PASSWORD_BCRYPT)]
        );
    }

    /** Dấu nháy và gạch chéo ngược bị WordPress cũ xử lý khác nhau khi đăng nhập; bcrypt chỉ dùng 72 ký tự đầu. */
    public static function checkPassword(string $password): void
    {
        if (preg_match('/^[!#-&(-\[\]-~]{8,72}$/D', $password) !== 1) {
            throw new InvalidArgumentException('Mật khẩu phải dài 8 đến 72 ký tự, không dấu tiếng Việt, không có khoảng trắng, dấu nháy hoặc dấu \\.');
        }
    }

    /** @return array<string,mixed> */
    public static function parseOutput(string $output): array
    {
        $position = strrpos($output, self::MARKER);
        if ($position === false) {
            throw new RuntimeException('VPS không trả về kết quả hợp lệ: ' . mb_substr(trim($output), -300));
        }
        $line = strtok(substr($output, $position + strlen(self::MARKER)), "\n");
        $data = json_decode((string) $line, true);
        if (!is_array($data)) {
            throw new RuntimeException('Không đọc được kết quả từ VPS.');
        }

        return $data;
    }

    /**
     * Kiểm tra nội dung trang chủ của site mới.
     * @return array{ok:bool,message:string}
     */
    public static function judgePage(int $status, string $html, string $source, string $target): array
    {
        if ($status !== 200) {
            return ['ok' => false, 'message' => 'HTTP ' . $status];
        }
        if (preg_match('/<link[^>]+rel=["\']canonical["\'][^>]*>/i', $html, $tag) === 1
            && preg_match('/href=["\']([^"\']+)/i', $tag[0], $href) === 1) {
            $host = strtolower((string) parse_url($href[1], PHP_URL_HOST));
            if ($host !== $target) {
                return ['ok' => false, 'message' => 'Canonical đang trỏ về ' . ($host !== '' ? $host : $href[1])];
            }
        }
        $left = substr_count(strtolower($html), '//' . $source) + substr_count(strtolower($html), '\/\/' . $source);

        return ['ok' => true, 'message' => 'HTTP 200' . ($left > 0 ? ', còn ' . $left . ' link về site nguồn trong trang' : '')];
    }

    private static function arguments(string $source, string $target, array $paths): array
    {
        if (!self::isDomain($source) || !self::isDomain($target) || $source === $target) {
            throw new InvalidArgumentException('Tên miền nguồn hoặc đích không hợp lệ.');
        }

        return ['source' => $source, 'target' => $target, 'paths' => $paths + self::PATHS,
            'pairs' => self::replacements($source, $target, (string) ($paths['wwwroot'] ?? self::PATHS['wwwroot']))];
    }

    private static function python(string $code, array $arguments): string
    {
        $argument = base64_encode((string) json_encode($arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return "PY=/www/server/panel/pyenv/bin/python3\n"
            . "[ -x \"\$PY\" ] || PY=\$(command -v python3 2>/dev/null)\n"
            . "if [ -z \"\$PY\" ]; then echo '" . self::MARKER . "{\"error\":\"Không tìm thấy python3 trên VPS\"}'; exit 0; fi\n"
            . "\"\$PY\" - '" . $argument . "' <<'SC_PY_EOF'\n" . $code . "\nSC_PY_EOF\n";
    }

    private const COMMON_PY = <<<'PY'
import sys, os, re, json, base64, shutil, sqlite3, subprocess, secrets, time
A = json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))
S, D, P = A["source"], A["target"], A["paths"]
PANEL, ROOT, NGINX = P["panel"], P["wwwroot"], P["nginx"]
VHOST = PANEL + "/vhost"
SRC, DST = ROOT + "/" + S, ROOT + "/" + D
JOB = P["job_root"] + "/" + D
STATE = JOB + "/state.json"
def emit(d):
    sys.stdout.write("\n__SC_JSON__" + json.dumps(d, ensure_ascii=False, default=str) + "\n"); sys.stdout.flush()
def fail(m):
    emit({"error": m}); sys.exit(0)
def read(p, default=""):
    try:
        with open(p, encoding="utf-8", errors="surrogateescape") as h: return h.read()
    except OSError: return default
def write(p, t, mode=0o600):
    f = os.open(p + ".tmp", os.O_CREAT | os.O_WRONLY | os.O_TRUNC, mode)
    with os.fdopen(f, "w", encoding="utf-8", errors="surrogateescape", newline="\n") as h: h.write(t)
    os.replace(p + ".tmp", p)
def rows(sql, args=()):
    c = sqlite3.connect("file:%s/data/default.db?mode=ro" % PANEL, uri=True, timeout=10)
    try: return list(c.execute(sql, args))
    finally: c.close()
def nginx_ok():
    r = subprocess.run([NGINX, "-t"], stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    lines = [l for l in r.stdout.decode("utf-8", "replace").splitlines() if "[emerg]" in l or "[crit]" in l]
    return r.returncode == 0, " | ".join(lines[:2])
CONST = r"""(define\(\s*(['"])%s\2\s*,\s*)(['"])((?:\\.|(?!\3).)*)\3"""
def const(config, name):
    m = re.search(CONST % name, config, re.S)
    return None if not m else re.sub(r"\\(['\"\\])", r"\1", m.group(4))
def php_version(conf):
    m = re.search(r"enable-php-(\d{2,3})", conf)
    return m.group(1) if m else ""
def credentials(user, password):
    path = "/dev/shm/" + secrets.token_hex(12)
    quoted = password.replace("\\", "\\\\").replace('"', '\\"')
    write(path, '[client]\nuser="%s"\npassword="%s"\n%s' % (user, quoted, "socket=/tmp/mysql.sock\n" if os.path.exists("/tmp/mysql.sock") else ""))
    return path
def target_state():
    found = []
    if os.path.lexists(DST): found.append("thư mục " + DST)
    if os.path.exists("%s/nginx/%s.conf" % (VHOST, D)): found.append("vhost nginx")
    if rows("SELECT id FROM sites WHERE name=?", (D,)): found.append("site trên aaPanel")
    if rows("SELECT id FROM domain WHERE name=?", (D,)) and "site trên aaPanel" not in found: found.append("tên miền gắn vào site khác")
    return found
def job_state():
    try: state = json.loads(read(STATE))
    except ValueError: return None
    if state.get("status") == "running":
        cmd = read("/proc/%s/cmdline" % state.get("pid"))
        if "job.py" not in cmd:
            state["status"] = "error"; state["error"] = "Tiến trình clone đã dừng giữa chừng. Xem %s/out.log trên VPS." % JOB
    return state
GATE, MARK = P["job_root"] + "/gui-" + D, "site-clone-301:" + D
def edit_keys(line=""):
    # Thay cả file một lần để không bao giờ để lại authorized_keys dở dang.
    path = os.path.realpath(P["auth_keys"])
    os.makedirs(os.path.dirname(path), mode=0o700, exist_ok=True)
    old = read(path)
    kept = [l for l in old.splitlines() if not l.endswith(" " + MARK)]
    text = "\n".join(kept + ([line] if line else []))
    text += "\n" if text else ""
    if text != old and (line or len(kept) != len(old.splitlines())):
        info = os.stat(path) if os.path.exists(path) else None
        write(path, text, 0o600)
        if info: os.chmod(path, info.st_mode & 0o777); os.chown(path, info.st_uid, info.st_gid)
def revoke():
    edit_keys(); shutil.rmtree(GATE, ignore_errors=True)
def mysql_count(config, table):
    prefix = re.search(r"\$table_prefix\s*=\s*['\"](\w+)['\"]", config)
    f = credentials(const(config, "DB_USER") or "", const(config, "DB_PASSWORD") or "")
    try:
        q = subprocess.run([P["mysql_bin"] + "/mysql", "--defaults-extra-file=" + f, "-N", "-e", "SELECT COUNT(*) FROM `%s%s`" % (prefix.group(1) if prefix else "wp_", table),
                            const(config, "DB_NAME") or ""], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
        return q.stdout.decode().strip()
    finally: os.remove(f)
def source_meta():
    config, extra, ext = read(SRC + "/wp-config.php"), {}, VHOST + "/nginx/extension/" + S
    if os.path.isdir(ext):
        for n in sorted(os.listdir(ext)):
            t = read(ext + "/" + n)
            if n.endswith(".conf") and n != "site_total.conf" and S not in t: extra[n] = t
    f = "%s/rewrite/%s.conf" % (VHOST, S)
    kind = rows("SELECT project_type FROM sites WHERE name=?", (S,))
    return {"config": config, "php": php_version(read("%s/nginx/%s.conf" % (VHOST, S))), "kind": (kind[0][0] if kind else "") or "PHP",
            "rewrite": read(f) if os.path.exists(f) else None, "extra": extra, "index_html": os.path.exists(SRC + "/index.html"),
            "posts": mysql_count(config, "posts")}
SKIP = ["/wp-config.php*", "/.user.ini", "/.htaccess.*", "/.well-known", "/wp-content/ai1wm-backups/*", "/wp-content/updraft/*", "/wp-content/litespeed/*", "/wp-content/cache"]
def dump_command(f, name):
    tool = P["mysql_bin"] + "/mysqldump"
    text = subprocess.run([tool, "--help"], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL).stdout
    return [tool, "--defaults-extra-file=" + f, "--single-transaction", "--no-tablespaces", "--default-character-set=utf8mb4"] \
        + (["--set-gtid-purged=OFF"] if b"set-gtid-purged" in text else []) + [name]
def panel_modules():
    os.chdir(PANEL); sys.path[:0] = [PANEL, PANEL + "/class"]
    import public, panelSite
    return public, panelSite

PY;

    private const INSPECT_PY = <<<'PY'
role, problems, version, size = A["role"], [], A.get("php", ""), A.get("size_mb", 0)
if role != "target":
    site = rows("SELECT id, path, project_type FROM sites WHERE name=?", (S,))
    if not site: problems.append("Không có site %s trên aaPanel của VPS nguồn." % S)
    elif os.path.normpath(site[0][1]) != SRC: problems.append("Site nguồn dùng thư mục khác %s: %s" % (SRC, site[0][1]))
    config = read(SRC + "/wp-config.php")
    if not config: problems.append("Site nguồn không có wp-config.php (chỉ clone được site WordPress).")
    else:
        if not const(config, "DB_NAME") or const(config, "DB_PASSWORD") is None: problems.append("Không đọc được thông tin database trong wp-config.php.")
        if (const(config, "DB_HOST") or "localhost").split(":")[0] not in ("localhost", "127.0.0.1"): problems.append("Database của site nguồn nằm ở máy khác.")
        r = subprocess.run(["du", "-sm", SRC], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
        size = int((r.stdout.split() or [b"0"])[0])
    version = php_version(read("%s/nginx/%s.conf" % (VHOST, S)))
    if not version: problems.append("Không xác định được phiên bản PHP từ vhost của site nguồn.")
if role == "source":
    emit({"problems": problems, "php": version, "size_mb": size}); sys.exit(0)
where = "VPS đích" if role == "target" else "VPS"
if version and not os.path.exists("%s/%s/bin/php" % (P["php_root"], version)): problems.append("%s chưa cài PHP %s như site nguồn. Hãy cài trong aaPanel." % (where, version))
if not shutil.which("wp") and not os.path.exists("/usr/local/bin/wp"): problems.append("%s chưa cài WP-CLI (lệnh wp)." % where)
for tool in (("ssh", "ssh-keygen", "tar") if role == "target" else ("rsync",)):
    if not shutil.which(tool): problems.append("%s chưa cài %s." % (where, tool))
if role == "target":
    import socket
    try: socket.create_connection((A["host"], A["port"]), 8).close()
    except OSError as e: problems.append("VPS đích không kết nối được SSH tới VPS nguồn %s:%s (%s)." % (A["host"], A["port"], e))
ok, why = nginx_ok()
if not ok: problems.append("Cấu hình nginx trên %s đang lỗi, phải sửa trước: %s" % (where, why))
free = shutil.disk_usage(ROOT).free // 1048576
if free < size * 2 + 1024: problems.append("Ổ đĩa %s còn %d MB, cần khoảng %d MB." % (where, free, size * 2 + 1024))
exists, state = target_state(), job_state()
ready = bool(exists) and os.path.exists(DST + "/wp-config.php") and "site trên aaPanel" in exists and (state is None or state.get("status") == "done")
# Bản trước của công cụ có chế độ không chép database; site tạo khi đó không được coi là đã clone xong.
no_data = ready and bool(state) and state.get("mode") == "code"
emit({"no_data": no_data, "problems": problems, "php": version, "size_mb": size, "free_mb": free, "target_exists": exists, "target_ready": ready and not no_data, "job": state})
PY;

    private const START_PY = <<<'PY'
state = job_state()
if state and state.get("status") == "running": emit({"started": False, "job": state}); sys.exit(0)
found = target_state()
if found: fail("Site mới đã tồn tại (%s). Công cụ không ghi đè." % ", ".join(found))
os.makedirs(JOB, exist_ok=True); os.chmod(P["job_root"], 0o700); os.chmod(JOB, 0o700)
write(JOB + "/job.py", base64.b64decode(A["job"]).decode("utf-8"))
arg = base64.b64encode(json.dumps({k: v for k, v in A.items() if k != "job"}).encode()).decode()
R = A.get("remote")
if R: write(JOB + "/known_hosts", "".join("[%s]:%s %s\n" % (R["host"], R["port"], k) + "%s %s\n" % (R["host"], k) for k in R["host_keys"]))
log = os.open(JOB + "/out.log", os.O_CREAT | os.O_WRONLY | os.O_TRUNC, 0o600)
p = subprocess.Popen([sys.executable, JOB + "/job.py", arg], stdin=subprocess.DEVNULL, stdout=log, stderr=log, start_new_session=True)
state = {"status": "running", "pid": p.pid, "step": "Bắt đầu", "log": [], "started_at": int(time.time())}
if not os.path.exists(STATE) or json.loads(read(STATE) or "{}").get("pid") != p.pid: write(STATE, json.dumps(state, ensure_ascii=False))
emit({"started": True, "job": state})
PY;

    private const KEY_PY = <<<'PY'
import socket
state = job_state()
if state and state.get("status") == "running": fail("Đang có lượt clone chạy cho %s. Hãy đợi lượt đó xong." % D)
found = target_state()
if found: fail("Site mới đã tồn tại (%s). Công cụ không ghi đè." % ", ".join(found))
os.makedirs(JOB, exist_ok=True); os.chmod(P["job_root"], 0o700); os.chmod(JOB, 0o700)
key = JOB + "/pull_key"
for f in (key, key + ".pub"):
    if os.path.exists(f): os.remove(f)
r = subprocess.run(["ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-C", "", "-f", key], stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
if r.returncode: fail("Không tạo được khóa SSH tạm: " + r.stdout.decode("utf-8", "replace")[-200:])
c = socket.create_connection((A["host"], A["port"]), 10); ip = c.getsockname()[0]; c.close()
emit({"public_key": " ".join(read(key + ".pub").split()[:2]), "ip": ip})
PY;

    private const GRANT_PY = <<<'PY'
if os.geteuid() != 0: fail("Cần tài khoản root trên VPS nguồn.")
if not os.path.exists(SRC + "/wp-config.php"): fail("Site nguồn không có wp-config.php.")
hosts = [" ".join(read("%s/ssh_host_%s_key.pub" % (P["ssh_dir"], k)).split()[:2]) for k in ("ed25519", "ecdsa", "rsa")]
hosts = [h for h in hosts if h]
if not hosts: fail("Không đọc được khóa máy chủ SSH của VPS nguồn.")
os.makedirs(GATE, exist_ok=True); os.chmod(P["job_root"], 0o700); os.chmod(GATE, 0o700)
write(GATE + "/send.py", base64.b64decode(A["send"]).decode("utf-8"))
arg = base64.b64encode(json.dumps({k: A[k] for k in ("source", "target", "paths")}).encode()).decode()
expiry = time.strftime("%Y%m%d%H%M", time.localtime(time.time() + 6 * 3600))
try:
    edit_keys('restrict,from="%s",expiry-time="%s",command="%s %s/send.py %s" %s %s' % (",".join(A["ips"]), expiry, sys.executable, GATE, arg, A["public_key"], MARK))
except OSError as e:
    shutil.rmtree(GATE, ignore_errors=True); fail("Không ghi được %s trên VPS nguồn: %s" % (P["auth_keys"], e))
emit({"host_keys": hosts})
PY;

    /** Lệnh duy nhất mà khóa tạm được chạy trên VPS nguồn. */
    private const SEND_PY = <<<'PY'
op = os.environ.get("SSH_ORIGINAL_COMMAND", "")
if op == "meta": sys.stdout.write(json.dumps(source_meta()))
elif op == "files":
    r = subprocess.run(["nice", "-n", "10", "tar", "-C", SRC, "--anchored", "--wildcards"] + ["--exclude=." + x for x in SKIP] + ["-cf", "-", "."])
    sys.exit(0 if r.returncode in (0, 1) else 2)  # 1: có file thay đổi trong lúc đọc
elif op == "db":
    config = read(SRC + "/wp-config.php")
    f = credentials(const(config, "DB_USER"), const(config, "DB_PASSWORD"))
    try: code = subprocess.run(["nice", "-n", "10"] + dump_command(f, const(config, "DB_NAME"))).returncode
    finally: os.remove(f)
    sys.exit(code)
elif op == "end": revoke()
else: sys.stderr.write("Lệnh không được phép.\n"); sys.exit(9)
PY;

    private const STATUS_PY = <<<'PY'
state = job_state()
emit({"job": state} if state else {"error": "Chưa có lượt clone nào cho %s trên VPS này." % D})
PY;

    private const CLONE_PY = <<<'PY'
import traceback
state = {"status": "running", "pid": os.getpid(), "step": "", "log": [], "started_at": int(time.time())}
def save(): write(STATE, json.dumps(state, ensure_ascii=False))
def step(m):
    state["step"] = m; state["log"].append(time.strftime("%H:%M:%S ") + m); save(); print(m, flush=True)
def note(m): state["log"].append(time.strftime("%H:%M:%S ") + "  " + m); save(); print("  " + m, flush=True)
class Stop(Exception): pass
created = False
hidden = []
def clean(text):
    for h in hidden: text = text.replace(h, "***")
    return text
R, gate_open = A.get("remote"), bool(A.get("remote"))
def ssh(op):
    return ["ssh", "-F", "/dev/null", "-T", "-i", JOB + "/pull_key", "-o", "IdentitiesOnly=yes", "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=yes",
            "-o", "UserKnownHostsFile=" + JOB + "/known_hosts", "-o", "GlobalKnownHostsFile=/dev/null", "-o", "ConnectTimeout=15", "-o", "ServerAliveInterval=30",
            "-p", str(R["port"]), "root@" + R["host"], op]
def close_gate():
    global gate_open
    if not gate_open: return
    gate_open = False
    r = subprocess.run(ssh("end"), stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    for f in ("pull_key", "pull_key.pub"):
        if os.path.exists(JOB + "/" + f): os.remove(JOB + "/" + f)
    note("Đã gỡ khóa SSH tạm" if r.returncode == 0 else "Chưa gỡ được khóa tạm ở VPS nguồn; khóa đã bị xóa ở VPS đích và tự hết hạn sau 6 giờ")
def main():
    global created
    time.sleep(1)
    step("Kiểm tra lại trước khi tạo")
    found = target_state()
    if found: raise Stop("Site mới đã tồn tại (%s)." % ", ".join(found))
    ok, why = nginx_ok()
    if not ok: raise Stop("Cấu hình nginx đang lỗi: " + why)
    if R:
        step("Kết nối VPS nguồn bằng khóa tạm")
        r = subprocess.run(ssh("meta"), stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        if r.returncode: raise Stop("Không lấy được dữ liệu từ VPS nguồn: " + r.stderr.decode("utf-8", "replace").strip()[-300:])
        meta = json.loads(r.stdout.decode("utf-8"))
    else: meta = source_meta()
    config, version = meta["config"], meta["php"]
    old = {k: const(config, k) for k in ("DB_NAME", "DB_USER", "DB_PASSWORD")}
    if not version or None in old.values(): raise Stop("Không đọc được PHP hoặc database của site nguồn.")
    if not os.path.exists("%s/%s/bin/php" % (P["php_root"], version)): raise Stop("VPS chưa cài PHP %s." % version)
    kind = meta["kind"]

    step("Tạo site và database trên aaPanel")
    public, panelSite = panel_modules()
    db = re.sub(r"[^a-z0-9]", "_", D)[:9].strip("_") + "_" + secrets.token_hex(3)
    password = secrets.token_hex(16); hidden.extend([password, old["DB_PASSWORD"]])
    g = public.dict_obj()
    for k, v in {"webname": json.dumps({"domain": D, "domainlist": [], "count": 0}), "path": DST, "type_id": "0", "type": "PHP", "version": version,
                 "port": "80", "ps": "Clone tu " + S, "ftp": "false", "sql": "true", "datauser": db, "datapassword": password,
                 "codeing": "utf8mb4", "address": "localhost", "project_type": kind, "set_ssl": "0", "force_ssl": "0"}.items(): setattr(g, k, v)
    created = True
    r = panelSite.panelSite().AddSite(g)
    if not isinstance(r, dict) or not r.get("siteStatus"):
        raise Stop("aaPanel không tạo được site: " + clean(str(r.get("msg", r) if isinstance(r, dict) else r))[:300])
    if not r.get("databaseStatus"): raise Stop("aaPanel không tạo được database.")
    note("Site ID %s, database %s, PHP %s" % (r.get("siteId"), db, version))

    step("Chép mã nguồn")
    if R:
        send = subprocess.Popen(ssh("files"), stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=open(JOB + "/files.err", "wb"))
        r = subprocess.run(["tar", "-C", DST, "--no-same-owner", "--exclude=./.user.ini", "-xf", "-"], stdin=send.stdout, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        send.stdout.close(); send.wait()
        if send.returncode or r.returncode: raise Stop("Chép mã nguồn lỗi: " + (read(JOB + "/files.err") + r.stdout.decode("utf-8", "replace"))[-300:])
    else:
        r = subprocess.run(["nice", "-n", "10", "rsync", "-a"] + ["--exclude=" + x for x in SKIP] + [SRC + "/", DST + "/"], stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        if r.returncode not in (0, 24): raise Stop("rsync lỗi: " + r.stdout.decode("utf-8", "replace")[-300:])
    if os.path.exists(DST + "/index.html") and not meta["index_html"]: os.remove(DST + "/index.html")

    step("Tạo wp-config.php riêng (database và khóa bảo mật mới)")
    for k, v in (("DB_NAME", db), ("DB_USER", db), ("DB_PASSWORD", password)) + ((("DB_HOST", "localhost"),) if R else ()):
        config = re.sub(CONST % k, lambda m, v=v: m.group(1) + "'" + v + "'", config, count=1, flags=re.S)
    config = re.sub(CONST % r"(?:(?:AUTH|SECURE_AUTH|LOGGED_IN|NONCE)_(?:KEY|SALT)|WP_CACHE_KEY_SALT)",
                    lambda m: m.group(1) + "'" + secrets.token_urlsafe(48) + "'", config, flags=re.S)
    for a, b in A["pairs"]: config = config.replace(a, b)
    if const(config, "WP_CACHE_KEY_SALT") is None:
        # Không có khóa riêng thì Redis/Memcached dùng chung sẽ lẫn cache giữa site mới và site nguồn.
        config = re.sub(r"<\?php", lambda m: "<?php\ndefine('WP_CACHE_KEY_SALT', '" + secrets.token_urlsafe(32) + "');", config, count=1)
    write(DST + "/wp-config.php", config, 0o640)

    wp = shutil.which("wp") or "/usr/local/bin/wp"
    base = ["%s/%s/bin/php" % (P["php_root"], version), "-d", "opcache.jit=0", "-d", "disable_functions=", "-d", "display_errors=stderr", wp,
            "--allow-root", "--skip-plugins", "--skip-themes", "--path=" + DST]
    def cli(*args):
        r = subprocess.run(base + list(args), stdout=subprocess.PIPE, stderr=subprocess.PIPE, cwd=DST)
        out, err = r.stdout.decode("utf-8", "replace").strip(), r.stderr.decode("utf-8", "replace").strip()
        if r.returncode: raise Stop("WP-CLI %s lỗi: %s" % (args[0], clean(err or out)[-300:]))
        return out
    step("Chép database")
    a, b = credentials(old["DB_USER"], old["DB_PASSWORD"]) if not R else None, credentials(db, password)
    try:
        stream, clean_up = None, None
        if R:
            # Hai VPS có thể khác loại MySQL/MariaDB: chỉ đổi collation mà VPS đích không có, và không đụng dòng dữ liệu.
            q = subprocess.run([P["mysql_bin"] + "/mysql", "--defaults-extra-file=" + b, "-N", "-e", "SHOW COLLATION"], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
            rules = ["1{/999999/d}"] + ["/^INSERT /!s/%s/utf8mb4_unicode_520_ci/g" % x for k, x in
                     ((b"_0900_", "utf8mb4_0900_[a-z_]*"), (b"uca1400", "utf8mb4_uca1400_[a-z_]*")) if k not in q.stdout]
            dump = subprocess.Popen(ssh("db"), stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=open(JOB + "/dump.err", "wb"))
            clean_up = subprocess.Popen(["sed"] + [y for x in rules for y in ("-e", x)], stdin=dump.stdout, stdout=subprocess.PIPE, env=dict(os.environ, LC_ALL="C"))
            dump.stdout.close(); stream = clean_up.stdout
        else:
            dump = subprocess.Popen(dump_command(a, old["DB_NAME"]), stdout=subprocess.PIPE, stderr=open(JOB + "/dump.err", "wb")); stream = dump.stdout
        load = subprocess.run([P["mysql_bin"] + "/mysql", "--defaults-extra-file=" + b, "--default-character-set=utf8mb4", db],
                              stdin=stream, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
        stream.close(); dump.wait()
        if dump.returncode or load.returncode or (clean_up and clean_up.wait()):
            raise Stop("Chép database lỗi: " + clean(read(JOB + "/dump.err") + load.stderr.decode("utf-8", "replace"))[-300:])
    finally:
        for f in (a, b):
            if f: os.remove(f)
    counts = [meta["posts"], mysql_count(config, "posts")]
    if not counts[1].isdigit(): raise Stop("Không đọc được bảng posts ở site mới.")
    note("Số mục nội dung: nguồn %s, site mới %s" % tuple(counts))

    step("Đổi tên miền trong database")
    total = 0
    for x, y in A["pairs"]: total += int((cli("search-replace", x, y, "--all-tables", "--precise", "--format=count").split() or ["0"])[-1])
    note("Đã thay %d chỗ" % total)
    for k in ("home", "siteurl"): cli("option", "update", k, "https://" + D)
    for k in ("cache", "rewrite"):
        try: cli(k, "flush")
        except Stop as e: note("Bỏ qua: " + str(e))

    step("Chép luật rewrite và cấu hình nginx phụ")
    for f in [".htaccess", "robots.txt", "ads.txt", "wp-content/advanced-cache.php"] + [x for x in os.listdir(DST) if re.match(r"sitemap[\w-]*\.xml$", x)]:
        p = DST + "/" + f
        if os.path.isfile(p):
            t = u = read(p)
            for x, y in A["pairs"]: u = u.replace(x, y)
            if u != t: write(p, u, 0o644)
    before = read("%s/rewrite/%s.conf" % (VHOST, D))
    if meta["rewrite"] is not None: write("%s/rewrite/%s.conf" % (VHOST, D), meta["rewrite"].replace(S, D))
    added, ext = [], VHOST + "/nginx/extension/" + D
    for n, t in meta["extra"].items():
        os.makedirs(ext, exist_ok=True)
        if not os.path.exists(ext + "/" + n): write(ext + "/" + n, t); added.append(n)
    ok, why = nginx_ok()
    if not ok and added:
        # Cấu hình phụ có thể cần phần khai báo chung chỉ có ở VPS nguồn.
        for n in added: os.remove(ext + "/" + n)
        note("Không dùng được cấu hình nginx phụ (%s), đã bỏ ra: %s" % (", ".join(added), why))
        ok, why = nginx_ok()
    if not ok:
        write("%s/rewrite/%s.conf" % (VHOST, D), before)
        raise Stop("Luật rewrite làm nginx lỗi, đã gỡ ra: " + why)
    subprocess.run(["chown", "-R", "www:www", DST], stderr=subprocess.DEVNULL)
    if os.path.exists(DST + "/.user.ini"): subprocess.run(["chown", "root:root", DST + "/.user.ini"], stderr=subprocess.DEVNULL)
    subprocess.run([NGINX, "-s", "reload"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    close_gate()
    step("Clone xong"); state["status"] = "done"; save()
try: main()
except BaseException as e:
    print(clean(traceback.format_exc()), flush=True)
    try: close_gate()
    except Exception: pass
    state["status"] = "error"
    state["error"] = (str(e) if isinstance(e, Stop) else "Lỗi ở bước \"%s\": %s" % (state["step"], clean(repr(e))[:300])) \
        + (" Site mới đang dở dang: xóa %s trong aaPanel rồi chạy lại." % D if created else "")
    save()
PY;

    private const PASSWORD_PY = <<<'PY'
state, config = job_state(), read(DST + "/wp-config.php")
if state and state.get("status") == "running": fail("Site mới đang được clone. Hãy đợi xong.")
name = const(config, "DB_NAME")
if not name: fail("Không đọc được wp-config.php của site mới.")
if name == const(read(SRC + "/wp-config.php"), "DB_NAME"): fail("Site mới đang dùng chung database với site nguồn nên không đổi mật khẩu.")
prefix = re.search(r"\$table_prefix\s*=\s*['\"](\w+)['\"]", config)
prefix = prefix.group(1) if prefix else "wp_"
def sql(text):
    f = credentials(const(config, "DB_USER") or "", const(config, "DB_PASSWORD") or "")
    try: r = subprocess.run([P["mysql_bin"] + "/mysql", "--defaults-extra-file=" + f, "--default-character-set=utf8mb4", "-N", "-B", name],
                            input=text.encode(), stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    finally: os.remove(f)
    if r.returncode: fail("Database của site mới báo lỗi: " + r.stderr.decode("utf-8", "replace").strip()[-200:])
    return [l.split("\t") for l in r.stdout.decode("utf-8", "replace").splitlines()]
admins = sql("SELECT u.ID, u.user_login FROM `%susers` u JOIN `%susermeta` m ON m.user_id = u.ID WHERE m.meta_key = '%scapabilities' "
             "AND m.meta_value LIKE '%%\"administrator\"%%' ORDER BY u.ID;" % (prefix, prefix, prefix))
if not admins: fail("Site mới không có tài khoản quản trị nào.")
uid = int(admins[0][0])
done = sql("UPDATE `%susers` SET user_pass = '%s', user_activation_key = '' WHERE ID = %d;\n"
           "DELETE FROM `%susermeta` WHERE user_id = %d AND meta_key = 'session_tokens';\n"
           "SELECT user_pass = BINARY '%s' FROM `%susers` WHERE ID = %d;" % (prefix, A["hash"], uid, prefix, uid, A["hash"], prefix, uid))
if done != [["1"]]: fail("Đã gửi lệnh đổi mật khẩu nhưng kiểm tra lại không khớp.")
version = php_version(read("%s/nginx/%s.conf" % (VHOST, D)))
subprocess.run(["%s/%s/bin/php" % (P["php_root"], version) if version else "php", "-d", "opcache.jit=0", "-d", "disable_functions=", shutil.which("wp") or "/usr/local/bin/wp",
                "--allow-root", "--skip-plugins", "--skip-themes", "--path=" + DST, "cache", "flush"], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
emit({"user": admins[0][1], "others": [a[1] for a in admins[1:]]})
PY;

    private const CSR_PY = <<<'PY'
if not os.path.exists("%s/nginx/%s.conf" % (VHOST, D)): fail("Site mới chưa có trên VPS. Hãy chạy bước clone trước.")
public, panelSite = panel_modules()
g = public.dict_obj(); g.siteName = D
r = panelSite.panelSite().GetSSL(g)
c = (r.get("cert_data") or {}) if isinstance(r, dict) else {}
if isinstance(r, dict) and r.get("status") and r.get("httpTohttps") and "cloudflare" in str(c.get("issuer_O") or "").lower() and D in (c.get("dns") or []):
    emit({"ready": True, "expires": c.get("notAfter")}); sys.exit(0)
os.makedirs(JOB, exist_ok=True); os.chmod(P["job_root"], 0o700); os.chmod(JOB, 0o700); os.umask(0o077)
r = subprocess.run(["openssl", "req", "-new", "-newkey", "rsa:2048", "-nodes", "-subj", "/CN=" + D, "-addext", "subjectAltName=DNS:%s,DNS:*.%s" % (D, D),
                    "-keyout", JOB + "/key.pem"], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
if r.returncode: fail("Không tạo được yêu cầu chứng chỉ: " + r.stderr.decode("utf-8", "replace")[-200:])
emit({"ready": False, "csr": r.stdout.decode()})
PY;

    private const SSL_PY = <<<'PY'
F, C, T = "%s/nginx/%s.conf" % (VHOST, D), "%s/cert/%s" % (VHOST, D), JOB + "/truoc-ssl"
key = read(JOB + "/key.pem")
if not key: fail("Không tìm thấy khóa riêng trên VPS. Hãy chạy lại bước SSL.")
os.umask(0o077); shutil.rmtree(T, ignore_errors=True); os.makedirs(T); shutil.copy2(F, T + "/vhost.conf")
if os.path.isdir(C): shutil.copytree(C, T + "/cert")
public, panelSite = panel_modules()
def back(m):
    shutil.copy2(T + "/vhost.conf", F)
    if os.path.isdir(T + "/cert"): shutil.rmtree(C, ignore_errors=True); shutil.copytree(T + "/cert", C)
    if nginx_ok()[0]: public.serviceReload()
    fail("Lưu SSL lỗi, đã trả lại cấu hình cũ: " + str(m)[:300])
try:
    site = panelSite.panelSite()
    g = public.dict_obj(); g.siteName = D; g.type = "0"; g.key = key; g.csr = A["certificate"]
    r = site.SetSSL(g)
    if not r.get("status"): back(r.get("msg"))
    if not site.IsToHttps(D):
        g = public.dict_obj(); g.siteName = D
        r = site.HttpToHttps(g)
        if not r.get("status"): back(r.get("msg"))
    ok, why = nginx_ok()
    if not ok: back(why)
    public.serviceReload()
    g = public.dict_obj(); g.siteName = D
    r = site.GetSSL(g)
except Exception as e: back(repr(e))
os.remove(JOB + "/key.pem")
time.sleep(2)
q = subprocess.run(["curl", "-sk", "-o", "/dev/null", "-m", "30", "-A", "Mozilla/5.0 Chrome/140", "-w", "%{http_code}", "--resolve", D + ":443:127.0.0.1", "https://" + D + "/"], stdout=subprocess.PIPE)
emit({"force_https": bool(r.get("httpTohttps")), "expires": (r.get("cert_data") or {}).get("notAfter"), "local_status": int(q.stdout.decode() or 0)})
PY;
}
