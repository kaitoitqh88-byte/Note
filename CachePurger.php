<?php

declare(strict_types=1);

require_once __DIR__ . '/SiteDecommissioner.php';

/**
 * Logic thuần (không SSH, không gọi mạng) của công cụ xóa cache website trên VPS aaPanel + Cloudflare.
 * Trang cache_purge.php dựng script bằng lớp này, chạy qua SSH và đọc lại kết quả bằng parseOutput().
 */
final class CachePurger
{
    public const WEB_ROOT = '/www/wwwroot';
    public const VHOST_DIR = '/www/server/panel/vhost/nginx';
    public const NGINX_BIN = '/www/server/nginx/sbin/nginx';
    public const MAX_DOMAINS = 300;
    /** Tuỳ chọn trên VPS; mặc định bật hai loại cache và reload nginx, không reload PHP-FPM. */
    public const OPTIONS = ['fastcgi', 'wordpress', 'reload_nginx', 'reload_php'];
    /**
     * Thư mục cache nginx được phép xoá (dùng chung cho PHP và bash, ERE). Chỉ cho phép:
     * /dev/shm/<tên>..., /var/cache/nginx/<tên>..., hoặc /www/server/nginx/<tên chứa "cache">...
     * (không bao giờ chạm vào conf, logs, sbin... của nginx).
     */
    public const SAFE_CACHE_PATH_REGEX = '^(/dev/shm/[A-Za-z0-9._-]+|/var/cache/nginx/[A-Za-z0-9._-]+|/www/server/nginx/[A-Za-z0-9._-]*[Cc][Aa][Cc][Hh][Ee][A-Za-z0-9._-]*)(/[A-Za-z0-9._-]+)*$';

    /** @param array<string,mixed> $input @return array<string,bool> */
    public static function normalizeOptions(array $input): array
    {
        $defaults = ['fastcgi' => true, 'wordpress' => true, 'reload_nginx' => true, 'reload_php' => false];
        $options = [];
        foreach (self::OPTIONS as $name) {
            $options[$name] = array_key_exists($name, $input)
                ? filter_var($input[$name], FILTER_VALIDATE_BOOLEAN)
                : $defaults[$name];
        }

        return $options;
    }

    public static function isSafeCachePath(string $path): bool
    {
        if (strpos($path, '..') !== false) {
            return false;
        }

        return preg_match('#' . self::SAFE_CACHE_PATH_REGEX . '#D', $path) === 1;
    }

    public static function isSafeDomainName(string $name): bool
    {
        return preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $name) === 1 && strpos($name, '..') === false;
    }

    /**
     * Script bash chạy trên VPS. $domains rỗng nghĩa là mọi site có thư mục trong /www/wwwroot và vhost nginx.
     * Với $dry thì chỉ đếm, không xoá và không reload.
     * @param list<string> $domains @param array<string,bool> $options
     */
    public static function buildScript(array $domains, array $options, bool $dry): string
    {
        $q = [SiteDecommissioner::class, 'shellQuote'];
        $list = [];
        foreach ($domains as $domain) {
            if (self::isSafeDomainName($domain)) {
                $list[] = $q($domain);
            }
        }
        $on = static function (string $name) use ($options): string {
            return !empty($options[$name]) ? '1' : '0';
        };

        $script = <<<'BASH'
set +e
export LC_ALL=C
BASH;
        $script .= "\nDRY=" . ($dry ? '1' : '0')
            . "\nDO_FCGI=" . $on('fastcgi')
            . "\nDO_WP=" . $on('wordpress')
            . "\nDO_NGINX=" . $on('reload_nginx')
            . "\nDO_PHP=" . $on('reload_php')
            . "\nROOT=" . $q(self::WEB_ROOT)
            . "\nVH=" . $q(self::VHOST_DIR)
            . "\nNGX=" . $q(self::NGINX_BIN)
            . "\nRE=" . $q(self::SAFE_CACHE_PATH_REGEX)
            . "\nDOMAINS=(" . implode(' ', $list) . ")\n";
        $script .= <<<'BASH'
declare -A DONE
emit() { printf 'CPR|%s|%s|%s|%s|%s|%s\n' "$1" "$2" "$3" "$4" "$5" "$6"; }

# Đếm rồi (nếu không phải chạy thử) xoá toàn bộ nội dung bên trong thư mục, giữ lại chính thư mục.
clear_dir() {
  local d="$1"
  C_FILES=$(find "$d" -type f 2>/dev/null | wc -l)
  C_KB=$(du -sk "$d" 2>/dev/null | cut -f1)
  [ -z "$C_KB" ] && C_KB=0
  [ "$DRY" = 1 ] && return 0
  find "$d" -mindepth 1 -delete 2>/dev/null
  return 0
}

if [ "${#DOMAINS[@]}" -eq 0 ]; then
  for f in "$VH"/*.conf; do
    [ -e "$f" ] || continue
    n=$(basename "$f" .conf)
    case "$n" in 0.*|phpfpm_status|phpmyadmin|default) continue ;; esac
    [ -d "$ROOT/$n" ] && DOMAINS+=("$n")
  done
fi

for d in "${DOMAINS[@]}"; do
  printf 'CPD|%s\n' "$d"
  if ! [[ "$d" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ ]] || [[ "$d" == *..* ]]; then
    emit "$d" site skipped 0 0 "Tên domain không hợp lệ"
    continue
  fi
  if [ ! -f "$VH/$d.conf" ] && [ ! -d "$ROOT/$d" ]; then
    emit "$d" site missing 0 0 "Không có site này trên VPS"
    continue
  fi

  if [ "$DO_FCGI" = 1 ]; then
    found=0
    paths=$(grep -hoE '(fastcgi|proxy)_cache_path +[^ ;]+' "$VH/$d.conf" "$VH/extension/$d"/*.conf 2>/dev/null | awk '{print $2}' | sort -u)
    for p in $paths; do
      found=1
      if [[ "$p" == *..* ]] || ! [[ "$p" =~ $RE ]]; then
        emit "$d" fastcgi skipped 0 0 "Đường dẫn không nằm trong vùng cache an toàn: $p"
      elif [ -L "$p" ]; then
        emit "$d" fastcgi skipped 0 0 "Bỏ qua symlink: $p"
      elif [ ! -d "$p" ]; then
        emit "$d" fastcgi none 0 0 "Chưa có thư mục cache: $p"
      elif [ -n "${DONE[$p]}" ]; then
        emit "$d" fastcgi shared 0 0 "Đã xoá cùng lượt ở site khác: $p"
      else
        DONE[$p]=1
        clear_dir "$p"
        emit "$d" fastcgi ok "$C_FILES" "$C_KB" "$p"
      fi
    done
    [ "$found" = 0 ] && emit "$d" fastcgi none 0 0 "Site chưa bật FastCGI cache"
  fi

  if [ "$DO_WP" = 1 ]; then
    rr=$(readlink -f "$ROOT/$d" 2>/dev/null)
    case "$rr" in
      "$ROOT"/*)
        w="$rr/wp-content/cache"
        if [ -d "$w" ] && [ ! -L "$w" ] && [ "$(readlink -f "$w")" = "$w" ]; then
          clear_dir "$w"
          emit "$d" wordpress ok "$C_FILES" "$C_KB" "$w"
        else
          emit "$d" wordpress none 0 0 "Không có wp-content/cache"
        fi ;;
      *) emit "$d" wordpress none 0 0 "Không có thư mục site trong $ROOT" ;;
    esac
  fi
done

if [ "$DO_NGINX" = 1 ] && [ "$DRY" = 0 ]; then
  if "$NGX" -t >/dev/null 2>&1; then
    "$NGX" -s reload >/dev/null 2>&1 && emit - nginx ok 0 0 "Đã reload nginx" || emit - nginx error 0 0 "Reload nginx thất bại"
  else
    emit - nginx error 0 0 "nginx -t báo lỗi cấu hình nên không reload"
  fi
fi
if [ "$DO_PHP" = 1 ] && [ "$DRY" = 0 ]; then
  for s in /etc/init.d/php-fpm-*; do
    [ -x "$s" ] || continue
    "$s" reload >/dev/null 2>&1 && emit - php ok 0 0 "Đã reload $(basename "$s") (xoá OPcache)" || emit - php error 0 0 "Reload $(basename "$s") thất bại"
  done
fi
printf 'CPEND|1\n'
BASH;

        return $script . "\n";
    }

    /**
     * Đọc kết quả của buildScript().
     * @return array{domains: list<string>, rows: list<array{domain:string,kind:string,status:string,files:int,kb:int,note:string}>, complete: bool, files: int, kb: int}
     */
    public static function parseOutput(string $output): array
    {
        $result = ['domains' => [], 'rows' => [], 'complete' => false, 'files' => 0, 'kb' => 0];
        foreach (preg_split('/\r\n|\n|\r/', $output) ?: [] as $line) {
            if (strpos($line, 'CPD|') === 0) {
                $result['domains'][] = substr($line, 4);
            } elseif (strpos($line, 'CPEND|') === 0) {
                $result['complete'] = true;
            } elseif (strpos($line, 'CPR|') === 0) {
                $parts = explode('|', substr($line, 4), 6);
                if (count($parts) < 6) {
                    continue;
                }
                $row = [
                    'domain' => $parts[0], 'kind' => $parts[1], 'status' => $parts[2],
                    'files' => max(0, (int) $parts[3]), 'kb' => max(0, (int) $parts[4]), 'note' => $parts[5],
                ];
                $result['rows'][] = $row;
                if ($row['status'] === 'ok') {
                    $result['files'] += $row['files'];
                    $result['kb'] += $row['kb'];
                }
            }
        }
        $result['domains'] = array_values(array_unique($result['domains']));

        return $result;
    }
}
