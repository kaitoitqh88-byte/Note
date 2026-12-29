<?php

declare(strict_types=1);

require_once __DIR__ . '/SiteDecommissioner.php';

/**
 * Logic thuần (không SSH, không gọi mạng) để kiểm tra và cấu hình Content-Type (mime.types) của nginx trên aaPanel.
 * Trang mime_config.php dựng script bằng lớp này, chạy qua SSH và đọc lại kết quả bằng parseOutput().
 */
final class MimeConfigurator
{
    public const CONF_DIR = '/www/server/nginx/conf';
    public const NGINX_BIN = '/www/server/nginx/sbin/nginx';
    public const VHOST_DIR = '/www/server/panel/vhost/nginx';
    public const MAX_DOMAINS = 100;
    public const MAX_EXTRAS = 50;
    /** File nhỏ trong web root dùng để kiểm tra Content-Type thật mà nginx trả về. */
    public const TEST_PATH = '/wp-includes/css/buttons.min.css';
    public const TEST_JS_PATH = '/wp-includes/js/jquery/jquery.min.js';
    public const TEST_IMG_PATH = '/wp-includes/images/w-logo-blue.png';
    /** Số mapping tối thiểu để coi mime.types là đầy đủ; ít hơn thì coi như gần như trống. */
    public const MIN_MAPPINGS = 10;

    /** @var array<string,string> mime => các đuôi file, cách nhau bằng dấu cách */
    public const STANDARD_TYPES = [
        'text/html' => 'html htm shtml',
        'text/css' => 'css',
        'text/xml' => 'xml',
        'text/plain' => 'txt',
        'application/javascript' => 'js mjs',
        'application/json' => 'json',
        'application/manifest+json' => 'webmanifest',
        'application/atom+xml' => 'atom',
        'application/rss+xml' => 'rss',
        'application/xhtml+xml' => 'xhtml',
        'application/wasm' => 'wasm',
        'image/gif' => 'gif',
        'image/jpeg' => 'jpeg jpg',
        'image/png' => 'png',
        'image/svg+xml' => 'svg svgz',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
        'image/x-icon' => 'ico',
        'image/x-ms-bmp' => 'bmp',
        'image/tiff' => 'tif tiff',
        'font/woff' => 'woff',
        'font/woff2' => 'woff2',
        'font/ttf' => 'ttf',
        'font/otf' => 'otf',
        'application/vnd.ms-fontobject' => 'eot',
        'application/pdf' => 'pdf',
        'application/zip' => 'zip',
        'application/x-7z-compressed' => '7z',
        'application/x-rar-compressed' => 'rar',
        'application/msword' => 'doc',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/x-shockwave-flash' => 'swf',
        'application/octet-stream' => 'bin exe dll iso img msi',
        'audio/mpeg' => 'mp3',
        'audio/ogg' => 'ogg',
        'audio/x-m4a' => 'm4a',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/mpeg' => 'mpeg mpg',
        'video/quicktime' => 'mov',
        'video/x-flv' => 'flv',
        'video/x-msvideo' => 'avi',
        'video/x-ms-wmv' => 'wmv',
        'video/mp2t' => 'ts',
    ];

    /**
     * Đánh giá một phản hồi HTTP của file CSS/JS mẫu: 'ok', 'error' (tải được nhưng sai Content-Type)
     * hoặc 'unknown' (không tải được / không có file mẫu nên chưa kết luận).
     */
    public static function judgeResponse(string $path, int $code, string $contentType): string
    {
        if ($code < 200 || $code >= 300) {
            return 'unknown';
        }
        $type = strtolower(trim(explode(';', $contentType)[0]));
        if (substr($path, -4) === '.css') {
            return $type === 'text/css' ? 'ok' : 'error';
        }
        if (substr($path, -3) === '.js') {
            return in_array($type, ['application/javascript', 'text/javascript', 'application/x-javascript', 'application/ecmascript'], true) ? 'ok' : 'error';
        }

        if (substr($path, -4) === '.png') {
            return $type === 'image/png' ? 'ok' : 'error';
        }

        return 'unknown';
    }

    /**
     * Chẩn đoán từ các phản hồi file tĩnh mẫu (CSS, JS, ảnh) lấy trực tiếp từ origin.
     * 'none': mọi file tải được đều trả octet-stream/rỗng, tức nginx không có mapping Content-Type nào (mime.types rỗng, hỏng hoặc không được include);
     * 'partial': chỉ một số loại sai (thiếu mapping riêng cho loại đó hoặc bị vhost ghi đè); 'ok'; 'unknown': chưa đủ dữ liệu.
     * @param list<array{path: string, code: int, type: string}> $responses
     */
    public static function diagnose(array $responses): string
    {
        $loaded = 0;
        $generic = 0;
        $wrong = 0;
        foreach ($responses as $response) {
            if ($response['code'] < 200 || $response['code'] >= 300) {
                continue;
            }
            $loaded++;
            $type = strtolower(trim(explode(';', $response['type'])[0]));
            if ($type === '' || $type === 'application/octet-stream') {
                $generic++;
            }
            if (self::judgeResponse($response['path'], $response['code'], $response['type']) === 'error') {
                $wrong++;
            }
        }
        if ($loaded < 2) {
            return 'unknown';
        }
        if ($generic === $loaded) {
            return 'none';
        }

        return $wrong > 0 ? 'partial' : 'ok';
    }

    /** Script dò xem vhost nginx của aaPanel có chứa domain không (in FOUND nếu có). */
    public static function buildLocateScript(string $domain): string
    {
        if (preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $domain) !== 1) {
            return "echo INVALID\n";
        }
        $q = SiteDecommissioner::shellQuote($domain);
        $quotedVhost = SiteDecommissioner::shellQuote(self::VHOST_DIR);
        $script = 'D=' . $q . "\nVH=" . $quotedVhost . "\n";
        $script .= <<<'BASH'
RE=$(printf %s "$D" | sed 's/\./\\./g')
if [ -f "$VH/$D.conf" ] || grep -lE "^[[:space:]]*server_name[[:space:]]+([^;]*[[:space:]])?$RE[[:space:];]" "$VH"/*.conf >/dev/null 2>&1; then echo FOUND; else echo NOTFOUND; fi

BASH;

        return $script;
    }

    /**
     * Đọc phần mapping thêm do người dùng nhập: mỗi dòng "đuôi mime" hoặc "đuôi=mime" (ví dụ "webp image/webp").
     * Đuôi trùng mapping chuẩn sẽ ghi đè mapping chuẩn.
     * @return array{extras: array<string,string>, invalid: list<string>}
     */
    public static function parseExtras(string $text): array
    {
        $extras = [];
        $invalid = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = preg_split('/[\s=]+/', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($parts) !== 2) {
                $invalid[] = $line;
                continue;
            }
            $ext = strtolower(ltrim($parts[0], '.'));
            $mime = strtolower($parts[1]);
            if (preg_match('/^[a-z0-9]{1,12}$/', $ext) !== 1 || preg_match('#^[a-z0-9][a-z0-9.+-]*/[a-z0-9][a-z0-9.+-]*$#', $mime) !== 1) {
                $invalid[] = $line;
                continue;
            }
            $extras[$ext] = $mime;
        }
        if (count($extras) > self::MAX_EXTRAS) {
            $extras = array_slice($extras, 0, self::MAX_EXTRAS, true);
            $invalid[] = '(vượt ' . self::MAX_EXTRAS . ' mapping, phần thừa bị bỏ)';
        }

        return ['extras' => $extras, 'invalid' => $invalid];
    }

    /**
     * Nội dung file mime.types hoàn chỉnh. Mỗi đuôi chỉ xuất hiện một lần; $extras thắng mapping chuẩn.
     * @param array<string,string> $extras đuôi => mime
     */
    public static function buildMimeFile(array $extras = []): string
    {
        $byMime = [];
        foreach (self::STANDARD_TYPES as $mime => $exts) {
            foreach (explode(' ', $exts) as $ext) {
                $byMime[$mime][$ext] = true;
            }
        }
        foreach ($extras as $ext => $mime) {
            foreach ($byMime as $existingMime => $list) {
                unset($byMime[$existingMime][$ext]);
            }
            $byMime[$mime][$ext] = true;
        }
        $lines = ['types {'];
        foreach ($byMime as $mime => $list) {
            if ($list !== []) {
                $lines[] = '    ' . str_pad($mime, 40) . ' ' . implode(' ', array_keys($list)) . ';';
            }
        }
        $lines[] = '}';

        return implode("\n", $lines) . "\n";
    }

    /** @param list<string> $domains @return list<string> các domain hợp lệ, không trùng */
    public static function cleanDomains(array $domains): array
    {
        $clean = [];
        foreach ($domains as $raw) {
            $domain = SiteDecommissioner::normalizeDomain((string) $raw);
            if ($domain !== '' && preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $domain) === 1) {
                $clean[$domain] = $domain;
            }
        }

        return array_slice(array_values($clean), 0, self::MAX_DOMAINS);
    }

    /** Phần đầu chung của hai script: biến cấu hình và hàm emit. */
    private static function header(array $domains): string
    {
        $q = [SiteDecommissioner::class, 'shellQuote'];
        $list = array_map($q, $domains);

        return "set +e\nexport LC_ALL=C\n"
            . 'CONF=' . $q(self::CONF_DIR) . "\n"
            . 'NGX=' . $q(self::NGINX_BIN) . "\n"
            . 'VH=' . $q(self::VHOST_DIR) . "\n"
            . 'TEST_PATH=' . $q(self::TEST_PATH) . "\n"
            . 'MIN_MAPPINGS=' . self::MIN_MAPPINGS . "\n"
            . 'DOMAINS=(' . implode(' ', $list) . ")\n"
            . <<<'BASH'
MT="$CONF/mime.types"
NC="$CONF/nginx.conf"
emit() { printf 'MC|%s|%s|%s|%s\n' "$1" "$2" "$3" "$4"; }
emit_test() { printf 'MCT|%s|%s|%s|%s\n' "$1" "$2" "$3" "$4"; }

has_css() { grep -qE 'text/css[[:space:]]+[^;]*\bcss\b' "$1" 2>/dev/null; }
has_js() { grep -qE '(application|text)/javascript[[:space:]]+[^;]*\bjs\b' "$1" 2>/dev/null; }
has_include() { grep -qE '^[[:space:]]*include[[:space:]]+(/[^;]*/)?mime\.types[[:space:]]*;' "$NC" 2>/dev/null; }

# Gọi chính nginx trên máy (qua 127.0.0.1) để xem Content-Type thật của một file CSS mẫu.
test_domains() {
  command -v curl >/dev/null 2>&1 || { [ "${#DOMAINS[@]}" -gt 0 ] && emit_test - skipped "" "Thiếu curl trên VPS nên không thử được"; return; }
  for d in "${DOMAINS[@]}"; do
    ct=$(curl -sk -m 15 -o /dev/null -w '%{http_code} %{content_type}' --resolve "$d:443:127.0.0.1" "https://$d$TEST_PATH" 2>/dev/null)
    code=${ct%% *}; type=${ct#* }
    case "$type" in
      text/css*) emit_test "$d" ok "$type" "HTTP $code" ;;
      *) if [ "$code" = 404 ] || [ "$code" = 000 ]; then emit_test "$d" unknown "$type" "HTTP $code: không có file mẫu, chưa kết luận được"; else emit_test "$d" error "$type" "HTTP $code: CSS không trả text/css"; fi ;;
    esac
  done
}

BASH;
    }

    /** Script chỉ đọc: báo tình trạng mime.types, nginx.conf, vhost ghi đè và (nếu có domain) Content-Type thật. @param list<string> $domains */
    public static function buildCheckScript(array $domains): string
    {
        return self::header($domains) . <<<'BASH'
if [ -s "$MT" ]; then
  emit mime_file ok "$(wc -l < "$MT") dòng" "$MT"
else
  emit mime_file error "Thiếu hoặc rỗng" "$MT"
fi
N=$(grep -cE '^[[:space:]]*[A-Za-z0-9.+-]+/[A-Za-z0-9.+-]+[[:space:]]+[^;]+;' "$MT" 2>/dev/null)
[ -z "$N" ] && N=0
if [ "$N" -ge "$MIN_MAPPINGS" ]; then emit mime_entries ok "$N mapping" ""; else emit mime_entries error "Chỉ có $N mapping: mime.types gần như trống nên nginx trả application/octet-stream cho mọi file" "Chạy 'Sửa Content-Type' để ghi lại file chuẩn"; fi
has_css "$MT" && emit mime_css ok "text/css" "" || emit mime_css error "Không có mapping cho .css" ""
has_js "$MT" && emit mime_js ok "javascript" "" || emit mime_js error "Không có mapping cho .js" ""
if has_include; then emit include ok "nginx.conf có include mime.types" ""; else emit include error "nginx.conf không include mime.types" "$NC"; fi
dt=$(grep -E '^[[:space:]]*default_type[[:space:]]' "$NC" 2>/dev/null | head -1 | tr -s ' \t' ' ')
[ -n "$dt" ] && emit default_type ok "$dt" "" || emit default_type warn "nginx.conf không khai báo default_type" ""
over=$(grep -rlE '^[[:space:]]*(types[[:space:]]*\{|default_type[[:space:]]|add_header[[:space:]]+"?Content-Type)' "$VH" --include='*.conf' 2>/dev/null | head -20)
if [ -n "$over" ]; then
  for f in $over; do emit override warn "$(basename "$f")" "vhost có types/default_type/Content-Type riêng, có thể ghi đè mime.types"; done
else
  emit override ok "Không có vhost ghi đè" ""
fi
if "$NGX" -t >/dev/null 2>&1; then emit nginx_test ok "nginx -t hợp lệ" ""; else emit nginx_test error "nginx -t báo lỗi cấu hình" ""; fi
test_domains
printf 'MCEND|1\n'

BASH;
    }

    /**
     * Script ghi mime.types: sao lưu, ghi file mới, (tuỳ chọn) thêm include vào nginx.conf, nginx -t,
     * khôi phục bản sao lưu nếu lỗi, reload nếu hợp lệ rồi kiểm tra lại Content-Type.
     * @param list<string> $domains @param array<string,string> $extras
     */
    public static function buildApplyScript(array $domains, array $extras, bool $fixInclude, bool $reload): string
    {
        $encoded = base64_encode(self::buildMimeFile($extras));

        return self::header($domains)
            . 'NEW_B64=' . SiteDecommissioner::shellQuote($encoded) . "\n"
            . 'FIX_INCLUDE=' . ($fixInclude ? '1' : '0') . "\n"
            . 'DO_RELOAD=' . ($reload ? '1' : '0') . "\n"
            . <<<'BASH'
STAMP=$(date +%Y%m%d-%H%M%S)
HAD_MT=0; HAD_NC=0
[ -f "$MT" ] && { HAD_MT=1; cp -p "$MT" "$MT.bak-$STAMP" && emit backup ok "$MT.bak-$STAMP" ""; }
[ -f "$NC" ] && { HAD_NC=1; cp -p "$NC" "$NC.bak-$STAMP"; }

rollback() {
  [ "$HAD_MT" = 1 ] && cp -p "$MT.bak-$STAMP" "$MT" || rm -f "$MT"
  [ "$HAD_NC" = 1 ] && cp -p "$NC.bak-$STAMP" "$NC"
  emit rollback ok "Đã khôi phục cấu hình cũ từ bản sao lưu" "$STAMP"
}

if ! printf %s "$NEW_B64" | base64 -d > "$MT.new" 2>/dev/null || ! has_css "$MT.new" || ! has_js "$MT.new"; then
  rm -f "$MT.new"; emit write error "Không tạo được mime.types hợp lệ, chưa thay đổi gì" ""; printf 'MCEND|1\n'; exit 0
fi
chmod 644 "$MT.new"
mv -f "$MT.new" "$MT" && emit write ok "Đã ghi $MT ($(wc -l < "$MT") dòng)" "" || { emit write error "Không ghi được $MT" ""; printf 'MCEND|1\n'; exit 0; }

if ! has_include; then
  if [ "$FIX_INCLUDE" = 1 ] && [ "$HAD_NC" = 1 ]; then
    awk '{print; if(d==0&&s==0&&$0 ~ /^[ \t]*http[ \t]*(\{|$)/)s=1; if(s==1&&d==0&&index($0,"{")>0){print "        include mime.types;"; d=1}}' "$NC" > "$NC.new" \
      && [ -s "$NC.new" ] && mv -f "$NC.new" "$NC" && emit include ok "Đã thêm include mime.types vào khối http" "" || emit include error "Không thêm được include mime.types" ""
  else
    emit include warn "nginx.conf vẫn thiếu include mime.types (chưa bật tự thêm)" ""
  fi
fi

if "$NGX" -t >/dev/null 2>&1; then
  emit nginx_test ok "nginx -t hợp lệ" ""
  if [ "$DO_RELOAD" = 1 ]; then
    "$NGX" -s reload >/dev/null 2>&1 && emit reload ok "Đã reload nginx" "" || emit reload error "Reload nginx thất bại" ""
    sleep 1
  else
    emit reload skipped "Chưa reload nginx, cấu hình mới chưa có hiệu lực" ""
  fi
else
  emit nginx_test error "nginx -t báo lỗi sau khi thay đổi" ""
  rollback
  "$NGX" -t >/dev/null 2>&1 && emit nginx_test ok "nginx -t hợp lệ sau khi khôi phục" "" || emit nginx_test error "nginx -t vẫn lỗi sau khi khôi phục, hãy kiểm tra thủ công" ""
fi
test_domains
printf 'MCEND|1\n'

BASH;
    }

    /**
     * Đọc kết quả của hai script.
     * @return array{rows: list<array{kind:string,status:string,detail:string,note:string,domain:string}>, complete: bool, errors: int}
     */
    public static function parseOutput(string $output): array
    {
        $result = ['rows' => [], 'complete' => false, 'errors' => 0];
        foreach (preg_split('/\r\n|\n|\r/', $output) ?: [] as $line) {
            if (strpos($line, 'MCEND|') === 0) {
                $result['complete'] = true;
            } elseif (strpos($line, 'MCT|') === 0) {
                $parts = explode('|', substr($line, 4), 4);
                if (count($parts) < 3) {
                    continue;
                }
                $row = ['domain' => $parts[0] === '-' ? '' : $parts[0], 'kind' => 'test', 'status' => $parts[1], 'detail' => $parts[2], 'note' => $parts[3] ?? ''];
                $result['rows'][] = $row;
                if ($row['status'] === 'error') {
                    $result['errors']++;
                }
            } elseif (strpos($line, 'MC|') === 0) {
                $parts = explode('|', substr($line, 3), 4);
                if (count($parts) < 3) {
                    continue;
                }
                $row = ['domain' => '', 'kind' => $parts[0], 'status' => $parts[1], 'detail' => $parts[2], 'note' => $parts[3] ?? ''];
                $result['rows'][] = $row;
                if ($row['status'] === 'error') {
                    $result['errors']++;
                }
            }
        }

        return $result;
    }
}
