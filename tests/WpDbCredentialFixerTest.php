<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../WpDbCredentialFixer.php';

final class WpDbCredentialFixerTest extends TestCase
{
    private static function args(string $script): array
    {
        preg_match("/\"\\\$PY\" - '([^']+)'/", $script, $m);

        return (array) json_decode((string) base64_decode($m[1] ?? ''), true);
    }

    public function testCleanIds(): void
    {
        $this->assertSame([3, 7], WpDbCredentialFixer::cleanIds([3, '7', 3]));
        foreach ([[], 'x', [0], [-1], ['1a'], [1.5], [null]] as $bad) {
            try {
                WpDbCredentialFixer::cleanIds($bad);
                $this->fail('Phải từ chối ' . json_encode($bad));
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        WpDbCredentialFixer::cleanIds(range(1, WpDbCredentialFixer::MAX_SITES + 1));
    }

    public function testCounts(): void
    {
        $rows = [['state' => 'ready'], ['state' => 'ready'], ['state' => 'ok'], ['state' => 'blocked'], ['state' => 'x'], []];
        $this->assertSame(['ready' => 2, 'ok' => 1, 'blocked' => 1], WpDbCredentialFixer::counts($rows));
    }

    public function testScripts(): void
    {
        $scan = WpDbCredentialFixer::buildScanScript();
        $this->assertSame(['mode' => 'scan', 'db' => SiteRegistrar::PANEL_DB], self::args($scan));
        $this->assertStringContainsString("<<'SR_PY_EOF'", $scan);
        $this->assertStringContainsString('wordpress_onekey', $scan);
        foreach (['"use_panel"', '"reset"', '"create"', 'SET password=?, pid=?', 'SHOW CREATE USER'] as $needle) {
            $this->assertStringContainsString($needle, $scan);
        }

        $apply = WpDbCredentialFixer::buildApplyScript(['5', 2], '20261222-101010', '/tmp/t.db', '/tmp/bk');
        $this->assertSame(['mode' => 'apply', 'db' => '/tmp/t.db', 'ids' => [5, 2], 'stamp' => '20261222-101010',
            'undo' => '/tmp/bk/dbfix-20261222-101010.json'], self::args($apply));

        $undo = WpDbCredentialFixer::buildUndoScript('20261222-101010');
        $this->assertSame(['mode' => 'undo', 'db' => SiteRegistrar::PANEL_DB,
            'undo' => WpDbCredentialFixer::BACKUP_DIR . '/dbfix-20261222-101010.json'], self::args($undo));

        $this->expectException(InvalidArgumentException::class);
        WpDbCredentialFixer::buildApplyScript([1], '../../etc');
    }

    public function testNoSecretsInArguments(): void
    {
        // Mật khẩu chỉ được đọc trên VPS: tham số gửi đi không chứa trường mật khẩu nào.
        $args = self::args(WpDbCredentialFixer::buildApplyScript([1], '20261222-101010'));
        $this->assertSame([], array_values(array_filter(array_keys($args), static function (string $k): bool {
            return stripos($k, 'pass') !== false || stripos($k, 'pw') !== false;
        })));
    }
}
