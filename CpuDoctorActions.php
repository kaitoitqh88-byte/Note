<?php

declare(strict_types=1);

require_once __DIR__ . '/SiteAttackBlocker.php';

/**
 * Các thao tác xử lý CPU cao do người dùng bấm xác nhận trên cpu_doctor.php:
 * dừng tiến trình, dừng truy vấn MySQL, chặn bot theo User-Agent (nginx, từng website).
 *
 * Mỗi script tự kiểm tra lại mục tiêu trên VPS ngay trước khi làm, vì dữ liệu trên trang có thể đã cũ.
 */
final class CpuDoctorActions
{
    public const MAX_ITEMS = 50;
    public const BOT_FILE = 'cpu-doctor-bots.conf';

    /** Không cho dừng khi file chạy nằm trong thư mục hệ thống (mẫu dùng chung cho fnmatch và bash case). */
    private const PROTECTED_NAMES = [
        'init', 'systemd*', '(sd-pam)', 'sshd*', 'dbus-*', 'agetty', 'cron', 'crond', 'rsyslogd', 'polkitd', 'NetworkManager',
        'nginx', 'httpd', 'apache2', 'litespeed', 'lshttpd', 'openlitespeed', 'mysqld*', 'mariadbd', 'redis-server', 'memcached',
        'pure-ftpd', 'fail2ban-*', 'dockerd', 'containerd*', 'snapd', 'qemu-ga', 'dpkg*', 'apt', 'apt-get', 'yum', 'dnf', 'rpm',
        'ufw', 'iptables*', 'BT-*',
    ];
    private const SYSTEM_DIRS = ['/usr/*', '/bin/*', '/sbin/*', '/lib/*', '/www/server/*'];

    /**
     * Bot chặn được: khoá => [tên trong kết quả chẩn đoán, mẫu User-Agent].
     * Cố ý không có Googlebot/Bingbot (mất SEO), trình duyệt, curl/python và UA rỗng (có thể là cron, webhook, giám sát).
     */
    public const BOTS = [
        'AhrefsBot' => ['AhrefsBot', 'ahrefsbot'],
        'SemrushBot' => ['SemrushBot', 'semrushbot'],
        'MJ12bot' => ['MJ12bot', 'mj12bot'],
        'DotBot' => ['DotBot', 'dotbot'],
        'PetalBot' => ['PetalBot', 'petalbot'],
        'Bytespider' => ['Bytespider', 'bytespider'],
        'GPTBot' => ['GPTBot', 'gptbot|chatgpt-user|oai-searchbot'],
        'ClaudeBot' => ['ClaudeBot', 'claudebot|claude-web|anthropic-ai'],
        'CCBot' => ['CCBot', 'ccbot'],
        'Amazonbot' => ['Amazonbot', 'amazonbot'],
        // Không gồm facebookexternalhit: đó là bot tạo ảnh xem trước khi chia sẻ link.
        'MetaAI' => ['Facebook/Meta', 'meta-externalagent|meta-webindexer'],
        'YandexBot' => ['YandexBot', 'yandex'],
        'Baiduspider' => ['Baiduspider', 'baiduspider'],
        'OtherSEO' => ['Bot SEO khác', 'dataforseo|barkrowler|blexbot|serpstatbot|seznambot|imagesiftbot|awario'],
    ];

    /** Luật nginx khác đi cùng file luật bot: khoá => nhãn. */
    public const EXTRA_RULES = [
        'xmlrpc' => 'Chặn xmlrpc.php',
        'botsearch' => 'Chặn bot gọi trang tìm kiếm ?s=',
    ];

    /** Xem thông tin (chỉ đọc); __ARG__ đã được kiểm tra trong buildInspectScript. */
    private const INSPECT_SCRIPTS = [
        'process' => <<<'BASH'
P=__ARG__
[ -d "/proc/$P" ] || { echo "Tiến trình $P đã kết thúc."; exit 0; }
echo "== Tiến trình"; ps -o pid,ppid,user,etime,pcpu,pmem,lstart -p "$P"
echo "== Lệnh"; tr '\0' ' ' < "/proc/$P/cmdline"; echo
echo "== File chạy / thư mục"; ls -la "/proc/$P/exe" "/proc/$P/cwd" 2>&1
timeout 5 sha256sum "/proc/$P/exe" 2>/dev/null | awk '{print "SHA256: " $1 " (tra trên VirusTotal)"}'
echo "== Tiến trình cha"; Q=$P; for _ in 1 2 3 4 5; do Q=$(ps -o ppid= -p "$Q" 2>/dev/null | tr -d ' '); [ "${Q:-0}" -gt 0 ] || break; ps -o pid=,user=,args= -p "$Q" | cut -c1-200; done
echo "== Kết nối mạng"; ss -tunp 2>/dev/null | grep "pid=$P," | head -n 20
U=$(ps -o user= -p "$P" | tr -d ' '); echo "== Crontab của $U"; crontab -l -u "$U" 2>&1 | head -n 50
echo "== Service"; cat "/proc/$P/cgroup" 2>/dev/null | head -n 3
BASH,
        'cron' => <<<'BASH'
for u in root www; do echo "== Crontab của $u"; crontab -l -u "$u" 2>&1 | grep -v '^#' | head -n 80; done
echo "== /etc/cron.d"; grep -vHE '^[[:space:]]*(#|$)' /etc/cron.d/* 2>/dev/null | head -n 80
echo "== Cron trong aaPanel"; sqlite3 -header -separator ' | ' /www/server/panel/data/default.db "select id,name,type,where1,where_hour,where_minute,status from crontab" 2>&1 | head -n 80
echo "== Tiến trình do cron đang chạy"; ps -eo pid,ppid,user,etime,pcpu,args --sort=-pcpu | grep -E 'wp-cron|cron event|/www/server/cron|CRON' | grep -v grep | cut -c1-220 | head -n 30
BASH,
        'slowlog' => <<<'BASH'
SITE='__ARG__'; FOUND=0
for d in /www/server/php/*/; do
  f="${d}var/log/slow.log"; v=$(basename "$d")
  echo "== PHP $v: $(grep -hE '^[[:space:]]*request_slowlog_timeout' "${d}etc/php-fpm.conf" 2>/dev/null | head -n 1 || true)"
  [ -s "$f" ] || { echo "(slow log trống)"; continue; }
  FOUND=1; echo "Cập nhật: $(date -r "$f" '+%d/%m/%Y %H:%M')"
  echo "-- File bị chậm nhiều nhất:"; tail -n 20000 "$f" | grep '^script_filename' | grep -F -- "$SITE" | sort | uniq -c | sort -rn | head -n 10
  echo "-- Plugin/theme xuất hiện nhiều:"; tail -n 20000 "$f" | grep -F -- "$SITE" | grep -oE 'wp-content/(plugins|themes)/[^/ ]+' | sort | uniq -c | sort -rn | head -n 10
done
[ "$FOUND" = 1 ] || echo "Chưa có dữ liệu. Có thể request_slowlog_timeout đang tắt."
BASH,
        'network' => <<<'BASH'
echo "== Tổng quan"; ss -s
echo "== Trạng thái kết nối"; ss -tan | awk 'NR>1 {print $1}' | sort | uniq -c | sort -rn
echo "== IP kết nối nhiều nhất"; ss -tan | awk 'NR>1 && $1!="LISTEN" {a=$5; sub(/:[^:]*$/, "", a); gsub(/[][]/, "", a); sub(/^::ffff:/, "", a); print a}' | sort | uniq -c | sort -rn | head -n 25
BASH,
        'io' => <<<'BASH'
echo "== vmstat (3 mẫu)"; vmstat 1 3
echo "== Tiến trình đang chờ ổ đĩa (D)"; ps -eo pid,user,stat,etime,args | awk '$3 ~ /^D/' | cut -c1-200 | head -n 20
echo "== Đọc/ghi nhiều nhất"; if command -v iotop >/dev/null; then timeout 15 iotop -boPqqq -n 2 -d 2 2>&1 | head -n 25; elif command -v pidstat >/dev/null; then timeout 15 pidstat -d 2 1 | head -n 40; else echo "VPS chưa cài iotop hoặc sysstat."; fi
echo "== Dung lượng ổ đĩa"; df -h -x tmpfs -x devtmpfs -x overlay
BASH,
        'memory' => <<<'BASH'
free -m
echo "== RAM theo nhóm tiến trình (MB, gồm cả phần dùng chung)"; ps -eo rss=,comm= | awk '{r[$2]+=$1; n[$2]++} END {for (c in r) printf "%8d  %-20s %d tiến trình\n", r[c]/1024, c, n[c]}' | sort -rn | head -n 12
echo "== PHP-FPM"; for d in /www/server/php/*/; do v=$(basename "$d"); [ -f "${d}etc/php-fpm.conf" ] || continue
  echo "PHP $v: $(grep -hE '^[[:space:]]*pm(\.max_children)?[[:space:]]*=' "${d}etc/php-fpm.conf" | tr '\n' ' ') | $(pgrep -fc "php-fpm: pool" || true) worker (mọi phiên bản)"; done
echo "== MySQL"; grep -hE '^[[:space:]]*(innodb_buffer_pool_size|max_connections|key_buffer_size|tmp_table_size)' /etc/my.cnf 2>/dev/null
BASH,
        'bots' => <<<'BASH'
echo "== User-Agent bot gọi nhiều nhất (30.000 dòng log cuối)"
tail -n 30000 '/www/wwwlogs/__ARG__.log' 2>/dev/null | awk -F'"' '{print $6}' | grep -iE 'bot|crawl|spider|slurp' | cut -c1-180 | sort | uniq -c | sort -rn | head -n 20
BASH,
    ];

    /** Tắt wp-cron theo lượt truy cập và chạy bằng cron hệ thống (hoặc hoàn tác). */
    private const WPCRON_SCRIPT = <<<'BASH'
set -u
export LC_ALL=C
MODE=__MODE__
SITE='__SITE__'
VH=/www/server/panel/vhost/nginx
WWW=/www/wwwroot
PHPS=/www/server/php
CRON=/etc/cron.d/cpu-doctor-wpcron
JOBS="/etc/cron.d /etc/crontab /var/spool/cron /www/server/cron"
BAK=/root/cpu-doctor-backup
MARK="define('DISABLE_WP_CRON', true); // cpu-doctor"
err() { echo "__CD_ERR__ $1"; exit 0; }
ROOT=$(sed -n 's/^[[:space:]]*root[[:space:]]\{1,\}\([^;]*\);.*/\1/p' "$VH/$SITE.conf" 2>/dev/null | head -n 1 | tr -d "\"'")
[ -n "$ROOT" ] || ROOT="$WWW/$SITE"
ROOT=${ROOT%/}
# Đường dẫn được ghi vào cron: chỉ nhận ký tự an toàn trong thư mục website.
case "$ROOT" in *..*|*[!A-Za-z0-9._/-]*) err "Thư mục website không hợp lệ.";; "$WWW"/?*) ;; *) err "Thư mục website nằm ngoài $WWW.";; esac
[ -f "$ROOT/wp-cron.php" ] || err "Không thấy WordPress trong $ROOT."
CFG="$ROOT/wp-config.php"
[ -f "$CFG" ] || CFG="$(dirname "$ROOT")/wp-config.php"
[ -f "$CFG" ] && [ ! -L "$CFG" ] || err "Không thấy wp-config.php (hoặc là liên kết)."
V=$(grep -oE 'enable-php-[0-9]+' "$VH/$SITE.conf" 2>/dev/null | head -n 1 | tr -dc 0-9)
PHP="$PHPS/$V/bin/php"
[ -n "$V" ] && [ -x "$PHP" ] || err "Không xác định được phiên bản PHP của website."
umask 077
mkdir -p "$BAK" && T=$(mktemp "$BAK/tmp.XXXXXX") || err "Không tạo được thư mục sao lưu $BAK."
# Sao lưu ngoài webroot, kiểm tra cú pháp, ghi đè nội dung (giữ chủ sở hữu và quyền), lỗi thì trả lại.
save_cfg() {
  "$PHP" -l "$T" >/dev/null 2>&1 || return 1
  B="$BAK/$SITE-wp-config-$(date +%Y%m%d%H%M%S)-$$.php"
  cp -p "$CFG" "$B" || return 1
  { cat "$T" > "$CFG"; } 2>/dev/null && cmp -s "$T" "$CFG" && return 0
  cat "$B" > "$CFG" 2>/dev/null; return 1
}
cron_without() { [ -f "$CRON" ] && awk -v s="# site: $SITE" '$0==s {skip=1; next} skip {skip=0; next} {print}' "$CRON"; }
write_cron() { { cat "$T" > "$CRON" && chmod 644 "$CRON"; } 2>/dev/null || return 1; [ -s "$CRON" ] || rm -f "$CRON"; }
if [ "$MODE" = undo ]; then
  if grep -qF "$MARK" "$CFG"; then
    grep -vF "$MARK" "$CFG" > "$T"
    save_cfg || { rm -f "$T"; err "Không sửa được wp-config.php, chưa thay đổi gì."; }
  fi
  cron_without > "$T"; [ ! -f "$CRON" ] || write_cron || { rm -f "$T"; err "Đã trả lại wp-config.php nhưng không ghi được $CRON."; }
  rm -f "$T"; echo "__CD_OK__ $SITE"; echo "__CD_DONE__"; exit 0
fi
pgrep -x cron >/dev/null 2>&1 || pgrep -x crond >/dev/null 2>&1 || { rm -f "$T"; err "Dịch vụ cron không chạy trên VPS."; }
LINE=$(grep -E "^[[:space:]]*define\([[:space:]]*['\"]DISABLE_WP_CRON['\"]" "$CFG" | head -n 1)
if [ -n "$LINE" ] && ! printf %s "$LINE" | grep -qiE ",[[:space:]]*['\"]?(true|1)"; then rm -f "$T"; err "wp-config.php đang đặt DISABLE_WP_CRON là false; hãy sửa tay."; fi
NOTE=""
OLD=$(grep -rlsE --exclude='*.log' "($ROOT(/|[^A-Za-z0-9./-]|\$)|//(www\.)?$SITE/wp-cron)" $JOBS 2>/dev/null | while read -r j; do [ "$j" = "$CRON" ] || { grep -qE 'wp-cron|cron event run' "$j" && echo "$j"; }; done | head -n 1)
ADDED=0
if [ -n "$OLD" ]; then NOTE="đã có lịch wp-cron trong $OLD, không thêm lịch mới"
else
  M=$(( $(printf %s "$SITE" | cksum | cut -d' ' -f1) % 10 ))
  { cron_without; echo "# site: $SITE"; echo "$M-59/10 * * * * www cd $ROOT && flock -n /tmp/cpu-doctor-wpcron-$SITE.lock nice -n 10 timeout 300 $PHP -q wp-cron.php >/dev/null 2>&1"; } > "$T"
  write_cron || { rm -f "$T"; err "Không ghi được $CRON."; }
  ADDED=1; NOTE="cron hệ thống 10 phút/lần"
fi
if [ -z "$LINE" ]; then
  awk -v m="$MARK" '!d && (i=index($0, "<?php")) {print substr($0, 1, i+4); print m; r=substr($0, i+5); if (r ~ /[^ \t\r]/) print r; d=1; next} {print}' "$CFG" > "$T"
  if ! grep -qF "$MARK" "$T" || ! save_cfg; then
    if [ "$ADDED" = 1 ]; then cron_without > "$T"; write_cron; fi
    rm -f "$T"; err "Không sửa được wp-config.php (file bị khoá?), đã hoàn tác."
  fi
else NOTE="$NOTE; DISABLE_WP_CRON đã bật từ trước"; fi
rm -f "$T"
echo "__CD_OK__ $SITE ($NOTE)"
echo "__CD_DONE__"
BASH;

    private const KILL_SCRIPT = <<<'BASH'
set -u
export LC_ALL=C
FORCE=__FORCE__
MODE=__MODE__
start_of() { sed 's/^.*) //' "/proc/$1/stat" 2>/dev/null | awk '{print $20}'; }
alive() { [ "$(sed 's/^.*) //' "/proc/$1/stat" 2>/dev/null | awk '$1!="Z" {print $20}')" = "$2" ]; }
is_system() { case "$1" in __DIRS__) return 0;; esac; return 1; }
is_protected() { case "$1" in __NAMES__) return 0;; esac; return 1; }
SENT=""
for t in __TARGETS__; do
  pid=${t%%:*}; start=${t#*:}
  # PID có thể đã được cấp lại cho tiến trình khác: phải trùng thời điểm khởi động.
  if [ "$(start_of "$pid")" != "$start" ]; then echo "__CD_FAIL__ $pid: đã kết thúc trước đó"; continue; fi
  exe=$(readlink "/proc/$pid/exe" 2>/dev/null)
  comm=$(sed 's/^[0-9]* (\(.*\)) .*$/\1/' "/proc/$pid/stat" 2>/dev/null)
  args=$(tr '\0' ' ' < "/proc/$pid/cmdline" 2>/dev/null)
  if [ -z "$exe" ]; then echo "__CD_FAIL__ $pid: luồng kernel hoặc không đọc được file chạy"; continue; fi
  case "$args" in "php-fpm: master"*) echo "__CD_FAIL__ $pid: tiến trình chính của PHP-FPM, hãy dùng nút Khởi động lại PHP-FPM"; continue;; esac
  case "$exe" in /www/server/panel/*) echo "__CD_FAIL__ $pid: tiến trình của aaPanel"; continue;; esac
  if is_system "$exe" && is_protected "$comm"; then echo "__CD_FAIL__ $pid: $comm là dịch vụ hệ thống"; continue; fi
  if [ "$MODE" = renice ]; then
    # Độ ưu tiên tính theo từng luồng, nên đặt cho mọi luồng của tiến trình.
    ok=0; for d in "/proc/$pid/task/"*; do renice -n 19 -p "${d##*/}" >/dev/null 2>&1 && ok=1; ionice -c3 -p "${d##*/}" 2>/dev/null; done
    [ "$ok" = 1 ] && echo "__CD_OK__ $pid" || echo "__CD_FAIL__ $pid: không giảm được độ ưu tiên"
    continue
  fi
  if kill -TERM "$pid" 2>/dev/null; then SENT="$SENT $t"; else echo "__CD_FAIL__ $pid: không gửi được tín hiệu dừng"; fi
done
wait_all() {
  for _ in $(seq 1 "$1"); do
    left=0; for t in $SENT; do alive "${t%%:*}" "${t#*:}" && left=1; done
    [ "$left" = 0 ] && return; sleep 0.5
  done
}
wait_all 10
if [ "$FORCE" = 1 ]; then
  for t in $SENT; do alive "${t%%:*}" "${t#*:}" && kill -KILL "${t%%:*}" 2>/dev/null; done
  wait_all 4
fi
for t in $SENT; do
  if alive "${t%%:*}" "${t#*:}"; then echo "__CD_FAIL__ ${t%%:*}: vẫn đang chạy sau khi gửi tín hiệu"; else echo "__CD_OK__ ${t%%:*}"; fi
done
echo "__CD_DONE__"
BASH;

    private const QUERY_SCRIPT = <<<'BASH'
set -u
export LC_ALL=C
MYSQL=/www/server/mysql/bin/mysql
PW=$(sqlite3 /www/server/panel/data/default.db "select mysql_root from config limit 1" 2>/dev/null || true)
if [ ! -x "$MYSQL" ] || [ -z "$PW" ]; then echo "__CD_ERR__ Không đọc được tài khoản root MySQL từ aaPanel."; exit 0; fi
q() { MYSQL_PWD="$PW" "$MYSQL" -uroot -N -B -e "$1" 2>&1; }
SENT=""
for t in __TARGETS__; do
  id=${t%%:*}; hash=${t#*:}
  # Cùng kết nối có thể đã chạy truy vấn khác: phải trùng nội dung truy vấn.
  same="select count(*) from information_schema.processlist where id=$id and md5(info)='$hash' and user not in ('system user','event_scheduler') and command not in ('Sleep','Daemon','Binlog Dump')"
  if [ "$(q "$same")" != 1 ]; then echo "__CD_FAIL__ $id: đã kết thúc trước đó"; continue; fi
  OUT=$(q "KILL QUERY $id") && SENT="$SENT $t" || echo "__CD_FAIL__ $id: $(printf %s "$OUT" | head -n 1)"
done
[ -n "$SENT" ] && sleep 2
for t in $SENT; do
  id=${t%%:*}; hash=${t#*:}
  if [ "$(q "select count(*) from information_schema.processlist where id=$id and md5(info)='$hash'")" = 0 ]; then echo "__CD_OK__ $id"
  else echo "__CD_FAIL__ $id: đã gửi lệnh dừng nhưng chưa thoát (MySQL có thể đang hoàn tác dữ liệu)"; fi
done
echo "__CD_DONE__"
BASH;

    public const BOT_READ_SCRIPT = <<<'BASH'
for f in /www/server/panel/vhost/nginx/extension/*/cpu-doctor-bots.conf; do
  [ -f "$f" ] && printf 'BOTRULE\t%s\t%s\n' "$(basename "$(dirname "$f")")" "$(sed -n 's/^# cpu-doctor-bots: //p' "$f" | head -n 1)"
done
sed -n 's/^# site: /WPCRON\t/p' /etc/cron.d/cpu-doctor-wpcron 2>/dev/null
BASH;

    private const BOT_APPLY_SCRIPT = <<<'BASH'
set -u
export LC_ALL=C
VH=/www/server/panel/vhost/nginx
NGX=/www/server/nginx/sbin/nginx; [ -x "$NGX" ] || NGX=$(command -v nginx)
if [ -z "$NGX" ] || ! pgrep -x nginx >/dev/null 2>&1; then echo "__CD_ERR__ VPS không chạy nginx."; exit 0; fi
if ! OUT=$("$NGX" -t 2>&1); then echo "__CD_ERR__ Cấu hình nginx đã lỗi từ trước, chưa thay đổi gì: $(printf %s "$OUT" | tail -n 2 | tr '\n' ' ')"; exit 0; fi
B=$(mktemp -d /tmp/cpu-doctor-bots.XXXXXX) || { echo "__CD_ERR__ Không tạo được thư mục tạm."; exit 0; }
DONE=""
put() {
  dir="$VH/extension/$1"; f="$dir/cpu-doctor-bots.conf"
  if [ -n "$2" ]; then
    if ! grep -v '^[[:space:]]*#' "$VH/$1.conf" 2>/dev/null | grep -qF "/extension/$1/"; then
      echo "__CD_FAIL__ $1: cấu hình website không nạp thư mục extension"; return; fi
    mkdir -p "$dir"
  fi
  if [ -f "$f" ] && ! cp -p "$f" "$B/$1"; then echo "__CD_FAIL__ $1: không sao lưu được file cũ"; return; fi
  DONE="$DONE $1"
  if [ -n "$2" ]; then printf %s "$2" | base64 -d > "$f.tmp" && mv -f "$f.tmp" "$f"; else rm -f "$f"; fi || WRITE_FAILED=1
}
restore() {
  for s in $DONE; do f="$VH/extension/$s/cpu-doctor-bots.conf"; rm -f "$f.tmp"
    if [ -f "$B/$s" ]; then cp -p "$B/$s" "$f"; else rm -f "$f"; fi; done
}
WRITE_FAILED=0
__PUTS__
if [ -n "$DONE" ]; then
  if [ "$WRITE_FAILED" = 1 ]; then restore; echo "__CD_ERR__ Ghi file lỗi (ổ đĩa đầy?), đã khôi phục cấu hình cũ."
  elif ! OUT=$("$NGX" -t 2>&1); then restore; echo "__CD_ERR__ nginx -t báo lỗi, đã khôi phục cấu hình cũ: $(printf %s "$OUT" | tail -n 2 | tr '\n' ' ')"
  elif ! OUT=$("$NGX" -s reload 2>&1); then restore; "$NGX" -s reload >/dev/null 2>&1; echo "__CD_ERR__ Không reload được nginx, đã khôi phục cấu hình cũ: $(printf %s "$OUT" | tail -n 1)"
  else for s in $DONE; do echo "__CD_OK__ $s"; done; fi
fi
rm -rf "$B"
echo "__CD_DONE__"
BASH;

    /** @param array<string> $targets "PID:starttime" (starttime = trường 22 của /proc/PID/stat) */
    public static function buildKillScript(array $targets, bool $force = false, string $mode = 'kill'): string
    {
        return strtr(self::KILL_SCRIPT, [
            '__TARGETS__' => self::targets($targets, '/^[1-9]\d{0,9}:\d{1,20}$/D', 'Chưa chọn tiến trình nào.'),
            '__FORCE__' => $force ? '1' : '0',
            '__MODE__' => $mode === 'renice' ? 'renice' : 'kill',
            '__DIRS__' => implode('|', self::SYSTEM_DIRS),
            '__NAMES__' => implode('|', array_map(static fn ($n) => str_replace(['(', ')'], ['\\(', '\\)'], $n), self::PROTECTED_NAMES)),
        ]);
    }

    /** Giảm độ ưu tiên CPU và ổ đĩa (nice 19, ionice idle) của các tiến trình. */
    public static function buildReniceScript(array $targets): string
    {
        return self::buildKillScript($targets, false, 'renice');
    }

    public static function buildInspectScript(string $topic, string $arg = ''): string
    {
        if (!isset(self::INSPECT_SCRIPTS[$topic])) {
            throw new InvalidArgumentException('Mục xem không hợp lệ.');
        }
        $valid = $topic === 'process' ? preg_match('/^[1-9]\d{0,9}$/D', $arg) === 1
            : (($topic === 'bots' || $topic === 'slowlog' && $arg !== '') ? SiteAttackBlocker::isValidSiteName($arg) : $arg === '');
        if (!$valid) {
            throw new InvalidArgumentException('Tham số không hợp lệ.');
        }

        return "export LC_ALL=C\n" . str_replace('__ARG__', $arg, self::INSPECT_SCRIPTS[$topic]) . "\nexit 0\n";
    }

    public static function buildWpCronScript(string $mode, string $site): string
    {
        if (!in_array($mode, ['enable', 'undo'], true)) {
            throw new InvalidArgumentException('Thao tác wp-cron không hợp lệ.');
        }
        SiteAttackBlocker::assertSiteName($site);

        return strtr(self::WPCRON_SCRIPT, ['__MODE__' => $mode, '__SITE__' => $site]);
    }

    /** Website đang chạy wp-cron bằng lịch do công cụ tạo. */
    public static function parseWpCronSites(string $output): array
    {
        preg_match_all('/^WPCRON\t(\S+)\s*$/m', $output, $m);

        return array_values(array_filter($m[1], [SiteAttackBlocker::class, 'isValidSiteName']));
    }

    // ---- Nút gắn vào khuyến nghị ----

    /** Nút thay đổi VPS: gửi form với $action và $fields, luôn hỏi xác nhận. */
    public static function postButton(string $label, string $confirm, string $action, array $fields): array
    {
        return ['type' => 'post', 'label' => $label, 'confirm' => $confirm, 'action' => $action, 'fields' => $fields];
    }

    /** Nút chỉ xem thông tin. */
    public static function inspectButton(string $label, string $topic, string $arg = ''): array
    {
        return ['type' => 'inspect', 'label' => $label, 'topic' => $topic, 'arg' => $arg];
    }

    public static function linkButton(string $label, string $href): array
    {
        return ['type' => 'link', 'label' => $label, 'href' => $href];
    }

    /** Nút dừng ($action = kill_process) hoặc giảm ưu tiên (renice) cho các tiến trình được phép; null nếu không có. */
    public static function processButton(string $label, string $action, array $processes, array $pinfo): ?array
    {
        $tokens = [];
        $names = [];
        foreach ($processes as $p) {
            $info = $pinfo[$p['pid']] ?? null;
            if (self::killBlockedReason($p, $info) === '') {
                $tokens[] = $p['pid'] . ':' . $info['start'];
                $names[] = $p['pid'] . ' ' . mb_strimwidth((string) $p['command'], 0, 70, '…');
            }
        }
        $tokens = array_slice($tokens, 0, self::MAX_ITEMS);
        if ($tokens === []) {
            return null;
        }
        $list = implode("\n", array_slice($names, 0, 8)) . (count($names) > 8 ? "\n… và " . (count($names) - 8) . ' tiến trình khác' : '');

        return self::postButton($label . ' (' . count($tokens) . ')', $action === 'renice'
            ? "Giảm độ ưu tiên CPU và ổ đĩa của các tiến trình này? Việc đang chạy vẫn tiếp tục nhưng lâu xong hơn.\n" . $list
            : "Dừng các tiến trình này? Việc đang chạy dở sẽ bị huỷ.\n" . $list, $action, ['pids' => $tokens]);
    }

    /** @param array<string> $sites */
    public static function ruleButton(string $label, string $confirm, array $sites, array $keys, array $current): ?array
    {
        $tokens = [];
        foreach ($sites as $site) {
            foreach ($keys as $key) {
                if (SiteAttackBlocker::isValidSiteName((string) $site) && !in_array($key, $current[$site] ?? [], true)) {
                    $tokens[] = $site . '|' . $key;
                }
            }
        }

        return $tokens === [] ? null : self::postButton($label, $confirm, 'block_bots', ['bots' => $tokens]);
    }

    public static function wpCronButton(string $site, array $done): ?array
    {
        if (!SiteAttackBlocker::isValidSiteName($site) || in_array($site, $done, true)) {
            return null;
        }

        return self::postButton('Chuyển sang cron hệ thống', 'Thêm DISABLE_WP_CRON vào wp-config.php của ' . $site
            . " và chạy wp-cron bằng cron hệ thống 10 phút/lần?\nFile cũ được sao lưu vào /root/cpu-doctor-backup. Có thể hoàn tác trên trang.", 'wp_cron', ['site' => $site]);
    }

    public static function blockIpButton(array $ips): ?array
    {
        $ips = array_slice(array_values($ips), 0, CpuDoctor::MAX_BLOCK_PER_RUN);

        return $ips === [] ? null : self::postButton('Chặn ' . count($ips) . ' IP nghi vấn', "Chặn các IP này trên toàn VPS và ngắt kết nối đang mở?\n"
            . implode(', ', array_slice($ips, 0, 15)) . (count($ips) > 15 ? ', …' : ''), 'block', ['ips' => $ips]);
    }

    /**
     * Khuyến nghị dạng chuỗi hoặc [chuỗi, nút|null, ...] => ['actions' => [chuỗi], 'buttons' => [thứ tự => [nút]]].
     */
    public static function splitActions(array $items): array
    {
        $buttons = [];
        foreach ($items as $item) {
            $parts = (array) $item;
            $text = (string) array_shift($parts);
            if ($text !== '') {
                $buttons[$text] = array_merge($buttons[$text] ?? [], array_values(array_filter($parts)));
            }
        }

        return ['actions' => array_map('strval', array_keys($buttons)), 'buttons' => array_values($buttons)];
    }

    /** @param array<string> $targets "ID:md5(truy vấn)" */
    public static function buildKillQueryScript(array $targets): string
    {
        return strtr(self::QUERY_SCRIPT, [
            '__TARGETS__' => self::targets($targets, '/^[1-9]\d{0,19}:[0-9a-f]{32}$/D', 'Chưa chọn truy vấn nào.'),
        ]);
    }

    private static function targets(array $targets, string $pattern, string $empty): string
    {
        $clean = [];
        foreach ($targets as $target) {
            if (!is_string($target) || !preg_match($pattern, $target)) {
                throw new InvalidArgumentException('Mục đã chọn không hợp lệ.');
            }
            $clean[$target] = $target;
        }
        if ($clean === []) {
            throw new InvalidArgumentException($empty);
        }
        if (count($clean) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('Tối đa ' . self::MAX_ITEMS . ' mục mỗi lần.');
        }

        return implode(' ', $clean);
    }

    /** Lý do trang không cho chọn tiến trình; rỗng = cho chọn. VPS vẫn kiểm tra lại khi dừng. */
    public static function killBlockedReason(array $process, ?array $info): string
    {
        if ($info === null || ($info['start'] ?? '') === '') {
            return 'dưới 5% CPU hoặc đã kết thúc';
        }
        $exe = (string) $info['exe'];
        if ($exe === '') {
            return 'luồng kernel';
        }
        if (strpos((string) $process['command'], 'php-fpm: master') === 0) {
            return 'dùng nút Khởi động lại PHP-FPM';
        }
        if (strpos($exe, '/www/server/panel/') === 0) {
            return 'aaPanel';
        }
        $match = static function (array $patterns, string $value): bool {
            foreach ($patterns as $pattern) {
                if (fnmatch($pattern, $value)) {
                    return true;
                }
            }
            return false;
        };

        return $match(self::SYSTEM_DIRS, $exe) && $match(self::PROTECTED_NAMES, (string) $process['name']) ? 'dịch vụ hệ thống' : '';
    }

    /** Khoá bot theo tên trong kết quả chẩn đoán; null = không cho chặn. */
    public static function botKey(string $name): ?string
    {
        foreach (self::BOTS as $key => [$label]) {
            if ($label === $name) {
                return $key;
            }
        }

        return null;
    }

    /** "GPTBot,CCBot" => ['GPTBot', 'CCBot'] (bỏ khoá lạ) */
    public static function parseBotKeys(string $text): array
    {
        return self::sortKeys(explode(',', trim($text)));
    }

    private static function sortKeys(array $keys): array
    {
        return array_values(array_intersect(array_merge(array_keys(self::BOTS), array_keys(self::EXTRA_RULES)), $keys));
    }

    public static function ruleLabel(string $key): string
    {
        return self::BOTS[$key][0] ?? self::EXTRA_RULES[$key] ?? $key;
    }

    /** Output của BOT_READ_SCRIPT => [site => [khoá bot]] */
    public static function parseBotRules(string $output): array
    {
        $rules = [];
        foreach (preg_split('/\r?\n/', $output) as $line) {
            $f = explode("\t", $line);
            if ($f[0] === 'BOTRULE' && count($f) >= 3 && SiteAttackBlocker::isValidSiteName($f[1])) {
                $rules[$f[1]] = self::parseBotKeys($f[2]);
            }
        }

        return $rules;
    }

    /**
     * Luật mới của các website bị thay đổi.
     *
     * @param array<string,array<string>> $current luật đang có trên VPS
     * @param array<string> $tokens "website|khoá bot"
     * @return array<string,array<string>> mảng rỗng = xoá file luật
     */
    public static function planBotRules(string $action, array $current, array $tokens): array
    {
        if (!in_array($action, ['block', 'unblock'], true)) {
            throw new InvalidArgumentException('Thao tác bot không hợp lệ.');
        }
        $changes = [];
        foreach ($tokens as $token) {
            $parts = is_string($token) ? explode('|', $token) : [];
            if (count($parts) !== 2 || !SiteAttackBlocker::isValidSiteName($parts[0]) || !isset(self::BOTS[$parts[1]]) && !isset(self::EXTRA_RULES[$parts[1]])) {
                throw new InvalidArgumentException('Mục đã chọn không hợp lệ.');
            }
            [$site, $key] = $parts;
            $keys = $changes[$site] ?? $current[$site] ?? [];
            $changes[$site] = $action === 'block' ? array_merge($keys, [$key]) : array_diff($keys, [$key]);
        }
        if ($changes === []) {
            throw new InvalidArgumentException('Chưa chọn bot nào.');
        }

        return array_map(static fn ($keys) => self::sortKeys($keys), $changes);
    }

    public static function buildBotConf(array $keys): string
    {
        $regex = implode('|', array_map(static fn ($key) => self::BOTS[$key][1], array_intersect($keys, array_keys(self::BOTS))));
        $conf = '# cpu-doctor-bots: ' . implode(',', $keys) . "\n";
        if ($regex !== '') {
            $conf .= '# cpu-doctor-re: ' . $regex . "\n" . 'if ($http_user_agent ~* "(' . $regex . ')") { return 403; }' . "\n";
        }
        if (in_array('xmlrpc', $keys, true)) {
            $conf .= 'if ($uri ~* "/xmlrpc\.php$") { return 403; }' . "\n";
        }
        if (in_array('botsearch', $keys, true)) {
            // nginx không có AND trong if: ghép hai điều kiện qua biến. Googlebot/Bingbot không bị chặn.
            $conf .= 'set $cd_botsearch "";' . "\n"
                . 'if ($arg_s != "") { set $cd_botsearch "s"; }' . "\n"
                . 'if ($http_user_agent ~* "^(?!.*(googlebot|bingbot)).*(bot|crawl|spider|slurp)") { set $cd_botsearch "${cd_botsearch}b"; }' . "\n"
                . 'if ($cd_botsearch = "sb") { return 403; }' . "\n";
        }

        return $conf;
    }

    public static function buildBotApplyScript(array $changes): string
    {
        $puts = [];
        foreach ($changes as $site => $keys) {
            SiteAttackBlocker::assertSiteName((string) $site);
            $puts[] = "put '" . $site . "' '" . ($keys === [] ? '' : base64_encode(self::buildBotConf($keys))) . "'";
        }

        return strtr(self::BOT_APPLY_SCRIPT, ['__PUTS__' => implode("\n", $puts)]);
    }

    /** @return array{ok:array<string>,failed:array<string>} */
    public static function parseResult(string $output): array
    {
        if (preg_match('/^__CD_ERR__ (.+)$/m', $output, $m)) {
            throw new RuntimeException(trim($m[1]));
        }
        if (!preg_match('/^__CD_DONE__\s*$/m', $output)) {
            throw new RuntimeException('Script xử lý không chạy hết. Hãy kiểm tra lại VPS trước khi thử lại.');
        }
        preg_match_all('/^__CD_OK__ (.+)$/m', $output, $ok);
        preg_match_all('/^__CD_FAIL__ (.+)$/m', $output, $failed);

        return ['ok' => array_map('trim', $ok[1]), 'failed' => array_map('trim', $failed[1])];
    }

    public static function resultMessage(string $verb, string $noun, array $result): string
    {
        return $verb . ' ' . count($result['ok']) . ' ' . $noun . ($result['ok'] !== [] ? ': ' . implode(', ', $result['ok']) : '') . '.'
            . ($result['failed'] !== [] ? "\nKhông xử lý được:\n- " . implode("\n- ", $result['failed']) : '');
    }
}
