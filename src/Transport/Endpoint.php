<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Transport;

use RuntimeException;

/** @internal Strict HTTPS authority, shared by credential checks and DNS pinning. */
final readonly class Endpoint
{
    public string $host;
    public int $port;
    public string $authority;

    public function __construct(#[\SensitiveParameter] string $url)
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? 443;

        if (!str_starts_with(strtolower($url), 'https://') || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || isset($parts['user']) || isset($parts['fragment']) || $port < 1 || $host === '') {
            throw new RuntimeException('Expected an HTTPS URL without embedded credentials or a fragment.');
        }

        // Reject ambiguous IP spellings that URL parsers and resolvers interpret differently.
        $literal = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || ($host[0] === '[' && str_ends_with($host, ']')
                && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6));
        if (!$literal && (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/(?:^|\.)[a-z][a-z0-9-]*$/D', $host))) {
            throw new RuntimeException('Invalid HTTPS hostname.');
        }

        $this->host = $host;
        $this->port = $port;
        $this->authority = $host . ($port === 443 ? '' : ':' . $port);
    }

    public function listed(string $list): bool
    {
        return in_array($this->authority, array_map('trim', explode(',', strtolower($list))), true);
    }

    /** Resolve once per request. Never let cURL look up a different address after validation. */
    public function resolve(bool $allowPrivate): array
    {
        $host = trim($this->host, '[]');
        $literal = filter_var($host, FILTER_VALIDATE_IP);
        $addresses = [];
        if ($literal) {
            $addresses[] = $literal;
        } else {
            foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                if (isset($record['ip']) || isset($record['ipv6'])) {
                    $addresses[] = $record['ip'] ?? $record['ipv6'];
                }
            }
        }

        if (!$addresses) {
            throw new RuntimeException('Could not resolve HTTPS hostname.');
        }

        $pinned = [];
        foreach ($addresses as $address) {
            if (!$allowPrivate && !self::isPublicUnicast($address)) {
                throw new RuntimeException('Refusing non-public HTTPS destination.');
            }
            $pinned[] = str_contains($address, ':') ? '[' . $address . ']' : $address;
        }

        return $literal ? [] : [$this->host . ':' . $this->port . ':' . implode(',', $pinned)];
    }

    private static function isPublicUnicast(string $address): bool
    {
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }

        // GLOBAL_RANGE can still admit multicast and IPv4 translation prefixes.
        $bytes = inet_pton($address);
        $first = ord($bytes[0]);

        return strlen($bytes) === 4 ? $first < 224 : ($first & 0xe0) === 0x20;
    }
}
