<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Plugin;

defined('ABSPATH') || exit;

/**
 * Admin CSS and JavaScript (build/css, build/js). Loaded only on the settings
 * tabs of this plugin on the MSM settings page; the CSS also on the MSM
 * dashboard (side scrolling of the wide overview tables, since 0.1.9-5).
 * The MSM says which page and tab is shown (action
 * rrze_msm_extension_enqueue_assets, interface 1.12.0, since 0.1.11-2);
 * until then the plugin read page and tab from the request itself.
 */
final class Assets {
    private const HANDLE = 'rrze-msm-network-admin';

    private Plugin $plugin;

    public function __construct(Plugin $plugin) {
        $this->plugin = $plugin;
    }

    public function register(): void {
        add_action('rrze_msm_extension_enqueue_assets', [$this, 'enqueue'], 10, 2);
    }

    /** $screen: dashboard, settings or other; $context: page, tab, view (MSM). */
    public function enqueue(string $screen, array $context): void {
        $version = $this->plugin->getVersion();
        $settings = $screen === 'settings' && ($context['tab'] ?? '') === Config::SETTINGS_TAB_SLUG;

        if (!$settings && $screen !== 'dashboard') {
            return;
        }

        if (is_readable($this->plugin->getPath('build/css/rrze-msm-network-admin.css'))) {
            wp_enqueue_style(self::HANDLE, $this->plugin->getUrl('build/css/rrze-msm-network-admin.css'), [], $version);
        }

        if ($settings && is_readable($this->plugin->getPath('build/js/rrze-msm-network-admin.js'))) {
            wp_enqueue_script(self::HANDLE, $this->plugin->getUrl('build/js/rrze-msm-network-admin.js'), [], $version, ['in_footer' => true]);
        }
    }
}
