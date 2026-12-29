<?php

declare(strict_types=1);

require_once __DIR__ . '/SiteRegistrar.php';

/**
 * Đưa wp-config.php của các site WordPress trong danh sách Website (không phải
 * WP Toolkit) về dạng DB_USER = DB_NAME, mỗi site một user MySQL riêng, và ghi
 * đúng mật khẩu vào mục Database của aaPanel.
 *
 * Hai trường hợp, quyết định trên VPS:
 *  - sync:   DB_USER đã = DB_NAME và đăng nhập được -> không đụng MySQL/wp-config,
 *            chỉ thêm database vào aaPanel hoặc sửa mật khẩu aaPanel lưu cho khớp.
 *  - create: DB_USER khác DB_NAME -> tạo user MySQL tên DB_NAME (localhost và
 *            127.0.0.1) với mật khẩu ngẫu nhiên, cấp quyền trên đúng database đó,
 *            sửa DB_USER/DB_PASSWORD trong wp-config, ghi vào aaPanel.
 *
 * Mật khẩu (kể cả root MySQL của aaPanel) chỉ được đọc và dùng trên VPS, không
 * trả về trình duyệt. Mọi thay đổi được ghi vào file hoàn tác.
 */
final class WpDbCredentialFixer
{
    public const BACKUP_DIR = SiteRegistrar::BACKUP_DIR;
    public const MAX_SITES = 500;

    /** Script chỉ đọc: liệt kê site và việc cần làm. */
    public static function buildScanScript(string $db = SiteRegistrar::PANEL_DB): string
    {
        return self::script(['mode' => 'scan', 'db' => $db]);
    }

    /** @param list<int> $ids */
    public static function buildApplyScript(array $ids, string $stamp, string $db = SiteRegistrar::PANEL_DB, string $backupDir = self::BACKUP_DIR): string
    {
        SiteRegistrar::checkStamp($stamp);
        $ids = self::cleanIds($ids);

        return self::script(['mode' => 'apply', 'db' => $db, 'ids' => $ids, 'stamp' => $stamp,
            'undo' => $backupDir . '/dbfix-' . $stamp . '.json']);
    }

    public static function buildUndoScript(string $stamp, string $db = SiteRegistrar::PANEL_DB, string $backupDir = self::BACKUP_DIR): string
    {
        SiteRegistrar::checkStamp($stamp);

        return self::script(['mode' => 'undo', 'db' => $db, 'undo' => $backupDir . '/dbfix-' . $stamp . '.json']);
    }

    /**
     * @param mixed $ids
     * @return list<int>
     */
    public static function cleanIds($ids): array
    {
        if (!is_array($ids) || $ids === [] || count($ids) > self::MAX_SITES) {
            throw new InvalidArgumentException('Chưa chọn site nào để sửa.');
        }
        $out = [];
        foreach ($ids as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                throw new InvalidArgumentException('ID site không hợp lệ.');
            }
            $id = (int) $id;
            if ($id <= 0) {
                throw new InvalidArgumentException('ID site không hợp lệ.');
            }
            $out[$id] = $id;
        }

        return array_values($out);
    }

    /** Đếm số site theo trạng thái. */
    public static function counts(array $rows): array
    {
        $counts = ['ready' => 0, 'ok' => 0, 'blocked' => 0];
        foreach ($rows as $row) {
            $state = (string) ($row['state'] ?? '');
            if (isset($counts[$state])) {
                $counts[$state]++;
            }
        }

        return $counts;
    }

    private static function script(array $args): string
    {
        return SiteRegistrar::pythonWrapper(self::PY, base64_encode((string) json_encode($args, JSON_UNESCAPED_UNICODE)));
    }

    private const PY = <<<'PY'
import sys, os, re, json, base64, sqlite3, subprocess, shutil, hashlib, time, glob, secrets, string
def emit(d):
    sys.stdout.write("__SR_JSON__" + json.dumps(d, ensure_ascii=False, default=str) + "\n")
args = json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))
MODE = args["mode"]
DB = args["db"]
NAME_RE = re.compile(r"^[A-Za-z0-9_]{1,64}$")
HOSTS = ("localhost", "127.0.0.1")

def sha(text):
    return hashlib.sha256(text.encode("utf-8", "surrogateescape")).hexdigest()

def read(path):
    with open(path, "r", encoding="utf-8", errors="surrogateescape") as fh:
        return fh.read()

def write_in_place(path, text):
    # Ghi đè nội dung, giữ nguyên inode, chủ sở hữu và quyền của file.
    with open(path, "r+", encoding="utf-8", errors="surrogateescape") as fh:
        fh.seek(0); fh.write(text); fh.truncate()

MYSQL = "/www/server/mysql/bin/mysql"
if not os.access(MYSQL, os.X_OK):
    MYSQL = shutil.which("mysql") or ""

def mysql_cmd(host, user, password, extra):
    h = (host or "").strip() or "localhost"
    hostname, _, rest = h.partition(":")
    if hostname not in HOSTS:
        return None, "DB_HOST %s không phải máy này" % h
    cmd = [MYSQL, "--connect-timeout=5", "-N", "-B", "-u", user]
    if hostname == "127.0.0.1" or rest.isdigit():
        cmd += ["-h", "127.0.0.1", "--protocol=TCP"]
    if rest.isdigit():
        cmd += ["-P", rest]
    elif rest.startswith("/"):
        cmd += ["-S", rest]
    return cmd + extra, dict(os.environ, MYSQL_PWD=password)

def run_mysql(host, user, password, extra, sql=None):
    if not MYSQL:
        return False, "", "không có lệnh mysql trên VPS"
    cmd, env = mysql_cmd(host, user, password, extra)
    if cmd is None:
        return False, "", env
    try:
        # Câu SQL đi qua stdin để mật khẩu không hiện trong danh sách tiến trình.
        r = subprocess.run(cmd, env=env, input=(sql or "").encode("utf-8"), stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=30)
    except Exception as e:
        return False, "", str(e)
    err = [l for l in r.stderr.decode("utf-8", "replace").strip().splitlines() if "Using a password" not in l]
    return r.returncode == 0, r.stdout.decode("utf-8", "replace"), (err[-1] if err else "mysql lỗi %d" % r.returncode)[:200]

def login_ok(host, user, password, dbname):
    ok, _, err = run_mysql(host, user, password, ["-e", "SELECT 1", dbname])
    return ok, ("" if ok else err)

def panel_conn(write=False):
    if write:
        return sqlite3.connect(DB, timeout=30)
    return sqlite3.connect("file:%s?mode=ro" % DB, uri=True, timeout=30)

def root_password():
    try:
        c = panel_conn()
        row = c.execute("SELECT mysql_root FROM config").fetchone()
        c.close()
        return (row[0] or "") if row else ""
    except Exception:
        return ""

ROOT_PW = root_password()
def root_sql(sql):
    if not ROOT_PW:
        return False, "", "aaPanel không lưu mật khẩu root MySQL"
    return run_mysql("localhost", "root", ROOT_PW, [], sql)

def drop_users(user, hosts):
    for h in hosts:
        root_sql("DROP USER IF EXISTS '%s'@'%s';" % (user, h))
    root_sql("FLUSH PRIVILEGES;")

def user_hosts(user):
    ok, out, _ = root_sql("SELECT Host FROM mysql.user WHERE User='%s';" % user)
    return [l for l in out.split("\n") if l] if ok else []

def show_create(user, host):
    ok, out, _ = root_sql("SHOW CREATE USER '%s'@'%s';" % (user, host))
    out = out.strip()
    return out if ok and out.startswith("CREATE USER") and "\n" not in out else ""

def has_grant(user, host, db):
    ok, out, _ = root_sql("SELECT COUNT(*) FROM mysql.db WHERE User='%s' AND Host='%s' AND REPLACE(Db, '\\\\_', '_')='%s';" % (user, host, db))
    return ok and out.strip() not in ("", "0")

def restore_mysql(rec):
    """Trả MySQL về như trước: mật khẩu cũ của user có sẵn, bỏ quyền đã thêm, xoá user đã tạo."""
    u = rec["db_name"]
    for stmt in rec.get("altered", {}).values():
        root_sql("ALTER USER" + stmt[len("CREATE USER"):] + ";")
    for h in rec.get("grants_added", []):
        root_sql("REVOKE ALL PRIVILEGES ON `%s`.* FROM '%s'@'%s';" % (u, u, h))
    drop_users(u, rec.get("created_hosts", []))

# ---------------- Hoàn tác ----------------
if MODE == "undo":
    try:
        with open(args["undo"]) as fh:
            data = json.load(fh)
    except Exception as e:
        emit({"error": "Không đọc được file hoàn tác: %s" % e}); sys.exit(0)
    if data.get("undone"):
        emit({"error": "Lần sửa này đã được hoàn tác."}); sys.exit(0)
    restored, kept = [], []
    conn = panel_conn(True)
    for rec in reversed(data.get("sites", [])):
        problems = []
        p = rec.get("panel") or {}
        try:
            with conn:
                if p.get("inserted_id"):
                    conn.execute("DELETE FROM databases WHERE id=? AND name=?", (p["inserted_id"], rec["db_name"]))
                elif p.get("updated_id"):
                    conn.execute("UPDATE databases SET password=?, pid=? WHERE id=? AND name=?",
                                 (p["old_password"], p["old_pid"], p["updated_id"], rec["db_name"]))
        except Exception as e:
            problems.append("aaPanel: %s" % e)
        if rec.get("backup"):
            try:
                if sha(read(rec["config"])) != rec["sha_new"]:
                    problems.append("wp-config.php đã bị sửa sau đó, giữ nguyên file và user MySQL")
                else:
                    write_in_place(rec["config"], read(rec["backup"]))
                    restore_mysql(rec)
            except Exception as e:
                problems.append(str(e))
        if problems:
            kept.append({"name": rec["name"], "reason": "; ".join(problems)})
        else:
            restored.append(rec["name"])
    conn.close()
    data["undone"] = True
    try:
        with open(args["undo"], "w") as fh:
            json.dump(data, fh, ensure_ascii=False, indent=1)
    except Exception:
        pass
    emit({"restored": restored, "kept": kept}); sys.exit(0)

# ---------------- Đọc wp-config ----------------
KEYS = ("DB_NAME", "DB_USER", "DB_PASSWORD", "DB_HOST")
def find_define(text, key):
    """Trả về (match, value) của define() duy nhất chưa bị comment, hoặc (None, lý do)."""
    pat = re.compile(r"""define\(\s*(['"])%s\1\s*,\s*(?:'((?:[^'\\]|\\.)*)'|"([^"\\$]*)")\s*\)""" % key)
    found = []
    for m in pat.finditer(text):
        line_start = text.rfind("\n", 0, m.start()) + 1
        prefix = text[line_start:m.start()]
        if "//" in prefix or "#" in prefix or prefix.strip().startswith("*"):
            continue
        if text.rfind("/*", 0, m.start()) > text.rfind("*/", 0, m.start()):
            continue
        found.append(m)
    if not found:
        if re.search(r"define\(\s*['\"]%s['\"]" % key, text):
            return None, "%s không phải chuỗi cố định" % key
        return None, "không thấy %s" % key
    if len(found) > 1:
        return None, "%s được định nghĩa nhiều lần" % key
    m = found[0]
    value = re.sub(r"\\([\\'])", r"\1", m.group(2)) if m.group(2) is not None else m.group(3)
    return m, value

def php_single(value):
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"

def parse_config(path):
    text = read(path)
    vals = {}
    for k in KEYS:
        m, v = find_define(text, k)
        if m is None:
            if k == "DB_HOST":
                vals[k] = (None, "localhost"); continue
            return text, None, v
        vals[k] = (m, v)
    return text, vals, ""

try:
    conn = panel_conn()
    sites = list(conn.execute("SELECT id, name, path, COALESCE(project_type, '') FROM sites ORDER BY name"))
    panel, panel_users = {}, {}
    for did, pid, name, user, pw in conn.execute("SELECT id, pid, name, username, password FROM databases"):
        panel.setdefault(name, {"id": did, "pid": pid, "username": user or "", "password": pw or ""})
        panel_users.setdefault(user or "", set()).add(name)
    toolkit = set()
    try:
        toolkit = {int(r[0]) for r in conn.execute("SELECT s_id FROM wordpress_onekey")}
    except Exception:
        pass
    conn.close()
except Exception as e:
    emit({"error": "Không đọc được CSDL aaPanel: %s" % e}); sys.exit(0)

# User MySQL nào đang được wp-config nào dùng (mọi site trên máy, kể cả WP Toolkit).
config_users = {}
config_paths = set(glob.glob("/www/wwwroot/*/wp-config.php"))
config_paths |= {os.path.join(os.path.normpath(p), "wp-config.php") for _, _, p, _ in sites if p}
for cfg in config_paths:
    try:
        _, vals, _ = parse_config(cfg)
    except Exception:
        continue
    if vals:
        config_users.setdefault(vals["DB_USER"][1], set()).add(os.path.normpath(cfg))

ROOT_OK, out, ROOT_ERR = root_sql("SELECT VERSION(); SELECT DISTINCT User FROM mysql.user;")
lines = out.split("\n") if ROOT_OK else []
VERSION = lines[0] if lines else ""
MYSQL_USERS = set(l for l in lines[1:] if l)
MAX_USER_LEN = 80 if "MariaDB" in VERSION else (16 if re.match(r"5\.[0-6]\.", VERSION) else 32)

site_names = {int(r[0]): r[1] for r in sites}

def inspect(sid, name, path):
    cfg = os.path.join(path, "wp-config.php")
    row = {"id": sid, "name": name, "path": path, "db_name": "", "db_user": "", "state": "blocked",
           "action": "", "reason": "", "user_same": False, "in_panel": False, "pw_same": False, "bound": False}
    try:
        text, vals, why = parse_config(cfg)
    except Exception as e:
        row["reason"] = "không đọc được wp-config.php: %s" % e; return row, None
    if vals is None:
        row["reason"] = why; return row, None
    dbname, user, pw, host = (vals[k][1] for k in KEYS)
    row.update({"db_name": dbname, "db_user": user, "user_same": user == dbname})
    if not NAME_RE.match(dbname or ""):
        row["reason"] = "DB_NAME trống hoặc có ký tự lạ"; return row, None
    prow = panel.get(dbname)
    row["in_panel"] = prow is not None
    if prow and prow["username"] != dbname:
        row["reason"] = "aaPanel ghi user của database này là %s" % prow["username"]; return row, None
    pid = int(prow["pid"]) if prow and str(prow["pid"] or "").strip().isdigit() else 0
    row["bound"] = pid == sid
    if pid and pid != sid and pid in site_names:
        row["reason"] = "database này đang gắn với site %s trong aaPanel" % site_names[pid]; return row, None
    cur_ok, cur_err = login_ok(host, user, pw, dbname)
    work = {"cfg": cfg, "text": text, "vals": vals, "dbname": dbname, "host": host, "pw": pw, "prow": prow}
    bind_note = "" if row["bound"] or not prow else ", gắn database với site"
    if user == dbname and cur_ok:
        row["pw_same"] = bool(prow) and prow["password"] == pw
        if row["pw_same"] and row["bound"]:
            row["state"], row["reason"] = "ok", "đã đúng"; return row, None
        row["action"] = "sync"
        if not prow:
            row["reason"] = "thêm database vào aaPanel, gắn với site"
        elif not row["pw_same"]:
            row["reason"] = "cập nhật mật khẩu aaPanel theo wp-config" + bind_note
        else:
            row["reason"] = "gắn database với site trong aaPanel"
        row["reason"] += " (không đụng MySQL, wp-config)"
    elif prow and prow["password"] and login_ok(host, dbname, prow["password"], dbname)[0]:
        # User tên DB_NAME đăng nhập được bằng mật khẩu aaPanel lưu: chỉ cần sửa wp-config.
        row["action"] = "use_panel"
        changes = ["DB_USER %s → %s" % (user, dbname)] if user != dbname else []
        changes.append("DB_PASSWORD theo aaPanel")
        row["reason"] = ", ".join(changes) + bind_note + " (không đụng MySQL)"
    elif not cur_ok:
        row["reason"] = "wp-config hiện không đăng nhập được MySQL (%s), mật khẩu aaPanel cũng không, xử lý tay" % cur_err; return row, None
    else:
        if not ROOT_OK:
            row["reason"] = "không đăng nhập được root MySQL của aaPanel: %s" % ROOT_ERR; return row, None
        if len(dbname) > MAX_USER_LEN:
            row["reason"] = "tên %s dài quá %d ký tự, không làm tên user MySQL được" % (dbname, MAX_USER_LEN); return row, None
        others = config_users.get(dbname, set()) - {os.path.normpath(cfg)}
        if others:
            row["reason"] = "user %s đang được wp-config khác dùng: %s" % (dbname, ", ".join(sorted(others))[:200]); return row, None
        if any(n != dbname for n in panel_users.get(dbname, set())):
            row["reason"] = "aaPanel đã gán user %s cho database khác" % dbname; return row, None
        if dbname in MYSQL_USERS:
            row["action"] = "reset"
            row["reason"] = "đặt mật khẩu mới cho user MySQL %s có sẵn (không wp-config nào dùng), DB_USER %s → %s, ghi vào aaPanel" % (dbname, user, dbname)
        else:
            row["action"] = "create"
            row["reason"] = "tạo user MySQL %s (mật khẩu mới), DB_USER %s → %s, ghi vào aaPanel" % (dbname, user, dbname)
    row["state"] = "ready"
    return row, work

candidates = [(int(sid), n, os.path.normpath(p or "")) for sid, n, p, pt in sites
              if pt != "WP2" and int(sid) not in toolkit and p and os.path.isfile(os.path.join(p, "wp-config.php"))]

if MODE == "scan":
    rows = [inspect(*c)[0] for c in candidates]
    emit({"rows": rows, "total_sites": len(sites), "skipped_toolkit": sum(1 for s in sites if s[3] == "WP2" or int(s[0]) in toolkit),
          "root_ok": ROOT_OK, "root_err": "" if ROOT_OK else ROOT_ERR}); sys.exit(0)

if MODE != "apply":
    emit({"error": "Chế độ không hợp lệ."}); sys.exit(0)

# ---------------- Áp dụng ----------------
PHP = ""
for b in sorted(glob.glob("/www/server/php/*/bin/php"), key=lambda p: int(re.sub(r"\D", "", p.split("/")[4]) or 0), reverse=True):
    if os.access(b, os.X_OK):
        PHP = b; break
def lint(path):
    if not PHP:
        return True, "không có PHP để kiểm tra cú pháp"
    out = ""
    for _ in range(2):  # php -l đôi khi bị segfault: thử lại một lần
        r = subprocess.run([PHP, "-n", "-l", path], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=30)
        out = r.stdout.decode("utf-8", "replace")
        if r.returncode == 0 and "No syntax errors" in out:
            return True, ""
    return False, out.strip()[:200]

def new_password():
    alphabet = string.ascii_letters + string.digits
    return "".join(secrets.choice(alphabet) for _ in range(20))

def prepare_user(dbname, pw, action, rec):
    """create: tạo user mới; reset: đặt mật khẩu mới cho user có sẵn. Ghi lại mọi thứ để hoàn tác."""
    rec.update({"created_hosts": [], "altered": {}, "grants_added": []})
    existing = user_hosts(dbname) if action == "reset" else []
    for h in existing:
        stmt = show_create(dbname, h)
        if not stmt:
            return False, "không đọc được thông tin user %s@%s để hoàn tác" % (dbname, h)
        rec["altered"][h] = stmt
    sql = ""
    for h in existing:
        sql += "ALTER USER '%s'@'%s' IDENTIFIED BY '%s'; " % (dbname, h, pw)
        if not has_grant(dbname, h, dbname):
            rec["grants_added"].append(h)
            sql += "GRANT ALL PRIVILEGES ON `%s`.* TO '%s'@'%s'; " % (dbname, dbname, h)
    for h in HOSTS:
        if h not in existing:
            rec["created_hosts"].append(h)
            sql += "CREATE USER '%s'@'%s' IDENTIFIED BY '%s'; GRANT ALL PRIVILEGES ON `%s`.* TO '%s'@'%s'; " % (dbname, h, pw, dbname, dbname, h)
    ok, _, err = root_sql(sql + "FLUSH PRIVILEGES;")
    return ok, err

BACKUP_ROOT = os.path.join(os.path.dirname(args["undo"]), "dbfix-" + args["stamp"])
os.makedirs(BACKUP_ROOT, mode=0o700, exist_ok=True)
now = time.strftime("%Y-%m-%d %H:%M:%S")
by_id = {c[0]: c for c in candidates}
fixed, skipped, records = [], [], []

def save_undo():
    with open(args["undo"], "w") as fh:
        json.dump({"time": now, "sites": records}, fh, ensure_ascii=False, indent=1)
    os.chmod(args["undo"], 0o600)

def edit_config(w, dbname, pw):
    text, vals = w["text"], w["vals"]
    new = text
    edits = sorted([(vals["DB_USER"][0], "define( 'DB_USER', %s )" % php_single(dbname)),
                    (vals["DB_PASSWORD"][0], "define( 'DB_PASSWORD', %s )" % php_single(pw))],
                   key=lambda e: e[0].start(), reverse=True)
    for m, repl in edits:
        new = new[:m.start()] + repl + new[m.end():]
    try:
        write_in_place(w["cfg"], new)
        ok, msg = lint(w["cfg"])
        check = read(w["cfg"])
        ok = ok and find_define(check, "DB_USER")[1] == dbname and find_define(check, "DB_PASSWORD")[1] == pw
    except Exception as e:
        ok, msg = False, str(e)
    if not ok:
        write_in_place(w["cfg"], text)
        return None, msg or "giá trị đọc lại không khớp"
    return new, ""

for sid in sorted(set(int(i) for i in args["ids"])):
    if sid not in by_id:
        skipped.append({"id": sid, "name": str(sid), "reason": "không còn là site WordPress ngoài WP Toolkit"}); continue
    row, w = inspect(*by_id[sid])
    if w is None:
        skipped.append({"id": sid, "name": row["name"], "reason": row["reason"]}); continue
    dbname, action = w["dbname"], row["action"]
    rec = {"id": sid, "name": row["name"], "db_name": dbname, "action": action, "config": w["cfg"]}
    final_pw = w["pw"]
    if action in ("use_panel", "create", "reset"):
        # Bản sao để ngoài thư mục web (root, 600): file .bak trong webroot có thể bị tải về qua HTTP.
        backup = os.path.join(BACKUP_ROOT, "%d-wp-config.php" % sid)
        try:
            shutil.copy2(w["cfg"], backup); os.chown(backup, 0, 0); os.chmod(backup, 0o600)
        except Exception as e:
            skipped.append({"id": sid, "name": row["name"], "reason": "không sao lưu được wp-config: %s" % e}); continue
        if action == "use_panel":
            final_pw = w["prow"]["password"]
        else:
            final_pw = new_password()
            ok, err = prepare_user(dbname, final_pw, action, rec)
            if not ok:
                restore_mysql(rec)
                skipped.append({"id": sid, "name": row["name"], "reason": "sửa user MySQL thất bại, đã trả lại: %s" % err}); continue
            ok, err = login_ok(w["host"], dbname, final_pw, dbname)
            if not ok:
                restore_mysql(rec)
                skipped.append({"id": sid, "name": row["name"], "reason": "user không đăng nhập được bằng mật khẩu mới, đã trả lại: %s" % err}); continue
        new, err = edit_config(w, dbname, final_pw)
        if new is None:
            restore_mysql(rec)
            skipped.append({"id": sid, "name": row["name"], "reason": "kiểm tra wp-config sau khi sửa thất bại, đã trả lại như cũ: %s" % err}); continue
        rec.update({"backup": backup, "sha_new": sha(new), "old_user": row["db_user"]})
    # Ghi aaPanel: thêm database, sửa mật khẩu đã lưu, gắn database với site.
    note = ""
    prow = w["prow"]
    try:
        pc = panel_conn(True)
        with pc:
            if prow:
                pc.execute("UPDATE databases SET password=?, pid=? WHERE id=?", (final_pw, sid, prow["id"]))
                rec["panel"] = {"updated_id": prow["id"], "old_password": prow["password"], "old_pid": prow["pid"]}
            else:
                cur = pc.execute("INSERT INTO databases (sid, pid, name, username, password, accept, ps, addtime, db_type, conn_config, type) "
                                 "VALUES (0, ?, ?, ?, ?, '127.0.0.1', ?, ?, 0, '{}', 'MySQL')", (sid, dbname, dbname, final_pw, row["name"], now))
                rec["panel"] = {"inserted_id": cur.lastrowid}
        pc.close()
    except Exception as e:
        note = "chưa ghi được vào aaPanel: %s" % e
    records.append(rec)
    try:
        save_undo()
    except Exception as e:
        note = (note + "; " if note else "") + "không ghi được file hoàn tác: %s" % e
    fixed.append({"id": sid, "name": row["name"], "action": action, "reason": row["reason"], "note": note})

emit({"fixed": fixed, "skipped": skipped, "undo": args["undo"] if records else "", "backup_dir": BACKUP_ROOT if records else ""})
PY;
}
