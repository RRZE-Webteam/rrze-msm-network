<?php

namespace RRZE\MsmNetwork\Network;

use RRZE\MsmNetwork\Config;

defined('ABSPATH') || exit;

/**
 * Base URL of a multisite network, the identity of a partner: HTTPS only,
 * lower case host, optional port and path, no user, query or fragment, no
 * trailing slash. The identity hangs on the TLS certificate of this host.
 */
final class NetworkUrl {
    /** Normalised base URL or "" if the URL is not acceptable. */
    public static function normalize(string $url): string {
        $url = trim($url);
        $parts = [];
        $host = '';
        $path = '';
        $normalized = '';

        if ($url === '' || strlen($url) > Config::MAX_PARTNER_URL_LENGTH || preg_match('/[\s\x00-\x1f\x7f]/', $url) === 1) {
            return '';
        }

        $parts = wp_parse_url($url);

        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || !isset($parts['host'])) {
            return '';
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return '';
        }

        $host = strtolower((string)$parts['host']);

        if (!self::isValidHost($host)) {
            return '';
        }

        $path = rtrim((string)($parts['path'] ?? ''), '/');

        if ($path !== '' && preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $path) !== 1) {
            return '';
        }

        $normalized = 'https://' . $host;

        if (isset($parts['port'])) {
            if ((int)$parts['port'] < 1 || (int)$parts['port'] > 65535) {
                return '';
            }

            $normalized .= (int)$parts['port'] === 443 ? '' : ':' . (int)$parts['port'];
        }

        return $normalized . $path;
    }

    /** The own base URL (main site of this network), "" if not HTTPS. */
    public static function own(): string {
        return self::normalize(network_home_url());
    }

    /** URL of a REST route; ?rest_route= works with and without pretty permalinks. */
    public static function endpoint(string $baseUrl, string $route): string {
        return $baseUrl . '/?rest_route=' . $route;
    }

    /** Host without brackets of a normalised URL. */
    public static function getHost(string $url): string {
        return trim(strtolower((string)wp_parse_url($url, PHP_URL_HOST)), '[]');
    }

    public static function getPort(string $url): int {
        $port = (int)wp_parse_url($url, PHP_URL_PORT);

        return $port > 0 ? $port : 443;
    }

    private static function isValidHost(string $host): bool {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false && str_contains($host, '.');
    }
}
