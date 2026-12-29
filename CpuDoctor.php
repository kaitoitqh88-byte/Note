<?php

declare(strict_types=1);

require_once __DIR__ . '/SiteAttackBlocker.php';
require_once __DIR__ . '/CpuDoctorActions.php';

/**
 * Chẩn đoán nguyên nhân CPU cao trên VPS aaPanel và đề xuất cách xử lý.
 *
 * Script chẩn đoán chỉ đọc: tiến trình (top lấy mẫu 2 giây), log truy cập
 * các website trong vài phút gần nhất, truy vấn MySQL đang chạy, IP đang bị chặn.
 * Xử lý: chặn IP bằng ufw (hoặc iptables) và ngắt kết nối đang mở, gỡ chặn,
 * khởi động lại PHP-FPM.
 */
final class CpuDoctor
{
    public const BLOCK_COMMENT = 'cpu-doctor';
    public const DEFAULT_WINDOW_MINUTES = 5;
    public const MAX_BLOCK_PER_RUN = 500;

    /** Dải IP thật của Googlebot / Bingbot: bot xưng tên này nhưng ngoài dải là giả. */
    public const SEARCH_BOT_RANGES = [
        '66.249.64.0/19', '64.233.160.0/19', '72.14.192.0/18', '74.125.0.0/16', '209.85.128.0/17',
        '2001:4860:4801::/48',
        '40.77.167.0/24', '157.55.39.0/24', '207.46.13.0/24', '52.167.144.0/24', '13.66.139.0/24',
    ];

    public const THRESHOLDS = [
        'min_requests' => 150,      // số request tối thiểu trong cửa sổ để xét
        'flood_requests' => 600,    // vượt mức này là đề xuất chặn dù không có dấu hiệu khác
        'not_found_ratio' => 0.5,   // tỷ lệ 404 cao = đang dò đường dẫn
        'scan' => 5,
        'brute' => 10,
    ];

    /** Tiến trình quen thuộc; tiến trình khác ăn nhiều CPU sẽ bị đánh dấu "lạ". */
    private const KNOWN_PROCESSES = [
        'php-fpm', 'lsphp', 'litespeed', 'lshttpd', 'openlitespeed', 'nginx', 'httpd', 'apache2',
        'mysqld', 'mariadbd', 'redis-server', 'memcached', 'pure-ftpd', 'BT-Panel', 'BT-Task', 'python3',
        'python', 'btpython', 'fail2ban-server', 'sshd', 'systemd', 'systemd-journal', 'rsyslogd', 'cron',
        'top', 'bash', 'sh', 'awk', 'tail', 'gzip', 'tar', 'zip', 'mysqldump', 'wp', 'php', 'node', 'pm2',
        'kswapd0', 'ksoftirqd', 'kworker', 'rcu_sched', 'jbd2', 'site_total', 'clamd', 'freshclam', 'ufw',
        'iptables', 'logrotate', 'unattended-upgr', 'apt', 'apt-get', 'dpkg', 'snapd', 'containerd', 'dockerd',
    ];

    private const DIAGNOSE_SCRIPT = <<<'BASH'
set -u
export LC_ALL=C
W=__WINDOW__
printf 'SYS\tload\t%s\n' "$(cut -d' ' -f1-3 /proc/loadavg)"
printf 'SYS\tnproc\t%s\n' "$(nproc)"
printf 'SYS\tuptime\t%s\n' "$(cut -d. -f1 /proc/uptime)"
printf 'SYS\tmem\t%s\n' "$(free -m | awk '/^Mem:/{print $2, $3, $7}')"
printf 'SYS\tswap\t%s\n' "$(free -m | awk '/^Swap:/{print $2, $3}')"
# top lấy 2 mẫu cách nhau 2 giây; chỉ dùng mẫu thứ 2 (mức CPU hiện tại).
TOPOUT=$(top -bn2 -d2 -c -w 512 2>/dev/null | awk '
  /^%Cpu/ { n++; if (n==2) { gsub(",", " "); for (i=1;i<=NF;i++) { if ($(i+1)=="us") us=$i; if ($(i+1)=="sy") sy=$i; if ($(i+1)=="wa") wa=$i; if ($(i+1)=="st") st=$i; if ($(i+1)=="id") id=$i } printf "SYS\tcpu\t%s %s %s %s %s\n", us, sy, wa, st, id } next }
  /^ *PID +USER/ { p++; next }
  p==2 && NF>=12 && $9+0 > 0 {
    cmd=$12; for (i=13;i<=NF && i<=40;i++) cmd=cmd " " $i
    name=$12; sub(/:$/, "", name); gsub(/^\[|\]$/, "", name); if (name ~ /^\//) { n2=split(name, parts, "/"); name=parts[n2] }
    printf "PROC\t%s\t%s\t%s\t%s\t%s\t%s\n", $1, $2, $9, $10, name, substr(cmd, 1, 300)
  }')
printf '%s\n' "$TOPOUT"
# Tiến trình ngốn CPU (>= 5% một nhân): thời gian đã chạy, tiến trình cha, thư mục làm việc, file chạy.
printf '%s\n' "$TOPOUT" | awk -F'\t' '$1=="PROC" && $4+0 >= 5 {print $2}' | head -n 30 | while read -r pid; do
  [ -d "/proc/$pid" ] || continue
  set -- $(ps -o ppid=,etimes= -p "$pid" 2>/dev/null)
  pc=$(ps -o comm= -p "${1:-0}" 2>/dev/null)
  # Thời điểm khởi động (trường 22 của stat) để khi dừng tiến trình không nhầm PID đã cấp lại.
  st=$(sed 's/^.*) //' "/proc/$pid/stat" 2>/dev/null | awk '{print $20}')
  printf 'PINFO\t%s\t%s\t%s\t%s\t%s\t%s\n' "$pid" "${2:-0}" "$pc" "$(readlink "/proc/$pid/cwd" 2>/dev/null)" "$(readlink "/proc/$pid/exe" 2>/dev/null)" "$st"
done
# MySQL: truy vấn đang chạy (mật khẩu root lấy từ aaPanel, truyền qua biến môi trường).
MYSQL=/www/server/mysql/bin/mysql
PW=$(sqlite3 /www/server/panel/data/default.db "select mysql_root from config limit 1" 2>/dev/null || true)
if [ -x "$MYSQL" ] && [ -n "$PW" ]; then
  MYSQL_PWD="$PW" "$MYSQL" -uroot -N -B -e "select count(*), sum(command<>'Sleep') from information_schema.processlist" 2>/dev/null | awk -F'\t' '{printf "SYS\tmysql\t%s %s\n", $1, $2}'
  MYSQL_PWD="$PW" "$MYSQL" -uroot -N -B -e "select id, user, ifnull(db,''), time, ifnull(state,''), left(replace(replace(replace(info,'\n',' '),'\r',' '),'\t',' '),250), ifnull(md5(info),'') from information_schema.processlist where command<>'Sleep' and info is not null and id<>connection_id() order by time desc limit 15" 2>/dev/null | sed 's/^/SQL\t/'
fi
# Log truy cập: các phút trong cửa sổ W phút gần nhất.
MINUTES=$(for i in $(seq 0 "$W"); do date -d "-$i min" +%d/%b/%Y:%H:%M; done | paste -sd'|' -)
printf 'SYS\twindow\t%s\n' "$W"
for f in /www/wwwlogs/*.log; do
  case "$f" in *error.log|*/nginx_error.log|*/access.log) continue;; esac
  [ -s "$f" ] || continue
  site=$(basename "$f" .log)
  # Request bot đã bị nginx chặn (403) không tới PHP: không tính là request động.
  RULES="/www/server/panel/vhost/nginx/extension/$site/cpu-doctor-bots.conf"
  BADRE=$(sed -n 's/^# cpu-doctor-re: //p' "$RULES" 2>/dev/null | head -n 1)
  BADKEYS=$(sed -n 's/^# cpu-doctor-bots: //p' "$RULES" 2>/dev/null | head -n 1)
  tail -n 30000 "$f" 2>/dev/null | awk -v badre="$BADRE" -v badkeys="$BADKEYS" -v site="$site" -v mins="$MINUTES" '
    function fam(u,  l) {
      l=tolower(u)
      if (l=="" || l=="-") return "bot:(không có User-Agent)"
      if (l ~ /googlebot|google-inspectiontool|adsbot-google/) return "bot:Googlebot"
      if (l ~ /bingbot/) return "bot:Bingbot"
      if (l ~ /ahrefsbot/) return "bot:AhrefsBot"
      if (l ~ /semrushbot/) return "bot:SemrushBot"
      if (l ~ /mj12bot/) return "bot:MJ12bot"
      if (l ~ /dotbot/) return "bot:DotBot"
      if (l ~ /petalbot/) return "bot:PetalBot"
      if (l ~ /bytespider/) return "bot:Bytespider"
      if (l ~ /gptbot|chatgpt-user|oai-searchbot/) return "bot:GPTBot"
      if (l ~ /claudebot|claude-web|anthropic-ai/) return "bot:ClaudeBot"
      if (l ~ /ccbot/) return "bot:CCBot"
      if (l ~ /amazonbot/) return "bot:Amazonbot"
      if (l ~ /meta-externalagent|facebookexternalhit/) return "bot:Facebook/Meta"
      if (l ~ /yandex/) return "bot:YandexBot"
      if (l ~ /baiduspider/) return "bot:Baiduspider"
      if (l ~ /dataforseo|barkrowler|blexbot|serpstatbot|seznambot|imagesiftbot|awario/) return "bot:Bot SEO khác"
      if (l ~ /python|curl|wget|go-http|java\/|okhttp|libwww|scrapy|httpclient|axios|node-fetch|headless/) return "bot:Script/công cụ (curl, python...)"
      if (l ~ /bot|crawl|spider|slurp/) return "bot:Bot khác"
      gsub(/\t/, " ", u)
      return "ua:" substr(u, 1, 160)
    }
    BEGIN { n=split(mins, m, "|"); for (i=1;i<=n;i++) ok[m[i]]=1 }
    { t=substr($4, 2, 17); if (!(t in ok)) next
      ip=$1; split($0, q, "\""); split(q[2], r, " "); method=r[1]; uri=r[2]; path=uri; sub(/\?.*/, "", path)
      split(q[3], s, " "); status=s[1]; ua=q[6]
      total++; c[ip]++; if (status=="404") { nf[ip]++; tnf++ }
      if (method=="POST" && path ~ /(wp-login\.php|xmlrpc\.php)$/) br[ip]++
      lp=tolower(path)
      if (lp ~ /(\/\.env|\/\.git\/|\.sql(\.gz)?$|\.(zip|tar|tgz|gz|rar|7z|bak|old|backup|swp)$|phpinfo|\/administrator\/|wp-konfig|\/\.aws|phpunit|\/cgi-bin\/|\.cgi$|\/\.well-known\/.*\.php$|alfa|shell\.php|wso\.php)/) sc[ip]++
      ua1[ip]=ua; pc[ip SUBSEP path]++
      # Request động (do PHP xử lý): mọi đường dẫn không phải file tĩnh.
      denied=(status=="403" && ((badre!="" && tolower(ua) ~ badre) || (badkeys ~ /xmlrpc/ && lp ~ /xmlrpc\.php$/) || (badkeys ~ /botsearch/ && uri ~ /[?&]s=/)))
      if (!denied && lp !~ /\.(css|js|mjs|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot|map|mp4|webm|mp3|pdf|txt)$/) {
        dyn++; key=path
        if (uri ~ /[?&]s=/) { srch++; key=path "?s=*" }
        dp[key]++; uf[fam(ua)]++
        if (method=="POST") po++
        if (lp ~ /xmlrpc\.php$/) xr++
        if (lp ~ /wp-login\.php$/) lg++
        if (lp ~ /admin-ajax\.php$/) aj++
        if (lp ~ /wp-cron\.php$/) wc++
      }
    }
    END {
      if (total==0) exit
      printf "SITE\t%s\t%d\t%d\n", site, total, tnf
      printf "SITEX\t%s\t%d\t%d\t%d\t%d\t%d\t%d\t%d\n", site, dyn, po, xr, lg, aj, wc, srch
      for (k=0; k<3; k++) { b=""; bc=0; for (x in dp) if (dp[x]>bc) { bc=dp[x]; b=x } if (bc<10) break; delete dp[b]; gsub(/\t/, " ", b); printf "SITEURL\t%s\t%d\t%s\n", site, bc, substr(b, 1, 200) }
      for (k=0; k<3; k++) { b=""; bc=0; for (x in uf) if (uf[x]>bc) { bc=uf[x]; b=x } if (bc<20) break; delete uf[b]; printf "SITEUA\t%s\t%d\t%s\n", site, bc, b }
      for (ip in c) if (c[ip] >= 20) {
        best=""; bc=0
        for (k in pc) { split(k, kk, SUBSEP); if (kk[1]==ip && pc[k]>bc) { bc=pc[k]; best=kk[2] } }
        u=ua1[ip]; gsub(/\t/, " ", u); gsub(/\t/, " ", best)
        printf "IP\t%s\t%s\t%d\t%d\t%d\t%d\t%s\t%d\t%s\n", site, ip, c[ip], nf[ip]+0, sc[ip]+0, br[ip]+0, substr(u, 1, 200), bc, substr(best, 1, 200)
      }
    }'
done
__BOT_READ__
# Whitelist của Fail2ban và danh sách IP đang chặn.
cat /etc/fail2ban/jail.local /etc/fail2ban/jail.d/*.local /etc/fail2ban/jail.d/*.conf 2>/dev/null | grep -E '^\s*ignoreip\s*=' | sed 's/^[^=]*=/IGNORE\t/'
if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q 'Status: active'; then
  printf 'SYS\tfirewall\tufw\n'
  ufw status 2>/dev/null | grep "# __COMMENT__" | awk '{print "BLOCKED\t" $3}'
elif command -v iptables >/dev/null 2>&1; then
  printf 'SYS\tfirewall\tiptables\n'
  iptables -S INPUT 2>/dev/null | grep -- "--comment __COMMENT__" | awk '{for(i=1;i<=NF;i++) if($i=="-s") print "BLOCKED\t" $(i+1)}' | sed 's#/32$##'
else
  printf 'SYS\tfirewall\tnone\n'
fi
for v in /www/server/php/*/sbin/php-fpm; do [ -x "$v" ] && printf 'PHP\t%s\n' "$(basename "$(dirname "$(dirname "$v")")")"; done
printf 'SYS\tdone\t1\n'
BASH;

    private const BLOCK_SCRIPT = <<<'BASH'
set -u
export LC_ALL=C
ACT=__ACTION__
if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q 'Status: active'; then FW=ufw
elif command -v iptables >/dev/null 2>&1; then FW=iptables
else echo "__CD_FAIL__ Không có ufw hoặc iptables"; exit 0; fi
for ip in __IPS__; do
  case "$ip" in *:*) IPT=ip6tables;; *) IPT=iptables;; esac
  if [ "$ACT" = block ]; then
    if [ "$FW" = ufw ]; then
      ufw prepend deny from "$ip" comment '__COMMENT__' >/dev/null 2>&1 || ufw insert 1 deny from "$ip" comment '__COMMENT__' >/dev/null 2>&1
    else
      $IPT -C INPUT -s "$ip" -m comment --comment '__COMMENT__' -j DROP 2>/dev/null || $IPT -I INPUT -s "$ip" -m comment --comment '__COMMENT__' -j DROP
    fi
    ss -K dst "$ip" >/dev/null 2>&1 || true
    command -v conntrack >/dev/null 2>&1 && conntrack -D -s "$ip" >/dev/null 2>&1 || true
    echo "__CD_OK__ $ip"
  else
    if [ "$FW" = ufw ]; then
      ufw delete deny from "$ip" >/dev/null 2>&1 && echo "__CD_OK__ $ip" || echo "__CD_FAIL__ $ip"
    else
      $IPT -D INPUT -s "$ip" -m comment --comment '__COMMENT__' -j DROP 2>/dev/null && echo "__CD_OK__ $ip" || echo "__CD_FAIL__ $ip"
    fi
  fi
done
echo "__CD_FW__ $FW"
BASH;

    public static function buildDiagnoseScript(int $windowMinutes = self::DEFAULT_WINDOW_MINUTES): string
    {
        $windowMinutes = max(1, min(30, $windowMinutes));

        return strtr(self::DIAGNOSE_SCRIPT, ['__BOT_READ__' => CpuDoctorActions::BOT_READ_SCRIPT, '__WINDOW__' => (string) $windowMinutes, '__COMMENT__' => self::BLOCK_COMMENT]);
    }

    /** Script chặn (block) hoặc gỡ chặn (unblock) danh sách IP/CIDR đã kiểm tra. */
    public static function buildFirewallScript(string $action, array $entries): string
    {
        if (!in_array($action, ['block', 'unblock'], true)) {
            throw new InvalidArgumentException('Thao tác tường lửa không hợp lệ.');
        }
        $clean = [];
        foreach ($entries as $entry) {
            $clean[] = SiteAttackBlocker::normalizeEntry((string) $entry);
        }
        $clean = array_values(array_unique($clean));
        if ($clean === []) {
            throw new InvalidArgumentException('Chưa chọn IP nào.');
        }
        if (count($clean) > self::MAX_BLOCK_PER_RUN) {
            throw new InvalidArgumentException('Tối đa ' . self::MAX_BLOCK_PER_RUN . ' IP mỗi lần.');
        }

        return strtr(self::BLOCK_SCRIPT, [
            '__ACTION__' => $action,
            '__IPS__' => implode(' ', $clean), // đã chuẩn hóa: chỉ gồm hex, số, '.', ':', '/'
            '__COMMENT__' => self::BLOCK_COMMENT,
        ]);
    }

    /** Kết quả script tường lửa: [ok => [...], failed => [...], firewall => ufw|iptables, error => ?] */
    public static function parseFirewallOutput(string $output): array
    {
        $result = ['ok' => [], 'failed' => [], 'firewall' => '', 'error' => ''];
        foreach (preg_split('/\r?\n/', $output) as $line) {
            if (preg_match('/^__CD_OK__ (\S+)/', $line, $m)) {
                $result['ok'][] = $m[1];
            } elseif (preg_match('/^__CD_FAIL__ (.+)$/', $line, $m)) {
                if (filter_var(explode('/', trim($m[1]))[0], FILTER_VALIDATE_IP)) {
                    $result['failed'][] = trim($m[1]);
                } else {
                    $result['error'] = trim($m[1]);
                }
            } elseif (preg_match('/^__CD_FW__ (\S+)/', $line, $m)) {
                $result['firewall'] = $m[1];
            }
        }

        return $result;
    }

    public static function buildRestartPhpScript(string $version): string
    {
        if (!preg_match('/^\d{2,3}$/', $version)) {
            throw new InvalidArgumentException('Phiên bản PHP không hợp lệ.');
        }

        return "set -u\nif [ -x /etc/init.d/php-fpm-{$version} ]; then /etc/init.d/php-fpm-{$version} restart 2>&1 | tail -3; "
            . "else systemctl restart php-fpm-{$version} 2>&1 | tail -3; fi\n"
            . "sleep 1; pgrep -f 'php/{$version}/' >/dev/null && echo __CD_OK__ || echo __CD_FAIL__\n";
    }

    /** Đọc output thô của script chẩn đoán thành cấu trúc dữ liệu. */
    public static function parseDiagnose(string $output): array
    {
        $data = [
            'load' => [0.0, 0.0, 0.0], 'nproc' => 1, 'uptime' => 0,
            'cpu' => ['us' => 0.0, 'sy' => 0.0, 'wa' => 0.0, 'st' => 0.0, 'id' => 100.0],
            'mem' => ['total' => 0, 'used' => 0, 'available' => 0], 'swap' => ['total' => 0, 'used' => 0],
            'mysql' => null, 'window' => self::DEFAULT_WINDOW_MINUTES, 'firewall' => 'none',
            'processes' => [], 'queries' => [], 'sites' => [], 'ips' => [], 'ignore' => [], 'blocked' => [],
            'php_versions' => [], 'complete' => false, 'pinfo' => [], 'bot_rules' => CpuDoctorActions::parseBotRules($output),
            'wp_cron_sites' => CpuDoctorActions::parseWpCronSites($output),
        ];
        $detail = [];
        foreach (preg_split('/\r?\n/', $output) as $line) {
            $f = explode("\t", $line);
            switch ($f[0]) {
                case 'SYS':
                    $value = trim($f[2] ?? '');
                    $n = preg_split('/\s+/', $value);
                    switch ($f[1] ?? '') {
                        case 'load': $data['load'] = array_map('floatval', array_pad($n, 3, '0')); break;
                        case 'nproc': $data['nproc'] = max(1, (int) $value); break;
                        case 'uptime': $data['uptime'] = (int) $value; break;
                        case 'cpu':
                            [$us, $sy, $wa, $st, $id] = array_map('floatval', array_pad($n, 5, '0'));
                            $data['cpu'] = ['us' => $us, 'sy' => $sy, 'wa' => $wa, 'st' => $st, 'id' => $id];
                            break;
                        case 'mem': [$t, $u, $a] = array_map('intval', array_pad($n, 3, '0')); $data['mem'] = ['total' => $t, 'used' => $u, 'available' => $a]; break;
                        case 'swap': [$t, $u] = array_map('intval', array_pad($n, 2, '0')); $data['swap'] = ['total' => $t, 'used' => $u]; break;
                        case 'mysql': [$t, $a] = array_map('intval', array_pad($n, 2, '0')); $data['mysql'] = ['threads' => $t, 'active' => $a]; break;
                        case 'window': $data['window'] = (int) $value; break;
                        case 'firewall': $data['firewall'] = $value; break;
                        case 'done': $data['complete'] = true; break;
                    }
                    break;
                case 'PROC':
                    if (count($f) >= 7) {
                        $data['processes'][] = ['pid' => (int) $f[1], 'user' => $f[2], 'cpu' => (float) $f[3],
                            'mem' => (float) $f[4], 'name' => $f[5], 'command' => $f[6]];
                    }
                    break;
                case 'SQL':
                    if (count($f) >= 7) {
                        $data['queries'][] = ['id' => (int) $f[1], 'user' => $f[2], 'db' => $f[3], 'time' => (int) $f[4],
                            'state' => $f[5], 'query' => $f[6], 'hash' => preg_match('/^[0-9a-f]{32}$/', $f[7] ?? '') ? $f[7] : ''];
                    }
                    break;
                case 'SITE':
                    if (count($f) >= 4) {
                        $data['sites'][] = ['site' => $f[1], 'requests' => (int) $f[2], 'not_found' => (int) $f[3]];
                    }
                    break;
                case 'SITEX':
                    if (count($f) >= 9) {
                        $detail[$f[1]] = array_merge($detail[$f[1]] ?? [], array_combine(
                            ['dynamic', 'post', 'xmlrpc', 'login', 'ajax', 'wp_cron', 'search'],
                            array_map('intval', array_slice($f, 2, 7))
                        ));
                    }
                    break;
                case 'SITEURL':
                    if (count($f) >= 4) {
                        $detail[$f[1]]['urls'][] = ['count' => (int) $f[2], 'path' => $f[3]];
                    }
                    break;
                case 'SITEUA':
                    if (count($f) >= 4 && preg_match('/^(bot|ua):(.*)$/s', $f[3], $m)) {
                        $detail[$f[1]]['agents'][] = ['count' => (int) $f[2], 'bot' => $m[1] === 'bot', 'name' => $m[2]];
                    }
                    break;
                case 'PINFO':
                    if (count($f) >= 6 && ctype_digit($f[1])) {
                        $data['pinfo'][(int) $f[1]] = ['etime' => (int) $f[2], 'parent' => $f[3], 'cwd' => $f[4], 'exe' => $f[5],
                            'start' => ctype_digit($f[6] ?? '') ? $f[6] : ''];
                    }
                    break;
                case 'IP':
                    if (count($f) >= 10 && filter_var($f[2], FILTER_VALIDATE_IP)) {
                        $data['ips'][] = ['site' => $f[1], 'ip' => $f[2], 'requests' => (int) $f[3], 'not_found' => (int) $f[4],
                            'scan' => (int) $f[5], 'brute' => (int) $f[6], 'ua' => $f[7], 'top_count' => (int) $f[8], 'top_path' => $f[9]];
                    }
                    break;
                case 'IGNORE':
                    $data['ignore'] = array_merge($data['ignore'], SiteAttackBlocker::extractRanges($f[1] ?? ''));
                    break;
                case 'BLOCKED':
                    try {
                        $data['blocked'][] = SiteAttackBlocker::normalizeEntry($f[1] ?? '', false);
                    } catch (InvalidArgumentException $e) {
                    }
                    break;
                case 'PHP':
                    if (preg_match('/^\d{2,3}$/', $f[1] ?? '')) {
                        $data['php_versions'][] = $f[1];
                    }
                    break;
            }
        }
        usort($data['processes'], static fn ($a, $b) => $b['cpu'] <=> $a['cpu']);
        $emptyDetail = ['dynamic' => 0, 'post' => 0, 'xmlrpc' => 0, 'login' => 0, 'ajax' => 0, 'wp_cron' => 0, 'search' => 0, 'urls' => [], 'agents' => []];
        foreach ($data['sites'] as &$site) {
            $site += array_merge($emptyDetail, $detail[$site['site']] ?? []);
        }
        unset($site);
        usort($data['sites'], static fn ($a, $b) => $b['requests'] <=> $a['requests']);
        $data['ignore'] = array_values(array_unique($data['ignore']));
        $data['blocked'] = array_values(array_unique($data['blocked']));

        return $data;
    }

    public static function isFakeSearchBot(string $ip, string $userAgent): bool
    {
        if (!preg_match('/googlebot|bingbot|adsbot-google|google-inspectiontool/i', $userAgent)) {
            return false;
        }

        return !SiteAttackBlocker::ipInAnyRange($ip, self::SEARCH_BOT_RANGES);
    }

    /**
     * Phân tích dữ liệu chẩn đoán: CPU theo nhóm tiến trình, kết luận nguyên nhân,
     * IP nghi vấn (gộp qua mọi site) kèm lý do và đề xuất chặn.
     */
    public static function analyze(array $d, array $protectedRanges = []): array
    {
        $nproc = max(1, (int) $d['nproc']);
        $busy = round(100 - (float) $d['cpu']['id'], 1);

        // Nhóm tiến trình. top báo %CPU theo 1 nhân, quy về % toàn máy.
        $groups = [];
        foreach ($d['processes'] as $p) {
            $name = (string) $p['name'];
            if (strpos($name, 'php-fpm') === 0) {
                $name = 'php-fpm';
            }
            $g = &$groups[$name];
            $g['name'] = $name;
            $g['cpu'] = ($g['cpu'] ?? 0) + $p['cpu'] / $nproc;
            $g['count'] = ($g['count'] ?? 0) + 1;
            $g['users'][$p['user']] = true;
            unset($g);
        }
        foreach ($groups as &$g) {
            $g['cpu'] = round($g['cpu'], 1);
            $g['users'] = array_keys($g['users']);
            $g['known'] = self::isKnownProcess($g['name']);
        }
        unset($g);
        usort($groups, static fn ($a, $b) => $b['cpu'] <=> $a['cpu']);

        // IP: gộp theo IP qua các site.
        $protected = array_merge($protectedRanges, $d['ignore']);
        $blocked = array_flip($d['blocked']);
        $ips = [];
        foreach ($d['ips'] as $row) {
            $ip = $row['ip'];
            $e = &$ips[$ip];
            $e['ip'] = $ip;
            foreach (['requests', 'not_found', 'scan', 'brute'] as $k) {
                $e[$k] = ($e[$k] ?? 0) + $row[$k];
            }
            $e['sites'][$row['site']] = $row['requests'];
            if (($e['top_count'] ?? -1) < $row['top_count']) {
                $e['top_count'] = $row['top_count'];
                $e['top_path'] = $row['site'] . $row['top_path'];
            }
            $e['ua'] = $row['ua'];
            unset($e);
        }
        $t = self::THRESHOLDS;
        $cloudflareShare = 0;
        $totalRequests = array_sum(array_column($d['sites'], 'requests'));
        foreach ($ips as &$e) {
            arsort($e['sites']);
            $e['cloudflare'] = SiteAttackBlocker::ipInAnyRange($e['ip'], SiteAttackBlocker::CLOUDFLARE_RANGES);
            if ($e['cloudflare']) {
                $cloudflareShare += $e['requests'];
            }
            $e['protected'] = SiteAttackBlocker::isProtectedIp($e['ip'], $protected);
            $e['blocked'] = isset($blocked[$e['ip']]);
            $e['fake_bot'] = self::isFakeSearchBot($e['ip'], $e['ua']);
            $reasons = [];
            $ratio = $e['requests'] > 0 ? $e['not_found'] / $e['requests'] : 0;
            if ($e['requests'] >= $t['min_requests']) {
                if ($ratio >= $t['not_found_ratio']) {
                    $reasons[] = round($ratio * 100) . '% là 404 (dò đường dẫn)';
                }
                if (trim($e['ua']) === '' || $e['ua'] === '-') {
                    $reasons[] = 'không có User-Agent';
                }
            }
            if ($e['scan'] >= $t['scan']) {
                $reasons[] = $e['scan'] . ' lần dò file nhạy cảm';
            }
            if ($e['brute'] >= $t['brute']) {
                $reasons[] = $e['brute'] . ' lần dò mật khẩu WordPress';
            }
            if ($e['fake_bot'] && $e['requests'] >= 50) {
                $reasons[] = 'giả danh Googlebot/Bingbot';
            }
            if ($e['requests'] >= $t['flood_requests']) {
                $reasons[] = 'quá nhiều request (' . $e['requests'] . ')';
            }
            $e['reasons'] = $reasons;
            $e['suggested'] = $reasons !== [] && !$e['protected'] && !$e['blocked'];
        }
        unset($e);
        uasort($ips, static fn ($a, $b) => [$b['suggested'], $b['requests']] <=> [$a['suggested'], $a['requests']]);
        $ips = array_values($ips);

        // Kết luận.
        $findings = [];
        $top = $groups[0] ?? null;
        $load1 = (float) $d['load'][0];
        $level = $busy >= 80 || $load1 >= $nproc * 1.5 ? 'high' : ($busy >= 50 || $load1 >= $nproc ? 'medium' : 'normal');
        if ($level === 'normal') {
            $findings[] = ['info', 'CPU hiện tại bình thường (' . $busy . '% bận, load ' . $load1 . ' / ' . $nproc . ' nhân). Nếu CPU cao theo từng đợt, hãy quét lại lúc đang cao.'];
        }
        if ((float) $d['cpu']['wa'] >= 20) {
            $findings[] = ['warn', 'Chờ ổ đĩa (iowait) ' . $d['cpu']['wa'] . '%: ổ đĩa chậm hoặc đang có backup / ghi log lớn.'];
        }
        if ((float) $d['cpu']['st'] >= 10) {
            $findings[] = ['warn', 'CPU bị nhà cung cấp lấy (steal) ' . $d['cpu']['st'] . '%: VPS bị chia sẻ quá tải, cần báo nhà cung cấp.'];
        }
        foreach ($groups as $g) {
            if ($g['cpu'] < 10) {
                break;
            }
            if (!$g['known']) {
                $findings[] = ['danger', 'Tiến trình lạ "' . $g['name'] . '" (user ' . implode(', ', $g['users']) . ') dùng ' . $g['cpu'] . '% CPU. Có thể là mã độc / đào coin: kiểm tra ngay.'];
            }
        }
        $suggested = array_values(array_filter($ips, static fn ($e) => $e['suggested']));
        if ($top !== null && in_array($top['name'], ['php-fpm', 'lsphp', 'litespeed', 'nginx', 'httpd'], true) && $top['cpu'] >= 20) {
            $findings[] = ['warn', 'Phần lớn CPU do web/PHP (' . $top['name'] . ' ' . $top['cpu'] . '%). Nguyên nhân thường là bot quét hoặc lưu lượng lớn vào một vài website.'];
        }
        if ($top !== null && in_array($top['name'], ['mysqld', 'mariadbd'], true) && $top['cpu'] >= 20) {
            $findings[] = ['warn', 'MySQL dùng ' . $top['cpu'] . '% CPU. Xem các truy vấn chạy lâu bên dưới; thường do plugin nặng hoặc bot gọi trang tìm kiếm/lọc.'];
        }
        if ($suggested !== []) {
            $findings[] = ['danger', count($suggested) . ' IP có dấu hiệu tấn công/quét, tạo ' . array_sum(array_column($suggested, 'requests'))
                . ' / ' . $totalRequests . ' request trong ' . $d['window'] . ' phút. Đề xuất chặn.'];
        }
        if ($totalRequests > 0 && $cloudflareShare / $totalRequests > 0.5) {
            $findings[] = ['info', 'Phần lớn request đến từ IP Cloudflare: log không có IP thật. Với site sau Cloudflare, dùng công cụ 4.13 Chặn tấn công Website (chặn theo CF-Connecting-IP).'];
        }
        if ($d['swap']['total'] > 0 && $d['swap']['used'] > $d['swap']['total'] * 0.5 && $d['mem']['available'] < $d['mem']['total'] * 0.1) {
            $findings[] = ['warn', 'RAM gần hết và đang dùng nhiều swap: máy chậm, CPU tăng do hoán đổi bộ nhớ.'];
        }
        $slow = array_filter($d['queries'], static fn ($q) => $q['time'] >= 10);
        if ($slow !== []) {
            $findings[] = ['warn', count($slow) . ' truy vấn MySQL chạy trên 10 giây.'];
        }

        return [
            'level' => $level,
            'busy' => $busy,
            'groups' => $groups,
            'ips' => $ips,
            'suggested_count' => count($suggested),
            'total_requests' => $totalRequests,
            'findings' => $findings,
            'causes' => self::explainCauses($d, $groups, $suggested, $busy),
        ];
    }

    private const WEB_PHP = ['php-fpm', 'lsphp'];
    private const WEB_SERVERS = ['nginx', 'httpd', 'apache2', 'litespeed', 'lshttpd', 'openlitespeed'];
    private const DATABASES = ['mysqld', 'mariadbd'];
    private const BACKUP_PROCESSES = ['tar', 'gzip', 'pigz', 'zip', 'xz', 'bzip2', 'zstd', '7z', 'mysqldump', 'rsync', 'BT-Task'];
    /** Bot SEO / AI / công cụ thường không mang lại lượt truy cập, nên chặn khi gây tải. */
    private const UNWANTED_BOTS = '/^(AhrefsBot|SemrushBot|MJ12bot|DotBot|PetalBot|Bytespider|GPTBot|ClaudeBot|CCBot|Amazonbot|Bot SEO khác|Script|\(không có)/';
    private const SCANNERS = ['clamd', 'clamscan', 'freshclam', 'fail2ban-server', 'site_total'];

    /**
     * Giải thích CPU đang bị dùng vào việc gì: mỗi nguyên nhân có phần CPU ước tính
     * (% toàn máy), bằng chứng và việc nên làm. Sắp xếp nguyên nhân lớn nhất lên đầu.
     *
     * CPU của PHP-FPM không gắn được với website qua tiến trình (mọi pool chạy user www),
     * nên được chia cho các website theo số request động trong log cùng cửa sổ thời gian.
     *
     * @param array $groups    nhóm tiến trình từ analyze() (cpu đã quy về % toàn máy)
     * @param array $suggested IP đề xuất chặn từ analyze()
     */
    public static function explainCauses(array $d, array $groups, array $suggested, float $busy): array
    {
        $nproc = max(1, (int) $d['nproc']);
        $window = max(1, (int) $d['window']);
        $pinfo = $d['pinfo'] ?? [];
        $rules = $d['bot_rules'] ?? [];
        $cronSites = $d['wp_cron_sites'] ?? [];
        $inspectCron = CpuDoctorActions::inspectButton('Xem các lịch cron', 'cron');
        $causes = [];
        $add = static function (string $level, string $title, float $share, array $evidence, array $actions, bool $estimated = false) use (&$causes): void {
            $causes[] = [
                'level' => $level, 'title' => $title, 'share' => round($share, 1), 'estimated' => $estimated, 'overlap' => false,
                'evidence' => array_values(array_filter($evidence, 'strlen')),
            ] + CpuDoctorActions::splitActions($actions);
        };
        $cpu = [];
        foreach ($groups as $g) {
            $cpu[$g['name']] = (float) $g['cpu'];
        }
        $sumOf = static fn (array $names): float => array_sum(array_intersect_key($cpu, array_flip($names)));
        $handled = array_merge(self::WEB_PHP, self::WEB_SERVERS, self::DATABASES, self::BACKUP_PROCESSES, self::SCANNERS);

        // 1. Tiến trình lạ: nghi mã độc / đào coin.
        foreach ($groups as $g) {
            if ($g['known'] || $g['cpu'] < 3) {
                continue;
            }
            $handled[] = $g['name'];
            $evidence = [];
            $deleted = false;
            $site = '';
            $strange = array_values(array_filter($d['processes'], static fn ($p) => $p['name'] === $g['name']));
            foreach (array_slice($strange, 0, 3) as $p) {
                $info = $pinfo[$p['pid']] ?? null;
                $evidence[] = self::describeProcess($p, $info, $nproc);
                $deleted = $deleted || ($info !== null && strpos($info['exe'], '(deleted)') !== false);
                $site = $site !== '' ? $site : self::siteFromPath($p['command'] . ' ' . ($info['cwd'] ?? '') . ' ' . ($info['exe'] ?? ''));
            }
            if ($deleted) {
                $evidence[] = 'File chạy đã bị xoá khỏi ổ đĩa sau khi khởi động: dấu hiệu rõ của mã độc.';
            }
            $add('danger', 'Tiến trình lạ "' . $g['name'] . '" (user ' . implode(', ', $g['users']) . '): nghi mã độc / đào coin', $g['cpu'], $evidence, [
                ['Xem lệnh và file chạy: cat /proc/PID/cmdline; ls -la /proc/PID/exe /proc/PID/cwd',
                    $strange !== [] ? CpuDoctorActions::inspectButton('Xem tiến trình ' . $strange[0]['pid'], 'process', (string) $strange[0]['pid']) : null],
                ['Nếu không nhận ra: kill -9 PID, xoá file chạy, kiểm tra crontab -l -u ' . ($g['users'][0] ?? 'www') . ', /etc/cron.d, /var/spool/cron và systemd service lạ',
                    CpuDoctorActions::processButton('Dừng tiến trình', 'kill_process', $strange, $pinfo), $inspectCron],
                [$site !== '' ? 'Quét webshell website ' . $site . ' bằng công cụ 4.16 (mã độc thường vào qua website)' : 'Quét webshell các website bằng công cụ 4.16',
                    CpuDoctorActions::linkButton('Mở công cụ 4.16', 'webshell_scanner.php')],
            ]);
        }

        // 2. PHP chạy dòng lệnh: wp-cron, WP-CLI, script cron.
        $cli = [];
        foreach ($d['processes'] as $p) {
            if (!preg_match('/^(php\d*|php-cli|wp)$/', (string) $p['name'])) {
                continue;
            }
            $info = $pinfo[$p['pid']] ?? null;
            $site = self::siteFromPath($p['command'] . ' ' . ($info['cwd'] ?? ''));
            $kind = strpos($p['command'], 'wp-cron.php') !== false ? 'wp-cron'
                : (preg_match('#(^|[\s/])wp(\s|$)|wp-cli#', $p['command']) ? 'WP-CLI' : 'script PHP');
            $key = $site . '|' . $kind;
            $c = &$cli[$key];
            $c['site'] = $site;
            $c['kind'] = $kind;
            $c['cpu'] = ($c['cpu'] ?? 0) + $p['cpu'] / $nproc;
            $c['procs'][] = $p;
            $c['commands'][$p['command']] = ($c['commands'][$p['command']] ?? 0) + 1;
            $c['etime'] = max($c['etime'] ?? 0, (int) ($info['etime'] ?? 0));
            $c['parents'][(string) ($info['parent'] ?? '')] = true;
            unset($c);
        }
        foreach (['php', 'php-cli', 'wp'] as $name) {
            $handled[] = $name;
        }
        foreach ($cli as $c) {
            if ($c['cpu'] < 2) {
                continue;
            }
            $overlap = max($c['commands']);
            $evidence = [count($c['procs']) . ' tiến trình đang chạy' . ($c['etime'] > 0 ? ', lâu nhất ' . self::formatDuration($c['etime']) : '')
                . (isset($c['parents']['cron']) || isset($c['parents']['crond']) ? ', khởi động từ cron' : '')];
            if ($overlap >= 2) {
                $evidence[] = $overlap . ' bản của cùng một lệnh chạy chồng nhau (lần trước chưa xong lần sau đã chạy).';
            }
            foreach (array_slice(array_keys($c['commands']), 0, 2) as $command) {
                $evidence[] = 'Lệnh: ' . self::shorten($command, 160);
            }
            $actions = [];
            if ($c['kind'] === 'wp-cron') {
                $actions[] = ['Đặt define(\'DISABLE_WP_CRON\', true) trong wp-config.php và chạy wp-cron bằng cron hệ thống 5–15 phút/lần',
                    CpuDoctorActions::wpCronButton($c['site'], $cronSites)];
            }
            if ($overlap >= 2 || $c['etime'] >= 600) {
                // Giữ bản chạy lâu nhất của mỗi lệnh, chỉ đề nghị dừng các bản chạy chồng phía sau.
                $byCommand = [];
                foreach ($c['procs'] as $p) {
                    $byCommand[$p['command']][] = $p;
                }
                $duplicates = [];
                foreach ($byCommand as $same) {
                    usort($same, static fn ($a, $b) => ($pinfo[$b['pid']]['etime'] ?? 0) <=> ($pinfo[$a['pid']]['etime'] ?? 0));
                    $duplicates = array_merge($duplicates, array_slice($same, 1));
                }
                $actions[] = ['Bọc lệnh cron bằng: flock -n /tmp/<tên>.lock nice -n 10 timeout 600 <lệnh> để không chạy chồng và không chạy quá lâu',
                    CpuDoctorActions::processButton('Dừng các bản chạy chồng', 'kill_process', $duplicates, $pinfo),
                    CpuDoctorActions::processButton('Giảm ưu tiên', 'renice', $c['procs'], $pinfo)];
            }
            $actions[] = ['Kiểm tra lịch trong aaPanel → Cron và crontab -l -u www; giảm tần suất nếu chạy dày', $inspectCron];
            if ($c['etime'] >= 1800) {
                $hung = array_filter($c['procs'], static fn ($p) => ($pinfo[$p['pid']]['etime'] ?? 0) >= 1800);
                $actions[] = ['Tiến trình chạy quá 30 phút có thể bị treo: kill PID rồi xem log của script',
                    CpuDoctorActions::processButton('Dừng tiến trình treo', 'kill_process', $hung, $pinfo)];
            }
            $title = ($c['kind'] === 'script PHP' ? 'Script PHP chạy dòng lệnh' : $c['kind']) . ($c['site'] !== '' ? ' của ' . $c['site'] : '');
            $add($overlap >= 2 || $c['cpu'] >= 20 ? 'danger' : 'warn', $title, $c['cpu'], $evidence, $actions);
        }

        // 3. PHP-FPM theo website. Worker PHP-FPM đổi thư mục làm việc sang thư mục website
        //    đang xử lý, nên worker ngốn CPU (có PINFO) được gán thẳng cho website đó. Phần CPU
        //    còn lại (worker nhỏ, không đọc được) chia theo số request PHP trong log.
        $webCpu = $sumOf(self::WEB_PHP);
        if ($webCpu >= 3) {
            $measured = [];
            foreach ($d['processes'] as $p) {
                $info = $pinfo[$p['pid']] ?? null;
                $isWeb = strpos((string) $p['name'], 'php-fpm') === 0 || $p['name'] === 'lsphp';
                $site = $info !== null && $isWeb ? self::siteFromPath($info['cwd']) : '';
                if ($site !== '') {
                    $measured[$site]['cpu'] = ($measured[$site]['cpu'] ?? 0) + $p['cpu'] / $nproc;
                    $measured[$site]['workers'] = ($measured[$site]['workers'] ?? 0) + 1;
                }
            }
            $remaining = max(0.0, $webCpu - array_sum(array_column($measured, 'cpu')));
            $bySite = [];
            foreach ($d['sites'] as $s) {
                $bySite[$s['site']] = $s;
            }
            foreach (array_keys($measured) as $site) {
                $bySite[$site] = $bySite[$site] ?? ['site' => $site, 'requests' => 0, 'not_found' => 0, 'dynamic' => 0, 'post' => 0, 'xmlrpc' => 0,
                    'login' => 0, 'ajax' => 0, 'wp_cron' => 0, 'search' => 0, 'urls' => [], 'agents' => []];
            }
            $totalDynamic = array_sum(array_column($bySite, 'dynamic'));
            if ($totalDynamic === 0 && $measured === []) {
                $add('warn', 'PHP-FPM bận nhưng log không có request động', $webCpu, [
                    'PHP-FPM dùng ' . $webCpu . '% CPU trong khi log ' . $window . ' phút gần nhất không có request PHP nào.',
                    'Thường do request chạy rất lâu (vòng lặp, gọi API ngoài, chờ MySQL) hoặc log website đang tắt.',
                ], [
                    ['Xem slow log: /www/server/php/<phiên bản>/var/log/slow.log', CpuDoctorActions::inspectButton('Xem slow log', 'slowlog')],
                    ['Khởi động lại PHP-FPM (nút bên dưới) nếu worker bị treo', CpuDoctorActions::linkButton('Tới nút khởi động lại', '#php_version')],
                ]);
            }
            $rows = [];
            foreach ($bySite as $site => $s) {
                $ratio = $totalDynamic > 0 ? $s['dynamic'] / $totalDynamic : 0.0;
                $share = ($measured[$site]['cpu'] ?? 0) + ($totalDynamic > 0 ? $remaining * $ratio : 0);
                if ($share > 0) {
                    $rows[] = [$s, $ratio, $share, $measured[$site] ?? ['cpu' => 0, 'workers' => 0]];
                }
            }
            usort($rows, static fn ($a, $b) => $b[2] <=> $a[2]);
            $shown = 0;
            $other = 0.0;
            $otherSites = 0;
            $otherNames = [];
            foreach ($rows as [$s, $ratio, $share, $m]) {
                if ($shown >= 8 || ($shown > 0 && $share < 2.0)) {
                    $other += $share;
                    $otherSites++;
                    if (count($otherNames) < 6) {
                        $otherNames[] = $s['site'] . ' ' . round($share, 1) . '%';
                    }
                    continue;
                }
                $shown++;
                $add(...self::explainSite($s, $ratio, $share, $m, $window, $suggested, $rules, $cronSites));
            }
            if ($other >= 3) {
                $add($other >= 30 ? 'warn' : 'info', 'PHP của ' . $otherSites . ' website khác (mỗi site dưới 2%)', $other, [
                    'Tải dàn đều trên nhiều website, không site nào nổi bật: ' . implode(', ', $otherNames) . ($otherSites > count($otherNames) ? ', …' : '') . '.',
                    number_format($totalDynamic) . ' request PHP trong ' . $window . ' phút trên toàn VPS (' . number_format((int) round($totalDynamic / $window)) . '/phút).',
                ], $other >= 20 ? [
                    'Xem mục bot / User-Agent lặp lại trên nhiều website (nếu có) — thường là nguồn chung của tải dàn đều',
                    'Bật cache trang cho tất cả website; nếu là lưu lượng thật thì chuyển bớt website sang VPS khác hoặc nâng CPU',
                ] : [], true);
            }

            // Bot / User-Agent lặp lại trên nhiều website: nguồn tải chung.
            $agg = [];
            foreach ($bySite as $s) {
                foreach ($s['agents'] as $agent) {
                    $key = ($agent['bot'] ? 'bot:' : 'ua:') . $agent['name'];
                    $agg[$key]['agent'] = $agent;
                    $agg[$key]['count'] = ($agg[$key]['count'] ?? 0) + $agent['count'];
                    $agg[$key]['sites'][$s['site']] = $agent['count'];
                }
            }
            uasort($agg, static fn ($a, $b) => $b['count'] <=> $a['count']);
            foreach ($agg as $x) {
                $part = $totalDynamic > 0 ? $x['count'] / $totalDynamic : 0;
                if ($part < 0.1 || $x['count'] < 100 || count($x['sites']) < 2) {
                    continue;
                }
                arsort($x['sites']);
                $siteList = [];
                foreach (array_slice($x['sites'], 0, 6, true) as $site => $n) {
                    $siteList[] = $site . ' ' . $n;
                }
                $name = $x['agent']['name'];
                $searchEngine = in_array($name, ['Googlebot', 'Bingbot'], true);
                $botKey = $x['agent']['bot'] ? CpuDoctorActions::botKey($name) : null;
                $blockEverywhere = $botKey === null ? CpuDoctorActions::linkButton('Mở công cụ 4.13', 'site_attack_blocker.php') : CpuDoctorActions::ruleButton(
                    'Chặn trên ' . count($x['sites']) . ' website (nginx)', 'Chặn ' . $name . ' trên ' . count($x['sites']) . " website bằng nginx (lỗi 403)?\n" . implode(', ', array_slice(array_keys($x['sites']), 0, 15)),
                    array_keys($x['sites']), [$botKey], $rules);
                $heavyBot = $x['agent']['bot'] && preg_match(self::UNWANTED_BOTS, $name);
                $evidence = [
                    number_format($x['count']) . ' request PHP (' . round($part * 100) . '% toàn VPS) trên ' . count($x['sites']) . ' website: '
                        . implode(', ', $siteList) . (count($x['sites']) > 6 ? ', …' : '') . '.',
                ];
                if (!$x['agent']['bot']) {
                    $evidence[] = 'User-Agent: ' . self::shorten($name, 150);
                    $evidence[] = 'Cùng một chuỗi trình duyệt lặp lại nhiều như vậy trên nhiều site thường là botnet giả trình duyệt (đi qua Cloudflare nên IP là IP Cloudflare).';
                }
                $causes[] = [
                    'level' => $searchEngine ? 'info' : ($heavyBot || !$x['agent']['bot'] ? 'danger' : 'warn'),
                    'title' => ($x['agent']['bot'] ? (strpos($name, 'Bot ') === 0 ? $name : 'Bot ' . $name) : 'Một User-Agent trình duyệt') . ' trên ' . count($x['sites']) . ' website',
                    'share' => round($webCpu * $part, 1), 'estimated' => true, 'overlap' => true,
                    'evidence' => $evidence,
                ] + CpuDoctorActions::splitActions($searchEngine
                        ? ['Bot tìm kiếm thật: giảm tốc độ crawl trong Google Search Console / Bing Webmaster, bật cache trang']
                        : ($name === 'Bot khác' ? [
                            ['Xem tên bot cụ thể: awk -F\'"\' \'{print $6}\' /www/wwwlogs/' . array_key_first($x['sites']) . '.log | grep -iE "bot|crawl|spider" | sort | uniq -c | sort -rn | head',
                                CpuDoctorActions::inspectButton('Xem tên bot', 'bots', (string) array_key_first($x['sites']))],
                            'Chặn bot không cần thiết bằng Cloudflare WAF theo tên bot',
                        ] : [$x['agent']['bot'] && !preg_match('/[()]/', $name) && strpos($name, ' ') === false
                            ? 'Chặn bot ' . $name . ' bằng Cloudflare WAF (luật: User Agent chứa "' . $name . '" → Block), áp dụng cho mọi zone'
                            : 'Chặn hoặc Managed Challenge User-Agent này bằng Cloudflare WAF (áp dụng được cho mọi zone), hoặc dùng công cụ 4.13 cho từng site',
                            ['Nếu website không sau Cloudflare: chặn trong nginx theo $http_user_agent', $blockEverywhere]]));
            }
        }

        // 4. MySQL.
        $dbCpu = $sumOf(self::DATABASES);
        if ($dbCpu >= 3) {
            $byDb = [];
            foreach ($d['queries'] as $q) {
                $db = $q['db'] !== '' ? $q['db'] : '(không chọn database)';
                $byDb[$db]['time'] = ($byDb[$db]['time'] ?? 0) + $q['time'];
                $byDb[$db]['count'] = ($byDb[$db]['count'] ?? 0) + 1;
                $byDb[$db]['top'] = $byDb[$db]['top'] ?? $q;
            }
            uasort($byDb, static fn ($a, $b) => $b['time'] <=> $a['time']);
            $evidence = [];
            foreach (array_slice($byDb, 0, 3, true) as $db => $info) {
                $evidence[] = 'Database ' . $db . ': ' . $info['count'] . ' truy vấn đang chạy, lâu nhất ' . $info['top']['time'] . ' giây — '
                    . self::shorten($info['top']['query'], 140);
            }
            if ($byDb === []) {
                $evidence[] = 'Không thấy truy vấn chạy lâu: MySQL bận vì rất nhiều truy vấn ngắn, thường đi theo lượng request PHP của các website ở trên.';
            }
            if ($d['mysql'] !== null) {
                $evidence[] = $d['mysql']['active'] . ' truy vấn đang chạy / ' . $d['mysql']['threads'] . ' kết nối.';
            }
            // Chỉ đề nghị dừng SELECT: dừng truy vấn ghi sẽ phải hoàn tác, để người dùng tự chọn ở bảng bên dưới.
            $slowSelects = array_values(array_filter($d['queries'], static fn ($q) => $q['time'] >= 10 && ($q['hash'] ?? '') !== '' && preg_match('/^\s*(\/\*.*?\*\/\s*)?\(?\s*SELECT\b/i', $q['query'])
                // mysqldump đọc cả bảng: dừng sẽ hỏng bản backup.
                && !preg_match('/SQL_NO_CACHE/i', $q['query'])));
            $killSlow = $slowSelects === [] ? null : CpuDoctorActions::postButton('Dừng ' . count($slowSelects) . ' SELECT chạy ≥ 10 giây',
                "Dừng các truy vấn này? Trang web đang chờ sẽ báo lỗi.\n" . implode("\n", array_map(static fn ($q) => $q['time'] . 's ' . $q['db'] . ': ' . self::shorten($q['query'], 80), array_slice($slowSelects, 0, 8))),
                'kill_query', ['queries' => array_map(static fn ($q) => $q['id'] . ':' . $q['hash'], $slowSelects)]);
            $add($dbCpu >= 30 ? 'danger' : 'warn', 'MySQL' . ($byDb !== [] ? ' — chủ yếu database ' . array_key_first($byDb) : ''), $dbCpu, $evidence, [
                $byDb !== [] ? ['Truy vấn treo lâu có thể dừng bằng: KILL <id> (xem bảng truy vấn MySQL bên dưới)', $killSlow] : '',
                'Bật Redis Object Cache cho WordPress để giảm truy vấn lặp lại',
                'Dọn bảng wp_options (autoload), wp_postmeta, wp_actionscheduler_*; tìm plugin truy vấn nặng bằng Query Monitor',
            ]);
        }

        // 5. Web server.
        $serverCpu = $sumOf(self::WEB_SERVERS);
        if ($serverCpu >= 5) {
            $total = array_sum(array_column($d['sites'], 'requests'));
            $add('warn', 'Web server (' . implode(', ', array_keys(array_filter(array_intersect_key($cpu, array_flip(self::WEB_SERVERS))))) . ')', $serverCpu, [
                number_format($total) . ' request trong ' . $window . ' phút (' . number_format((int) round($total / $window)) . '/phút).',
                'Web server tự nó tốn CPU khi có quá nhiều kết nối / bắt tay SSL hoặc tải file tĩnh lớn.',
            ], [
                ['Bật cache Cloudflare cho file tĩnh, chặn IP flood ở bảng bên dưới', CpuDoctorActions::blockIpButton(array_column($suggested, 'ip'))],
                ['Kiểm tra worker_connections / keepalive của nginx', CpuDoctorActions::inspectButton('Xem kết nối mạng', 'network')],
            ]);
        }

        // 6. Backup / nén.
        $backupCpu = $sumOf(self::BACKUP_PROCESSES);
        if ($backupCpu >= 3) {
            $commands = [];
            foreach ($d['processes'] as $p) {
                if (in_array($p['name'], self::BACKUP_PROCESSES, true)) {
                    $commands[] = self::describeProcess($p, $pinfo[$p['pid']] ?? null, $nproc);
                }
            }
            $add('warn', 'Backup / nén file đang chạy', $backupCpu, array_slice($commands, 0, 3), [
                ['Thường là tác vụ backup của aaPanel (Cron → Backup Site/Database). Dời sang giờ thấp điểm, giảm số bản giữ lại', $inspectCron],
                ['Chạy backup với nice -n 19 ionice -c3 để ưu tiên website', CpuDoctorActions::processButton('Giảm ưu tiên ngay', 'renice',
                    array_filter($d['processes'], static fn ($p) => in_array($p['name'], self::BACKUP_PROCESSES, true)), $pinfo)],
            ]);
        }

        // 7. Quét virus / Fail2ban / thống kê.
        $scanCpu = $sumOf(self::SCANNERS);
        if ($scanCpu >= 3) {
            $names = array_keys(array_filter(array_intersect_key($cpu, array_flip(self::SCANNERS))));
            $add('info', 'Công cụ bảo mật / thống kê (' . implode(', ', $names) . ')', $scanCpu, [
                in_array('fail2ban-server', $names, true) ? 'Fail2ban tốn CPU khi đọc file log quá lớn hoặc có quá nhiều jail.' : '',
                in_array('clamd', $names, true) || in_array('clamscan', $names, true) ? 'Đang quét virus.' : '',
            ], [
                'Fail2ban: giới hạn logpath vào log cần thiết, xoay vòng log website',
                ['Quét virus: đặt lịch vào giờ thấp điểm', CpuDoctorActions::processButton('Giảm ưu tiên ngay', 'renice',
                    array_filter($d['processes'], static fn ($p) => in_array($p['name'], ['clamd', 'clamscan', 'freshclam', 'site_total'], true)), $pinfo), $inspectCron],
            ]);
        }

        // 8. Nhân hệ điều hành và phần cứng.
        $kswapd = $sumOf(array_values(array_filter(array_keys($cpu), static fn ($n) => strpos($n, 'kswapd') === 0)));
        $mem = $d['mem'];
        if ($kswapd >= 2 || ($d['swap']['total'] > 0 && $d['swap']['used'] > $d['swap']['total'] * 0.5 && $mem['available'] < $mem['total'] * 0.1)) {
            $add('warn', 'Thiếu RAM: hệ thống phải hoán đổi bộ nhớ (swap)', max($kswapd, 1.0), [
                'RAM còn ' . number_format($mem['available']) . ' / ' . number_format($mem['total']) . ' MB, swap dùng ' . number_format($d['swap']['used']) . ' MB.',
            ], [
                ['Giảm pm.max_children của PHP-FPM, innodb_buffer_pool_size của MySQL cho vừa RAM', CpuDoctorActions::inspectButton('Xem RAM và cấu hình hiện tại', 'memory')],
                'Nâng RAM VPS nếu số website nhiều',
            ]);
        }
        $softirq = $sumOf(array_values(array_filter(array_keys($cpu), static fn ($n) => strpos($n, 'ksoftirqd') === 0)));
        if ($softirq >= 5) {
            $add('danger', 'Xử lý gói tin mạng (ksoftirqd): lưu lượng mạng rất lớn', $softirq, [
                'CPU dùng cho ngắt mạng thay vì website: thường là DDoS dạng gói tin (SYN/UDP flood).',
            ], [['Kiểm tra: ss -s; netstat -ntu | awk \'{print $5}\' | cut -d: -f1 | sort | uniq -c | sort -rn | head', CpuDoctorActions::inspectButton('Xem kết nối mạng', 'network')], 'Đưa website sau Cloudflare, chặn truy cập trực tiếp IP VPS']);
        }
        if ((float) $d['cpu']['st'] >= 10) {
            $add('warn', 'CPU bị nhà cung cấp lấy (steal)', (float) $d['cpu']['st'], ['VPS dùng chung máy chủ vật lý đang quá tải.'], ['Báo nhà cung cấp VPS hoặc chuyển gói CPU riêng']);
        }
        if ((float) $d['cpu']['wa'] >= 20) {
            $add('warn', 'Chờ ổ đĩa (iowait)', (float) $d['cpu']['wa'], ['Ổ đĩa chậm hoặc đang ghi/đọc lớn (backup, log, MySQL).'], [['Kiểm tra: iotop -oPa; dời backup sang giờ thấp điểm', CpuDoctorActions::inspectButton('Xem đọc/ghi ổ đĩa', 'io')]]);
        }

        // 9. Tiến trình quen thuộc khác.
        foreach ($groups as $g) {
            if ($g['cpu'] >= 5 && $g['known'] && !in_array($g['name'], $handled, true) && !preg_match('/^(kswapd|ksoftirqd)/', $g['name'])) {
                $p = current(array_filter($d['processes'], static fn ($p) => $p['name'] === $g['name']));
                $add('info', 'Tiến trình ' . $g['name'], $g['cpu'], [$p ? self::describeProcess($p, $pinfo[$p['pid']] ?? null, $nproc) : ''], []);
            }
        }

        usort($causes, static fn ($a, $b) => $b['share'] <=> $a['share']);

        // 10. Phần CPU chưa gán được cho tiến trình nào.
        $accounted = array_sum(array_column(array_filter($causes, static fn ($c) => !$c['overlap']), 'share'));
        $rest = round($busy - $accounted, 1);
        if ($busy >= 40 && $rest >= 15) {
            $causes[] = ['level' => 'info', 'title' => 'Phần CPU chưa xác định được', 'share' => $rest, 'estimated' => true, 'overlap' => false, 'evidence' => [
                'Top không bắt được tiến trình nào giữ phần CPU này: thường là rất nhiều tiến trình ngắn khởi động liên tục (PHP CLI từ cron, curl, script), hoặc CPU dao động mạnh.',
            ]] + CpuDoctorActions::splitActions([['Kiểm tra aaPanel → Cron và crontab -l -u www / root', $inspectCron], 'Quét lại vài lần để so sánh']);
        }

        return $causes;
    }

    /** Một nguyên nhân cho website: PHP xử lý request động. Trả về tham số cho $add. */
    private static function explainSite(array $s, float $ratio, float $share, array $measured, int $window, array $suggested, array $rules = [], array $cronSites = []): array
    {
        $dynamic = (int) $s['dynamic'];
        $evidence = [];
        if ($measured['workers'] > 0) {
            $evidence[] = $measured['workers'] . ' worker PHP-FPM đang chạy code của site này, dùng ' . round($measured['cpu'], 1) . '% CPU (đo trực tiếp).';
        }
        $evidence[] = $dynamic > 0
            ? number_format($dynamic) . ' request PHP trong ' . $window . ' phút (' . self::perMinute($dynamic, $window) . '/phút), '
                . round($ratio * 100) . '% request PHP của VPS.'
            : 'Log ' . $window . ' phút gần nhất không có request PHP: request chạy rất lâu, gọi nội bộ (cron, loopback) hoặc log website tắt.';
        $actions = [];
        $danger = false;
        if ($s['urls'] !== []) {
            $evidence[] = 'URL gọi nhiều: ' . implode(', ', array_map(static fn ($u) => self::shorten($u['path'], 70) . ' (' . $u['count'] . ')', $s['urls']));
        }
        $bots = [];
        $badNames = [];
        foreach ($s['agents'] as $agent) {
            $part = $agent['count'] / max(1, $dynamic);
            if ($agent['bot']) {
                if ($part >= 0.1) {
                    $bots[] = $agent['name'] . ' ' . round($part * 100) . '%';
                    $badNames[] = $agent['name'];
                }
            } elseif ($part >= 0.4 && $agent['count'] >= 100) {
                $danger = true;
                $evidence[] = 'Một User-Agent trình duyệt chiếm ' . round($part * 100) . '% request PHP (' . $agent['count']
                    . ') — dấu hiệu botnet giả trình duyệt: ' . self::shorten($agent['name'], 110);
                $actions[] = ['Tạo luật Cloudflare WAF (Managed Challenge) cho User-Agent này, hoặc chặn bằng công cụ 4.13 Chặn tấn công Website',
                    CpuDoctorActions::linkButton('Mở công cụ 4.13', 'site_attack_blocker.php')];
            }
        }
        if ($bots !== []) {
            $evidence[] = 'Bot: ' . implode(', ', $bots) . ' request PHP.';
            $unwanted = array_values(array_filter($badNames, static fn ($n) => preg_match(self::UNWANTED_BOTS, $n)));
            if ($unwanted !== []) {
                $danger = true;
                $simple = array_values(array_filter($unwanted, static fn ($n) => preg_match('/^[A-Za-z0-9]+$/', $n)));
                $actions[] = ['Chặn bot không cần thiết theo User-Agent bằng Cloudflare WAF'
                    . ($simple !== [] ? ' hoặc nginx: if ($http_user_agent ~* "' . implode('|', $simple) . '") { return 403; }' : ''),
                    CpuDoctorActions::ruleButton('Chặn bot trên website này', 'Chặn ' . implode(', ', $unwanted) . ' trên ' . $s['site'] . ' bằng nginx (lỗi 403)?', [$s['site']],
                        array_values(array_filter(array_map([CpuDoctorActions::class, 'botKey'], $unwanted))), $rules)];
            }
        }
        $counters = [
            'xmlrpc' => ['xmlrpc.php', 'Chặn xmlrpc.php nếu không dùng Jetpack/app (nginx: location = /xmlrpc.php { deny all; })'],
            'login' => ['wp-login.php', 'Bảo vệ wp-login.php: đổi đường dẫn đăng nhập, Cloudflare challenge, chặn IP dò mật khẩu'],
            'ajax' => ['admin-ajax.php', 'Giảm WordPress Heartbeat (plugin Heartbeat Control) và tìm plugin gọi admin-ajax liên tục'],
            'wp_cron' => ['wp-cron.php', 'Đặt DISABLE_WP_CRON = true và chạy wp-cron bằng cron hệ thống'],
            'search' => ['trang tìm kiếm ?s=', 'Bot gọi trang tìm kiếm (không cache được): chặn/challenge request có ?s= từ bot, hoặc tắt tìm kiếm'],
        ];
        $attackers = array_values(array_filter($suggested, static fn ($e) => isset($e['sites'][$s['site']])));
        $counterButtons = [
            'xmlrpc' => CpuDoctorActions::ruleButton('Chặn xmlrpc.php', 'Chặn xmlrpc.php trên ' . $s['site'] . '? Jetpack, ứng dụng WordPress trên điện thoại và công cụ đăng bài qua XML-RPC sẽ không dùng được.', [$s['site']], ['xmlrpc'], $rules),
            'login' => CpuDoctorActions::blockIpButton(array_column(array_filter($attackers, static fn ($e) => $e['brute'] > 0), 'ip')),
            'wp_cron' => CpuDoctorActions::wpCronButton((string) $s['site'], $cronSites),
            'search' => CpuDoctorActions::ruleButton('Chặn bot gọi ?s=', 'Chặn bot gọi trang tìm kiếm ?s= trên ' . $s['site'] . '? Người dùng, Googlebot và Bingbot không bị ảnh hưởng.', [$s['site']], ['botsearch'], $rules),
        ];
        $hits = [];
        foreach ($counters as $key => [$label, $action]) {
            $n = (int) ($s[$key] ?? 0);
            if ($n >= 30 && $n >= $dynamic * 0.1) {
                $hits[] = $label . ' ' . $n;
                $actions[] = [$action, $counterButtons[$key] ?? null];
                $danger = $danger || in_array($key, ['xmlrpc', 'login', 'search'], true);
            }
        }
        if ($hits !== []) {
            $evidence[] = 'Điểm nóng: ' . implode(', ', $hits) . '.';
        }
        if ($attackers !== []) {
            $danger = true;
            $evidence[] = count($attackers) . ' IP nghi tấn công gửi ' . number_format(array_sum(array_map(static fn ($e) => $e['sites'][$s['site']], $attackers)))
                . ' request vào site này.';
            $actions[] = ['Chặn các IP nghi vấn ở bảng bên dưới', CpuDoctorActions::blockIpButton(array_column($attackers, 'ip'))];
        }
        if ($measured['workers'] > 0 && $dynamic < 2 * $window && $share >= 3) {
            $evidence[] = 'Tốn CPU nhưng rất ít request: mỗi request rất nặng, hoặc tải đến từ đường không ghi log (wp-cron gọi nội bộ, trang quản trị, plugin chạy nền).';
            $actions[] = ['Xem slow log PHP (/www/server/php/<phiên bản>/var/log/slow.log) để biết file nào chạy lâu',
                CpuDoctorActions::inspectButton('Xem slow log', 'slowlog', SiteAttackBlocker::isValidSiteName((string) $s['site']) ? (string) $s['site'] : '')];
        }
        if ($actions === [] && $dynamic === 0) {
            $actions[] = ['Xem slow log PHP (/www/server/php/<phiên bản>/var/log/slow.log) để biết file nào chạy lâu',
                CpuDoctorActions::inspectButton('Xem slow log', 'slowlog', SiteAttackBlocker::isValidSiteName((string) $s['site']) ? (string) $s['site'] : '')];
        } elseif ($actions === []) {
            $actions[] = 'Lưu lượng có vẻ là người dùng thật: bật cache trang (LiteSpeed Cache / WP Rocket / FastCGI cache) và cache Cloudflare';
        }

        return [$danger && $share >= 10 ? 'danger' : 'warn', 'Website ' . $s['site'] . ' (PHP)', $share, $evidence, $actions, true];
    }

    private static function describeProcess(array $p, ?array $info, int $nproc): string
    {
        $parts = ['PID ' . $p['pid'], round($p['cpu'] / $nproc, 1) . '% CPU'];
        if ($info !== null) {
            if ($info['etime'] > 0) {
                $parts[] = 'chạy ' . self::formatDuration($info['etime']);
            }
            if ($info['parent'] !== '') {
                $parts[] = 'cha ' . $info['parent'];
            }
            if ($info['cwd'] !== '') {
                $parts[] = 'thư mục ' . $info['cwd'];
            }
            if ($info['exe'] !== '') {
                $parts[] = 'file ' . $info['exe'];
            }
        }

        return implode(' · ', $parts) . ' — ' . self::shorten((string) $p['command'], 140);
    }

    private static function perMinute(int $count, int $window): string
    {
        $rate = $count / max(1, $window);

        return $rate < 10 ? (string) round($rate, 1) : number_format((int) round($rate));
    }

    public static function siteFromPath(string $text): string
    {
        return preg_match('#/www/wwwroot/([A-Za-z0-9._-]+)#', $text, $m) ? $m[1] : '';
    }

    public static function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' giây';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . ' phút';
        }
        if ($seconds < 86400) {
            return intdiv($seconds, 3600) . ' giờ ' . intdiv($seconds % 3600, 60) . ' phút';
        }

        return intdiv($seconds, 86400) . ' ngày ' . intdiv($seconds % 86400, 3600) . ' giờ';
    }

    private static function shorten(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }

    public static function isKnownProcess(string $name): bool
    {
        if (in_array($name, self::KNOWN_PROCESSES, true)) {
            return true;
        }
        // Luồng kernel (kworker/0:1, ksoftirqd/3, migration/2, irq/...) và tiến trình panel.
        return (bool) preg_match('#^(kworker|ksoftirqd|migration|rcu_|kswapd|jbd2|irq/|cpuhp|watchdog|php-fpm|lsphp|BT-|mysqld|mariadbd)#', $name);
    }
}
