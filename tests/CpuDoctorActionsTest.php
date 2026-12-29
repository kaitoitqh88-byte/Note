<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../CpuDoctor.php';

final class CpuDoctorActionsTest extends TestCase
{
    /** @dataProvider badKillTargets */
    public function testKillRejectsInvalidTargets(array $targets): void
    {
        $this->expectException(InvalidArgumentException::class);
        CpuDoctorActions::buildKillScript($targets);
    }

    public static function badKillTargets(): array
    {
        return [[[]], [['0:1']], [['12']], [['12:3;reboot']], [["12:3\n"]], [['-1:5']], [[['1:2']]], [array_map(static fn ($i) => $i . ':1', range(1, 51))]];
    }

    public function testBuildScriptsLeaveNoPlaceholders(): void
    {
        $scripts = [
            CpuDoctorActions::buildKillScript(['12:345', '12:345'], true),
            CpuDoctorActions::buildKillQueryScript(['7:' . md5('x')]),
            CpuDoctorActions::buildBotApplyScript(['a.com' => ['GPTBot'], 'b.com' => []]),
            CpuDoctor::buildDiagnoseScript(5),
        ];
        foreach ($scripts as $script) {
            $this->assertDoesNotMatchRegularExpression('/__(TARGETS|FORCE|DIRS|NAMES|PUTS|BOT_READ|WINDOW|COMMENT)__/', $script);
        }
        $this->assertStringContainsString('for t in 12:345; do', $scripts[0]);
        $this->assertStringContainsString("put 'b.com' ''", $scripts[2]);
    }

    public function testKillQueryRejectsInjection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CpuDoctorActions::buildKillQueryScript(["7 or 1=1:" . md5('x')]);
    }

    public function testKillBlockedReason(): void
    {
        $p = static fn (string $name, string $command = '') => ['name' => $name, 'command' => $command];
        $i = static fn (string $exe) => ['start' => '99', 'exe' => $exe];
        $this->assertSame('', CpuDoctorActions::killBlockedReason($p('kdevtmpfsi'), $i('/tmp/kdevtmpfsi (deleted)')));
        // Mã độc đặt tên giống dịch vụ nhưng nằm ngoài thư mục hệ thống vẫn dừng được.
        $this->assertSame('', CpuDoctorActions::killBlockedReason($p('nginx'), $i('/tmp/nginx')));
        $this->assertSame('', CpuDoctorActions::killBlockedReason($p('php-fpm', 'php-fpm: pool www'), $i('/www/server/php/84/sbin/php-fpm')));
        foreach ([[$p('sshd'), $i('/usr/sbin/sshd (deleted)')], [$p('mysqld'), $i('/www/server/mysql/bin/mysqld')], [$p('kworker/0:1'), $i('')],
            [$p('php-fpm', 'php-fpm: master process (x)'), $i('/www/server/php/84/sbin/php-fpm')],
            [$p('python'), $i('/www/server/panel/pyenv/bin/python3.7')], [$p('gzip'), null]] as [$process, $info]) {
            $this->assertNotSame('', CpuDoctorActions::killBlockedReason($process, $info));
        }
    }

    public function testBotRulesMergeAndRemove(): void
    {
        $current = CpuDoctorActions::parseBotRules("BOTRULE\ta.com\tGPTBot,Bogus\nBOTRULE\t../x\tGPTBot\n");
        $this->assertSame(['a.com' => ['GPTBot']], $current);
        $this->assertSame(['a.com' => ['AhrefsBot', 'GPTBot'], 'b.com' => ['CCBot']],
            CpuDoctorActions::planBotRules('block', $current, ['a.com|AhrefsBot', 'a.com|GPTBot', 'b.com|CCBot']));
        $this->assertSame(['a.com' => []], CpuDoctorActions::planBotRules('unblock', $current, ['a.com|GPTBot']));
    }

    /** @dataProvider badBotTokens */
    public function testBotRulesRejectInvalid(string $token): void
    {
        $this->expectException(InvalidArgumentException::class);
        CpuDoctorActions::planBotRules('block', [], [$token]);
    }

    public static function badBotTokens(): array
    {
        return [['a.com|Googlebot'], ['../etc|GPTBot'], ["a.com'|GPTBot"], ['a.com'], ['']];
    }

    public function testBotNamesMatchDiagnoseScript(): void
    {
        $script = CpuDoctor::buildDiagnoseScript();
        foreach (CpuDoctorActions::BOTS as $key => [$label, $regex]) {
            $this->assertStringContainsString('"bot:' . $label . '"', $script);
            $this->assertSame($key, CpuDoctorActions::botKey($label));
            $this->assertMatchesRegularExpression('/^[a-z0-9|-]+$/', $regex);
            $this->assertDoesNotMatchRegularExpression('/' . $regex . '/i', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html) bingbot/2.0 facebookexternalhit/1.1 Chrome/131.0');
        }
        $this->assertNull(CpuDoctorActions::botKey('Googlebot'));
    }

    public function testParseResult(): void
    {
        $this->assertSame(['ok' => ['12'], 'failed' => ['13: x']], CpuDoctorActions::parseResult("__CD_OK__ 12\n__CD_FAIL__ 13: x\n__CD_DONE__\n"));
        foreach (["__CD_ERR__ lỗi\n", "__CD_OK__ 12\n"] as $output) {
            try {
                CpuDoctorActions::parseResult($output);
                $this->fail('Phải báo lỗi');
            } catch (RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testDiagnoseParsesActionFields(): void
    {
        $hash = md5('q');
        $d = CpuDoctor::parseDiagnose("PINFO\t5\t10\tcron\t/tmp\t/tmp/x\t777\nSQL\t9\tu\tdb\t3\ts\tSELECT 1\t{$hash}\nSQL\t8\tu\tdb\t3\ts\tSELECT 1\nBOTRULE\ta.com\tGPTBot");
        $this->assertSame('777', $d['pinfo'][5]['start']);
        $this->assertSame([$hash, ''], array_column($d['queries'], 'hash'));
        $this->assertSame(['a.com' => ['GPTBot']], $d['bot_rules']);
    }

    /** @dataProvider badInspect */
    public function testInspectRejectsInvalid(string $topic, string $arg): void
    {
        $this->expectException(InvalidArgumentException::class);
        CpuDoctorActions::buildInspectScript($topic, $arg);
    }

    public static function badInspect(): array
    {
        return [['x', ''], ['process', ''], ['process', '1;id'], ['bots', ''], ['bots', "a'b"], ['slowlog', '../x'], ['cron', 'a']];
    }

    public function testWpCronScriptRejectsInvalid(): void
    {
        $this->assertStringContainsString("SITE='a.com'", CpuDoctorActions::buildWpCronScript('enable', 'a.com'));
        $this->expectException(InvalidArgumentException::class);
        CpuDoctorActions::buildWpCronScript('enable', "a.com';id;'");
    }

    public function testExtraRulesConf(): void
    {
        $changes = CpuDoctorActions::planBotRules('block', ['a.com' => ['GPTBot']], ['a.com|botsearch', 'a.com|xmlrpc']);
        $this->assertSame(['a.com' => ['GPTBot', 'xmlrpc', 'botsearch']], $changes);
        $conf = CpuDoctorActions::buildBotConf($changes['a.com']);
        $this->assertSame(3, substr_count($conf, 'return 403'));
        $this->assertStringNotContainsString('cpu-doctor-re', CpuDoctorActions::buildBotConf(['xmlrpc']));
    }

    public function testSplitActionsKeepsButtonsAligned(): void
    {
        $x = CpuDoctorActions::inspectButton('x', 'cron');
        $this->assertSame(['actions' => ['a', 'b'], 'buttons' => [[], [$x]]], CpuDoctorActions::splitActions(['', 'a', ['b', null, $x], 'a']));
    }

    public function testCauseButtons(): void
    {
        $start = "\t/\t/usr/bin/php\t";
        $d = CpuDoctor::parseDiagnose(implode("\n", [
            "SYS\tnproc\t4", "SYS\tcpu\t90 5 0 0 5", "SYS\twindow\t5", "SYS\tmysql\t9 3",
            "PROC\t10\twww\t90\t1\tminer\t/tmp/miner", "PINFO\t10\t60\tcron\t/tmp\t/tmp/miner\t111",
            "PROC\t20\twww\t40\t1\tphp\tphp /www/wwwroot/a.com/wp-cron.php", "PINFO\t20\t4000\tcron{$start}220",
            "PROC\t21\twww\t40\t1\tphp\tphp /www/wwwroot/a.com/wp-cron.php", "PINFO\t21\t100\tcron{$start}221",
            "PROC\t30\tmysql\t80\t1\tmysqld\t/www/server/mysql/bin/mysqld", "PINFO\t30\t60\tx\t/\t/www/server/mysql/bin/mysqld\t333",
            "SQL\t1\tu\tdb\t40\ts\tSELECT 1\t" . md5('a'), "SQL\t2\tu\tdb\t40\ts\tUPDATE x\t" . md5('b'),
            "SQL\t3\tu\tdb\t40\ts\tSELECT /*!40001 SQL_NO_CACHE */ * FROM t\t" . md5('c'), "SYS\tdone\t1",
        ]));
        $post = [];
        foreach (CpuDoctor::analyze($d)['causes'] as $cause) {
            $this->assertCount(count($cause['actions']), $cause['buttons']);
            foreach (array_merge(...$cause['buttons']) as $b) {
                if ($b['type'] === 'post') {
                    $post[$b['label']] = $b['fields'];
                }
            }
        }
        $this->assertSame(['pids' => ['10:111']], $post['Dừng tiến trình (1)']);
        $this->assertSame(['pids' => ['21:221']], $post['Dừng các bản chạy chồng (1)']);
        $this->assertSame(['pids' => ['20:220']], $post['Dừng tiến trình treo (1)']);
        $this->assertSame(['site' => 'a.com'], $post['Chuyển sang cron hệ thống']);
        $this->assertSame(['queries' => ['1:' . md5('a')]], $post['Dừng 1 SELECT chạy ≥ 10 giây']);
    }
}
