<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../GscIndexer.php';
require_once __DIR__ . '/../SiteCloneCloudflare.php';

final class GscIndexerTest extends TestCase
{
    private const SITEMAP = '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></sitemapindex>';

    /** @var string */
    private $dir;
    /** @var list<array> */
    private $calls = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gsc_test_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    /** @param list<array{0:int,1:mixed}> $responses @param array<string,array> $pages */
    private function gsc(array $responses = [], array $pages = []): GscIndexer
    {
        $this->calls = [];

        return new GscIndexer(['client_id' => 'id', 'client_secret' => 'secret'], $this->dir, function ($method, $url, $headers, $body) use (&$responses): array {
            $this->calls[] = [$method, $url, $headers, $body];
            $next = array_shift($responses);
            $this->assertNotNull($next, 'Gọi API thừa: ' . $method . ' ' . $url);

            return ['code' => $next[0], 'body' => is_string($next[1]) ? $next[1] : json_encode($next[1]), 'url' => $url, 'error' => ''];
        }, static function (string $url) use ($pages): array {
            return ($pages[$url] ?? []) + ['code' => 404, 'body' => '', 'url' => $url, 'error' => ''];
        });
    }

    private function saveToken(int $expiresAt): void
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir);
        }
        file_put_contents($this->dir . '/token.json', json_encode(['refresh_token' => 'r1', 'access_token' => 'a1', 'expires_at' => $expiresAt]));
    }

    private static function site(string $url, string $permission = 'siteOwner'): array
    {
        return ['siteUrl' => $url, 'permissionLevel' => $permission];
    }

    public function testRedirectHostAllowed(): void
    {
        foreach ([['localhost:8081', false], ['127.0.0.1', false], ['tool.example.com', true], ['TOOL.vn:8443', true]] as [$host, $https]) {
            $this->assertTrue(GscIndexer::isRedirectHostAllowed($host, $https), $host);
        }
        foreach ([['cf-tool.dev1', false], ['cf-tool.dev1', true], ['tool.example.com', false], ['tool.test', true], ['192.168.1.5', true], ['may-chu', true]] as [$host, $https]) {
            $this->assertFalse(GscIndexer::isRedirectHostAllowed($host, $https), $host);
        }
    }

    public function testParseTargets(): void
    {
        $parsed = GscIndexer::parseTargets("Example.com, https://example.com/\nhttps://WWW.b.com/Bai-Viet?x=1#top\nsc-domain:c.com ftp://d.com 10.0.0.12 http://u:p@e.com/ khong-hop-le");
        $this->assertSame(
            [
                ['https://example.com/', 'https://www.example.com/', 'http://example.com/', 'http://www.example.com/'],
                ['https://www.b.com/Bai-Viet?x=1'],
                ['https://c.com/', 'https://www.c.com/', 'http://c.com/', 'http://www.c.com/'],
            ],
            array_column($parsed['targets'], 'urls')
        );
        $this->assertSame(['ftp://d.com', '10.0.0.12', 'http://u:p@e.com/', 'khong-hop-le'], $parsed['invalid']);
        $this->assertSame('https://a.com/b%C3%A0i', GscIndexer::normalizeUrl('https://a.com/bài'));
    }

    public function testIsInsideDoesNotConfuseSimilarHosts(): void
    {
        $this->assertTrue(GscIndexer::isInside('https://shop.a.com/x', 'sc-domain:a.com'));
        $this->assertFalse(GscIndexer::isInside('https://bada.com/', 'sc-domain:a.com'));
        $this->assertFalse(GscIndexer::isInside('https://a.com.evil.net/', 'https://a.com/'));
        $this->assertFalse(GscIndexer::isInside('http://a.com/', 'https://a.com/'));
        $this->assertFalse(GscIndexer::isInside('https://a.com/tin/', 'https://a.com/blog/'));
    }

    public function testMatchPropertyPrefersMostSpecificAndSkipsUnverified(): void
    {
        $sites = [self::site('sc-domain:a.com'), self::site('https://a.com/blog/'), self::site('https://www.b.com/'), self::site('sc-domain:c.com', 'siteUnverifiedUser')];
        $match = static function (string $input) use ($sites): ?array {
            return GscIndexer::matchProperty(GscIndexer::parseTargets($input)['targets'][0]['urls'], $sites);
        };
        $this->assertSame('sc-domain:a.com', $match('a.com')['siteUrl']);
        $this->assertSame('https://a.com/blog/', $match('https://a.com/blog/x')['siteUrl']);
        $this->assertSame('https://www.b.com/', $match('b.com')['url']);
        $this->assertNull($match('https://b.com/x'));
        $this->assertNull($match('c.com'));
    }

    public function testFindSitemapsFromRobotsIgnoresForeignHosts(): void
    {
        $gsc = $this->gsc([], [
            'https://a.com/robots.txt' => ['code' => 200, 'body' => "User-agent: *\r\nSitemap: https://a.com/s.xml\r\nsitemap: https://evil.net/s.xml\r\n"],
            'https://a.com/s.xml' => ['code' => 200, 'body' => self::SITEMAP],
            'https://evil.net/s.xml' => ['code' => 200, 'body' => self::SITEMAP],
        ]);
        $this->assertSame(['https://a.com/s.xml'], $gsc->findSitemaps('https://a.com/', 'sc-domain:a.com')['sitemaps']);
    }

    public function testFindSitemapsFallsBackToCommonNamesAndRejectsHtml(): void
    {
        $gsc = $this->gsc([], [
            'https://a.com/sitemap_index.xml' => ['code' => 200, 'body' => '<!DOCTYPE html><html>Trang chủ</html>'],
            'https://a.com/wp-sitemap.xml' => ['code' => 200, 'body' => self::SITEMAP],
        ]);
        $this->assertSame(['https://a.com/wp-sitemap.xml'], $gsc->findSitemaps('https://a.com/', 'https://a.com/')['sitemaps']);
    }

    public function testFindSitemapsReportsRedirectBlockAndConnectionError(): void
    {
        $moved = ['code' => 200, 'body' => self::SITEMAP, 'url' => 'https://moi.net/sitemap_index.xml'];
        $result = $this->gsc([], ['https://a.com/sitemap_index.xml' => $moved])->findSitemaps('https://a.com/', 'sc-domain:a.com');
        $this->assertSame([], $result['sitemaps']);
        $this->assertStringContainsString('chuyển hướng sang https://moi.net', $result['note']);

        $blocked = $this->gsc([], ['https://a.com/sitemap_index.xml' => ['code' => 403]])->findSitemaps('https://a.com/', 'sc-domain:a.com');
        $this->assertStringContainsString('HTTP 403', $blocked['note']);

        $down = $this->gsc([], ['https://a.com/robots.txt' => ['code' => 0, 'error' => 'timeout']])->findSitemaps('https://a.com/', 'sc-domain:a.com');
        $this->assertStringContainsString('timeout', $down['note']);
    }

    public function testExplicitSitemapIsNotFetched(): void
    {
        $this->assertSame(['https://a.com/x/s.xml'], $this->gsc()->findSitemaps('https://a.com/x/s.xml', 'sc-domain:a.com')['sitemaps']);
    }

    public function testSubmitSitemapEncodesPathAndSendsToken(): void
    {
        $this->saveToken(time() + 3000);
        $this->gsc([[204, '']])->submitSitemap('sc-domain:a.com', 'https://a.com/s.xml');
        $this->assertSame('PUT', $this->calls[0][0]);
        $this->assertSame('https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Aa.com/sitemaps/https%3A%2F%2Fa.com%2Fs.xml', $this->calls[0][1]);
        $this->assertSame(['Authorization: Bearer a1'], $this->calls[0][2]);
    }

    public function testExpiredTokenIsRefreshedAndKeepsRefreshToken(): void
    {
        $this->saveToken(time() - 10);
        $sites = $this->gsc([
            [200, ['access_token' => 'a2', 'expires_in' => 3600]],
            [200, ['siteEntry' => [self::site('sc-domain:b.com'), self::site('https://a.com/'), self::site('android-app://com.x/')]]],
        ])->sites();
        $this->assertSame(['sc-domain:b.com', 'https://a.com/'], array_column($sites, 'siteUrl'));
        $this->assertSame(['Authorization: Bearer a2'], $this->calls[1][2]);
        $saved = json_decode((string) file_get_contents($this->dir . '/token.json'), true);
        $this->assertSame(['r1', 'a2'], [$saved['refresh_token'], $saved['access_token']]);
        $this->assertFileExists($this->dir . '/.htaccess');
        // Lần sau lấy từ cache, không gọi API.
        $this->assertCount(2, $this->gsc()->sites());
    }

    public function testRevokedAccessAndDisabledApiAreReported(): void
    {
        $this->saveToken(0);
        try {
            $this->gsc([[400, ['error' => 'invalid_grant']]])->sites();
            $this->fail('Phải báo lỗi.');
        } catch (RuntimeException $exception) {
            $this->assertSame(GscIndexer::ERR_AUTH, $exception->getCode());
        }
        $this->saveToken(time() + 3000);
        try {
            $this->gsc([[403, ['error' => ['message' => 'off', 'errors' => [['reason' => 'accessNotConfigured']]]]]])->sites();
            $this->fail('Phải báo lỗi.');
        } catch (RuntimeException $exception) {
            $this->assertSame(GscIndexer::ERR_SETUP, $exception->getCode());
        }
    }

    public function testConnectRequiresSearchConsoleScope(): void
    {
        $token = ['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600];
        $gsc = $this->gsc([[200, $token + ['scope' => GscIndexer::SCOPE]]]);
        $gsc->connect('code', 'http://localhost/gsc_index.php');
        $this->assertTrue($gsc->isConnected());
        $gsc->disconnect();
        $this->assertFalse($gsc->isConnected());

        $this->expectExceptionCode(GscIndexer::ERR_AUTH);
        $this->gsc([[200, $token + ['scope' => 'openid']]])->connect('code', 'http://localhost/gsc_index.php');
    }

    public function testInspectReadsResult(): void
    {
        $this->saveToken(time() + 3000);
        $result = $this->gsc([[200, ['inspectionResult' => [
            'inspectionResultLink' => 'https://search.google.com/search-console/inspect?x',
            'indexStatusResult' => ['verdict' => 'NEUTRAL', 'coverageState' => 'Bị loại trừ', 'indexingState' => 'BLOCKED_BY_META_TAG', 'pageFetchState' => 'SUCCESSFUL'],
        ]]]])->inspect('sc-domain:a.com', 'https://a.com/');
        $this->assertSame('NEUTRAL', $result['verdict']);
        $this->assertSame('Trang có thẻ meta noindex', $result['problem']);
        $this->assertSame(['inspectionUrl' => 'https://a.com/', 'siteUrl' => 'sc-domain:a.com', 'languageCode' => 'vi'], json_decode($this->calls[0][3], true));

        $odd = $this->gsc([[200, ['inspectionResult' => ['inspectionResultLink' => 'javascript:alert(1)']]]])->inspect('sc-domain:a.com', 'https://a.com/');
        $this->assertSame('', $odd['link']);
    }

    public function testFindPropertyAsksGoogleAgainOnlyWhenCacheIsStale(): void
    {
        $this->saveToken(time() + 3000);
        $cache = static function (int $age): string {
            return json_encode(['time' => time() - $age, 'sites' => [self::site('sc-domain:a.com')]]);
        };
        file_put_contents($this->dir . '/sites.json', $cache(100));
        $this->assertSame('sc-domain:a.com', $this->gsc()->findProperty(['https://a.com/'])['siteUrl']);
        $found = $this->gsc([[200, ['siteEntry' => [self::site('sc-domain:moi.com')]]]])->findProperty(['https://moi.com/']);
        $this->assertSame('sc-domain:moi.com', $found['siteUrl']);
        $this->assertNull($this->gsc()->findProperty(['https://khac.com/']));
    }

    public function testVerifyOwnershipThenAddsOnlyThatDomain(): void
    {
        $this->saveToken(time() + 3000);
        $gsc = $this->gsc([[200, ['method' => 'DNS_TXT', 'token' => 'google-site-verification=abc_123-x']], [200, ['id' => 'x']], [204, '']]);
        $this->assertSame('google-site-verification=abc_123-x', $gsc->verificationTxt('a.com'));
        $this->assertSame('', $gsc->confirmOwnership('a.com'));

        $site = ['type' => 'INET_DOMAIN', 'identifier' => 'a.com'];
        $this->assertSame(['site' => $site, 'verificationMethod' => 'DNS_TXT'], json_decode($this->calls[0][3], true));
        $this->assertSame('https://www.googleapis.com/siteVerification/v1/webResource?verificationMethod=DNS_TXT', $this->calls[1][1]);
        $this->assertSame(['site' => $site], json_decode($this->calls[1][3], true));
        $this->assertSame(['PUT', 'https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Aa.com'], array_slice($this->calls[2], 0, 2));
    }

    public function testVerifyPendingAndMissingScope(): void
    {
        $this->saveToken(time() + 3000);
        $notFound = [400, ['error' => ['message' => 'The necessary verification token could not be found on your site.', 'errors' => [['reason' => 'badRequest']]]]];
        $this->assertStringContainsString('could not be found', $this->gsc([$notFound])->confirmOwnership('a.com'));

        $this->expectExceptionCode(GscIndexer::ERR_AUTH);
        $this->gsc([[403, ['error' => ['message' => 'scope', 'details' => [['reason' => 'ACCESS_TOKEN_SCOPE_INSUFFICIENT']]]]]])->verificationTxt('a.com');
    }

    public function testEnsureTxtAddsOnceAndKeepsOtherRecords(): void
    {
        $records = [['type' => 'TXT', 'content' => '"v=spf1 -all"']];
        $status = 'active';
        $writes = [];
        $transport = static function (string $method, string $path, ?array $body = null) use (&$records, &$status, &$writes): array {
            if (strncmp($path, 'zones?name=', 11) === 0) {
                return $path === 'zones?name=a.com' ? [['id' => 'z1', 'status' => $status]] : [];
            }
            if ($method !== 'GET') {
                $writes[] = [$method, $path, $body];
                $records[] = $body;
                return $body;
            }

            return $records;
        };
        $this->assertTrue((new SiteCloneCloudflare($transport))->ensureTxt('blog.a.com', 'google-site-verification=abc'));
        $this->assertFalse((new SiteCloneCloudflare($transport))->ensureTxt('blog.a.com', 'google-site-verification=abc'));
        $this->assertSame([['POST', 'zones/z1/dns_records', ['type' => 'TXT', 'name' => 'blog.a.com', 'content' => '"google-site-verification=abc"', 'ttl' => 1]]], $writes);

        $status = 'moved';
        $this->expectExceptionMessage('chưa active');
        (new SiteCloneCloudflare($transport))->ensureTxt('a.com', 'google-site-verification=abc');
    }

    private static function urlset(string ...$urls): array
    {
        return ['code' => 200, 'body' => '<urlset><url><loc>' . implode('</loc></url><url><loc>', $urls) . '</loc></url></urlset>'];
    }

    private static function inspected(string $verdict): array
    {
        return [200, ['inspectionResult' => ['inspectionResultLink' => 'https://search.google.com/x', 'indexStatusResult' => ['verdict' => $verdict, 'coverageState' => 'TT ' . $verdict]]]];
    }

    private static function targets(string $text): array
    {
        return GscIndexer::parseTargets($text)['targets'];
    }

    public function testSitemapUrlsFollowsChildrenAndReportsIncomplete(): void
    {
        $pages = [
            'https://a.com/s.xml' => ['code' => 200, 'body' => '<sitemapindex><sitemap><loc>https://a.com/1.xml</loc></sitemap><sitemap><loc>https://khac.net/2.xml</loc></sitemap><sitemap><loc>https://a.com/s.xml</loc></sitemap></sitemapindex>'],
            'https://a.com/1.xml' => ['code' => 200, 'body' => gzencode(self::urlset('https://www.a.com/bai-1/', 'https://a.com/x?a=1&amp;b=2')['body'])],
        ];
        $result = $this->gsc([], $pages)->sitemapUrls(['https://a.com/s.xml'], 'sc-domain:a.com');
        $this->assertSame(['a.com/bai-1' => true, 'a.com/x?a=1&b=2' => true], $result['urls']);
        $this->assertTrue($result['complete']);
        $this->assertFalse($this->gsc([], $pages)->sitemapUrls(['https://a.com/s.xml'], 'sc-domain:a.com', 1)['complete']);
        $this->assertFalse($this->gsc()->sitemapUrls(['https://a.com/mat.xml'], 'sc-domain:a.com')['complete']);
    }

    public function testSendLinksSubmitsSitemapOnceAndReportsEachLink(): void
    {
        $this->saveToken(time() + 3000);
        $gsc = $this->gsc([
            [200, ['siteEntry' => [self::site('sc-domain:a.com')]]],
            self::inspected('PASS'),
            self::inspected('NEUTRAL'),
            [204, ''],
            self::inspected('NEUTRAL'),
        ], ['https://a.com/sitemap.xml' => self::urlset('https://a.com/moi/')]);
        $result = $gsc->sendLinks(self::targets('https://a.com/cu https://a.com/moi https://a.com/thieu'), function (): void {
            $this->fail('Site đã có trong GSC thì không được đụng tới DNS.');
        });
        $this->assertSame('done', $result['status']);
        $this->assertSame(['https://a.com/cu', 'https://a.com/moi', 'https://a.com/thieu'], array_column($result['rows'], 'link'));
        $this->assertSame(['indexed', 'sent', 'notlisted'], array_column($result['rows'], 'status'));
        $this->assertCount(1, array_filter($this->calls, static function (array $call): bool {
            return $call[0] === 'PUT';
        }));
    }

    public function testSendLinksDoesNotClaimSentWhenSitemapIsUnreadable(): void
    {
        $this->saveToken(time() + 3000);
        $pages = ['https://a.com/sitemap.xml' => ['code' => 200, 'body' => '<sitemapindex><sitemap><loc>https://a.com/mat.xml</loc></sitemap></sitemapindex>']];
        $gsc = $this->gsc([[200, ['siteEntry' => [self::site('sc-domain:a.com')]]], self::inspected('NEUTRAL'), [204, '']], $pages);
        $this->assertSame('unsure', $gsc->sendLinks(self::targets('https://a.com/moi'), 'strlen')['rows'][0]['status']);
    }

    public function testSendLinksVerifiesMissingDomainFirst(): void
    {
        $this->saveToken(time() + 3000);
        $created = true;
        $cloudflare = static function () use (&$created): SiteCloneCloudflare {
            return new SiteCloneCloudflare(static function (string $method, string $path) use (&$created): array {
                if (strncmp($path, 'zones?', 6) === 0) {
                    return $created ? [['id' => 'z', 'status' => 'active']] : [];
                }

                return [];
            });
        };
        $noSites = [200, ['siteEntry' => []]];
        $token = [200, ['token' => 'google-site-verification=abc']];
        $notFound = [400, ['error' => ['message' => 'not found']]];
        $links = self::targets('https://a.com/moi');

        // Vừa tạo TXT: chưa hỏi Google.
        $this->assertSame('pending', $this->gsc([$noSites, $token])->sendLinks($links, $cloudflare)['status']);
        $this->assertSame('pending', $this->gsc([$notFound])->sendLinks($links, $cloudflare, true)['status']);
        // Xác minh xong thì gửi luôn trong cùng lượt.
        $result = $this->gsc([[200, []], [204, ''], self::inspected('NEUTRAL'), [204, '']], ['https://a.com/sitemap.xml' => self::urlset('https://a.com/moi')])
            ->sendLinks($links, $cloudflare, true);
        $this->assertSame(['done', 'sent'], [$result['status'], $result['rows'][0]['status']]);

        // Domain không có trên Cloudflare: đưa nội dung TXT để thêm tay.
        $created = false;
        $manual = $this->gsc([$noSites, $token, $notFound])->sendLinks($links, $cloudflare);
        $this->assertSame('manual', $manual['status']);
        $this->assertStringContainsString('google-site-verification=abc', $manual['note']);
    }

    public function testSendLinksKeepsGoingOnInspectErrorButStopsOnAuthError(): void
    {
        $this->saveToken(time() + 3000);
        $sites = [200, ['siteEntry' => [self::site('sc-domain:a.com')]]];
        $quota = [429, ['error' => ['message' => 'quota']]];
        $row = $this->gsc([$sites, $quota, [204, '']], ['https://a.com/sitemap.xml' => self::urlset('https://a.com/')])->sendLinks(self::targets('a.com'), 'strlen')['rows'][0];
        $this->assertSame('sent', $row['status']);
        $this->assertStringContainsString('quota', $row['note']);

        try {
            $this->gsc()->sendLinks(self::targets('a.com b.com'), 'strlen');
            $this->fail('Phải từ chối nhiều domain.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('cùng một domain', $exception->getMessage());
        }
        $this->expectExceptionCode(GscIndexer::ERR_AUTH);
        $this->gsc([[403, ['error' => ['message' => 'x', 'errors' => [['reason' => 'insufficientPermissions']]]]]])->sendLinks(self::targets('a.com'), 'strlen');
    }
}
