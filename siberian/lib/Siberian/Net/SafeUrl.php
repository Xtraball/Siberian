<?php

namespace Siberian\Net;

/**
 * A URL the server is about to fetch on a tenant's behalf (an RSS or podcast feed address, typed by a backoffice
 * user), checked against the address it actually resolves to.
 *
 * Why: checking the host string is not enough. "http://evil.example" can carry a DNS record that points at
 * 127.0.0.1, or at the cloud metadata address 169.254.169.254, and the host string alone never shows that. A
 * malicious or compromised tenant admin who controls the DNS for a hostname can make the server connect anywhere
 * on its internal network, and the connect-refused-vs-timeout difference is itself a way to scan what is reachable
 * there. So this resolves the host first, then checks the IP(s) it got back, never the text that was typed.
 *
 * What this does NOT do: re-check a redirect. The feed URL is validated once, before the first connection; the
 * underlying HTTP client used to actually fetch it (see the Zend_Feed_Reader::import() call site) still follows ZF1-OK: naming the caller's framework class in prose, not using it here
 * redirects by default, and a redirect target is not re-validated. A feed that passes this check and then 302s to
 * an internal address would still reach it. Disabling or capping redirects was considered and left out: the shared
 * HTTP client singleton behind that import call is global state, and capping it there would silently break ordinary
 * feeds that redirect (feed hosting services commonly do), for a check that a single redirect hop defeats anyway.
 * Known gap, not fixed here.
 */
class SafeUrl
{
    /**
     * @param mixed $url as typed by the backoffice user
     * @return string the url, unchanged, once it is safe to fetch
     * @throws \Exception when the url has no http(s) scheme or host, the host cannot be resolved, or it
     *     resolves to a loopback, link-local or private address
     */
    public static function assertSafeForServerFetch($url)
    {
        if (!is_string($url) || trim($url) === '') {
            throw new \Exception(p__('net', 'The feed URL is required.'));
        }

        $parts = parse_url($url);
        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        $host = isset($parts['host']) ? $parts['host'] : '';

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \Exception(p__('net', 'The feed URL must be a valid http:// or https:// address.'));
        }

        $ips = self::resolve($host);
        if (empty($ips)) {
            throw new \Exception(p__('net', 'The feed URL host %s could not be resolved.', $host));
        }

        foreach ($ips as $ip) {
            if (!self::isPublic($ip)) {
                throw new \Exception(p__('net', 'The feed URL points to a private or internal address (%s), it cannot be used.', $ip));
            }
        }

        return $url;
    }

    /**
     * True when the IP is routable on the public internet: not loopback (127.0.0.0/8, ::1), not link-local
     * (169.254.0.0/16, fe80::/10 - this is what blocks cloud metadata endpoints), not a private range
     * (10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, fc00::/7), and not another reserved range.
     *
     * @param string $ip
     * @return bool
     */
    public static function isPublic($ip)
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    /**
     * Every IP a host actually resolves to: the literal IP itself when the host already is one, otherwise every
     * IPv4 (A) and IPv6 (AAAA) record found for it.
     *
     * @param string $host
     * @return string[]
     */
    public static function resolve($host)
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $ips = [];

        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }

        $records = @dns_get_record($host, DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (!empty($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($ips));
    }
}
