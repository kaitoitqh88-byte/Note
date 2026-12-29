<?php

declare(strict_types=1);

require_once __DIR__ . '/CpuDoctor.php';

/**
 * Theo dõi CPU các VPS theo chu kỳ (mặc định 5 phút/lần, chạy bằng cpu_monitor_run.php).
 *
 * Mỗi lần: lấy mẫu nhanh (~4 giây, chỉ đọc) CPU bận, load, RAM, tiến trình và website ngốn CPU nhất,
 * lưu lịch sử theo IP, rồi đánh giá VPS nào CPU cao kéo dài hoặc cao thường xuyên
 * để cảnh báo (Telegram nếu đã cấu hình) kèm nguyên nhân từ CpuDoctor.
 */
final class CpuMonitor
{
    public const INTERVAL_MINUTES = 5;

    public const DEFAULT_CONFIG = [
        'enabled' => true,
        'vps' => [],            // danh sách IP theo dõi; rỗng = mọi VPS trong vps.json
        'high' => 85,           // % CPU bận (toàn máy) coi là cao
        'window' => 12,         // xét N mẫu gần nhất (12 × 5 phút = 1 giờ)
        'min_high' => 6,        // ≥ số mẫu cao trong cửa sổ = "cao thường xuyên"
        'sustained' => 3,       // ≥ số mẫu cao liên tiếp = "cao kéo dài"
        'cooldown' => 60,       // phút giữa 2 lần nhắc lại cảnh báo cho cùng VPS
        'telegram' => true,
        'diagnose_on_alert' => true,
        'alert_offline' => false,
        'keep_hours' => 48,
        'concurrency' => 8,
    ];

    public const STATUS = [
        'sustained' => ['CPU cao kéo dài', 'err'],
        'frequent' => ['CPU cao thường xuyên', 'err'],
        'high' => ['CPU đang cao', 'warn'],
        'offline' => ['Không kết nối được', 'warn'],
        'error' => ['Lỗi lần này', 'warn'],
        'normal' => ['Bình thường', 'on'],
        'nodata' => ['Chưa có dữ liệu', ''],
    ];

    private const ALERTING = ['sustained', 'frequent'];

    private const PROBE_SCRIPT = <<<'BASH'
set -u
export LC_ALL=C
printf 'SYS\tload\t%s\n' "$(cut -d' ' -f1-3 /proc/loadavg)"
printf 'SYS\tnproc\t%s\n' "$(nproc)"
printf 'SYS\tmem\t%s\n' "$(awk '/^MemTotal:/{t=$2} /^MemAvailable:/{a=$2} END{printf "%d %d", t/1024, a/1024}' /proc/meminfo)"
# CPU toàn máy đo bằng /proc/stat trước và sau mẫu top 3 giây.
S1=$(head -n1 /proc/stat)
TOPOUT=$(top -bn2 -d3 -w 512 2>/dev/null | awk '
  /^ *PID +USER/ { p++; next }
  p==2 && NF>=12 && $9+0 >= 1 { name=$12; sub(/:$/, "", name); gsub(/^\[|\]$/, "", name); printf "PROC\t%s\t%s\t%s\t%s\n", $1, $2, $9, name }' | head -n 15)
S2=$(head -n1 /proc/stat)
printf '%s\n%s\n' "$S1" "$S2" | awk '{ t=0; for (k=2;k<=9;k++) t+=$k; if (NR==1) { T=t; I=$5; W=$6; ST=$9 } else { d=t-T; if (d<=0) d=1; printf "SYS\tcpu\t%.1f %.1f %.1f\n", 100*(d-($5-I))/d, 100*($6-W)/d, 100*($9-ST)/d } }'
# Tiến trình >= 10% một nhân: kèm thư mục làm việc (worker PHP-FPM chạy trong thư mục website).
printf '%s\n' "$TOPOUT" | while IFS="$(printf '\t')" read -r tag pid user cpu name; do
  [ "$tag" = PROC ] || continue
  cwd=''
  case "$cpu" in [0-9][0-9]*) cwd=$(readlink "/proc/$pid/cwd" 2>/dev/null || true);; esac
  printf 'PROC\t%s\t%s\t%s\t%s\n' "$user" "$cpu" "$name" "$cwd"
done
printf 'SYS\tdone\t1\n'
BASH;

    public static function buildProbeScript(): string
    {
        return str_replace(["\r\n", "\r"], "\n", self::PROBE_SCRIPT);
    }

    /**
     * Mẫu: t, busy (% toàn máy, gồm iowait), iowait, steal, load (1 phút), nproc, mem_free (%),
     * top [[tên, %]] và sites [[website, %]]. Lỗi: ['t', 'error'].
     */
    public static function parseProbe(string $output, int $time): array
    {
        $sample = ['t' => $time, 'busy' => null, 'iowait' => 0.0, 'steal' => 0.0, 'load' => 0.0, 'nproc' => 1, 'mem_free' => null, 'top' => [], 'sites' => []];
        $complete = false;
        $procs = [];
        foreach (preg_split('/\r?\n/', $output) as $line) {
            $f = explode("\t", $line);
            if ($f[0] === 'SYS') {
                $n = preg_split('/\s+/', trim($f[2] ?? ''));
                switch ($f[1] ?? '') {
                    case 'load': $sample['load'] = (float) $n[0]; break;
                    case 'nproc': $sample['nproc'] = max(1, (int) $n[0]); break;
                    case 'mem':
                        [$total, $avail] = array_map('intval', array_pad($n, 2, '0'));
                        $sample['mem_free'] = $total > 0 ? round(100 * $avail / $total, 1) : null;
                        break;
                    case 'cpu':
                        [$busy, $wa, $st] = array_map('floatval', array_pad($n, 3, '0'));
                        $sample['busy'] = round(max(0.0, min(100.0, $busy)), 1);
                        $sample['iowait'] = round($wa, 1);
                        $sample['steal'] = round($st, 1);
                        break;
                    case 'done': $complete = true; break;
                }
            } elseif ($f[0] === 'PROC' && count($f) >= 4) {
                $procs[] = ['user' => $f[1], 'cpu' => (float) $f[2], 'name' => $f[3], 'cwd' => $f[4] ?? ''];
            }
        }
        if (!$complete || $sample['busy'] === null) {
            return ['t' => $time, 'error' => 'Lấy mẫu không đầy đủ (VPS quá tải hoặc thiếu lệnh top).'];
        }
        [$sample['top'], $sample['sites']] = self::groupProcesses($procs, $sample['nproc']);

        return $sample;
    }

    /**
     * Gộp tiến trình theo tên (php-fpm/lsphp gộp chung), quy về % toàn máy.
     * Trả về [top 3 nhóm >= 1%, top 3 website theo CPU của tiến trình chạy trong thư mục site].
     */
    public static function groupProcesses(array $procs, int $nproc): array
    {
        $groups = [];
        $sites = [];
        foreach ($procs as $p) {
            $name = (string) $p['name'];
            $cpu = (float) $p['cpu'] / max(1, $nproc);
            if (strpos($name, 'php-fpm') === 0 || $name === 'lsphp') {
                $name = 'php-fpm';
            }
            $site = CpuDoctor::siteFromPath((string) ($p['cwd'] ?? ''));
            if ($site !== '') {
                $sites[$site] = ($sites[$site] ?? 0) + $cpu;
            }
            $groups[$name] = ($groups[$name] ?? 0) + $cpu;
        }
        $pick = static function (array $list): array {
            arsort($list);
            $out = [];
            foreach ($list as $name => $cpu) {
                if ($cpu >= 1 && count($out) < 3) {
                    $out[] = [(string) $name, round($cpu, 1)];
                }
            }
            return $out;
        };

        return [$pick($groups), $pick($sites)];
    }

    /** Thêm mẫu, bỏ mẫu cũ hơn keep_hours, sắp xếp theo thời gian. */
    public static function appendSample(array $history, array $sample, int $now, int $keepHours): array
    {
        $history[] = $sample;
        $cutoff = $now - $keepHours * 3600;
        $history = array_values(array_filter($history, static fn ($s) => is_array($s) && (int) ($s['t'] ?? 0) >= $cutoff));
        usort($history, static fn ($a, $b) => $a['t'] <=> $b['t']);

        return $history;
    }

    public static function normalizeConfig(array $input): array
    {
        $c = array_merge(self::DEFAULT_CONFIG, array_intersect_key($input, self::DEFAULT_CONFIG));
        foreach (['enabled', 'telegram', 'diagnose_on_alert', 'alert_offline'] as $k) {
            $c[$k] = (bool) $c[$k];
        }
        $c['high'] = max(30, min(100, (int) $c['high']));
        $c['window'] = max(3, min(288, (int) $c['window']));
        $c['min_high'] = max(1, min($c['window'], (int) $c['min_high']));
        $c['sustained'] = max(1, min(48, (int) $c['sustained']));
        $c['cooldown'] = max(5, min(1440, (int) $c['cooldown']));
        $c['keep_hours'] = max(6, min(168, (int) $c['keep_hours']));
        $c['concurrency'] = max(1, min(32, (int) $c['concurrency']));
        $c['vps'] = array_values(array_unique(array_filter(array_map('trim', array_map('strval', (array) $c['vps'])),
            static fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false)));

        return $c;
    }

    /**
     * Đánh giá lịch sử một VPS.
     * status: sustained (≥ sustained mẫu cao liên tiếp), frequent (≥ min_high mẫu cao trong window mẫu gần nhất),
     * high (mẫu mới nhất cao), offline (2 lần liền không lấy được mẫu), error (lần này lỗi), normal, nodata (không có mẫu trong 30 phút).
     */
    public static function evaluate(array $history, array $config, int $now): array
    {
        $c = self::normalizeConfig($config);
        $high = (float) $c['high'];
        $slot = self::INTERVAL_MINUTES * 60;
        $last = $history === [] ? null : $history[count($history) - 1];
        $ok = array_values(array_filter($history, static fn ($s) => !isset($s['error']) && isset($s['busy'])));

        // Mẫu trong cửa sổ: tối đa window mẫu, không cũ hơn (window + 1) × 5 phút.
        $recent = array_values(array_filter($ok, static fn ($s) => $s['t'] >= $now - ($c['window'] + 1) * $slot));
        $recent = array_slice($recent, -$c['window']);
        $highWindow = count(array_filter($recent, static fn ($s) => $s['busy'] >= $high));

        $consecutive = 0;
        for ($i = count($history) - 1; $i >= 0; $i--) {
            $s = $history[$i];
            if (isset($s['error']) || ($s['busy'] ?? 0) < $high || $s['t'] < $now - ($c['window'] + 1) * $slot) {
                break;
            }
            $consecutive++;
        }
        $errors = 0;
        for ($i = count($history) - 1; $i >= 0 && isset($history[$i]['error']); $i--) {
            $errors++;
        }

        $day = array_values(array_filter($ok, static fn ($s) => $s['t'] >= $now - 86400));
        $highDay = array_values(array_filter($day, static fn ($s) => $s['busy'] >= $high));
        $busyDay = array_map(static fn ($s) => (float) $s['busy'], $day);

        // Tiến trình / website hay đứng đầu lúc CPU cao (24 giờ).
        $count = static function (array $samples, string $key): array {
            $list = [];
            foreach ($samples as $s) {
                foreach (array_slice($s[$key] ?? [], 0, 2) as [$name, $cpu]) {
                    $list[$name]['count'] = ($list[$name]['count'] ?? 0) + 1;
                    $list[$name]['sum'] = ($list[$name]['sum'] ?? 0) + $cpu;
                }
            }
            uasort($list, static fn ($a, $b) => [$b['count'], $b['sum']] <=> [$a['count'], $a['sum']]);
            $out = [];
            foreach (array_slice($list, 0, 3, true) as $name => $x) {
                $out[] = ['name' => (string) $name, 'count' => $x['count'], 'avg' => round($x['sum'] / $x['count'], 1)];
            }
            return $out;
        };

        $lastOk = $ok === [] ? null : $ok[count($ok) - 1];
        if ($last === null || $last['t'] < $now - 6 * $slot) {
            // Không có mẫu hoặc mẫu cuối cũ hơn 30 phút: bộ lập lịch không chạy hoặc VPS đã bỏ theo dõi.
            $status = 'nodata';
        } elseif ($errors >= 2) {
            $status = 'offline';
        } elseif ($errors === 1) {
            $status = 'error';
        } elseif ($consecutive >= $c['sustained']) {
            $status = 'sustained';
        } elseif ($highWindow >= $c['min_high']) {
            $status = 'frequent';
        } elseif ($lastOk !== null && $lastOk === $last && $last['busy'] >= $high) {
            $status = 'high';
        } else {
            $status = 'normal';
        }

        return [
            'status' => $status,
            'label' => self::STATUS[$status][0],
            'class' => self::STATUS[$status][1],
            'alerting' => in_array($status, self::ALERTING, true),
            'busy' => $lastOk['busy'] ?? null,
            'load' => $lastOk['load'] ?? null,
            'nproc' => $lastOk['nproc'] ?? null,
            'mem_free' => $lastOk['mem_free'] ?? null,
            'steal' => $lastOk['steal'] ?? null,
            'last_t' => $last['t'] ?? null,
            'error' => isset($last['error']) ? (string) $last['error'] : '',
            'consecutive' => $consecutive,
            'high_window' => $highWindow,
            'window_size' => count($recent),
            'samples_day' => count($day),
            'high_day' => count($highDay),
            'avg_day' => $busyDay === [] ? null : round(array_sum($busyDay) / count($busyDay), 1),
            'peak_day' => $busyDay === [] ? null : max($busyDay),
            'top_now' => $lastOk['top'] ?? [],
            'culprits' => $count($highDay, 'top'),
            'sites' => $count($highDay, 'sites'),
        ];
    }

    /**
     * Quyết định gửi cảnh báo. $state: trạng thái lần trước của VPS (status, alerting, last_alert).
     * Trả về [kind|null, newState]; kind = alert | repeat | recover | offline.
     */
    public static function decideAlert(array $state, array $evaluation, array $config, int $now): array
    {
        $c = self::normalizeConfig($config);
        $wasAlerting = !empty($state['alerting']);
        $lastAlert = (int) ($state['last_alert'] ?? 0);
        $status = $evaluation['status'];
        $kind = null;

        if ($evaluation['alerting']) {
            if (!$wasAlerting) {
                $kind = 'alert';
            } elseif ($now - $lastAlert >= $c['cooldown'] * 60) {
                $kind = 'repeat';
            }
        } elseif ($wasAlerting && $status === 'normal') {
            $kind = 'recover';
        } elseif ($status === 'offline' && $c['alert_offline'] && ($state['status'] ?? '') !== 'offline') {
            $kind = 'offline';
        }

        // Đang cảnh báo thì giữ đến khi về hẳn bình thường (mẫu cao lẻ tẻ hay mất kết nối không tính là hết).
        $alerting = $evaluation['alerting'] || ($wasAlerting && $status !== 'normal' && $status !== 'nodata');
        $new = [
            'status' => $status,
            'alerting' => $alerting,
            'since' => ($state['status'] ?? '') === $status ? (int) ($state['since'] ?? $now) : $now,
            'last_alert' => in_array($kind, ['alert', 'repeat', 'offline'], true) ? $now : $lastAlert,
            'causes' => $state['causes'] ?? [],
            'causes_t' => (int) ($state['causes_t'] ?? 0),
        ];

        return [$kind, $new];
    }

    /** Rút gọn kết quả CpuDoctor::analyze thành 3 nguyên nhân chính để lưu và gửi đi. */
    public static function summarizeCauses(array $analysis): array
    {
        $causes = [];
        foreach (array_slice($analysis['causes'] ?? [], 0, 3) as $c) {
            $causes[] = [
                'title' => (string) $c['title'],
                'share' => (float) $c['share'],
                'estimated' => (bool) $c['estimated'],
                'action' => (string) ($c['actions'][0] ?? ''),
            ];
        }

        return $causes;
    }

    public static function formatMessage(string $kind, string $name, string $ip, array $e, array $causes, array $config): string
    {
        $c = self::normalizeConfig($config);
        $head = [
            'alert' => '🔴 CPU cao',
            'repeat' => '🔴 Vẫn CPU cao',
            'recover' => '✅ CPU đã bình thường',
            'offline' => '⚠️ Không kết nối được',
        ][$kind] ?? $kind;
        $lines = [$head . ': ' . ($name !== '' && $name !== $ip ? $name . ' - ' : '') . $ip];
        if ($kind === 'offline') {
            $lines[] = 'Lỗi: ' . $e['error'];
            return implode("\n", $lines);
        }
        if ($e['busy'] !== null) {
            $lines[] = 'Hiện tại: ' . $e['busy'] . '% CPU, load ' . $e['load'] . ' / ' . $e['nproc'] . ' nhân'
                . ($e['mem_free'] !== null ? ', RAM trống ' . $e['mem_free'] . '%' : '');
        }
        if ($kind !== 'recover') {
            $lines[] = $e['label'] . ': ' . $e['high_window'] . '/' . $e['window_size'] . ' lần kiểm tra gần nhất ≥ ' . $c['high'] . '%'
                . ($e['consecutive'] > 1 ? ', ' . $e['consecutive'] . ' lần liên tiếp' : '');
        }
        if ($e['samples_day'] > 0) {
            $lines[] = '24 giờ: trung bình ' . $e['avg_day'] . '%, đỉnh ' . $e['peak_day'] . '%, cao ' . $e['high_day'] . '/' . $e['samples_day'] . ' lần';
        }
        if ($kind !== 'recover' && $e['culprits'] !== []) {
            $lines[] = 'Hay gặp lúc cao: ' . implode(', ', array_map(static fn ($x) => $x['name'] . ' (' . $x['count'] . ' lần, ~' . $x['avg'] . '%)', $e['culprits']));
        }
        if ($kind !== 'recover' && $e['sites'] !== []) {
            $lines[] = 'Website hay ăn CPU lúc cao: ' . implode(', ', array_map(static fn ($x) => $x['name'] . ' (' . $x['count'] . ' lần)', $e['sites']));
        }
        if ($kind !== 'recover' && $causes !== []) {
            $lines[] = 'Nguyên nhân (CPU Doctor):';
            foreach ($causes as $x) {
                $lines[] = '• ' . ($x['estimated'] ? '≈' : '') . $x['share'] . '% ' . $x['title'] . ($x['action'] !== '' ? ' → ' . $x['action'] : '');
            }
        }

        return implode("\n", $lines);
    }

    /** Biểu đồ nhỏ (SVG) CPU bận theo thời gian; vạch đứt đỏ là ngưỡng cao, vạch vàng là lần không lấy được mẫu. */
    public static function sparkline(array $history, int $now, float $high, int $hours = 24, int $width = 240, int $height = 36): string
    {
        $from = $now - $hours * 3600;
        $points = [];
        $gaps = [];
        foreach ($history as $s) {
            if ($s['t'] < $from) {
                continue;
            }
            $x = round(($s['t'] - $from) / ($hours * 3600) * $width, 1);
            if (isset($s['error']) || !isset($s['busy'])) {
                $gaps[] = $x;
                continue;
            }
            $points[] = [$x, round($height - $s['busy'] / 100 * ($height - 2) - 1, 1), $s['busy'] >= $high];
        }
        $svg = '<svg class="cm-spark" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="CPU ' . $hours . ' giờ">';
        $y = round($height - $high / 100 * ($height - 2) - 1, 1);
        $svg .= '<line x1="0" x2="' . $width . '" y1="' . $y . '" y2="' . $y . '" stroke="#e27d7d" stroke-dasharray="3 3" stroke-width="1"/>';
        foreach ($gaps as $x) {
            $svg .= '<line x1="' . $x . '" x2="' . $x . '" y1="0" y2="' . $height . '" stroke="#6b4b12" stroke-width="1"/>';
        }
        if ($points !== []) {
            $svg .= '<polyline fill="none" stroke="#69b57d" stroke-width="1.5" points="'
                . implode(' ', array_map(static fn ($p) => $p[0] . ',' . $p[1], $points)) . '"/>';
            foreach ($points as $p) {
                if ($p[2]) {
                    $svg .= '<circle cx="' . $p[0] . '" cy="' . $p[1] . '" r="1.8" fill="#e27d7d"/>';
                }
            }
        }

        return $svg . '</svg>';
    }

    // ---- Lưu trữ (thư mục data/cpu_monitor) ----

    public static function storageDir(): string
    {
        $custom = getenv('CPU_MONITOR_DATA_DIR');

        return is_string($custom) && $custom !== '' ? $custom : __DIR__ . '/data/cpu_monitor';
    }

    public static function ensureStorage(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Không tạo được thư mục ' . $dir);
        }
        if (!is_file($dir . '/.htaccess')) {
            file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }
    }

    public static function readJson(string $file, array $default = []): array
    {
        if (!is_file($file)) {
            return $default;
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : $default;
    }

    public static function writeJson(string $file, array $data): void
    {
        $tmp = $file . '.tmp' . getmypid();
        if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) === false) {
            throw new RuntimeException('Không ghi được ' . $file);
        }
        if (!@rename($tmp, $file)) {
            @unlink($file);
            rename($tmp, $file);
        }
    }

    /** Lần chạy đang diễn ra? (cpu_monitor_run.php giữ khoá run.lock suốt lần chạy.) */
    public static function isRunning(string $dir, string $lock = 'run.lock'): bool
    {
        $handle = @fopen($dir . '/' . $lock, 'c');
        if ($handle === false) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return !$free;
    }

    /**
     * Đường dẫn PHP dòng lệnh. Trong Apache, PHP_BINARY là httpd.exe nên suy ra từ extension_dir
     * (…/php8.x/ext → …/php8.x/php.exe). Ghi đè bằng biến CPU_MONITOR_PHP.
     */
    public static function phpCli(string $override = ''): string
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $candidates = [$override];
        if (preg_match($windows ? '/php\.exe$/i' : '#/php[0-9.]*$#', PHP_BINARY)) {
            $candidates[] = PHP_BINARY;
        }
        $ext = (string) ini_get('extension_dir');
        if ($ext !== '') {
            $candidates[] = dirname(rtrim($ext, '/\\')) . ($windows ? '\\php.exe' : '/bin/php');
        }
        $candidates[] = PHP_BINDIR . ($windows ? '\\php.exe' : '/php');
        $candidates[] = $windows ? '' : '/usr/bin/php';
        foreach ($candidates as $path) {
            if ($path !== '' && is_file($path)) {
                return $path;
            }
        }

        return '';
    }

    /** Chạy cpu_monitor_run.php ở nền (không chờ). Trả về '' nếu đã khởi chạy, ngược lại là lỗi. */
    public static function launchBackground(string $php, string $script): string
    {
        if ($php === '' || !is_file($php)) {
            return 'Không tìm thấy PHP dòng lệnh. Đặt CPU_MONITOR_PHP=<đường dẫn php.exe> trong .env.';
        }
        if (PHP_OS_FAMILY === 'Windows') {
            // Gọi thẳng php.exe (không qua cmd.exe, có máy khoá cmd), vào/ra nối NUL, không chờ tiến trình con.
            $null = ['file', 'NUL', 'r'];
            $proc = proc_open([$php, $script], [$null, ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes, dirname($script), null,
                ['bypass_shell' => true, 'create_process_group' => true]);
            return is_resource($proc) ? '' : 'Không khởi chạy được tiến trình nền.';
        } else {
            $handle = popen('nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' > /dev/null 2>&1 &', 'r');
        }
        if ($handle === false) {
            return 'Không khởi chạy được tiến trình nền.';
        }
        pclose($handle);

        return '';
    }

    public static function historyFile(string $dir, string $ip): string
    {
        return $dir . '/history_' . preg_replace('/[^0-9A-Fa-f.]/', '_', $ip) . '.json';
    }

    public static function loadConfig(string $dir): array
    {
        return self::normalizeConfig(self::readJson($dir . '/config.json'));
    }

    /** VPS được theo dõi: [index trong vps.json => profile], lọc theo config['vps'] nếu có. */
    public static function selectVps(array $vpsList, array $config): array
    {
        $selected = [];
        foreach ($vpsList as $index => $vps) {
            $ip = is_array($vps) ? trim((string) ($vps['ip'] ?? '')) : '';
            if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            if ($config['vps'] !== [] && !in_array($ip, $config['vps'], true)) {
                continue;
            }
            $selected[$index] = $vps;
        }

        return $selected;
    }

    public static function vpsName(array $vps): string
    {
        // Trường info thường chứa URL đăng nhập aaPanel: không hiển thị và không gửi Telegram.
        foreach (['name', 'info'] as $key) {
            $value = trim((string) ($vps[$key] ?? ''));
            if ($value !== '' && !preg_match('#^[a-z]+://|/#i', $value)) {
                return mb_substr($value, 0, 60);
            }
        }

        return '';
    }

    // ---- Telegram ----

    public static function telegramSettings(callable $env): array
    {
        $token = (string) ($env('CPU_MONITOR_TELEGRAM_TOKEN') ?: $env('TELEGRAM_BOT_TOKEN'));
        $chat = (string) ($env('CPU_MONITOR_TELEGRAM_CHAT_ID') ?: $env('TELEGRAM_ALLOWED_CHAT_ID'));

        return ['token' => $token, 'chat' => $chat, 'ready' => $token !== '' && $chat !== ''];
    }

    public static function sendTelegram(array $settings, string $text): string
    {
        if (!$settings['ready']) {
            return 'chưa cấu hình Telegram';
        }
        $ch = curl_init('https://api.telegram.org/bot' . $settings['token'] . '/sendMessage');
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['chat_id' => $settings['chat'], 'text' => mb_substr($text, 0, 4000), 'disable_web_page_preview' => 'true']),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
        ];
        if (is_file(__DIR__ . '/cacert.pem')) {
            $options[CURLOPT_CAINFO] = __DIR__ . '/cacert.pem';
        }
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            return 'lỗi gửi Telegram: ' . $error;
        }
        $json = json_decode((string) $response, true);
        if ($status !== 200 || empty($json['ok'])) {
            return 'Telegram trả lỗi ' . $status . ': ' . (string) ($json['description'] ?? '');
        }

        return '';
    }
}
