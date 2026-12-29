<?php

declare(strict_types=1);

/**
 * Logic thuần (không gọi mạng) cho công cụ "Gỡ website": gỡ 301 trên Cloudflare, xoá site aaPanel
 * (có sao lưu trước) và xoá DNS. Trang site_decommission.php gọi API/SSH rồi dùng các hàm ở đây
 * để lập kế hoạch, dựng script sao lưu và đọc kết quả.
 */
final class SiteDecommissioner
{
    public const WEB_ROOT = '/www/wwwroot';
    public const BACKUP_ROOT = '/www/backup/site_decommission';
    public const PENDING_ROOT = '/www/pending_delete';
    public const CONFIRM_WORD = 'XOA';
    /** Thứ tự chạy: thư mục chạy sau source để dọn phần còn sót, DNS chạy cuối. */
    public const STEPS = ['redirect', 'source', 'folder', 'dns'];
    /** Tên thư mục trong /www/wwwroot không bao giờ xoá. */
    public const RESERVED_FOLDERS = ['default', 'html', 'www', 'wwwroot', 'phpmyadmin', 'phpMyAdmin', 'backup', 'cgi-bin'];
    public const BACKUP_MODES = ['archive', 'move'];
    public const DNS_MODES = ['records', 'zone'];
    /** Domain không bao giờ được xử lý (thêm bằng biến môi trường SITE_DECOMMISSION_PROTECTED). */
    public const DEFAULT_PROTECTED = ['8kbetz.co'];
    public const REDIRECT_PHASE = 'http_request_dynamic_redirect';
    public const MAX_DOMAINS = 200;

    /** Chuẩn hoá một dòng nhập (URL, domain Unicode, có www) thành hostname ASCII; '' nếu không hợp lệ. */
    public static function normalizeDomain(string $input): string
    {
        $input = trim($input);
        if ($input === '') {
            return '';
        }
        $url = preg_match('#^[a-z][a-z0-9+.-]*://#i', $input) === 1 ? $input : 'http://' . $input;
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }
        $host = strtolower(rtrim($host, '.'));
        if (preg_match('/[^\x20-\x7e]/', $host) === 1) {
            if (!function_exists('idn_to_ascii')) {
                return '';
            }
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (!is_string($ascii) || $ascii === '') {
                return '';
            }
            $host = strtolower($ascii);
        }
        if (strpos($host, 'www.') === 0) {
            $host = substr($host, 4);
        }
        if (strlen($host) > 253 || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $host) !== 1) {
            return '';
        }

        return $host;
    }

    /** @return array{domains: list<string>, invalid: list<string>} */
    public static function parseDomainList(string $text): array
    {
        $domains = [];
        $invalid = [];
        foreach (preg_split('/[\s,;]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $item) {
            $domain = self::normalizeDomain($item);
            if ($domain === '') {
                $invalid[] = $item;
                continue;
            }
            $domains[$domain] = true;
        }

        return ['domains' => array_slice(array_keys($domains), 0, self::MAX_DOMAINS), 'invalid' => $invalid];
    }

    /** @return list<string> */
    public static function protectedDomains(string $extra = ''): array
    {
        $list = self::DEFAULT_PROTECTED;
        foreach (preg_split('/[\s,;]+/', $extra, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $item) {
            $domain = self::normalizeDomain($item);
            if ($domain !== '') {
                $list[] = $domain;
            }
        }

        return array_values(array_unique($list));
    }

    /** Domain được bảo vệ nếu trùng hoặc là subdomain của một domain trong danh sách bảo vệ. */
    public static function isProtected(string $domain, array $protected): bool
    {
        foreach ($protected as $item) {
            if ($domain === $item || self::endsWith($domain, '.' . $item)) {
                return true;
            }
        }

        return false;
    }

    public static function isWithinZone(string $host, string $zone): bool
    {
        return $host === $zone || self::endsWith($host, '.' . $zone);
    }

    /** Host thuộc về domain: chính nó hoặc www.domain. */
    public static function ownsHost(string $domain, string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));

        return $host === $domain || $host === 'www.' . $domain;
    }

    /** Các hostname (trong zone) được nhắc trong biểu thức Cloudflare Rules. */
    public static function expressionHosts(string $expression, string $zone): array
    {
        $hosts = [];
        if (preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $expression, $matches) > 0) {
            foreach ($matches[1] as $literal) {
                $literal = strtolower(stripcslashes($literal));
                if ($literal === '' || $literal[0] === '/') {
                    continue;
                }
                $literal = (string) preg_replace('#^[a-z*]+://#', '', $literal);
                $host = (string) preg_replace('#[/:?].*$#', '', $literal);
                $host = rtrim($host, '.');
                if ($host !== '' && self::isWithinZone($host, $zone)) {
                    $hosts[$host] = true;
                }
            }
        }

        return array_keys($hosts);
    }

    /**
     * Redirect Rule có thuộc domain này không.
     * Rule không nhắc host nào (ví dụ "true" = mọi request) chỉ được coi là của domain khi domain là zone gốc.
     */
    public static function redirectRuleTargetsDomain(array $rule, string $domain, string $zone): bool
    {
        $hosts = self::expressionHosts((string) ($rule['expression'] ?? ''), $zone);
        if ($hosts === []) {
            return $domain === $zone;
        }
        foreach ($hosts as $host) {
            if (self::ownsHost($domain, $host)) {
                return true;
            }
        }

        return false;
    }

    public static function isForwardingPageRule(array $rule): bool
    {
        foreach ((array) ($rule['actions'] ?? []) as $action) {
            if (is_array($action) && ($action['id'] ?? '') === 'forwarding_url') {
                return true;
            }
        }

        return false;
    }

    /** Page Rule chuyển hướng (forwarding_url) có URL nguồn trỏ vào domain (kể cả mẫu *domain, *.domain, www.domain). */
    public static function pageRuleTargetsDomain(array $rule, string $domain): bool
    {
        if (!self::isForwardingPageRule($rule)) {
            return false;
        }
        foreach ((array) ($rule['targets'] ?? []) as $target) {
            $value = strtolower((string) ($target['constraint']['value'] ?? ''));
            $value = (string) preg_replace('#^[a-z*]+://#', '', $value);
            $host = (string) preg_replace('#[/:?].*$#', '', $value);
            $host = (string) preg_replace('/^\*\.?/', '', $host);
            if ($host !== '' && self::ownsHost($domain, $host)) {
                return true;
            }
        }

        return false;
    }

    public static function pageRuleTarget(array $rule): string
    {
        $targets = [];
        foreach ((array) ($rule['targets'] ?? []) as $target) {
            $targets[] = (string) ($target['constraint']['value'] ?? '');
        }
        $forward = '';
        foreach ((array) ($rule['actions'] ?? []) as $action) {
            if (is_array($action) && ($action['id'] ?? '') === 'forwarding_url') {
                $forward = (string) ($action['value']['url'] ?? '');
            }
        }

        return implode(', ', $targets) . ($forward !== '' ? ' → ' . $forward : '');
    }

    public static function redirectRuleLabel(array $rule): string
    {
        $target = (string) ($rule['action_parameters']['from_value']['target_url']['value']
            ?? $rule['action_parameters']['from_value']['target_url']['expression'] ?? '');
        $label = trim((string) ($rule['description'] ?? ''));
        if ($label === '') {
            $label = self::shorten((string) ($rule['expression'] ?? ''), 120);
        }

        return $label . ($target !== '' ? ' → ' . $target : '');
    }

    /**
     * Kế hoạch gỡ 301.
     * $rulesets: các ruleset pha redirect, mỗi cái đã có đủ 'rules'.
     * Ruleset mà mọi rule đều thuộc domain thì xoá hẳn (deleteRuleset), còn lại thì ghi lại các rule giữ.
     *
     * @return array{rulesets: list<array>, page_rules: list<array>, count: int}
     */
    public static function planRedirects(string $domain, string $zone, array $rulesets, array $pageRules): array
    {
        $plan = ['rulesets' => [], 'page_rules' => [], 'count' => 0];
        foreach ($rulesets as $ruleset) {
            if (!is_array($ruleset) || ($ruleset['phase'] ?? '') !== self::REDIRECT_PHASE || empty($ruleset['id'])) {
                continue;
            }
            $remove = [];
            $keep = [];
            foreach ((array) ($ruleset['rules'] ?? []) as $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                if (self::redirectRuleTargetsDomain($rule, $domain, $zone)) {
                    $remove[] = self::redirectRuleLabel($rule);
                } else {
                    $keep[] = $rule;
                }
            }
            if ($remove === []) {
                continue;
            }
            $plan['rulesets'][] = [
                'id' => (string) $ruleset['id'],
                'name' => (string) ($ruleset['name'] ?? 'Redirect Rules'),
                'action' => $keep === [] ? 'delete' : 'update',
                'remove' => $remove,
                'keep' => $keep,
            ];
            $plan['count'] += count($remove);
        }
        foreach ($pageRules as $rule) {
            if (is_array($rule) && !empty($rule['id']) && self::pageRuleTargetsDomain($rule, $domain)) {
                $plan['page_rules'][] = ['id' => (string) $rule['id'], 'label' => self::pageRuleTarget($rule)];
                $plan['count']++;
            }
        }

        return $plan;
    }

    /**
     * Kế hoạch xoá DNS. Domain là zone gốc + chế độ 'zone' => xoá cả zone; ngược lại xoá các record
     * có tên là domain hoặc subdomain của domain (với zone gốc là toàn bộ record trong zone).
     *
     * @return array{mode: string, records: list<array>, note: string}
     */
    public static function planDns(string $domain, string $zone, array $records, string $mode): array
    {
        $selected = [];
        foreach ($records as $record) {
            if (!is_array($record) || empty($record['id'])) {
                continue;
            }
            $name = strtolower(rtrim((string) ($record['name'] ?? ''), '.'));
            if ($name === $domain || self::endsWith($name, '.' . $domain)) {
                $selected[] = [
                    'id' => (string) $record['id'],
                    'type' => (string) ($record['type'] ?? ''),
                    'name' => $name,
                    'content' => self::shorten((string) ($record['content'] ?? ''), 80),
                ];
            }
        }
        $note = '';
        $planMode = 'records';
        if ($mode === 'zone') {
            if ($domain === $zone) {
                $planMode = 'zone';
            } else {
                $note = 'Domain là subdomain của zone ' . $zone . ': chỉ xoá record, không xoá zone.';
            }
        }

        return ['mode' => $planMode, 'records' => $selected, 'note' => $note];
    }

    /** IP của bản ghi A gốc/www của domain (dùng để đoán VPS). */
    public static function originIps(string $domain, array $records): array
    {
        $ips = [];
        foreach ($records as $record) {
            if (!is_array($record) || ($record['type'] ?? '') !== 'A') {
                continue;
            }
            $name = strtolower(rtrim((string) ($record['name'] ?? ''), '.'));
            $ip = (string) ($record['content'] ?? '');
            if (self::ownsHost($domain, $name) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $ips[$ip] = true;
            }
        }

        return array_keys($ips);
    }

    /** @return list<int> Chỉ số VPS trong vps.json có IP trùng. */
    public static function vpsIndexesByIp(array $ips, array $vpsList): array
    {
        $found = [];
        foreach ($vpsList as $index => $vps) {
            if (is_array($vps) && in_array(trim((string) ($vps['ip'] ?? '')), $ips, true)) {
                $found[] = (int) $index;
            }
        }

        return $found;
    }

    /** URL panel và khoá API aaPanel của một VPS (giống delete_site_ui.php: trường info, mặc định http://IP:8888). */
    public static function panelConfig(array $vps): array
    {
        $url = trim((string) ($vps['info'] ?? ''));
        $ip = trim((string) ($vps['ip'] ?? ''));
        if ($url === '' && $ip !== '') {
            $url = 'http://' . $ip . ':8888';
        }
        if ($url !== '' && preg_match('#^https?://#i', $url) !== 1) {
            $url = 'http://' . $url;
        }
        // API aaPanel nằm ở gốc panel: bỏ đường dẫn bảo mật (/9c80b0e1, /v2…) trong URL đăng nhập.
        $parts = $url !== '' ? parse_url($url) : false;
        if (!is_array($parts) || empty($parts['host']) || preg_match('/^[A-Za-z0-9.-]+$/', (string) $parts['host']) !== 1) {
            $url = '';
        } else {
            $host = (string) $parts['host'];
            if (filter_var($host, FILTER_VALIDATE_IP) !== false && filter_var($ip, FILTER_VALIDATE_IP) !== false && $host !== $ip) {
                $host = $ip;
            }
            $url = strtolower((string) ($parts['scheme'] ?? 'http')) . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
        }

        return ['url' => $url, 'key' => trim((string) ($vps['aapanel_keyapi'] ?? $vps['api_key'] ?? '')), 'ip' => $ip];
    }

    /** Lấy danh sách dòng từ các kiểu phản hồi aaPanel (data, message.data, data.data, mảng thuần). */
    public static function extractRows($response): array
    {
        if (!is_array($response)) {
            return [];
        }
        if ($response !== [] && array_keys($response) === range(0, count($response) - 1)) {
            return array_values(array_filter($response, 'is_array'));
        }
        foreach (['data', 'message', 'result', 'list'] as $key) {
            if (!isset($response[$key]) || !is_array($response[$key])) {
                continue;
            }
            $rows = self::extractRows($response[$key]);
            if ($rows !== []) {
                return $rows;
            }
        }

        return [];
    }

    public static function aaPanelMessage($response, string $fallback): string
    {
        if (is_array($response)) {
            foreach (['msg', 'message', 'error'] as $key) {
                if (isset($response[$key]) && is_string($response[$key]) && $response[$key] !== '') {
                    return self::shorten(strip_tags($response[$key]), 300);
                }
                if (isset($response[$key]) && is_array($response[$key])) {
                    $inner = self::aaPanelMessage($response[$key], '');
                    if ($inner !== '') {
                        return $inner;
                    }
                }
            }
        }

        return $fallback;
    }

    /** Các dạng tên có thể lưu trong aaPanel: ASCII/Unicode, có/không www. */
    public static function hostVariants(string $domain): array
    {
        $names = [$domain, 'www.' . $domain];
        if (strpos($domain, 'xn--') !== false && function_exists('idn_to_utf8')) {
            $unicode = idn_to_utf8($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($unicode) && $unicode !== '' && $unicode !== $domain) {
                $names[] = $unicode;
                $names[] = 'www.' . $unicode;
            }
        }

        return $names;
    }

    /** ID site (pid trong bảng domain của aaPanel) đang chứa domain; null nếu không có. */
    public static function domainOwnerId(string $domain, array $domainRows): ?int
    {
        foreach ($domainRows as $row) {
            if (!is_array($row) || (int) ($row['pid'] ?? 0) <= 0) {
                continue;
            }
            $name = self::normalizeDomain((string) ($row['name'] ?? ''));
            if ($name === $domain) {
                return (int) $row['pid'];
            }
        }

        return null;
    }

    /** Các domain gắn với site (tên site + bảng domain), dạng chuẩn hoá. */
    public static function siteHosts(array $site, array $domainRows): array
    {
        $hosts = [strtolower((string) $site['name'])];
        foreach ($domainRows as $row) {
            if (is_array($row) && (int) ($row['pid'] ?? 0) === (int) $site['id']) {
                $hosts[] = strtolower(trim((string) ($row['name'] ?? '')));
            }
        }

        return array_values(array_unique(array_filter($hosts)));
    }

    /**
     * Domain khác (không phải domain/www.domain và không nằm trong danh sách cần gỡ) đang dùng chung site.
     * Có domain như vậy thì không được xoá site vì sẽ làm sập website kia.
     */
    public static function foreignHosts(string $domain, array $hosts, array $requested): array
    {
        $foreign = [];
        foreach ($hosts as $host) {
            $normalized = self::normalizeDomain($host);
            if ($normalized === '' || $normalized === $domain || in_array($normalized, $requested, true)) {
                continue;
            }
            $foreign[] = $host;
        }

        return array_values(array_unique($foreign));
    }

    /** @return list<array{id:int,name:string,username:string,password:string}> */
    public static function siteDatabases(int $siteId, array $databaseRows): array
    {
        $list = [];
        foreach ($databaseRows as $row) {
            if (is_array($row) && (int) ($row['pid'] ?? 0) === $siteId && $siteId > 0 && trim((string) ($row['name'] ?? '')) !== '') {
                $list[] = [
                    'id' => (int) ($row['id'] ?? 0),
                    'name' => trim((string) $row['name']),
                    'username' => trim((string) ($row['username'] ?? '')),
                    'password' => (string) ($row['password'] ?? ''),
                ];
            }
        }

        return $list;
    }

    /** Đường dẫn site an toàn để sao lưu/xoá: phải nằm trong /www/wwwroot/<tên>, không có .. hay ký tự lạ. */
    public static function isSafeSitePath(string $path): bool
    {
        $path = rtrim($path, '/');

        return preg_match('#^/www/wwwroot/[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#', $path) === 1
            && preg_match('#(^|/)\.\.?(/|$)#', $path) !== 1;
    }

    public static function isValidStamp(string $stamp): bool
    {
        return preg_match('/^\d{8}-\d{6}$/', $stamp) === 1;
    }

    public static function newStamp(): string
    {
        return date('Ymd-His');
    }

    public static function backupDestination(string $siteName, string $mode, string $stamp): string
    {
        $label = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $siteName), '._');
        if ($label === '') {
            $label = 'site';
        }

        return ($mode === 'move' ? self::PENDING_ROOT : self::BACKUP_ROOT) . '/' . $label . '-' . $stamp;
    }

    /**
     * Script bash sao lưu site trước khi xoá.
     *  - archive: nén thư mục site vào <BACKUP_ROOT>/<site>-<giờ>/site.tar.gz
     *  - move: chuyển thư mục site sang <PENDING_ROOT>/<site>-<giờ>/files (xoá tay sau)
     * Cả hai đều dump từng database của site (mysqldump | gzip) vào cùng thư mục.
     * Kết quả: dòng SITE/NOSRC/DB/ERR/DONE phân tách bằng tab.
     */
    public static function buildBackupScript(string $path, string $siteName, string $mode, array $databases, string $stamp): string
    {
        $path = rtrim($path, '/');
        if (!self::isSafeSitePath($path)) {
            throw new InvalidArgumentException('Đường dẫn site không an toàn: ' . $path);
        }
        if (!in_array($mode, self::BACKUP_MODES, true)) {
            throw new InvalidArgumentException('Cách sao lưu không hợp lệ.');
        }
        if (!self::isValidStamp($stamp)) {
            throw new InvalidArgumentException('Mốc thời gian không hợp lệ.');
        }
        $dest = self::backupDestination($siteName, $mode, $stamp);
        $dbLines = '';
        foreach ($databases as $db) {
            $name = (string) ($db['name'] ?? '');
            $user = (string) ($db['username'] ?? '');
            if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $name) !== 1 || preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $user) !== 1) {
                throw new InvalidArgumentException('Tên database/tài khoản không hợp lệ: ' . $name);
            }
            $dbLines .= 'dump_db ' . self::shellQuote($name) . ' ' . self::shellQuote($user) . ' ' . self::shellQuote((string) ($db['password'] ?? '')) . "\n";
        }

        $script = <<<'BASH'
set -u
set -o pipefail
SRC=__SRC__
DEST=__DEST__
MODE=__MODE__
umask 077
if [ -e "$DEST" ]; then printf 'ERR\tThư mục sao lưu đã tồn tại: %s\n' "$DEST"; exit 0; fi
mkdir -p "$DEST" || { printf 'ERR\tKhông tạo được %s\n' "$DEST"; exit 0; }
FREE=$(df -Pk "$DEST" | awk 'NR==2{print $4}')
if [ -d "$SRC" ]; then
  USED=$(du -sk "$SRC" 2>/dev/null | cut -f1)
  if [ "$MODE" = archive ]; then
    if [ "${FREE:-0}" -lt $(( ${USED:-0} + 102400 )) ]; then
      printf 'ERR\tKhông đủ dung lượng để nén: cần ~%s KB, còn %s KB\n' "$USED" "$FREE"; rmdir "$DEST" 2>/dev/null; exit 0
    fi
    tar -czf "$DEST/site.tar.gz" -C "$(dirname "$SRC")" "$(basename "$SRC")" 2>"$DEST/tar.err"; rc=$?
    if [ "$rc" -gt 1 ] || [ ! -s "$DEST/site.tar.gz" ]; then
      printf 'ERR\tNén thư mục site thất bại (tar mã %s): %s\n' "$rc" "$(head -c 300 "$DEST/tar.err" | tr '\t\n' '  ')"; exit 0
    fi
    rm -f "$DEST/tar.err"
    printf 'SITE\tarchive\t%s\t%s\n' "$DEST/site.tar.gz" "$(stat -c %s "$DEST/site.tar.gz")"
  else
    chattr -i "$SRC/.user.ini" 2>/dev/null
    if ! mv "$SRC" "$DEST/files" 2>"$DEST/mv.err"; then
      printf 'ERR\tKhông chuyển được thư mục site: %s\n' "$(head -c 300 "$DEST/mv.err" | tr '\t\n' '  ')"; exit 0
    fi
    rm -f "$DEST/mv.err"
    printf 'SITE\tmove\t%s\t%s\n' "$DEST/files" "$(( ${USED:-0} * 1024 ))"
  fi
else
  printf 'NOSRC\t%s\n' "$SRC"
fi
DUMP=$(command -v mysqldump 2>/dev/null || true)
[ -z "$DUMP" ] && [ -x /www/server/mysql/bin/mysqldump ] && DUMP=/www/server/mysql/bin/mysqldump
dump_db() {
  if [ -z "$DUMP" ]; then printf 'DBERR\t%s\tKhông tìm thấy mysqldump\n' "$1"; return; fi
  if MYSQL_PWD="$3" "$DUMP" --single-transaction --quick --routines --triggers -u "$2" "$1" 2>"$DEST/db.err" | gzip > "$DEST/db-$1.sql.gz"; then
    printf 'DB\t%s\t%s\t%s\n' "$1" "$DEST/db-$1.sql.gz" "$(stat -c %s "$DEST/db-$1.sql.gz")"
  else
    printf 'DBERR\t%s\t%s\n' "$1" "$(head -c 300 "$DEST/db.err" | tr '\t\n' '  ')"
  fi
  rm -f "$DEST/db.err"
}
__DBS__
printf 'DEST\t%s\n' "$DEST"
echo DONE
BASH;

        return strtr($script, [
            '__SRC__' => self::shellQuote($path),
            '__DEST__' => self::shellQuote($dest),
            '__MODE__' => self::shellQuote($mode),
            '__DBS__' => $dbLines,
        ]);
    }

    /**
     * @return array{done: bool, error: string, site: ?array, missing_source: bool, databases: list<array>, db_errors: list<string>, dest: string}
     */
    public static function parseBackupOutput(string $output): array
    {
        $result = ['done' => false, 'error' => '', 'site' => null, 'missing_source' => false, 'databases' => [], 'db_errors' => [], 'dest' => ''];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $parts = explode("\t", $line);
            switch ($parts[0]) {
                case 'ERR':
                    $result['error'] = trim($parts[1] ?? 'Lỗi không rõ');
                    break;
                case 'SITE':
                    $result['site'] = ['mode' => $parts[1] ?? '', 'path' => $parts[2] ?? '', 'size' => (int) ($parts[3] ?? 0)];
                    break;
                case 'NOSRC':
                    $result['missing_source'] = true;
                    break;
                case 'DB':
                    $result['databases'][] = ['name' => $parts[1] ?? '', 'path' => $parts[2] ?? '', 'size' => (int) ($parts[3] ?? 0)];
                    break;
                case 'DBERR':
                    $result['db_errors'][] = ($parts[1] ?? '') . ': ' . trim($parts[2] ?? '');
                    break;
                case 'DEST':
                    $result['dest'] = $parts[1] ?? '';
                    break;
                case 'DONE':
                    $result['done'] = true;
                    break;
            }
        }
        if ($result['error'] === '' && !$result['done']) {
            $result['error'] = 'Script sao lưu không chạy hết (mất kết nối hoặc timeout).';
        }

        return $result;
    }

    /** Sao lưu đủ để được phép xoá: không lỗi, có bản sao site (hoặc site không có thư mục) và mọi database đã dump. */
    public static function backupIsComplete(array $backup, int $expectedDatabases): bool
    {
        return $backup['done'] && $backup['error'] === '' && $backup['db_errors'] === []
            && ($backup['site'] !== null || $backup['missing_source'])
            && count($backup['databases']) === $expectedDatabases;
    }

    /**
     * Script đọc (chỉ đọc) CSDL aaPanel /www/server/panel/data/default.db để tìm site chứa domain:
     * dòng site, các domain, database (kèm tài khoản để dump), FTP và site con (WP Toolkit).
     */
    public static function buildInspectScript(string $domain): string
    {
        if (self::normalizeDomain($domain) !== $domain) {
            throw new InvalidArgumentException('Domain không hợp lệ.');
        }

        return self::pythonWrapper(self::INSPECT_PY, base64_encode((string) json_encode(self::hostVariants($domain))));
    }

    /**
     * Script xoá site bằng chính mã của aaPanel (như WpToolkitMigrator): site WP2 dùng panelSite.delete_wp_site,
     * site thường dùng panelSite.DeleteSite; xoá kèm database và FTP. Chế độ move đã chuyển thư mục đi nên path=0.
     * Kiểm tra lại id/tên/thư mục ngay trước khi xoá và đọc lại CSDL sau khi xoá.
     */
    public static function buildDeleteScript(array $site, string $backupMode): string
    {
        $path = rtrim((string) ($site['path'] ?? ''), '/');
        if ((int) ($site['id'] ?? 0) <= 0 || !self::isSafeSitePath($path) || trim((string) ($site['name'] ?? '')) === '') {
            throw new InvalidArgumentException('Thông tin site không hợp lệ.');
        }
        if (!in_array($backupMode, self::BACKUP_MODES, true)) {
            throw new InvalidArgumentException('Cách sao lưu không hợp lệ.');
        }
        $args = [
            'id' => (int) $site['id'],
            'name' => (string) $site['name'],
            'path' => (string) $site['path'],
            'path_flag' => $backupMode === 'move' ? '0' : '1',
        ];

        return self::pythonWrapper(self::DELETE_PY, base64_encode((string) json_encode($args)));
    }

    /** Đọc dòng __SD_JSON__ cuối cùng do script Python in ra. */
    public static function parseMarkerJson(string $output): array
    {
        $found = null;
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (strpos($line, self::MARKER) === 0) {
                $found = $line;
            }
        }
        if ($found === null) {
            return ['error' => 'Không đọc được kết quả từ VPS: ' . self::shorten($output, 300)];
        }
        $data = json_decode(substr($found, strlen(self::MARKER)), true);

        return is_array($data) ? $data : ['error' => 'Kết quả từ VPS không phải JSON hợp lệ.'];
    }

    /**
     * Lý do không được xoá source tự động (rỗng = được phép).
     * @return list<string>
     */
    public static function sourceBlockers(array $inspect, string $domain, array $requested): array
    {
        $site = (array) ($inspect['site'] ?? []);
        $reasons = [];
        $foreign = self::foreignHosts($domain, self::siteHosts($site + ['name' => ''], (array) ($inspect['domains'] ?? [])), $requested);
        if ($foreign !== []) {
            $reasons[] = 'Site còn phục vụ domain khác (' . implode(', ', $foreign) . '). Thêm các domain đó vào danh sách hoặc gỡ khỏi site trước.';
        }
        if ((int) ($site['parent_id'] ?? 0) > 0) {
            $reasons[] = 'Đây là site con (WP Toolkit) của site #' . (int) $site['parent_id'] . ', hãy xoá trong aaPanel.';
        }
        if (!empty($inspect['subsites'])) {
            $reasons[] = 'Site có site con: ' . implode(', ', (array) $inspect['subsites']) . '. Hãy xử lý trong aaPanel.';
        }
        if (!self::isSafeSitePath((string) ($site['path'] ?? ''))) {
            $reasons[] = 'Thư mục site không nằm trong /www/wwwroot hoặc có ký tự lạ: ' . (string) ($site['path'] ?? '');
        }
        foreach ((array) ($inspect['databases'] ?? []) as $db) {
            if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/', (string) ($db['name'] ?? '')) !== 1
                || preg_match('/^[A-Za-z0-9_.-]{1,64}$/', (string) ($db['username'] ?? '')) !== 1) {
                $reasons[] = 'Database có tên/tài khoản lạ, không dump tự động được: ' . (string) ($db['name'] ?? '');
            }
        }

        return $reasons;
    }

    /** Thư mục xoá được: con trực tiếp của /www/wwwroot, tên chỉ gồm chữ/số/._- và không phải tên dành riêng. */
    public static function isSafeFolderPath(string $path): bool
    {
        if (preg_match('#^' . preg_quote(self::WEB_ROOT, '#') . '/([A-Za-z0-9][A-Za-z0-9._-]*)$#', $path, $m) !== 1) {
            return false;
        }

        return !in_array($m[1], self::RESERVED_FOLDERS, true) && strpos($m[1], '..') === false;
    }

    /**
     * Thư mục ứng viên của domain trong /www/wwwroot: /www/wwwroot/<domain>, /www/wwwroot/www.<domain>
     * (kể cả dạng Unicode) và thư mục cấp 1 chứa thư mục của site aaPanel (nếu có).
     * @return list<string>
     */
    public static function folderCandidates(string $domain, string $sitePath = ''): array
    {
        $paths = [];
        foreach (self::hostVariants($domain) as $name) {
            $paths[] = self::WEB_ROOT . '/' . $name;
        }
        if (preg_match('#^' . preg_quote(self::WEB_ROOT, '#') . '/([^/]+)#', rtrim($sitePath, '/'), $m) === 1) {
            $paths[] = self::WEB_ROOT . '/' . $m[1];
        }

        return array_values(array_unique(array_filter($paths, [self::class, 'isSafeFolderPath'])));
    }

    /** Các host (chữ thường, bỏ www) coi là "của mình": mọi biến thể của các domain trong danh sách đang gỡ. */
    public static function requestedHosts(array $requested): array
    {
        $hosts = [];
        foreach ($requested as $domain) {
            foreach (self::hostVariants((string) $domain) as $name) {
                $name = strtolower($name);
                $hosts[strpos($name, 'www.') === 0 ? substr($name, 4) : $name] = true;
            }
        }

        return array_keys($hosts);
    }

    /** Script chỉ đọc: thông tin từng thư mục, site aaPanel và file cấu hình web server còn dùng thư mục đó. */
    public static function buildFolderInspectScript(array $paths, array $requested): string
    {
        foreach ($paths as $path) {
            if (!self::isSafeFolderPath((string) $path)) {
                throw new InvalidArgumentException('Thư mục không an toàn: ' . $path);
            }
        }

        return self::pythonWrapper(self::FOLDER_PY, base64_encode((string) json_encode([
            'paths' => array_values($paths),
            'requested' => self::requestedHosts($requested),
        ])));
    }

    /**
     * Lý do không được xoá một thư mục (rỗng = được phép).
     * Lúc xem trước ($atRun = false), thư mục còn thuộc site aaPanel đang được gỡ trong cùng danh sách vẫn được
     * coi là xoá được (sẽ chạy sau bước Xoá source). Lúc chạy, còn bất kỳ site hay cấu hình web nào dùng thì đều chặn.
     * @return list<string>
     */
    public static function folderBlockers(array $info, string $panelError, bool $atRun): array
    {
        $path = (string) ($info['path'] ?? '');
        $reasons = [];
        if (!self::isSafeFolderPath($path)) {
            $reasons[] = 'Đường dẫn không an toàn.';
        }
        if (!empty($info['is_link'])) {
            $reasons[] = 'Là liên kết (symlink), không xoá tự động.';
        } elseif (empty($info['is_dir'])) {
            $reasons[] = 'Không phải thư mục.';
        }
        if ($panelError !== '') {
            $reasons[] = 'Không đọc được CSDL aaPanel để kiểm tra site đang dùng thư mục: ' . $panelError;
        }
        foreach ((array) ($info['sites'] ?? []) as $site) {
            if ($atRun || empty($site['ours'])) {
                $reasons[] = 'Site aaPanel #' . (int) ($site['id'] ?? 0) . ' ' . ($site['name'] ?? '') . ' đang dùng thư mục này'
                    . (!empty($site['ours']) ? ' (chạy bước Xoá source trước)' : '') . '.';
            }
        }
        foreach ((array) ($info['vhosts'] ?? []) as $vhost) {
            if ($atRun || empty($vhost['ours'])) {
                $reasons[] = 'Cấu hình web server còn trỏ vào thư mục: ' . ($vhost['conf'] ?? '') . '.';
            }
        }

        return $reasons;
    }

    /**
     * Script sao lưu rồi xoá một thư mục trong /www/wwwroot.
     *  - archive: nén vào <BACKUP_ROOT>/<tên>_dir-<giờ>/folder.tar.gz rồi xoá thư mục;
     *  - move: chuyển sang <PENDING_ROOT>/<tên>_dir-<giờ>/files (xoá tay sau).
     * Bỏ cờ chattr +i (thường có ở .user.ini) trước khi xoá/chuyển.
     */
    public static function buildFolderDeleteScript(string $path, string $mode, string $stamp): string
    {
        if (!self::isSafeFolderPath($path)) {
            throw new InvalidArgumentException('Thư mục không an toàn: ' . $path);
        }
        if (!in_array($mode, self::BACKUP_MODES, true)) {
            throw new InvalidArgumentException('Cách sao lưu không hợp lệ.');
        }
        if (!self::isValidStamp($stamp)) {
            throw new InvalidArgumentException('Mốc thời gian không hợp lệ.');
        }
        $script = <<<'BASH'
set -u
set -o pipefail
ROOT=__ROOT__
SRC=__SRC__
DEST=__DEST__
MODE=__MODE__
case "$SRC" in "$ROOT"/*/*) printf 'ERR\tĐường dẫn không hợp lệ\n'; exit 0;; "$ROOT"/?*) ;; *) printf 'ERR\tĐường dẫn không hợp lệ\n'; exit 0;; esac
if [ -L "$SRC" ]; then printf 'ERR\tLà symlink, không xoá\n'; exit 0; fi
if [ ! -e "$SRC" ]; then printf 'GONE\t%s\n' "$SRC"; echo DONE; exit 0; fi
if [ ! -d "$SRC" ]; then printf 'ERR\tKhông phải thư mục\n'; exit 0; fi
umask 077
if [ -e "$DEST" ]; then printf 'ERR\tThư mục sao lưu đã tồn tại: %s\n' "$DEST"; exit 0; fi
mkdir -p "$DEST" || { printf 'ERR\tKhông tạo được %s\n' "$DEST"; exit 0; }
USED=$(du -sk "$SRC" 2>/dev/null | cut -f1)
if [ "$MODE" = archive ]; then
  FREE=$(df -Pk "$DEST" | awk 'NR==2{print $4}')
  if [ "${FREE:-0}" -lt $(( ${USED:-0} + 102400 )) ]; then
    printf 'ERR\tKhông đủ dung lượng để nén: cần ~%s KB, còn %s KB\n' "$USED" "$FREE"; rmdir "$DEST" 2>/dev/null; exit 0
  fi
  tar -czf "$DEST/folder.tar.gz" -C "$(dirname "$SRC")" "$(basename "$SRC")" 2>"$DEST/tar.err"; rc=$?
  if [ "$rc" -gt 1 ] || [ ! -s "$DEST/folder.tar.gz" ]; then
    printf 'ERR\tNén thư mục thất bại (tar mã %s), chưa xoá gì: %s\n' "$rc" "$(head -c 300 "$DEST/tar.err" | tr '\t\n' '  ')"; exit 0
  fi
  rm -f "$DEST/tar.err"
  printf 'BACKUP\tarchive\t%s\t%s\n' "$DEST/folder.tar.gz" "$(stat -c %s "$DEST/folder.tar.gz")"
  chattr -R -i "$SRC" 2>/dev/null
  rm -rf --one-file-system -- "$SRC" 2>"$DEST/rm.err"
  if [ -e "$SRC" ]; then
    printf 'ERR\tĐã nén nhưng chưa xoá hết thư mục: %s\n' "$(head -c 300 "$DEST/rm.err" | tr '\t\n' '  ')"; exit 0
  fi
  rm -f "$DEST/rm.err"
else
  chattr -R -i "$SRC" 2>/dev/null
  if ! mv "$SRC" "$DEST/files" 2>"$DEST/mv.err"; then
    printf 'ERR\tKhông chuyển được thư mục: %s\n' "$(head -c 300 "$DEST/mv.err" | tr '\t\n' '  ')"; exit 0
  fi
  rm -f "$DEST/mv.err"
  printf 'BACKUP\tmove\t%s\t%s\n' "$DEST/files" "$(( ${USED:-0} * 1024 ))"
fi
printf 'REMOVED\t%s\n' "$SRC"
echo DONE
BASH;

        return strtr($script, [
            '__ROOT__' => self::shellQuote(self::WEB_ROOT),
            '__SRC__' => self::shellQuote($path),
            '__DEST__' => self::shellQuote(self::backupDestination(basename($path) . '_dir', $mode, $stamp)),
            '__MODE__' => self::shellQuote($mode),
        ]);
    }

    /** @return array{done: bool, error: string, gone: bool, removed: bool, backup: ?array} */
    public static function parseFolderDeleteOutput(string $output): array
    {
        $result = ['done' => false, 'error' => '', 'gone' => false, 'removed' => false, 'backup' => null];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $parts = explode("\t", $line);
            switch ($parts[0]) {
                case 'ERR':
                    $result['error'] = trim($parts[1] ?? 'Lỗi không rõ');
                    break;
                case 'GONE':
                    $result['gone'] = true;
                    break;
                case 'BACKUP':
                    $result['backup'] = ['mode' => $parts[1] ?? '', 'path' => $parts[2] ?? '', 'size' => (int) ($parts[3] ?? 0)];
                    break;
                case 'REMOVED':
                    $result['removed'] = true;
                    break;
                case 'DONE':
                    $result['done'] = true;
                    break;
            }
        }
        if ($result['error'] === '' && !$result['done']) {
            $result['error'] = 'Script xoá thư mục không chạy hết (mất kết nối hoặc timeout).';
        }

        return $result;
    }

    private const FOLDER_PY = <<<'PY'
import sys, os, re, json, glob, stat, base64, sqlite3, subprocess
def emit(d):
    sys.stdout.write("__SD_JSON__" + json.dumps(d, ensure_ascii=False, default=str) + "\n")
args = json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))
ours = set(args["requested"])
def bare(h):
    h = (h or "").strip().lower().rstrip(".")
    return h[4:] if h.startswith("www.") else h
panel_error = ""
sites, hosts = [], {}
try:
    conn = sqlite3.connect("file:/www/server/panel/data/default.db?mode=ro", uri=True)
    conn.row_factory = sqlite3.Row
    sites = [dict(r) for r in conn.execute("SELECT id, name, path FROM sites")]
    for s in sites:
        hosts.setdefault(s["id"], set()).add(bare(s["name"]))
    for d in conn.execute("SELECT pid, name FROM domain"):
        hosts.setdefault(d["pid"], set()).add(bare(d["name"]))
except Exception as e:
    panel_error = str(e)
confs = []
for pattern in ("/www/server/panel/vhost/nginx/*.conf", "/www/server/panel/vhost/apache/*.conf",
                "/www/server/panel/vhost/openlitespeed/detail/*.conf", "/www/server/panel/vhost/openlitespeed/*.conf"):
    confs.extend(glob.glob(pattern))
result = []
for p in args["paths"]:
    info = {"path": p, "exists": False}
    try:
        st = os.lstat(p)
    except OSError:
        result.append(info)
        continue
    info["exists"] = True
    info["is_link"] = stat.S_ISLNK(st.st_mode)
    info["is_dir"] = stat.S_ISDIR(st.st_mode)
    try:
        import pwd
        info["owner"] = pwd.getpwuid(st.st_uid).pw_name
    except Exception:
        info["owner"] = str(st.st_uid)
    if info["is_dir"] and not info["is_link"]:
        try:
            info["entries"] = len(os.listdir(p))
        except Exception:
            info["entries"] = -1
        try:
            out = subprocess.run(["du", "-sk", p], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=90).stdout.decode()
            info["size_kb"] = int(out.split()[0])
        except Exception:
            info["size_kb"] = -1
    used = []
    for s in sites:
        sp = (s.get("path") or "").rstrip("/")
        if sp and (sp == p or sp.startswith(p + "/") or p.startswith(sp + "/")):
            hs = [h for h in hosts.get(s["id"], set()) if h]
            used.append({"id": s["id"], "name": s["name"], "path": sp, "ours": bool(hs) and all(h in ours for h in hs)})
    info["sites"] = used
    pat = re.compile(re.escape(p) + r"(?=[/;\s\"']|$)", re.M)
    refs = []
    for c in confs:
        try:
            with open(c, errors="ignore") as fh:
                text = fh.read()
        except Exception:
            continue
        if pat.search(text):
            refs.append({"conf": c, "ours": bare(os.path.basename(c)[:-5]) in ours})
    info["vhosts"] = refs
    result.append(info)
emit({"folders": result, "panel_error": panel_error})
PY;

    public const MARKER = '__SD_JSON__';

    private const INSPECT_PY = <<<'PY'
import sys, json, base64, sqlite3
def emit(d):
    sys.stdout.write("__SD_JSON__" + json.dumps(d, ensure_ascii=False, default=str) + "\n")
names = [n.lower() for n in json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))]
try:
    conn = sqlite3.connect("file:/www/server/panel/data/default.db?mode=ro", uri=True)
    conn.row_factory = sqlite3.Row
except Exception as e:
    emit({"error": "Không mở được CSDL aaPanel: %s" % e}); sys.exit(0)
def rows(sql, args=()):
    try:
        return [dict(r) for r in conn.execute(sql, args).fetchall()]
    except Exception:
        return []
marks = ",".join("?" * len(names))
site = None
found = rows("SELECT * FROM sites WHERE lower(name) IN (%s)" % marks, names)
if not found:
    owner = rows("SELECT pid FROM domain WHERE lower(name) IN (%s)" % marks, names)
    if owner:
        found = rows("SELECT * FROM sites WHERE id=?", (owner[0]["pid"],))
if not found:
    emit({"found": False}); sys.exit(0)
site = found[0]
sid = site["id"]
emit({
    "found": True,
    "site": {k: site.get(k) for k in ("id", "name", "path", "project_type", "parent_id", "status")},
    "domains": rows("SELECT id, pid, name FROM domain WHERE pid=?", (sid,)),
    "databases": rows("SELECT id, pid, name, username, password FROM databases WHERE pid=?", (sid,)),
    "ftps": [r["name"] for r in rows("SELECT name FROM ftps WHERE pid=?", (sid,))],
    "subsites": [r["name"] for r in rows("SELECT name FROM sites WHERE parent_id=?", (sid,))],
})
PY;

    private const DELETE_PY = <<<'PY'
import sys, os, io, json, base64, sqlite3, contextlib
PANEL = "/www/server/panel"
DB = PANEL + "/data/default.db"
def emit(d):
    sys.stdout.write("__SD_JSON__" + json.dumps(d, ensure_ascii=False, default=str) + "\n")
args = json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))
conn = sqlite3.connect(DB)
conn.row_factory = sqlite3.Row
row = conn.execute("SELECT * FROM sites WHERE id=?", (args["id"],)).fetchone()
if row is None:
    emit({"error": "Site #%s không còn trong aaPanel." % args["id"]}); sys.exit(0)
row = dict(row)
if row.get("name") != args["name"] or (row.get("path") or "") != args["path"]:
    emit({"error": "Site #%s đã thay đổi kể từ lúc kiểm tra, không xoá." % args["id"]}); sys.exit(0)
conn.close()
os.chdir(PANEL)
for p in (PANEL, PANEL + "/class", PANEL + "/class_v2"):
    sys.path.insert(0, p)
params = {"id": str(args["id"]), "webname": args["name"], "path": args["path_flag"], "database": "1", "ftp": "1"}
noise = io.StringIO()
method = ""
try:
    with contextlib.redirect_stdout(noise):
        import public
        try:
            from public.hook_import import hook_import
            hook_import()
        except Exception:
            pass
        get = public.to_dict_obj(params)
        try:
            from panel_site_v2 import panelSite
        except ImportError:
            from panelSite import panelSite
        site = panelSite()
        if row.get("project_type") == "WP2" and hasattr(site, "delete_wp_site"):
            method = "delete_wp_site"
            result = site.delete_wp_site(get)
        else:
            method = "DeleteSite"
            result = site.DeleteSite(get)
except Exception as e:
    emit({"error": "aaPanel báo lỗi khi xoá (%s): %s" % (method or "import", e)}); sys.exit(0)
conn = sqlite3.connect(DB)
still = conn.execute("SELECT COUNT(*) FROM sites WHERE id=?", (args["id"],)).fetchone()[0]
try:
    left = [r[0] for r in conn.execute("SELECT name FROM databases WHERE pid=?", (args["id"],))]
except Exception:
    left = []
emit({"deleted": still == 0, "method": method, "result": result, "databases_left": left,
      "path_exists": os.path.exists(args["path"])})
PY;

    private static function pythonWrapper(string $python, string $argument): string
    {
        return "PY=/www/server/panel/pyenv/bin/python3\n"
            . "[ -x \"\$PY\" ] || PY=\$(command -v python3 2>/dev/null)\n"
            . "if [ -z \"\$PY\" ]; then echo '" . self::MARKER . "{\"error\":\"Không tìm thấy python3 trên VPS\"}'; exit 0; fi\n"
            . "\"\$PY\" - " . self::shellQuote($argument) . " <<'SD_PY_EOF'\n" . $python . "\nSD_PY_EOF\n";
    }

    /** Bước nào được phép chạy cho một kế hoạch (bỏ các bước bị chặn hoặc không có gì để làm). */
    public static function runnableSteps(array $plan): array
    {
        $steps = [];
        foreach (self::STEPS as $step) {
            $info = $plan['steps'][$step] ?? null;
            if (is_array($info) && ($info['status'] ?? '') === 'ready') {
                $steps[] = $step;
            }
        }

        return $steps;
    }

    public static function shellQuote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    private static function endsWith(string $haystack, string $needle): bool
    {
        return $needle === '' || substr($haystack, -strlen($needle)) === $needle;
    }

    private static function shorten(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }
}
