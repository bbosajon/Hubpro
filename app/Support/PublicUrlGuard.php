<?php

namespace App\Support;

class PublicUrlGuard
{
    private const DENIED_RANGES = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/128',
        '::1/128',
        '64:ff9b::/96',
        '2002::/16',
        'fc00::/7',
        'fe80::/10',
    ];

    public static function isSafe(string $url): bool
    {
        return self::vettedAddresses(url: $url) !== [];
    }

    /** @return array{host: string, address: string}|null */
    public static function pinTarget(string $url): ?array
    {
        $addresses = self::vettedAddresses(url: $url);

        if ($addresses === []) {
            return null;
        }

        $parts = parse_url(trim($url));

        return ['host' => trim((string) $parts['host'], '[]'), 'address' => $addresses[0]];
    }

    /** @return array<int, string> */
    public static function vettedAddresses(string $url): array
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return [];
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return [];
        }

        return self::vettedHostAddresses(host: (string) ($parts['host'] ?? ''));
    }

    /** @return array<int, string> */
    public static function vettedHostAddresses(string $host): array
    {
        $host = trim($host, '[] ');

        if ($host === '') {
            return [];
        }

        $addresses = self::resolve(host: $host);

        if ($addresses === []) {
            return [];
        }

        foreach ($addresses as $address) {
            if (! self::isPublicAddress(address: $address)) {
                return [];
            }
        }

        return $addresses;
    }

    public static function isPublicAddress(string $address): bool
    {
        $packed = inet_pton($address);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return self::isPublicAddress(address: (string) inet_ntop(substr($packed, 12)));
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        foreach (self::DENIED_RANGES as $range) {
            if (self::inRange(packed: $packed, range: $range)) {
                return false;
            }
        }

        return true;
    }

    private static function inRange(string $packed, string $range): bool
    {
        [$network, $bits] = explode('/', $range);
        $base = inet_pton($network);

        if ($base === false || strlen($base) !== strlen($packed)) {
            return false;
        }

        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);

        if (substr($packed, 0, $bytes) !== substr($base, 0, $bytes)) {
            return false;
        }

        $remainder = $bits % 8;

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($base[$bytes]) & $mask);
    }

    /** @return array<int, string> */
    private static function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $addresses = gethostbynamel($host) ?: [];

        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }
}
