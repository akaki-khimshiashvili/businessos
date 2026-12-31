<?php

namespace App\Support\Net;

use Closure;

/**
 * Decides whether a web address may be fetched by the server on a customer's behalf (SSRF protection): only http and
 * https on the usual ports, no credentials, no internal names, and every address the host resolves to must be a public
 * one (IPv4 and IPv6; private, loopback, link-local, carrier-grade NAT, reserved and cloud-metadata ranges are refused).
 *
 * Call allows() before connecting and again for every redirect target, and connect to the addresses it returns
 * (resolve()), so the host cannot change its answer between the check and the request.
 */
class PublicUrlGuard
{
    /** Query parameters that only track a visit. */
    private const TRACKING = ['fbclid', 'gclid', 'msclkid', 'igshid', 'mc_cid', 'mc_eid', 'ref', 'ref_src', 'yclid', '_ga'];

    /** @var Closure(string): list<string> */
    private Closure $resolver;

    /**
     * @param  (Closure(string): list<string>)|null  $resolver  Host name to its IP addresses (replaced in tests)
     */
    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? $this->dnsLookup(...);
    }

    /**
     * The address in its stored form (lowercase host, no fragment or tracking parameters, "/" for a bare host), or null
     * when it is not a public http(s) address. Looks the host up.
     */
    public function normalize(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '' || mb_strlen($url) > 255) {
            return null;
        }

        if (! preg_match('#^[a-z][a-z0-9+.\-]*://#i', $url)) {
            // "glow.ge" typed without a scheme.
            if (str_contains($url, ':') && ! preg_match('/^[^\/]+:\d+(\/|$)/', $url)) {
                return null;
            }

            $url = 'https://'.$url;
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = $this->toAscii(strtolower(rtrim($parts['host'], '.')));

        if ($host === null || ! in_array($scheme, ['http', 'https'], true) || ! $this->hostAllowed($host) || ! $this->portAllowed($scheme, $parts['port'] ?? null)) {
            return null;
        }

        if ($this->resolve($host) === []) {
            return null;
        }

        $query = [];
        parse_str($parts['query'] ?? '', $query);
        $query = array_filter($query, fn (string $key): bool => ! str_starts_with(strtolower($key), 'utm_') && ! in_array(strtolower($key), self::TRACKING, true), ARRAY_FILTER_USE_KEY);
        $port = isset($parts['port']) && ! (($scheme === 'http' && $parts['port'] === 80) || ($scheme === 'https' && $parts['port'] === 443)) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$host.$port.($parts['path'] ?? '/').($query === [] ? '' : '?'.http_build_query($query));
    }

    /**
     * Whether the address may be fetched right now.
     */
    public function allows(string $url): bool
    {
        return $this->normalize($url) !== null;
    }

    /**
     * The public addresses of the host; empty when the host is not allowed or any of its addresses is not public.
     *
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        $host = $this->toAscii(strtolower(trim($host, '[]. ')));

        if ($host === null || ! $this->hostAllowed($host)) {
            return [];
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver)($host);

        if ($addresses === []) {
            return [];
        }

        foreach ($addresses as $address) {
            if (! $this->isPublicAddress($address)) {
                return [];
            }
        }

        return array_values($addresses);
    }

    public function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($address);
            $hex = bin2hex((string) $packed);

            // IPv4 inside IPv6 (::ffff:a.b.c.d, ::a.b.c.d, NAT64 64:ff9b::/96): judged by the IPv4 address it carries.
            if (str_starts_with($hex, '00000000000000000000ffff') || str_starts_with($hex, '0064ff9b0000000000000000') || str_starts_with($hex, '000000000000000000000000')) {
                $embedded = inet_ntop(substr((string) $packed, 12));

                return $hex === str_repeat('0', 32) || $embedded === false ? false : $this->isPublicAddress($embedded);
            }

            // 6to4 (2002::/16) and Teredo (2001::/32) tunnel to IPv4 addresses we cannot vouch for.
            if (str_starts_with($hex, '2002') || str_starts_with($hex, '20010000')) {
                return false;
            }

            return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
                && ! str_starts_with($hex, 'fe8') && ! str_starts_with($hex, 'fe9') && ! str_starts_with($hex, 'fea') && ! str_starts_with($hex, 'feb')
                && ! str_starts_with($hex, 'fec') && ! str_starts_with($hex, 'fed') && ! str_starts_with($hex, 'fee') && ! str_starts_with($hex, 'fef')
                && ! str_starts_with($hex, 'ff') && ! str_starts_with($hex, 'fc') && ! str_starts_with($hex, 'fd');
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $long = ip2long($address);

        // Carrier-grade NAT 100.64.0.0/10, cloud metadata 169.254.0.0/16, benchmarking 198.18.0.0/15, multicast and above.
        return $long !== false
            && ! (($long & 0xFFC00000) === 0x64400000)
            && ! (($long & 0xFFFF0000) === 0xA9FE0000)
            && ! (($long & 0xFFFE0000) === 0xC6120000)
            && ($long >> 28) < 14;
    }

    /**
     * The host as the DNS resolver and libcurl will read it: its ASCII (Punycode) form. A non-ASCII host that cannot be
     * converted — or any host when the intl extension is missing — is refused, so the name checked and pinned is always
     * the one the connection will actually resolve (libcurl would otherwise re-run DNS on the converted name).
     */
    private function toAscii(string $host): ?string
    {
        if (preg_match('/[^\x00-\x7f]/', $host) !== 1) {
            return $host;
        }

        if (! function_exists('idn_to_ascii')) {
            return null;
        }

        $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

        return is_string($ascii) && $ascii !== '' ? strtolower($ascii) : null;
    }

    private function hostAllowed(string $host): bool
    {
        if ($host === '' || strlen($host) > 253) {
            return false;
        }

        // An IP written as a number ("2130706433", "0x7f.1") is not a name anyone would use for a business.
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        if (preg_match('/^[a-z0-9\x{00a1}-\x{ffff}]([a-z0-9\x{00a1}-\x{ffff}\-]*[a-z0-9\x{00a1}-\x{ffff}])?(\.[a-z0-9\x{00a1}-\x{ffff}]([a-z0-9\x{00a1}-\x{ffff}\-]*[a-z0-9\x{00a1}-\x{ffff}])?)+$/iu', $host) !== 1) {
            return false;
        }

        if (preg_match('/^[\d.]+$/', $host) === 1 || preg_match('/(^|\.)(localhost|local|internal|intranet|lan|home|corp|localdomain|home\.arpa|test|invalid|onion)$/', $host) === 1) {
            return false;
        }

        return true;
    }

    private function portAllowed(string $scheme, mixed $port): bool
    {
        return $port === null || in_array((int) $port, [80, 443], true);
    }

    /**
     * @return list<string>
     */
    private function dnsLookup(string $host): array
    {
        $addresses = [];

        foreach (@dns_get_record($host, DNS_A + DNS_AAAA) ?: [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }
}
