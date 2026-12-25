<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * A webhook address is typed by a user, but this server opens it. Unchecked, it could be used
 * to reach the internal network (SSRF). Only public internet addresses are allowed.
 */
final class WebhookTarget
{
    /** @return array<string, mixed> Guzzle options that hold the connection to the IP just checked */
    public static function options(string $url): array
    {
        [$host, $port, $ip] = self::resolve($url);

        return [
            'allow_redirects' => false, // a redirect could lead to an unchecked address
            'proxy' => '',
            // Use the IP that was checked instead of looking it up again: DNS answers can change between lookups.
            'curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($ip, ':') ? "[{$ip}]" : $ip)]],
        ];
    }

    /** @return array{string, int, string} */
    public static function resolve(string $url): array
    {
        $open = (bool) config('services.webhooks.allow_private'); // for development only
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = trim($parts['host'] ?? '', '[]');
        if ($host === '' || isset($parts['user']) || isset($parts['pass']) || ! ($scheme === 'https' || ($open && $scheme === 'http'))) {
            throw new InvalidArgumentException('Use a full address that starts with https://.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [
            ...(gethostbynamel($host) ?: []),
            ...array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        ];
        if ($ips === []) {
            throw new InvalidArgumentException("The address {$host} was not found.");
        }
        foreach ($ips as $ip) {
            if (! $open && ! self::isPublic($ip)) {
                throw new InvalidArgumentException('This address leads to an internal network, so it is not allowed.');
            }
        }

        return [$host, $parts['port'] ?? ($scheme === 'https' ? 443 : 80), $ips[0]];
    }

    public static function isPublic(string $ip): bool
    {
        $bytes = inet_pton($ip);
        if ($bytes === false) {
            return false;
        }
        if (strlen($bytes) === 16) {
            // IPv6 that carries an IPv4 inside (::ffff:, NAT64, 6to4) is judged by that IPv4, or refused outright.
            if (str_starts_with($bytes, "\0\0\0\0\0\0\0\0\0\0") || str_starts_with($bytes, "\x00\x64\xff\x9b") || str_starts_with($bytes, "\x20\x02") || str_starts_with($bytes, "\x20\x01\x00\x00")) {
                return false;
            }
        } elseif ((ord($bytes[0]) & 0xF0) === 0xE0) {
            return false; // multicast
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false && ! (strlen($bytes) === 16 && $bytes[0] === "\xff");
    }
}
