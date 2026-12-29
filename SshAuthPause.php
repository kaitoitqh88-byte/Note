<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/tool_env.php';

/**
 * Đánh dấu lỗi đăng nhập SSH, dùng chung cho mọi công cụ trong dự án.
 *
 * Mỗi lần đăng nhập sai, fail2ban trên VPS đếm và (sau vài lần) chặn IP của máy chạy công cụ trong 1 giờ;
 * công cụ thử lại sau khi được mở là bị chặn tiếp. Vì vậy mọi chỗ đăng nhập SSH đi qua SshAuthPause::login():
 * - sai tài khoản/mật khẩu: ghi dấu "lỗi đăng nhập" cho VPS và không thử lại trong một khoảng thời gian;
 * - đang có dấu: trả false ngay, không mở kết nối;
 * - đăng nhập được: xoá dấu.
 *
 * Khoá của dấu là mã băm của host, cổng, tài khoản và mật khẩu/khoá (không lưu mật khẩu). Sửa mật khẩu trong
 * vps.json làm đổi khoá nên lần sau thử lại ngay. Lỗi kết nối (timeout, cổng đóng) không bị đánh dấu.
 */
final class SshAuthPause
{
    public const DEFAULT_SECONDS = 21600; // 6 giờ
    public const MIN_SECONDS = 600;
    public const MAX_SECONDS = 604800; // 7 ngày

    /** @var string|null đổi được trong test */
    private static $stateFile = null;
    /** @var string */
    private static $lastMessage = '';
    /** @var bool */
    private static $lastBlocked = false;

    public static function setStateFile(?string $file): void
    {
        self::$stateFile = $file;
    }

    public static function stateFile(): string
    {
        return self::$stateFile ?? __DIR__ . '/ssh_login_failures.json';
    }

    /** Số giây tạm dừng: SSH_LOGIN_FAIL_PAUSE_HOURS (hoặc tên cũ AAPANEL_MONITOR_AUTH_PAUSE_HOURS) trong .env, mặc định 6 giờ. */
    public static function pauseSeconds(): int
    {
        $hours = toolEnv('SSH_LOGIN_FAIL_PAUSE_HOURS');
        if ($hours === '') {
            $hours = toolEnv('AAPANEL_MONITOR_AUTH_PAUSE_HOURS');
        }

        return self::secondsFromHours($hours);
    }

    public static function fingerprint(string $host, int $port, string $username, string $secret): string
    {
        return hash('sha256', 'ssh-auth-pause' . "\0" . strtolower($host) . "\0" . $port . "\0" . $username . "\0" . $secret);
    }

    /** Số giây tạm dừng từ cấu hình (giờ); giá trị rỗng hoặc sai thì dùng mặc định, luôn nằm trong [MIN, MAX]. */
    public static function secondsFromHours(string $hours): int
    {
        $hours = trim($hours);
        if ($hours === '' || !is_numeric($hours)) {
            return self::DEFAULT_SECONDS;
        }

        return max(self::MIN_SECONDS, min(self::MAX_SECONDS, (int) round((float) $hours * 3600)));
    }

    /**
     * Đăng nhập SSH/SFTP qua phpseclib có đánh dấu lỗi đăng nhập. Trả về như $ssh->login(); lỗi kết nối vẫn ném exception.
     * @param \phpseclib3\Net\SSH2 $ssh
     * @param mixed $credential mật khẩu (string) hoặc khoá phpseclib
     */
    public static function login($ssh, string $username, $credential, string $source = '', ?int $now = null): bool
    {
        self::$lastMessage = '';
        self::$lastBlocked = false;
        $secret = self::credentialId($credential);
        [$host, $port] = self::target($ssh);
        if ($secret === null || $host === '') {
            return (bool) $ssh->login($username, $credential);
        }
        $now = $now ?? time();
        $fingerprint = self::fingerprint($host, $port, $username, $secret);

        $mark = self::active(self::load(self::stateFile()), $fingerprint, $now);
        if ($mark !== null) {
            self::$lastBlocked = true;
            self::$lastMessage = sprintf(
                'VPS %s đã bị đánh dấu lỗi đăng nhập SSH (sai tài khoản/mật khẩu lúc %s%s, %d lần). Tạm không thử lại tới %s để fail2ban không chặn IP. Sửa mật khẩu trong vps.json thì thử lại ngay.',
                $host,
                date('d/m H:i', $mark['failed_at']),
                $mark['source'] !== '' ? ', từ ' . $mark['source'] : '',
                max(1, $mark['count']),
                date('d/m H:i', $mark['until'])
            );
            return false;
        }

        if ($ssh->login($username, $credential)) {
            if (self::active(self::load(self::stateFile()), $fingerprint, 0) !== null) {
                self::update(static function (array $state) use ($fingerprint): array {
                    return self::clear($state, $fingerprint);
                });
            }
            return true;
        }

        $seconds = self::pauseSeconds();
        self::update(static function (array $state) use ($fingerprint, $host, $port, $username, $source, $now, $seconds): array {
            return self::recordFailure($state, $fingerprint, $host, $now, $seconds, $port, $username, $source);
        });
        self::$lastMessage = sprintf(
            'Đăng nhập SSH vào %s thất bại (sai tài khoản/mật khẩu). Đã đánh dấu lỗi đăng nhập, tạm không thử lại tới %s để fail2ban không chặn IP. Sửa mật khẩu trong vps.json thì thử lại ngay.',
            $host,
            date('d/m H:i', $now + $seconds)
        );

        return false;
    }

    /** Thông báo của lần login() gần nhất (rỗng nếu thành công hoặc không đánh dấu được). */
    public static function lastMessage(): string
    {
        return self::$lastMessage;
    }

    /** true nếu lần login() gần nhất bị chặn vì đang có dấu lỗi đăng nhập (không hề kết nối). */
    public static function lastBlocked(): bool
    {
        return self::$lastBlocked;
    }

    /** Thông báo lỗi để hiển thị: chi tiết đánh dấu nếu có, không thì thông báo mặc định của công cụ. */
    public static function failureMessage(string $default): string
    {
        return self::$lastMessage !== '' ? self::$lastMessage : $default;
    }

    /** @return array<string, array{host:string,port:int,username:string,source:string,failed_at:int,until:int,count:int}> các dấu còn hiệu lực */
    public static function activeMarks(?int $now = null): array
    {
        return self::prune(self::load(self::stateFile()), $now ?? time());
    }

    /** @return array<string, array{host:string,port:int,username:string,source:string,failed_at:int,until:int,count:int}> */
    public static function load(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }

        return self::decode((string) file_get_contents($file));
    }

    public static function save(string $file, array $state): void
    {
        if (file_put_contents($file, self::encode($state), LOCK_EX) === false) {
            throw new RuntimeException('Không ghi được file đánh dấu lỗi đăng nhập SSH.');
        }
    }

    /** Đọc - sửa - ghi file trạng thái dưới khoá file, để nhiều công cụ chạy cùng lúc không ghi đè nhau. */
    public static function update(callable $change): array
    {
        $handle = @fopen(self::stateFile(), 'c+');
        if ($handle === false) {
            return [];
        }
        try {
            flock($handle, LOCK_EX);
            $state = self::decode((string) stream_get_contents($handle));
            $state = self::prune($change($state), time());
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, self::encode($state));
            fflush($handle);

            return $state;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Dấu còn hiệu lực của fingerprint, hoặc null. */
    public static function active(array $state, string $fingerprint, int $now): ?array
    {
        $entry = $state[$fingerprint] ?? null;

        return is_array($entry) && (int) $entry['until'] > $now ? $entry : null;
    }

    public static function recordFailure(array $state, string $fingerprint, string $host, int $now, int $seconds, int $port = 22, string $username = '', string $source = ''): array
    {
        $previous = $state[$fingerprint] ?? null;
        $state[$fingerprint] = [
            'host' => $host,
            'port' => $port,
            'username' => $username,
            'source' => $source,
            'failed_at' => $now,
            'until' => $now + max(0, $seconds),
            'count' => (is_array($previous) ? (int) $previous['count'] : 0) + 1,
        ];

        return $state;
    }

    public static function clear(array $state, string $fingerprint): array
    {
        unset($state[$fingerprint]);

        return $state;
    }

    /** Bỏ các dấu đã hết hạn (mật khẩu cũ đã đổi cũng tự rơi khỏi file). */
    public static function prune(array $state, int $now): array
    {
        return array_filter($state, static function (array $entry) use ($now): bool {
            return (int) $entry['until'] > $now;
        });
    }

    /** Mã nhận diện thông tin đăng nhập: mật khẩu, hoặc fingerprint của khoá; null nếu không nhận diện được. */
    private static function credentialId($credential): ?string
    {
        if (is_string($credential)) {
            return $credential === '' ? null : $credential;
        }
        if (is_object($credential) && method_exists($credential, 'getPublicKey')) {
            try {
                return 'key:' . $credential->getPublicKey()->getFingerprint('sha256');
            } catch (Throwable $exception) {
                return null;
            }
        }

        return null;
    }

    /** host, port mà đối tượng SSH2/SFTP sẽ kết nối (thuộc tính private của phpseclib, đọc bằng closure trong phạm vi lớp). */
    private static function target($ssh): array
    {
        $class = '\\phpseclib3\\Net\\SSH2';
        if (!is_object($ssh) || !($ssh instanceof $class)) {
            return ['', 22];
        }
        $read = \Closure::bind(function (): array {
            return [(string) $this->host, (int) $this->port];
        }, $ssh, ltrim($class, '\\'));

        return $read();
    }

    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $state = [];
        foreach ($decoded as $key => $entry) {
            if (is_string($key) && preg_match('/^[a-f0-9]{64}$/', $key) === 1 && is_array($entry)) {
                $state[$key] = [
                    'host' => (string) ($entry['host'] ?? ''),
                    'port' => (int) ($entry['port'] ?? 22),
                    'username' => (string) ($entry['username'] ?? ''),
                    'source' => (string) ($entry['source'] ?? ''),
                    'failed_at' => (int) ($entry['failed_at'] ?? 0),
                    'until' => (int) ($entry['until'] ?? 0),
                    'count' => (int) ($entry['count'] ?? 1),
                ];
            }
        }

        return $state;
    }

    private static function encode(array $state): string
    {
        return $state === [] ? '{}' : (string) json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
