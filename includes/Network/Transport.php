<?php

namespace RRZE\MsmNetwork\Network;

defined('ABSPATH') || exit;

/**
 * Name resolution and HTTP transport of HttpClient. WordPressTransport in
 * WordPress; the standalone tests connect two simulated multisites with
 * their own implementation.
 */
interface Transport {
    /** @return list<string> IPv4 and IPv6 addresses of the host. */
    public function resolve(string $host): array;

    /**
     * Sends the request to $pinnedAddress, whatever the host name resolves
     * to by then (protection against DNS rebinding), and does not follow
     * redirects.
     *
     * @param array<string, string> $headers
     */
    public function send(string $method, string $url, array $headers, string $body, string $pinnedAddress): HttpResult;
}
