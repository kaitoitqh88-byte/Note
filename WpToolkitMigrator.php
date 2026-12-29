<?php

declare(strict_types=1);

/**
 * Chuyển website WordPress từ [Website] sang [WP Toolkit] của aaPanel (8.x).
 *
 * Không tự sửa database của panel: script chạy trên VPS gọi đúng hàm
 * wpmigration.migrate_aap_from_website_to_wptoolkit() mà nút "Migrate" trong
 * aaPanel dùng, sau khi sao lưu /www/server/panel/data/default.db.
 */
final class WpToolkitMigrator
{
    public const PANEL_DIR = '/www/server/panel';
    public const PANEL_DB = '/www/server/panel/data/default.db';
    public const PYTHON = '/www/server/panel/pyenv/bin/python3';
    public const MARKER = '__WPTK_JSON__';
    public const MAX_SITES_PER_RUN = 200;

    private const PYTHON_SCRIPT = <<<'PY'
import sys, os, io, json, re, time, shutil, sqlite3, contextlib

PANEL = "/www/server/panel"
DB = PANEL + "/data/default.db"
os.chdir(PANEL)
for p in (PANEL, PANEL + "/class", PANEL + "/class_v2"):
    sys.path.insert(0, p)


def emit(data):
    sys.stdout.write("__WPTK_JSON__" + json.dumps(data, ensure_ascii=False, default=str) + "\n")
    sys.stdout.flush()


def wp_version(path):
    try:
        with open(os.path.join(path, "wp-includes", "version.php"), errors="ignore") as fh:
            m = re.search(r"\$wp_version\s*=\s*'([^']+)'", fh.read())
        return m.group(1) if m else ""
    except Exception:
        return ""


def wp_db(path):
    try:
        with open(os.path.join(path, "wp-config.php"), errors="ignore") as fh:
            text = fh.read()
    except Exception:
        return "", ""
    def get(key):
        m = re.search(r"define\(\s*['\"]%s['\"]\s*,\s*['\"]([^'\"]*)['\"]" % key, text)
        return m.group(1) if m else ""
    return get("DB_NAME"), get("DB_USER")


def db_binding(conn, site_id, path):
    name, user = wp_db(path)
    info = {"db_name": name, "db_user": user, "db_in_panel": False, "db_bound": False, "db_user_match": False, "db_bound_to": None}
    if not name:
        return info
    row = conn.execute("SELECT username, pid FROM databases WHERE name=?", (name,)).fetchone()
    if row:
        pid = str(row[1] or "").strip()
        info["db_in_panel"] = True
        info["db_user_match"] = (row[0] or "") == user
        info["db_bound"] = pid == str(site_id)
        info["db_bound_to"] = pid or None
    return info


def site_state(conn, site_id):
    row = conn.execute("SELECT project_type FROM sites WHERE id=?", (site_id,)).fetchone()
    onekey = conn.execute("SELECT COUNT(*) FROM wordpress_onekey WHERE s_id=?", (site_id,)).fetchone()[0]
    return (row[0] if row else None), int(onekey)


noise = io.StringIO()
try:
    with contextlib.redirect_stdout(noise):
        import public
        from public.hook_import import hook_import
        hook_import()
        from wp_toolkit import wpmigration
        eligible = wpmigration.can_migrations_of_aap_website() or []
except Exception as e:
    emit({"error": "Không nạp được WP Toolkit của aaPanel: %s" % e})
    sys.exit(0)

eligible_by_id = {}
for s in eligible:
    try:
        eligible_by_id[int(s["id"])] = s
    except Exception:
        pass

mode = sys.argv[1] if len(sys.argv) > 1 else "list"

if mode == "list":
    conn = sqlite3.connect(DB)
    wp2 = conn.execute("SELECT COUNT(*) FROM sites WHERE project_type='WP2'").fetchone()[0]
    php = conn.execute("SELECT COUNT(*) FROM sites WHERE project_type='PHP'").fetchone()[0]
    rows = []
    for sid, s in sorted(eligible_by_id.items()):
        path = str(s.get("path") or "")
        row = {
            "id": sid,
            "name": str(s.get("name") or ""),
            "path": path,
            "wp_version": wp_version(path),
            "has_config": os.path.isfile(os.path.join(path, "wp-config.php")),
        }
        row.update(db_binding(conn, sid, path))
        rows.append(row)
    conn.close()
    emit({"eligible": rows, "wp2_count": wp2, "php_count": php})
    sys.exit(0)

if mode != "migrate":
    emit({"error": "Chế độ không hợp lệ."})
    sys.exit(0)

try:
    requested = [int(x) for x in json.loads(sys.argv[2])]
except Exception:
    emit({"error": "Danh sách site không hợp lệ."})
    sys.exit(0)

selected = [i for i in requested if i in eligible_by_id]
skipped = [i for i in requested if i not in eligible_by_id]
if not selected:
    emit({"error": "Không có site nào trong danh sách còn chuyển được (có thể đã ở WP Toolkit).", "skipped": skipped})
    sys.exit(0)

backup = "%s.bak-wptk-%s" % (DB, time.strftime("%Y%m%d-%H%M%S"))
shutil.copy2(DB, backup)

try:
    with contextlib.redirect_stdout(noise):
        result = wpmigration.migrate_aap_from_website_to_wptoolkit(selected)
    if isinstance(result, (list, tuple)) and len(result) >= 2:
        ok, msg = bool(result[0]), result[1]
    else:
        ok, msg = bool(result), result
except Exception as e:
    ok, msg = False, "Lỗi khi chạy migrate: %s" % e

per_site_msg = {}
if isinstance(msg, list):
    for item in msg:
        if isinstance(item, dict) and item.get("name"):
            per_site_msg[str(item["name"])] = str(item.get("msg") or "")

conn = sqlite3.connect(DB)
sites = []
for sid in selected:
    project_type, onekey = site_state(conn, sid)
    name = str(eligible_by_id[sid].get("name") or "")
    sites.append({
        "id": sid,
        "name": name,
        "project_type": project_type,
        "migrated": project_type == "WP2" and onekey > 0,
        "msg": per_site_msg.get(name, ""),
    })
conn.close()

emit({"ok": ok, "message": msg, "backup": backup, "sites": sites, "skipped": skipped})
PY;

    /** Script bash liệt kê site có thể chuyển sang WP Toolkit. */
    public static function buildListScript(): string
    {
        return self::wrap('list', '');
    }

    /** Script bash chuyển các site (theo ID của aaPanel) sang WP Toolkit. */
    public static function buildMigrateScript(array $siteIds): string
    {
        $ids = self::normalizeSiteIds($siteIds);
        if ($ids === []) {
            throw new InvalidArgumentException('Chưa chọn website nào.');
        }

        return self::wrap('migrate', json_encode($ids));
    }

    /** Lọc ID site: chỉ số nguyên dương, bỏ trùng, giới hạn số lượng mỗi lần chạy. */
    public static function normalizeSiteIds(array $siteIds): array
    {
        $ids = [];
        foreach ($siteIds as $id) {
            $id = is_int($id) ? (string) $id : trim((string) $id);
            if ($id !== '' && ctype_digit($id) && (int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }
        if (count($ids) > self::MAX_SITES_PER_RUN) {
            throw new InvalidArgumentException('Tối đa ' . self::MAX_SITES_PER_RUN . ' website mỗi lần chuyển.');
        }

        return array_values($ids);
    }

    /** Lấy JSON kết quả (dòng có MARKER cuối cùng) từ output của script. */
    public static function parseOutput(string $output): array
    {
        $json = null;
        foreach (preg_split('/\r?\n/', $output) as $line) {
            $pos = strpos($line, self::MARKER);
            if ($pos !== false) {
                $json = substr($line, $pos + strlen(self::MARKER));
            }
        }
        if ($json === null) {
            $hint = trim($output);
            throw new RuntimeException('VPS không trả kết quả hợp lệ'
                . ($hint !== '' ? ': ' . mb_strimwidth($hint, 0, 600, '…') : '.'));
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new RuntimeException('Kết quả JSON từ VPS bị hỏng.');
        }
        if (isset($data['error']) && is_string($data['error']) && $data['error'] !== '') {
            throw new RuntimeException($data['error']);
        }

        return $data;
    }

    /** Chuẩn hóa thông báo của aaPanel (có thể là chuỗi, mảng hoặc dict) thành chuỗi. */
    public static function messageToText($message): string
    {
        if (is_string($message)) {
            return $message;
        }
        if (is_scalar($message) || $message === null) {
            return (string) $message;
        }

        return (string) json_encode($message, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /** Quote cho bash trên VPS (escapeshellarg trên Windows dùng nháy kép, không hợp với bash). */
    public static function shellQuote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    private static function wrap(string $mode, string $argument): string
    {
        $python = base64_encode(self::PYTHON_SCRIPT);
        $args = self::shellQuote($mode) . ($argument !== '' ? ' ' . self::shellQuote($argument) : '');
        $python_bin = self::PYTHON;
        $panel_db = self::PANEL_DB;

        return <<<BASH
set -u
export LC_ALL=C.UTF-8 PYTHONIOENCODING=utf-8
if [ ! -x {$python_bin} ] || [ ! -f {$panel_db} ]; then
  echo '__WPTK_JSON__{"error":"VPS này không có aaPanel (thiếu pyenv hoặc default.db)."}'
  exit 0
fi
tmp=\$(mktemp /tmp/wptk.XXXXXX.py)
trap 'rm -f "\$tmp"' EXIT
printf %s '{$python}' | base64 -d > "\$tmp"
timeout 900 {$python_bin} "\$tmp" {$args} 2>&1
BASH;
    }
}
