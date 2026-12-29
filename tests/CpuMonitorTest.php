<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../CpuMonitor.php';

final class CpuMonitorTest extends TestCase
{
    private const NOW = 1800000000;

    private function probeOutput(): string
    {
        return implode("\n", [
            "SYS\tload\t6.45 6.33 6.72",
            "SYS\tnproc\t8",
            "SYS\tmem\t7964 4194",
            "SYS\tcpu\t71.5 1.7 9.6",
            "PROC\troot\t100.0\tphp\t/root",
            "PROC\tmysql\t46.5\tmariadbd\t/www/server/data",
            "PROC\twww\t23.9\tphp-fpm\t/www/wwwroot/a.com",
            "PROC\twww\t20.0\tphp-fpm\t/www/wwwroot/a.com",
            "PROC\twww\t16.0\tphp-fpm\t/www/wwwroot/b.com",
            "PROC\twww\t5.0\tphp-fpm\t",
            "SYS\tdone\t1",
        ]);
    }

    /** Lịch sử: mỗi phần tử là % CPU (null = lỗi), mẫu cuối ở thời điểm NOW, cách nhau 5 phút. */
    private function history(array $busy): array
    {
        $out = [];
        $n = count($busy);
        foreach (array_values($busy) as $i => $b) {
            $t = self::NOW - ($n - 1 - $i) * 300;
            $out[] = $b === null ? ['t' => $t, 'error' => 'Cannot connect']
                : ['t' => $t, 'busy' => (float) $b, 'load' => 4.0, 'nproc' => 8, 'mem_free' => 50.0, 'steal' => 0.0,
                    'top' => [['php-fpm', $b * 0.6], ['mariadbd', 5.0]], 'sites' => [['a.com', 20.0]]];
        }

        return $out;
    }

    public function testParseProbeGroupsProcessesAndSites(): void
    {
        $s = CpuMonitor::parseProbe($this->probeOutput(), self::NOW);
        $this->assertSame(71.5, $s['busy']);
        $this->assertSame(9.6, $s['steal']);
        $this->assertSame(8, $s['nproc']);
        $this->assertSame(52.7, $s['mem_free']);
        $this->assertSame(['php', 12.5], $s['top'][0]);
        $this->assertSame(['php-fpm', 8.1], $s['top'][1]);
        $this->assertSame(['mariadbd', 5.8], $s['top'][2]);
        $this->assertSame([['a.com', 5.5], ['b.com', 2.0]], $s['sites']);
        $this->assertArrayNotHasKey('error', $s);
    }

    public function testParseProbeIncompleteIsError(): void
    {
        $s = CpuMonitor::parseProbe("SYS\tload\t1 1 1\n", self::NOW);
        $this->assertArrayHasKey('error', $s);
        $this->assertSame(self::NOW, $s['t']);
    }

    public function testProbeScriptIsReadOnlyBash(): void
    {
        $script = CpuMonitor::buildProbeScript();
        $this->assertStringNotContainsString("\r", $script);
        $this->assertStringContainsString('/proc/stat', $script);
        $this->assertStringContainsString("SYS\\tdone", $script);
        foreach (['rm ', 'kill', 'systemctl', '> /'] as $danger) {
            $this->assertStringNotContainsString($danger, $script);
        }
    }

    public function testAppendSampleKeepsWindowSorted(): void
    {
        $history = [['t' => self::NOW - 50 * 3600, 'busy' => 1.0], ['t' => self::NOW - 600, 'busy' => 2.0]];
        $out = CpuMonitor::appendSample($history, ['t' => self::NOW - 1200, 'busy' => 3.0], self::NOW, 48);
        $this->assertSame([self::NOW - 1200, self::NOW - 600], array_column($out, 't'));
    }

    public function testNormalizeConfigClampsAndFiltersIps(): void
    {
        $c = CpuMonitor::normalizeConfig(['high' => 5, 'window' => 4, 'min_high' => 9, 'vps' => ['1.2.3.4', 'x', ' 1.2.3.4 ', '5.6.7.8'], 'bogus' => 1]);
        $this->assertSame(30, $c['high']);
        $this->assertSame(4, $c['min_high']);
        $this->assertSame(['1.2.3.4', '5.6.7.8'], $c['vps']);
        $this->assertArrayNotHasKey('bogus', $c);
        $this->assertSame(CpuMonitor::DEFAULT_CONFIG['cooldown'], $c['cooldown']);
    }

    public function testEvaluateStatuses(): void
    {
        $config = CpuMonitor::DEFAULT_CONFIG;
        $this->assertSame('sustained', CpuMonitor::evaluate($this->history([10, 90, 95, 99]), $config, self::NOW)['status']);
        // 6/12 lần cao nhưng không liền nhau: cao thường xuyên.
        $frequent = CpuMonitor::evaluate($this->history([90, 10, 90, 10, 90, 10, 90, 10, 90, 10, 90, 10]), $config, self::NOW);
        $this->assertSame('frequent', $frequent['status']);
        $this->assertTrue($frequent['alerting']);
        $this->assertSame(6, $frequent['high_window']);
        $this->assertSame('high', CpuMonitor::evaluate($this->history([10, 10, 90]), $config, self::NOW)['status']);
        $this->assertSame('normal', CpuMonitor::evaluate($this->history([90, 90, 10]), $config, self::NOW)['status']);
        $this->assertSame('error', CpuMonitor::evaluate($this->history([10, null]), $config, self::NOW)['status']);
        $this->assertSame('offline', CpuMonitor::evaluate($this->history([10, null, null]), $config, self::NOW)['status']);
        $this->assertSame('nodata', CpuMonitor::evaluate([], $config, self::NOW)['status']);
        // Mẫu cuối cũ hơn 30 phút: bộ lập lịch đã dừng.
        $this->assertSame('nodata', CpuMonitor::evaluate($this->history([90, 90, 90]), $config, self::NOW + 3600)['status']);
    }

    public function testEvaluateDayStatsAndCulprits(): void
    {
        $e = CpuMonitor::evaluate($this->history([50, 90, 100, 10]), CpuMonitor::DEFAULT_CONFIG, self::NOW);
        $this->assertSame(4, $e['samples_day']);
        $this->assertSame(2, $e['high_day']);
        $this->assertSame(62.5, $e['avg_day']);
        $this->assertSame(100.0, $e['peak_day']);
        $this->assertSame('php-fpm', $e['culprits'][0]['name']);
        $this->assertSame(2, $e['culprits'][0]['count']);
        $this->assertSame(57.0, $e['culprits'][0]['avg']);
        $this->assertSame([['name' => 'a.com', 'count' => 2, 'avg' => 20.0]], $e['sites']);
        $this->assertSame(10.0, $e['busy']);
    }

    public function testDecideAlertLifecycle(): void
    {
        $config = CpuMonitor::DEFAULT_CONFIG;
        $high = CpuMonitor::evaluate($this->history([90, 90, 90]), $config, self::NOW);
        [$kind, $state] = CpuMonitor::decideAlert([], $high, $config, self::NOW);
        $this->assertSame('alert', $kind);
        $this->assertTrue($state['alerting']);
        $this->assertSame(self::NOW, $state['last_alert']);

        // Vẫn cao trong thời gian chờ: không nhắc lại.
        [$kind, $state2] = CpuMonitor::decideAlert($state, $high, $config, self::NOW + 600);
        $this->assertNull($kind);
        // Hết thời gian chờ: nhắc lại.
        [$kind] = CpuMonitor::decideAlert($state2, $high, $config, self::NOW + 3600);
        $this->assertSame('repeat', $kind);

        // Một mẫu cao lẻ (high) chưa tính là hết cảnh báo.
        $single = CpuMonitor::evaluate($this->history([10, 10, 90]), $config, self::NOW);
        [$kind, $state3] = CpuMonitor::decideAlert($state, $single, $config, self::NOW);
        $this->assertNull($kind);
        $this->assertTrue($state3['alerting']);

        $normal = CpuMonitor::evaluate($this->history([10, 10, 10]), $config, self::NOW);
        [$kind, $state4] = CpuMonitor::decideAlert($state3, $normal, $config, self::NOW);
        $this->assertSame('recover', $kind);
        $this->assertFalse($state4['alerting']);
        [$kind] = CpuMonitor::decideAlert($state4, $normal, $config, self::NOW + 300);
        $this->assertNull($kind);
    }

    public function testOfflineAlertOnlyWhenEnabled(): void
    {
        $offline = CpuMonitor::evaluate($this->history([10, null, null]), CpuMonitor::DEFAULT_CONFIG, self::NOW);
        [$kind] = CpuMonitor::decideAlert([], $offline, CpuMonitor::DEFAULT_CONFIG, self::NOW);
        $this->assertNull($kind);
        $config = ['alert_offline' => true] + CpuMonitor::DEFAULT_CONFIG;
        [$kind, $state] = CpuMonitor::decideAlert([], $offline, $config, self::NOW);
        $this->assertSame('offline', $kind);
        [$kind] = CpuMonitor::decideAlert($state, $offline, $config, self::NOW + 300);
        $this->assertNull($kind);
    }

    public function testFormatMessageAndCauses(): void
    {
        $causes = CpuMonitor::summarizeCauses(['causes' => [
            ['title' => 'Website a.com (PHP)', 'share' => 40.0, 'estimated' => true, 'actions' => ['Bật cache', 'khác']],
            ['title' => 'MySQL', 'share' => 10.0, 'estimated' => false, 'actions' => []],
        ]]);
        $this->assertSame('Bật cache', $causes[0]['action']);
        $e = CpuMonitor::evaluate($this->history([90, 90, 90]), CpuMonitor::DEFAULT_CONFIG, self::NOW);
        $text = CpuMonitor::formatMessage('alert', 'web-01', '1.2.3.4', $e, $causes, CpuMonitor::DEFAULT_CONFIG);
        $this->assertStringContainsString('CPU cao: web-01 - 1.2.3.4', $text);
        $this->assertStringContainsString('3/3 lần kiểm tra gần nhất ≥ 85%', $text);
        $this->assertStringContainsString('≈40% Website a.com (PHP) → Bật cache', $text);
        $this->assertStringContainsString('Website hay ăn CPU lúc cao: a.com', $text);
        $recover = CpuMonitor::formatMessage('recover', '', '1.2.3.4', $e, $causes, CpuMonitor::DEFAULT_CONFIG);
        $this->assertStringNotContainsString('Nguyên nhân', $recover);
    }

    public function testVpsNameHidesPanelUrl(): void
    {
        $this->assertSame('', CpuMonitor::vpsName(['info' => 'https://1.2.3.4:20717/abc']));
        $this->assertSame('web-01', CpuMonitor::vpsName(['name' => 'web-01', 'info' => 'https://x/y']));
        $this->assertSame('Máy chủ A', CpuMonitor::vpsName(['info' => 'Máy chủ A']));
    }

    public function testSelectVpsAndSparkline(): void
    {
        $list = [['ip' => '1.1.1.1'], ['ip' => 'bad'], ['ip' => '2.2.2.2'], 'x'];
        $this->assertSame([0, 2], array_keys(CpuMonitor::selectVps($list, CpuMonitor::normalizeConfig([]))));
        $this->assertSame([2], array_keys(CpuMonitor::selectVps($list, CpuMonitor::normalizeConfig(['vps' => ['2.2.2.2']]))));

        $svg = CpuMonitor::sparkline($this->history([10, 90, null]), self::NOW, 85);
        $this->assertStringStartsWith('<svg', $svg);
        $this->assertSame(1, substr_count($svg, '<circle'));
        $this->assertStringContainsString('<polyline', $svg);
    }

    public function testStorageRoundTripAndTelegramSettings(): void
    {
        $dir = sys_get_temp_dir() . '/cm_test_' . getmypid();
        CpuMonitor::ensureStorage($dir);
        $this->assertFileExists($dir . '/.htaccess');
        CpuMonitor::writeJson($dir . '/config.json', ['high' => 70, 'vps' => ['9.9.9.9']]);
        $this->assertSame(70, CpuMonitor::loadConfig($dir)['high']);
        $this->assertStringEndsWith('history_9.9.9.9.json', CpuMonitor::historyFile($dir, '9.9.9.9'));
        $this->assertStringEndsWith('history_2001_db8__1.json', CpuMonitor::historyFile($dir, '2001:db8::1'));
        array_map('unlink', array_merge(glob($dir . '/*') ?: [], [$dir . '/.htaccess']));
        @rmdir($dir);

        $env = static fn (string $k): string => ['TELEGRAM_BOT_TOKEN' => 't', 'TELEGRAM_ALLOWED_CHAT_ID' => 'c', 'CPU_MONITOR_TELEGRAM_CHAT_ID' => 'c2'][$k] ?? '';
        $this->assertSame(['token' => 't', 'chat' => 'c2', 'ready' => true], CpuMonitor::telegramSettings($env));
        $this->assertFalse(CpuMonitor::telegramSettings(static fn () => '')['ready']);
        $this->assertSame('chưa cấu hình Telegram', CpuMonitor::sendTelegram(['ready' => false], 'x'));
    }
    public function testRunLockAndBackgroundLaunch(): void
    {
        $dir = sys_get_temp_dir() . '/cm_lock_' . getmypid();
        CpuMonitor::ensureStorage($dir);
        $this->assertFalse(CpuMonitor::isRunning($dir));
        $lock = fopen($dir . '/run.lock', 'c');
        flock($lock, LOCK_EX);
        $this->assertTrue(CpuMonitor::isRunning($dir));
        flock($lock, LOCK_UN);
        fclose($lock);
        $this->assertFalse(CpuMonitor::isRunning($dir));

        $this->assertSame(PHP_BINARY, CpuMonitor::phpCli(PHP_BINARY));
        $this->assertNotSame('', CpuMonitor::phpCli());
        $this->assertStringContainsString('CPU_MONITOR_PHP', CpuMonitor::launchBackground('', 'x.php'));

        // Chạy nền thật: trả về ngay, tiến trình con ghi file sau đó.
        $script = $dir . '/bg.php';
        file_put_contents($script, '<?php usleep(300000); file_put_contents(__DIR__ . "/bg.done", "ok");');
        $start = microtime(true);
        $this->assertSame('', CpuMonitor::launchBackground(PHP_BINARY, $script));
        $this->assertLessThan(0.3, microtime(true) - $start);
        for ($i = 0; $i < 50 && !is_file($dir . '/bg.done'); $i++) {
            usleep(100000);
        }
        $this->assertFileExists($dir . '/bg.done');
        array_map('unlink', array_merge(glob($dir . '/*') ?: [], [$dir . '/.htaccess']));
        @rmdir($dir);
    }
}
