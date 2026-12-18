<?php
/**
 * Regression for the WP-Cron event of the inventory retrieval
 * (Inventory\InventorySchedule):
 * - scheduled with the interval of the settings, default daily;
 * - scheduled again when the interval changes, not on every request;
 * - removed when connections are not possible;
 * - nothing on a site other than the main site.
 * Run: php tests/Standalone/inventory-schedule.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/bootstrap.php';

    const MINUTE_IN_SECONDS = 60;

    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Inventory\InventoryFetcher;
    use RRZE\MsmNetwork\Inventory\InventorySchedule;
    use RRZE\MsmNetwork\Inventory\InventoryStore;
    use RRZE\MsmNetwork\Network\ConnectionPolicy;
    use RRZE\MsmNetwork\Settings;

    $GLOBALS['cron'] = [];
    $GLOBALS['main_site'] = true;
    $GLOBALS['scheduled'] = 0;

    function is_main_site() {
        return $GLOBALS['main_site'];
    }

    function __($text, $domain = 'default') {
        return $text;
    }

    function wp_next_scheduled($hook) {
        return $GLOBALS['cron'][$hook]['time'] ?? false;
    }

    function wp_get_schedule($hook) {
        return $GLOBALS['cron'][$hook]['schedule'] ?? false;
    }

    function wp_schedule_event($time, $schedule, $hook) {
        $GLOBALS['cron'][$hook] = ['time' => $time, 'schedule' => $schedule];
        $GLOBALS['scheduled']++;

        return true;
    }

    function wp_clear_scheduled_hook($hook) {
        unset($GLOBALS['cron'][$hook]);

        return 1;
    }

    /** Schedule with a fresh Settings, as on a new request. */
    function sync(): void {
        $settings = new Settings();
        $reflection = new ReflectionClass(InventoryFetcher::class);

        (new InventorySchedule(new ConnectionPolicy($settings), $settings, $reflection->newInstanceWithoutConstructor()))->sync();
    }

    $hook = Config::INVENTORY_CRON_HOOK;
    $ranges = [['range' => '192.0.2.0/24', 'note' => '']];

    sync();
    check(!isset($GLOBALS['cron'][$hook]), 'network function off: no event');

    (new Settings())->update(true, $ranges);
    sync();
    check(($GLOBALS['cron'][$hook]['schedule'] ?? '') === 'daily' && $GLOBALS['cron'][$hook]['time'] >= time(), 'on: event daily by default');
    sync();
    check($GLOBALS['scheduled'] === 1, 'unchanged interval: not scheduled again');

    foreach (['twice_daily' => 'twicedaily', 'weekly' => 'weekly'] as $interval => $schedule) {
        (new Settings())->update(true, $ranges, null, $interval);
        sync();
        check(($GLOBALS['cron'][$hook]['schedule'] ?? '') === $schedule, 'interval ' . $interval . ': event ' . $schedule);
    }

    check($GLOBALS['scheduled'] === 3, 'every change scheduled once');

    $GLOBALS['main_site'] = false;
    (new Settings())->update(false, $ranges);
    sync();
    check(isset($GLOBALS['cron'][$hook]), 'other site: nothing changed');
    $GLOBALS['main_site'] = true;
    sync();
    check(!isset($GLOBALS['cron'][$hook]), 'switched off: event removed');

    check(array_values(Config::INVENTORY_INTERVALS) === ['twicedaily', 'daily', 'weekly'], 'only schedules of WordPress itself');

    finish('inventory-schedule');
}
