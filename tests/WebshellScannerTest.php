<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../WebshellScanner.php';

final class WebshellScannerTest extends TestCase
{
    private function sample(): string
    {
        return implode("\n", [
            "SITE\t68win13.site",
            "SITE\tgood.com",
            "SYS\tfiles\t12345",
            "H\t/www/wwwroot/68win13.site/wp-content/plugins/wp-loader.php\t516\t1401962354\t1765900000\twww\t<?php include \"\\160\\x68\\141\\x72\\72\\57\\57\".basename(__FILE__)",
            "H\t/www/wwwroot/68win13.site/sysu.php\t102992\t1764747131\t1764747131\twww\treadfile(__FILE__)",
            "H\t/www/wwwroot/777king-mb.com/wp-content/mu-plugins/xmlrc.php\t7843\t1764325464\t1764325464\twww\tWPR-OWNED",
            "H\t/www/wwwroot/good.com/wp-content/plugins/wordfence/lib/wfScanEngine.php\t9000\t1700000000\t1700000000\twww\tFilesMan",
            "H\t/www/wwwroot/good.com/wp-content/themes/x/a.php\t4000\t1700000000\t1700000000\twww\t\$data = 'QUJDRA'",
            "U\t/www/wwwroot/68win13.site/wp-content/uploads/pixel.php\t516\t1764524988\t1764524988\twww",
            "U\t/www/wwwroot/good.com/wp-content/uploads/index.php\t28\t1700000000\t1700000000\twww",
            "R\t/www/wwwroot/good.com/wp-login.php\t52536\t1700000000\t1700000000\twww",
            "R\t/www/wwwroot/good.com/wordfence-waf.php\t300\t1700000000\t1700000000\twww",
            "R\t/www/wwwroot/good.com/old-tool.php\t300\t1700000000\t1700000000\twww",
            "X\t/www/wwwroot/good.com/.user.ini\t2:auto_prepend_file=/tmp/x.php",
            "Q\t20261216-194746\t9",
            "Q\t20261217-101500\t1\tclean",
            "Q\tbad;name\t3",
            "SYS\tdone\t1",
        ]);
    }

    public function testParseAndAnalyze(): void
    {
        $data = WebshellScanner::parseScan($this->sample());
        $this->assertTrue($data['complete']);
        $this->assertSame(12345, $data['files']);
        $this->assertSame(['68win13.site', 'good.com'], $data['sites']);
        $this->assertSame([
            ['name' => '20261217-101500', 'count' => 1, 'kind' => 'clean'],
            ['name' => '20261216-194746', 'count' => 9, 'kind' => 'quarantine'],
        ], $data['batches']);

        $a = WebshellScanner::analyze($data);
        $byPath = [];
        foreach ($a['files'] as $f) {
            $byPath[$f['rel']] = $f;
        }
        $this->assertSame('high', $byPath['68win13.site/wp-content/plugins/wp-loader.php']['severity']);
        $this->assertSame(['phar_loader'], $byPath['68win13.site/wp-content/plugins/wp-loader.php']['rules']);
        $this->assertSame(['readfile_self'], $byPath['68win13.site/sysu.php']['rules']);
        $this->assertSame(['shell_name'], $byPath['777king-mb.com/wp-content/mu-plugins/xmlrc.php']['rules']);
        $this->assertSame('low', $byPath['good.com/wp-content/plugins/wordfence/lib/wfScanEngine.php']['severity']);
        $this->assertSame('medium', $byPath['good.com/wp-content/themes/x/a.php']['severity']);
        $this->assertSame('medium', $byPath['68win13.site/wp-content/uploads/pixel.php']['severity']);
        $this->assertArrayNotHasKey('good.com/wp-content/uploads/index.php', $byPath);
        $this->assertArrayNotHasKey('good.com/wp-login.php', $byPath);
        $this->assertArrayNotHasKey('good.com/wordfence-waf.php', $byPath);
        $this->assertSame('medium', $byPath['good.com/old-tool.php']['severity']);
        $this->assertSame('high', $byPath['good.com/.user.ini']['severity']);
        $this->assertFalse($byPath['good.com/.user.ini']['quarantinable']);
        $this->assertSame('high', $a['level']);
        $this->assertSame('high', $a['files'][0]['severity']);
        $this->assertSame(4, $a['counts']['high']); // wp-loader, sysu, xmlrc, .user.ini
        $this->assertArrayHasKey('68win13.site', $a['sites']);
        $this->assertArrayNotHasKey('good.com/wp-content/plugins/wordfence/lib/wfScanEngine.php', $a['sites']);
    }

    public function testMediumWithTwoSignalsBecomesHigh(): void
    {
        $data = WebshellScanner::parseScan(implode("\n", [
            "H\t/www/wwwroot/a.com/wp-content/uploads/2026/x.php\t900\t1\t1\twww\teval(base64_decode(\$x))",
            "U\t/www/wwwroot/a.com/wp-content/uploads/2026/x.php\t900\t1\t1\twww",
            "SYS\tdone\t1",
        ]));
        $a = WebshellScanner::analyze($data);
        $this->assertCount(1, $a['files']);
        $this->assertSame('high', $a['files'][0]['severity']);
        $this->assertSame(['eval_decode', 'php_in_uploads'], $a['files'][0]['rules']);
    }

    public function testCleanLevel(): void
    {
        $a = WebshellScanner::analyze(WebshellScanner::parseScan("SYS\tfiles\t10\nSYS\tdone\t1"));
        $this->assertSame('clean', $a['level']);
        $this->assertSame([], $a['files']);
    }

    public function testScanScriptEmbedsPatternsAndClampsDays(): void
    {
        $script = WebshellScanner::buildScanScript(99999);
        $this->assertStringContainsString('DAYS=3650', $script);
        $this->assertStringContainsString("ROOT='/www/wwwroot'", $script);
        $this->assertStringContainsString('readfile\(__FILE__\)', $script);
        $this->assertStringContainsString('include ?"\\\\160\\\\x68', $script);
        $this->assertStringNotContainsString('__PATTERNS__', $script);
        $this->assertStringContainsString('DAYS=0', WebshellScanner::buildScanScript(-5));
    }

    public function testNormalizePathsRejectsUnsafe(): void
    {
        $this->assertSame(['/www/wwwroot/a.com/x.php'], WebshellScanner::normalizePaths(['/www/wwwroot/a.com/x.php', ' /www/wwwroot/a.com/x.php ']));
        foreach (['/etc/passwd', '/www/wwwroot/a.com/../../etc/passwd', '/www/wwwroot/a.com/', '/www/wwwroot/x.php',
                     "/www/wwwroot/a.com/x.php\nrm", '/www/wwwroot/a.com//x.php', '/www/wwwroot/a.com/./x.php'] as $bad) {
            try {
                WebshellScanner::normalizePaths([$bad]);
                $this->fail('Phải từ chối: ' . $bad);
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        WebshellScanner::normalizePaths([]);
    }

    public function testQuarantineScriptEncodesPaths(): void
    {
        $script = WebshellScanner::buildQuarantineScript(["/www/wwwroot/a.com/it's.php"]);
        $this->assertStringContainsString(base64_encode("/www/wwwroot/a.com/it's.php"), $script);
        $this->assertStringNotContainsString("it's.php", $script);
        $this->assertStringContainsString("QROOT='/root/webshell-quarantine'", $script);
    }

    public function testRestoreAndPreviewValidation(): void
    {
        $this->assertStringContainsString('/root/webshell-quarantine/20261216-194746', WebshellScanner::buildRestoreScript('20261216-194746'));
        $this->assertStringContainsString("f='/www/wwwroot/a.com/x.php'", WebshellScanner::buildPreviewScript('/www/wwwroot/a.com/x.php'));
        $this->expectException(InvalidArgumentException::class);
        WebshellScanner::buildRestoreScript('../etc');
    }

    public function testScanScriptIsPerSiteWithProgress(): void
    {
        $script = WebshellScanner::buildScanScript(0);
        $this->assertStringContainsString('for d in "${SITES[@]}"; do', $script);
        $this->assertStringContainsString('> "$PROG"', $script);
        $this->assertStringContainsString('timeout 600 find "$d"', $script);
        $this->assertStringContainsString('index.php|wp-activate.php', $script);
        $this->assertStringNotContainsString('__', str_replace(['__FILE__', '__HALT_COMPILER'], '', $script));

        $data = WebshellScanner::parseScan("SYS\ttotal\t2\nSITE\ta.com\nSYS\tfiles\t100\nSITE\tb.com\nSYS\tfiles\t50\nSYS\tdone\t1");
        $this->assertSame(150, $data['files']);
        $this->assertSame(2, $data['total_sites']);
    }

    public function testJobScripts(): void
    {
        $job = WebshellScanner::newJobId();
        $this->assertTrue(WebshellScanner::isValidJob($job));
        $start = WebshellScanner::buildStartScript(7, $job);
        $this->assertStringContainsString("BASE='/root/.ws-scan'", $start);
        $this->assertStringContainsString('nohup setsid nice -n 19 ionice -c3 bash', $start);
        $this->assertStringContainsString(base64_encode(WebshellScanner::buildScanScript(7)), $start);
        $this->assertStringContainsString("printf '__WS_STARTED__\\t%s\\n' '" . $job . "'", $start);

        $poll = WebshellScanner::buildPollScript($job, 1234);
        $this->assertStringContainsString('J=/root/.ws-scan/' . $job, $poll);
        $this->assertStringContainsString('"$size" != "1234"', $poll);
        $this->assertStringContainsString('kill -TERM -- "-$pid"', WebshellScanner::buildCancelScript($job));

        foreach (['../x', '20261216-200000', '20261216-200000-ABCDEF', "20261216-200000-abcdef\n"] as $bad) {
            $this->assertFalse(WebshellScanner::isValidJob($bad), $bad);
        }
        $this->expectException(InvalidArgumentException::class);
        WebshellScanner::buildPollScript('../../etc', 0);
    }

    public function testParseJobOutput(): void
    {
        $this->assertSame('20261216-200000-abcdef', WebshellScanner::parseJobOutput("__WS_STARTED__\t20261216-200000-abcdef\n")['started']);
        $this->assertSame('20261216-190000-123abc', WebshellScanner::parseJobOutput("__WS_BUSY__\t20261216-190000-123abc\n")['busy']);

        $out = "SYS\ttotal\t3\nSITE\ta.com\nH\t/www/wwwroot/a.com/x.php\t10\t1\t1\twww\treadfile(__FILE__)\nH\t/www/wwwroot/a.com/y.ph";
        $r = WebshellScanner::parseJobOutput("__WS_JOB__\t1\t" . strlen($out) . "\t2\t3\tb.com\n__WS_OUT__\t" . base64_encode($out) . "\n");
        $this->assertTrue($r['polled']);
        $this->assertTrue($r['running']);
        $this->assertSame([2, 3, 'b.com'], [$r['done_sites'], $r['total_sites'], $r['current']]);
        $this->assertSame($out, $r['output']);
        $partial = WebshellScanner::completeLines($r['output'], true);
        $this->assertStringEndsWith("readfile(__FILE__)\n", $partial);
        $this->assertSame($out, WebshellScanner::completeLines($out, false));
        $this->assertCount(1, WebshellScanner::analyze(WebshellScanner::parseScan($partial))['files']);

        $unchanged = WebshellScanner::parseJobOutput("__WS_JOB__\t0\t500\t3\t3\t\n");
        $this->assertFalse($unchanged['running']);
        $this->assertNull($unchanged['output']);
    }

    public function testParseActionOutputAndPreview(): void
    {
        $r = WebshellScanner::parseActionOutput("__WS_OK__\t/www/wwwroot/a.com/x.php\n__WS_FAIL__\t/www/wwwroot/a.com/y.php\tkhông còn file\n__WS_BATCH__\t20261216-200000\n__WS_HTTP__\ta.com\t200\t500\n");
        $this->assertSame(['/www/wwwroot/a.com/x.php'], $r['ok']);
        $this->assertSame([['/www/wwwroot/a.com/y.php', 'không còn file']], $r['failed']);
        $this->assertSame('20261216-200000', $r['batch']);
        $this->assertSame([['site' => 'a.com', 'before' => '200', 'after' => '500']], $r['http']);

        $p = WebshellScanner::parsePreview("__WS_STAT__\t516\t2014-06-05 15:59\t2026-12-16 19:00\twww:www\t644\n__WS_SHA__\tabc\n__WS_HEAD__\t" . base64_encode("<?php x();\x00\x01__HALT") . "\n");
        $this->assertSame(516, $p['stat']['size']);
        $this->assertSame('abc', $p['sha256']);
        $this->assertSame('<?php x();··__HALT', $p['head']);
    }

    public function testDeleteAndPurgeScripts(): void
    {
        $script = WebshellScanner::buildDeleteScript(['/www/wwwroot/a.com/wp-content/uploads/x.php']);
        $this->assertStringContainsString('MODE=delete', $script);
        $this->assertStringContainsString('DELETED.log', $script);
        $this->assertStringContainsString('chattr -i', $script);
        $this->assertStringContainsString('MODE=move', WebshellScanner::buildQuarantineScript(['/www/wwwroot/a.com/x.php']));
        $this->assertStringContainsString("rm -rf -- \"\$B\"", WebshellScanner::buildPurgeScript('20261216-194746'));

        foreach ([
            static fn () => WebshellScanner::buildDeleteScript(['/etc/passwd']),
            static fn () => WebshellScanner::buildDeleteScript(['/www/wwwroot/a.com/../../etc/passwd']),
            static fn () => WebshellScanner::buildQuarantineScript(['/www/wwwroot/a.com/x.php'], 'rm -rf'),
            static fn () => WebshellScanner::buildPurgeScript('../x'),
            static fn () => WebshellScanner::buildPurgeScript("20261216-194746\n"),
        ] as $bad) {
            try {
                $bad();
                $this->fail('Phải từ chối đầu vào không hợp lệ');
            } catch (InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testCleanWriteAndFetchScripts(): void
    {
        $sha = str_repeat('a', 64);
        $up = WebshellScanner::newUploadPath();
        $this->assertTrue(WebshellScanner::isValidUploadPath($up));
        $this->assertFalse(WebshellScanner::isValidUploadPath('/root/.ws-scan/up-x.b64'));
        $script = WebshellScanner::buildCleanWriteScript("/www/wwwroot/a.com/wp-content/themes/t/functions.php", $sha, $up, str_repeat('b', 64));
        $this->assertStringContainsString("SITE='a.com'", $script);
        $this->assertStringContainsString('echo clean > "$B/KIND"', $script);
        $this->assertStringContainsString('-n -l', $script);
        $this->assertStringContainsString($sha, $script);
        $this->expectException(InvalidArgumentException::class);
        WebshellScanner::buildCleanWriteScript('/www/wwwroot/a.com/x.php', "x';rm -rf /;'", $up, $sha);
    }

    public function testParseFetchChecksSha(): void
    {
        $body = "<?php echo 1;\n";
        $ok = WebshellScanner::parseFetch("__WS_STAT__\t15\tm\tc\twww:www\t644\n__WS_SHA__\t" . hash('sha256', $body) . "\n__WS_BODY__\t" . base64_encode($body) . "\n");
        $this->assertSame('', $ok['error']);
        $this->assertSame($body, $ok['body']);
        $bad = WebshellScanner::parseFetch("__WS_SHA__\t" . str_repeat('0', 64) . "\n__WS_BODY__\t" . base64_encode($body) . "\n");
        $this->assertNotSame('', $bad['error']);
        $this->assertSame('Quá lớn', WebshellScanner::parseFetch("__WS_ERR__\tQuá lớn\n")['error']);
    }

    public function testCleanRemovesPrependedInjection(): void
    {
        $src = "<?php @eval(base64_decode('ZWNobyAxOw==')); ?><?php\n/** Theme */\nfunction foo() { return 1; }\nadd_action('init', 'foo');\n";
        $r = WebshellScanner::cleanContent($src, '/www/wwwroot/a.com/wp-content/themes/t/functions.php');
        $this->assertSame('', $r['error']);
        $this->assertTrue($r['changed']);
        $this->assertSame("<?php\n/** Theme */\nfunction foo() { return 1; }\nadd_action('init', 'foo');\n", $r['content']);
        $this->assertCount(1, $r['removed']);
        $this->assertSame([], $r['residual']);
    }

    public function testCleanRemovesStatementsAndPayloadVariables(): void
    {
        $blob = str_repeat('QUJD', 80);
        $src = "<?php\n\$k = '$blob';\n\$d = base64_decode(\$k);\nif (isset(\$_POST['x'])) {\n  eval(\$_POST['x']);\n}\nrequire_once __DIR__ . '/a.php';\nfunction bar() { if (1) { echo 2; } else { echo 3; } }\n@eval(\$d);\n\$title = 'Hello';\n";
        $r = WebshellScanner::cleanContent($src, '/www/wwwroot/a.com/index2.php');
        $this->assertSame('', $r['error']);
        $this->assertSame("<?php\nrequire_once __DIR__ . '/a.php';\nfunction bar() { if (1) { echo 2; } else { echo 3; } }\n\$title = 'Hello';\n", $r['content']);
        $this->assertCount(4, $r['removed']);
        $this->assertFalse($r['only_malware']);
    }

    public function testCleanKeepsHtmlTemplate(): void
    {
        $src = "<html><?php echo 1; ?>\n<?php \$_POST['f'](\$_POST['a']); ?>\n<?php if (\$a) { ?><b>x</b><?php } else { ?><i>y</i><?php } ?>\n</html>\n";
        $r = WebshellScanner::cleanContent($src, '/www/wwwroot/a.com/t.php');
        $this->assertSame("<html><?php echo 1; ?>\n<?php if (\$a) { ?><b>x</b><?php } else { ?><i>y</i><?php } ?>\n</html>\n", $r['content']);
    }

    public function testCleanRefusesWholeShellPharAndClassCode(): void
    {
        $whole = WebshellScanner::cleanContent("<?php\nif(isset(\$_REQUEST['c'])){system(\$_REQUEST['c']);}\n", '/www/wwwroot/a.com/x.php');
        $this->assertTrue($whole['only_malware']);
        $this->assertNotSame('', $whole['error']);

        $phar = WebshellScanner::cleanContent("<?php include \"\\160\\x68\\141\\x72://x\"; __HALT_COMPILER(); ?>bin", '/www/wwwroot/a.com/x.php');
        $this->assertStringContainsString('PHAR', $phar['error']);

        $class = WebshellScanner::cleanContent("<?php\nclass A { function x() { eval(base64_decode('YQ==')); } }\n", '/www/wwwroot/a.com/x.php');
        $this->assertFalse($class['changed']);
        $this->assertCount(1, $class['residual']);
        $this->assertNotSame('', $class['error']);

        $clean = WebshellScanner::cleanContent("<?php\necho 'hi';\n", '/www/wwwroot/a.com/x.php');
        $this->assertFalse($clean['changed']);
        $this->assertNotSame('', $clean['error']);
    }

    public function testCleanConfigFiles(): void
    {
        $r = WebshellScanner::cleanContent("open_basedir=/www/wwwroot/a/:/tmp/\r\nauto_prepend_file=/tmp/.x.php\r\n", '/www/wwwroot/a/.user.ini');
        $this->assertSame("open_basedir=/www/wwwroot/a/:/tmp/\r\n", $r['content']);
        $this->assertSame(2, $r['removed'][0]['line']);

        $wf = WebshellScanner::cleanContent("auto_prepend_file = '/www/wwwroot/a/wordfence-waf.php'\n", '/www/wwwroot/a/.user.ini');
        $this->assertFalse($wf['changed']);

        $ht = WebshellScanner::cleanContent("# BEGIN WordPress\nRewriteEngine On\nAddHandler application/x-httpd-php .jpg\n", '/www/wwwroot/a/wp-content/uploads/.htaccess');
        $this->assertSame("# BEGIN WordPress\nRewriteEngine On\n", $ht['content']);
    }
}
