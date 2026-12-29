<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../SiteCreator.php';

final class SiteCreatorTest extends TestCase
{
    private const GOOD = ['free_mb' => 50000, 'ram_mb' => 4000, 'load' => 1.0, 'cpus' => 8, 'php' => '84', 'missing' => []];

    /** @return array<string,mixed> */
    private static function arguments(string $script): array
    {
        self::assertSame(1, preg_match("/\"\\\$PY\" - '([^']+)'/", $script, $match));

        return json_decode((string) base64_decode($match[1]), true);
    }

    public function testDomainIsCleaned(): void
    {
        self::assertSame('site-moi.com', SiteCreator::parseDomain(' https://Site-Moi.com/ '));
        foreach (['', 'abc', 'a b.com', 'a.com/x', "a.com';id", 'tên-miền.com'] as $bad) {
            try {
                SiteCreator::parseDomain($bad);
                self::fail('Phải từ chối: ' . $bad);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('không hợp lệ', $exception->getMessage());
            }
        }
    }

    public function testOnlyHealthyServersAreUsable(): void
    {
        self::assertSame([], SiteCreator::blockers(self::GOOD));
        self::assertSame(['ổ đĩa sắp đầy'], SiteCreator::blockers(['free_mb' => 100] + self::GOOD));
        self::assertSame(['thiếu RAM'], SiteCreator::blockers(['ram_mb' => 100] + self::GOOD));
        self::assertSame(['CPU đang quá tải'], SiteCreator::blockers(['load' => 20.3] + self::GOOD));
        self::assertSame(['chưa có PHP 8.1 trở lên', 'chưa có MySQL'], SiteCreator::blockers(['php' => '', 'missing' => ['chưa có MySQL']] + self::GOOD));
        self::assertNotSame([], SiteCreator::blockers([]));
    }

    public function testOnlyThePasswordHashIsSent(): void
    {
        $script = SiteCreator::buildCreateScript('site-moi.com', 'MatKhau#2026');
        $arguments = self::arguments($script);
        self::assertTrue(password_verify('MatKhau#2026', $arguments['hash']));
        self::assertStringNotContainsString('MatKhau#2026', $script . json_encode($arguments));
        self::assertSame(SiteCreator::JOB_ROOT, $arguments['paths']['job_root']);
        $this->expectException(InvalidArgumentException::class);
        SiteCreator::buildCreateScript('site-moi.com', 'ngan');
    }

    public function testSslUsesItsOwnFolder(): void
    {
        self::assertSame(SiteCreator::JOB_ROOT, self::arguments(SiteCreator::buildCsrScript('site-moi.com'))['paths']['job_root']);
        self::assertSame('site-moi.com', self::arguments(SiteCreator::buildInspectScript(['site-moi.com']))['domain']);
    }

    public function testManySitesAreInspectedAtOnce(): void
    {
        self::assertSame(['a.com', 'b.com'], self::arguments(SiteCreator::buildInspectScript(['a.com', 'https://B.com/', 'a.com']))['domains']);
        foreach ([[], ['a.com', 'sai'], array_map(static function (int $i): string { return "s$i.com"; }, range(0, SiteCreator::MAX_SITES))] as $bad) {
            try {
                SiteCreator::buildInspectScript($bad);
                self::fail('Phải từ chối danh sách này.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }
}
