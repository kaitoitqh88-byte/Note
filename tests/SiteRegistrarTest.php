<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../SiteRegistrar.php';

final class SiteRegistrarTest extends TestCase
{
    private static function conf(string $file, string $root, array $names, array $extra = []): array
    {
        return $extra + ['file' => $file, 'server' => 'nginx', 'root' => $root, 'server_names' => $names,
            'listens' => ['80', '443 ssl http2'], 'php' => '84', 'ssl' => true];
    }

    public function testHostsDomainsAndPort(): void
    {
        $this->assertTrue(SiteRegistrar::isValidHost('abc.com'));
        $this->assertTrue(SiteRegistrar::isValidHost('ugg--australia.in.net'));
        $this->assertFalse(SiteRegistrar::isValidHost('#ind444.in.net'));
        $this->assertFalse(SiteRegistrar::isValidHost('default'));
        $this->assertFalse(SiteRegistrar::isValidHost('1.2.3.4'));
        $this->assertFalse(SiteRegistrar::isValidHost('-a.com'));
        $this->assertSame('a_b_com', SiteRegistrar::defaultPs('a.b.com'));
        $this->assertSame(['abc.com', 'www.abc.com', 'm.abc.com'],
            SiteRegistrar::domainsFrom('abc.com', ['abc.com', 'WWW.abc.com.', '_', '1.2.3.4', 'm.abc.com', 'www.abc.com']));
        $this->assertSame(80, SiteRegistrar::domainPort(['443 ssl http2', '80']));
        $this->assertSame(80, SiteRegistrar::domainPort(['[::]:80']));
        $this->assertSame(8080, SiteRegistrar::domainPort(['8080']));
        $this->assertSame(80, SiteRegistrar::domainPort(['443 ssl']));
        $this->assertSame(80, SiteRegistrar::domainPort([]));
        $this->assertTrue(SiteRegistrar::isWithin('/www/wwwroot/a.com/public', '/www/wwwroot/a.com'));
        $this->assertTrue(SiteRegistrar::isWithin('/www/wwwroot/a.com/', '/www/wwwroot/a.com'));
        $this->assertFalse(SiteRegistrar::isWithin('/www/wwwroot/a.com2', '/www/wwwroot/a.com'));
    }

    public function testPlanDirStates(): void
    {
        $registered = ['names' => ['used.com'], 'domains' => ['used.com', 'www.used.com', 'taken.org']];
        $dir = static function (string $name, array $confs, array $extra = []): array {
            return $extra + ['dir' => $name, 'path' => '/www/wwwroot/' . $name, 'wp' => true, 'has_index' => true, 'confs' => $confs];
        };

        $ready = SiteRegistrar::planDir($dir('abc.com', [self::conf('abc.com.conf', '/www/wwwroot/abc.com', ['abc.com', 'www.abc.com', 'taken.org'])]), $registered);
        $this->assertSame('ready', $ready['state']);
        $this->assertSame('abc.com', $ready['name']);
        $this->assertSame(['abc.com', 'www.abc.com'], $ready['domains']);
        $this->assertStringContainsString('taken.org', $ready['reason']);
        $this->assertSame('84', $ready['php']);
        $this->assertTrue($ready['ssl']);
        $this->assertSame(80, $ready['port']);

        $this->assertSame('skip', SiteRegistrar::planDir($dir('default', []), $registered)['state']);
        $this->assertSame('skip', SiteRegistrar::planDir($dir('#ind444.in.net', []), $registered)['state']);
        $this->assertSame('skip', SiteRegistrar::planDir($dir('abc.com.bak', []), $registered)['state']);
        $this->assertSame('no_vhost', SiteRegistrar::planDir($dir('da888.us.com', []), $registered)['state']);

        $mismatch = SiteRegistrar::planDir($dir('applebookshop.co.uk', [self::conf('applebookshop.co.uk.conf', '/www/wwwroot/AppleBookshop.co.uk', ['applebookshop.co.uk'])]), $registered);
        $this->assertSame('mismatch', $mismatch['state']);

        // Vhost trỏ vào thư mục con (public) vẫn nhận.
        $sub = SiteRegistrar::planDir($dir('lar.com', [self::conf('lar.com.conf', '/www/wwwroot/lar.com/public', ['lar.com'])]), $registered);
        $this->assertSame('ready', $sub['state']);
        $this->assertSame('/www/wwwroot/lar.com', $sub['path']);

        // Tên site lấy theo file vhost, không theo tên thư mục.
        $renamed = SiteRegistrar::planDir($dir('olddir', [self::conf('new.com.conf', '/www/wwwroot/olddir', ['new.com'])]), $registered);
        $this->assertSame('new.com', $renamed['name']);

        $two = [self::conf('x.com.conf', '/www/wwwroot/x.com', ['x.com']), self::conf('y.com.conf', '/www/wwwroot/x.com', ['y.com'])];
        $this->assertSame('ready', SiteRegistrar::planDir($dir('x.com', $two), $registered)['state']);

        $this->assertSame('conflict', SiteRegistrar::planDir($dir('used.com', [self::conf('used.com.conf', '/www/wwwroot/used.com', ['used.com'])]), $registered)['state']);
        $this->assertSame('conflict', SiteRegistrar::planDir($dir('taken.org', [self::conf('taken.org.conf', '/www/wwwroot/taken.org', ['taken.org'])]), $registered)['state']);
        $this->assertSame('skip', SiteRegistrar::planDir($dir('bad', [self::conf('bad_name.conf', '/www/wwwroot/bad', ['bad'])]), $registered)['state']);
    }

    public function testAmbiguousWhenNoConfMatchesDirName(): void
    {
        $confs = [self::conf('x.com.conf', '/www/wwwroot/shared', ['x.com']), self::conf('y.com.conf', '/www/wwwroot/shared', ['y.com'])];
        $row = SiteRegistrar::planDir(['dir' => 'shared', 'path' => '/www/wwwroot/shared', 'confs' => $confs], ['names' => [], 'domains' => []]);
        $this->assertSame('ambiguous', $row['state']);
        $this->assertStringContainsString('x.com.conf', $row['reason']);
    }

    public function testPlanScanSortsCountsAndDedupes(): void
    {
        $scan = [
            'webserver' => 'nginx',
            'registered' => ['count' => 3, 'names' => ['a.com'], 'domains' => ['a.com']],
            'dirs' => [
                ['dir' => 'default', 'path' => '/www/wwwroot/default', 'confs' => []],
                ['dir' => 'z.com', 'path' => '/www/wwwroot/z.com', 'confs' => [self::conf('z.com.conf', '/www/wwwroot/z.com', ['z.com'])]],
                ['dir' => 'nov.com', 'path' => '/www/wwwroot/nov.com', 'confs' => []],
                ['dir' => 'b.com', 'path' => '/www/wwwroot/b.com', 'confs' => [self::conf('b.com.conf', '/www/wwwroot/b.com', ['b.com'])]],
                ['dir' => 'b2', 'path' => '/www/wwwroot/b2', 'confs' => [self::conf('b.com.conf', '/www/wwwroot/b2', ['b.com'])]],
            ],
        ];
        $plan = SiteRegistrar::planScan($scan);
        $this->assertSame(['b.com', 'z.com', 'nov.com', 'b2', 'default'], array_column($plan['rows'], 'dir'));
        $this->assertSame('conflict', $plan['rows'][3]['state']);
        $this->assertSame(5, $plan['counts']['dirs']);
        $this->assertSame(3, $plan['counts']['registered']);
        $this->assertSame(2, $plan['counts']['ready']);
        $this->assertSame(1, $plan['counts']['no_vhost']);
        $this->assertSame(1, $plan['counts']['conflict']);
        $this->assertSame(1, $plan['counts']['skip']);
        $this->assertSame('nginx', $plan['webserver']);

        $ready = SiteRegistrar::selectReady($plan, ['z.com', 'nov.com', 'b2', 'missing']);
        $this->assertSame([['name' => 'z.com', 'path' => '/www/wwwroot/z.com', 'ps' => 'z_com', 'port' => 80, 'domains' => ['z.com']]], $ready);
    }

    public function testDirNameValidation(): void
    {
        $this->assertTrue(SiteRegistrar::isValidDirName('abc.com'));
        $this->assertTrue(SiteRegistrar::isValidDirName('#ind444.in.net'));
        $this->assertFalse(SiteRegistrar::isValidDirName(''));
        $this->assertFalse(SiteRegistrar::isValidDirName('..'));
        $this->assertFalse(SiteRegistrar::isValidDirName('a/b'));
        $this->assertFalse(SiteRegistrar::isValidDirName("a\nb"));
    }

    public function testScriptsAndOutput(): void
    {
        $scan = SiteRegistrar::buildScanScript();
        $this->assertStringContainsString("<<'SR_PY_EOF'", $scan);
        $this->assertStringContainsString('mode=ro', $scan);

        $apply = SiteRegistrar::buildApplyScript([['name' => 'a.com', 'path' => '/www/wwwroot/a.com', 'ps' => 'a_com', 'port' => 80, 'domains' => ['a.com']]], '20261222-101010');
        preg_match("/\"\\\$PY\" - '([^']+)'/", $apply, $m);
        $args = json_decode((string) base64_decode($m[1]), true);
        $this->assertSame(SiteRegistrar::PANEL_DB, $args['db']);
        $this->assertSame(SiteRegistrar::BACKUP_DIR . '/registered-20261222-101010.json', $args['undo']);
        $this->assertSame('a.com', $args['sites'][0]['name']);
        $this->assertStringContainsString('INSERT INTO sites', $apply);

        $undo = SiteRegistrar::buildUndoScript('20261222-101010', '/tmp/t.db', '/tmp/sr');
        preg_match("/\"\\\$PY\" - '([^']+)'/", $undo, $m);
        $this->assertSame(['db' => '/tmp/t.db', 'undo' => '/tmp/sr/registered-20261222-101010.json'], json_decode((string) base64_decode($m[1]), true));

        $this->expectException(InvalidArgumentException::class);
        SiteRegistrar::buildUndoScript('../x');
    }

    public function testParseOutput(): void
    {
        $this->assertSame(['a' => 1], SiteRegistrar::parseOutput("noise\n__SR_JSON__{\"a\":0}\n__SR_JSON__{\"a\":1}\n"));
        $this->assertArrayHasKey('error', SiteRegistrar::parseOutput('bash: python3: not found'));
        $this->assertArrayHasKey('error', SiteRegistrar::parseOutput('__SR_JSON__{bad'));
    }
}
