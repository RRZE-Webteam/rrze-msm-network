<?php
/**
 * Shared setup of the standalone tests: refuses to run inside WordPress,
 * defines ABSPATH, the autoloader of the plugin and a few WordPress
 * functions used by the classes under test. Included by every test; tests
 * of classes that use the MSM interface also include msm-doubles.php.
 */
declare(strict_types=1);

// Standalone CLI code: no direct web access, never inside a WordPress request.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit(1);
    }
} else {
    exit(1);
}

define('ABSPATH', dirname(__DIR__) . '/');

function rrzeMsmNetworkTestAutoload(string $class): void {
    $prefix = 'RRZE\\MsmNetwork\\';
    $path = '';

    if (str_starts_with($class, $prefix)) {
        $path = dirname(__DIR__, 2) . '/includes/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($path)) {
            require_once $path;
        }
    }
}

spl_autoload_register('rrzeMsmNetworkTestAutoload');

$GLOBALS['site_options'] = [];
$GLOBALS['site_transients'] = [];

function get_site_option($name, $default = false) {
    return $GLOBALS['site_options'][$name] ?? $default;
}

function update_site_option($name, $value) {
    $GLOBALS['site_options'][$name] = $value;

    return true;
}

function delete_site_option($name) {
    unset($GLOBALS['site_options'][$name]);

    return true;
}

function get_site_transient($name) {
    return $GLOBALS['site_transients'][$name] ?? false;
}

function set_site_transient($name, $value, $expiration = 0) {
    $GLOBALS['site_transients'][$name] = $value;

    return true;
}

function delete_site_transient($name) {
    unset($GLOBALS['site_transients'][$name]);

    return true;
}

function wp_cache_delete($key, $group = '') {
    return true;
}

function get_current_network_id() {
    return 1;
}

function wp_json_encode($value, $flags = 0, $depth = 512) {
    return json_encode($value, $flags, $depth);
}

function wp_parse_url($url, $component = -1) {
    return parse_url($url, $component);
}

function wp_strip_all_tags($text) {
    return trim(strip_tags((string)$text));
}

function wp_unslash($value) {
    return is_string($value) ? stripslashes($value) : $value;
}

$GLOBALS['test_failures'] = 0;
$GLOBALS['test_checks'] = 0;

function check(bool $condition, string $label): void {
    $GLOBALS['test_checks']++;

    if (!$condition) {
        $GLOBALS['test_failures']++;
        fwrite(STDERR, 'FAIL: ' . $label . "\n");
    }
}

function finish(string $name): void {
    if ($GLOBALS['test_failures'] > 0) {
        fwrite(STDERR, $name . ': ' . $GLOBALS['test_failures'] . ' of ' . $GLOBALS['test_checks'] . " checks failed.\n");
        exit(1);
    }

    echo $name . ': ' . $GLOBALS['test_checks'] . " checks passed.\n";
    exit(0);
}
