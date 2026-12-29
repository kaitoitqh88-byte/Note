<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../SiteMonitor.php';

final class SiteMonitorTest extends TestCase
{
    private const NOW = 1800000000;

    private function response(array $over = []): array
    {
        return $over + ['errno' => 0, 'error' => '', 'code' => 200, 'ms' => 100, 'size' => 500, 'location' => '', 'loop' => false, 'challenge' => false];
    }

    private function result(string $state): array
    {
        return ['state' => $state, 'reason' => $state, 'code' => 0, 'ms' => 1];
    }

    public function testParseList(): void
    {
        $sites = SiteMonitor::parseList(implode("\n", [
            '{"name":"A.com","status":"1","domains":["a.com","www.a.com"]}',
            '{"name":"my_site","status":"0","domains":["*.b.com","b.com"]}',
            '{"name":"localhost","status":"1","domains":["10.0.0.1"]}',
            '__SM_DONE__',
        ]));
        $this->assertSame(['a.com', 'b.com'], array_column($sites, 'domain'));
        $this->assertSame([true, false], array_column($sites, 'enabled'));
        $this->expectException(RuntimeException::class);
        SiteMonitor::parseList('{"name":"a.com"}');
    }

    /** @dataProvider classifyCases */
    public function testClassify(array $response, string $state): void
    {
        $this->assertSame($state, SiteMonitor::classify($this->response($response))['state']);
    }

    public static function classifyCases(): array
    {
        return [
            [[], 'up'],
            [['size' => 0], 'down'],
            [['code' => 301, 'location' => 'https://other.com/'], 'redirect'],
            [['code' => 301, 'location' => 'https://a.com/', 'loop' => true], 'down'],
            [['code' => 404], 'down'],
            [['code' => 500], 'down'],
            [['code' => 522], 'down'],
            [['code' => 403], 'blocked'],
            [['code' => 503, 'challenge' => true], 'blocked'],
            [['errno' => 6, 'error' => 'Could not resolve host: a.com'], 'dns'],
            [['errno' => 28, 'error' => 'Resolving timed out after 10007 milliseconds'], 'dns'],
            [['errno' => 28, 'error' => 'Could not resolve host: a.com'], 'dns'],
            [['errno' => 28, 'error' => 'Connection timed out'], 'down'],
            [['errno' => 60, 'error' => 'expired'], 'down'],
        ];
    }

    public function testCombineUsesOriginToExplain(): void
    {
        $challenge = $this->response(['code' => 403, 'challenge' => true]);
        $this->assertSame('up', SiteMonitor::combine($challenge, $this->response())['state']);
        $this->assertSame('down', SiteMonitor::combine($challenge, $this->response(['code' => 500]))['state']);
        $this->assertSame('blocked', SiteMonitor::combine($challenge, $this->response(['errno' => 7]))['state']);
        $cf = SiteMonitor::combine($this->response(['code' => 522]), $this->response());
        $this->assertSame('down', $cf['state']);
        $this->assertStringContainsString('VPS vẫn chạy', $cf['reason']);
    }

    public function testSameSite(): void
    {
        $this->assertTrue(SiteMonitor::sameSite('http://a.com/', 'https://www.a.com/x'));
        $this->assertFalse(SiteMonitor::sameSite('http://a.com/', 'https://b.com/'));
    }

    public function testApplyResultLifecycle(): void
    {
        $row = ['state' => 'new', 'fails' => 0, 'fail_start' => 0, 'confirmed' => '', 'since' => 0];
        $events = [];
        foreach (['up', 'down', 'up', 'down', 'dns', 'down', 'up'] as $i => $state) {
            [$events[], $row] = SiteMonitor::applyResult($row, $this->result($state), 2, self::NOW + $i * 300);
        }
        // Lỗi một lượt rồi hết: không báo. Lỗi 2 lượt liền: báo một lần, rồi báo chạy lại.
        $this->assertSame([null, null, null, null, 'down', null, 'recover'], $events);
        $this->assertSame(self::NOW + 900, $row['fail_start']);
    }

    public function testBrokenFromTheStartIsNotAnAlert(): void
    {
        $row = ['state' => 'new', 'confirmed' => ''];
        [, $row] = SiteMonitor::applyResult($row, $this->result('down'), 2, self::NOW);
        [$event] = SiteMonitor::applyResult($row, $this->result('down'), 2, self::NOW + 300);
        $this->assertSame('baseline', $event);
    }

    public function testOnlyADifferentErrorIsReportedAgain(): void
    {
        // Đang lỗi từ trước khi có cột err: ghi nhận lỗi hiện tại, không báo.
        $row = ['state' => 'down', 'fails' => 9, 'confirmed' => 'bad', 'err' => '', 'err_next' => '', 'err_count' => 0];
        $events = [];
        foreach ([522, 522, 500, 522, 500, 500, 500, 0, 0] as $i => $code) {
            $result = $code > 0 ? ['state' => 'down', 'reason' => 'HTTP ' . $code, 'code' => $code, 'ms' => 1] : $this->result('dns');
            [$events[], $row] = SiteMonitor::applyResult($row, $result, 2, self::NOW + $i * 300);
        }
        $this->assertSame([null, null, null, null, null, 'change', null, null, 'change'], $events);
        $this->assertSame('[MẤT DNS]', $row['err']);
        [$event, $row] = SiteMonitor::applyResult($row, $this->result('up'), 2, self::NOW);
        $this->assertSame(['recover', ''], [$event, $row['err']]);
    }

    public function testNxdomainNeedsACleanAnswer(): void
    {
        $this->assertTrue(SiteMonitor::isNxdomain(200, '{"Status":3}'));
        foreach ([[200, '{"Status":0}'], [200, '{"Status":2}'], [200, ''], [500, '{"Status":3}'], [0, ''], [200, '{"Status":3,"Answer":[{"data":"x"}]}']] as [$code, $body]) {
            $this->assertFalse(SiteMonitor::isNxdomain($code, $body));
        }
    }

    public function testCleanupCandidatesAndQuota(): void
    {
        $dir = sys_get_temp_dir() . '/sm_test_' . bin2hex(random_bytes(6));
        $db = SiteMonitor::openDb($dir);
        try {
            $config = SiteMonitor::normalizeConfig(['ignore' => ['keep.com']]);
            $this->assertFalse($config['autodelete']);
            $old = self::NOW - 4 * 86400;
            $rows = [
                // domain => [state, confirmed, since, fails, checked, enabled]
                'gone.com' => ['dns', 'bad', $old, 900, self::NOW, 1],
                'keep.com' => ['dns', 'bad', $old, 900, self::NOW, 1],
                'down.com' => ['down', 'bad', $old, 900, self::NOW, 1],
                'recent.com' => ['dns', 'bad', self::NOW - 86400, 900, self::NOW, 1],
                'fewchecks.com' => ['dns', 'bad', $old, 5, self::NOW, 1],
                'stale.com' => ['dns', 'bad', $old, 900, self::NOW - 7200, 1],
                'stopped.com' => ['dns', 'bad', $old, 900, self::NOW, 0],
            ];
            foreach ($rows as $domain => $r) {
                $db->prepare('INSERT INTO sites (ip, domain, state, confirmed, since, fails, checked, enabled) VALUES ("1.1.1.1", ?, ?, ?, ?, ?, ?, ?)')
                    ->execute(array_merge([$domain], $r));
            }
            $names = static fn (array $list) => array_column($list, 'domain');
            $this->assertSame(['gone.com'], $names(SiteMonitor::cleanupCandidates($db, $config, self::NOW)));
            $this->assertSame(1, SiteMonitor::cleanupQuota($db, $config, self::NOW));
            SiteMonitor::logCleanup($db, '1.1.1.1', 'gone.com', 'skipped', '', self::NOW - 60);
            $this->assertSame([], SiteMonitor::cleanupCandidates($db, $config, self::NOW));
            SiteMonitor::logCleanup($db, '1.1.1.1', 'x.com', 'deleted', '', self::NOW - 60);
            $this->assertSame(99, SiteMonitor::cleanupQuota($db, $config, self::NOW));
        } finally {
            unset($db);
            array_map('unlink', array_filter(array_merge(glob($dir . '/*') ?: [], [$dir . '/.htaccess']), 'is_file'));
            @rmdir($dir);
        }
    }

    public function testStorageRoundTrip(): void
    {
        $dir = sys_get_temp_dir() . '/sm_test_' . bin2hex(random_bytes(6));
        $db = SiteMonitor::openDb($dir);
        try {
            SiteMonitor::saveList($db, '1.1.1.1', [['domain' => 'a.com', 'enabled' => true], ['domain' => 'bad.com', 'enabled' => true]], self::NOW);
            $all = [];
            foreach ([['up', 'down'], ['down', 'down'], ['down', 'down'], ['up', 'up']] as $i => [$a, $b]) {
                $rows = [];
                foreach ($db->query('SELECT * FROM sites ORDER BY domain')->fetchAll() as $r) {
                    $rows[$r['id']] = $r;
                }
                [$idA, $idB] = array_keys($rows);
                $all[] = SiteMonitor::saveResults($db, $rows, [$idA => $this->result($a), $idB => $this->result($b)], 2, self::NOW + $i * 300);
            }
            $this->assertSame([], $all[1]['down']);
            $this->assertSame(['a.com'], array_column($all[2]['down'], 'domain'));
            $this->assertSame(['down' => [], 'changed' => [], 'recovered' => 1], $all[3]);

            $board = SiteMonitor::dashboard($db, self::NOW + 1200);
            $this->assertEquals(50, $board['sites'][0]['uptime']);
            $this->assertCount(1, $board['incidents']);

            SiteMonitor::saveListError($db, '1.1.1.1', 'SSH lỗi');
            $this->assertCount(2, SiteMonitor::dashboard($db, self::NOW)['sites']);
            SiteMonitor::saveList($db, '1.1.1.1', [['domain' => 'a.com', 'enabled' => true]], self::NOW);
            $this->assertCount(1, SiteMonitor::dashboard($db, self::NOW)['sites']);
            SiteMonitor::dropMissingVps($db, ['2.2.2.2']);
            $this->assertSame([], SiteMonitor::dashboard($db, self::NOW)['sites']);
        } finally {
            $db = null;
            foreach (glob($dir . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) {
                @unlink($file);
            }
            @unlink($dir . '/.htaccess');
            @rmdir($dir);
        }
    }

    public function testTags(): void
    {
        $this->assertSame('[OK]', SiteMonitor::descriptionTag('up', 200, ''));
        $this->assertSame('[LỖI 522]', SiteMonitor::descriptionTag('down', 522, 'HTTP 522'));
        $this->assertSame('[LỖI timeout]', SiteMonitor::descriptionTag('down', 0, 'Quá thời gian chờ: x'));
        $this->assertSame(301, SiteMonitor::combine($this->response(['code' => 403]), $this->response(['code' => 301, 'location' => 'https://b.com/']))['code']);
        // Mọi nhãn phải được nhận ra lại, nếu không sẽ bị chồng nhãn.
        foreach (['up', 'redirect', 'blocked', 'dns', 'down'] as $state) {
            foreach ([0, 200, 301, 403, 522] as $code) {
                foreach (['', 'Trang trắng', 'Chuyển hướng vòng lặp', 'Quá thời gian chờ', 'Lỗi SSL', 'Chứng chỉ SSL không hợp lệ'] as $reason) {
                    $tag = SiteMonitor::descriptionTag($state, $code, $reason);
                    $this->assertSame($tag, SiteMonitor::currentTag($tag . ' mô tả'));
                }
            }
        }
        $this->assertSame('[301]', SiteMonitor::currentTag('301'));
        $this->assertSame('[LỖI SSL]', SiteMonitor::currentTag('[LỖI SSL] a_com'));
        $this->assertSame('', SiteMonitor::currentTag('[ghi chú] a_com'));
    }

    /** Chạy python tối đa 20 giây; '' nếu không chạy được. */
    private function python(array $args): string
    {
        $out = tempnam(sys_get_temp_dir(), 'smpy');
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $python = getenv('SM_TEST_PYTHON') ?: (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3');
        $proc = @proc_open(array_merge([$python], $args), [['file', $null, 'r'], ['file', $out, 'w'], ['file', $out, 'a']], $pipes, null, null, ['bypass_shell' => true]);
        if (is_resource($proc)) {
            for ($i = 0; $i < 200 && proc_get_status($proc)['running']; $i++) {
                usleep(100000);
            }
            proc_terminate($proc);
            proc_close($proc);
        }
        $text = trim((string) file_get_contents($out));
        @unlink($out);

        return $text;
    }

    /** Chạy script Python thật trên một CSDL aaPanel giả. */
    public function testDescribeKeepsTextAndIsReversible(): void
    {
        if ($this->python(['-c', 'print(1)']) !== '1') {
            $this->markTestSkipped('Không có python (đặt SM_TEST_PYTHON=<đường dẫn python>).');
        }
        $dir = sys_get_temp_dir() . '/sm_tag_' . bin2hex(random_bytes(6));
        mkdir($dir);
        $file = str_replace('\\', '/', $dir) . '/default.db';
        $panel = new PDO('sqlite:' . $file);
        $panel->exec('CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT, ps TEXT)');
        $panel->exec("INSERT INTO sites (name, ps) VALUES ('a.com', 'ghi chú'), ('b.com', '301'), ('c.com', '[OK] c_com'), ('d.com', NULL), ('e.com', 'giữ')");
        $apply = function (array $tags) use ($file, $panel): array {
            $changes = [];
            foreach ($tags as $id => [$name, $tag]) {
                $changes[] = ['id' => $id + 100, 'panel_id' => $id, 'name' => $name, 'tag' => $tag];
            }
            $script = SiteMonitor::buildDescribeScript($changes, $file);
            $code = preg_replace(['/^.*<<\'SM_PY\'\n/s', '/\nSM_PY\n$/'], '', $script);
            file_put_contents(dirname($file) . '/t.py', $code);
            $done = SiteMonitor::parseDescribe($this->python(['-X', 'utf8', dirname($file) . '/t.py']));
            return [$done, $panel->query('SELECT ps FROM sites ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)];
        };
        try {
            // Site 5 đã đổi tên trên VPS: không ghi.
            [$done, $ps] = $apply([1 => ['a.com', '[LỖI 500]'], 2 => ['b.com', '[301]'], 3 => ['c.com', '[MẤT DNS]'], 4 => ['d.com', '[OK]'], 5 => ['x.com', '[OK]']]);
            $this->assertSame([101, 102, 103, 104], $done);
            $this->assertSame(['[LỖI 500] ghi chú', '301', '[MẤT DNS] c_com', '[OK]', 'giữ'], $ps);
            $backup = json_decode((string) file_get_contents(glob($dir . '/site_monitor/*.json')[0]), true);
            $this->assertSame(['ghi chú', null], array_column($backup['sites'], 'ps'));
            [, $ps] = $apply([1 => ['a.com', ''], 2 => ['b.com', '[LỖI 500]'], 3 => ['c.com', '']]);
            $this->assertSame(['ghi chú', '[LỖI 500] 301', 'c_com', '[OK]', 'giữ'], $ps);
            [, $ps] = $apply([2 => ['b.com', '[301]']]);
            $this->assertSame('301', $ps[1]);
        } finally {
            $panel = null;
            unset($apply);
            array_map('unlink', array_merge(glob($dir . '/site_monitor/*') ?: [], glob($dir . '/*.*') ?: []));
            @rmdir($dir . '/site_monitor');
            @rmdir($dir);
        }
    }

    public function testPendingTags(): void
    {
        $dir = sys_get_temp_dir() . '/sm_test_' . bin2hex(random_bytes(6));
        $db = SiteMonitor::openDb($dir);
        try {
            $sites = [];
            foreach (['a.com' => '', 'b.com' => '[OK]', 'c.com' => '', 'd.com' => '[301]'] as $domain => $tag) {
                $sites[] = ['domain' => $domain, 'enabled' => true, 'panel_id' => count($sites) + 1, 'name' => $domain, 'tag' => $tag];
            }
            SiteMonitor::saveList($db, '1.1.1.1', $sites, self::NOW);
            $db->exec("UPDATE sites SET state='up', confirmed='ok'");
            $db->exec("UPDATE sites SET state='down', confirmed='ok' WHERE domain='c.com'"); // chưa xác nhận lỗi
            $db->exec("UPDATE sites SET state='redirect', code=301 WHERE domain='d.com'");
            $on = SiteMonitor::normalizeConfig(['describe' => true]);
            $pending = SiteMonitor::pendingTags($db, '1.1.1.1', $on);
            $this->assertSame(['a.com' => '[OK]'], array_column($pending, 'tag', 'name'));
            SiteMonitor::saveTags($db, $pending, [$pending[0]['id']]);
            $this->assertSame([], SiteMonitor::pendingTags($db, '1.1.1.1', $on));
            // Tắt: gỡ nhãn, không đụng "301" của công cụ 4.18.
            $this->assertSame(['a.com' => '', 'b.com' => ''], array_column(SiteMonitor::pendingTags($db, '1.1.1.1', SiteMonitor::normalizeConfig([])), 'tag', 'name'));
        } finally {
            $db = null;
            array_map('unlink', glob($dir . '/*.*') ?: []);
            @unlink($dir . '/.htaccess');
            @rmdir($dir);
        }
    }

    public function testIsDueOnlyOncePerInterval(): void
    {
        $this->assertFalse(SiteMonitor::isDue(self::NOW - 120, self::NOW));
        $this->assertTrue(SiteMonitor::isDue(self::NOW - 300, self::NOW));
        $this->assertTrue(SiteMonitor::isDue(0, self::NOW));
    }

    public function testMessageIsCapped(): void
    {
        $item = ['domain' => 'a.com', 'ip' => '1.1.1.1', 'reason' => 'HTTP 500', 'before' => '[LỖI 522]'];
        $text = SiteMonitor::formatMessage(array_fill(0, 30, $item), [$item]);
        $this->assertStringContainsString('(30)', $text);
        $this->assertStringContainsString('và 5 site khác', $text);
        $this->assertStringContainsString('HTTP 500 (trước: LỖI 522)', $text);
    }
}
