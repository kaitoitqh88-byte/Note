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
            "a.com\t0\t0\t/www/wwwlogs/a.com.log\t100\t1\t0\n"
            . "b.com\t1\t5\t/www/wwwlogs/site-blocker/b.com.log\t50\t30\t20\n"
            . "bad name\t0\t0\t-\t0\t0\t0\n"
        );
        $this->assertSame(['b.com', 'a.com'], array_column($rows, 'site'));
        $this->assertTrue($rows[0]['hooked']);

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
}
