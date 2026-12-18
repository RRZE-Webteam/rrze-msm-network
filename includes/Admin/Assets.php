<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Plugin;

defined('ABSPATH') || exit;

/**
 * Admin CSS and JavaScript (build/css, build/js). Loaded only on the settings
 * tabs of this plugin on the MSM settings page.
 */
final class Assets {
    private const HANDLE = 'rrze-msm-network-admin';

    private Plugin $plugin;

    public function __construct(Plugin $plugin) {
        $this->plugin = $plugin;
    }

    public function register(): void {
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
    }

    public function enqueue(): void {
        $version = $this->plugin->getVersion();

        if (!$this->isOwnSettingsTab()) {
            return;
        }

        if (is_readable($this->plugin->getPath('build/css/rrze-msm-network-admin.css'))) {
            wp_enqueue_style(self::HANDLE, $this->plugin->getUrl('build/css/rrze-msm-network-admin.css'), [], $version);
        }

        if (is_readable($this->plugin->getPath('build/js/rrze-msm-network-admin.js'))) {
            wp_enqueue_script(self::HANDLE, $this->plugin->getUrl('build/js/rrze-msm-network-admin.js'), [], $version, ['in_footer' => true]);
        }
    }

    /**
     * The extension interface has no hook for assets of a settings tab yet;
     * the MSM pages are recognised by their documented slug prefix, the tab by
     * its own slug. Read-only use of the query, no state change.
     */
    private function isOwnSettingsTab(): bool {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['page']) ? sanitize_key((string)wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key((string)wp_unslash($_GET['tab'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        return str_starts_with($page, Config::MSM_PAGE_PREFIX) && $tab === Config::SETTINGS_TAB_SLUG;
    }
}
