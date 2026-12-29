<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../SiteAttackBlocker.php';

class SiteAttackBlockerTest extends TestCase
{
    private function line(string $ip, string $request, int $status = 200, string $time = '15/Dec/2026:21:18:29'): string
    {
        return $ip . ' - - [' . $time . ' +0700] "' . $request . ' HTTP/1.1" ' . $status . ' 146 "-" "TestAgent/1.0"';
    }

    public function testParsesCombinedLogLine(): void
    {
        $entry = SiteAttackBlocker::parseLogLine($this->line('1.2.3.4', 'POST /wp-login.php', 302));

        $this->assertSame('1.2.3.4', $entry['ip']);
        $this->assertSame('POST', $entry['method']);
        $this->assertSame('/wp-login.php', $entry['path']);
        $this->assertSame(302, $entry['status']);
        $this->assertSame('15/Dec/2026:21:18', $entry['minute']);
        $this->assertSame('TestAgent/1.0', $entry['ua']);
        $this->assertNull(SiteAttackBlocker::parseLogLine('garbage line'));
    }

    public function testClassifiesBruteForceAndScans(): void
    {
        $this->assertTrue(SiteAttackBlocker::isBruteForce('POST', '/wp-login.php'));
        $this->assertTrue(SiteAttackBlocker::isBruteForce('POST', '//xmlrpc.php'));
        $this->assertTrue(SiteAttackBlocker::isBruteForce('POST', '/blog/wp-login.php?action=login'));
        $this->assertFalse(SiteAttackBlocker::isBruteForce('GET', '/wp-login.php'));
        $this->assertFalse(SiteAttackBlocker::isBruteForce('POST', '/wp-admin/admin-ajax.php'));

        $this->assertTrue(SiteAttackBlocker::isSensitiveScan('/www.sql'));
        $this->assertTrue(SiteAttackBlocker::isSensitiveScan('/.env'));
        $this->assertTrue(SiteAttackBlocker::isSensitiveScan('/.git/HEAD'));
        $this->assertTrue(SiteAttackBlocker::isSensitiveScan('/wp-config.php.bak'));
        $this->assertFalse(SiteAttackBlocker::isSensitiveScan('/wp-config.php'));
        $this->assertFalse(SiteAttackBlocker::isSensitiveScan('/environment-news/'));
        $this->assertFalse(SiteAttackBlocker::isSensitiveScan('/'));
    }

    public function testAnalyzeSuggestsAttackersButNeverProtectedIps(): void
    {
        $lines = [];
        for ($i = 0; $i < 12; $i++) {
            $lines[] = $this->line('45.1.1.1', 'POST /xmlrpc.php', 403);
            $lines[] = $this->line('172.70.1.1', 'POST /xmlrpc.php', 403); // Cloudflare
            $lines[] = $this->line('9.9.9.9', 'POST /wp-login.php', 200); // whitelist
        }
        for ($i = 0; $i < 6; $i++) {
            $lines[] = $this->line('45.2.2.2', 'GET /backup' . $i . '.sql', 404);
        }
        $lines[] = $this->line('45.3.3.3', 'GET /', 200);

        $result = SiteAttackBlocker::analyze($lines, ['9.9.9.0/24']);
        $byIp = array_column($result['ips'], null, 'ip');

        $this->assertTrue($byIp['45.1.1.1']['suggested']);
        $this->assertSame(12, $byIp['45.1.1.1']['brute']);
        $this->assertTrue($byIp['45.2.2.2']['suggested']);
        $this->assertSame(6, $byIp['45.2.2.2']['scan']);
        $this->assertFalse($byIp['45.3.3.3']['suggested']);
        $this->assertTrue($byIp['172.70.1.1']['protected']);
        $this->assertFalse($byIp['172.70.1.1']['suggested']);
        $this->assertTrue($byIp['9.9.9.9']['protected']);
        $this->assertFalse($byIp['9.9.9.9']['suggested']);
        $this->assertSame(2, $result['suggested_count']);
        $this->assertSame(12, $byIp['45.1.1.1']['peak_per_minute']);
    }

    public function testIpRangesAndProtection(): void
    {
        $this->assertTrue(SiteAttackBlocker::ipInRange('172.71.124.177', '172.64.0.0/13'));
        $this->assertFalse(SiteAttackBlocker::ipInRange('172.72.0.1', '172.64.0.0/13'));
        $this->assertTrue(SiteAttackBlocker::ipInRange('2606:4700:10::1', '2606:4700::/32'));
        $this->assertFalse(SiteAttackBlocker::ipInRange('1.2.3.4', '2606:4700::/32'));
        $this->assertTrue(SiteAttackBlocker::isProtectedIp('127.0.0.1'));
        $this->assertTrue(SiteAttackBlocker::isProtectedIp('10.0.0.5'));
        $this->assertTrue(SiteAttackBlocker::isProtectedIp('104.22.224.103'));
        $this->assertFalse(SiteAttackBlocker::isProtectedIp('45.1.1.1'));
    }

    public function testNormalizesEntriesAndRejectsTooWideRanges(): void
    {
        $this->assertSame('1.2.3.4', SiteAttackBlocker::normalizeEntry(' 1.2.3.4 '));
        $this->assertSame('5.6.7.0/24', SiteAttackBlocker::normalizeEntry('5.6.7.99/24'));
        $this->assertSame('2001:db8::/48', SiteAttackBlocker::normalizeEntry('2001:db8:0:1::/48'));
        $this->assertSame('1.2.3.4', SiteAttackBlocker::normalizeEntry('1.2.3.4/32'));

        $this->expectException(InvalidArgumentException::class);
        SiteAttackBlocker::normalizeEntry('1.0.0.0/8');
    }

    public function testRejectsInvalidEntries(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SiteAttackBlocker::normalizeEntry('1.2.3.4; return 200');
    }

    public function testDetectsConflictsWithProtectedRanges(): void
    {
        $this->assertTrue(SiteAttackBlocker::conflictsWithProtected('172.70.1.1'));
        $this->assertTrue(SiteAttackBlocker::conflictsWithProtected('172.64.0.0/16'));
        $this->assertTrue(SiteAttackBlocker::conflictsWithProtected('9.9.0.0/16', ['9.9.9.9']));
        $this->assertTrue(SiteAttackBlocker::conflictsWithProtected('160.25.147.108', ['160.25.147.108']));
        $this->assertFalse(SiteAttackBlocker::conflictsWithProtected('45.1.1.0/24', ['9.9.9.9']));
    }

    public function testBlocklistRoundTripStripsUnsafeNoteCharacters(): void
    {
        $content = SiteAttackBlocker::buildBlocklist([
            '45.1.1.1' => 'Do mat khau; } return 200; {',
            '5.6.7.0/24' => '',
        ]);

        $this->assertStringNotContainsString('return 200;', $content);
        $parsed = SiteAttackBlocker::parseBlocklist($content);
        $keys = array_keys($parsed);
        sort($keys);
        $this->assertSame(['45.1.1.1', '5.6.7.0/24'], $keys);
        $this->assertSame('', SiteAttackBlocker::parseBlocklist("# only comment\n") === [] ? '' : 'x');
    }

    public function testValidatesSiteNames(): void
    {
        $this->assertTrue(SiteAttackBlocker::isValidSiteName('m.restbet1129.com'));
        $this->assertTrue(SiteAttackBlocker::isValidSiteName('0good88.com'));
        $this->assertFalse(SiteAttackBlocker::isValidSiteName('../etc/passwd'));
        $this->assertFalse(SiteAttackBlocker::isValidSiteName('a b.com'));
        $this->assertFalse(SiteAttackBlocker::isValidSiteName("x.com;rm -rf /"));
        $this->assertMatchesRegularExpression('/^sb_block_[0-9a-f]{12}$/', SiteAttackBlocker::siteVariable('Example.com'));
        $this->assertSame(SiteAttackBlocker::siteVariable('example.com'), SiteAttackBlocker::siteVariable('EXAMPLE.com'));
    }

    public function testAddsAndRemovesHookInEveryServerBlock(): void
    {
        $vhost = "server { listen 80; listen 443 ssl; server_name a.com; root /www/wwwroot/a.com;\n"
            . "  location / { try_files \$uri /index.php; } }\n"
            . "server\n{\n  listen 8080; server_name a.com;\n}\n"
            . "upstream php { server 127.0.0.1:9000; }\n";

        $hooked = SiteAttackBlocker::addHook($vhost, 'a.com');

        $this->assertSame(2, substr_count($hooked, SiteAttackBlocker::HOOK_MARK));
        $this->assertStringContainsString('include /www/server/panel/vhost/nginx/site-blocker/a.com.server.conf;', $hooked);
        $this->assertStringContainsString('server 127.0.0.1:9000;', $hooked);
        $this->assertSame($hooked, SiteAttackBlocker::addHook($hooked, 'a.com'));

        $unhooked = SiteAttackBlocker::removeHook($hooked);
        $this->assertFalse(SiteAttackBlocker::hasHook($unhooked));
        $this->assertSame(
            preg_replace('/\s+/', ' ', $vhost),
            preg_replace('/\s+/', ' ', $unhooked)
        );
    }

    public function testAddHookFailsWithoutServerBlock(): void
    {
        $this->expectException(RuntimeException::class);
        SiteAttackBlocker::addHook("# empty\n", 'a.com');
    }

    public function testGeneratedNginxConfigUsesSiteVariableAndRealIp(): void
    {
        $var = SiteAttackBlocker::siteVariable('a.com');
        $http = SiteAttackBlocker::buildSiteHttpConf('a.com');
        $server = SiteAttackBlocker::buildServerSnippet('a.com');
        $core = SiteAttackBlocker::buildCoreConf();

        $this->assertStringContainsString('geo $sb_client_ip $' . $var . ' {', $http);
        $this->assertStringContainsString('include /www/server/panel/vhost/nginx/site-blocker/a.com.list;', $http);
        $this->assertStringContainsString('if ($' . $var . ') { return 403; }', $server);
        $this->assertStringContainsString('access_log /www/wwwlogs/site-blocker/a.com.log sb_realip;', $server);
        $this->assertStringContainsString('172.64.0.0/13 1;', $core);
        $this->assertStringContainsString('$http_cf_connecting_ip', $core);
        $this->assertStringContainsString('log_format sb_realip', $core);
    }

    public function testApplyScriptBacksUpTestsAndRollsBack(): void
    {
        $script = SiteAttackBlocker::buildApplyScript([
            '/tmp/sb-test/a.conf' => "it's content",
            '/tmp/sb-test/old.conf' => null,
        ]);

        $this->assertStringContainsString('-t 2>&1', $script);
        $this->assertStringContainsString('restore', $script);
        $this->assertStringContainsString(base64_encode("it's content"), $script);
        $this->assertStringContainsString("rm -f '/tmp/sb-test/old.conf'", $script);

        $this->expectException(InvalidArgumentException::class);
        SiteAttackBlocker::buildApplyScript(['relative/path' => 'x']);
    }

    public function testParsesOverviewAndSiteState(): void
    {
        $rows = SiteAttackBlocker::parseOverview(
            "a.com\t0\t0\t/www/wwwlogs/a.com.log\t100\t1\t0\t0\t7\n"
            . "b.com\t1\t5\t/www/wwwlogs/site-blocker/b.com.log\t50\t30\t20\t1\t130\n"
            . "bad name\t0\t0\t-\t0\t0\t0\t0\t0\n"
        );
        $this->assertSame(['b.com', 'a.com'], array_column($rows, 'site'));
        $this->assertTrue($rows[0]['hooked']);
        $this->assertTrue($rows[0]['auto']);
        $this->assertSame(130, $rows[0]['peak']);
        $this->assertFalse($rows[1]['auto']);

        $state = SiteAttackBlocker::parseSiteState(
            "__SB_CORE__=1\n__SB_VHOST__=" . base64_encode('server {}') . "\n__SB_LIST__=\n"
            . "__SB_PROTECT__=160.25.147.108 127.0.0.1/8 ::1 142.91.101.144 \$EMP\n"
            . "__SB_SOURCE__=/www/wwwlogs/a.com.log\n__SB_LOG__\n" . $this->line('1.2.3.4', 'GET /') . "\n"
        );
        $this->assertTrue($state['core']);
        $this->assertSame('server {}', $state['vhost']);
        $this->assertSame(['160.25.147.108', '127.0.0.0/8', '::1', '142.91.101.144'], $state['protect']);
        $this->assertSame('/www/wwwlogs/a.com.log', $state['source']);
        $this->assertSame(1, SiteAttackBlocker::analyze($state['log_lines'])['parsed_lines']);
    }

    public function testRunCommandsHandleScriptsLongerThanWindowsAndLinuxLimits(): void
    {
        // Script vừa: trên 8192 byte (giới hạn escapeshellarg của Windows) vẫn gửi bằng một lệnh.
        $medium = str_repeat("echo 'a'\n", 2000);
        $commands = SiteAttackBlocker::buildRunCommands($medium);
        $this->assertCount(1, $commands);
        $this->assertStringContainsString("'" . base64_encode($medium) . "'", $commands[0]);

        // Danh sách tối đa 20.000 mục: chia nhiều lệnh, mỗi lệnh dưới 128 KB, ghép lại đúng nguyên bản.
        $list = array_fill_keys(array_map(static fn (int $i): string => long2ip(0x01000000 + $i), range(1, 20000)), '2026-12-28 14:55 ghi chu');
        $script = SiteAttackBlocker::buildApplyScript(SiteAttackBlocker::buildInstallFiles('a.com', "server\n{\n}\n", $list));
        $commands = SiteAttackBlocker::buildRunCommands($script);
        $last = array_pop($commands);
        $this->assertGreaterThan(1, count($commands));
        $encoded = '';
        foreach ($commands as $command) {
            $this->assertLessThan(131072, strlen($command));
            $this->assertSame(1, preg_match("/printf %s '([^']*)' >>? \\/tmp\\/site-blocker-run\\.[0-9a-f]{32}$/", $command, $match));
            $encoded .= $match[1];
        }
        $this->assertSame($script, base64_decode($encoded, true));
        $this->assertStringContainsString('-eq ' . strlen($encoded) . ' ]', $last);
        $this->assertStringContainsString('rm -f /tmp/site-blocker-run.', $last);
    }

    public function testAutoConfigIsValidatedAndRoundTrips(): void
    {
        $json = SiteAttackBlocker::buildAutoConfigJson([
            'enabled' => true, 'block_minutes' => '30', 'window_minutes' => '5',
            'thresholds' => ['not_found' => '0'], 'whitelist' => "8.8.8.8\n9.9.9.0/24",
        ], ['1.1.1.1']);
        $config = SiteAttackBlocker::parseAutoConfig($json);
        $this->assertTrue($config['enabled']);
        $this->assertTrue($config['saved']);
        $this->assertSame(30, $config['block_minutes']);
        $this->assertSame(0, $config['thresholds']['not_found']);
        $this->assertSame(10, $config['thresholds']['brute']);
        $this->assertSame(['8.8.8.8', '9.9.9.0/24'], $config['whitelist']);
        $this->assertSame(['1.1.1.1', '8.8.8.8', '9.9.9.0/24'], json_decode($json, true)['protect']);

        $this->assertFalse(SiteAttackBlocker::parseAutoConfig('')['enabled']);
        $this->assertFalse(SiteAttackBlocker::parseAutoConfig('{broken')['saved']);

        foreach ([['block_minutes' => '0'], ['block_minutes' => '-5'], ['window_minutes' => '61'], ['block_minutes' => ''],
            ['whitelist' => 'khong-phai-ip'], ['enabled' => true, 'thresholds' => ['brute' => 0, 'scan' => 0, 'peak_per_minute' => 0, 'not_found' => 0]]] as $bad) {
            try {
                SiteAttackBlocker::normalizeAutoConfig($bad);
                $this->fail('Phải từ chối: ' . json_encode($bad));
            } catch (InvalidArgumentException $exception) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testExpiryOnlyCountsAtStartOfNote(): void
    {
        $now = 1798444800;
        $this->assertSame($now + 600, SiteAttackBlocker::entryExpiry(SiteAttackBlocker::buildNote('x', 10, $now)));
        $this->assertNull(SiteAttackBlocker::entryExpiry(SiteAttackBlocker::buildNote('exp=1798444900 gia mao', 0, $now)));
        $list = SiteAttackBlocker::parseBlocklist(SiteAttackBlocker::buildBlocklist(['45.1.1.1' => 'exp=1798445400 auto ghi chú']));
        $this->assertSame(1798445400, SiteAttackBlocker::entryExpiry($list['45.1.1.1']));
        $this->assertTrue(SiteAttackBlocker::hasTemporaryEntries($list));
        $this->assertFalse(SiteAttackBlocker::hasTemporaryEntries(['45.1.1.1' => 'them tay']));
    }

    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->root);
            $this->root = '';
        }
    }

    /** Chạy python trực tiếp, không qua shell. @return array{int,string} */
    private function python(array $arguments): array
    {
        $pipes = [];
        $process = @proc_open(array_merge(['python'], $arguments), [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return [-1, ''];
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    private function agentSetup(array $entries, array $config): void
    {
        if ($this->python(['--version'])[0] !== 0) {
            $this->markTestSkipped('Không có python để chạy site_blocker_agent.py.');
        }
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/sb-agent-' . bin2hex(random_bytes(6));
        foreach ([SiteAttackBlocker::DATA_DIR, SiteAttackBlocker::LOG_DIR, '/run'] as $dir) {
            mkdir($this->root . $dir, 0700, true);
        }
        $paths = SiteAttackBlocker::sitePaths('a.com');
        $files = SiteAttackBlocker::buildAgentFiles('x');
        file_put_contents($this->root . SiteAttackBlocker::AGENT_CONFIG, $files[SiteAttackBlocker::AGENT_CONFIG]);
        file_put_contents($this->root . $paths['vhost'], SiteAttackBlocker::addHook("server\n{\n}\n", 'a.com'));
        file_put_contents($this->root . $paths['list'], SiteAttackBlocker::buildBlocklist($entries));
        file_put_contents($this->root . $paths['auto'], SiteAttackBlocker::buildAutoConfigJson($config, ['9.9.9.0/24']));
        file_put_contents($this->root . $paths['realip_log'], '');
    }

    private function agentLog(string $ip, string $request, int $time, int $times, string $ua = 'TestAgent/1.0'): void
    {
        $line = $ip . ' - - [' . gmdate('d/M/Y:H:i:s', $time + 25200) . ' +0700] "' . $request . ' HTTP/1.1" 200 146 "-" "' . $ua . "\"\n";
        file_put_contents($this->root . SiteAttackBlocker::sitePaths('a.com')['realip_log'], str_repeat($line, $times), FILE_APPEND);
    }

    private function agentRun(int $now, string $nginx = 'none'): array
    {
        [$code, $output] = $this->python([__DIR__ . '/../site_blocker_agent.py', '--root', $this->root, '--now', (string) $now, '--nginx', $nginx]);
        $this->assertSame($nginx === 'none' ? 0 : 1, $code, $output);

        $list = SiteAttackBlocker::parseBlocklist((string) file_get_contents($this->root . SiteAttackBlocker::sitePaths('a.com')['list']));
        ksort($list, SORT_NATURAL);

        return $list;
    }

    public function testAgentBlocksThenReleasesAfterConfiguredMinutes(): void
    {
        $now = 1798444800;
        $this->agentSetup(['5.5.5.5' => 'them tay'], ['enabled' => true, 'block_minutes' => 5, 'window_minutes' => 10]);
        $this->agentLog('45.9.9.9', 'POST /wp-login.php', $now - 3600, 50); // ngoài cửa sổ
        $this->agentLog('45.1.1.1', 'POST /wp-login.php', $now - 30, 10);
        $this->agentLog('45.2.2.2', 'POST /wp-login.php', $now - 30, 9);    // dưới ngưỡng
        $this->agentLog('9.9.9.9', 'POST /wp-login.php', $now - 30, 50);    // whitelist
        $this->agentLog('172.70.1.1', 'POST /wp-login.php', $now - 30, 50); // Cloudflare
        $this->agentLog('10.0.0.1', 'POST /wp-login.php', $now - 30, 50);   // nội bộ
        $this->agentLog('45.3.3.3', 'GET /', $now - 30, 120);

        $list = $this->agentRun($now);
        $this->assertSame(['5.5.5.5', '45.1.1.1', '45.3.3.3'], array_keys($list));
        $this->assertSame($now + 300, SiteAttackBlocker::entryExpiry($list['45.1.1.1']));

        // Chưa hết hạn thì giữ nguyên; IP 45.3.3.3 vẫn tấn công trong lúc bị chặn.
        $this->assertCount(3, $this->agentRun($now + 299));
        $this->agentLog('45.3.3.3', 'GET /', $now + 299, 120);

        // Hết hạn: IP đã dừng được gỡ dù dòng log cũ vẫn nằm trong cửa sổ; IP còn tấn công bị chặn tiếp.
        $list = $this->agentRun($now + 300);
        $this->assertSame(['5.5.5.5', '45.3.3.3'], array_keys($list));
        $this->assertSame($now + 600, SiteAttackBlocker::entryExpiry($list['45.3.3.3']));
        $this->assertSame(['5.5.5.5', '45.3.3.3'], array_keys($this->agentRun($now + 360)));

        $history = SiteAttackBlocker::parseHistory((string) file_get_contents($this->root . SiteAttackBlocker::AUTO_LOG));
        $kinds = array_column($history, 'kind');
        sort($kinds);
        $this->assertSame(['chan', 'chan', 'gia-han', 'go'], $kinds);
    }

    public function testAgentRespectsManualUnblockAndDisabledMode(): void
    {
        $now = 1798444800;
        $this->agentSetup([], ['enabled' => true]);
        $this->agentLog('45.1.1.1', 'POST /xmlrpc.php', $now - 30, 20);
        $this->assertCount(1, $this->agentRun($now));

        // Người dùng gỡ tay: không bị chặn lại vì các dòng log cũ, chỉ khi tấn công mới.
        $listFile = $this->root . SiteAttackBlocker::sitePaths('a.com')['list'];
        file_put_contents($listFile, SiteAttackBlocker::buildBlocklist([]));
        $this->assertSame([], $this->agentRun($now + 60));
        $this->assertSame([], $this->agentRun($now + 120));
        $this->agentLog('45.1.1.1', 'POST /xmlrpc.php', $now + 130, 10);
        $this->assertCount(1, $this->agentRun($now + 180));

        // Tắt tự động: vẫn gỡ mục hết hạn, không chặn thêm.
        file_put_contents($this->root . SiteAttackBlocker::sitePaths('a.com')['auto'], SiteAttackBlocker::buildAutoConfigJson(['enabled' => false], []));
        $this->agentLog('45.7.7.7', 'POST /xmlrpc.php', $now + 3700, 50);
        $this->assertSame([], $this->agentRun($now + 3780));
    }

    public function testAgentRestoresListWhenNginxFails(): void
    {
        $now = 1798444800;
        $this->agentSetup(['5.5.5.5' => 'them tay'], ['enabled' => true]);
        $this->agentLog('45.1.1.1', 'GET /.env', $now - 30, 5);
        $this->assertSame(['5.5.5.5'], array_keys($this->agentRun($now, '/khong/co/nginx')));
        $state = json_decode((string) file_get_contents($this->root . SiteAttackBlocker::sitePaths('a.com')['state']), true);
        $this->assertStringContainsString('nginx', $state['error']);
        $this->assertFileDoesNotExist($this->root . SiteAttackBlocker::AUTO_LOG);
        // Phút sau nginx chạy lại được thì IP bị chặn.
        $this->assertCount(2, $this->agentRun($now + 60));
    }

    public function testStaticFilesLoadedSuccessfullyAreNotFlood(): void
    {
        foreach (['/a/b.webp', '/style.css?ver=7.2', '/F.WOFF2', '/x.jpg?u=/a.php'] as $path) {
            $this->assertTrue(SiteAttackBlocker::isStaticHit('GET', $path, 200), $path);
        }
        foreach (['/', '/?x=.css', '/index.php/a.css', '/wp-admin/load-scripts.php?a=.js', '/a.css/b'] as $path) {
            $this->assertFalse(SiteAttackBlocker::isStaticHit('GET', $path, 200), $path);
        }
        $this->assertTrue(SiteAttackBlocker::isStaticHit('HEAD', '/a.png', 304));
        $this->assertFalse(SiteAttackBlocker::isStaticHit('GET', '/a.png', 404));
        $this->assertFalse(SiteAttackBlocker::isStaticHit('POST', '/a.png', 200));

        $lines = array_merge(
            array_fill(0, 300, $this->line('45.1.1.1', 'GET /a.webp', 200)),
            array_fill(0, 10, $this->line('45.1.1.1', 'GET /', 200)),
            array_fill(0, 130, $this->line('45.2.2.2', 'GET /a.webp', 403))
        );
        $byIp = array_column(SiteAttackBlocker::analyze($lines)['ips'], null, 'ip');
        $this->assertSame(10, $byIp['45.1.1.1']['peak_per_minute']);
        $this->assertSame(310, $byIp['45.1.1.1']['requests']);
        $this->assertFalse($byIp['45.1.1.1']['suggested']);
        $this->assertTrue($byIp['45.2.2.2']['suggested']);
    }

    public function testAgentIgnoresStaticFilesButStillBlocksRealFlood(): void
    {
        $now = 1798530241;
        $this->agentSetup([], ['enabled' => true]);
        $this->agentLog('45.1.1.1', 'GET /wp-content/uploads/a-300x169.webp?v=1', $now - 30, 300);
        $this->agentLog('45.1.1.1', 'POST /wp-admin/admin-ajax.php', $now - 30, 10);
        $this->agentLog('45.2.2.2', 'GET /index.php/a.css', $now - 30, 120);
        $this->agentLog('45.3.3.3', 'GET /?s=.css', $now - 30, 120);
        $this->agentLog('45.4.4.4', 'GET /a.css', $now - 30, 300);
        $this->agentLog('45.4.4.4', 'POST /wp-login.php', $now - 30, 10);
        $this->assertSame(['45.2.2.2', '45.3.3.3', '45.4.4.4'], array_keys($this->agentRun($now)));
    }

    public function testStaticRuleIsTheSameInAgentAndPhp(): void
    {
        $php = (string) (new ReflectionClassConstant(SiteAttackBlocker::class, 'STATIC_PATH'))->getValue();
        $agent = (string) file_get_contents(__DIR__ . '/../site_blocker_agent.py');
        $this->assertStringContainsString("STATIC_RE = re.compile(r'" . substr($php, 1, -2) . "', re.I)", $agent);
        preg_match('/\(\?:(css[^)]*)\)/', $php, $m);
        $this->assertStringContainsString('(' . $m[1] . ')$/', SiteAttackBlocker::buildOverviewScript());
    }

    public function testBatchProtectOnlyChangesSitesThatNeedIt(): void
    {
        $vhost = "server\n{\n}\n";
        $on = SiteAttackBlocker::buildAutoConfigJson(['enabled' => true, 'block_minutes' => 15], []);
        $off = SiteAttackBlocker::buildAutoConfigJson(['enabled' => false], []);
        $row = static fn (string $site, string $vhost, string $list, string $auto): string => "__SB_SITE__\t" . $site . "\t"
            . base64_encode($vhost) . "\t" . base64_encode($list) . "\t" . base64_encode($auto) . "\n";
        $state = SiteAttackBlocker::parseBatchState("__SB_PROTECT__=10.1.1.1 ignoreip\n__SB_CLIENT__=203.0.113.9\n__SB_AGENTENV__=11\n"
            . $row('new.com', $vhost, SiteAttackBlocker::buildBlocklist(['5.5.5.5' => 'them tay']), '')
            . $row('on.com', SiteAttackBlocker::addHook($vhost, 'on.com'), '', $on)
            . $row('lost.com', $vhost, '', $on)
            . $row('off.com', $vhost, '', $off)
            . $row('gone.com', '', '', '')
            . "__SB_END__\n");
        $this->assertTrue($state['has_python'] && $state['has_cron']);

        $plan = SiteAttackBlocker::planBatchProtect($state['sites'], $state['protect'], 45, $state['client']);
        $this->assertSame(['new.com' => 'moi', 'on.com' => 'da-bat', 'lost.com' => 'cai-lai', 'off.com' => 'da-tat', 'gone.com' => 'loi'], $plan['status']);
        $files = $plan['files'];
        $this->assertStringContainsString('5.5.5.5 1;', $files[SiteAttackBlocker::sitePaths('new.com')['list']]);
        $new = json_decode($files[SiteAttackBlocker::sitePaths('new.com')['auto']], true);
        $this->assertSame([true, 45, ['10.1.1.1', '203.0.113.9']], [$new['enabled'], $new['block_minutes'], $new['protect']]);
        // Website mất hook giữ nguyên cấu hình người dùng đã đặt.
        $this->assertSame(15, json_decode($files[SiteAttackBlocker::sitePaths('lost.com')['auto']], true)['block_minutes']);
        foreach (['on.com', 'off.com', 'gone.com'] as $site) {
            $this->assertArrayNotHasKey(SiteAttackBlocker::sitePaths($site)['vhost'], $files);
        }

        $this->assertSame(['a.com' => 3, 'b.com' => 0], SiteAttackBlocker::parseAgentRun("__SB_COUNT__\ta.com\t3\n__SB_COUNT__\tb.com\t0\n"));
        $this->expectException(RuntimeException::class);
        SiteAttackBlocker::parseBatchState('__SB_CLIENT__=1.1.1.1');
    }

    public function testOverviewCanBeLimitedToPrioritySites(): void
    {
        $this->assertStringContainsString('for c in *.conf; do', SiteAttackBlocker::buildOverviewScript());
        $this->assertStringContainsString('for c in a.com.conf b.com.conf; do', SiteAttackBlocker::buildOverviewScript(10000, ['a.com', 'b.com']));
        $this->assertStringContainsString('case "$s" in a.com|b.com) continue;; esac', SiteAttackBlocker::buildOverviewScript(10000, null, ['a.com', 'b.com']));
        $this->assertTrue(SiteAttackBlocker::isAttacked(['brute' => 6, 'scan' => 4, 'peak' => 0]));
        $this->assertTrue(SiteAttackBlocker::isAttacked(['brute' => 0, 'scan' => 0, 'peak' => 120]));
        $this->assertFalse(SiteAttackBlocker::isAttacked(['brute' => 5, 'scan' => 4, 'peak' => 119]));
        $this->expectException(InvalidArgumentException::class);
        SiteAttackBlocker::buildOverviewScript(10000, ['a.com; rm -rf /']);
    }

    public function testSiteStateAcceptsCompressedLog(): void
    {
        $log = $this->line('45.1.1.1', 'GET /') . "\n" . $this->line('45.1.1.2', 'GET /') . "\n";
        $state = SiteAttackBlocker::parseSiteState("__SB_CORE__=1\n__SB_LOG__\n__SB_GZIP__\n" . base64_encode(gzencode($log)));
        $this->assertSame(2, SiteAttackBlocker::analyze($state['log_lines'])['parsed_lines']);
        $this->expectException(RuntimeException::class);
        SiteAttackBlocker::parseSiteState("__SB_CORE__=1\n__SB_LOG__\n__SB_GZIP__\nH4sIbroken");
    }
}
