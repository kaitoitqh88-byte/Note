<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../SiteAttackBlocker.php';
require_once __DIR__ . '/../SiteAttackHistory.php';

class SiteAttackHistoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sab-history-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (['/history.json', '/.htaccess'] as $file) {
            if (is_file($this->dir . $file)) {
                unlink($this->dir . $file);
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private function row(string $site, bool $attacked, int $brute = 20): array
    {
        return ['site' => $site, 'brute' => $brute, 'scan' => 0, 'peak' => 5, 'attacked' => $attacked];
    }

    public function testRemembersAttackedSitesNewestFirst(): void
    {
        $now = 1798444800;
        $history = new SiteAttackHistory($this->dir . '/history.json');
        $this->assertSame([], $history->all($now));

        $history->record('1.2.3.4', [$this->row('a.com', true), $this->row('sach.com', false)], [], $now);
        $history->record('1.2.3.4', [$this->row('b.com', true)], [], $now + 60);
        $history->record('5.6.7.8', [$this->row('c.com', true)], [], $now + 60);
        $this->assertSame(['b.com', 'a.com'], array_keys($history->forVps('1.2.3.4', $now + 60)));
        $this->assertSame(['c.com'], array_keys($history->forVps('5.6.7.8', $now + 60)));
        $this->assertStringContainsString('denied', (string) file_get_contents($this->dir . '/.htaccess'));

        // Quét lại trong cùng 2 giờ là cùng một đợt; sau đó mới tính đợt mới.
        $history->record('1.2.3.4', [$this->row('a.com', true)], [], $now + 600);
        $this->assertSame(1, $history->forVps('1.2.3.4', $now + 600)['a.com']['times']);
        $sites = $history->record('1.2.3.4', [$this->row('a.com', true, 99)], [], $now + 600 + 7201);
        $this->assertSame([2, 99, $now], [$sites['a.com']['times'], $sites['a.com']['brute'], $sites['a.com']['first']]);

        // Lần quét không thấy tấn công thì vẫn giữ ưu tiên.
        $this->assertArrayHasKey('a.com', $history->record('1.2.3.4', [$this->row('a.com', false)], [], $now + 9000));
    }

    public function testDropsRemovedAndExpiredSites(): void
    {
        $now = 1798444800;
        $history = new SiteAttackHistory($this->dir . '/history.json');
        $history->record('1.2.3.4', [$this->row('a.com', true), $this->row('b.com', true)], [], $now);
        $this->assertSame(['b.com'], array_keys($history->record('1.2.3.4', [], ['a.com'], $now + 60)));
        $this->assertSame([], $history->forVps('1.2.3.4', $now + 31 * 86400));

        file_put_contents($this->dir . '/history.json', '{hong');
        $this->assertSame([], $history->all($now));
        $history->record('1.2.3.4', [$this->row('a.com', true)], [], $now);
        $this->assertCount(1, $history->forVps('1.2.3.4', $now));
    }
}
