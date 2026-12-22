<?php

namespace wedevstudios\quickseo\helpers;

use Closure;

/**
 * Keeps requests to addresses that somebody typed or linked to on the public internet. Without this, a link in an
 * entry could make the server open something on its own network.
 */
final class PublicHosts
{
    /** @var (Closure(string): string[])|null Takes the place of the DNS, for tests */
    public static ?Closure $resolver = null;

    /**
     * The public IP addresses of a URL's host. A request has to go to one of these, or the host could lead
     * somewhere else by the time it's made.
     *
     * @return string[]|null Empty when nobody knows the host; null when the URL isn't one to open
     */
    public static function resolve(string $url): ?array
    {
        $parts = parse_url($url);
        $host = strtolower(trim((string)($parts['host'] ?? ''), '.'));
        if ($host === ''
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user'])
            || !in_array($parts['port'] ?? 443, [80, 443], true)
        ) {
            return null;
        }
        $address = trim($host, '[]');
        if (filter_var($address, FILTER_VALIDATE_IP)) {
            return self::isPublic($address) ? [$address] : null;
        }
        // An IP address can be written as one number, in octal or in hex. Names don't end in a number.
        if (!preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*\.(?!0x)[a-z][a-z0-9-]*$/', $host)) {
            return null;
        }
        $addresses = self::$resolver !== null ? (self::$resolver)($host) : self::ask($host);
        foreach ($addresses as $found) {
            // One private address among them is enough: which one is used is up to the connection.
            if (!self::isPublic($found)) {
                return null;
            }
        }

        return $addresses;
    }

    public static function isPublic(string $address): bool
    {
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }
        $bytes = (string)inet_pton($address);
        if (strlen($bytes) === 4) {
            // Multicast and reserved.
            return ord($bytes[0]) < 224;
        }
        if (ord($bytes[0]) === 0xFF) {
            return false;
        }
        // IPv6 addresses that stand for an IPv4 one: mapped, translated and 6to4.
        $inner = match (true) {
            str_starts_with($bytes, str_repeat("\0", 10) . "\xFF\xFF"), str_starts_with($bytes, str_repeat("\0", 12)), str_starts_with($bytes, "\x00\x64\xFF\x9B") => substr($bytes, 12),
            str_starts_with($bytes, "\x20\x02") => substr($bytes, 2, 4),
            default => null,
        };

        return $inner === null || self::isPublic((string)inet_ntop($inner));
    }

    /**
     * @return string[]
     */
    private static function ask(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $addresses[] = (string)$record['ipv6'];
            }
        }

        return $addresses;
    }
}
