<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../MimeConfigurator.php';

final class MimeConfiguratorTest extends TestCase
{
    public function testParseExtras(): void
    {
        $parsed = MimeConfigurator::parseExtras("webp image/webp\n.WASM=application/wasm\n# comment\n\nbad line here\nx; text/x\nzip application/x-zip\n");
        $this->assertSame(['webp' => 'image/webp', 'wasm' => 'application/wasm', 'zip' => 'application/x-zip'], $parsed['extras']);
        $this->assertSame(['bad line here', 'x; text/x'], $parsed['invalid']);
    }

    public function testBuildMimeFileIsValidAndHasEachExtensionOnce(): void
    {
        $file = MimeConfigurator::buildMimeFile(['zip' => 'application/x-zip', 'foo' => 'text/x-foo']);
        $this->assertStringStartsWith("types {\n", $file);
        $this->assertStringEndsWith("}\n", $file);
        $this->assertMatchesRegularExpression('#text/css\s+css;#', $file);
        $this->assertMatchesRegularExpression('#application/javascript\s+js mjs;#', $file);
        $this->assertMatchesRegularExpression('#application/x-zip\s+zip;#', $file);
        $this->assertMatchesRegularExpression('#text/x-foo\s+foo;#', $file);

        $seen = [];
        foreach (explode("\n", $file) as $line) {
            if (preg_match('#^\s+\S+\s+(.+);$#', $line, $m) === 1) {
                foreach (explode(' ', $m[1]) as $ext) {
                    $this->assertArrayNotHasKey($ext, $seen, "Đuôi .$ext bị trùng");
                    $seen[$ext] = true;
                }
            }
        }
        $this->assertStringNotContainsString("application/zip", $file, 'zip phải bị ghi đè sang mime mới, mime cũ rỗng thì bỏ dòng');
    }

    public function testCleanDomains(): void
    {
        $this->assertSame(['a.com', 'b.net'], MimeConfigurator::cleanDomains(['https://www.A.com/x', 'a.com', 'b.net', 'bad;rm -rf /', '']));
    }

    public function testScriptsQuoteInputAndParseOutput(): void
    {
        $check = MimeConfigurator::buildCheckScript(['example.com']);
        $this->assertStringContainsString("DOMAINS=('example.com')", $check);
        $this->assertStringContainsString('MCEND|1', $check);

        $apply = MimeConfigurator::buildApplyScript([], [], true, false);
        $this->assertStringContainsString("FIX_INCLUDE=1\n", $apply);
        $this->assertStringContainsString("DO_RELOAD=0\n", $apply);
        $this->assertStringContainsString('NEW_B64=' . "'" . base64_encode(MimeConfigurator::buildMimeFile()) . "'", $apply);

        $parsed = MimeConfigurator::parseOutput(
            "MC|mime_file|ok|10 dòng|/x\nMC|include|error|thiếu|\nMCT|a.com|ok|text/css; charset=utf-8|HTTP 200\nMCT|-|skipped||Thiếu curl\nMCEND|1\n"
        );
        $this->assertTrue($parsed['complete']);
        $this->assertSame(1, $parsed['errors']);
        $this->assertCount(4, $parsed['rows']);
        $this->assertSame(['domain' => 'a.com', 'kind' => 'test', 'status' => 'ok', 'detail' => 'text/css; charset=utf-8', 'note' => 'HTTP 200'], $parsed['rows'][2]);
        $this->assertSame('', $parsed['rows'][3]['domain']);
    }

    public function testJudgeResponse(): void
    {
        $css = MimeConfigurator::TEST_PATH;
        $js = MimeConfigurator::TEST_JS_PATH;
        $this->assertSame('ok', MimeConfigurator::judgeResponse($css, 200, 'text/css; charset=UTF-8'));
        $this->assertSame('error', MimeConfigurator::judgeResponse($css, 200, 'application/octet-stream'));
        $this->assertSame('error', MimeConfigurator::judgeResponse($css, 200, ''));
        $this->assertSame('unknown', MimeConfigurator::judgeResponse($css, 404, 'text/html'));
        $this->assertSame('unknown', MimeConfigurator::judgeResponse($css, 0, ''));
        $this->assertSame('ok', MimeConfigurator::judgeResponse($js, 200, 'application/javascript'));
        $this->assertSame('ok', MimeConfigurator::judgeResponse($js, 200, 'Text/JavaScript'));
        $this->assertSame('error', MimeConfigurator::judgeResponse($js, 200, 'application/octet-stream'));
        $this->assertSame('unknown', MimeConfigurator::judgeResponse('/x.gif', 200, 'image/gif'));
    }

    public function testLocateScript(): void
    {
        $this->assertSame("echo INVALID\n", MimeConfigurator::buildLocateScript('bad;rm -rf /'));
        $script = MimeConfigurator::buildLocateScript('m.example.com');
        $this->assertStringContainsString("D='m.example.com'", $script);
        $this->assertStringContainsString('echo FOUND', $script);
    }

    public function testDiagnoseEmptyMimeTypes(): void
    {
        $css = MimeConfigurator::TEST_PATH;
        $js = MimeConfigurator::TEST_JS_PATH;
        $img = MimeConfigurator::TEST_IMG_PATH;
        $generic = 'application/octet-stream';
        // Đúng trường hợp m.meritbet449.com: mọi file, kể cả ảnh, đều octet-stream.
        $this->assertSame('none', MimeConfigurator::diagnose([
            ['path' => $css, 'code' => 200, 'type' => $generic],
            ['path' => $js, 'code' => 200, 'type' => $generic],
            ['path' => $img, 'code' => 200, 'type' => $generic],
        ]));
        $this->assertSame('none', MimeConfigurator::diagnose([
            ['path' => $css, 'code' => 200, 'type' => ''],
            ['path' => $img, 'code' => 200, 'type' => 'Application/Octet-Stream'],
        ]));
        $this->assertSame('partial', MimeConfigurator::diagnose([
            ['path' => $css, 'code' => 200, 'type' => $generic],
            ['path' => $js, 'code' => 200, 'type' => 'application/javascript'],
            ['path' => $img, 'code' => 200, 'type' => 'image/png'],
        ]));
        $this->assertSame('ok', MimeConfigurator::diagnose([
            ['path' => $css, 'code' => 200, 'type' => 'text/css'],
            ['path' => $js, 'code' => 200, 'type' => 'application/javascript'],
            ['path' => $img, 'code' => 200, 'type' => 'image/png'],
        ]));
        $this->assertSame('unknown', MimeConfigurator::diagnose([
            ['path' => $css, 'code' => 404, 'type' => 'text/html'],
            ['path' => $js, 'code' => 404, 'type' => 'text/html'],
            ['path' => $img, 'code' => 200, 'type' => $generic],
        ]));
        $this->assertSame('ok', MimeConfigurator::judgeResponse($img, 200, 'image/png'));
        $this->assertSame('error', MimeConfigurator::judgeResponse($img, 200, $generic));
    }
}
