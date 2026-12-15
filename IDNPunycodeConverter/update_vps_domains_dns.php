<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli'
    && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../CloudflareAPI.php';

function vpsDnsNormalizeDomain($value): ?string
{
    if (!is_string($value)) {
        return null;
    }

    $domain = strtolower(rtrim(trim($value), '.'));
    if ($domain === '' || filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        return null;
    }

    return $domain;
}

function vpsDnsLoadAssignments(string $mapPath): array
{
    if (!is_file($mapPath) || !is_readable($mapPath)) {
        throw new RuntimeException('Không tìm thấy hoặc không đọc được file vps_domains_map.json.');
    }

    try {
        $map = json_decode((string) file_get_contents($mapPath), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException('File vps_domains_map.json không phải JSON hợp lệ.', 0, $e);
    }

    if (!is_array($map) || !isset($map['by_vps']) || !is_array($map['by_vps'])) {
        throw new RuntimeException('Cấu trúc vps_domains_map.json không hợp lệ: thiếu by_vps.');
    }
    if (!isset($map['total_vps']) || (int) $map['total_vps'] !== count($map['by_vps'])) {
        throw new RuntimeException('Metadata total_vps không khớp số VPS trong map; hãy tạo lại map trước khi tiếp tục.');
    }

    $domainIps = [];
    $invalidDomains = [];
    $listedDomainCount = 0;

    foreach ($map['by_vps'] as $entry) {
        if (!is_array($entry) || !isset($entry['ip']) || !is_string($entry['ip'])) {
            throw new RuntimeException('Một VPS trong map thiếu IP hợp lệ.');
        }

        $ip = trim($entry['ip']);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new RuntimeException('Map chứa IP VPS không hợp lệ: ' . $ip);
        }
        if (!isset($entry['domains']) || !is_array($entry['domains'])) {
            throw new RuntimeException('Một VPS trong map thiếu danh sách domains hợp lệ.');
        }

        foreach ($entry['domains'] as $rawDomain) {
            $listedDomainCount++;
            $domain = vpsDnsNormalizeDomain($rawDomain);
            if ($domain === null) {
                $invalidDomains[] = is_scalar($rawDomain) ? (string) $rawDomain : '[non-string domain]';
                continue;
            }
            $domainIps[$domain][$ip] = true;
        }
    }

    $assignments = [];
    $conflicts = [];
    foreach ($domainIps as $domain => $ips) {
        $ips = array_keys($ips);
        if (count($ips) > 1) {
            sort($ips);
            $conflicts[$domain] = $ips;
            continue;
        }
        $assignments[$domain] = $ips[0];
    }
    ksort($assignments);
    ksort($conflicts);

    return [
        'assignments' => $assignments,
        'conflicts' => $conflicts,
        'invalid_domains' => $invalidDomains,
        'listed_domains' => $listedDomainCount,
        'unique_domains' => count($domainIps),
        'vps_count' => count($map['by_vps']),
    ];
}

function vpsDnsGetAllZones(CloudflareAPI $api): array
{
    $zonesByName = [];
    $ambiguousNames = [];
    $perPage = 100;
    $maxPages = 100;
    $totalPages = null;

    for ($page = 1; $page <= $maxPages; $page++) {
        $response = $api->listZones($page, $perPage, false);
        if (!is_array($response) || empty($response['success']) || !isset($response['result']) || !is_array($response['result'])) {
            throw new RuntimeException('Không thể tải đầy đủ danh sách Cloudflare zones.');
        }

        foreach ($response['result'] as $zone) {
            if (!is_array($zone) || empty($zone['id']) || empty($zone['name'])) {
                throw new RuntimeException('Cloudflare trả về zone thiếu ID hoặc tên.');
            }
            $name = vpsDnsNormalizeDomain($zone['name']);
            if ($name === null) {
                throw new RuntimeException('Cloudflare trả về tên zone không hợp lệ.');
            }
            if (isset($ambiguousNames[$name])) {
                continue;
            }
            if (isset($zonesByName[$name]) && $zonesByName[$name]['id'] !== $zone['id']) {
                unset($zonesByName[$name]);
                $ambiguousNames[$name] = true;
                continue;
            }
            $zonesByName[$name] = ['id' => (string) $zone['id'], 'name' => $name];
        }

        if (isset($response['result_info']['total_pages'])) {
            $totalPages = (int) $response['result_info']['total_pages'];
            if ($page >= $totalPages) {
                break;
            }
        } elseif (count($response['result']) < $perPage) {
            break;
        }

        if ($page === $maxPages) {
            throw new RuntimeException('Danh sách Cloudflare zones vượt giới hạn phân trang an toàn.');
        }
        usleep(300000);
    }

    return [
        'by_name' => $zonesByName,
        'ambiguous_names' => array_keys($ambiguousNames),
    ];
}

function vpsDnsGetARecords(CloudflareAPI $api, string $zoneId, string $domain): array
{
    $records = [];
    $perPage = 100;
    $maxPages = 50;
    $totalPages = null;

    for ($page = 1; $page <= $maxPages; $page++) {
        $response = $api->getDNSRecords($zoneId, [
            'type' => 'A',
            'name' => $domain,
            'page' => $page,
            'per_page' => $perPage,
        ], false);

        if (!is_array($response) || empty($response['success']) || !isset($response['result']) || !is_array($response['result'])) {
            throw new RuntimeException('Không thể đọc DNS A record cho ' . $domain . '.');
        }

        foreach ($response['result'] as $record) {
            if (!is_array($record)) {
                throw new RuntimeException('Cloudflare trả về DNS record không hợp lệ cho ' . $domain . '.');
            }
            $recordName = vpsDnsNormalizeDomain($record['name'] ?? null);
            if (($record['type'] ?? null) === 'A' && $recordName === $domain) {
                $records[] = $record;
            }
        }

        if (isset($response['result_info']['total_pages'])) {
            $totalPages = (int) $response['result_info']['total_pages'];
            if ($page >= $totalPages) {
                break;
            }
        } elseif (count($response['result']) < $perPage) {
            break;
        }

        if ($page === $maxPages) {
            throw new RuntimeException('Danh sách DNS record của ' . $domain . ' vượt giới hạn phân trang an toàn.');
        }
        usleep(300000);
    }

    return $records;
}

function vpsDnsBuildPlan(CloudflareAPI $api, array $map): array
{
    $zoneResults = vpsDnsGetAllZones($api);
    $zones = $zoneResults['by_name'];
    $ambiguousZones = array_fill_keys($zoneResults['ambiguous_names'], true);
    $plan = [
        'updates' => [],
        'unchanged' => 0,
        'missing_zones' => [],
        'ambiguous_zones' => [],
        'missing_a_records' => [],
        'conflicts' => $map['conflicts'],
        'invalid_domains' => $map['invalid_domains'],
        'listed_domains' => $map['listed_domains'],
        'unique_domains' => $map['unique_domains'],
        'assignments' => count($map['assignments']),
        'zone_count' => count($zones),
        'ambiguous_zone_count' => count($zoneResults['ambiguous_names']),
        'vps_count' => $map['vps_count'],
    ];

    $scanned = 0;
    foreach ($map['assignments'] as $domain => $ip) {
        $scanned++;
        if ($scanned % 100 === 0) {
            fwrite(STDERR, "Đã kiểm tra {$scanned}/{$plan['assignments']} domain...\n");
        }
        if (isset($ambiguousZones[$domain])) {
            $plan['ambiguous_zones'][] = $domain;
            continue;
        }
        if (!isset($zones[$domain])) {
            $plan['missing_zones'][] = $domain;
            continue;
        }

        $records = vpsDnsGetARecords($api, $zones[$domain]['id'], $domain);
        if (!$records) {
            $plan['missing_a_records'][] = $domain;
            continue;
        }

        foreach ($records as $record) {
            if (empty($record['id'])) {
                throw new RuntimeException('DNS A record thiếu ID cho ' . $domain . '; đã dừng trước khi cập nhật.');
            }

            $currentIp = (string) ($record['content'] ?? '');
            if ($currentIp === $ip) {
                $plan['unchanged']++;
                continue;
            }

            $recordData = [
                'type' => 'A',
                'name' => $domain,
                'content' => $ip,
                'ttl' => $record['ttl'] ?? 1,
            ];
            foreach (['proxied', 'comment', 'tags', 'settings'] as $field) {
                if (array_key_exists($field, $record)) {
                    $recordData[$field] = $record[$field];
                }
            }

            $plan['updates'][] = [
                'domain' => $domain,
                'zone_id' => $zones[$domain]['id'],
                'record_id' => (string) $record['id'],
                'old_ip' => $currentIp,
                'new_ip' => $ip,
                'record_data' => $recordData,
            ];
        }

        usleep(150000);
    }

    return $plan;
}

function vpsDnsPrintPlan(array $plan, bool $verbose): void
{
    echo "VPS blocks: {$plan['vps_count']}\n";
    echo "Domain entries: {$plan['listed_domains']}; unique: {$plan['unique_domains']}; usable assignments: {$plan['assignments']}\n";
    echo "Skipped conflicting domains: " . count($plan['conflicts']) . "\n";
    echo "Invalid domain entries: " . count($plan['invalid_domains']) . "\n";
    echo "Cloudflare zones checked: {$plan['zone_count']}\n";
    echo "Ambiguous Cloudflare zone names: {$plan['ambiguous_zone_count']}\n";
    echo "Domains with ambiguous duplicate zones: " . count($plan['ambiguous_zones']) . "\n";
    echo "Domains without exact Cloudflare zone: " . count($plan['missing_zones']) . "\n";
    echo "Domains without existing apex A record: " . count($plan['missing_a_records']) . "\n";
    echo "A records already matching: {$plan['unchanged']}\n";
    echo "A records to update: " . count($plan['updates']) . "\n";

    if (!$verbose) {
        $samples = array_slice($plan['updates'], 0, 20);
        foreach ($samples as $update) {
            echo "  {$update['domain']}: {$update['old_ip']} -> {$update['new_ip']}\n";
        }
        if (count($plan['updates']) > count($samples)) {
            echo '  ... ' . (count($plan['updates']) - count($samples)) . " more (use --verbose to list all)\n";
        }
        return;
    }

    foreach ($plan['updates'] as $update) {
        echo "  {$update['domain']}: {$update['old_ip']} -> {$update['new_ip']}\n";
    }
    foreach ($plan['conflicts'] as $domain => $ips) {
        echo '  CONFLICT ' . $domain . ': ' . implode(', ', $ips) . "\n";
    }
    foreach ($plan['missing_zones'] as $domain) {
        echo "  NO ZONE {$domain}\n";
    }
    foreach ($plan['ambiguous_zones'] as $domain) {
        echo "  AMBIGUOUS ZONE {$domain}\n";
    }
    foreach ($plan['missing_a_records'] as $domain) {
        echo "  NO A RECORD {$domain}\n";
    }
    foreach ($plan['invalid_domains'] as $domain) {
        echo "  INVALID DOMAIN {$domain}\n";
    }
}

function vpsDnsApplyPlan(CloudflareAPI $api, array $updates): array
{
    $updated = 0;
    $failed = null;
    $total = count($updates);

    foreach ($updates as $index => $update) {
        try {
            $response = $api->updateDNSRecordAdvanced(
                $update['zone_id'],
                $update['record_id'],
                $update['record_data']
            );
            if (!is_array($response) || empty($response['success'])) {
                $errors = is_array($response) ? json_encode($response['errors'] ?? $response) : 'Phản hồi không hợp lệ';
                $failed = $update['domain'] . ': ' . $errors;
                break;
            }
            $updated++;
        } catch (Throwable $e) {
            $failed = $update['domain'] . ': ' . $e->getMessage();
            break;
        }

        if (($index + 1) % 100 === 0 || $index + 1 === $total) {
            fwrite(STDERR, "Đã cập nhật {$updated}/{$total} record...\n");
        }
        if ($index + 1 < $total) {
            usleep(300000);
        }
    }

    return ['updated' => $updated, 'failed' => $failed, 'remaining' => $total - $updated - ($failed === null ? 0 : 1)];
}

function vpsDnsPrintUsage(): void
{
    echo "Cập nhật apex A records trên Cloudflare theo vps_domains_map.json\n\n";
    echo "Usage:\n";
    echo "  php update_vps_domains_dns.php --validate-map\n";
    echo "  php update_vps_domains_dns.php [--dry-run] [--verbose]\n";
    echo "  php update_vps_domains_dns.php --apply [--verbose]\n\n";
    echo "Mặc định là dry-run. --apply yêu cầu nhập chính xác câu xác nhận trước khi ghi.\n";
    echo "Chỉ cập nhật A record đã tồn tại tại tên domain chính xác; không tạo record thiếu,\n";
    echo "không sửa subdomain hoặc các loại record khác. Domain có IP xung đột sẽ bị bỏ qua.\n";
}

function vpsDnsRun(array $args): int
{
    $selectedMode = null;
    $verbose = false;
    foreach ($args as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            vpsDnsPrintUsage();
            return 0;
        }
        if (in_array($arg, ['--apply', '--dry-run', '--validate-map'], true)) {
            if ($selectedMode !== null) {
                fwrite(STDERR, "Chỉ được chọn một trong --apply, --dry-run, --validate-map.\n");
                return 2;
            }
            $selectedMode = $arg === '--apply' ? 'apply' : ($arg === '--validate-map' ? 'validate' : 'dry-run');
        } elseif ($arg === '--verbose') {
            $verbose = true;
        } else {
            fwrite(STDERR, "Tham số không hợp lệ: {$arg}\n");
            vpsDnsPrintUsage();
            return 2;
        }
    }
    $mode = $selectedMode ?? 'dry-run';

    try {
        $map = vpsDnsLoadAssignments(__DIR__ . '/vps_domains_map.json');
        if ($mode === 'validate') {
            echo 'Listed domains: ' . $map['listed_domains'] . "\n";
            echo 'Unique domains: ' . $map['unique_domains'] . "\n";
            echo 'Usable assignments: ' . count($map['assignments']) . "\n";
            echo 'Conflicting domains skipped: ' . count($map['conflicts']) . "\n";
            echo 'Invalid domain entries skipped: ' . count($map['invalid_domains']) . "\n";
            if ($verbose) {
                foreach ($map['conflicts'] as $domain => $ips) {
                    echo '  CONFLICT ' . $domain . ': ' . implode(', ', $ips) . "\n";
                }
                foreach ($map['invalid_domains'] as $domain) {
                    echo "  INVALID DOMAIN {$domain}\n";
                }
            }
            return 0;
        }

        $api = new CloudflareAPI(null, null, 100, false);
        $plan = vpsDnsBuildPlan($api, $map);
        vpsDnsPrintPlan($plan, $verbose);

        if ($mode !== 'apply' || !$plan['updates']) {
            return 0;
        }

        $expected = 'UPDATE ' . count($plan['updates']);
        fwrite(STDOUT, "Để áp dụng, nhập chính xác \"{$expected}\": ");
        $confirmation = trim((string) fgets(STDIN));
        if (!hash_equals($expected, $confirmation)) {
            echo "Đã hủy; không có DNS record nào được cập nhật.\n";
            return 0;
        }

        $result = vpsDnsApplyPlan($api, $plan['updates']);
        echo "Updated: {$result['updated']}\n";
        if ($result['failed'] !== null) {
            fwrite(STDERR, "Dừng khi gặp lỗi: {$result['failed']}\n");
            fwrite(STDERR, "Còn {$result['remaining']} record chưa xử lý; có thể chạy lại sau khi kiểm tra trạng thái DNS.\n");
            return 1;
        }
        return 0;
    } catch (Throwable $e) {
        fwrite(STDERR, 'Lỗi: ' . $e->getMessage() . "\n");
        return 1;
    }
}

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(vpsDnsRun(array_slice($argv, 1)));
}
