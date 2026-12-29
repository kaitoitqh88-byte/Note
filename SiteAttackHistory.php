<?php

declare(strict_types=1);

/**
 * Lưu các website từng bị tấn công theo từng VPS để những lần quét sau kiểm tra trước.
 * Chỉ lưu IP VPS, tên website và số đếm; không có mật khẩu hay IP khách.
 */
final class SiteAttackHistory
{
    /** Website không bị tấn công trong khoảng này thì tự ra khỏi danh sách ưu tiên. */
    public const KEEP_DAYS = 30;
    /** Bản quét nhìn lại 2 giờ, nên các lần quét sát nhau vẫn tính là một đợt. */
    public const NEW_WAVE_SECONDS = 7200;

    private string $file;

    public function __construct(string $file)
    {
        $this->file = $file;
    }

    /** @return array<string,array<string,array{first:int,last:int,times:int,brute:int,scan:int,peak:int}>> ip VPS => website => thống kê */
    public function all(?int $now = null): array
    {
        $text = is_file($this->file) ? file_get_contents($this->file) : '';

        return self::prune(self::decode((string) $text), $now ?? time());
    }

    /** @return array<string,array{first:int,last:int,times:int,brute:int,scan:int,peak:int}> mới bị tấn công nhất trước */
    public function forVps(string $ip, ?int $now = null): array
    {
        $sites = $this->all($now)[$ip] ?? [];
        uasort($sites, static fn (array $a, array $b): int => [$b['last'], $b['times']] <=> [$a['last'], $a['times']]);

        return $sites;
    }

    /**
     * Ghi kết quả một lần quét.
     *
     * @param array<int,array{site:string,brute:int,scan:int,peak:int,attacked:bool}> $rows
     * @param string[] $missing website đã yêu cầu quét nhưng không còn trên VPS
     * @return array<string,array{first:int,last:int,times:int,brute:int,scan:int,peak:int}> danh sách ưu tiên mới của VPS
     */
    public function record(string $ip, array $rows, array $missing = [], ?int $now = null): array
    {
        $now = $now ?? time();
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Không tạo được thư mục lưu lịch sử tấn công.');
        }
        if (!is_file($dir . '/.htaccess')) {
            file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }
        // Nhiều VPS được quét song song nên phải khóa từ lúc đọc đến lúc ghi xong.
        $handle = fopen($this->file, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Không ghi được lịch sử tấn công.');
        }
        try {
            $data = self::prune(self::decode((string) stream_get_contents($handle)), $now);
            foreach ($missing as $site) {
                unset($data[$ip][$site]);
            }
            foreach ($rows as $row) {
                if (!$row['attacked']) {
                    continue;
                }
                $old = $data[$ip][$row['site']] ?? null;
                $data[$ip][$row['site']] = [
                    'first' => $old['first'] ?? $now,
                    'last' => $now,
                    'times' => $old === null ? 1 : $old['times'] + ($now - $old['last'] > self::NEW_WAVE_SECONDS ? 1 : 0),
                    'brute' => $row['brute'],
                    'scan' => $row['scan'],
                    'peak' => $row['peak'],
                ];
            }
            $data = array_filter($data);
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, json_encode((object) $data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return $data[$ip] ?? [];
    }

    private static function decode(string $text): array
    {
        $data = json_decode($text, true);
        $result = [];
        foreach (is_array($data) ? $data : [] as $ip => $sites) {
            foreach (is_array($sites) ? $sites : [] as $site => $item) {
                if (!is_array($item) || !SiteAttackBlocker::isValidSiteName((string) $site)) {
                    continue;
                }
                foreach (['first', 'last', 'times', 'brute', 'scan', 'peak'] as $key) {
                    $result[$ip][$site][$key] = (int) ($item[$key] ?? 0);
                }
            }
        }

        return $result;
    }

    private static function prune(array $data, int $now): array
    {
        foreach ($data as $ip => $sites) {
            $data[$ip] = array_filter($sites, static fn (array $item): bool => $now - $item['last'] <= self::KEEP_DAYS * 86400);
        }

        return array_filter($data);
    }
}
