<?php

namespace RRZE\MsmNetwork\Inventory;

defined('ABSPATH') || exit;

/**
 * Installed software of this network as WordPress knows it: versions of
 * WordPress, PHP and the database server, installed plugins (get_plugins()),
 * network-wide active plugins, must-use plugins and themes
 * (wp_get_themes(), only themes without errors).
 */
final class WordPressSoftwareReader implements SoftwareReader {
    public function wordpress(): string {
        return (string)get_bloginfo('version');
    }

    public function php(): string {
        return PHP_VERSION;
    }

    public function database(): string {
        global $wpdb;

        $info = is_object($wpdb) && method_exists($wpdb, 'db_server_info') ? (string)$wpdb->db_server_info() : '';

        // mysqli reports MariaDB with the prefix "5.5.5-" of old clients.
        return (string)preg_replace('/^5\.5\.5-/', '', $info);
    }

    public function plugins(): array {
        self::loadPluginFunctions();

        return self::headers(get_plugins());
    }

    public function networkPlugins(): array {
        $active = get_site_option('active_sitewide_plugins', []);

        return is_array($active) ? array_map('strval', array_keys($active)) : [];
    }

    public function muPlugins(): array {
        self::loadPluginFunctions();

        return self::headers(get_mu_plugins());
    }

    public function themes(): array {
        $themes = [];
        $stylesheet = '';
        $theme = null;

        foreach (wp_get_themes() as $stylesheet => $theme) {
            $themes[(string)$stylesheet] = [
                'name' => (string)$theme->get('Name'),
                'version' => (string)$theme->get('Version'),
                'parent' => $theme->get_template() !== $theme->get_stylesheet() ? (string)$theme->get_template() : '',
                'network' => (bool)$theme->is_allowed('network'),
            ];
        }

        return $themes;
    }

    /** @return array<string, array{name: string, version: string}> */
    private static function headers(array $plugins): array {
        $list = [];
        $file = '';
        $header = [];

        foreach ($plugins as $file => $header) {
            $list[(string)$file] = [
                'name' => (string)($header['Name'] ?? ''),
                'version' => (string)($header['Version'] ?? ''),
            ];
        }

        return $list;
    }

    // get_plugins() and get_mu_plugins() are admin functions, not loaded in
    // a REST request.
    private static function loadPluginFunctions(): void {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
    }
}
