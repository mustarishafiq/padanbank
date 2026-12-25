<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Alamat webhook ditulis oleh pengguna, tapi server ini yang membukanya. Tanpa semakan, ia boleh
 * diguna untuk mencapai rangkaian dalaman (SSRF). Hanya alamat internet awam dibenarkan.
 */
final class WebhookTarget
{
    /** @return array<string, mixed> pilihan Guzzle yang mengunci sambungan pada IP yang baru disemak */
    public static function options(string $url): array
    {
        [$host, $port, $ip] = self::resolve($url);

        return [
            'allow_redirects' => false, // lencongan boleh menuju ke alamat yang tak disemak
            'proxy' => '',
            // Guna IP yang disemak, bukan cari semula: jawapan DNS boleh bertukar antara dua carian.
            'curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($ip, ':') ? "[{$ip}]" : $ip)]],
        ];
    }

    /** @return array{string, int, string} */
    public static function resolve(string $url): array
    {
        $open = (bool) config('services.webhooks.allow_private'); // untuk pembangunan sahaja
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = trim($parts['host'] ?? '', '[]');
        if ($host === '' || isset($parts['user']) || isset($parts['pass']) || ! ($scheme === 'https' || ($open && $scheme === 'http'))) {
            throw new InvalidArgumentException('Guna alamat penuh yang bermula dengan https://.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [
            ...(gethostbynamel($host) ?: []),
            ...array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        ];
        if ($ips === []) {
            throw new InvalidArgumentException("Alamat {$host} tak dijumpai.");
        }
        foreach ($ips as $ip) {
            if (! $open && ! self::isPublic($ip)) {
                throw new InvalidArgumentException('Alamat ini menuju ke rangkaian dalaman, jadi ia tak dibenarkan.');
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
            // IPv6 yang membawa IPv4 di dalamnya (::ffff:, NAT64, 6to4) dinilai ikut IPv4 itu, atau ditolak terus.
            if (str_starts_with($bytes, "\0\0\0\0\0\0\0\0\0\0") || str_starts_with($bytes, "\x00\x64\xff\x9b") || str_starts_with($bytes, "\x20\x02") || str_starts_with($bytes, "\x20\x01\x00\x00")) {
                return false;
            }
        } elseif ((ord($bytes[0]) & 0xF0) === 0xE0) {
            return false; // multicast
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false && ! (strlen($bytes) === 16 && $bytes[0] === "\xff");
    }
}
