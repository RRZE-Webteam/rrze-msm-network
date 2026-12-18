<?php

namespace RRZE\MsmNetwork\Support;

defined('ABSPATH') || exit;

/**
 * Reads a network option past the object cache, for read-modify-write under
 * a NetworkLock: another request may have changed the option after this
 * request read it the first time.
 */
final class NetworkOption {
    public static function readFresh(string $name, mixed $fallback): mixed {
        // Cache key of get_network_option(): "<network id>:<option>".
        wp_cache_delete(get_current_network_id() . ':' . $name, 'site-options');

        return get_site_option($name, $fallback);
    }
}
