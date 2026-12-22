<?php
/**
 * Regression for the settings tab "Network" (NetworkSettingsTab) with test
 * doubles for the MSM extension interface:
 * - slug and field names follow the MSM rules (doc/extension-api.md);
 * - valid input is saved (switch and normalised ranges) and logged as audit
 *   entry with the origin of the plugin, unchanged input is not logged;
 * - invalid input saves nothing, the input and the errors are shown once
 *   after the redirect, then the stored values again;
 * - without manage_network_options nothing is saved;
 * - notes and rejected input are escaped;
 * - the status notice follows the three states of the connection policy;
 * - admin assets load only when the MSM reports the own settings tab (CSS
 *   and JS) or the dashboard (CSS), via rrze_msm_extension_enqueue_assets.
 * Run: php tests/Standalone/settings-tab.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/bootstrap.php';
    require dirname(__DIR__) . '/Support/msm-doubles.php';

    use RRZE\MsmNetwork\Admin\Assets;
    use RRZE\MsmNetwork\Admin\NetworkSettingsTab;
    use RRZE\MsmNetwork\Plugin;
    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Network\ConnectionPolicy;
    use RRZE\MsmNetwork\Settings;
    use RRZE\MultisiteManager\Extension\Logger;
    use RRZE\MultisiteManager\Extension\SettingsTabInterface;

    $GLOBALS['can_manage_network_options'] = true;

    function __($text, $domain = 'default') {
        return $text;
    }

    function _n($single, $plural, $number, $domain = 'default') {
        return $number === 1 ? $single : $plural;
    }

    function esc_html($text) {
        return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
    }

    function esc_attr($text) {
        return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
    }

    function esc_textarea($text) {
        return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
    }

    function esc_html__($text, $domain = 'default') {
        return esc_html($text);
    }

    function esc_attr__($text, $domain = 'default') {
        return esc_attr($text);
    }

    function selected($selected, $current = true, $display = true) {
        return (string)$selected === (string)$current ? " selected='selected'" : '';
    }

    function sanitize_key($key) {
        return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$key));
    }

    function checked($checked, $current = true, $display = true) {
        return (string)$checked === (string)$current ? " checked='checked'" : '';
    }

    function current_user_can($capability) {
        return $capability === 'manage_network_options' && $GLOBALS['can_manage_network_options'];
    }

    function get_current_user_id() {
        return 7;
    }

    function add_action($hook, $callback, $priority = 10, $args = 1) {
        $GLOBALS['actions'][$hook] = [$callback, $priority, $args];
    }

    function wp_enqueue_style($handle, ...$args) {
        $GLOBALS['enqueued'][] = 'style:' . $handle;
    }

    function wp_enqueue_script($handle, ...$args) {
        $GLOBALS['enqueued'][] = 'script:' . $handle;
    }

    function newTab(Logger $logger): NetworkSettingsTab {
        $settings = new Settings();

        return new NetworkSettingsTab($settings, new ConnectionPolicy($settings), $logger);
    }

    function countEntries(Logger $logger, string $type): int {
        $count = 0;
        $entry = [];

        foreach ($logger->entries as $entry) {
            $count += $entry[0] === $type ? 1 : 0;
        }

        return $count;
    }

    $logger = new Logger();
    $tab = newTab($logger);

    check($tab instanceof SettingsTabInterface, 'implements the MSM interface');
    check($tab->getSlug() === Config::SETTINGS_TAB_SLUG && preg_match('/^[a-z][a-z0-9_-]{2,63}$/', $tab->getSlug()) === 1, 'slug matches the MSM ID pattern');
    check(!in_array($tab->getSlug(), ['general', 'monitoring', 'reporting', 'views'], true), 'slug is not reserved by the MSM');
    check($tab->renderAdditional() === '', 'no additional content');

    // Defaults.
    $html = $tab->renderFields();
    check(str_contains($html, 'name="msm-network[enabled]"') && str_contains($html, 'name="msm-network[allowed_ranges]"'), 'field names start with the slug');
    check(!str_contains($html, "checked='checked'"), 'switch off by default');
    check(str_contains($html, 'role="switch"'), 'switch role');
    check(str_contains($html, 'notice-info') && str_contains($html, 'switched off'), 'status: off');
    check(preg_match('#<textarea[^>]*></textarea>#', $html) === 1, 'no default range');

    // Valid input.
    check($tab->save(['enabled' => '1', 'allowed_ranges' => "192.0.2.77/24 # <b>RZ</b>\n2001:db8::/48"]) === true, 'valid input saved');
    $stored = $GLOBALS['site_options'][Settings::OPTION_NAME];
    check($stored['enabled'] === true, 'switch stored');
    check($stored['allowed_ranges'] === [['range' => '192.0.2.0/24', 'note' => '<b>RZ</b>'], ['range' => '2001:db8::/48', 'note' => '']], 'normalised ranges and raw note stored');
    check(countEntries($logger, 'audit') === 1, 'change logged as audit entry');
    check($logger->entries[0][2]['allowed_range_count'] === 2 && $logger->entries[0][2]['enabled'] === true && $logger->entries[0][2]['user_id'] === 7, 'audit context');
    check(!str_contains(json_encode($logger->entries), '192.0.2'), 'ranges themselves are not logged');

    $html = newTab($logger)->renderFields();
    check(str_contains($html, "checked='checked'"), 'switch shown on');
    check(str_contains($html, '192.0.2.0/24 # &lt;b&gt;RZ&lt;/b&gt;') && !str_contains($html, '<b>RZ</b>'), 'note escaped in the field');
    check(str_contains($html, 'notice-success') && str_contains($html, '2 allowed address ranges'), 'status: ready with count');

    check(newTab($logger)->save(['enabled' => '1', 'allowed_ranges' => "192.0.2.0/24 # <b>RZ</b>\n2001:db8::/48"]) === true, 'unchanged input accepted');
    check(countEntries($logger, 'audit') === 1, 'unchanged input not logged');

    // Invalid input.
    check(newTab($logger)->save(['enabled' => '', 'allowed_ranges' => "10.0.0.0/8\n<script>x</script>\n10.0.0.0/99"]) === false, 'invalid input rejected');
    check($GLOBALS['site_options'][Settings::OPTION_NAME] === $stored, 'nothing changed on rejection, switch included');
    $html = newTab($logger)->renderFields();
    check(str_contains($html, 'notice-error') && str_contains($html, 'Line 2') && str_contains($html, 'Line 3'), 'errors with line numbers');
    check(!str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;'), 'rejected input escaped');
    check(str_contains($html, '10.0.0.0/99') && !str_contains($html, "checked='checked'"), 'rejected input and switch state shown again');
    $html = newTab($logger)->renderFields();
    check(!str_contains($html, 'notice-error') && str_contains($html, '192.0.2.0/24'), 'errors shown only once, then the stored values');

    // On without ranges.
    check(newTab($logger)->save(['enabled' => '1', 'allowed_ranges' => '  ']) === true, 'empty list saved');
    $html = newTab($logger)->renderFields();
    check(str_contains($html, 'notice-warning') && str_contains($html, 'no address range'), 'status: on without ranges');
    check(countEntries($logger, 'audit') === 2, 'removing all ranges logged');

    // Unexpected input types.
    check(newTab($logger)->save(['enabled' => ['1'], 'allowed_ranges' => ['10.0.0.0/8']]) === true, 'arrays instead of strings are ignored');
    check($GLOBALS['site_options'][Settings::OPTION_NAME]['enabled'] === false && $GLOBALS['site_options'][Settings::OPTION_NAME]['allowed_ranges'] === [], 'array input counts as off and empty');

    // Trusted proxies (since 0.1.0-4).
    check(newTab($logger)->save(['enabled' => '1', 'allowed_ranges' => '192.0.2.0/24', 'trusted_proxies' => "10.0.0.0/8 # LB\n10.1.2.3"]) === true, 'trusted proxies saved');
    check(($GLOBALS['site_options'][Settings::OPTION_NAME]['trusted_proxies'] ?? null) === [['range' => '10.0.0.0/8', 'note' => 'LB'], ['range' => '10.1.2.3', 'note' => '']], 'trusted proxies normalised with note');
    check(str_contains(newTab($logger)->renderFields(), '10.0.0.0/8 # LB'), 'trusted proxies shown');
    $before = $GLOBALS['site_options'][Settings::OPTION_NAME];
    check(newTab($logger)->save(['enabled' => '1', 'allowed_ranges' => '192.0.2.0/24', 'trusted_proxies' => '10.0.0.0/7x']) === false, 'invalid proxy rejected');
    check($GLOBALS['site_options'][Settings::OPTION_NAME] === $before, 'invalid proxy: nothing stored, not even the valid ranges');
    $html = newTab($logger)->renderFields();
    check(str_contains($html, 'Trusted proxies') && str_contains($html, '10.0.0.0/7x') && str_contains($html, 'Line 1'), 'proxy error shown with the input');

    // Interval of the inventory retrieval (default daily, three choices).
    $GLOBALS['can_manage_network_options'] = true;
    $html = newTab($logger)->renderFields();
    check(preg_match_all('#<option value="([a-z_]+)"#', $html, $options) === 3 && $options[1] === ['twice_daily', 'daily', 'weekly'], 'interval: three choices');
    check(str_contains($html, '<option value="daily" selected=\'selected\'>Once a day</option>') && (new Settings())->getInventoryInterval() === 'daily', 'interval: default once a day, also for older stored settings');
    newTab($logger)->save(['enabled' => '1', 'allowed_ranges' => '192.0.2.0/24', 'trusted_proxies' => '10.0.0.0/8 # LB', 'inventory_interval' => 'daily']);
    $audits = countEntries($logger, 'audit');
    // Only the interval changes.
    check(newTab($logger)->save(['enabled' => '1', 'allowed_ranges' => '192.0.2.0/24', 'trusted_proxies' => '10.0.0.0/8 # LB', 'inventory_interval' => 'weekly']) === true && (new Settings())->getInventoryInterval() === 'weekly', 'interval: saved');
    check(countEntries($logger, 'audit') === $audits + 1 && end($logger->entries)[2]['inventory_interval'] === 'weekly' && end($logger->entries)[2]['previous_inventory_interval'] === 'daily', 'interval: change logged as audit entry');
    check(str_contains(newTab($logger)->renderFields(), '<option value="weekly" selected=\'selected\'>'), 'interval: stored value shown');
    check(newTab($logger)->save(['enabled' => '1', 'allowed_ranges' => '192.0.2.0/24', 'trusted_proxies' => '10.0.0.0/8 # LB', 'inventory_interval' => 'twice_weekly']) === true && (new Settings())->getInventoryInterval() === 'daily', 'interval: unknown value becomes the default');
    check(newTab($logger)->save(['enabled' => '1', 'allowed_ranges' => '10.0.0.0/99', 'inventory_interval' => 'twice_daily']) === false && str_contains(newTab($logger)->renderFields(), '<option value="twice_daily" selected=\'selected\'>'), 'interval: kept in the form after rejected input');

    // Missing capability.
    $GLOBALS['can_manage_network_options'] = false;
    $before = $GLOBALS['site_options'][Settings::OPTION_NAME];
    check(newTab($logger)->save(['enabled' => '1', 'allowed_ranges' => '10.0.0.0/8']) === false, 'rejected without capability');
    check($GLOBALS['site_options'][Settings::OPTION_NAME] === $before, 'nothing stored without capability');

    // Admin assets: only where the MSM says the own tab or the dashboard is shown (interface 1.12.0).
    $plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(Plugin::class, 'directory'))->setValue($plugin, dirname(__DIR__, 2) . '/');
    (new ReflectionProperty(Plugin::class, 'url'))->setValue($plugin, 'https://a.example/plugin/');
    $assets = new Assets($plugin);
    $assets->register();
    check(($GLOBALS['actions']['rrze_msm_extension_enqueue_assets'] ?? null) === [[$assets, 'enqueue'], 10, 2], 'assets: hooked to the asset action of the MSM, not to admin_enqueue_scripts');
    $GLOBALS['enqueued'] = [];
    $assets->enqueue('settings', ['page' => 'x', 'tab' => Config::SETTINGS_TAB_SLUG, 'view' => '']);
    check($GLOBALS['enqueued'] === ['style:rrze-msm-network-admin', 'script:rrze-msm-network-admin'], 'assets: CSS and JS on the own settings tab');
    $GLOBALS['enqueued'] = [];
    $assets->enqueue('dashboard', ['page' => 'x', 'tab' => '', 'view' => 'default']);
    check($GLOBALS['enqueued'] === ['style:rrze-msm-network-admin'], 'assets: only CSS on the dashboard');
    $GLOBALS['enqueued'] = [];
    $assets->enqueue('settings', ['page' => 'x', 'tab' => 'general', 'view' => '']);
    $assets->enqueue('other', ['page' => 'x', 'tab' => Config::SETTINGS_TAB_SLUG, 'view' => '']);
    check($GLOBALS['enqueued'] === [], 'assets: nothing on other tabs and other MSM pages');

    finish('settings-tab');
}
