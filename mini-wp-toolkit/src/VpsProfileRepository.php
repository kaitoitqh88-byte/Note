<?php
declare(strict_types=1);

final class VpsProfileRepository
{
    private string $filePath;

    public function __construct(?string $filePath = null)
    {
        $this->filePath = $filePath ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'vps.json';
    }

    public function listProfiles(): array
    {
        $profiles = $this->readProfiles();
        $result = [];

        foreach ($profiles as $id => $profile) {
            if (!is_array($profile) || filter_var((string) ($profile['ip'] ?? ''), FILTER_VALIDATE_IP) === false) {
                continue;
            }

            $name = trim((string) ($profile['name'] ?? ''));
            $result[] = [
                'id' => (string) $id,
                'ip' => (string) $profile['ip'],
                'label' => ($name !== '' ? $name . ' — ' : '') . (string) $profile['ip'],
            ];
        }

        usort($result, static function (array $left, array $right): int {
            $leftIp = inet_pton($left['ip']);
            $rightIp = inet_pton($right['ip']);

            if ($leftIp === false || $rightIp === false) {
                return strnatcasecmp($left['ip'], $right['ip']);
            }

            return strcmp($leftIp, $rightIp);
        });

        return $result;
    }

    public function getProfile(string $id): array
    {
        if ($id === '' || !ctype_digit($id)) {
            throw new InvalidArgumentException('Select a VPS profile.');
        }

        $profiles = $this->readProfiles();
        $profile = $profiles[(int) $id] ?? null;
        if (!is_array($profile)) {
            throw new InvalidArgumentException('The selected VPS profile was not found in vps.json.');
        }
        $verifyTls = $profile['aapanel_verify_tls'] ?? null;
        if ($verifyTls !== null && !is_bool($verifyTls)) {
            throw new RuntimeException('The selected VPS profile aapanel_verify_tls value must be a JSON boolean.');
        }

        $ip = trim((string) ($profile['ip'] ?? ''));
        $password = (string) ($profile['password'] ?? '');
        $apiKey = trim((string) (
            $profile['aapanel_keyapi']
            ?? $profile['api_key']
            ?? $profile['x_http_token']
            ?? $profile['api_token']
            ?? ''
        ));

        if (filter_var($ip, FILTER_VALIDATE_IP) === false || $password === '') {
            throw new RuntimeException('The selected VPS profile must include a valid IP and root SSH password.');
        }
        if ($apiKey === '') {
            throw new RuntimeException('The selected VPS profile does not have an aaPanel API key.');
        }

        $panelUrl = trim((string) (
            $profile['aapanel_api_url']
            ?? $profile['aapanel_url']
            ?? $profile['panel_url']
            ?? $profile['info']
            ?? ''
        ));
        if ($panelUrl === '' || !preg_match('#^https?://#i', $panelUrl)) {
            if (preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?(?:\/[a-z0-9._\/-]*)?$/i', $panelUrl)) {
                $panelUrl = 'http://' . $panelUrl;
            } else {
                $panelUrl = 'http://' . $ip . ':8888';
            }
        }

        $parts = parse_url($panelUrl);
        if (!is_array($parts) || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            throw new RuntimeException('The aaPanel URL in the selected VPS profile is invalid.');
        }

        return [
            'ip' => $ip,
            'username' => 'root',
            'password' => $password,
            'ssh_port' => max(1, min(65535, (int) ($profile['ssh_port'] ?? 22))),
            'api_key' => $apiKey,
            'api_secret' => trim((string) ($profile['aapanel_api_secret'] ?? $profile['api_secret'] ?? '')) ?: $apiKey,
            'panel_url' => rtrim($panelUrl, '/'),
            'aapanel_ca_bundle' => trim((string) ($profile['aapanel_ca_bundle'] ?? '')),
            'aapanel_verify_tls' => $verifyTls,
        ];
    }

    public function getSshProfile(string $id): array
    {
        if ($id === '' || !ctype_digit($id)) {
            throw new InvalidArgumentException('Select a VPS profile.');
        }

        $profiles = $this->readProfiles();
        $profile = $profiles[(int) $id] ?? null;
        if (!is_array($profile)) {
            throw new InvalidArgumentException('The selected VPS profile was not found in vps.json.');
        }

        $ip = trim((string) ($profile['ip'] ?? ''));
        $password = (string) ($profile['password'] ?? '');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || $password === '') {
            throw new RuntimeException('The selected VPS profile must include a valid IP and root SSH password.');
        }

        return [
            'ip' => $ip,
            'username' => 'root',
            'password' => $password,
            'ssh_port' => max(1, min(65535, (int) ($profile['ssh_port'] ?? 22))),
        ];
    }

    private function readProfiles(): array
    {
        if (!is_file($this->filePath) || !is_readable($this->filePath)) {
            throw new RuntimeException('The VPS profile file vps.json is missing or unreadable.');
        }

        $contents = file_get_contents($this->filePath);
        if ($contents === false) {
            throw new RuntimeException('Could not read the VPS profile file vps.json.');
        }
        if (strncmp($contents, "\xEF\xBB\xBF", 3) === 0) {
            $contents = substr($contents, 3);
        }

        try {
            $profiles = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('The VPS profile file vps.json contains invalid JSON.', 0, $exception);
        }
        if (!is_array($profiles)) {
            throw new RuntimeException('The VPS profile file vps.json must contain a JSON array.');
        }

        return $profiles;
    }
}
