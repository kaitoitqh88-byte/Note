<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../SiteDecommissioner.php';

final class SiteDecommissionerTest extends TestCase
{
    public function testNormalizeAndParseDomains(): void
    {
        $this->assertSame('example.com', SiteDecommissioner::normalizeDomain('https://WWW.Example.com/path?q=1'));
        $this->assertSame('sub.example.com', SiteDecommissioner::normalizeDomain('sub.example.com.'));
        $this->assertSame('', SiteDecommissioner::normalizeDomain('not a domain'));
        $this->assertSame('', SiteDecommissioner::normalizeDomain('localhost'));
        if (function_exists('idn_to_ascii')) {
            $this->assertMatchesRegularExpression('/^xn--[a-z0-9-]+\.vn$/', SiteDecommissioner::normalizeDomain('ngày-hừng.vn'));
        }

        $parsed = SiteDecommissioner::parseDomainList("example.com\nwww.example.com, b.net;  ???\n\n");
        $this->assertSame(['example.com', 'b.net'], $parsed['domains']);
        $this->assertSame(['???'], $parsed['invalid']);
    }

    public function testProtectedDomains(): void
    {
        $list = SiteDecommissioner::protectedDomains('foo.com, bad entry');
        $this->assertContains('8kbetz.co', $list);
        $this->assertContains('foo.com', $list);
        $this->assertTrue(SiteDecommissioner::isProtected('8kbetz.co', $list));
        $this->assertTrue(SiteDecommissioner::isProtected('m.8kbetz.co', $list));
        $this->assertFalse(SiteDecommissioner::isProtected('x8kbetz.co', $list));
    }

    public function testRedirectRuleOwnership(): void
    {
        $hostRule = ['expression' => '(http.host eq "a.com") or (http.host eq "www.a.com")'];
        $uriRule = ['expression' => '(http.request.full_uri eq "https://www.a.com/")'];
        $subRule = ['expression' => '(http.host eq "shop.a.com")'];
        $allRule = ['expression' => 'true'];
        $pathRule = ['expression' => '(http.request.uri.path eq "/index.html")'];

        $this->assertTrue(SiteDecommissioner::redirectRuleTargetsDomain($hostRule, 'a.com', 'a.com'));
        $this->assertTrue(SiteDecommissioner::redirectRuleTargetsDomain($uriRule, 'a.com', 'a.com'));
        $this->assertFalse(SiteDecommissioner::redirectRuleTargetsDomain($subRule, 'a.com', 'a.com'));
        $this->assertTrue(SiteDecommissioner::redirectRuleTargetsDomain($subRule, 'shop.a.com', 'a.com'));
        $this->assertTrue(SiteDecommissioner::redirectRuleTargetsDomain($allRule, 'a.com', 'a.com'));
        $this->assertFalse(SiteDecommissioner::redirectRuleTargetsDomain($allRule, 'shop.a.com', 'a.com'));
        $this->assertTrue(SiteDecommissioner::redirectRuleTargetsDomain($pathRule, 'a.com', 'a.com'));
        $this->assertFalse(SiteDecommissioner::redirectRuleTargetsDomain($hostRule, 'shop.a.com', 'a.com'));
    }

    public function testPageRuleOwnership(): void
    {
        $rule = static function (string $target, string $action = 'forwarding_url'): array {
            return [
                'id' => 'p1',
                'targets' => [['target' => 'url', 'constraint' => ['operator' => 'matches', 'value' => $target]]],
                'actions' => [['id' => $action, 'value' => ['url' => 'https://new.com/$1', 'status_code' => 301]]],
            ];
        };
        $this->assertTrue(SiteDecommissioner::pageRuleTargetsDomain($rule('*a.com/*'), 'a.com'));
        $this->assertTrue(SiteDecommissioner::pageRuleTargetsDomain($rule('http*://www.a.com/*'), 'a.com'));
        $this->assertTrue(SiteDecommissioner::pageRuleTargetsDomain($rule('*.a.com/*'), 'a.com'));
        $this->assertFalse(SiteDecommissioner::pageRuleTargetsDomain($rule('shop.a.com/*'), 'a.com'));
        $this->assertFalse(SiteDecommissioner::pageRuleTargetsDomain($rule('a.com/*', 'cache_level'), 'a.com'));
        $this->assertSame('*a.com/* → https://new.com/$1', SiteDecommissioner::pageRuleTarget($rule('*a.com/*')));
    }

    public function testPlanRedirectsKeepsOtherRules(): void
    {
        $rulesets = [
            [
                'id' => 'rs1', 'name' => 'default', 'phase' => 'http_request_dynamic_redirect',
                'rules' => [
                    ['id' => 'r1', 'description' => 'a.com → b.com', 'expression' => '(http.host eq "a.com")'],
                    ['id' => 'r2', 'description' => 'shop', 'expression' => '(http.host eq "shop.a.com")'],
                ],
            ],
            [
                'id' => 'rs2', 'name' => 'second', 'phase' => 'http_request_dynamic_redirect',
                'rules' => [['id' => 'r3', 'expression' => '(http.host eq "www.a.com")',
                    'action_parameters' => ['from_value' => ['target_url' => ['value' => 'https://b.com']]]]],
            ],
            ['id' => 'waf', 'phase' => 'http_request_firewall_custom', 'rules' => [['expression' => '(http.host eq "a.com")']]],
        ];
        $pageRules = [
            ['id' => 'p1', 'targets' => [['constraint' => ['value' => 'a.com/*']]], 'actions' => [['id' => 'forwarding_url', 'value' => ['url' => 'https://b.com']]]],
            ['id' => 'p2', 'targets' => [['constraint' => ['value' => 'c.a.com/*']]], 'actions' => [['id' => 'forwarding_url', 'value' => ['url' => 'https://b.com']]]],
        ];
        $plan = SiteDecommissioner::planRedirects('a.com', 'a.com', $rulesets, $pageRules);

        $this->assertSame(3, $plan['count']);
        $this->assertCount(2, $plan['rulesets']);
        $this->assertSame('update', $plan['rulesets'][0]['action']);
        $this->assertSame(['a.com → b.com'], $plan['rulesets'][0]['remove']);
        $this->assertSame('r2', $plan['rulesets'][0]['keep'][0]['id']);
        $this->assertSame('delete', $plan['rulesets'][1]['action']);
        $this->assertStringContainsString('→ https://b.com', $plan['rulesets'][1]['remove'][0]);
        $this->assertSame([['id' => 'p1', 'label' => 'a.com/* → https://b.com']], $plan['page_rules']);

        $none = SiteDecommissioner::planRedirects('x.a.com', 'a.com', $rulesets, $pageRules);
        $this->assertSame(0, $none['count']);
    }

    public function testPlanDns(): void
    {
        $records = [
            ['id' => '1', 'type' => 'A', 'name' => 'a.com', 'content' => '1.2.3.4'],
            ['id' => '2', 'type' => 'CNAME', 'name' => 'www.a.com', 'content' => 'a.com'],
            ['id' => '3', 'type' => 'A', 'name' => 'shop.a.com', 'content' => '5.6.7.8'],
            ['id' => '4', 'type' => 'TXT', 'name' => 'xa.com', 'content' => 'other zone name lookalike'],
        ];
        $apex = SiteDecommissioner::planDns('a.com', 'a.com', $records, 'records');
        $this->assertSame('records', $apex['mode']);
        $this->assertSame(['1', '2', '3'], array_column($apex['records'], 'id'));

        $zone = SiteDecommissioner::planDns('a.com', 'a.com', $records, 'zone');
        $this->assertSame('zone', $zone['mode']);

        $sub = SiteDecommissioner::planDns('shop.a.com', 'a.com', $records, 'zone');
        $this->assertSame('records', $sub['mode']);
        $this->assertSame(['3'], array_column($sub['records'], 'id'));
        $this->assertNotSame('', $sub['note']);

        $this->assertSame(['1.2.3.4'], SiteDecommissioner::originIps('a.com', $records));
        $this->assertSame([1], SiteDecommissioner::vpsIndexesByIp(['1.2.3.4'], [['ip' => '9.9.9.9'], ['ip' => '1.2.3.4']]));
    }

    public function testPanelConfigAndResponses(): void
    {
        $this->assertSame(
            ['url' => 'https://1.2.3.4:7800', 'key' => 'k', 'ip' => '1.2.3.4'],
            SiteDecommissioner::panelConfig(['ip' => '1.2.3.4', 'info' => 'https://1.2.3.4:7800/v2/', 'aapanel_keyapi' => 'k'])
        );
        $this->assertSame('http://1.2.3.4:8888', SiteDecommissioner::panelConfig(['ip' => '1.2.3.4'])['url']);
        $this->assertSame('https://1.2.3.4:20717', SiteDecommissioner::panelConfig(['ip' => '1.2.3.4', 'info' => 'https://1.2.3.4:20717/9c80b0e1'])['url']);
        $this->assertSame('', SiteDecommissioner::panelConfig(['info' => 'not a url'])['url']);

        $this->assertSame([['id' => 1]], SiteDecommissioner::extractRows(['data' => [['id' => 1]], 'page' => '<a>']));
        $this->assertSame([['id' => 2]], SiteDecommissioner::extractRows(['status' => 0, 'message' => ['data' => [['id' => 2]]]]));
        $this->assertSame([], SiteDecommissioner::extractRows(null));

        $this->assertSame('nope', SiteDecommissioner::aaPanelMessage(['status' => 0, 'message' => ['msg' => 'nope']], 'x'));
    }

    public function testDomainOwnerAndSharedDomains(): void
    {
        $domains = [
            ['id' => 1, 'pid' => 5, 'name' => 'a.com'],
            ['id' => 2, 'pid' => 5, 'name' => 'www.a.com'],
            ['id' => 3, 'pid' => 6, 'name' => 'main.net'],
            ['id' => 4, 'pid' => 6, 'name' => 'Alias.org'],
        ];
        $this->assertSame(5, SiteDecommissioner::domainOwnerId('a.com', $domains));
        $this->assertSame(6, SiteDecommissioner::domainOwnerId('alias.org', $domains));
        $this->assertNull(SiteDecommissioner::domainOwnerId('none.com', $domains));
        $this->assertSame(['a.com', 'www.a.com'], SiteDecommissioner::hostVariants('a.com'));
        if (function_exists('idn_to_utf8')) {
            $this->assertCount(4, SiteDecommissioner::hostVariants(SiteDecommissioner::normalizeDomain('ngày-hừng.vn')));
        }

        $alias = ['id' => 6, 'name' => 'main.net', 'path' => '/www/wwwroot/main.net'];
        $hosts = SiteDecommissioner::siteHosts($alias, $domains);
        $this->assertSame(['main.net', 'alias.org'], $hosts);
        $this->assertSame(['main.net'], SiteDecommissioner::foreignHosts('alias.org', $hosts, ['alias.org']));
        $this->assertSame([], SiteDecommissioner::foreignHosts('alias.org', $hosts, ['alias.org', 'main.net']));
        $this->assertSame([], SiteDecommissioner::foreignHosts('a.com', SiteDecommissioner::siteHosts(['id' => 5, 'name' => 'a.com'], $domains), ['a.com']));

        $dbs = SiteDecommissioner::siteDatabases(5, [
            ['id' => 9, 'pid' => 5, 'name' => 'a_com', 'username' => 'a_com', 'password' => 'p'],
            ['id' => 10, 'pid' => 6, 'name' => 'main', 'username' => 'main', 'password' => 'q'],
            ['id' => 11, 'pid' => 0, 'name' => 'orphan'],
        ]);
        $this->assertSame([['id' => 9, 'name' => 'a_com', 'username' => 'a_com', 'password' => 'p']], $dbs);
        $this->assertSame([], SiteDecommissioner::siteDatabases(0, [['pid' => 0, 'name' => 'x']]));
    }

    public function testSourceBlockers(): void
    {
        $inspect = [
            'found' => true,
            'site' => ['id' => 11, 'name' => 'a.com', 'path' => '/www/wwwroot/a.com', 'project_type' => 'WP2', 'parent_id' => 0],
            'domains' => [['pid' => 11, 'name' => 'a.com'], ['pid' => 11, 'name' => 'www.a.com']],
            'databases' => [['pid' => 11, 'name' => 'sql_a', 'username' => 'sql_a', 'password' => 'x']],
            'subsites' => [],
        ];
        $this->assertSame([], SiteDecommissioner::sourceBlockers($inspect, 'a.com', ['a.com']));

        $shared = $inspect;
        $shared['domains'][] = ['pid' => 11, 'name' => 'b.net'];
        $this->assertCount(1, SiteDecommissioner::sourceBlockers($shared, 'a.com', ['a.com']));
        $this->assertSame([], SiteDecommissioner::sourceBlockers($shared, 'a.com', ['a.com', 'b.net']));

        $child = $inspect;
        $child['site']['parent_id'] = 3;
        $child['subsites'] = ['a.com/blog'];
        $child['site']['path'] = '/home/a.com';
        $child['databases'][0]['name'] = 'bad name';
        $this->assertCount(4, SiteDecommissioner::sourceBlockers($child, 'a.com', ['a.com']));
    }

    public function testInspectAndDeleteScripts(): void
    {
        $inspect = SiteDecommissioner::buildInspectScript('a.com');
        $this->assertStringContainsString('PY=/www/server/panel/pyenv/bin/python3', $inspect);
        $this->assertStringContainsString("'" . base64_encode('["a.com","www.a.com"]') . "'", $inspect);
        $this->assertStringContainsString('mode=ro', $inspect);
        $this->assertStringNotContainsString('DeleteSite', $inspect);

        $delete = SiteDecommissioner::buildDeleteScript(['id' => 11, 'name' => 'a.com', 'path' => '/www/wwwroot/a.com'], 'move');
        $argOf = static function (string $script): array {
            preg_match("/ - '([A-Za-z0-9+\\/=]+)' <</", $script, $m);

            return (array) json_decode((string) base64_decode($m[1] ?? ''), true);
        };
        $this->assertSame(['id' => 11, 'name' => 'a.com', 'path' => '/www/wwwroot/a.com', 'path_flag' => '0'], $argOf($delete));
        $this->assertStringContainsString('delete_wp_site', $delete);
        $this->assertSame('1', $argOf(SiteDecommissioner::buildDeleteScript(['id' => 11, 'name' => 'a.com', 'path' => '/www/wwwroot/a.com'], 'archive'))['path_flag']);

        foreach ([['id' => 0, 'name' => 'a.com', 'path' => '/www/wwwroot/a.com'], ['id' => 1, 'name' => 'a.com', 'path' => '/www/wwwroot']] as $bad) {
            try {
                SiteDecommissioner::buildDeleteScript($bad, 'archive');
                $this->fail('Expected rejection');
            } catch (InvalidArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        SiteDecommissioner::buildInspectScript('a.com; rm -rf /');
    }

    public function testParseMarkerJson(): void
    {
        $this->assertSame(['found' => false], SiteDecommissioner::parseMarkerJson("noise\n__SD_JSON__{\"found\":false}\n"));
        $this->assertSame(['deleted' => true], SiteDecommissioner::parseMarkerJson("__SD_JSON__{\"x\":1}\n__SD_JSON__{\"deleted\":true}"));
        $this->assertArrayHasKey('error', SiteDecommissioner::parseMarkerJson('Traceback (most recent call last)'));
        $this->assertArrayHasKey('error', SiteDecommissioner::parseMarkerJson('__SD_JSON__{broken'));
    }

    public function testSafePathAndPayload(): void
    {
        $this->assertTrue(SiteDecommissioner::isSafeSitePath('/www/wwwroot/a.com'));
        $this->assertTrue(SiteDecommissioner::isSafeSitePath('/www/wwwroot/a.com/public/'));
        $this->assertFalse(SiteDecommissioner::isSafeSitePath('/www/wwwroot'));
        $this->assertFalse(SiteDecommissioner::isSafeSitePath('/www/wwwroot/'));
        $this->assertFalse(SiteDecommissioner::isSafeSitePath('/www/wwwroot/../etc'));
        $this->assertFalse(SiteDecommissioner::isSafeSitePath('/www/wwwroot/a com'));
        $this->assertFalse(SiteDecommissioner::isSafeSitePath('/home/a.com'));


        $plan = ['steps' => ['redirect' => ['status' => 'ready'], 'source' => ['status' => 'blocked'], 'dns' => ['status' => 'ready']]];
        $this->assertSame(['redirect', 'dns'], SiteDecommissioner::runnableSteps($plan));
    }

    public function testBackupScript(): void
    {
        $script = SiteDecommissioner::buildBackupScript('/www/wwwroot/a.com/', 'a.com', 'archive',
            [['name' => 'a_com', 'username' => 'a_com', 'password' => "p'w\$x"]], '20261217-101500');
        $this->assertStringContainsString("SRC='/www/wwwroot/a.com'", $script);
        $this->assertStringContainsString("DEST='/www/backup/site_decommission/a.com-20261217-101500'", $script);
        $this->assertStringContainsString("dump_db 'a_com' 'a_com' 'p'\\''w\$x'", $script);
        $this->assertStringNotContainsString('__', $script);

        $move = SiteDecommissioner::buildBackupScript('/www/wwwroot/a.com', 'a.com', 'move', [], '20261217-101500');
        $this->assertStringContainsString("DEST='/www/pending_delete/a.com-20261217-101500'", $move);
        $this->assertStringContainsString("MODE='move'", $move);

        foreach ([
            ['/etc', 'archive', [], '20261217-101500'],
            ['/www/wwwroot/a.com', 'delete', [], '20261217-101500'],
            ['/www/wwwroot/a.com', 'archive', [], 'now; rm -rf /'],
            ['/www/wwwroot/a.com', 'archive', [['name' => 'x;rm', 'username' => 'u']], '20261217-101500'],
        ] as [$path, $mode, $dbs, $stamp]) {
            try {
                SiteDecommissioner::buildBackupScript($path, 'a.com', $mode, $dbs, $stamp);
                $this->fail('Expected rejection for ' . $path . ' ' . $mode . ' ' . $stamp);
            } catch (InvalidArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testBackupScriptRunsInBash(): void
    {
        $bash = $this->findBash();
        if ($bash === null) {
            $this->markTestSkipped('Không có bash để chạy thử script.');
        }
        $root = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/sd-test-' . bin2hex(random_bytes(4));
        $site = $root . '/www/wwwroot/a.com';
        mkdir($site, 0777, true);
        file_put_contents($site . '/index.php', '<?php echo 1;');
        $script = SiteDecommissioner::buildBackupScript('/www/wwwroot/a.com', 'a.com', 'archive', [], '20261217-101500');
        // Chuyển các đường dẫn tuyệt đối sang thư mục tạm để chạy thử an toàn.
        // Git Bash trên Windows: C:/x => /c/x (tar coi "C:" là máy chủ từ xa).
        $bashRoot = (string) preg_replace_callback('#^([A-Za-z]):/#', static function (array $m): string {
            return '/' . strtolower($m[1]) . '/';
        }, $root);
        $script = str_replace(["'/www/wwwroot/", "'/www/backup/"], ["'" . $bashRoot . '/www/wwwroot/', "'" . $bashRoot . '/www/backup/'], $script);
        $file = $root . '/backup.sh';
        file_put_contents($file, $script);
        $output = $this->runBash($bash, $file);
        $result = SiteDecommissioner::parseBackupOutput($output);
        $this->assertTrue($result['done'], $output);
        $this->assertSame('', $result['error'], $output);
        $this->assertSame('archive', $result['site']['mode'] ?? null, $output);
        $this->assertGreaterThan(0, $result['site']['size']);
        $this->assertTrue(SiteDecommissioner::backupIsComplete($result, 0));
        $this->assertFileExists($root . '/www/backup/site_decommission/a.com-20261217-101500/site.tar.gz');

        // Chạy lại cùng mốc thời gian: không được ghi đè bản sao lưu cũ.
        $again = SiteDecommissioner::parseBackupOutput($this->runBash($bash, $file));
        $this->assertStringContainsString('đã tồn tại', $again['error']);
        $this->assertFalse(SiteDecommissioner::backupIsComplete($again, 0));

        // Chế độ chuyển thư mục: site biến khỏi wwwroot, nằm trong pending_delete/<site>-<giờ>/files.
        $move = SiteDecommissioner::buildBackupScript('/www/wwwroot/a.com', 'a.com', 'move', [], '20261217-101600');
        $move = str_replace(["'/www/wwwroot/", "'/www/pending_delete/"], ["'" . $bashRoot . '/www/wwwroot/', "'" . $bashRoot . '/www/pending_delete/'], $move);
        file_put_contents($file, $move);
        $moved = SiteDecommissioner::parseBackupOutput($this->runBash($bash, $file));
        $this->assertTrue(SiteDecommissioner::backupIsComplete($moved, 0), json_encode($moved));
        $this->assertSame('move', $moved['site']['mode']);
        $this->assertDirectoryDoesNotExist($site);
        $this->assertFileExists($root . '/www/pending_delete/a.com-20261217-101600/files/index.php');
        $this->removeTree($root);
    }

    public function testParseBackupOutput(): void
    {
        $ok = SiteDecommissioner::parseBackupOutput(implode("\n", [
            "SITE\tarchive\t/www/backup/site_decommission/a.com-1/site.tar.gz\t2048",
            "DB\ta_com\t/www/backup/site_decommission/a.com-1/db-a_com.sql.gz\t512",
            "DEST\t/www/backup/site_decommission/a.com-1",
            'DONE',
        ]));
        $this->assertTrue(SiteDecommissioner::backupIsComplete($ok, 1));
        $this->assertFalse(SiteDecommissioner::backupIsComplete($ok, 2));
        $this->assertSame('/www/backup/site_decommission/a.com-1', $ok['dest']);

        $dbFail = SiteDecommissioner::parseBackupOutput("NOSRC\t/www/wwwroot/a.com\nDBERR\ta_com\tAccess denied\nDONE");
        $this->assertTrue($dbFail['missing_source']);
        $this->assertSame(['a_com: Access denied'], $dbFail['db_errors']);
        $this->assertFalse(SiteDecommissioner::backupIsComplete($dbFail, 1));

        $cut = SiteDecommissioner::parseBackupOutput("SITE\tarchive\t/x\t1");
        $this->assertNotSame('', $cut['error']);
        $this->assertFalse(SiteDecommissioner::backupIsComplete($cut, 0));

        $missingOnly = SiteDecommissioner::parseBackupOutput("NOSRC\t/www/wwwroot/a.com\nDONE");
        $this->assertTrue(SiteDecommissioner::backupIsComplete($missingOnly, 0));
    }

    public function testFolderPathsAndCandidates(): void
    {
        $this->assertSame(['redirect', 'source', 'folder', 'dns'], SiteDecommissioner::STEPS);
        $this->assertTrue(SiteDecommissioner::isSafeFolderPath('/www/wwwroot/a.com'));
        foreach (['/www/wwwroot', '/www/wwwroot/', '/www/wwwroot/a.com/public', '/www/wwwroot/..', '/www/wwwroot/.hidden',
                     '/www/wwwroot/default', '/www/wwwroot/phpmyadmin', '/www/wwwroot/a b', '/etc/a.com', '/www/wwwroot/a..b'] as $bad) {
            $this->assertFalse(SiteDecommissioner::isSafeFolderPath($bad), $bad);
        }
        $this->assertSame(['/www/wwwroot/a.com', '/www/wwwroot/www.a.com'], SiteDecommissioner::folderCandidates('a.com'));
        $this->assertSame(['/www/wwwroot/a.com', '/www/wwwroot/www.a.com', '/www/wwwroot/a_site'],
            SiteDecommissioner::folderCandidates('a.com', '/www/wwwroot/a_site/public'));
        $this->assertSame(['a.com', 'b.net'], SiteDecommissioner::requestedHosts(['a.com', 'b.net']));

        $script = SiteDecommissioner::buildFolderInspectScript(['/www/wwwroot/a.com'], ['a.com']);
        preg_match("/\"\\\$PY\" - '([^']+)'/", $script, $m);
        $this->assertSame(['paths' => ['/www/wwwroot/a.com'], 'requested' => ['a.com']], json_decode(base64_decode($m[1]), true));
        $this->expectException(InvalidArgumentException::class);
        SiteDecommissioner::buildFolderInspectScript(['/www/wwwroot/a.com/../../etc'], ['a.com']);
    }

    public function testFolderBlockers(): void
    {
        $base = ['path' => '/www/wwwroot/a.com', 'exists' => true, 'is_dir' => true, 'is_link' => false, 'sites' => [], 'vhosts' => []];
        $this->assertSame([], SiteDecommissioner::folderBlockers($base, '', true));

        // Thuộc site đang gỡ: xem trước thì cho phép, lúc chạy thì chặn (phải chạy Xoá source trước).
        $ours = $base + [];
        $ours['sites'] = [['id' => 3, 'name' => 'a.com', 'ours' => true]];
        $ours['vhosts'] = [['conf' => '/www/server/panel/vhost/nginx/a.com.conf', 'ours' => true]];
        $this->assertSame([], SiteDecommissioner::folderBlockers($ours, '', false));
        $atRun = SiteDecommissioner::folderBlockers($ours, '', true);
        $this->assertCount(2, $atRun);
        $this->assertStringContainsString('chạy bước Xoá source trước', $atRun[0]);

        // Site / cấu hình của domain khác dùng thư mục: luôn chặn.
        $other = $base;
        $other['sites'] = [['id' => 9, 'name' => 'other.net', 'ours' => false]];
        $other['vhosts'] = [['conf' => '/www/server/panel/vhost/nginx/other.net.conf', 'ours' => false]];
        $reasons = SiteDecommissioner::folderBlockers($other, '', false);
        $this->assertStringContainsString('other.net', $reasons[0]);
        $this->assertStringContainsString('other.net.conf', $reasons[1]);

        $this->assertNotSame([], SiteDecommissioner::folderBlockers(['is_link' => true] + $base, '', false));
        $this->assertNotSame([], SiteDecommissioner::folderBlockers(['is_dir' => false] + $base, '', false));
        $this->assertNotSame([], SiteDecommissioner::folderBlockers($base, 'database is locked', false));
        $this->assertNotSame([], SiteDecommissioner::folderBlockers(['path' => '/www/wwwroot'] + $base, '', false));

        $plan = ['steps' => ['folder' => ['status' => 'ready'], 'source' => ['status' => 'nothing'], 'dns' => ['status' => 'ready']]];
        $this->assertSame(['folder', 'dns'], SiteDecommissioner::runnableSteps($plan));
    }

    public function testFolderDeleteScript(): void
    {
        $script = SiteDecommissioner::buildFolderDeleteScript('/www/wwwroot/a.com', 'archive', '20261219-101500');
        $this->assertStringContainsString("SRC='/www/wwwroot/a.com'", $script);
        $this->assertStringContainsString("DEST='/www/backup/site_decommission/a.com_dir-20261219-101500'", $script);
        $this->assertStringContainsString('rm -rf --one-file-system -- "$SRC"', $script);
        $this->assertStringNotContainsString('__', $script);
        $move = SiteDecommissioner::buildFolderDeleteScript('/www/wwwroot/a.com', 'move', '20261219-101500');
        $this->assertStringContainsString("DEST='/www/pending_delete/a.com_dir-20261219-101500'", $move);
        foreach ([['/www/wwwroot', 'archive', '20261219-101500'], ['/www/wwwroot/a.com/x', 'archive', '20261219-101500'],
                     ['/www/wwwroot/a.com', 'rm', '20261219-101500'], ['/www/wwwroot/a.com', 'archive', '1; rm -rf /']] as [$path, $mode, $stamp]) {
            try {
                SiteDecommissioner::buildFolderDeleteScript($path, $mode, $stamp);
                $this->fail('Expected rejection for ' . $path . ' ' . $mode . ' ' . $stamp);
            } catch (InvalidArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }

        $ok = SiteDecommissioner::parseFolderDeleteOutput("BACKUP\tarchive\t/www/backup/x/folder.tar.gz\t100\nREMOVED\t/www/wwwroot/a.com\nDONE");
        $this->assertSame('', $ok['error']);
        $this->assertTrue($ok['removed']);
        $this->assertSame(100, $ok['backup']['size']);
        $this->assertTrue(SiteDecommissioner::parseFolderDeleteOutput("GONE\t/www/wwwroot/a.com\nDONE")['gone']);
        $this->assertNotSame('', SiteDecommissioner::parseFolderDeleteOutput("BACKUP\tarchive\t/x\t1")['error']);
    }

    public function testFolderDeleteScriptRunsInBash(): void
    {
        $bash = $this->findBash();
        if ($bash === null) {
            $this->markTestSkipped('Không có bash để chạy thử script.');
        }
        $root = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/sd-folder-' . bin2hex(random_bytes(4));
        $dir = $root . '/www/wwwroot/a.com';
        mkdir($dir . '/wp-content', 0777, true);
        file_put_contents($dir . '/index.php', '<?php echo 1;');
        file_put_contents($dir . '/wp-content/x.txt', str_repeat('x', 1000));
        mkdir($root . '/www/wwwroot/keep.net', 0777, true);
        $bashRoot = (string) preg_replace_callback('#^([A-Za-z]):/#', static function (array $m): string {
            return '/' . strtolower($m[1]) . '/';
        }, $root);
        $localize = static function (string $script) use ($bashRoot): string {
            return str_replace(["'/www/wwwroot", "'/www/backup/", "'/www/pending_delete/"],
                ["'" . $bashRoot . '/www/wwwroot', "'" . $bashRoot . '/www/backup/', "'" . $bashRoot . '/www/pending_delete/'], $script);
        };
        $file = $root . '/folder.sh';

        // Nén rồi xoá: thư mục biến mất, bản nén có trong backup, thư mục khác không bị đụng.
        file_put_contents($file, $localize(SiteDecommissioner::buildFolderDeleteScript('/www/wwwroot/a.com', 'archive', '20261219-101500')));
        $output = $this->runBash($bash, $file);
        $result = SiteDecommissioner::parseFolderDeleteOutput($output);
        $this->assertSame('', $result['error'], $output);
        $this->assertTrue($result['removed'], $output);
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertDirectoryExists($root . '/www/wwwroot/keep.net');
        $this->assertFileExists($root . '/www/backup/site_decommission/a.com_dir-20261219-101500/folder.tar.gz');

        // Chạy lại: thư mục không còn => GONE, không lỗi.
        $this->assertTrue(SiteDecommissioner::parseFolderDeleteOutput($this->runBash($bash, $file))['gone']);

        // Chế độ chuyển thư mục.
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/index.php', '<?php echo 2;');
        file_put_contents($file, $localize(SiteDecommissioner::buildFolderDeleteScript('/www/wwwroot/a.com', 'move', '20261219-101600')));
        $moved = SiteDecommissioner::parseFolderDeleteOutput($this->runBash($bash, $file));
        $this->assertSame('', $moved['error']);
        $this->assertSame('move', $moved['backup']['mode']);
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertFileExists($root . '/www/pending_delete/a.com_dir-20261219-101600/files/index.php');
        $this->removeTree($root);
    }

    /** Chạy bash trực tiếp (không qua cmd.exe/sh). */
    private function runBash(string $bash, string $file): string
    {
        $process = proc_open([$bash, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return '';
        }
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $output;
    }

    private function findBash(): ?string
    {
        foreach (['C:/Program Files/Git/bin/bash.exe', '/bin/bash', '/usr/bin/bash'] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function removeTree(string $dir): void
    {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
