<?php

declare(strict_types=1);

/**
 * Quét webshell / mã độc PHP trong /www/wwwroot của VPS aaPanel qua SSH,
 * cách ly (không xoá) file nghi vấn và khôi phục lại khi cần.
 */
final class WebshellScanner
{
    public const WEB_ROOT = '/www/wwwroot';
    public const QUARANTINE_ROOT = '/root/webshell-quarantine';
    public const MAX_HITS = 800;
    public const MAX_QUARANTINE_PER_RUN = 300;
    public const SITE_TIMEOUT = 600;
    public const JOB_ROOT = '/root/.ws-scan';
    public const MAX_OUTPUT_BYTES = 4194304;

    /** Mẫu grep (ERE), mỗi dòng một mẫu. Phân loại lại bằng RULES khi đọc kết quả. */
    private const GREP_PATTERNS = <<<'PAT'
include ?"\\160\\x68\\141\\x72
__HALT_COMPILER\(\); ?\?>
readfile\(__FILE__\)
(eval|assert)[[:space:]]*\([[:space:]]*@?(base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|rawurldecode|hex2bin)[[:space:]]*\(
(assert|eval|system|passthru|shell_exec|exec|popen|proc_open|pcntl_exec)[[:space:]]*\([[:space:]]*@?(stripslashes\()?\$_(POST|GET|REQUEST|COOKIE|SERVER)
preg_replace[[:space:]]*\([[:space:]]*['"]/[^'"/]{0,200}/[a-zA-Z]*e[a-zA-Z]*['"][[:space:]]*,
preg_replace[[:space:]]*\([[:space:]]*['"]#[^'"#]{0,200}#[a-zA-Z]*e[a-zA-Z]*['"][[:space:]]*,
preg_replace[[:space:]]*\([[:space:]]*['"]~[^'"~]{0,200}~[a-zA-Z]*e[a-zA-Z]*['"][[:space:]]*,
preg_replace[[:space:]]*\([[:space:]]*['"]%[^'"%]{0,200}%[a-zA-Z]*e[a-zA-Z]*['"][[:space:]]*,
preg_replace[[:space:]]*\([[:space:]]*['"]\|[^'"|]{0,200}\|[a-zA-Z]*e[a-zA-Z]*['"][[:space:]]*,
preg_replace[[:space:]]*\([[:space:]]*['"]![^'"!]{0,200}![a-zA-Z]*e[a-zA-Z]*['"][[:space:]]*,
create_function[[:space:]]*\([^)]*\$_(POST|GET|REQUEST|COOKIE)
\$\{"\\x47\\x4c\\x4f\\x42\\x41\\x4c\\x53"\}
(FilesMan|WSO_VERSION|b374k|IndoXploit|AlfaTeam|alfa-shell|c99shell|r57shell|Mini Shell|marijuana shell|Tiny File Manager|WPR-OWNED|wpr-owned)
move_uploaded_file[[:space:]]*\([^;]*\$_FILES[^;]*,[^;]*\$_(POST|GET|REQUEST)
@?\$_(POST|GET|REQUEST|COOKIE)\[[^]]{1,40}\][[:space:]]*\([[:space:]]*@?\$_(POST|GET|REQUEST|COOKIE)
(base64_decode|gzinflate|gzuncompress|str_rot13)[[:space:]]*\([[:space:]]*(base64_decode|gzinflate|gzuncompress|str_rot13|strrev)[[:space:]]*\(
\$[a-zA-Z0-9_]{1,30}[[:space:]]*=[[:space:]]*['"][A-Za-z0-9+/=]{2000}
PAT;

    /** rule => [regex trên đoạn khớp, mức độ, mô tả] */
    public const RULES = [
        'phar_loader' => ['#\\\\160\\\\x68\\\\141\\\\x72|__HALT_COMPILER#', 'high', 'File PHAR ngụy trang thành PHP (webshell nạp mã ẩn)'],
        'readfile_self' => ['#readfile\(__FILE__\)#', 'high', 'Tự in mã nguồn của chính nó (kiểu webshell sysu)'],
        'eval_decode' => ['#(eval|assert)\s*\(\s*@?(base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|rawurldecode|hex2bin)#i', 'high', 'eval mã bị mã hoá'],
        'request_exec' => ['#(assert|eval|system|passthru|shell_exec|exec|popen|proc_open|pcntl_exec)\s*\(\s*@?(stripslashes\()?\$_(POST|GET|REQUEST|COOKIE|SERVER)#i', 'high', 'Chạy lệnh/mã lấy trực tiếp từ request'],
        'preg_e' => ['#preg_replace#i', 'high', 'preg_replace với cờ /e (chạy mã)'],
        'create_function' => ['#create_function#i', 'high', 'create_function với dữ liệu request'],
        'globals_obf' => ['#\\\\x47\\\\x4c\\\\x4f#', 'high', 'Mã làm rối kiểu ${"GLOBALS"}'],
        'shell_name' => ['#FilesMan|WSO_VERSION|b374k|IndoXploit|AlfaTeam|alfa-shell|c99shell|r57shell|Mini Shell|marijuana shell|Tiny File Manager|WPR-OWNED#i', 'high', 'Tên webshell / trình quản lý file đã biết'],
        'upload_handler' => ['#move_uploaded_file#i', 'high', 'Nhận file upload và lưu theo đường dẫn từ request'],
        'dynamic_call' => ['#\$_(POST|GET|REQUEST|COOKIE)\[[^\]]{1,40}\]\s*\(#i', 'high', 'Gọi hàm có tên lấy từ request'],
        'nested_decode' => ['#(base64_decode|gzinflate|gzuncompress|str_rot13)\s*\(\s*(base64_decode|gzinflate|gzuncompress|str_rot13|strrev)#i', 'medium', 'Giải mã lồng nhiều lớp'],
        'long_base64' => ['#=\s*[\'"][A-Za-z0-9+/=]{200,}#', 'medium', 'Chuỗi base64 rất dài (mã bị làm rối)'],
    ];

    public const SEVERITY_ORDER = ['high' => 0, 'medium' => 1, 'low' => 2];

    /** Plugin bảo mật hay chứa chữ ký mã độc trong cơ sở dữ liệu của nó: hạ mức để giảm báo nhầm. */
    private const SECURITY_PLUGINS_RX = '#/wp-content/plugins/(wordfence|sucuri-scanner|all-in-one-wp-security-and-firewall|malcare-security|better-wp-security|ithemes-security-pro|defender-security|ninjafirewall|wp-cerber|anti-malware|gotmls|wpscan|security-malware-firewall|bulletproof-security|wp-simple-firewall|mainwp-child|updraftplus|wp-file-manager|file-manager-advanced)/#i';

    private const WP_ROOT_CORE = [
        'index.php', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php', 'wp-config.php',
        'wp-config-sample.php', 'wp-cron.php', 'wp-links-opml.php', 'wp-load.php', 'wp-login.php',
        'wp-mail.php', 'wp-settings.php', 'wp-signup.php', 'wp-trackback.php', 'xmlrpc.php', 'wordfence-waf.php',
    ];

    private const SCAN_SCRIPT = <<<'BASH'
set -u
ROOT=__ROOT__
QROOT=__QROOT__
DAYS=__DAYS__
MAXHITS=__MAXHITS__
PROG=${WS_PROGRESS:-/dev/null}
[ -d "$ROOT" ] || { echo "ERR	Không có thư mục $ROOT"; exit 0; }
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
cat > "$T/pat" <<'PATEOF'
__PATTERNS__
PATEOF
AGE=""; [ "$DAYS" -gt 0 ] && AGE="-ctime -$DAYS"
SITES=(); for d in "$ROOT"/*/; do [ -d "$d" ] && SITES+=("${d%/}"); done
TOTAL=${#SITES[@]}; I=0; HITS=0
printf 'SYS\ttotal\t%s\n' "$TOTAL"
for d in "${SITES[@]}"; do
  I=$((I+1)); s=$(basename "$d")
  printf '%s\t%s\t%s\n' "$I" "$TOTAL" "$s" > "$PROG"
  printf 'SITE\t%s\n' "$s"
  timeout __SITE_TIMEOUT__ find "$d" \( -path '*/wp-content/cache' -o -name node_modules -o -name .git \) -prune -o -type f \
    \( -iname '*.php' -o -iname '*.phtml' -o -iname '*.php[0-9]' -o -iname '*.phar' -o -iname '*.inc' -o -iname '*.ico' \) \
    -size -600k $AGE -print0 > "$T/list" 2>/dev/null
  printf 'SYS\tfiles\t%s\n' "$(tr -cd '\0' < "$T/list" | wc -c)"
  if [ "$HITS" -lt "$MAXHITS" ]; then
    timeout __SITE_TIMEOUT__ xargs -0 -r -P2 grep -HZoE -m1 -f "$T/pat" < "$T/list" 2>/dev/null \
      | tr '\0' '\t' | awk -F'\t' '!seen[$1]++' | head -n $((MAXHITS - HITS)) > "$T/hits"
    while IFS=$'\t' read -r f m; do
      st=$(stat -c '%s	%Y	%Z	%U' "$f" 2>/dev/null) || continue
      m=$(printf '%s' "$m" | tr -d '\t\r\n' | cut -c1-160)
      printf 'H\t%s\t%s\t%s\n' "$f" "$st" "$m"
    done < "$T/hits"
    HITS=$((HITS + $(grep -c . "$T/hits")))
  fi
  # PHP trong thư mục uploads
  if [ -d "$d/wp-content/uploads" ]; then
    find "$d/wp-content/uploads" -type f \( -iname '*.php' -o -iname '*.phtml' -o -iname '*.php[0-9]' -o -iname '*.phar' \) 2>/dev/null | head -n 100 | while read -r f; do
      printf 'U\t%s\t%s\n' "$f" "$(stat -c '%s	%Y	%Z	%U' "$f" 2>/dev/null)"
    done
  fi
  # File PHP lạ ở thư mục gốc site WordPress
  if [ -f "$d/wp-config.php" ]; then
    for f in "$d"/*.php; do
      [ -f "$f" ] || continue
      case "${f##*/}" in __CORE_CASE__) continue;; esac
      printf 'R\t%s\t%s\n' "$f" "$(stat -c '%s	%Y	%Z	%U' "$f" 2>/dev/null)"
    done
  fi
  # auto_prepend_file / handler PHP trong .user.ini, .htaccess
  for f in "$d/.user.ini" "$d/.htaccess" "$d/wp-content/uploads/.htaccess"; do
    [ -f "$f" ] || continue
    grep -nE 'auto_prepend_file|auto_append_file|SetHandler[[:space:]]+application/x-httpd-php|AddHandler[^#]*(jpe?g|png|gif|ico|txt)|AddType[^#]*php[^#]*(jpe?g|png|gif|ico|txt)' "$f" 2>/dev/null | head -3 | while read -r line; do
      printf 'X\t%s\t%s\n' "$f" "$(printf '%s' "$line" | tr -d '\t\r' | cut -c1-200)"
    done
  done
done
printf '%s\t%s\t\n' "$TOTAL" "$TOTAL" > "$PROG"
# Các đợt đã cách ly
if [ -d "$QROOT" ]; then
  for b in "$QROOT"/*/; do
    [ -f "$b/MANIFEST.tsv" ] || continue
    n=$(grep -c . "$b/MANIFEST.tsv" 2>/dev/null)
    k=$(head -c 20 "$b/KIND" 2>/dev/null | tr -cd 'a-z')
    printf 'Q\t%s\t%s\t%s\n' "$(basename "$b")" "$n" "${k:-quarantine}"
  done
fi
echo "SYS	done	1"
BASH;

    /** Chạy quét nền trên VPS (setsid + nohup) để request web không phải chờ. */
    private const START_SCRIPT = <<<'BASH'
set -u
BASE=__JOBROOT__
J="$BASE/__JOB__"
mkdir -p "$J" && chmod 700 "$BASE" "$J" || { echo "__WS_ERR__	Không tạo được $J"; exit 0; }
find "$BASE" -mindepth 1 -maxdepth 1 -type d -mmin +2880 -exec rm -rf {} + 2>/dev/null
for p in "$BASE"/*/pid; do
  [ -f "$p" ] || continue
  other=$(dirname "$p"); [ "$other" = "$J" ] && continue
  pid=$(cat "$p" 2>/dev/null)
  if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then rm -rf "$J"; printf '__WS_BUSY__\t%s\n' "$(basename "$other")"; exit 0; fi
done
printf '%s' '__SCRIPT__' | base64 -d > "$J/scan.sh"
printf '0\t0\t\n' > "$J/progress"
: > "$J/out.tsv"
WS_PROGRESS="$J/progress" nohup setsid nice -n 19 ionice -c3 bash "$J/scan.sh" > "$J/out.tsv" 2>/dev/null < /dev/null &
echo $! > "$J/pid"
printf '__WS_STARTED__\t%s\n' '__JOB__'
BASH;

    private const POLL_SCRIPT = <<<'BASH'
set -u
J=__JOBROOT__/__JOB__
[ -d "$J" ] || { echo "__WS_ERR__	Không còn lượt quét này trên VPS (đã quá 2 ngày hoặc bị dừng)."; exit 0; }
pid=$(cat "$J/pid" 2>/dev/null); run=0
[ -n "$pid" ] && kill -0 "$pid" 2>/dev/null && run=1
size=$(stat -c %s "$J/out.tsv" 2>/dev/null || echo 0)
printf '__WS_JOB__\t%s\t%s\t%s\n' "$run" "$size" "$(head -n1 "$J/progress" 2>/dev/null)"
if [ "$size" != "__KNOWN__" ]; then printf '__WS_OUT__\t%s\n' "$(head -c __MAXOUT__ "$J/out.tsv" | base64 -w0)"; fi
BASH;

    private const CANCEL_SCRIPT = <<<'BASH'
set -u
J=__JOBROOT__/__JOB__
pid=$(cat "$J/pid" 2>/dev/null)
[ -n "$pid" ] && kill -TERM -- "-$pid" 2>/dev/null
[ -n "$pid" ] && kill -TERM "$pid" 2>/dev/null
rm -rf "$J"
echo "__WS_DONE__"
BASH;

    private const QUARANTINE_SCRIPT = <<<'BASH'
set -u
ROOT=__ROOT__
QROOT=__QROOT__
MODE=__MODE__
B="$QROOT/$(date +%Y%m%d-%H%M%S)"
while [ -e "$B" ]; do sleep 1; B="$QROOT/$(date +%Y%m%d-%H%M%S)"; done
if [ "$MODE" = delete ]; then
  mkdir -p "$QROOT" && chmod 700 "$QROOT" || { echo "__WS_ERR__	Không tạo được $QROOT"; exit 0; }
else
  mkdir -p "$B" && chmod 700 "$QROOT" "$B" || { echo "__WS_ERR__	Không tạo được $B"; exit 0; }
fi
LIST=$(printf '%s' '__PATHS__' | base64 -d)
code() { curl -sk -o /dev/null -w '%{http_code}' --max-time 15 -H "Host: $1" "https://127.0.0.1/" 2>/dev/null || echo 000; }
SITES=$(printf '%s\n' "$LIST" | sed -n "s#^$ROOT/\([^/]*\)/.*#\1#p" | sort -u)
declare -A BEFORE
for s in $SITES; do BEFORE[$s]=$(code "$s"); done
printf '%s\n' "$LIST" | while IFS= read -r f; do
  [ -n "$f" ] || continue
  real=$(readlink -f -- "$f" 2>/dev/null)
  if [ ! -f "$f" ] || [ -L "$f" ] || [ "$real" != "$f" ]; then printf '__WS_FAIL__\t%s\tkhông còn file hoặc là symlink\n' "$f"; continue; fi
  case "$real" in "$ROOT"/*/*) ;; *) printf '__WS_FAIL__\t%s\tngoài %s\n' "$f" "$ROOT"; continue;; esac
  rel=${f#"$ROOT"/}
  meta=$(stat -c '%s	%Y	%U:%G	%a' -- "$f")
  sum=$(sha256sum -- "$f" | cut -c1-64)
  # Webshell hay tự đặt chattr +i để chống xoá: gỡ cờ trước khi xử lý.
  lsattr -d -- "$f" 2>/dev/null | awk '{print $1}' | grep -q i && chattr -i -- "$f" 2>/dev/null
  if [ "$MODE" = delete ]; then
    if rm -f -- "$f" && [ ! -e "$f" ]; then
      printf '%s\t%s\t%s\t%s\n' "$(date '+%F %T')" "$f" "$meta" "$sum" >> "$QROOT/DELETED.log"
      printf '__WS_OK__\t%s\n' "$f"
    else
      printf '__WS_FAIL__\t%s\trm lỗi\n' "$f"
    fi
    continue
  fi
  mkdir -p -- "$B/files/$(dirname -- "$rel")"
  if mv -- "$f" "$B/files/$rel"; then
    printf '%s\t%s\t%s\n' "$rel" "$meta" "$sum" >> "$B/MANIFEST.tsv"
    printf '__WS_OK__\t%s\n' "$f"
  else
    printf '__WS_FAIL__\t%s\tmv lỗi\n' "$f"
  fi
done
if [ "$MODE" = delete ]; then
  chmod 600 "$QROOT/DELETED.log" 2>/dev/null
  echo "__WS_BATCH__	"
else
  chmod -R go-rwx "$B"
  [ -f "$B/MANIFEST.tsv" ] || { rm -rf "$B"; echo "__WS_BATCH__	"; exit 0; }
  echo quarantine > "$B/KIND"
  printf '__WS_BATCH__\t%s\n' "$(basename "$B")"
fi
for s in $SITES; do printf '__WS_HTTP__\t%s\t%s\t%s\n' "$s" "${BEFORE[$s]}" "$(code "$s")"; done
BASH;

    private const RESTORE_SCRIPT = <<<'BASH'
set -u
ROOT=__ROOT__
B=__QROOT__/__BATCH__
[ -f "$B/MANIFEST.tsv" ] || { echo "__WS_ERR__	Không có đợt cách ly __BATCH__"; exit 0; }
LEFT=$(mktemp)
# Đợt "làm sạch" lưu bản gốc của file vẫn còn trên site: khôi phục thì ghi đè bản đã làm sạch.
OVER=0; grep -qx clean "$B/KIND" 2>/dev/null && OVER=1
while IFS=$'\t' read -r rel size mtime owner mode sum; do
  [ -n "$rel" ] || continue
  src="$B/files/$rel"; dst="$ROOT/$rel"
  case "$rel" in *..*|/*) printf '__WS_FAIL__\t%s\tđường dẫn lạ\n' "$rel"; continue;; esac
  if [ ! -f "$src" ]; then printf '__WS_FAIL__\t%s\tkhông thấy trong kho cách ly\n' "$dst"; continue; fi
  if [ -L "$dst" ] || { [ -e "$dst" ] && [ "$OVER" != 1 ]; }; then printf '__WS_FAIL__\t%s\tđã có file cùng tên\n' "$dst"; printf '%s\t%s\t%s\t%s\t%s\t%s\n' "$rel" "$size" "$mtime" "$owner" "$mode" "$sum" >> "$LEFT"; continue; fi
  mkdir -p -- "$(dirname -- "$dst")"
  imm=0
  if [ -e "$dst" ]; then lsattr -d -- "$dst" 2>/dev/null | awk '{print $1}' | grep -q i && { imm=1; chattr -i -- "$dst" 2>/dev/null; }; fi
  if mv -f -- "$src" "$dst"; then chown "$owner" -- "$dst" 2>/dev/null; chmod "$mode" -- "$dst" 2>/dev/null; [ "$imm" = 1 ] && chattr +i -- "$dst" 2>/dev/null; printf '__WS_OK__\t%s\n' "$dst"
  else printf '__WS_FAIL__\t%s\tmv lỗi\n' "$dst"; printf '%s\t%s\t%s\t%s\t%s\t%s\n' "$rel" "$size" "$mtime" "$owner" "$mode" "$sum" >> "$LEFT"; fi
done < "$B/MANIFEST.tsv"
cat "$B/MANIFEST.tsv" >> "$B/MANIFEST.restored"
if [ -s "$LEFT" ]; then mv "$LEFT" "$B/MANIFEST.tsv"; else rm -f "$LEFT" "$B/MANIFEST.tsv"; fi
echo "__WS_DONE__"
BASH;

    private const PREVIEW_SCRIPT = <<<'BASH'
set -u
f=__PATH__
real=$(readlink -f -- "$f" 2>/dev/null)
case "$real" in __ROOT__/*/*) ;; *) echo "__WS_ERR__	File nằm ngoài __ROOT__"; exit 0;; esac
[ -f "$real" ] || { echo "__WS_ERR__	Không còn file"; exit 0; }
printf '__WS_STAT__\t%s\n' "$(stat -c '%s	%y	%z	%U:%G	%a' -- "$real")"
printf '__WS_SHA__\t%s\n' "$(sha256sum -- "$real" | cut -c1-64)"
printf '__WS_HEAD__\t%s\n' "$(head -c 6000 -- "$real" | base64 -w0)"
BASH;

    /** Đọc toàn bộ file (tối đa MAX_CLEAN_BYTES) để làm sạch. */
    private const FETCH_SCRIPT = <<<'BASH'
set -u
f=__PATH__
real=$(readlink -f -- "$f" 2>/dev/null)
if [ ! -f "$f" ] || [ -L "$f" ] || [ "$real" != "$f" ]; then echo "__WS_ERR__	Không còn file hoặc file là symlink"; exit 0; fi
case "$real" in __ROOT__/*/*) ;; *) echo "__WS_ERR__	File nằm ngoài __ROOT__"; exit 0;; esac
size=$(stat -c %s -- "$f")
[ "$size" -le __MAXBYTES__ ] || { echo "__WS_ERR__	File lớn hơn __MAXBYTES__ byte, không tự làm sạch được."; exit 0; }
printf '__WS_STAT__\t%s\n' "$(stat -c '%s	%y	%z	%U:%G	%a' -- "$f")"
printf '__WS_SHA__\t%s\n' "$(sha256sum -- "$f" | cut -c1-64)"
printf '__WS_BODY__\t%s\n' "$(base64 -w0 -- "$f")"
BASH;

    /**
     * Ghi bản đã làm sạch: kiểm tra sha256 chưa đổi, sao lưu bản gốc vào kho cách ly (đợt KIND=clean),
     * kiểm tra cú pháp PHP, giữ chủ sở hữu/quyền/chattr +i, so HTTP trang chủ và tự hoàn tác nếu site lỗi.
     */
    private const CLEAN_WRITE_SCRIPT = <<<'BASH'
set -u
ROOT=__ROOT__
QROOT=__QROOT__
f=__PATH__
UP=__UPLOAD__
SITE=__SITE__
trap 'rm -f "$UP"' EXIT
real=$(readlink -f -- "$f" 2>/dev/null)
if [ ! -f "$f" ] || [ -L "$f" ] || [ "$real" != "$f" ]; then echo "__WS_ERR__	Không còn file hoặc file là symlink"; exit 0; fi
case "$real" in "$ROOT"/*/*) ;; *) echo "__WS_ERR__	File nằm ngoài $ROOT"; exit 0;; esac
[ "$(sha256sum -- "$f" | cut -c1-64)" = __SHA__ ] || { echo "__WS_ERR__	File đã thay đổi kể từ lúc xem trước. Hãy bấm Làm sạch lại."; exit 0; }
[ -f "$UP" ] || { echo "__WS_ERR__	Không nhận được nội dung mới."; exit 0; }
T=$(mktemp "$(dirname -- "$f")/.ws-clean.XXXXXX") || { echo "__WS_ERR__	Không tạo được file tạm"; exit 0; }
base64 -d "$UP" > "$T" 2>/dev/null || { rm -f "$T"; echo "__WS_ERR__	Nội dung mới bị hỏng khi truyền."; exit 0; }
[ "$(sha256sum -- "$T" | cut -c1-64)" = __NEWSHA__ ] || { rm -f "$T"; echo "__WS_ERR__	Nội dung mới bị hỏng khi truyền."; exit 0; }
case "$f" in
  *.php|*.phtml|*.inc|*.php[0-9])
    PHPBIN=$(ls -d /www/server/php/*/bin/php 2>/dev/null | sort -V | tail -n1)
    [ -n "$PHPBIN" ] || PHPBIN=$(command -v php 2>/dev/null)
    if [ -n "$PHPBIN" ]; then
      if ! out=$("$PHPBIN" -n -l "$T" 2>&1); then
        rm -f "$T"
        printf '__WS_ERR__\tBản làm sạch bị lỗi cú pháp PHP nên không ghi: %s\n' "$(printf '%s' "$out" | tr '\t\r\n' '   ' | cut -c1-300)"
        exit 0
      fi
    fi;;
esac
code() { curl -sk -o /dev/null -w '%{http_code}' --max-time 15 -H "Host: $1" "https://127.0.0.1/" 2>/dev/null || echo 000; }
B="$QROOT/$(date +%Y%m%d-%H%M%S)"
while [ -e "$B" ]; do sleep 1; B="$QROOT/$(date +%Y%m%d-%H%M%S)"; done
rel=${f#"$ROOT"/}
mkdir -p -- "$B/files/$(dirname -- "$rel")" && chmod 700 "$QROOT" "$B" || { rm -f "$T"; echo "__WS_ERR__	Không tạo được $B"; exit 0; }
echo clean > "$B/KIND"
cp -p -- "$f" "$B/files/$rel" || { rm -f "$T"; rm -rf "$B"; echo "__WS_ERR__	Không sao lưu được bản gốc"; exit 0; }
printf '%s\t%s\t%s\n' "$rel" "$(stat -c '%s	%Y	%U:%G	%a' -- "$f")" __SHA__ > "$B/MANIFEST.tsv"
chmod -R go-rwx "$B"
before=$(code "$SITE")
imm=0; lsattr -d -- "$f" 2>/dev/null | awk '{print $1}' | grep -q i && { imm=1; chattr -i -- "$f" 2>/dev/null; }
chown --reference="$f" -- "$T" 2>/dev/null; chmod --reference="$f" -- "$T" 2>/dev/null
if ! mv -f -- "$T" "$f"; then rm -f "$T"; [ "$imm" = 1 ] && chattr +i -- "$f"; rm -rf "$B"; echo "__WS_ERR__	Không ghi được file"; exit 0; fi
[ "$imm" = 1 ] && chattr +i -- "$f" 2>/dev/null
sleep 1
after=$(code "$SITE")
case "$before" in 2*|3*)
  case "$after" in 5*|000)
    [ "$imm" = 1 ] && chattr -i -- "$f" 2>/dev/null
    cp -p -- "$B/files/$rel" "$f"
    [ "$imm" = 1 ] && chattr +i -- "$f" 2>/dev/null
    rm -rf "$B"
    printf '__WS_HTTP__\t%s\t%s\t%s\n' "$SITE" "$before" "$after"
    printf '__WS_FAIL__\t%s\ttrang chủ lỗi HTTP %s sau khi làm sạch nên đã trả lại file gốc\n' "$f" "$after"
    exit 0;;
  esac;;
esac
printf '__WS_OK__\t%s\n' "$f"
printf '__WS_BATCH__\t%s\n' "$(basename "$B")"
printf '__WS_HTTP__\t%s\t%s\t%s\n' "$SITE" "$before" "$after"
BASH;

    private const PURGE_SCRIPT = <<<'BASH'
set -u
B=__QROOT__/__BATCH__
[ -d "$B" ] || { echo "__WS_ERR__	Không có đợt __BATCH__"; exit 0; }
n=$(grep -c . "$B/MANIFEST.tsv" 2>/dev/null || echo 0)
printf '%s\tpurge\t__BATCH__\t%s file\n' "$(date '+%F %T')" "$n" >> __QROOT__/DELETED.log
rm -rf -- "$B"
echo "__WS_DONE__"
BASH;

    public const MAX_CLEAN_BYTES = 1048576;
    public const UPLOAD_CHUNK = 65536;

    /** Mẫu tìm câu lệnh mã độc khi làm sạch (chỉ những dấu hiệu gần như không có trong mã hợp lệ). */
    private const CLEAN_RULES = [
        'phar_loader' => ['#\\\\160\\\\x68\\\\141\\\\x72#i', 'Nạp PHAR ngụy trang'],
        'readfile_self' => ['#readfile\s*\(\s*__FILE__\s*\)#i', 'Tự in mã nguồn của chính nó'],
        'eval_decode' => ['#(eval|assert)\s*\(\s*@?\s*(base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|rawurldecode|hex2bin)\s*\(#i', 'eval mã bị mã hoá'],
        'request_exec' => ['#(assert|eval|system|passthru|shell_exec|exec|popen|proc_open|pcntl_exec)\s*\(\s*@?\s*(stripslashes\s*\()?\s*\$_(POST|GET|REQUEST|COOKIE|SERVER)#i', 'Chạy lệnh/mã lấy từ request'],
        'globals_obf' => ['#\$\{\s*["\']\\\\x47\\\\x4c\\\\x4f#i', 'Mã làm rối kiểu ${"GLOBALS"}'],
        'shell_name' => ['#FilesMan|WSO_VERSION|b374k|IndoXploit|AlfaTeam|alfa-shell|c99shell|r57shell|marijuana shell|WPR-OWNED#i', 'Tên webshell đã biết'],
        'dynamic_call' => ['#\$_(POST|GET|REQUEST|COOKIE)\s*\[[^\]]{1,40}\]\s*\(#i', 'Gọi hàm có tên lấy từ request'],
        'create_function' => ['#create_function\s*\([^)]*\$_(POST|GET|REQUEST|COOKIE)#i', 'create_function với dữ liệu request'],
        'preg_e' => ['#preg_replace\s*\(\s*([\'"])([/\#~%|!]).{0,200}?\2[a-zA-Z]*e[a-zA-Z]*\1\s*,#i', 'preg_replace với cờ /e'],
        'eval_var_blob' => ['#(eval|assert)\s*\(\s*\$[a-zA-Z0-9_]+\s*\(\s*\$[a-zA-Z0-9_]+#i', 'eval kết quả hàm giải mã gán qua biến'],
        'eval_var' => ['#(?<![a-zA-Z0-9_>:$])(eval|assert)\s*\(\s*@?\s*\$[a-zA-Z_][a-zA-Z0-9_]*\s*\)#i', 'eval nội dung một biến'],
    ];

    /** Dòng cấu hình nạp thêm PHP trong .user.ini / .htaccess. */
    private const CONFIG_BAD_LINE = '#auto_prepend_file|auto_append_file|SetHandler\s+application/x-httpd-php|AddHandler[^\#]*(jpe?g|png|gif|ico|txt)|AddType[^\#]*php[^\#]*(jpe?g|png|gif|ico|txt)#i';

    public static function buildScanScript(int $days = 0): string
    {
        $days = max(0, min(3650, $days));
        $patterns = trim(self::GREP_PATTERNS);

        return strtr(self::SCAN_SCRIPT, [
            '__ROOT__' => self::shellQuote(self::WEB_ROOT),
            '__QROOT__' => self::shellQuote(self::QUARANTINE_ROOT),
            '__DAYS__' => (string) $days,
            '__MAXHITS__' => (string) self::MAX_HITS,
            '__SITE_TIMEOUT__' => (string) self::SITE_TIMEOUT,
            '__CORE_CASE__' => implode('|', self::WP_ROOT_CORE),
            '__PATTERNS__' => $patterns,
        ]);
    }

    public static function newJobId(): string
    {
        return date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    }

    public static function isValidJob(string $job): bool
    {
        return preg_match('/^\d{8}-\d{6}-[a-f0-9]{6}$/D', $job) === 1;
    }

    public static function buildStartScript(int $days, string $job): string
    {
        self::assertJob($job);

        return strtr(self::START_SCRIPT, [
            '__JOBROOT__' => self::shellQuote(self::JOB_ROOT),
            '__JOB__' => $job,
            '__SCRIPT__' => base64_encode(self::buildScanScript($days)),
        ]);
    }

    public static function buildPollScript(string $job, int $knownSize): string
    {
        self::assertJob($job);

        return strtr(self::POLL_SCRIPT, [
            '__JOBROOT__' => self::JOB_ROOT,
            '__JOB__' => $job,
            '__KNOWN__' => (string) max(-1, $knownSize),
            '__MAXOUT__' => (string) self::MAX_OUTPUT_BYTES,
        ]);
    }

    public static function buildCancelScript(string $job): string
    {
        self::assertJob($job);

        return strtr(self::CANCEL_SCRIPT, ['__JOBROOT__' => self::JOB_ROOT, '__JOB__' => $job]);
    }

    private static function assertJob(string $job): void
    {
        if (!self::isValidJob($job)) {
            throw new InvalidArgumentException('Mã lượt quét không hợp lệ.');
        }
    }

    /**
     * Đọc kết quả START_SCRIPT / POLL_SCRIPT.
     *
     * @return array{error: string, started: string, busy: string, running: bool, size: int, done_sites: int, total_sites: int, current: string, output: ?string}
     */
    public static function parseJobOutput(string $output): array
    {
        $r = ['error' => '', 'started' => '', 'busy' => '', 'running' => false, 'size' => 0,
            'done_sites' => 0, 'total_sites' => 0, 'current' => '', 'output' => null, 'polled' => false];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $p = explode("\t", $line);
            switch ($p[0]) {
                case '__WS_ERR__':
                    $r['error'] = (string) ($p[1] ?? 'Lỗi không rõ');
                    break;
                case '__WS_STARTED__':
                    $r['started'] = self::isValidJob((string) ($p[1] ?? '')) ? $p[1] : '';
                    break;
                case '__WS_BUSY__':
                    $r['busy'] = self::isValidJob((string) ($p[1] ?? '')) ? $p[1] : '';
                    break;
                case '__WS_JOB__':
                    $r['polled'] = true;
                    $r['running'] = ($p[1] ?? '0') === '1';
                    $r['size'] = (int) ($p[2] ?? 0);
                    $r['done_sites'] = (int) ($p[3] ?? 0);
                    $r['total_sites'] = (int) ($p[4] ?? 0);
                    $r['current'] = (string) ($p[5] ?? '');
                    break;
                case '__WS_OUT__':
                    $decoded = base64_decode((string) ($p[1] ?? ''), true);
                    $r['output'] = $decoded === false ? '' : $decoded;
                    break;
            }
        }

        return $r;
    }

    /** Khi quét còn đang chạy, bỏ dòng cuối có thể chưa ghi xong. */
    public static function completeLines(string $output, bool $running): string
    {
        if (!$running) {
            return $output;
        }
        $pos = strrpos($output, "\n");

        return $pos === false ? '' : substr($output, 0, $pos + 1);
    }

    /**
     * @param string[] $paths
     * @param string $mode move = chuyển vào kho cách ly; delete = xoá hẳn (chỉ ghi nhật ký DELETED.log)
     */
    public static function buildQuarantineScript(array $paths, string $mode = 'move'): string
    {
        if ($mode !== 'move' && $mode !== 'delete') {
            throw new InvalidArgumentException('Chế độ không hợp lệ.');
        }
        $paths = self::normalizePaths($paths);

        return strtr(self::QUARANTINE_SCRIPT, [
            '__ROOT__' => self::shellQuote(self::WEB_ROOT),
            '__QROOT__' => self::shellQuote(self::QUARANTINE_ROOT),
            '__MODE__' => $mode,
            '__PATHS__' => base64_encode(implode("\n", $paths)),
        ]);
    }

    /** @param string[] $paths */
    public static function buildDeleteScript(array $paths): string
    {
        return self::buildQuarantineScript($paths, 'delete');
    }

    public static function buildPurgeScript(string $batch): string
    {
        if (!self::isValidBatch($batch)) {
            throw new InvalidArgumentException('Tên đợt cách ly không hợp lệ.');
        }

        return strtr(self::PURGE_SCRIPT, ['__QROOT__' => self::QUARANTINE_ROOT, '__BATCH__' => $batch]);
    }

    public static function buildFetchScript(string $path): string
    {
        $path = self::normalizePaths([$path])[0];

        return strtr(self::FETCH_SCRIPT, [
            '__PATH__' => self::shellQuote($path),
            '__ROOT__' => self::WEB_ROOT,
            '__MAXBYTES__' => (string) self::MAX_CLEAN_BYTES,
        ]);
    }

    public static function newUploadPath(): string
    {
        return self::JOB_ROOT . '/up-' . bin2hex(random_bytes(8)) . '.b64';
    }

    public static function isValidUploadPath(string $path): bool
    {
        return preg_match('#^' . preg_quote(self::JOB_ROOT, '#') . '/up-[a-f0-9]{16}\.b64$#D', $path) === 1;
    }

    public static function buildCleanWriteScript(string $path, string $sha256, string $uploadPath, string $newSha256): string
    {
        $path = self::normalizePaths([$path])[0];
        if (preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1 || preg_match('/^[a-f0-9]{64}$/D', $newSha256) !== 1) {
            throw new InvalidArgumentException('Mã sha256 không hợp lệ.');
        }
        if (!self::isValidUploadPath($uploadPath)) {
            throw new InvalidArgumentException('Đường dẫn tải lên không hợp lệ.');
        }

        return strtr(self::CLEAN_WRITE_SCRIPT, [
            '__ROOT__' => self::shellQuote(self::WEB_ROOT),
            '__QROOT__' => self::shellQuote(self::QUARANTINE_ROOT),
            '__PATH__' => self::shellQuote($path),
            '__UPLOAD__' => self::shellQuote($uploadPath),
            '__SITE__' => self::shellQuote(self::siteOf($path)),
            '__SHA__' => $sha256,
            '__NEWSHA__' => $newSha256,
        ]);
    }

    public static function siteOf(string $path): string
    {
        $rel = substr($path, strlen(self::WEB_ROOT) + 1);

        return explode('/', $rel)[0];
    }

    /** @return array{error: string, stat: array, sha256: string, body: ?string} */
    public static function parseFetch(string $output): array
    {
        $result = ['error' => '', 'stat' => [], 'sha256' => '', 'body' => null];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $p = explode("\t", $line);
            if ($p[0] === '__WS_ERR__') {
                $result['error'] = (string) ($p[1] ?? '');
            } elseif ($p[0] === '__WS_STAT__') {
                $result['stat'] = ['size' => (int) ($p[1] ?? 0), 'mtime' => (string) ($p[2] ?? ''), 'ctime' => (string) ($p[3] ?? ''), 'owner' => (string) ($p[4] ?? ''), 'mode' => (string) ($p[5] ?? '')];
            } elseif ($p[0] === '__WS_SHA__') {
                $result['sha256'] = (string) ($p[1] ?? '');
            } elseif ($p[0] === '__WS_BODY__') {
                $body = base64_decode((string) ($p[1] ?? ''), true);
                $result['body'] = $body === false ? null : $body;
            }
        }
        if ($result['error'] === '' && ($result['body'] === null || $result['sha256'] === '')) {
            $result['error'] = 'Không đọc được nội dung file.';
        } elseif ($result['error'] === '' && !hash_equals($result['sha256'], hash('sha256', (string) $result['body']))) {
            $result['error'] = 'Nội dung file nhận được không khớp sha256.';
        }

        return $result;
    }

    /**
     * Gỡ các câu lệnh mã độc chèn vào file hợp lệ.
     * PHP: tách câu lệnh cấp ngoài cùng bằng tokenizer, bỏ câu lệnh khớp dấu hiệu mã độc (và biến chứa mã mã hoá mà nó dùng).
     * .user.ini / .htaccess: bỏ dòng nạp thêm PHP.
     *
     * @return array{content: string, changed: bool, removed: array<int, array{line: int, text: string, reason: string}>, residual: array<int, array{line: int, reason: string}>, only_malware: bool, error: string}
     */
    public static function cleanContent(string $content, string $path): array
    {
        $result = ['content' => $content, 'changed' => false, 'removed' => [], 'residual' => [], 'only_malware' => false, 'error' => ''];
        $base = strtolower(basename($path));
        if ($base === '.user.ini' || $base === '.htaccess') {
            return self::cleanConfig($content, $result);
        }
        if (stripos($content, '__halt_compiler') !== false) {
            $result['error'] = 'File PHAR ngụy trang (có __HALT_COMPILER) là webshell nguyên khối: hãy Xoá hoặc Cách ly thay vì làm sạch.';

            return $result;
        }
        if (!function_exists('token_get_all')) {
            $result['error'] = 'PHP trên máy chạy công cụ thiếu tokenizer.';

            return $result;
        }

        $statements = self::topLevelStatements($content);
        $remove = [];
        $suspiciousVars = [];
        foreach ($statements as $i => $s) {
            $reasons = self::matchCleanRules($s['text']);
            if ($reasons === []) {
                continue;
            }
            if ($s['declaration'] || substr_count($s['text'], "\n") > 30) {
                $result['residual'][] = ['line' => $s['line'], 'reason' => implode('; ', $reasons) . ' (nằm trong khối mã lớn/class/function, cần sửa tay)'];
                continue;
            }
            $remove[$i] = implode('; ', $reasons);
            if (preg_match_all('/\$([a-zA-Z_][a-zA-Z0-9_]*)/', $s['text'], $m) > 0) {
                foreach ($m[1] as $var) {
                    if (!in_array($var, ['_POST', '_GET', '_REQUEST', '_COOKIE', '_SERVER', '_FILES', 'GLOBALS', 'this'], true)) {
                        $suspiciousVars[$var] = true;
                    }
                }
            }
        }
        // Biến chứa mã mã hoá được câu lệnh độc sử dụng: $x = 'base64...'; $y = base64_decode(...);
        for ($pass = 0; $pass < 3 && $suspiciousVars !== []; $pass++) {
            $added = false;
            foreach ($statements as $i => $s) {
                if (isset($remove[$i]) || $s['declaration'] || substr_count($s['text'], "\n") > 30
                    || preg_match('/^\$([a-zA-Z_][a-zA-Z0-9_]*)\s*(\.?=)/', ltrim($s['text']), $m) !== 1 || !isset($suspiciousVars[$m[1]])) {
                    continue;
                }
                if (preg_match('/[\'"][A-Za-z0-9+\/=\\\\x]{200,}|base64_decode|gzinflate|gzuncompress|str_rot13|strrev|hex2bin|\\\\x[0-9a-f]{2}.*\\\\x[0-9a-f]{2}.*\\\\x[0-9a-f]{2}|chr\s*\(\s*\d+\s*\)\s*\./i', $s['text']) !== 1) {
                    continue;
                }
                $remove[$i] = 'Biến chứa mã mã hoá được câu lệnh độc sử dụng';
                if (preg_match_all('/\$([a-zA-Z_][a-zA-Z0-9_]*)/', $s['text'], $mm) > 0) {
                    foreach ($mm[1] as $var) {
                        if (!isset($suspiciousVars[$var]) && !in_array($var, ['_POST', '_GET', '_REQUEST', '_COOKIE', '_SERVER', '_FILES', 'GLOBALS', 'this'], true)) {
                            $suspiciousVars[$var] = true;
                            $added = true;
                        }
                    }
                }
            }
            if (!$added) {
                break;
            }
        }
        if ($remove === []) {
            $result['error'] = $result['residual'] === []
                ? 'Không tìm thấy câu lệnh mã độc nào có thể tự gỡ. Nếu file toàn bộ là webshell, hãy Xoá hoặc Cách ly.'
                : 'Mã độc nằm trong class/function nên không tự gỡ được: hãy sửa tay, thay bằng file gốc của plugin/theme, hoặc Cách ly.';

            return $result;
        }

        ksort($remove);
        $ranges = [];
        foreach ($remove as $i => $reason) {
            $s = $statements[$i];
            $start = $s['start'];
            $end = $s['end'];
            // Bỏ cả khoảng trắng đầu dòng và xuống dòng sau câu lệnh để không để lại dòng trống.
            while ($start > 0 && ($content[$start - 1] === ' ' || $content[$start - 1] === "\t")) {
                $start--;
            }
            while ($end < strlen($content) && ($content[$end] === ' ' || $content[$end] === "\t")) {
                $end++;
            }
            $lineStart = $start === 0 || $content[$start - 1] === "\n";
            if ($lineStart) {
                if ($end < strlen($content) && $content[$end] === "\r") {
                    $end++;
                }
                if ($end < strlen($content) && $content[$end] === "\n") {
                    $end++;
                }
            } else {
                $start = $s['start'];
            }
            $ranges[] = [$start, $end];
            $result['removed'][] = ['line' => $s['line'], 'text' => self::shorten($s['text'], 400), 'reason' => $reason];
        }
        $new = '';
        $pos = 0;
        foreach ($ranges as [$start, $end]) {
            if ($start < $pos) {
                $start = $pos;
            }
            $new .= substr($content, $pos, $start - $pos);
            $pos = max($pos, $end);
        }
        $new .= substr($content, $pos);
        /* Khối PHP rỗng còn lại sau khi gỡ (thẻ đóng PHP vốn đã nuốt một dấu xuống dòng). */
        $new = (string) preg_replace('/<\?php\s+\?>(\r?\n)?/', '', $new);

        $result['content'] = $new;
        $result['changed'] = $new !== $content;
        $result['only_malware'] = !self::hasMeaningfulCode($new);
        foreach (self::matchCleanRules($new, true) as [$offset, $reason]) {
            $result['residual'][] = ['line' => substr_count(substr($new, 0, $offset), "\n") + 1, 'reason' => $reason . ' (vẫn còn sau khi làm sạch)'];
        }
        if ($result['only_malware']) {
            $result['error'] = 'Sau khi gỡ mã độc, file không còn mã hợp lệ nào: file này là webshell nguyên khối, hãy Xoá hoặc Cách ly.';
        }

        return $result;
    }

    private static function cleanConfig(string $content, array $result): array
    {
        $parts = preg_split('/(\r?\n)/', $content, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $new = '';
        for ($i = 0, $n = count($parts); $i < $n; $i += 2) {
            $line = $parts[$i];
            $eol = $parts[$i + 1] ?? '';
            $trim = ltrim($line);
            if ($trim !== '' && $trim[0] !== '#' && $trim[0] !== ';' && preg_match(self::CONFIG_BAD_LINE, $line) === 1
                && stripos($line, 'wordfence-waf.php') === false) {
                $result['removed'][] = ['line' => intdiv($i, 2) + 1, 'text' => self::shorten($line, 400), 'reason' => 'Cấu hình nạp thêm PHP / chạy PHP trong file ảnh'];
                continue;
            }
            $new .= $line . $eol;
        }
        if ($result['removed'] === []) {
            $result['error'] = 'Không có dòng cấu hình đáng ngờ nào để gỡ.';

            return $result;
        }
        $result['content'] = $new;
        $result['changed'] = $new !== $content;

        return $result;
    }

    /**
     * @return array<int, array{start: int, end: int, line: int, text: string, declaration: bool}>
     */
    private static function topLevelStatements(string $content): array
    {
        $tokens = token_get_all($content);
        $norm = [];
        $line = 1;
        foreach ($tokens as $t) {
            if (is_array($t)) {
                $norm[] = [$t[0], $t[1], $t[2]];
                $line = $t[2] + substr_count($t[1], "\n");
            } else {
                $norm[] = [$t, $t, $line];
            }
        }
        $ignore = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
        $blockStarters = [T_IF, T_FOR, T_FOREACH, T_WHILE, T_SWITCH, T_TRY, T_FUNCTION, T_CLASS, T_ABSTRACT, T_FINAL, T_INTERFACE, T_TRAIT, T_NAMESPACE, T_DECLARE, '{'];
        $declarations = [T_FUNCTION, T_CLASS, T_ABSTRACT, T_FINAL, T_INTERFACE, T_TRAIT, T_NAMESPACE];
        foreach (['T_ENUM', 'T_READONLY', 'T_ATTRIBUTE'] as $name) {
            if (defined($name)) {
                $blockStarters[] = constant($name);
                $declarations[] = constant($name);
            }
        }
        $continuers = [T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY];

        $statements = [];
        $cur = null;
        $depth = 0;
        $paren = 0;
        $offset = 0;
        $close = static function (int $end) use (&$cur, &$statements, $content, $declarations): void {
            if ($cur !== null) {
                $text = substr($content, $cur['start'], $end - $cur['start']);
                $statements[] = ['start' => $cur['start'], 'end' => $end, 'line' => $cur['line'], 'text' => $text,
                    'declaration' => in_array($cur['first'], $declarations, true)];
                $cur = null;
            }
        };
        $count = count($norm);
        for ($i = 0; $i < $count; $i++) {
            [$id, $text, $tline] = $norm[$i];
            $start = $offset;
            $offset += strlen($text);
            if ($id === T_OPEN_TAG || $id === T_CLOSE_TAG || ($id === T_INLINE_HTML && $depth === 0 && $paren === 0)) {
                if ($depth === 0 && $paren === 0) {
                    $close($start);
                }
                continue;
            }
            if ($cur === null) {
                if (in_array($id, $ignore, true)) {
                    continue;
                }
                $cur = ['start' => $start, 'first' => $id, 'line' => $tline];
            }
            if ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($id === '}') {
                $depth = max(0, $depth - 1);
                if ($depth === 0 && $paren === 0 && in_array($cur['first'], $blockStarters, true) && $cur['first'] !== T_DO) {
                    $j = $i + 1;
                    while ($j < $count && in_array($norm[$j][0], $ignore, true)) {
                        $j++;
                    }
                    if ($j >= $count || !in_array($norm[$j][0], $continuers, true)) {
                        $close($offset);
                    }
                }
            } elseif ($id === '(' || $id === '[' || (defined('T_ATTRIBUTE') && $id === T_ATTRIBUTE)) {
                $paren++;
            } elseif ($id === ')' || $id === ']') {
                $paren = max(0, $paren - 1);
            } elseif ($id === ';' && $depth === 0 && $paren === 0) {
                $close($offset);
            }
        }
        $close($offset);

        return $statements;
    }

    /**
     * @return string[]|array<int, array{0: int, 1: string}>
     */
    private static function matchCleanRules(string $text, bool $withOffset = false): array
    {
        $out = [];
        foreach (self::CLEAN_RULES as [$regex, $reason]) {
            if (preg_match($regex, $text, $m, PREG_OFFSET_CAPTURE) === 1) {
                $out[] = $withOffset ? [(int) $m[0][1], $reason] : $reason;
            }
        }

        return $out;
    }

    private static function hasMeaningfulCode(string $content): bool
    {
        foreach (token_get_all($content) as $t) {
            if (!is_array($t)) {
                return true;
            }
            if (in_array($t[0], [T_OPEN_TAG, T_CLOSE_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($t[0] === T_INLINE_HTML && trim($t[1]) === '') {
                continue;
            }

            return true;
        }

        return false;
    }

    private static function shorten(string $text, int $max): string
    {
        $text = self::printable($text);
        if (strlen($text) <= $max) {
            return $text;
        }

        return (function_exists('mb_strcut') ? mb_strcut($text, 0, $max, 'UTF-8') : substr($text, 0, $max)) . ' …(' . strlen($text) . ' byte)';
    }

    public static function buildRestoreScript(string $batch): string
    {
        if (!self::isValidBatch($batch)) {
            throw new InvalidArgumentException('Tên đợt cách ly không hợp lệ.');
        }

        return strtr(self::RESTORE_SCRIPT, [
            '__ROOT__' => self::shellQuote(self::WEB_ROOT),
            '__QROOT__' => self::QUARANTINE_ROOT,
            '__BATCH__' => $batch,
        ]);
    }

    public static function buildPreviewScript(string $path): string
    {
        $path = self::normalizePaths([$path])[0];

        return strtr(self::PREVIEW_SCRIPT, [
            '__PATH__' => self::shellQuote($path),
            '__ROOT__' => self::WEB_ROOT,
        ]);
    }

    public static function isValidBatch(string $batch): bool
    {
        return preg_match('/^\d{8}-\d{6}$/D', $batch) === 1;
    }

    /**
     * Chỉ nhận file nằm trong /www/wwwroot/<site>/..., không có .., không ký tự điều khiển.
     *
     * @param string[] $paths
     * @return string[]
     */
    public static function normalizePaths(array $paths): array
    {
        $result = [];
        foreach ($paths as $path) {
            $path = trim((string) $path);
            if ($path === '') {
                continue;
            }
            if (strlen($path) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
                || preg_match('#^' . preg_quote(self::WEB_ROOT, '#') . '/[^/]+/.+[^/]$#', $path) !== 1
                || preg_match('#(^|/)\.\.?(/|$)#', $path) === 1 || strpos($path, '//') !== false) {
                throw new InvalidArgumentException('Đường dẫn không hợp lệ: ' . $path);
            }
            $result[$path] = $path;
        }
        if ($result === []) {
            throw new InvalidArgumentException('Chưa chọn file nào.');
        }
        if (count($result) > self::MAX_QUARANTINE_PER_RUN) {
            throw new InvalidArgumentException('Tối đa ' . self::MAX_QUARANTINE_PER_RUN . ' file mỗi lần.');
        }

        return array_values($result);
    }

    public static function parseScan(string $output): array
    {
        $data = ['complete' => false, 'error' => '', 'files' => 0, 'total_sites' => 0, 'sites' => [], 'raw' => [], 'batches' => []];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $p = explode("\t", $line);
            switch ($p[0]) {
                case 'ERR':
                    $data['error'] = (string) ($p[1] ?? 'Lỗi không rõ');
                    break;
                case 'SITE':
                    if (($p[1] ?? '') !== '') {
                        $data['sites'][] = $p[1];
                    }
                    break;
                case 'SYS':
                    if (($p[1] ?? '') === 'files') {
                        $data['files'] += (int) ($p[2] ?? 0);
                    } elseif (($p[1] ?? '') === 'total') {
                        $data['total_sites'] = (int) ($p[2] ?? 0);
                    } elseif (($p[1] ?? '') === 'done') {
                        $data['complete'] = true;
                    }
                    break;
                case 'H':
                case 'U':
                case 'R':
                    if (count($p) >= 6) {
                        $data['raw'][] = [
                            'type' => $p[0], 'path' => $p[1], 'size' => (int) $p[2], 'mtime' => (int) $p[3],
                            'ctime' => (int) $p[4], 'owner' => $p[5], 'match' => (string) ($p[6] ?? ''),
                        ];
                    }
                    break;
                case 'X':
                    if (count($p) >= 3) {
                        $data['raw'][] = ['type' => 'X', 'path' => $p[1], 'size' => 0, 'mtime' => 0, 'ctime' => 0, 'owner' => '', 'match' => $p[2]];
                    }
                    break;
                case 'Q':
                    if (self::isValidBatch((string) ($p[1] ?? ''))) {
                        $data['batches'][] = ['name' => $p[1], 'count' => (int) ($p[2] ?? 0), 'kind' => ($p[3] ?? '') === 'clean' ? 'clean' : 'quarantine'];
                    }
                    break;
            }
        }
        rsort($data['batches']);

        return $data;
    }

    /** Gộp kết quả thô thành danh sách file nghi vấn có mức độ và lý do. */
    public static function analyze(array $data): array
    {
        $files = [];
        $add = static function (array $raw, string $rule, string $severity, string $reason) use (&$files): void {
            $path = $raw['path'];
            if (!isset($files[$path])) {
                $rel = strpos($path, self::WEB_ROOT . '/') === 0 ? substr($path, strlen(self::WEB_ROOT) + 1) : $path;
                $files[$path] = [
                    'path' => $path, 'site' => explode('/', $rel)[0], 'rel' => $rel, 'size' => $raw['size'],
                    'mtime' => $raw['mtime'], 'ctime' => $raw['ctime'], 'owner' => $raw['owner'],
                    'rules' => [], 'reasons' => [], 'severity' => 'low', 'match' => '', 'quarantinable' => $raw['type'] !== 'X',
                ];
            }
            $f = &$files[$path];
            if (!in_array($rule, $f['rules'], true)) {
                $f['rules'][] = $rule;
                $f['reasons'][] = $reason;
            }
            if (self::SEVERITY_ORDER[$severity] < self::SEVERITY_ORDER[$f['severity']]) {
                $f['severity'] = $severity;
            }
            if ($raw['match'] !== '' && $f['match'] === '') {
                $f['match'] = $raw['match'];
            }
            unset($f);
        };

        foreach ($data['raw'] as $raw) {
            $path = $raw['path'];
            if ($raw['type'] === 'H') {
                $rule = self::classifyMatch($raw['match']);
                [, $severity, $reason] = self::RULES[$rule];
                if (preg_match(self::SECURITY_PLUGINS_RX, $path) === 1) {
                    $severity = 'low';
                    $reason .= ' (trong plugin bảo mật/quản lý, có thể là chữ ký mẫu)';
                }
                $add($raw, $rule, $severity, $reason);
            } elseif ($raw['type'] === 'U') {
                if (strtolower(basename($path)) === 'index.php' && $raw['size'] <= 120) {
                    continue;
                }
                $add($raw, 'php_in_uploads', 'medium', 'File PHP trong thư mục uploads (bình thường không có)');
            } elseif ($raw['type'] === 'R') {
                if (in_array(strtolower(basename($path)), self::WP_ROOT_CORE, true)) {
                    continue;
                }
                $add($raw, 'root_extra', 'medium', 'File PHP lạ ở thư mục gốc site WordPress');
            } elseif ($raw['type'] === 'X') {
                $add($raw, 'php_config', 'high', 'Cấu hình nạp thêm PHP (auto_prepend / chạy PHP trong file ảnh)');
            }
        }

        // File nghi vấn mức trung bình nhưng còn có dấu hiệu khác thì nâng lên cao.
        foreach ($files as &$f) {
            if ($f['severity'] === 'medium' && count($f['rules']) >= 2) {
                $f['severity'] = 'high';
            }
        }
        unset($f);

        $list = array_values($files);
        usort($list, static function (array $a, array $b): int {
            return self::SEVERITY_ORDER[$a['severity']] <=> self::SEVERITY_ORDER[$b['severity']]
                ?: strcmp($a['site'], $b['site']) ?: strcmp($a['rel'], $b['rel']);
        });

        $counts = ['high' => 0, 'medium' => 0, 'low' => 0];
        $sites = [];
        foreach ($list as $f) {
            $counts[$f['severity']]++;
            if ($f['severity'] !== 'low') {
                $sites[$f['site']] = ($sites[$f['site']] ?? 0) + 1;
            }
        }
        arsort($sites);
        $level = $counts['high'] > 0 ? 'high' : ($counts['medium'] > 0 ? 'medium' : 'clean');

        return ['files' => $list, 'counts' => $counts, 'sites' => $sites, 'level' => $level];
    }

    public static function classifyMatch(string $match): string
    {
        foreach (self::RULES as $rule => [$regex]) {
            if (preg_match($regex, $match) === 1) {
                return $rule;
            }
        }

        return 'long_base64';
    }

    /** @return array{ok: string[], failed: array<int, array{0: string, 1: string}>, batch: string, http: array, error: string} */
    public static function parseActionOutput(string $output): array
    {
        $result = ['ok' => [], 'failed' => [], 'batch' => '', 'http' => [], 'error' => '', 'done' => false];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $p = explode("\t", $line);
            switch ($p[0]) {
                case '__WS_OK__':
                    $result['ok'][] = (string) ($p[1] ?? '');
                    break;
                case '__WS_FAIL__':
                    $result['failed'][] = [(string) ($p[1] ?? ''), (string) ($p[2] ?? '')];
                    break;
                case '__WS_BATCH__':
                    $result['batch'] = (string) ($p[1] ?? '');
                    break;
                case '__WS_HTTP__':
                    $result['http'][] = ['site' => (string) ($p[1] ?? ''), 'before' => (string) ($p[2] ?? ''), 'after' => (string) ($p[3] ?? '')];
                    break;
                case '__WS_ERR__':
                    $result['error'] = (string) ($p[1] ?? 'Lỗi không rõ');
                    break;
                case '__WS_DONE__':
                    $result['done'] = true;
                    break;
            }
        }

        return $result;
    }

    public static function parsePreview(string $output): array
    {
        $result = ['error' => '', 'stat' => [], 'sha256' => '', 'head' => ''];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $p = explode("\t", $line);
            if ($p[0] === '__WS_ERR__') {
                $result['error'] = (string) ($p[1] ?? '');
            } elseif ($p[0] === '__WS_STAT__') {
                $result['stat'] = ['size' => (int) ($p[1] ?? 0), 'mtime' => (string) ($p[2] ?? ''), 'ctime' => (string) ($p[3] ?? ''), 'owner' => (string) ($p[4] ?? ''), 'mode' => (string) ($p[5] ?? '')];
            } elseif ($p[0] === '__WS_SHA__') {
                $result['sha256'] = (string) ($p[1] ?? '');
            } elseif ($p[0] === '__WS_HEAD__') {
                $result['head'] = self::printable((string) base64_decode((string) ($p[1] ?? ''), true));
            }
        }

        return $result;
    }

    /** Thay byte nhị phân bằng dấu · để hiển thị an toàn. */
    public static function printable(string $bytes): string
    {
        if (function_exists('mb_check_encoding') && mb_check_encoding($bytes, 'UTF-8')) {
            return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '·', $bytes);
        }

        return (string) preg_replace('/[^\x09\x0A\x0D\x20-\x7E]/', '·', $bytes);
    }

    public static function shellQuote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
