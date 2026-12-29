<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../CpuDoctor.php';

final class CpuDoctorTest extends TestCase
{
    private function sample(): string
    {
        return implode("\n", [
            "SYS\tload\t9.50 6.20 4.10",
            "SYS\tnproc\t8",
            "SYS\tmem\t7964 3543 4285",
            "SYS\tswap\t2047 339",
            "SYS\tcpu\t80.1 9.0 0.5 0.4 10.0",
            "SYS\tmysql\t12 3",
            "SYS\twindow\t5",
            "SYS\tfirewall\tufw",
            "PROC\t100\twww\t95.0\t1.3\tphp-fpm\tphp-fpm: pool www",
            "PROC\t101\twww\t90.0\t1.3\tphp-fpm\tphp-fpm: pool www",
            "PROC\t200\twww\t400.0\t0.5\tkdevtmpfsi\t/tmp/kdevtmpfsi",
            "PROC\t300\troot\t5.0\t0.1\tkworker/0:1-events\tkworker/0:1-events",
            "SQL\t55\tuser1\tdb1\t42\tSending data\tSELECT * FROM wp_posts",
            "SITE\ta.com\t900\t700",
            "SITE\tb.com\t300\t10",
            "IP\ta.com\t35.233.18.201\t700\t650\t5\t0\tMozilla/5.0\t5\t/.env",
            "IP\tb.com\t35.233.18.201\t100\t90\t0\t0\tMozilla/5.0\t40\t/x",
            "IP\tb.com\t216.244.78.162\t180\t0\t0\t0\tGooglebot/2.1 (+http://www.googlebot.com/bot.html)\t150\t/sitemap.xml",
            "IP\tb.com\t66.249.66.1\t180\t0\t0\t0\tGooglebot/2.1\t150\t/",
            "IP\ta.com\t173.245.48.10\t2000\t1500\t0\t0\tMozilla/5.0\t100\t/",
            "IP\ta.com\t1.2.3.4\t30\t0\t0\t0\tMozilla/5.0\t30\t/",
            "IP\ta.com\t9.9.9.9\t300\t0\t0\t20\tcurl\t300\t/wp-login.php",
            "IGNORE\t 127.0.0.1/8 ::1 9.9.9.9",
            "BLOCKED\t5.6.7.8",
            "PHP\t74",
            "PHP\tbad",
            "SYS\tdone\t1",
        ]);
    }

    public function testParseDiagnose(): void
    {
        $d = CpuDoctor::parseDiagnose($this->sample());
        $this->assertTrue($d['complete']);
        $this->assertSame(8, $d['nproc']);
        $this->assertSame([9.5, 6.2, 4.1], $d['load']);
        $this->assertSame(10.0, $d['cpu']['id']);
        $this->assertSame(['threads' => 12, 'active' => 3], $d['mysql']);
        $this->assertSame('kdevtmpfsi', $d['processes'][0]['name']);
        $this->assertSame('a.com', $d['sites'][0]['site']);
        $this->assertCount(7, $d['ips']);
        $this->assertContains('9.9.9.9', $d['ignore']);
        $this->assertSame(['5.6.7.8'], $d['blocked']);
        $this->assertSame(['74'], $d['php_versions']);
        $this->assertSame(42, $d['queries'][0]['time']);
    }

    public function testAnalyze(): void
    {
        $a = CpuDoctor::analyze(CpuDoctor::parseDiagnose($this->sample()), ['160.25.147.108']);
        $this->assertSame('high', $a['level']);
        $this->assertSame(90.0, $a['busy']);

        $groups = array_column($a['groups'], null, 'name');
        $this->assertSame(50.0, $groups['kdevtmpfsi']['cpu']);
        $this->assertFalse($groups['kdevtmpfsi']['known']);
        $this->assertTrue($groups['php-fpm']['known']);
        $this->assertTrue($groups['kworker/0:1-events']['known']);

        $ips = array_column($a['ips'], null, 'ip');
        // Gộp qua 2 site.
        $this->assertSame(800, $ips['35.233.18.201']['requests']);
        $this->assertTrue($ips['35.233.18.201']['suggested']);
        $this->assertSame(['a.com' => 700, 'b.com' => 100], $ips['35.233.18.201']['sites']);
        // Googlebot giả bị đề xuất, Googlebot thật thì không.
        $this->assertTrue($ips['216.244.78.162']['fake_bot']);
        $this->assertTrue($ips['216.244.78.162']['suggested']);
        $this->assertFalse($ips['66.249.66.1']['suggested']);
        // Cloudflare và whitelist Fail2ban không bao giờ được đề xuất.
        $this->assertTrue($ips['173.245.48.10']['protected']);
        $this->assertFalse($ips['173.245.48.10']['suggested']);
        $this->assertFalse($ips['9.9.9.9']['suggested']);
        $this->assertFalse($ips['1.2.3.4']['suggested']);
        $this->assertTrue($a['ips'][0]['suggested']);

        $text = implode("\n", array_column($a['findings'], 1));
        $this->assertStringContainsString('Tiến trình lạ "kdevtmpfsi"', $text);
        $this->assertStringContainsString('truy vấn MySQL chạy trên 10 giây', $text);
        $this->assertStringContainsString('2 IP có dấu hiệu', $text);
    }

    private function causeSample(): string
    {
        return implode("\n", [
            "SYS\tload\t7.0 6.0 5.0",
            "SYS\tnproc\t4",
            "SYS\tmem\t7964 3543 4285",
            "SYS\tswap\t0 0",
            "SYS\tcpu\t85.0 10.0 0.0 0.0 5.0",
            "SYS\twindow\t5",
            "PROC\t100\twww\t120.0\t1.3\tphp-fpm\tphp-fpm: pool www",
            "PROC\t101\twww\t80.0\t1.3\tphp-fpm\tphp-fpm: pool www",
            "PROC\t200\twww\t60.0\t0.5\tkdevtmpfsi\t/tmp/kdevtmpfsi",
            "PROC\t300\twww\t30.0\t0.5\tphp\t/www/server/php/74/bin/php /usr/local/bin/wp cron event run --due-now --path=/www/wwwroot/c.com",
            "PROC\t301\twww\t30.0\t0.5\tphp\t/www/server/php/74/bin/php /usr/local/bin/wp cron event run --due-now --path=/www/wwwroot/c.com",
            "PROC\t400\tmysql\t40.0\t9.0\tmysqld\t/www/server/mysql/bin/mysqld",
            "PINFO\t200\t7300\tbash\t/www/wwwroot/c.com/wp-content\t/tmp/kdevtmpfsi (deleted)",
            "PINFO\t300\t900\tcron\t/root\t/www/server/php/74/bin/php",
            "SQL\t55\tuser1\tc_db\t42\tSending data\tSELECT * FROM wp_posts WHERE 1",
            "SITE\ta.com\t1000\t10",
            "SITEX\ta.com\t800\t60\t0\t0\t0\t0\t300",
            "SITEURL\ta.com\t300\t/?s=*",
            "SITEUA\ta.com\t500\tua:Mozilla/5.0 Chrome/131.0",
            "SITEUA\ta.com\t200\tbot:AhrefsBot",
            "SITE\tb.com\t300\t0",
            "SITEX\tb.com\t200\t0\t0\t0\t0\t0\t0",
            "SITE\tstatic.com\t500\t0",
            "SITEX\tstatic.com\t0\t0\t0\t0\t0\t0\t0",
            "SYS\tdone\t1",
        ]);
    }

    public function testParseSiteDetailAndProcessInfo(): void
    {
        $d = CpuDoctor::parseDiagnose($this->causeSample());
        $sites = array_column($d['sites'], null, 'site');
        $this->assertSame(800, $sites['a.com']['dynamic']);
        $this->assertSame(300, $sites['a.com']['search']);
        $this->assertSame([['count' => 300, 'path' => '/?s=*']], $sites['a.com']['urls']);
        $this->assertSame(['count' => 200, 'bot' => true, 'name' => 'AhrefsBot'], $sites['a.com']['agents'][1]);
        $this->assertSame(0, $sites['static.com']['dynamic']);
        $this->assertSame('/tmp/kdevtmpfsi (deleted)', $d['pinfo'][200]['exe']);
        $this->assertSame(900, $d['pinfo'][300]['etime']);
        // Output cũ (không có SITEX) vẫn đọc được, chi tiết để mặc định 0.
        $old = CpuDoctor::parseDiagnose("SITE\tx.com\t10\t1");
        $this->assertSame(0, $old['sites'][0]['dynamic']);
        $this->assertSame([], $old['sites'][0]['urls']);
    }

    public function testExplainCauses(): void
    {
        $a = CpuDoctor::analyze(CpuDoctor::parseDiagnose($this->causeSample()));
        $causes = array_column($a['causes'], null, 'title');

        // PHP-FPM 50% toàn máy chia theo request PHP: a.com 80%, b.com 20%; site chỉ có file tĩnh bị bỏ qua.
        $site = $causes['Website a.com (PHP)'];
        $this->assertSame(40.0, $site['share']);
        $this->assertTrue($site['estimated']);
        $this->assertSame('danger', $site['level']);
        $text = implode("\n", array_merge($site['evidence'], $site['actions']));
        $this->assertStringContainsString('trang tìm kiếm ?s= 300', $text);
        $this->assertStringContainsString('Một User-Agent trình duyệt chiếm 63%', $text);
        $this->assertStringContainsString('AhrefsBot 25%', $text);
        $this->assertStringContainsString('Cloudflare WAF', $text);
        $this->assertSame(10.0, $causes['Website b.com (PHP)']['share']);
        $this->assertStringContainsString('cache trang', implode(' ', $causes['Website b.com (PHP)']['actions']));
        $this->assertArrayNotHasKey('Website static.com (PHP)', $causes);

        $malware = $a['causes'][array_search(true, array_map(static fn ($c) => strpos($c['title'], 'kdevtmpfsi') !== false, $a['causes']), true)];
        $this->assertSame('danger', $malware['level']);
        $this->assertSame(15.0, $malware['share']);
        $this->assertStringContainsString('File chạy đã bị xoá', implode(' ', $malware['evidence']));
        $this->assertStringContainsString('c.com', implode(' ', $malware['actions']));

        $cli = $causes['WP-CLI của c.com'];
        $this->assertSame(15.0, $cli['share']);
        $this->assertSame('danger', $cli['level']);
        $this->assertStringContainsString('2 bản của cùng một lệnh chạy chồng nhau', implode(' ', $cli['evidence']));
        $this->assertStringContainsString('khởi động từ cron', $cli['evidence'][0]);
        $this->assertStringContainsString('flock -n', implode(' ', $cli['actions']));

        $this->assertSame(10.0, $causes['MySQL — chủ yếu database c_db']['share']);

        // Sắp xếp giảm dần theo phần CPU.
        $shares = array_column($a['causes'], 'share');
        $sorted = $shares;
        rsort($sorted);
        $this->assertSame($sorted, $shares);
        $this->assertSame('Website a.com (PHP)', $a['causes'][0]['title']);
    }

    public function testPhpFpmWorkersAreAttributedBySiteDirectory(): void
    {
        $a = CpuDoctor::analyze(CpuDoctor::parseDiagnose(implode("\n", [
            "SYS\tnproc\t4",
            "SYS\tcpu\t50 10 0 0 40",
            "PROC\t10\twww\t60.0\t1\tphp-fpm\tphp-fpm: pool www",
            "PROC\t11\twww\t20.0\t1\tphp-fpm\tphp-fpm: pool www",
            "PROC\t12\twww\t20.0\t1\tphp-fpm\tphp-fpm: pool www",
            "PINFO\t10\t100\tphp-fpm\t/www/wwwroot/slow.com/wp-admin\t/www/server/php/84/sbin/php-fpm",
            "PINFO\t11\t100\tphp-fpm\t/www/wwwroot/a.com\t/www/server/php/84/sbin/php-fpm",
            "SITE\ta.com\t100\t0",
            "SITEX\ta.com\t75\t0\t0\t0\t0\t0\t0",
            "SITE\tb.com\t30\t0",
            "SITEX\tb.com\t25\t0\t0\t0\t0\t0\t0",
            "SYS\tdone\t1",
        ])));
        $causes = array_column($a['causes'], null, 'title');
        // PID 12 (5%) không đọc được thư mục: chia theo request a.com 75%, b.com 25%.
        $this->assertSame(15.0, $causes['Website slow.com (PHP)']['share']);
        $this->assertStringContainsString('1 worker PHP-FPM', $causes['Website slow.com (PHP)']['evidence'][0]);
        $this->assertStringContainsString('không có request PHP', $causes['Website slow.com (PHP)']['evidence'][1]);
        $this->assertStringContainsString('slow log', $causes['Website slow.com (PHP)']['actions'][0]);
        $this->assertSame(8.8, $causes['Website a.com (PHP)']['share']);
        $this->assertArrayNotHasKey('Website b.com (PHP)', $causes);
        $this->assertSame('Website slow.com (PHP)', $a['causes'][0]['title']);
    }

    public function testSameAgentAcrossSitesIsReportedOnce(): void
    {
        $a = CpuDoctor::analyze(CpuDoctor::parseDiagnose(implode("\n", [
            "SYS\tnproc\t2",
            "SYS\tcpu\t40 5 0 0 55",
            "PROC\t10\twww\t80.0\t1\tphp-fpm\tphp-fpm: pool www",
            "SITE\ta.com\t300\t0", "SITEX\ta.com\t300\t0\t0\t0\t0\t0\t0", "SITEUA\ta.com\t250\tbot:GPTBot",
            "SITE\tb.com\t100\t0", "SITEX\tb.com\t100\t0\t0\t0\t0\t0\t0", "SITEUA\tb.com\t50\tbot:GPTBot",
            "SITEUA\tb.com\t40\tbot:Googlebot",
            "SYS\tdone\t1",
        ])));
        $causes = array_column($a['causes'], null, 'title');
        $bot = $causes['Bot GPTBot trên 2 website'];
        // PHP-FPM 40% toàn máy, GPTBot 300/400 request PHP.
        $this->assertSame(30.0, $bot['share']);
        $this->assertTrue($bot['overlap']);
        $this->assertSame('danger', $bot['level']);
        $this->assertStringContainsString('User Agent chứa "GPTBot"', $bot['actions'][0]);
        $this->assertStringContainsString('"GPTBot"', implode(' ', $causes['Website a.com (PHP)']['actions']));
        // Googlebot chỉ ở 1 site: không thành nguyên nhân chung; phần trùng không làm sinh "chưa xác định".
        $this->assertArrayNotHasKey('Bot Googlebot trên 1 website', $causes);
        $this->assertNotContains('Phần CPU chưa xác định được', array_keys($causes));
    }

    public function testUnexplainedCpu(): void
    {
        $a = CpuDoctor::analyze(CpuDoctor::parseDiagnose("SYS\tnproc\t4\nSYS\tcpu\t70 20 0 0 10\nPROC\t1\twww\t40.0\t1\tphp-fpm\tphp-fpm: pool www\nSYS\tdone\t1"));
        $titles = array_column($a['causes'], 'title');
        $this->assertContains('PHP-FPM bận nhưng log không có request động', $titles);
        $this->assertContains('Phần CPU chưa xác định được', $titles);
        $this->assertSame(80.0, end($a['causes'])['share']);
    }

    public function testFormatDurationAndSite(): void
    {
        $this->assertSame('45 giây', CpuDoctor::formatDuration(45));
        $this->assertSame('2 giờ 1 phút', CpuDoctor::formatDuration(7260));
        $this->assertSame('c.com', CpuDoctor::siteFromPath('php /www/wwwroot/c.com/wp-cron.php'));
        $this->assertSame('', CpuDoctor::siteFromPath('/tmp/x'));
    }

    public function testNormalLevel(): void
    {
        $a = CpuDoctor::analyze(CpuDoctor::parseDiagnose("SYS\tnproc\t8\nSYS\tload\t0.5 0.5 0.5\nSYS\tcpu\t3 1 0 0 96\nSYS\tdone\t1"));
        $this->assertSame('normal', $a['level']);
        $this->assertSame(0, $a['suggested_count']);
    }

    public function testFirewallScriptValidatesEntries(): void
    {
        $script = CpuDoctor::buildFirewallScript('block', ['35.233.18.201', '35.233.18.201', '2001:db8::1', '10.1.0.0/16']);
        $this->assertStringContainsString('for ip in 35.233.18.201 2001:db8::1 10.1.0.0/16; do', $script);
        $this->assertStringContainsString("comment 'cpu-doctor'", $script);
        $this->assertStringContainsString('ss -K dst "$ip"', $script);

        $this->expectException(InvalidArgumentException::class);
        CpuDoctor::buildFirewallScript('block', ['1.2.3.4; reboot']);
    }

    public function testFirewallScriptRejectsWideRangeAndBadAction(): void
    {
        try {
            CpuDoctor::buildFirewallScript('block', ['1.0.0.0/8']);
            $this->fail('Dải /8 phải bị từ chối');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('quá rộng', $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        CpuDoctor::buildFirewallScript('flush', ['1.2.3.4']);
    }

    public function testParseFirewallOutput(): void
    {
        $r = CpuDoctor::parseFirewallOutput("__CD_OK__ 1.2.3.4\n__CD_FAIL__ 5.6.7.8\n__CD_FW__ ufw\n");
        $this->assertSame(['1.2.3.4'], $r['ok']);
        $this->assertSame(['5.6.7.8'], $r['failed']);
        $this->assertSame('ufw', $r['firewall']);
        $this->assertSame('Không có ufw hoặc iptables', CpuDoctor::parseFirewallOutput("__CD_FAIL__ Không có ufw hoặc iptables\n")['error']);
    }

    public function testRestartPhpScript(): void
    {
        $this->assertStringContainsString('/etc/init.d/php-fpm-74 restart', CpuDoctor::buildRestartPhpScript('74'));
        $this->expectException(InvalidArgumentException::class);
        CpuDoctor::buildRestartPhpScript('74; rm -rf /');
    }

    public function testDiagnoseScriptWindowIsClamped(): void
    {
        $this->assertStringContainsString("W=30\n", CpuDoctor::buildDiagnoseScript(999));
        $this->assertStringContainsString("W=1\n", CpuDoctor::buildDiagnoseScript(0));
        $this->assertStringContainsString('grep "# cpu-doctor"', CpuDoctor::buildDiagnoseScript());
    }
}
