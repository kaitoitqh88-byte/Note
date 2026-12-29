<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../SiteCloner301.php';
require_once __DIR__ . '/../SiteCloneCloudflare.php';

final class SiteCloner301Test extends TestCase
{
    public function testParsesTheRealTaskList(): void
    {
        $task = SiteCloner301::parseTask("hãy clone website\r\n\r\n789k.wiki\r\nm.trendbet321.com\r\n789klink.com\r\nm.ultrabet472.com\r\n"
            . "m.trendbet321.com\r\nhttps://789klink.com/\r\nm.ultrabet472.com (src)\r\n301\r\nm.noktabet588.com\r\n");
        $this->assertSame('m.ultrabet472.com', $task['source']);
        $this->assertSame('m.noktabet588.com', $task['target']);
        // Bỏ trùng, site nguồn nằm cuối.
        $this->assertSame(['789k.wiki', 'm.trendbet321.com', '789klink.com', 'm.ultrabet472.com'], $task['redirects']);
        $this->assertSame(['hãy clone website'], $task['ignored']);
    }

    /** @dataProvider badTasks */
    public function testRejectsUnclearLists(string $text, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        SiteCloner301::parseTask($text);
    }

    public function badTasks(): array
    {
        return [
            'không có 301' => ["a.com (src)\nb.com", 'Thiếu dòng'],
            'không có src' => ["a.com\n301\nb.com", 'Chưa đánh dấu'],
            'hai src' => ["a.com (src)\nb.com (src)\n301\nc.com", 'nhiều site nguồn'],
            'không có đích' => ["a.com (src)\n301\n", 'Chưa có site mới'],
            'hai đích' => ["a.com (src)\n301\nb.com\nc.com", 'Mỗi lần chỉ clone'],
            'đích trùng nguồn' => ["a.com (src)\n301\na.com", 'trùng'],
            'đích trùng site cũ' => ["b.com\na.com (src)\n301\nb.com", 'trùng'],
            'hai dòng 301' => ["a.com (src)\n301\nb.com\n301\nc.com", 'nhiều hơn một dòng'],
        ];
    }

    public function testReplacementsDoNotTouchSubdomainsOfARootSource(): void
    {
        $this->assertSame([['m.a.com', 'm.b.com']], SiteCloner301::replacements('m.a.com', 'm.b.com'));
        $text = 'https://a.com/x https://www.a.com/y https://m.a.com/z https:\/\/a.com\/q /www/wwwroot/a.com/w';
        foreach (SiteCloner301::replacements('a.com', 'b.com') as [$from, $to]) {
            $text = str_replace($from, $to, $text);
        }
        $this->assertSame('https://b.com/x https://b.com/y https://m.a.com/z https:\/\/b.com\/q /www/wwwroot/b.com/w', $text);
    }

    public function testScriptsRejectUnsafeNamesAndParseOutput(): void
    {
        $this->assertStringContainsString("<<'SC_PY_EOF'", SiteCloner301::buildInspectScript('m.a.com', 'm.b.com'));
        $this->assertSame(['x' => 1], SiteCloner301::parseOutput("rác {}\n__SC_JSON__{\"x\":1}\ncảnh báo"));
        $this->expectException(InvalidArgumentException::class);
        SiteCloner301::buildStartScript("a.com';reboot;'", 'b.com');
    }

    public function testGrantScriptOnlyAcceptsASafeKeyAndAddresses(): void
    {
        $key = 'ssh-ed25519 AAAAC3Nza+/=';
        $this->assertStringContainsString('SC_PY_EOF', SiteCloner301::buildGrantScript('m.a.com', 'm.b.com', $key, ['1.2.3.4', '1.2.3.4']));
        foreach ([[$key . "\nssh-rsa AAA", ['1.2.3.4']], ['command="x" ' . $key, ['1.2.3.4']], [$key, ['1.2.3.4",command="x']], [$key, ['*']], [$key, []]] as [$badKey, $ips]) {
            try {
                SiteCloner301::buildGrantScript('m.a.com', 'm.b.com', $badKey, $ips);
                $this->fail('Phải từ chối.');
            } catch (InvalidArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testPasswordIsHashedBeforeItLeavesThisMachine(): void
    {
        $password = 'Thu-Nghiem#2026&$x';
        $script = SiteCloner301::buildPasswordScript('m.a.com', 'm.b.com', $password);
        $this->assertSame(1, preg_match("/- '([A-Za-z0-9+\\/=]+)' <</", $script, $match));
        $arguments = (string) base64_decode($match[1]);
        $this->assertStringNotContainsString($password, $arguments . $script);
        $this->assertTrue(password_verify($password, json_decode($arguments, true)['hash']));
        foreach (['ngan', 'co khoang trang', "co'nhay123", 'co"nhay123', 'co\\gach123', 'mậtkhẩu123', str_repeat('a', 73), "xuongdong1\n"] as $bad) {
            try {
                SiteCloner301::checkPassword($bad);
                $this->fail('Phải từ chối: ' . $bad);
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('8 đến 72', $exception->getMessage());
            }
        }
    }

    public function testJudgePage(): void
    {
        $page = static function (string $host): string { return '<link rel="canonical" href="https://' . $host . '/" />'; };
        $this->assertTrue(SiteCloner301::judgePage(200, $page('m.b.com'), 'm.a.com', 'm.b.com')['ok']);
        $this->assertFalse(SiteCloner301::judgePage(200, $page('m.a.com'), 'm.a.com', 'm.b.com')['ok']);
        $this->assertFalse(SiteCloner301::judgePage(503, '', 'm.a.com', 'm.b.com')['ok']);
        $this->assertStringContainsString('còn 1 link', SiteCloner301::judgePage(200, '<a href="https://m.a.com/x">', 'm.a.com', 'm.b.com')['message']);
    }

    private function rule(string $domain, string $target, string $id = 'r1'): array
    {
        return ['id' => $id] + SiteCloneCloudflare::redirectRule($domain, $target);
    }

    public function testMatchRule(): void
    {
        $rules = [$this->rule('m.a.com', 'old.com'), $this->rule('www.m.a.com', 'other.com', 'r2')];
        $match = SiteCloneCloudflare::matchRule($rules, 'm.a.com');
        $this->assertSame(['doi', 'old.com', 'r1'], [$match['state'], $match['target'], $match['rule']['id']]);
        $this->assertSame('moi', SiteCloneCloudflare::matchRule($rules, 'a.com')['state']);
        $complex = ['expression' => '(http.host in {"m.a.com" "x.com"})'] + $this->rule('m.a.com', 'old.com');
        $this->assertSame('phuc-tap', SiteCloneCloudflare::matchRule([$complex], 'm.a.com')['state']);
        $this->assertSame('moi', SiteCloneCloudflare::matchRule([['enabled' => false] + $complex], 'm.a.com')['state']);
    }

    /** Cloudflare giả: một zone a.com với danh sách luật nằm trong $rules. */
    private function fake(array &$rules, array &$calls, bool $hasRuleset = true): SiteCloneCloudflare
    {
        return new SiteCloneCloudflare(static function (string $method, string $path, ?array $body) use (&$rules, &$calls, &$hasRuleset): array {
            if ($method !== 'GET') {
                $calls[] = $method;
            }
            if ($path === 'zones?name=a.com') {
                return [['id' => 'z', 'status' => 'active']];
            }
            if (strpos($path, 'zones?name=') === 0) {
                return [];
            }
            if ($path === 'zones/z/rulesets') {
                return $hasRuleset ? [['id' => 's', 'kind' => 'zone', 'phase' => SiteCloneCloudflare::PHASE]] : [];
            }
            if ($path === 'zones/z/rulesets/s') {
                return ['rules' => array_values($rules)];
            }
            if ($method === 'PUT') {
                $hasRuleset = true;
                $rules = ['n' => ['id' => 'n'] + $body['rules'][0]];
            } elseif ($method === 'POST') {
                $rules['n'] = ['id' => 'n'] + $body;
            } elseif ($method === 'PATCH') {
                $id = basename($path);
                $rules[$id] = ['id' => $id] + $body;
            } elseif ($method === 'DELETE') {
                unset($rules[basename($path)]);
            }
            return [];
        });
    }

    public function testPointToAndUndoKeepOtherRules(): void
    {
        $other = $this->rule('x.a.com', 'keep.com', 'k');
        $original = $this->rule('m.a.com', 'old.com', 'r1');
        $rules = ['k' => $other, 'r1' => $original];
        $calls = $saved = [];
        $cloudflare = $this->fake($rules, $calls);
        $remember = static function (array $entry) use (&$saved): void { $saved[] = $entry; };

        $this->assertStringContainsString('old.com', $cloudflare->pointTo('m.a.com', 'new.com', $remember));
        $this->assertSame('new.com', SiteCloneCloudflare::targetHost($rules['r1']));
        $this->assertSame($other, $rules['k']);
        // Chạy lại không sửa gì thêm.
        $this->assertSame('Đã trỏ đúng từ trước', $cloudflare->pointTo('m.a.com', 'new.com', $remember));
        $this->assertSame(['PATCH'], $calls);
        $this->assertCount(1, $saved);

        $this->assertSame('Đã trả về old.com', $cloudflare->undo(json_decode((string) json_encode($saved[0]), true)));
        $this->assertSame('old.com', SiteCloneCloudflare::targetHost($rules['r1']));
        // Luật không còn trỏ về site mới thì hoàn tác lần nữa không đụng tới.
        $this->assertStringContainsString('Bỏ qua', $cloudflare->undo($saved[0]));
    }

    public function testCreatesAndRemovesARuleWhenNoneExisted(): void
    {
        foreach ([true, false] as $hasRuleset) {
            $rules = $calls = $saved = [];
            $cloudflare = $this->fake($rules, $calls, $hasRuleset);
            $cloudflare->pointTo('a.com', 'new.com', static function (array $entry) use (&$saved): void { $saved = $entry; });
            $this->assertSame([$hasRuleset ? 'POST' : 'PUT'], $calls);
            $this->assertSame('Đã xóa luật 301 mới tạo', $cloudflare->undo($saved));
            $this->assertSame([], $rules);
        }
    }

    public function testNothingChangesWhenTheBackupCannotBeSaved(): void
    {
        $rules = ['r1' => $this->rule('m.a.com', 'old.com')];
        $calls = [];
        try {
            $this->fake($rules, $calls)->pointTo('m.a.com', 'new.com', static function (): void { throw new RuntimeException('đầy ổ đĩa'); });
            $this->fail('Phải báo lỗi.');
        } catch (RuntimeException $exception) {
            $this->assertSame('đầy ổ đĩa', $exception->getMessage());
        }
        $this->assertSame([], $calls);
    }

    public function testDnsIsNeverOverwrittenAndFlexibleSslIsRefused(): void
    {
        $make = static function (array $records, string $ssl, array &$calls): SiteCloneCloudflare {
            return new SiteCloneCloudflare(static function (string $method, string $path) use ($records, $ssl, &$calls): array {
                if ($method !== 'GET') {
                    $calls[] = $method;
                }
                if (strpos($path, 'zones?name=') === 0) {
                    return [['id' => 'z', 'status' => 'active']];
                }
                return strpos($path, 'settings/ssl') !== false ? ['value' => $ssl] : $records;
            });
        };
        $calls = [];
        $right = ['type' => 'A', 'content' => '1.2.3.4', 'proxied' => true];
        $this->assertStringContainsString('có sẵn', $make([$right], 'full', $calls)->ensureDns('m.b.com', '1.2.3.4'));
        $this->assertSame([], $calls);
        foreach ([[[['content' => '9.9.9.9'] + $right], 'full'], [[], 'flexible']] as [$records, $ssl]) {
            try {
                $make($records, $ssl, $calls)->ensureDns('m.b.com', '1.2.3.4');
                $this->fail('Phải từ chối.');
            } catch (RuntimeException $exception) {
                $this->assertSame([], $calls);
            }
        }
        $make([], 'strict', $calls)->ensureDns('m.b.com', '1.2.3.4');
        $this->assertSame(['POST'], $calls);
    }

    public function testActivationTellsHowToFixTheDomain(): void
    {
        $check = static function (array $zones, array $current): array {
            $cloudflare = new SiteCloneCloudflare(static function () use ($zones): array { return $zones; });
            return $cloudflare->activation('m.a.com', static function () use ($current): array { return $current; });
        };
        $zone = ['id' => 'z', 'status' => 'pending', 'name_servers' => ['x.ns.cloudflare.com', 'b.ns.cloudflare.com']];

        self::assertTrue($check([['status' => 'active'] + $zone], [])['active']);
        $pending = $check([$zone], ['ns1.cu.net']);
        self::assertFalse($pending['active']);
        self::assertStringContainsString("b.ns.cloudflare.com\n  x.ns.cloudflare.com", $pending['message']);
        self::assertStringContainsString('ns1.cu.net', $pending['message']);
        self::assertStringContainsString('đã đổi đúng', $check([$zone], ['X.ns.cloudflare.com.', 'b.ns.cloudflare.com'])['message']);
        self::assertStringContainsString('Paused', $check([['status' => 'active', 'paused' => true] + $zone], [])['message']);
        $missing = $check([], []);
        self::assertFalse($missing['active']);
        self::assertStringContainsString('thêm tên miền vào Cloudflare', $missing['message']);
    }
}
