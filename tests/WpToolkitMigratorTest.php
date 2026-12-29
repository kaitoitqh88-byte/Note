<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../WpToolkitMigrator.php';

final class WpToolkitMigratorTest extends TestCase
{
    public function testNormalizeSiteIdsKeepsPositiveIntegersOnce(): void
    {
        $this->assertSame([187, 5], WpToolkitMigrator::normalizeSiteIds(['187', 5, '187', '0', '-3', 'abc', '1;rm -rf /', '', ' 5 ']));
    }

    public function testNormalizeSiteIdsRejectsTooMany(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WpToolkitMigrator::normalizeSiteIds(range(1, WpToolkitMigrator::MAX_SITES_PER_RUN + 1));
    }

    public function testMigrateScriptRequiresSites(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WpToolkitMigrator::buildMigrateScript(['x']);
    }

    public function testMigrateScriptPassesOnlyCleanJsonIds(): void
    {
        $script = WpToolkitMigrator::buildMigrateScript(['187', "12'; reboot; '"]);
        $this->assertStringContainsString("'migrate' '[187]'", $script);
        $this->assertStringNotContainsString('reboot', $script);
        $this->assertStringContainsString(WpToolkitMigrator::PYTHON, $script);
    }

    public function testEmbeddedPythonCallsAaPanelMigration(): void
    {
        preg_match("/printf %s '([A-Za-z0-9+\\/=]+)'/", WpToolkitMigrator::buildListScript(), $m);
        $python = base64_decode($m[1], true);
        $this->assertIsString($python);
        $this->assertStringContainsString('hook_import()', $python);
        $this->assertStringContainsString('migrate_aap_from_website_to_wptoolkit(selected)', $python);
        $this->assertStringContainsString('shutil.copy2(DB, backup)', $python);
    }

    public function testParseOutputTakesLastMarkerLine(): void
    {
        $out = "noise\n__WPTK_JSON__{\"eligible\":[]}\r\nwarn __WPTK_JSON__{\"eligible\":[{\"id\":1}],\"wp2_count\":3}\n";
        $this->assertSame(['eligible' => [['id' => 1]], 'wp2_count' => 3], WpToolkitMigrator::parseOutput($out));
    }

    public function testParseOutputThrowsRemoteError(): void
    {
        $this->expectExceptionMessage('VPS này không có aaPanel');
        WpToolkitMigrator::parseOutput('__WPTK_JSON__{"error":"VPS này không có aaPanel (thiếu pyenv hoặc default.db)."}');
    }

    public function testParseOutputWithoutMarker(): void
    {
        $this->expectException(RuntimeException::class);
        WpToolkitMigrator::parseOutput("bash: python3: not found\n");
    }

    public function testMessageToText(): void
    {
        $this->assertSame('ok', WpToolkitMigrator::messageToText('ok'));
        $this->assertSame('', WpToolkitMigrator::messageToText(null));
        $this->assertStringContainsString('"a": 1', WpToolkitMigrator::messageToText(['a' => 1]));
    }
}
