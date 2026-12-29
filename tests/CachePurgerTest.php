<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../CachePurger.php';

final class CachePurgerTest extends TestCase
{
    public function testSafeCachePaths(): void
    {
        foreach ([
            '/dev/shm/nginx-cache',
            '/dev/shm/nginx-cache/example.com',
            '/var/cache/nginx/example.com',
            '/www/server/nginx/proxy_cache_dir/example.com',
            '/www/server/nginx/fastcgi_cache_dir',
        ] as $path) {
            $this->assertTrue(CachePurger::isSafeCachePath($path), $path);
        }
        foreach ([
            '/', '/www', '/www/wwwroot/example.com', '/www/server/nginx/conf', '/www/server/nginx/logs',
            '/www/server/nginx', '/dev/shm', '/dev/shm/', '/dev/shm/../etc', '/www/server/nginx/cache/../conf',
            '/www/server/nginx/conf/cache', '/tmp/cache', '/dev/shm/a b', '/dev/shm/a;rm', "/dev/shm/a\n/etc",
            '/var/cache/nginx', 'dev/shm/x',
        ] as $path) {
            $this->assertFalse(CachePurger::isSafeCachePath($path), $path);
        }
    }

    public function testNormalizeOptionsDefaultsAndOverrides(): void
    {
        $this->assertSame(
            ['fastcgi' => true, 'wordpress' => true, 'reload_nginx' => true, 'reload_php' => false],
            CachePurger::normalizeOptions([])
        );
        $this->assertSame(
            ['fastcgi' => false, 'wordpress' => true, 'reload_nginx' => false, 'reload_php' => true],
            CachePurger::normalizeOptions(['fastcgi' => '0', 'reload_nginx' => 'false', 'reload_php' => '1', 'evil' => '1'])
        );
    }

    public function testBuildScriptQuotesDomainsAndHonoursDryRun(): void
    {
        $options = CachePurger::normalizeOptions([]);
        $script = CachePurger::buildScript(['example.com', 'bad;rm -rf /', "x'y.com"], $options, true);
        $this->assertStringContainsString("DOMAINS=('example.com')", $script);
        $this->assertStringContainsString("DRY=1\n", $script);
        $this->assertStringNotContainsString('rm -rf /', $script);

        $live = CachePurger::buildScript([], $options, false);
        $this->assertStringContainsString("DRY=0\n", $live);
        $this->assertStringContainsString("DOMAINS=()\n", $live);
        $this->assertStringContainsString('DO_PHP=0', $live);
        $this->assertStringContainsString(CachePurger::SAFE_CACHE_PATH_REGEX, $live);
    }

    public function testParseOutput(): void
    {
        $output = "CPD|a.com\nCPR|a.com|fastcgi|ok|12|340|/dev/shm/nginx-cache\nCPR|a.com|wordpress|none|0|0|Không có wp-content/cache\n"
            . "CPD|b.com\nCPR|b.com|wordpress|ok|3|60|/www/wwwroot/b.com/wp-content/cache\nCPR|-|nginx|ok|0|0|Đã reload nginx\nCPEND|1\n";
        $parsed = CachePurger::parseOutput($output);
        $this->assertSame(['a.com', 'b.com'], $parsed['domains']);
        $this->assertCount(4, $parsed['rows']);
        $this->assertSame(15, $parsed['files']);
        $this->assertSame(400, $parsed['kb']);
        $this->assertTrue($parsed['complete']);
        $this->assertFalse(CachePurger::parseOutput("CPD|a.com\n")['complete']);
    }
}
