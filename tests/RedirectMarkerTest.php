<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../RedirectMarker.php';

final class RedirectMarkerTest extends TestCase
{
    public function testMarkParseBuildStrip(): void
    {
        $this->assertNull(RedirectMarker::parseMark('abc_com'));
        $this->assertNull(RedirectMarker::parseMark('3010'));
        $this->assertSame(['code' => 301, 'target' => ''], RedirectMarker::parseMark('301'));
        $this->assertSame(['code' => 301, 'target' => 'new.com'], RedirectMarker::parseMark('[301→new.com] abc_com'));
        $this->assertSame(['code' => 302, 'target' => 'x.net/p'], RedirectMarker::parseMark('[302->x.net/p]'));
        $this->assertSame('abc_com', RedirectMarker::stripMark('[301→new.com] abc_com'));
        $this->assertSame('', RedirectMarker::stripMark('301'));
        $this->assertSame('301', RedirectMarker::buildPs(301));
        $this->assertSame('abc_com', RedirectMarker::unmarkedPs('301', 'abc.com'));
        $this->assertSame('ghi chú', RedirectMarker::unmarkedPs('[301→x.com] ghi chú', 'abc.com'));
        $this->assertSame('abc_com', RedirectMarker::unmarkedPs('[301→x.com]', 'abc.com'));
    }

    public function testHostsAndLabels(): void
    {
        $this->assertSame('abc.com', RedirectMarker::bareHost('WWW.Abc.com.'));
        $this->assertSame('new.com', RedirectMarker::urlHost('https://New.com/x?y'));
        $this->assertSame('new.com', RedirectMarker::urlHost('new.com/path'));
        $this->assertSame('new.com', RedirectMarker::targetLabel('https://www.new.com/'));
        $this->assertSame('new.com/vi/home', RedirectMarker::targetLabel('https://new.com/vi/home/?a=1'));
        $this->assertSame('', RedirectMarker::targetLabel(''));
    }

    public function testHttpOutcome(): void
    {
        $hosts = ['abc.com', 'www.abc.com'];
        $this->assertSame('redirect', RedirectMarker::httpOutcome([[301, 'https://new.com/', '']], $hosts)['state']);
        // http→https và www trong cùng site không tính, bước sau mới ra domain khác.
        $chain = RedirectMarker::httpOutcome([[0, '', 'curl 7'], [301, 'https://www.abc.com/', ''], [302, 'https://new.com/x', '']], $hosts);
        $this->assertSame(['redirect', 302, 'https://new.com/x'], [$chain['state'], $chain['code'], $chain['target']]);
        $this->assertSame('lỗi → 301 → 302', $chain['chain']);
        $this->assertSame('none', RedirectMarker::httpOutcome([[301, 'https://www.abc.com/', ''], [200, '', '']], $hosts)['state']);
        $this->assertSame('none', RedirectMarker::httpOutcome([[403, '', '']], $hosts)['state']);
        $this->assertSame('error', RedirectMarker::httpOutcome([[0, '', 'curl 28'], [0, '', 'curl 28']], $hosts)['state']);
        $this->assertSame('error', RedirectMarker::httpOutcome([], $hosts)['state']);
    }

    public function testPanelRedirect(): void
    {
        $entries = [
            ['sitename' => 'abc.com', 'type' => 0, 'tourl' => 'https://off.com', 'redirecttype' => '301'],
            ['sitename' => 'abc.com', 'type' => 1, 'domainorpath' => 'path', 'redirectpath' => '/old', 'tourl' => 'https://path.com'],
            ['sitename' => 'abc.com', 'type' => 1, 'domainorpath' => 'domain', 'tourl' => 'https://new.com', 'redirecttype' => '302'],
        ];
        $this->assertSame(['code' => 302, 'target' => 'https://new.com'], RedirectMarker::panelRedirect($entries, 'abc.com'));
        $this->assertNull(RedirectMarker::panelRedirect($entries, 'other.com'));
        $this->assertNull(RedirectMarker::panelRedirect(array_slice($entries, 0, 2), 'abc.com'));
    }

    public function testPlanSite(): void
    {
        $site = ['id' => 5, 'name' => 'abc.com', 'ps' => 'abc_com', 'hosts' => ['abc.com', 'www.abc.com'], 'hops' => [[301, 'https://new.com/', '']]];
        $row = RedirectMarker::planSite($site, []);
        $this->assertSame(['redirect', 'add', '301', ['HTTP'], 'new.com'], [$row['state'], $row['change'], $row['new_ps'], $row['sources'], $row['label']]);

        // Đã là "301": không đổi. Nhãn kiểu cũ hoặc mã khác: sửa thành "301".
        $this->assertSame('none', RedirectMarker::planSite(['ps' => '301'] + $site, [])['change']);
        $row = RedirectMarker::planSite(['ps' => '[301→old.com] abc_com'] + $site, []);
        $this->assertSame(['update', '301'], [$row['change'], $row['new_ps']]);
        $this->assertSame('update', RedirectMarker::planSite(['ps' => '302'] + $site, [])['change']);

        // Không còn chuyển hướng: gỡ nhãn về mô tả mặc định (hoặc giữ nếu tắt tuỳ chọn).
        $stale = ['ps' => '301', 'hops' => [[200, '', '']]] + $site;
        $row = RedirectMarker::planSite($stale, []);
        $this->assertSame(['remove', 'abc_com'], [$row['change'], $row['new_ps']]);
        $this->assertSame('none', RedirectMarker::planSite($stale, [], ['remove_stale' => false])['change']);
        $this->assertSame('ghi chú', RedirectMarker::planSite(['ps' => '[301→old.com] ghi chú'] + $stale, [])['new_ps']);

        // Lỗi gọi HTTP: không gỡ nhãn.
        $this->assertSame(['error', 'none'], array_values(array_intersect_key(
            RedirectMarker::planSite(['ps' => '[301→old.com] x', 'hops' => [[0, '', 'curl 28']]] + $site, []), ['state' => 1, 'change' => 1])));

        // 302 chỉ đánh dấu khi bật tuỳ chọn.
        $temp = ['hops' => [[302, 'https://tmp.com/', '']]] + $site;
        $this->assertSame(['temporary', 'none'], [RedirectMarker::planSite($temp, [])['state'], RedirectMarker::planSite($temp, [])['change']]);
        $this->assertSame('302', RedirectMarker::planSite($temp, [], ['include_temp' => true])['new_ps']);

        // aaPanel redirect khi HTTP không thấy (ví dụ HTTP lỗi): vẫn đánh dấu, nguồn aaPanel.
        $panel = [['sitename' => 'abc.com', 'type' => 1, 'tourl' => 'https://p.com/', 'redirecttype' => '301']];
        $row = RedirectMarker::planSite(['hops' => [[0, '', 'curl 7']]] + $site, $panel);
        $this->assertSame(['redirect', '301', ['aaPanel']], [$row['state'], $row['new_ps'], $row['sources']]);
    }

    public function testPlanScanSortAndCounts(): void
    {
        $plan = RedirectMarker::planScan(['sites' => [
            ['id' => 1, 'name' => 'b.com', 'ps' => 'b', 'hops' => [[200, '', '']]],
            ['id' => 2, 'name' => 'a.com', 'ps' => 'a', 'hops' => [[301, 'https://z.com/', '']]],
            ['id' => 3, 'name' => 'c.com', 'ps' => 'c', 'hops' => [[0, '', 'x']]],
        ], 'redirects' => []]);
        $this->assertSame(['a.com', 'b.com', 'c.com'], array_column($plan['rows'], 'name'));
        $this->assertSame(['sites' => 3, 'redirect' => 1, 'temporary' => 0, 'error' => 1, 'changes' => 1], $plan['counts']);
    }

    public function testValidateChange(): void
    {
        $this->assertSame('', RedirectMarker::validateChange(['id' => 1, 'name' => 'abc.com', 'ps' => 'abc_com', 'new_ps' => '301']));
        $this->assertSame('', RedirectMarker::validateChange(['id' => 1, 'name' => 'abc.com', 'ps' => '[301→new.com] abc_com', 'new_ps' => '301']));
        $this->assertSame('', RedirectMarker::validateChange(['id' => 1, 'name' => 'abc.com', 'ps' => '301', 'new_ps' => 'abc_com']));
        $this->assertSame('', RedirectMarker::validateChange(['id' => 1, 'name' => 'abc.com', 'ps' => '[301→new.com] ghi chú', 'new_ps' => 'ghi chú']));
        $this->assertNotSame('', RedirectMarker::validateChange(['id' => 0, 'ps' => 'a', 'new_ps' => '301']));
        $this->assertNotSame('', RedirectMarker::validateChange(['id' => 1, 'name' => 'abc.com', 'ps' => '301', 'new_ps' => '301']));
        $this->assertNotSame('', RedirectMarker::validateChange(['id' => 1, 'name' => 'abc.com', 'ps' => 'abc_com', 'new_ps' => 'something else']));
        $this->assertNotSame('', RedirectMarker::validateChange(['id' => 1, 'name' => 'abc.com', 'ps' => '301', 'new_ps' => 'other']));
        $this->assertNotSame('', RedirectMarker::validateChange(['id' => 1, 'name' => 'abc.com', 'ps' => 'abc_com', 'new_ps' => "301\n"]));
        $this->assertNotSame('', RedirectMarker::validateChange(['id' => 1, 'name' => 'abc.com', 'ps' => 'abc_com', 'new_ps' => '300']));
    }

    public function testScriptsAndOutput(): void
    {
        $scan = RedirectMarker::buildScanScript(99, 1);
        $this->assertStringContainsString('mode=ro', $scan);
        $this->assertStringNotContainsString('UPDATE', $scan);
        $this->assertStringContainsString(RedirectMarker::shellQuote(base64_encode('{"workers":32,"timeout":3}')), $scan);

        $apply = RedirectMarker::buildApplyScript([['id' => 7, 'ps' => "[301→a.com] it's", 'new_ps' => "it's"]], '20261222-101010');
        $this->assertStringContainsString('UPDATE sites SET ps=? WHERE id=? AND ps=?', $apply);
        $args = json_decode((string) base64_decode(explode("'", explode('"$PY" - ', $apply)[1])[1]), true);
        $this->assertSame(RedirectMarker::BACKUP_DIR . '/ps-20261222-101010.json', $args['backup']);
        $this->assertSame("it's", $args['changes'][0]['new_ps']);
        $this->expectException(InvalidArgumentException::class);
        RedirectMarker::buildApplyScript([], '../x');
    }

    public function testParseOutputAndVpsName(): void
    {
        $this->assertSame(['sites' => []], RedirectMarker::parseOutput("noise\n__RM_JSON__{\"sites\":[]}\n"));
        $this->assertArrayHasKey('error', RedirectMarker::parseOutput('bash: error'));
        $this->assertArrayHasKey('error', RedirectMarker::parseOutput('__RM_JSON__{bad'));
        $this->assertSame('VPS 1', RedirectMarker::vpsName(['name' => 'VPS 1']));
        $this->assertSame('', RedirectMarker::vpsName(['info' => 'https://1.2.3.4:8888/login']));
    }
}
