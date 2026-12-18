<?php

namespace RRZE\MsmNetwork\Inventory;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Settings;

defined('ABSPATH') || exit;

/**
 * WP-Cron event of the background retrieval (Config::INVENTORY_CRON_HOOK, on
 * the main site only), with the interval of the settings (default daily).
 * Scheduled while connections are possible and scheduled again when the
 * interval changes; removed when the network function is off or no range is
 * allowed, and on deactivation (rrze-msm-network.php).
 */
final class InventorySchedule {
    private ConnectionPolicy $policy;
    private Settings $settings;
    private InventoryFetcher $fetcher;

    public function __construct(ConnectionPolicy $policy, Settings $settings, InventoryFetcher $fetcher) {
        $this->policy = $policy;
        $this->settings = $settings;
        $this->fetcher = $fetcher;
    }

    public function register(): void {
        add_action(Config::INVENTORY_CRON_HOOK, [$this, 'run']);
        add_action('init', [$this, 'sync'], 30);
    }

    /** Callback of the cron event; only the main site fetches. */
    public function run(): void {
        if (is_main_site()) {
            $this->fetcher->refreshAll();
        }
    }

    /**
     * Keeps the event in step with the connection policy and the interval
     * (cheap: reads the cron array that WordPress has loaded anyway).
     */
    public function sync(): void {
        $next = 0;
        $schedule = Config::INVENTORY_INTERVALS[$this->settings->getInventoryInterval()];

        if (!is_main_site()) {
            return;
        }

        $next = (int)wp_next_scheduled(Config::INVENTORY_CRON_HOOK);

        if (!$this->policy->canConnect()) {
            if ($next !== 0) {
                self::clear();
            }

            return;
        }

        if ($next !== 0 && wp_get_schedule(Config::INVENTORY_CRON_HOOK) === $schedule) {
            return;
        }

        // New or changed interval: the first retrieval in a minute, then in
        // the chosen rhythm.
        self::clear();
        wp_schedule_event(time() + MINUTE_IN_SECONDS, $schedule, Config::INVENTORY_CRON_HOOK);
    }

    public static function clear(): void {
        wp_clear_scheduled_hook(Config::INVENTORY_CRON_HOOK);
    }
}
