<?php

declare(strict_types=1);

use phpseclib3\Net\SSH2;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../SshAuthPause.php';
if (!defined('AAPANEL_SERVICE_MONITOR_NO_RUN')) {
    define('AAPANEL_SERVICE_MONITOR_NO_RUN', true);
}
require_once __DIR__ . '/../check_aapanel_services.php';

/** SSH2 không kết nối thật: login() trả kết quả định sẵn và đếm số lần được gọi. */
final class FakeLoginSsh extends SSH2
{
    /** @var bool|\Throwable */
    public $outcome = false;
    public $calls = 0;

    public function login($username, ...$args)
    {
        $this->calls++;
        if ($this->outcome instanceof \Throwable) {
            throw $this->outcome;
        }

        return $this->outcome;
    }
}

final class SshAuthPauseTest extends TestCase
{
    private const NOW = 1797840000;
    /** @var string */
    private $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'sshmark');
        unlink($this->file);
        SshAuthPause::setStateFile($this->file);
    }

    protected function tearDown(): void
    {
        SshAuthPause::setStateFile(null);
        @unlink($this->file);
    }

    private function ssh(string $host, bool $outcome, int $port = 22): FakeLoginSsh
    {
        $ssh = new FakeLoginSsh($host, $port, 5);
        $ssh->outcome = $outcome;

        return $ssh;
    }

    public function testWrongPasswordIsMarkedAndLaterCallsDoNotConnect(): void
    {
        $first = $this->ssh('160.25.147.106', false);
        $this->assertFalse(SshAuthPause::login($first, 'root', 'wrong', 'cpu_doctor'));
        $this->assertSame(1, $first->calls);
        $this->assertFalse(SshAuthPause::lastBlocked());
        $this->assertStringContainsString('Đã đánh dấu lỗi đăng nhập', SshAuthPause::lastMessage());

        $marks = SshAuthPause::activeMarks();
        $this->assertCount(1, $marks);
        $mark = array_values($marks)[0];
        $this->assertSame('160.25.147.106', $mark['host']);
        $this->assertSame('root', $mark['username']);
        $this->assertSame('cpu_doctor', $mark['source']);
        $this->assertSame(1, $mark['count']);
        $this->assertStringNotContainsString('wrong', (string) file_get_contents($this->file), 'Không được lưu mật khẩu');

        // Công cụ khác, cùng VPS và cùng mật khẩu sai: bị chặn, không gọi login thật.
        $second = $this->ssh('160.25.147.106', false);
        $this->assertFalse(SshAuthPause::login($second, 'root', 'wrong', 'webshell_scanner'));
        $this->assertSame(0, $second->calls);
        $this->assertTrue(SshAuthPause::lastBlocked());
        $this->assertStringContainsString('đã bị đánh dấu lỗi đăng nhập SSH', SshAuthPause::lastMessage());
        $this->assertStringContainsString('từ cpu_doctor', SshAuthPause::failureMessage('mặc định'));
    }

    public function testFixingPasswordRetriesImmediatelyAndSuccessClearsMark(): void
    {
        SshAuthPause::login($this->ssh('10.0.0.5', false), 'root', 'old', 'x');
        $this->assertCount(1, SshAuthPause::activeMarks());

        $fixed = $this->ssh('10.0.0.5', true);
        $this->assertTrue(SshAuthPause::login($fixed, 'root', 'new', 'x'));
        $this->assertSame(1, $fixed->calls, 'Mật khẩu mới phải được thử ngay');
        $this->assertSame('', SshAuthPause::lastMessage());

        // Dấu của mật khẩu cũ vẫn còn (vẫn sai), nhưng nếu mật khẩu cũ đăng nhập được thì dấu bị xoá.
        $this->assertCount(1, SshAuthPause::activeMarks());
        SshAuthPause::update(static function (array $state): array {
            foreach ($state as $key => $entry) {
                $state[$key]['until'] = time() - 1;
            }
            return $state;
        });
        $this->assertTrue(SshAuthPause::login($this->ssh('10.0.0.5', true), 'root', 'old', 'x'));
        $this->assertSame([], SshAuthPause::activeMarks());
    }

    public function testRepeatedFailuresCountAndPortIsPartOfTheKey(): void
    {
        SshAuthPause::login($this->ssh('10.0.0.6', false), 'root', 'bad', 'a', self::NOW);
        SshAuthPause::login($this->ssh('10.0.0.6', false), 'root', 'bad', 'b', self::NOW + 999999);
        $mark = array_values(SshAuthPause::load($this->file))[0];
        $this->assertSame(2, $mark['count']);
        $this->assertSame('b', $mark['source']);

        $otherPort = $this->ssh('10.0.0.6', false, 2222);
        SshAuthPause::login($otherPort, 'root', 'bad', 'c', self::NOW + 999999);
        $this->assertSame(1, $otherPort->calls, 'Cổng khác là VPS/dịch vụ khác, không bị chặn chung');
    }

    public function testConnectionErrorIsNotMarked(): void
    {
        $ssh = $this->ssh('10.0.0.7', false);
        $ssh->outcome = new \RuntimeException('Cannot connect to 10.0.0.7:22. Error 10060.');
        try {
            SshAuthPause::login($ssh, 'root', 'x', 'test');
            $this->fail('Exception kết nối phải được ném lại');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Cannot connect', $exception->getMessage());
        }
        $this->assertSame([], SshAuthPause::activeMarks());
    }

    public function testRealConnectionRefusedIsNotMarked(): void
    {
        // phpseclib thật, cổng 1 trên máy này đóng: lỗi kết nối, không đánh dấu.
        $result = checkAaPanelServices(['ip' => '127.0.0.1', 'ssh_port' => 1, 'username' => 'root', 'password' => 'x']);
        $this->assertSame('offline', $result['ssh_status']);
        $this->assertSame([], SshAuthPause::activeMarks());
    }

    public function testServiceMonitorSkipsMarkedVpsWithoutConnecting(): void
    {
        SshAuthPause::login($this->ssh('192.0.2.10', false), 'root', 'wrong', 'cron_manager');

        $started = microtime(true);
        $result = checkAaPanelServices(['ip' => '192.0.2.10', 'username' => 'root', 'password' => 'wrong']);
        $this->assertLessThan(1.0, microtime(true) - $started, 'Không được mở kết nối SSH khi đang bị đánh dấu');
        $this->assertSame('auth_paused', $result['ssh_status']);
        $this->assertStringContainsString('từ cron_manager', $result['error']);
    }

    public function testStateFileHelpers(): void
    {
        $this->assertSame(SshAuthPause::DEFAULT_SECONDS, SshAuthPause::secondsFromHours(''));
        $this->assertSame(7200, SshAuthPause::secondsFromHours('2'));
        $this->assertSame(SshAuthPause::MIN_SECONDS, SshAuthPause::secondsFromHours('0'));
        $this->assertSame(SshAuthPause::MAX_SECONDS, SshAuthPause::secondsFromHours('9999'));

        file_put_contents($this->file, 'not json');
        $this->assertSame([], SshAuthPause::load($this->file));
        file_put_contents($this->file, '{"bad key": {"until": 1}}');
        $this->assertSame([], SshAuthPause::load($this->file));
        SshAuthPause::save($this->file, []);
        $this->assertSame('{}', file_get_contents($this->file));
    }
}
