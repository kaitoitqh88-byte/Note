<?php

declare(strict_types=1);

require_once __DIR__ . '/SiteCloner301.php';

/**
 * Tạo website WordPress mới (trắng) trên aaPanel: tạo script chạy trên VPS và đánh giá VPS nào đủ điều kiện.
 *
 * Lớp này không tự mở kết nối. Phần SSL dùng lại script đã chạy ổn của SiteCloner301. Xem SITE_CREATE.md.
 */
final class SiteCreator
{
    public const JOB_ROOT = '/root/site-tao-moi';
    public const MAX_SITES = 50;
    public const PHP_VERSIONS = ['84', '83', '82', '81'];
    public const MIN_FREE_MB = 5120;
    public const MIN_RAM_MB = 700;
    /** Tải tính trên mỗi nhân CPU; quá mức này thì không đặt thêm site. */
    public const MAX_LOAD_PER_CPU = 1.2;

    /** Script SSL của SiteCloner301 cần một tên miền nguồn; tên miền này không tồn tại và không được dùng tới. */
    private const NO_SOURCE = 'site-moi.invalid';

    public static function parseDomain(string $value): string
    {
        $domain = strtolower(trim($value));
        $domain = rtrim((string) preg_replace('~^https?://~', '', $domain), '/.');
        if (!SiteCloner301::isDomain($domain)) {
            throw new InvalidArgumentException('Tên miền không hợp lệ. Tên miền có dấu phải nhập dạng xn--.');
        }

        return $domain;
    }

    /**
     * VPS có đặt được site mới không. "Trống nhiều nhất" là còn nhiều ổ đĩa nhất trong các VPS không có lý do loại nào.
     * @param array<string,mixed> $info kết quả của buildInspectScript()
     * @return array<int,string> lý do loại, rỗng là dùng được
     */
    public static function blockers(array $info): array
    {
        $reasons = [];
        if ((int) ($info['free_mb'] ?? 0) < self::MIN_FREE_MB) {
            $reasons[] = 'ổ đĩa sắp đầy';
        }
        if ((int) ($info['ram_mb'] ?? 0) < self::MIN_RAM_MB) {
            $reasons[] = 'thiếu RAM';
        }
        if ((float) ($info['load'] ?? 99) > self::MAX_LOAD_PER_CPU * max(1, (int) ($info['cpus'] ?? 1))) {
            $reasons[] = 'CPU đang quá tải';
        }
        if (($info['php'] ?? '') === '') {
            $reasons[] = 'chưa có PHP 8.1 trở lên';
        }

        return array_merge($reasons, array_map('strval', (array) ($info['missing'] ?? [])));
    }

    /**
     * Chỉ đọc: dung lượng, tải, phần mềm, và các tên miền đã có trên VPS chưa.
     * @param array<int,string> $domains
     */
    public static function buildInspectScript(array $domains, array $paths = SiteCloner301::PATHS): string
    {
        $domains = array_values(array_unique(array_map([self::class, 'parseDomain'], $domains)));
        if ($domains === [] || count($domains) > self::MAX_SITES) {
            throw new InvalidArgumentException('Mỗi lượt từ 1 đến ' . self::MAX_SITES . ' tên miền.');
        }

        return self::python(self::COMMON_PY . self::INSPECT_PY, $domains[0], $paths, ['domains' => $domains]);
    }

    /** Tạo site, database, cài WordPress. Chỉ gửi bản băm của mật khẩu lên VPS. */
    public static function buildCreateScript(string $domain, string $password, array $paths = SiteCloner301::PATHS): string
    {
        SiteCloner301::checkPassword($password);

        return self::python(self::COMMON_PY . self::CREATE_PY, $domain, $paths, ['hash' => password_hash($password, PASSWORD_BCRYPT)]);
    }

    public static function buildCsrScript(string $domain, array $paths = SiteCloner301::PATHS): string
    {
        return SiteCloner301::buildCsrScript(self::NO_SOURCE, $domain, ['job_root' => self::JOB_ROOT] + $paths);
    }

    public static function buildSslScript(string $domain, string $certificate, array $paths = SiteCloner301::PATHS): string
    {
        return SiteCloner301::buildSslScript(self::NO_SOURCE, $domain, $certificate, ['job_root' => self::JOB_ROOT] + $paths);
    }

    /** @return array{ok:bool,message:string} */
    public static function judgePage(int $status, string $html, string $domain): array
    {
        return SiteCloner301::judgePage($status, $html, self::NO_SOURCE, $domain);
    }

    private static function python(string $code, string $domain, array $paths, array $extra = []): string
    {
        if (!SiteCloner301::isDomain($domain)) {
            throw new InvalidArgumentException('Tên miền không hợp lệ.');
        }
        $argument = base64_encode((string) json_encode($extra + [
            'domain' => $domain, 'paths' => ['job_root' => self::JOB_ROOT] + $paths, 'versions' => self::PHP_VERSIONS,
        ], JSON_UNESCAPED_SLASHES));

        return "PY=/www/server/panel/pyenv/bin/python3\n"
            . "[ -x \"\$PY\" ] || PY=\$(command -v python3 2>/dev/null)\n"
            . "if [ -z \"\$PY\" ]; then echo '" . SiteCloner301::MARKER . "{\"error\":\"Không tìm thấy python3 trên VPS\"}'; exit 0; fi\n"
            . "\"\$PY\" - '" . $argument . "' <<'WN_PY_EOF'\n" . $code . "\nWN_PY_EOF\n";
    }

    private const COMMON_PY = <<<'PY'
import sys, os, re, json, base64, shutil, sqlite3, subprocess, secrets, string, time, fcntl
A = json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))
D, P = A["domain"], A["paths"]
PANEL, NGINX = P["panel"], P["nginx"]
VHOST = PANEL + "/vhost"
def use(domain):
    global D, DST, JOB, STATE
    D, DST, JOB = domain, P["wwwroot"] + "/" + domain, P["job_root"] + "/" + domain
    STATE = JOB + "/state.json"
use(D)
WP = shutil.which("wp") or "/usr/local/bin/wp"
RESUME = 86400
def emit(d): sys.stdout.write("\n__SC_JSON__" + json.dumps(d, ensure_ascii=False, default=str) + "\n"); sys.stdout.flush()
def fail(m): emit({"error": m}); sys.exit(0)
def read(p):
    try:
        with open(p, encoding="utf-8", errors="replace") as h: return h.read()
    except OSError: return ""
def write(p, t, mode=0o600):
    f = os.open(p + ".tmp", os.O_CREAT | os.O_WRONLY | os.O_TRUNC, mode)
    with os.fdopen(f, "w", encoding="utf-8", newline="\n") as h: h.write(t)
    os.replace(p + ".tmp", p)
def rows(sql, args=()):
    c = sqlite3.connect("file:%s/data/default.db?mode=ro" % PANEL, uri=True, timeout=10)
    try: return list(c.execute(sql, args))
    finally: c.close()
def nginx_ok():
    r = subprocess.run([NGINX, "-t"], stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    lines = [l for l in r.stdout.decode("utf-8", "replace").splitlines() if "[emerg]" in l or "[crit]" in l]
    return r.returncode == 0, " | ".join(lines[:2])
def php():
    for v in A["versions"]:
        if os.access("%s/%s/bin/php" % (P["php_root"], v), os.X_OK): return v
    return ""
def existing():
    found = []
    if rows("SELECT id FROM sites WHERE name=?", (D,)): found.append("site trên aaPanel")
    elif rows("SELECT id FROM domain WHERE name=?", (D,)): found.append("tên miền gắn vào site khác")
    if os.path.lexists(DST): found.append("thư mục " + DST)
    if os.path.exists("%s/nginx/%s.conf" % (VHOST, D)): found.append("vhost nginx")
    return found
def finished():
    # Lượt tạo đã xong trong 24 giờ qua: cho chạy tiếp các bước SSL, DNS mà không tạo lại.
    try: s = json.loads(read(STATE))
    except ValueError: return ""
    return s.get("user", "") if s.get("status") == "done" and time.time() - s.get("at", 0) < RESUME and os.path.exists(DST + "/wp-config.php") else ""

PY;

    private const INSPECT_PY = <<<'PY'
if not os.path.exists(PANEL + "/data/default.db"): fail("VPS chưa cài aaPanel.")
disk = os.statvfs(P["wwwroot"])
memory = re.search(r"MemAvailable:\s+(\d+)", read("/proc/meminfo"))
missing = []
if not os.path.exists(P["mysql_bin"] + "/mysql"): missing.append("chưa có MySQL")
if not os.path.exists(WP): missing.append("chưa có WP-CLI")
if not os.path.exists(NGINX): missing.append("chưa có nginx")
elif not nginx_ok()[0]: missing.append("cấu hình nginx đang lỗi")
sites = {}
for d in A["domains"]:
    use(d); found = existing()
    sites[d] = {"exists": found, "resume": finished() if found else ""}
emit({"free_mb": disk.f_bavail * disk.f_frsize // 1048576, "ram_mb": int(memory.group(1)) // 1024 if memory else 0,
      "load": float(read("/proc/loadavg").split()[1]), "cpus": os.cpu_count() or 1, "sites": rows("SELECT COUNT(*) FROM sites")[0][0],
      "php": php(), "missing": missing, "installed": sites})
PY;

    private const CREATE_PY = <<<'PY'
os.umask(0o022)
for d in (P["job_root"], JOB): os.makedirs(d, exist_ok=True); os.chmod(d, 0o700)
lock = open(JOB + "/lock", "w")
try: fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
except OSError: fail("Đang có lượt tạo %s khác chạy trên VPS. Hãy đợi một phút rồi thử lại." % D)
V, hidden, made = php(), [], False
def clean(t):
    for h in hidden: t = t.replace(h, "***")
    return t
class Stop(Exception): pass
def wp(path, *args, data=None):
    r = subprocess.run(["%s/%s/bin/php" % (P["php_root"], V), "-d", "opcache.jit=0", "-d", "memory_limit=512M", "-d", "disable_functions=", "-d", "display_errors=stderr", WP, "--allow-root",
                        "--skip-plugins", "--skip-themes", "--path=" + path] + list(args), input=(data or "").encode(), stdout=subprocess.PIPE, stderr=subprocess.PIPE, cwd=path)
    if r.returncode: raise Stop("WP-CLI %s lỗi: %s" % (args[0], clean((r.stderr or r.stdout).decode("utf-8", "replace")).strip()[-300:]))
    return r.stdout.decode("utf-8", "replace").strip()
def set_password(user):
    code = "<?php global $wpdb; $u = get_user_by('login', '%s'); if (!$u || !in_array('administrator', $u->roles, true)) { fwrite(STDERR, 'khong thay tai khoan'); exit(1); } " \
           "$wpdb->update($wpdb->users, ['user_pass' => '%s'], ['ID' => $u->ID]); delete_user_meta($u->ID, 'session_tokens'); clean_user_cache($u->ID); " \
           "echo $wpdb->get_var($wpdb->prepare(\"SELECT user_pass FROM $wpdb->users WHERE ID = %%d\", $u->ID)) === '%s' ? 'dung' : 'sai';" % (user, A["hash"], A["hash"])
    if not wp(DST, "eval-file", "-", data=code).endswith("dung"): raise Stop("Chưa đặt được mật khẩu.")
def main():
    global made
    found, user = existing(), finished()
    if found and user:
        set_password(user)
        return {"user": user, "message": "Site đã tạo ở lượt trước, chỉ đặt lại mật khẩu"}
    if found: raise Stop("%s đã tồn tại trên VPS (%s). Công cụ không ghi đè." % (D, ", ".join(found)))
    if not V: raise Stop("VPS chưa có PHP 8.1 trở lên.")
    ok, why = nginx_ok()
    if not ok: raise Stop("Cấu hình nginx đang lỗi: " + why)
    # Tải WordPress trước: mạng lỗi thì chưa có gì được tạo.
    core = JOB + "/core"
    shutil.rmtree(core, ignore_errors=True); os.makedirs(core)
    wp(core, "core", "download")
    os.chdir(PANEL); sys.path[:0] = [PANEL, PANEL + "/class"]
    import public, panelSite
    db, password = re.sub(r"[^a-z0-9]", "_", D)[:9].strip("_") + "_" + secrets.token_hex(3), secrets.token_hex(16)
    hidden.append(password)
    g = public.dict_obj()
    for k, v in {"webname": json.dumps({"domain": D, "domainlist": [], "count": 0}), "path": DST, "type_id": "0", "type": "PHP", "version": V, "port": "80",
                 "ps": D.replace(".", "_"), "ftp": "false", "sql": "true", "datauser": db, "datapassword": password, "codeing": "utf8mb4", "address": "localhost",
                 "project_type": "PHP", "set_ssl": "0", "force_ssl": "0"}.items(): setattr(g, k, v)
    made = True
    r = panelSite.panelSite().AddSite(g)
    if not isinstance(r, dict) or not r.get("siteStatus"): raise Stop("aaPanel không tạo được site: " + clean(str(r.get("msg", r) if isinstance(r, dict) else r))[:300])
    if not r.get("databaseStatus"): raise Stop("aaPanel không tạo được database.")
    if os.path.exists(DST + "/index.html"): os.remove(DST + "/index.html")
    shutil.copytree(core, DST, dirs_exist_ok=True); shutil.rmtree(core, ignore_errors=True)
    wp(DST, "config", "create", "--dbname=" + db, "--dbuser=" + db, "--prompt=dbpass", "--dbcharset=utf8mb4", "--skip-check", data=password + "\n")
    os.chmod(DST + "/wp-config.php", 0o640)
    wp(DST, "config", "set", "WP_CACHE_KEY_SALT", secrets.token_urlsafe(32))
    user = "admin_" + "".join(secrets.choice(string.ascii_lowercase + string.digits) for _ in range(6))
    # Mật khẩu ngẫu nhiên này bị thay ngay bằng bản băm của mật khẩu người dùng nhập.
    wp(DST, "core", "install", "--url=https://" + D, "--title=" + D, "--admin_user=" + user, "--admin_email=admin@" + D, "--prompt=admin_password", "--skip-email",
       data=secrets.token_urlsafe(24) + "\n")
    set_password(user)
    wp(DST, "rewrite", "structure", "/%postname%/")
    rewrite = "%s/rewrite/%s.conf" % (VHOST, D)
    before = read(rewrite)
    write(rewrite, read(PANEL + "/rewrite/nginx/wordpress.conf") or "location / {\n    try_files $uri $uri/ /index.php?$args;\n}\n", 0o644)
    ok, why = nginx_ok()
    if not ok: write(rewrite, before, 0o644); raise Stop("Luật rewrite làm nginx lỗi, đã gỡ ra: " + why)
    subprocess.run(["chown", "-R", "www:www", DST], stderr=subprocess.DEVNULL)
    if os.path.exists(DST + "/.user.ini"): subprocess.run(["chown", "root:root", DST + "/.user.ini"], stderr=subprocess.DEVNULL)
    public.serviceReload()
    write(STATE, json.dumps({"status": "done", "user": user, "at": time.time()}))
    return {"user": user, "message": "WordPress %s, PHP %s, database %s, site ID %s" % (wp(DST, "core", "version"), V, db, r.get("siteId"))}
try: emit(main())
except Exception as e:
    fail((str(e) if isinstance(e, Stop) else "Lỗi khi tạo site: " + clean(repr(e))[:300])
         + (" Site đang dở dang: xóa %s trong aaPanel (kèm thư mục và database) rồi chạy lại." % D if made and not finished() else ""))
PY;
}
