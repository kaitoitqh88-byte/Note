<?php
declare(strict_types=1);

final class OriginCertificateDomainList
{
    private const MAX_DOMAINS = 20;

    public static function parse(string $input): array
    {
        $lines = preg_split('/\R/', $input) ?: [];
        $domains = [];
        $seen = [];

        foreach ($lines as $index => $line) {
            $domain = strtolower(trim($line));
            if ($domain === '') {
                continue;
            }
            if (filter_var($domain, FILTER_VALIDATE_IP) !== false
                || strpos($domain, 'www.') === 0
                || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/', $domain)) {
                throw new InvalidArgumentException(
                    'Invalid website domain on line ' . ($index + 1) . '. Enter a root domain without www.'
                );
            }

            if (isset($seen[$domain])) {
                continue;
            }
            $seen[$domain] = true;
            $domains[] = $domain;

            if (count($domains) > self::MAX_DOMAINS) {
                throw new InvalidArgumentException('A maximum of 20 unique websites can be processed at a time.');
            }
        }

        if ($domains === []) {
            throw new InvalidArgumentException('Enter at least one website domain, one per line.');
        }

        return $domains;
    }
}
