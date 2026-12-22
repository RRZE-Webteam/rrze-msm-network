<?php

/**
 * Plugin Name:     RRZE MSM Network
 * Plugin URI:      https://github.com/RRZE-Webteam/rrze-msm-network
 * Description:     Network operations between multisite installations for the RRZE Multisite Manager
 * Version:         0.1.10
 * Requires at least: 7.2
 * Requires PHP:      8.3
 * Requires Plugins:  rrze-multisite-manager
 * Author:          RRZE-Webteam
 * Author URI:      https://www.wp.rrze.fau.de
 * License:         GNU General Public License v3
 * License URI:     http://www.gnu.org/licenses/gpl-3.0.html
 * Domain Path:     /languages
 * Text Domain:     rrze-msm-network
 * Network:         true
 */

namespace RRZE\MsmNetwork;

defined('ABSPATH') || exit;

use RRZE\MultisiteManager\Extension\Api;

spl_autoload_register(__NAMESPACE__ . '\autoload');

function autoload(string $className): void {
    $prefix = __NAMESPACE__ . '\\';
    $baseDir = __DIR__ . '/includes/';

    if (strncmp($prefix, $className, strlen($prefix)) !== 0) {
        return;
    }

    $relativeClass = substr($className, strlen($prefix));
    $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';

    if (file_exists($file)) {
        require $file;
    }
}

add_action('init', __NAMESPACE__ . '\loadTextdomain', 0);
// Fired by the Multisite Manager on init (priority 5) with its extension
// interface (doc/extension-api.md of the MSM). Registered here, before init.
add_action('rrze_msm_loaded', __NAMESPACE__ . '\start');
// After the MSM had its chance to fire rrze_msm_loaded.
add_action('init', __NAMESPACE__ . '\checkStarted', 20);
register_deactivation_hook(__FILE__, __NAMESPACE__ . '\deactivate');

/** Removes the cron event of the inventory retrieval; all data is kept. */
function deactivate(): void {
    Inventory\InventorySchedule::clear();
}

/**
 * Loads the bundled catalog of the current locale, or the one of its
 * language (Languages::findMofile(), e.g. de_DE for de_DE_formal). A catalog
 * of a global language pack is replaced, so the shipped translation of this
 * version is used.
 */
function loadTextdomain(): void {
    $domain = 'rrze-msm-network';
    $locale = determine_locale();
    $mofile = Languages::findMofile(__DIR__ . '/languages', $domain, $locale);

    if ($mofile !== '') {
        unload_textdomain($domain, true);
        load_textdomain($domain, $mofile, $locale);
        return;
    }

    load_plugin_textdomain($domain, false, dirname(plugin_basename(__FILE__)) . '/languages');
}

/**
 * Starts the plugin through the extension interface of the MSM. Not called
 * at all if the MSM is inactive or could not initialise its storage.
 */
function start(Api $api): void {
    $config = new Config();
    $error = systemRequirements($config, $api);

    if ($error !== '') {
        $GLOBALS['rrze_msm_network_start_error'] = $error;
        return;
    }

    $plugin = new Plugin(__FILE__);
    $plugin->loaded();

    $main = new Main($plugin, $config, $api);
    $main->onLoaded();
    $GLOBALS['rrze_msm_network_started'] = true;
}

function systemRequirements(Config $config, Api $api): string {
    if (!isNetworkActivationValid()) {
        return __('The plugin must be activated network-wide.', 'rrze-msm-network');
    }

    if (version_compare(PHP_VERSION, $config->getRequiredPhpVersion(), '<')) {
        return sprintf(
            /* translators: 1: current PHP version, 2: minimum required PHP version. */
            __('The server is running PHP version %1$s. The plugin requires at least PHP version %2$s.', 'rrze-msm-network'),
            PHP_VERSION,
            $config->getRequiredPhpVersion()
        );
    }

    if (version_compare($GLOBALS['wp_version'], $config->getRequiredWpVersion(), '<')) {
        return sprintf(
            /* translators: 1: current WordPress version, 2: minimum required WordPress version. */
            __('The server is running WordPress version %1$s. The plugin requires at least WordPress version %2$s.', 'rrze-msm-network'),
            $GLOBALS['wp_version'],
            $config->getRequiredWpVersion()
        );
    }

    if (!$api->isCompatible(Config::REQUIRED_EXTENSION_API_VERSION)) {
        return sprintf(
            /* translators: 1: extension interface version of the Multisite Manager, 2: version required by this plugin. */
            __('The extension interface of the RRZE Multisite Manager has version %1$s. The plugin requires a compatible version %2$s.', 'rrze-msm-network'),
            $api->getVersion(),
            Config::REQUIRED_EXTENSION_API_VERSION
        );
    }

    return '';
}

/**
 * WordPress Core enforces the Network header during regular activation. This
 * guard also covers per-site activation entries created by imports or tools.
 */
function isNetworkActivationValid(): bool {
    if (!is_multisite()) {
        return false;
    }

    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    return is_plugin_active_for_network(plugin_basename(__FILE__));
}

/** Shows why the plugin is inactive: MSM missing, incompatible or not initialised. */
function checkStarted(): void {
    if (!empty($GLOBALS['rrze_msm_network_started'])) {
        return;
    }

    if (empty($GLOBALS['rrze_msm_network_start_error'])) {
        $GLOBALS['rrze_msm_network_start_error'] = class_exists(Api::class)
            ? __('The RRZE Multisite Manager did not start its extension interface. Details are in its admin notice or in the error log.', 'rrze-msm-network')
            : __('The plugin requires the RRZE Multisite Manager, activated network-wide.', 'rrze-msm-network');
    }

    add_action('admin_notices', __NAMESPACE__ . '\showStartErrorNotice');
    add_action('network_admin_notices', __NAMESPACE__ . '\showStartErrorNotice');
}

function showStartErrorNotice(): void {
    if (!current_user_can('manage_network_plugins')) {
        return;
    }

    printf(
        '<div class="notice notice-error"><p>%s</p></div>',
        sprintf(
            /* translators: 1: plugin name, 2: reason why the plugin is inactive. */
            esc_html__('Plugin %1$s is inactive: %2$s', 'rrze-msm-network'),
            'RRZE MSM Network',
            esc_html((string)($GLOBALS['rrze_msm_network_start_error'] ?? ''))
        )
    );
}
