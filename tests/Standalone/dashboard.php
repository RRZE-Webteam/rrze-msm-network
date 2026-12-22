<?php
/**
 * Regression for the dashboard view "Network" and the sections of the tab
 * "Network":
 * - both widgets implement the MSM interface, with IDs of the MSM pattern
 *   and widths the MSM knows;
 * - the status widget shows the three states of the network function and
 *   the partners with name and last known IP address, sorted by name;
 * - the requests widget lists decisions first, then notices (rejected,
 *   failed, blocked, key change), and says so when there is nothing;
 * - partner details only for super admins with manage_network_options;
 * - names of partners are escaped;
 * - inventory widget per partner: name, address, admin email, websites,
 *   themes, plugins and storage, "not measured" for missing values, a
 *   warning with the last data after a failed retrieval;
 * - sections for the MSM (interface 1.1.0): "settings" and "partners", the
 *   section "partners" draws no MSM form, without the partner section the
 *   tab has none; links to the partners use Api::getSettingsTabUrl().
 * Run: php tests/Standalone/dashboard.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/bootstrap.php';
    require dirname(__DIR__) . '/Support/fixed-software-reader.php';
    require dirname(__DIR__) . '/Support/msm-doubles.php';

    use RRZE\MsmNetwork\Admin\NetworkSettingsTab;
    use RRZE\MsmNetwork\Admin\PartnersTab;
    use RRZE\MsmNetwork\Admin\PartnersLink;
    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Dashboard\InventoryWidget;
    use RRZE\MsmNetwork\Dashboard\RequestsWidget;
    use RRZE\MsmNetwork\Dashboard\StatusWidget;
    use RRZE\MsmNetwork\Dashboard\WidgetFrame;
    use RRZE\MsmNetwork\Admin\PartnerDates;
    use RRZE\MsmNetwork\Admin\NetworkViewLink;
    use RRZE\MsmNetwork\Dashboard\NetworkTotals;
    use RRZE\MsmNetwork\Inventory\SoftwareSource;
    use RRZE\MsmNetwork\Dashboard\NetworkStatisticsWidget;
    use RRZE\MsmNetwork\Dashboard\NetworkSiteStatusWidget;
    use RRZE\MsmNetwork\Dashboard\NetworkWebsitesWidget;
    use RRZE\MsmNetwork\Dashboard\NetworkStorageWidget;
    use RRZE\MsmNetwork\Dashboard\NetworkInventory;
    use RRZE\MsmNetwork\Dashboard\NetworkOverviewWidget;
    use RRZE\MsmNetwork\Dashboard\SoftwareOverviewWidget;
    use RRZE\MsmNetwork\Dashboard\NetworkThemeUsageWidget;
    use RRZE\MsmNetwork\Dashboard\NetworkStatusDistributionWidget;
    use RRZE\MsmNetwork\Inventory\InventorySource;
    use RRZE\MultisiteManager\Extension\Inventory;
    use RRZE\MsmNetwork\Pairing\ActionResult;
    use RRZE\MsmNetwork\Network\ConnectionPolicy;
    use RRZE\MsmNetwork\Pairing\PartnerStore;
    use RRZE\MsmNetwork\Security\KeyStore;
    use RRZE\MsmNetwork\Settings;
    use RRZE\MsmNetwork\Support\NetworkLock;
    use RRZE\MultisiteManager\Extension\Api;
    use RRZE\MultisiteManager\Extension\Logger;
    use RRZE\MultisiteManager\Extension\SettingsTabSectionsInterface;
    use RRZE\MultisiteManager\Extension\WidgetInterface;

    $GLOBALS['super_admin'] = true;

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

    function esc_url($url) {
        return htmlspecialchars((string)$url, ENT_QUOTES, 'UTF-8');
    }

    function esc_html__($text, $domain = 'default') {
        return esc_html($text);
    }

    function esc_attr__($text, $domain = 'default') {
        return esc_attr($text);
    }

    function number_format_i18n($number) {
        return number_format((float)$number, 0, ',', '.');
    }

    function size_format($bytes) {
        return round($bytes / 1000000000, 1) . ' GB';
    }

    function sanitize_email($email) {
        return (string)preg_replace('/[^a-z0-9.@_+-]/i', '', (string)$email);
    }

    function is_email($email) {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : false;
    }

    function is_super_admin() {
        return $GLOBALS['super_admin'];
    }

    function current_user_can($capability) {
        return $capability === 'manage_network_options' && $GLOBALS['super_admin'];
    }

    function wp_nonce_field($action = -1, $name = '_wpnonce', $referer = true, $display = true) {
        return '<input type="hidden" name="' . $name . '" value="nonce">';
    }

    function admin_url($path = '') {
        return 'https://a.example/wp-admin/' . $path;
    }

    function add_query_arg(array $args, string $url) {
        return $url . '?' . http_build_query($args);
    }

    function sanitize_key($key) {
        return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$key));
    }

    function get_option($name) {
        return $name === 'date_format' ? 'd.m.Y' : 'H:i';
    }

    function wp_date($format, $time) {
        return date($format, $time);
    }

    function get_current_user_id() {
        return 7;
    }

    function get_userdata($id) {
        return $id === 3 ? (object)['user_login' => 'admin<3>'] : false;
    }

    function selected($selected, $current = true, $display = true) {
        return (string)$selected === (string)$current ? " selected='selected'" : '';
    }

    function checked($checked, $current = true, $display = true) {
        return (string)$checked === (string)$current ? " checked='checked'" : '';
    }

    function esc_textarea($text) {
        return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
    }

    function settings(bool $enabled, string $ranges): Settings {
        $settings = new Settings();
        $settings->update($enabled, $ranges === '' ? [] : [['range' => $ranges, 'note' => '']], []);

        return new Settings();
    }

    function partner(string $url, array $fields): array {
        return array_merge(['url' => $url, 'name' => '', 'public_key' => 'k'], $fields);
    }

    function storePartners(array $records): PartnerStore {
        update_site_option(PartnerStore::OPTION_NAME, ['format' => 4, 'partners' => $records]);

        return new PartnerStore(new NetworkLock(new Api()));
    }

    $now = time();
    $link = new PartnersLink(new Api());
    $keys = new KeyStore(hash('sha256', 'a') . hash('sha256', 'auth'));
    $keys->generate();

    // Interface.
    $status = new StatusWidget(new ConnectionPolicy(settings(false, '')), storePartners([]), $link);
    $requests = new RequestsWidget(storePartners([]), $keys, $link);
    check($requests->getAvailableWidths() === ['full', 'half', 'third'], 'requests: widths full, half and third');

    foreach ([$status, $requests] as $widget) {
        check($widget instanceof WidgetInterface, get_class($widget) . ': implements the MSM interface');
        check(preg_match('/^[a-z][a-z0-9_-]{2,63}$/', $widget->getId()) === 1 && str_starts_with($widget->getId(), 'msm_network_'), get_class($widget) . ': ID matches the MSM pattern, with the plugin prefix');
        check(array_diff($widget->getAvailableWidths(), ['full', 'half', 'third', 'quarter']) === [] && in_array($widget->getDefaultWidth(), $widget->getAvailableWidths(), true), get_class($widget) . ': widths known to the MSM');
    }

    check(preg_match('/^[a-z][a-z0-9_-]{2,63}$/', Config::VIEW_SLUG) === 1 && !in_array(Config::VIEW_SLUG, ['default', 'plugins', 'themes', 'websites', 'monitoring', 'system_environment', 'all_widgets'], true), 'view slug valid and not reserved by the MSM');

    // State of the network function.
    check(str_contains($status->render(), 'Network function: off.') && str_contains($status->render(), 'is-info') && $status->getTitle() === 'Network multisites', 'status: off; widget title "Network multisites"');
    $status = new StatusWidget(new ConnectionPolicy(settings(true, '')), storePartners([]), $link);
    check(str_contains($status->render(), 'no address range') && str_contains($status->render(), 'is-warning'), 'status: on without ranges');
    check(str_contains($status->render(), '<span class="screen-reader-text">Warning: </span>'), 'status: warning prefix for screen readers, as documented by the MSM');
    $status = new StatusWidget(new ConnectionPolicy(settings(true, '192.0.2.0/24')), storePartners([]), $link);
    check(str_contains($status->render(), 'on (1 allowed address range)') && str_contains($status->render(), 'is-success'), 'status: on');
    check(str_contains($status->render(), 'No partner multisites are known yet.') && !str_contains($status->render(), '<table'), 'status: no partners, no table');

    // Partner list.
    $store = storePartners([
        partner('https://zeta.example', ['name' => 'Zeta', 'outbound' => PartnerStore::OUTBOUND_ACCEPTED, 'address' => '192.0.2.20']),
        partner('https://alpha.example', ['name' => 'Alpha <b>', 'inbound' => PartnerStore::INBOUND_PENDING, 'inbound_requested_at' => $now - 60, 'inbound_address' => '192.0.2.10', 'inbound_scopes_requested' => ['inventory:read']]),
        partner('https://noname.example', ['outbound' => PartnerStore::OUTBOUND_FAILED, 'outbound_requested_at' => $now - 30]),
        partner('https://blocked.example', ['name' => 'Blocked', 'inbound' => PartnerStore::INBOUND_ACCEPTED, 'blocked' => true, 'blocked_at' => $now - 10, 'address' => '192.0.2.40']),
        partner('https://rejected.example', ['name' => 'Rejected', 'outbound' => PartnerStore::OUTBOUND_REJECTED, 'outbound_requested_at' => $now - 20]),
        partner('https://them.example', ['name' => 'Them', 'outbound' => PartnerStore::OUTBOUND_BLOCKED, 'key_pending' => true]),
    ]);
    $status = new StatusWidget(new ConnectionPolicy(settings(true, '192.0.2.0/24')), $store, $link);
    $html = $status->render();
    check(str_contains($html, 'Alpha &lt;b&gt;') && !str_contains($html, 'Alpha <b>'), 'status: partner names escaped');
    check(str_contains($html, '<code>192.0.2.20</code>') && str_contains($html, '<code>192.0.2.10</code>'), 'status: last known address, else the address of the request');
    check(str_contains($html, 'noname.example</a>') && str_contains($html, 'unknown'), 'status: host without name, "unknown" without address');
    check(strpos($html, 'Alpha') < strpos($html, 'Blocked') && strpos($html, 'Blocked') < strpos($html, 'Zeta'), 'status: sorted by name');
    check(str_contains($html, '<td class="rrze-msm-network-blocked">Blocked here</td>'), 'status: block shown');
    check(str_contains($html, '<th scope="col">State</th>') && str_contains($html, '<td><strong>Request waiting for your decision</strong></td>'), 'status: pending request shown as such, not as partner');
    check(str_contains($html, '<td>Allowed by the partner only</td>') && str_contains($html, '<td>Not paired</td>') && str_contains($html, '<td>Blocked by the partner</td>'), 'status: one-sided, failed and blocked pairing');
    check(str_contains($html, 'is-warning') && str_contains($html, '1 request of another multisite waits for a decision here.') && preg_match('#waits for a decision here\.[^<]*<a href="[^"]*extension_section=partners">Decide on the request</a>#', $html) === 1, 'status: notice with link while a request waits');
    check(strpos($html, 'waits for a decision') < strpos($html, '<table'), 'status: notice before the table');
    $html = (new StatusWidget(new ConnectionPolicy(settings(true, '192.0.2.0/24')), storePartners([
        partner('https://zeta.example', ['name' => 'Zeta', 'inbound' => PartnerStore::INBOUND_ACCEPTED, 'outbound' => PartnerStore::OUTBOUND_ACCEPTED]),
        partner('https://half.example', ['name' => 'Half', 'inbound' => PartnerStore::INBOUND_ACCEPTED]),
        partner('https://asked.example', ['name' => 'Asked', 'outbound' => PartnerStore::OUTBOUND_REQUESTED]),
    ]), $link))->render();
    check(str_contains($html, '<td>Paired</td>') && str_contains($html, '<td>Allowed here only</td>') && str_contains($html, '<td>Requested, waiting for the partner</td>') && !str_contains($html, 'waits for a decision'), 'status: paired, one-sided and own request; no notice without pending requests');
    check(!str_contains($html, 'Network function: on') && !str_contains($html, 'is-success'), 'status: no success notice once a partner is paired');
    check(str_contains((new StatusWidget(new ConnectionPolicy(settings(true, '192.0.2.0/24')), $store, $link))->render(), 'Network function: on (1 allowed address range)'), 'status: success notice while no partner is paired (one-sided, pending, blocked)');
    $pairedBlocked = storePartners([partner('https://zeta.example', ['name' => 'Zeta', 'inbound' => PartnerStore::INBOUND_ACCEPTED, 'outbound' => PartnerStore::OUTBOUND_ACCEPTED, 'blocked' => true])]);
    check(str_contains((new StatusWidget(new ConnectionPolicy(settings(true, '192.0.2.0/24')), $pairedBlocked, $link))->render(), 'Network function: on'), 'status: a blocked partner does not count as paired');
    $pairedStore = storePartners([partner('https://zeta.example', ['name' => 'Zeta', 'inbound' => PartnerStore::INBOUND_ACCEPTED, 'outbound' => PartnerStore::OUTBOUND_ACCEPTED])]);
    check(str_contains((new StatusWidget(new ConnectionPolicy(settings(true, '')), $pairedStore, $link))->render(), 'no address range is allowed'), 'status: warning stays even with a paired partner');
    $GLOBALS['super_admin'] = false;
    check(str_contains((new StatusWidget(new ConnectionPolicy(settings(true, '192.0.2.0/24')), $pairedStore, $link))->render(), 'Network function: on'), 'status: other users (no table) keep the notice');
    $GLOBALS['super_admin'] = true;
    $store = storePartners([
        partner('https://zeta.example', ['name' => 'Zeta', 'outbound' => PartnerStore::OUTBOUND_ACCEPTED, 'address' => '192.0.2.20']),
        partner('https://alpha.example', ['name' => 'Alpha <b>', 'inbound' => PartnerStore::INBOUND_PENDING, 'inbound_requested_at' => $now - 60, 'inbound_address' => '192.0.2.10', 'inbound_scopes_requested' => ['inventory:read']]),
        partner('https://noname.example', ['outbound' => PartnerStore::OUTBOUND_FAILED, 'outbound_requested_at' => $now - 30]),
        partner('https://blocked.example', ['name' => 'Blocked', 'inbound' => PartnerStore::INBOUND_ACCEPTED, 'blocked' => true, 'blocked_at' => $now - 10, 'address' => '192.0.2.40']),
        partner('https://rejected.example', ['name' => 'Rejected', 'outbound' => PartnerStore::OUTBOUND_REJECTED, 'outbound_requested_at' => $now - 20]),
        partner('https://them.example', ['name' => 'Them', 'outbound' => PartnerStore::OUTBOUND_BLOCKED, 'key_pending' => true]),
    ]);
    $status = new StatusWidget(new ConnectionPolicy(settings(true, '192.0.2.0/24')), $store, $link);
    $html = $status->render();
    check(str_contains($html, '<table class="widefat striped rrze-msm-table') && str_contains($html, '<p class="rrze-msm-widget-footnote"><a href='), 'status: only classes the MSM documents (table, footnote)');
    check(str_contains($html, 'tab=msm-network&amp;extension_section=partners'), 'status: link to the section partners (address from the MSM)');

    // Times and admins in the partner table, both directions.
    $dated = $store->get(PartnerStore::idForUrl('https://zeta.example'));
    $dated = array_replace($dated, [
        'outbound' => PartnerStore::OUTBOUND_ACCEPTED, 'outbound_requested_at' => 86400, 'outbound_requested_by' => 3, 'outbound_decided_at' => 90000,
        'inbound' => PartnerStore::INBOUND_ACCEPTED, 'inbound_requested_at' => 100000, 'inbound_address' => '192.0.2.20', 'inbound_decided_at' => 110000, 'inbound_decided_by' => 9,
    ]);
    $out = PartnerDates::outbound($dated);
    $in = PartnerDates::inbound($dated);
    check(str_contains($out, 'Requested on ' . date('d.m.Y H:i', 86400) . ' by admin&lt;3&gt;') && str_contains($out, 'Allowed by the partner on ' . date('d.m.Y H:i', 90000)), 'dates: own request with admin (escaped) and decision of the partner');
    check(str_contains($in, 'Received on ' . date('d.m.Y H:i', 100000) . ' from 192.0.2.20') && str_contains($in, 'Allowed on ' . date('d.m.Y H:i', 110000) . ' by deleted user (ID 9)'), 'dates: request of the partner and decision here, deleted admin by ID');
    $dated = array_replace($dated, ['outbound' => PartnerStore::OUTBOUND_REJECTED, 'outbound_requested_by' => 0, 'inbound' => PartnerStore::INBOUND_REJECTED, 'inbound_decided_by' => 3]);
    check(str_contains(PartnerDates::outbound($dated), 'Requested on ' . date('d.m.Y H:i', 86400) . '</span>') && str_contains(PartnerDates::outbound($dated), 'Rejected by the partner on') && str_contains(PartnerDates::inbound($dated), 'Rejected on ' . date('d.m.Y H:i', 110000) . ' by admin&lt;3&gt;'), 'dates: rejections, older record without admin');
    $dated = array_replace($dated, ['outbound' => PartnerStore::OUTBOUND_REQUESTED, 'inbound' => PartnerStore::INBOUND_PENDING]);
    check(!str_contains(PartnerDates::outbound($dated), 'by the partner on') && !str_contains(PartnerDates::inbound($dated), 'Allowed') && !str_contains(PartnerDates::inbound($dated), 'Rejected'), 'dates: no decision shown while open');

    // Requests and notices.
    $requests = new RequestsWidget($store, $keys, $link);
    $html = $requests->render();
    check(substr_count($html, '<li') === 6, 'requests: one entry per request or notice (' . substr_count($html, '<li') . ')');
    check(str_contains($html, 'Alpha &lt;b&gt; asks for access to this multisite (Read the inventory'), 'requests: open request with permissions, escaped');
    check(substr_count($html, 'Decision needed') === 2 && strrpos($html, 'Decision needed') < strpos($html, 'could not be delivered') && strrpos($html, 'Decision needed') < strpos($html, 'is blocked here'), 'requests: decisions (request, key change) first');
    check(str_contains($html, 'The request to noname.example could not be delivered.'), 'requests: failed request');
    check(str_contains($html, 'Rejected rejected the request'), 'requests: rejected');
    check(str_contains($html, 'Blocked is blocked here.') && str_contains($html, 'Them has blocked this multisite.'), 'requests: blocks in both directions');
    check(str_contains($html, 'Them has not confirmed the new key of this multisite, and the previous key has expired.'), 'requests: key change without previous key');
    check(!str_contains($html, 'Zeta'), 'requests: nothing for a working partner');
    $requests = new RequestsWidget(storePartners([partner('https://zeta.example', ['name' => 'Zeta', 'outbound' => PartnerStore::OUTBOUND_ACCEPTED])]), $keys, $link);
    check(str_contains($requests->render(), 'There are no open requests or notices.'), 'requests: empty');

    // Only super admins see partners.
    $GLOBALS['super_admin'] = false;
    $status = new StatusWidget(new ConnectionPolicy(settings(true, '192.0.2.0/24')), $store, $link);
    $requests = new RequestsWidget($store, $keys, $link);
    check(str_contains($status->render(), 'Network function: on') && !str_contains($status->render(), '192.0.2.') && !str_contains($status->render(), 'Zeta'), 'other users: state only, no partners or addresses');
    check(!str_contains($requests->render(), 'Alpha') && !str_contains($requests->render(), '<li'), 'other users: no requests');
    $GLOBALS['super_admin'] = true;

    // Inventory widget of a partner.
    $inventoryPartner = $store->get(PartnerStore::idForUrl('https://zeta.example'));
    $inventoryData = ['name' => 'Zeta <i>Net</i>', 'url' => 'https://zeta.example', 'admin_email' => 'admin@zeta.example', 'recorded_at' => $now - 3600, 'websites_total' => 1200, 'websites_active' => 1100, 'plugins' => 80, 'themes' => 12, 'uploads_bytes' => 10000000000, 'database_bytes' => 3000000000];
    $widget = new InventoryWidget($inventoryPartner, ['data' => $inventoryData, 'fetched_at' => $now, 'checked_at' => $now, 'error' => ''], $link);
    $html = $widget->render();
    check($widget instanceof WidgetInterface && $widget->getId() === 'msm_network_inventory_' . $inventoryPartner['id'] && preg_match('/^[a-z][a-z0-9_-]{2,63}$/', $widget->getId()) === 1, 'inventory: ID per partner, MSM pattern');
    check($widget->getTitle() === 'Partner: Zeta <i>Net</i>' && str_contains($html, 'Zeta &lt;i&gt;Net&lt;/i&gt;') && !str_contains($html, '<i>'), 'inventory: name of the partner as title, escaped in the content');
    check(str_contains($html, '<a href="https://zeta.example">https://zeta.example</a>') && str_contains($html, '<a href="mailto:admin@zeta.example">admin@zeta.example</a>'), 'inventory: address and admin email as links');
    check(str_contains($html, '<td>1.200</td>') && !str_contains($html, 'active)') && str_contains($html, '<td>12</td>') && str_contains($html, '<td>80</td>'), 'inventory: websites, themes, plugins');
    check(str_contains($html, '<td>13 GB</td>') && !str_contains($html, '(uploads'), 'inventory: storage used as total only');
    check(!str_contains($html, 'is-warning') && str_contains($html, 'rrze-msm-widget-footnote') && str_contains($html, 'Measured by the partner'), 'inventory: no warning, footnote with times');
    $inventoryData = array_merge($inventoryData, ['websites_total' => null, 'websites_active' => null, 'uploads_bytes' => null, 'database_bytes' => null, 'admin_email' => '', 'recorded_at' => null]);
    $html = (new InventoryWidget($inventoryPartner, ['data' => $inventoryData, 'fetched_at' => $now - 7200, 'checked_at' => $now, 'error' => 'unreachable:connection_failed'], $link))->render();
    check(substr_count($html, 'not measured') === 2 && str_contains($html, 'not stated') && !str_contains($html, 'Measured by the partner'), 'inventory: missing values "not measured", no email "not stated"');
    check(str_contains($html, 'is-warning') && str_contains($html, 'The last retrieval failed.'), 'inventory: failed retrieval as warning, last data shown');
    $listEntry = ['data' => $inventoryData, 'fetched_at' => $now, 'checked_at' => $now, 'error' => '', 'partners' => [['name' => 'Eta', 'url' => 'https://eta.example', 'address' => '192.0.2.70']], 'partners_error' => 'refused:missing_scope'];
    $html = (new InventoryWidget($inventoryPartner, $listEntry, $link))->render();
    check(!str_contains($html, 'Partner networks') && !str_contains($html, '192.0.2.70') && !str_contains($html, 'could not be retrieved again'), 'inventory: no row "Partner networks", even with a stored list');

    // Installed software of the partner (0.1.7-1); without it the numbers as before.
    $softwareData = array_merge($inventoryData, ['software' => [
        'wordpress' => '7.2', 'php' => '8.3.6', 'database' => '',
        'plugins' => [
            ['file' => 'akismet/akismet.php', 'name' => 'Akismet <b>', 'version' => '5.3', 'network' => true, 'sites' => 40],
            ['file' => 'hello.php', 'name' => '', 'version' => '', 'network' => false, 'sites' => null],
        ],
        'themes' => [['stylesheet' => 'fau-child', 'name' => 'FAU Child', 'version' => '1.1', 'parent' => 'fau', 'network' => false, 'sites' => 1]],
        'mu_plugins' => [],
    ]]);
    $html = (new InventoryWidget($inventoryPartner, ['data' => $softwareData, 'fetched_at' => $now, 'checked_at' => $now, 'error' => ''], $link))->render();
    check(str_contains($html, 'WordPress</th><td>7.2</td>') && str_contains($html, 'PHP</th><td>8.3.6</td>') && str_contains($html, 'Database</th><td>not stated</td>'), 'software: versions, missing one "not stated"');
    check(str_contains($html, '<summary>2 entries</summary>') && str_contains($html, '<summary>1 entry</summary>') && str_contains($html, 'Must-use plugins</th><td>none'), 'software: lists closed with number of entries, empty list "none"');
    check(str_contains($html, '<li>Akismet &lt;b&gt; 5.3 – active on the whole network, used by 40 websites <code>akismet/akismet.php</code></li>') && str_contains($html, '<li>hello.php <code>hello.php</code></li>'), 'software: plugin with version, activation and websites, escaped; file as name if none, no number before the usage run');
    check(str_contains($html, '<li>FAU Child 1.1 – child theme of fau, used by 1 website <code>fau-child</code></li>') && !str_contains($html, '<td>80</td>'), 'software: theme with parent; numbers of the snapshot replaced by the lists');
    $GLOBALS['super_admin'] = false;
    check(!str_contains($widget->render(), 'zeta'), 'inventory: nothing for other users');
    $GLOBALS['super_admin'] = true;

    // Sums over this multisite and the partners (0.1.8-2).
    $ownInventory = new Inventory();
    $figure = [
        'sites_total' => 100, 'sites_active' => 90, 'users_total' => 500, 'super_admins' => 3,
        'plugins_total' => 80, 'plugins_network_active' => 10, 'themes_total' => 12, 'themes_network_enabled' => 4,
        'storage_used_bytes' => 4000000000, 'storage_volume_bytes' => 100000000000, 'storage_capacity_bytes' => 50000000000,
        'site_status' => ['active_public' => 80, 'active_private' => 10, 'archived' => 5, 'blocked' => 0, 'deleted' => 5],
        'operational_status' => ['automatic' => 95, 'technically_reachable' => 0, 'provisioning' => 0, 'dns_missing' => 5, 'technically_unreachable' => 0, 'out_of_service' => 0],
    ];
    $ownInventory->figures = $figure;
    $ownReader = new FixedSoftwareReader();
    $ownReader->plugins = ['akismet/akismet.php' => ['name' => 'Akismet', 'version' => '5.3'], 'rrze-a/rrze-a.php' => ['name' => 'A', 'version' => '1']];
    $ownReader->networkPlugins = ['rrze-a/rrze-a.php'];
    $ownReader->themes = ['fau' => ['name' => 'FAU', 'version' => '3', 'parent' => '', 'network' => true]];
    $ownSoftware = new SoftwareSource($ownInventory, $ownReader);
    $partnerSoftware = [
        'wordpress' => '7.2', 'php' => '8.3', 'database' => '',
        'plugins' => [
            ['file' => 'akismet/akismet.php', 'name' => 'Akismet', 'version' => '5.2', 'network' => true, 'sites' => 1],
            ['file' => 'rrze-c/rrze-c.php', 'name' => 'C', 'version' => '1', 'network' => false, 'sites' => 0],
        ],
        'themes' => [
            ['stylesheet' => 'fau', 'name' => 'FAU', 'version' => '3', 'parent' => '', 'network' => false, 'sites' => 4],
            ['stylesheet' => 'fau-child', 'name' => 'Child', 'version' => '1', 'parent' => 'fau', 'network' => false, 'sites' => 1],
        ],
        'mu_plugins' => [],
    ];
    $partnerFigures = array_replace($figure, ['sites_total' => 20, 'sites_active' => 20, 'users_total' => 7, 'super_admins' => null, 'storage_volume_bytes' => null, 'site_status' => array_replace($figure['site_status'], ['active_public' => 20, 'active_private' => 0, 'archived' => 0, 'deleted' => 0]), 'operational_status' => array_replace($figure['operational_status'], ['automatic' => 20, 'dns_missing' => 0])]);
    $withFigures = [$inventoryPartner, ['data' => array_merge($inventoryData, ['figures' => $partnerFigures, 'software' => $partnerSoftware]), 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']];
    $etaPartner = array_merge($inventoryPartner, ['name' => 'Eta <b>']);
    $withoutFigures = [$etaPartner, ['data' => $inventoryData, 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']];
    $totals = (new NetworkTotals($ownInventory, [$withFigures, $withoutFigures], $ownSoftware))->totals();
    check($totals['included'] === 2 && $totals['partners'] === 1 && $totals['missing'] === ['Eta <b>'], 'totals: own and one partner in the sum, partner without figures named');
    check($totals['figures']['sites_total'] === 120 && $totals['figures']['users_total'] === 507 && $totals['figures']['super_admins'] === 3 && $totals['figures']['storage_used_bytes'] === 8000000000, 'totals: numbers added, an unknown value of one multisite is left out');
    check($totals['figures']['plugins_total'] === 3 && $totals['figures']['plugins_network_active'] === 2 && $totals['figures']['themes_total'] === 2 && $totals['figures']['themes_network_enabled'] === 1, 'totals: plugins and themes counted once in the network, network-wide if so on one multisite');
    $oldPartner = [$inventoryPartner, ['data' => array_merge($inventoryData, ['figures' => $partnerFigures, 'software' => null]), 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']];
    $partial = (new NetworkTotals($ownInventory, [$oldPartner], $ownSoftware))->totals()['figures'];
    check($partial['plugins_total'] === null && $partial['themes_network_enabled'] === null && $partial['sites_total'] === 120, 'totals: without the software of one multisite no plugin and theme numbers, the rest is added');
    check($totals['figures']['site_status']['active_public'] === 100 && $totals['figures']['operational_status']['automatic'] === 115 && $totals['figures']['operational_status']['dns_missing'] === 5, 'totals: states added');
    check($totals['limit_bytes'] === 150000000000, 'totals: storage limit = own volume + capacity of the partner without volume');
    $html = (new NetworkStatisticsWidget(new NetworkTotals($ownInventory, [$withFigures, $withoutFigures], $ownSoftware)))->render();
    check(substr_count($html, 'class="rrze-msm-stat-tile"') === 5 && str_contains($html, '<ul class="rrze-msm-stat-tiles">'), 'statistics: five tiles with the documented MSM classes');
    check(str_contains($html, '<span class="rrze-msm-stat-label">Sites</span><span class="rrze-msm-stat-value">120</span><span class="rrze-msm-stat-detail">of which 110 active</span>') && str_contains($html, 'of which 3 super admins') && str_contains($html, '<span class="rrze-msm-stat-value">8 GB</span><span class="rrze-msm-stat-detail">of 150 GB</span>'), 'statistics: sums with detail line, storage with limit');
    check(str_contains($html, '<span class="rrze-msm-stat-label">Accounts</span><span class="rrze-msm-stat-value">507</span>') && !str_contains($html, '>Users<'), 'statistics: accounts, not users');
    check(str_contains((new NetworkStatisticsWidget(new NetworkTotals($ownInventory, [], $ownSoftware)))->getDescription(), 'counted more than once'), 'statistics: description warns about counting a person more than once');
    check(str_contains($html, 'Sum of 2 multisites (partners: 1).') && str_contains($html, 'No figures yet from: Eta &lt;b&gt;') && !str_contains($html, '<b>'), 'statistics: footnote names the sum and the missing partner, escaped');
    check(!str_contains($html, 'Manage partners') && !str_contains($html, '<a '), 'statistics: no link "Manage partners"');
    $html = (new NetworkSiteStatusWidget(new NetworkTotals($ownInventory, [$withFigures], $ownSoftware), (new Api())->getStatusKeyClasses()))->render();
    check(substr_count($html, 'class="rrze-msm-stat-tile"') === 6 && !str_contains($html, 'Blocked') && !str_contains($html, 'Technically reachable'), 'site status: only states with websites');
    check(strpos($html, 'Active, excluded from search engines') < strpos($html, 'Active and public') && str_contains($html, '<span class="rrze-msm-stat-key rrze-msm-status-active" aria-hidden="true"></span>Active and public</span><span class="rrze-msm-stat-value">100</span>') && str_contains($html, 'rrze-msm-status-dns-missing') && str_contains($html, '>Archived</span>'), 'site status: order of the MSM, colour key from the Api, no key without class');
    // Network websites: one stacked bar per multisite, drawn by the MSM.
    $barsApi = new Api();
    $bigPartner = [array_merge($inventoryPartner, ['name' => 'Big <i>']), ['data' => array_merge($inventoryData, ['figures' => array_replace($partnerFigures, ['site_status' => array_replace($figure['site_status'], ['active_public' => 300, 'active_private' => 0, 'archived' => 0, 'blocked' => 2, 'deleted' => 0])]), 'software' => $partnerSoftware]), 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']];
    $html = (new NetworkWebsitesWidget(new NetworkTotals($ownInventory, [$withFigures, $bigPartner, $withoutFigures], $ownSoftware), $barsApi, 'Own network', 'https://own.example'))->render();
    $bars = $barsApi->stacked;
    check(str_starts_with($html, '<stacked-bars>') && array_column($bars['rows'], 'label') === ['Big <i>', 'Own network', $inventoryPartner['name']], 'websites: one stacked bar per multisite with figures, named after the network, most websites first');
    check(array_column($bars['rows'], 'total') === [302, 100, 20] && array_column($bars['rows'], 'total_label') === ['302', '100', '20'], 'websites: total for the length and as text');
    check($bars['rows'][1]['values']['archived'] === ['value' => 5, 'label' => '5'] && $bars['rows'][1]['values']['blocked'] === ['value' => 0, 'label' => '0'] && array_keys($bars['rows'][1]['values']) === ['active_public', 'active_private', 'archived', 'blocked', 'deleted'], 'websites: value of every state per multisite, in the order of the MSM');
    check(array_column($bars['series'], 'label') === ['Active and public', 'Active, excluded from search engines', 'Archived', 'Blocked', 'Marked for deletion'] && $bars['series'][0]['key'] === 'active_public' && $bars['series'][0]['color'] === '#43A047' && $bars['label'] === 'Network websites', 'websites: series = states with websites, in order, colours of the MSM');
    check(str_contains($html, 'No figures yet from: Eta &lt;b&gt;') && !str_contains($html, 'Sum of'), 'websites: footnote names multisites without figures, no sum sentence');
    check(!str_contains($html, 'Manage partners'), 'websites: no link "Manage partners"');
    check(array_column($bars['rows'], 'url') === ['https://zeta.example/wp-admin/admin.php?page=rrze-multisite-manager-dashboard', 'https://own.example/wp-admin/admin.php?page=rrze-multisite-manager-dashboard', 'https://zeta.example/wp-admin/admin.php?page=rrze-multisite-manager-dashboard'], 'websites: names link to the MSM dashboard on the main site of each network');
    $badUrl = [array_merge($inventoryPartner, ['url' => 'javascript:alert(1)']), $withFigures[1]];
    $badApi = new Api();
    (new NetworkWebsitesWidget(new NetworkTotals($ownInventory, [$badUrl], $ownSoftware), $badApi, 'Own', 'https://own.example/'))->render();
    check(array_column($badApi->stacked['rows'], 'url') === ['https://own.example/wp-admin/admin.php?page=rrze-multisite-manager-dashboard', ''], 'websites: no link without an http(s) address, no double slash');
    $legendApi = new Api();
    $html = (new NetworkWebsitesWidget(new NetworkTotals($ownInventory, [$withFigures], $ownSoftware), $legendApi, 'Own', 'https://own.example'))->render();
    check($html === '<stacked-bars>', 'websites: no footnote when every multisite has figures');
    $emptyPartner = [array_merge($inventoryPartner, ['name' => 'Empty']), ['data' => array_merge($inventoryData, ['figures' => array_replace($partnerFigures, ['site_status' => array_fill_keys(['active_public', 'active_private', 'archived', 'blocked', 'deleted'], 0)])]), 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']];
    $emptyApi = new Api();
    (new NetworkWebsitesWidget(new NetworkTotals($ownInventory, [$emptyPartner], $ownSoftware), $emptyApi, 'Own', 'https://own.example'))->render();
    check(array_column($emptyApi->stacked['rows'], 'label') === ['Own'], 'websites: no bar for a multisite without websites');
    check(!in_array('Blocked', array_column($legendApi->stacked['series'], 'label'), true) && count($legendApi->stacked['series']) === 4, 'websites: no series for a state without websites');
    check(!str_contains($html, '<i>') && !str_contains($html, '<b>'), 'websites: names reach the MSM unescaped as data and are not output here');
    // Network storage: one stacked bar per multisite, uploads and database (WordPress values only).
    $ownInventory->snapshot = ['filesystem_bytes' => 6000000000, 'space_used_bytes' => 4000000000, 'database_bytes' => 2000000000];
    $storeFull = [array_merge($inventoryPartner, ['name' => 'Full']), ['data' => ['uploads_bytes' => 15000000000, 'database_bytes' => 5000000000], 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']];
    $storeOld = [array_merge($inventoryPartner, ['name' => 'Old', 'url' => 'https://old.example']), ['data' => ['uploads_bytes' => 1000000000, 'database_bytes' => null], 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']];
    $storeNone = [array_merge($inventoryPartner, ['name' => 'None <b>']), ['data' => ['uploads_bytes' => null, 'database_bytes' => null], 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']];
    $storageApi = new Api();
    $html = (new NetworkStorageWidget($ownInventory, [$storeOld, $storeFull, $storeNone], $storageApi, 'Own', 'https://own.example'))->render();
    $bars = $storageApi->stacked;
    check(array_column($bars['rows'], 'label') === ['Full', 'Own', 'Old'] && array_column($bars['rows'], 'total') === [20000000000, 6000000000, 1000000000] && array_column($bars['rows'], 'total_label') === ['20 GB', '6 GB', '1 GB'], 'storage: one bar per multisite with values, largest first, total');
    check($bars['rows'][1]['values'] === ['uploads' => ['value' => 4000000000, 'label' => '4 GB'], 'database' => ['value' => 2000000000, 'label' => '2 GB']], 'storage: uploads as WordPress counts them (not the storage analysis) and database');
    check($bars['rows'][2]['values']['database'] === ['value' => null, 'label' => ''], 'storage: unknown database is null (not drawn, "–" in the table)');
    check($bars['rows'][1]['url'] === 'https://own.example/wp-admin/admin.php?page=rrze-multisite-manager-dashboard' && $bars['rows'][2]['url'] === 'https://old.example/wp-admin/admin.php?page=rrze-multisite-manager-dashboard', 'storage: names link to the MSM dashboard of the network');
    check(array_column($bars['series'], 'label') === ['Uploads', 'Database'] && array_column($bars['series'], 'key') === ['uploads', 'database'] && $bars['series'][0]['color'] === '#4394e5' && $bars['series'][1]['color_dark'] === '#63993d', 'storage: series uploads and database, colours of the MSM');
    check(str_contains($html, 'No storage values yet from: None &lt;b&gt;.') && !str_contains($html, 'Manage partners') && !str_contains($html, '<b>'), 'storage: footnote names multisites without values, escaped, no link');
    $storageApi = new Api();
    $html = (new NetworkStorageWidget($ownInventory, [$storeFull], $storageApi, 'Own', 'https://own.example'))->render();
    check($html === '<stacked-bars>', 'storage: no footnote when all values are known');
    $dbOnlyApi = new Api();
    (new NetworkStorageWidget($ownInventory, [[array_merge($inventoryPartner, ['name' => 'Db']), ['data' => ['uploads_bytes' => null, 'database_bytes' => 700000000], 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']]], $dbOnlyApi, 'Own', 'https://own.example'))->render();
    check($dbOnlyApi->stacked['rows'][1]['values']['uploads']['value'] === null && $dbOnlyApi->stacked['rows'][1]['total'] === 700000000, 'storage: only the database known, uploads null');
    // MSM before 1.4.27-1 or no complete run since: network row without uploads, website rows with them.
    $ownInventory->snapshot = ['space_used_bytes' => null, 'database_bytes' => 226000000];
    $ownInventory->sites = [1 => ['space_used_bytes' => 300000000], 2 => ['space_used_bytes' => null], 3 => ['space_used_bytes' => 700000000]];
    $siteSumApi = new Api();
    (new NetworkStorageWidget($ownInventory, [], $siteSumApi, 'Own', 'https://own.example'))->render();
    check($siteSumApi->stacked['rows'][0]['values']['uploads']['value'] === 1000000000 && $siteSumApi->stacked['rows'][0]['total'] === 1226000000, 'storage: without network value the uploads are the sum of the website rows');
    $ownInventory->sites = [];
    $ownInventory->snapshot = null;
    $html = (new NetworkStorageWidget($ownInventory, [$storeNone], new Api(), 'Own', 'https://own.example'))->render();
    check(str_contains($html, 'There are no storage values yet.') && str_contains($html, 'No storage values yet from: this multisite, None &lt;b&gt;.'), 'storage: no values anywhere, notice and missing multisites');
    $GLOBALS['super_admin'] = false;
    $hiddenStorage = new Api();
    (new NetworkStorageWidget($ownInventory, [$storeFull], $hiddenStorage, 'Own', 'https://own.example'))->render();
    check($hiddenStorage->stacked === [], 'storage: nothing for other users');
    $GLOBALS['super_admin'] = true;
    $ownInventory->figures = null;
    $html = (new NetworkStatisticsWidget(new NetworkTotals($ownInventory, [$withoutFigures], $ownSoftware)))->render();
    check(str_contains($html, 'There are no figures yet.') && !str_contains($html, 'rrze-msm-stat-tile'), 'statistics: no figures anywhere, notice');
    $html = (new NetworkWebsitesWidget(new NetworkTotals($ownInventory, [$withoutFigures], $ownSoftware), new Api(), 'Own', 'https://own.example'))->render();
    check(str_contains($html, 'There are no figures yet.') && str_contains($html, 'this multisite, Eta &lt;b&gt;') && !str_contains($html, 'stacked'), 'websites: no figures anywhere, notice and missing multisites');
    check((new NetworkTotals($ownInventory, [$withFigures], $ownSoftware))->totals()['missing'] === ['this multisite'], 'totals: own multisite without dashboard run named');
    $onlyPartner = (new NetworkTotals($ownInventory, [$withFigures], $ownSoftware))->totals();
    check($onlyPartner['figures']['super_admins'] === null && $onlyPartner['figures']['sites_total'] === 20, 'totals: a value no multisite reported stays null (not 0)');
    $noLimit = [$inventoryPartner, ['data' => array_merge($inventoryData, ['figures' => array_replace($partnerFigures, ['storage_capacity_bytes' => null]), 'software' => $partnerSoftware]), 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']];
    check((new NetworkTotals($ownInventory, [$withFigures, $noLimit], $ownSoftware))->totals()['limit_bytes'] === null, 'totals: no storage limit if one multisite has neither volume nor capacity');
    $html = (new NetworkSiteStatusWidget(new NetworkTotals($ownInventory, [$withFigures], $ownSoftware), []))->render();
    check(str_contains($html, '<p class="rrze-msm-widget-footnote">Sum of') && !str_contains($html, 'Manage partners'), 'site status: footnote with the sum, without link');
    $GLOBALS['super_admin'] = false;
    check(!str_contains((new NetworkSiteStatusWidget(new NetworkTotals($ownInventory, [$withFigures], $ownSoftware), []))->render(), 'rrze-msm-stat'), 'site status: nothing for other users');
    $hiddenApi = new Api();
    (new NetworkWebsitesWidget(new NetworkTotals($ownInventory, [$withFigures], $ownSoftware), $hiddenApi, 'Own', 'https://own.example'))->render();
    check($hiddenApi->stacked === [], 'websites: nothing for other users');
    $GLOBALS['super_admin'] = true;

    // Result notice after the button "Retrieve inventory": link to the view "Network".
    $viewTab = new PartnersTab(new ConnectionPolicy(settings(true, '192.0.2.0/24')), $keys, $store, 'https://a.example', 'A', null, null, null, null, new NetworkViewLink(new Api()));
    $GLOBALS['site_transients']['rrze_msm_network_partner_result_7'] = ['code' => ActionResult::INVENTORY_RECEIVED, 'ok' => true, 'detail' => ''];
    $html = $viewTab->renderAdditional();
    check(str_contains($html, 'notice-success') && str_contains($html, '<a href="https://a.example/wp-admin/admin.php?page=rrze-multisite-manager-dashboard&amp;view=msm-network">Show the inventory in the dashboard view “Network”</a>'), 'inventory retrieved: link to the dashboard view "Network"');
    $GLOBALS['site_transients']['rrze_msm_network_partner_result_7'] = ['code' => ActionResult::SCOPES_CHANGED, 'ok' => true, 'detail' => ''];
    check(!str_contains($viewTab->renderAdditional(), 'view=msm-network'), 'other result: no link to the view');
    check((new RRZE\MsmNetwork\Admin\NetworkViewLink(new Api()))->url('msm_network_inventory_7') === 'https://a.example/wp-admin/admin.php?page=rrze-multisite-manager-dashboard&view=msm-network#rrze-msm-widget-msm_network_inventory_7', 'view link: built by the MSM (Api::getDashboardViewUrl()), optionally with jump to a widget');

    // Network overview, plugin and theme overview, theme usage, status distribution.
    $GLOBALS['site_options']['admin_email'] = 'own@a.example';
    $ownInventory->snapshot = ['recorded_at' => $now - 60, 'websites_total' => 100, 'websites_active' => 90, 'plugin_count' => 2, 'theme_count' => 1, 'space_used_bytes' => 4000000000, 'database_bytes' => 2000000000];
    $ownInventory->themeUsage = ['fau' => 7];
    $ownInventory->figures = $figure;
    $withFigures[1]['data'] = array_merge($withFigures[1]['data'], ['websites_total' => 1200, 'websites_active' => 1100]);
    $oldPartner = [array_merge($inventoryPartner, ['name' => 'Old']), ['data' => array_merge($inventoryData, ['name' => 'Old <s>']), 'fetched_at' => $now, 'checked_at' => $now, 'error' => 'unreachable:connection_failed']];
    $networkInventory = new NetworkInventory(new InventorySource($ownInventory, $ownSoftware, 'https://a.example', 'Own <u>'), [$withFigures, $oldPartner], 'https://a.example');
    $columns = $networkInventory->columns();
    check(array_column($columns, 'name') === ['Local', 'Zeta <i>Net</i>', 'Old <s>'] && $columns[0]['own'] && $columns[0]['data']['name'] === 'Own' && $columns[0]['data']['websites_total'] === 100 && $columns[0]['entry'] === null, 'network inventory: own column first ("Local", checked like a partner answer), then partners with the name they reported');
    $overview = new NetworkOverviewWidget($networkInventory);
    check($overview->getAvailableWidths() === ['full', 'half'] && $overview->getDefaultWidth() === 'half' && $overview->getId() === Config::WIDGET_NETWORK_OVERVIEW, 'network overview: at least half wide');
    $html = $overview->render();
    check(str_contains($html, '<thead><tr><td></td><th scope="col">Local</th><th scope="col">Zeta &lt;i&gt;Net&lt;/i&gt;</th><th scope="col">Old &lt;s&gt;</th></tr></thead>') && !str_contains($html, '<s>') && !str_contains($html, '<i>'), 'network overview: one column per multisite, own first, names escaped');
    check(str_contains($html, '<tr><th scope="row">Websites</th><td>100</td><td>1.200</td><td>not measured</td></tr>') && str_contains($html, '<tr><th scope="row">Storage used</th><td>6 GB</td><td>not measured</td><td>not measured</td></tr>') && !str_contains($html, 'active)') && !str_contains($html, '(uploads') && str_contains($html, '<tr><th scope="row">Plugins</th><td>2</td><td>2</td><td>80</td></tr>') && str_contains($html, '<tr><th scope="row">Themes</th><td>1</td><td>2</td><td>12</td></tr>'), 'network overview: websites and storage as totals only, plugins and themes as numbers');
    check(!str_contains($html, '<details') && !str_contains($html, 'Partner networks') && str_contains($html, '<th scope="row">Must-use plugins</th><td>0</td><td>0</td><td>not stated</td>') && str_contains($html, '<th scope="row">WordPress</th><td>7.2</td><td>7.2</td><td>not stated</td>'), 'network overview: no lists, no partner networks, old partners without software list "not stated"');
    check(str_contains($html, 'href="mailto:own@a.example"') && str_contains($html, 'The last retrieval failed for Old &lt;s&gt;'), 'network overview: own admin email, failed retrieval named');
    $tableApi = new Api();
    $plugins = new SoftwareOverviewWidget($networkInventory, $tableApi, SoftwareOverviewWidget::PLUGINS);
    $html = $plugins->render();
    $table = $tableApi->filterTable;
    check($plugins->getId() === Config::WIDGET_PLUGIN_OVERVIEW && $table['columns'] === ['Name', ['label' => 'Version status', 'hidden' => true], 'Local', 'Zeta <i>Net</i>'] && $plugins->getTitle() === 'Network plugin overview', 'plugin overview: title, columns Name, status without visible header, Local, partners with software list (escaped by the MSM)');
    check($table['rows'] === [['name' => 'A', 'cells' => ['A', ['status' => 'ok', 'label' => 'Same version everywhere'], '1', ''], 'url' => 'https://a.example/wp-admin/admin.php?page=rrze-multisite-manager-plugin-details&plugin=rrze-a%2Frrze-a.php'], ['name' => 'Akismet', 'cells' => ['Akismet', ['status' => 'critical', 'label' => 'Different versions'], '5.3', '5.2'], 'url' => 'https://a.example/wp-admin/admin.php?page=rrze-multisite-manager-plugin-details&plugin=akismet%2Fakismet.php'], ['name' => 'C', 'cells' => ['C', ['status' => 'ok', 'label' => 'Same version everywhere'], '', '1']]], 'plugin overview: one row per plugin by name, version per multisite, empty cell if it does not have it, name for the filter; plugins installed here link to the MSM plugin details, others not');
    check($table['args'] === ['table_id' => 'msm-network-plugins', 'filter_label' => 'Filter plugins:', 'filter_placeholder' => 'Search by plugin name'], 'plugin overview: table of the MSM with filter by plugin name (rows per page and pagination by the MSM)');
    check(str_starts_with($html, '<div class="rrze-msm-network-scroll"><filter-table></div>') && str_contains($html, 'No software list yet from: Old &lt;s&gt;.') && str_contains($html, '3 plugins in the network.'), 'plugin overview: multisites without list named, count');
    (new SoftwareOverviewWidget($networkInventory, $tableApi, SoftwareOverviewWidget::THEMES))->render();
    check($tableApi->filterTable['rows'] === [['name' => 'Child', 'cells' => ['Child', ['status' => 'ok', 'label' => 'Same version everywhere'], '', '1']], ['name' => 'FAU', 'cells' => ['FAU', ['status' => 'ok', 'label' => 'Same version everywhere'], '3', '3'], 'url' => 'https://a.example/wp-admin/admin.php?page=rrze-multisite-manager-theme-details&theme=fau']] && $tableApi->filterTable['args']['table_id'] === 'msm-network-themes' && $tableApi->filterTable['args']['filter_label'] === 'Filter themes:', 'theme overview: themes by stylesheet with version per multisite, own table ID and filter; only themes installed here link to the MSM theme details');
    $noVersion = [$inventoryPartner, ['data' => array_merge($inventoryData, ['software' => array_replace($partnerSoftware, ['plugins' => [['file' => 'x/x.php', 'name' => '', 'version' => '', 'network' => false, 'sites' => 0]]])]), 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']];
    $ownSoftwareEmpty = new SoftwareSource($ownInventory, new FixedSoftwareReader());
    (new SoftwareOverviewWidget(new NetworkInventory(new InventorySource($ownInventory, $ownSoftwareEmpty, 'https://a.example', 'Own'), [$noVersion], 'https://a.example'), $tableApi, SoftwareOverviewWidget::PLUGINS))->render();
    check($tableApi->filterTable['rows'] === [['name' => 'x/x.php', 'cells' => ['x/x.php', ['status' => 'unknown', 'label' => 'No version reported', 'color' => 'warning'], '', 'no version']]], 'plugin overview: file without name, "no version" if installed without version');
    $firstReader = new FixedSoftwareReader();
    $firstReader->plugins = ['x/x.php' => ['name' => 'First', 'version' => '2']];
    $secondName = [$inventoryPartner, ['data' => array_merge($inventoryData, ['software' => array_replace($partnerSoftware, ['plugins' => [['file' => 'x/x.php', 'name' => 'Second', 'version' => '1', 'network' => false, 'sites' => 0]]])]), 'fetched_at' => $now, 'checked_at' => $now, 'error' => '']];
    (new SoftwareOverviewWidget(new NetworkInventory(new InventorySource($ownInventory, new SoftwareSource($ownInventory, $firstReader), 'https://a.example', 'Own'), [$secondName], 'https://a.example'), $tableApi, SoftwareOverviewWidget::PLUGINS))->render();
    check($tableApi->filterTable['rows'] === [['name' => 'First', 'cells' => ['First', ['status' => 'critical', 'label' => 'Different versions'], '2', '1'], 'url' => 'https://a.example/wp-admin/admin.php?page=rrze-multisite-manager-plugin-details&plugin=x%2Fx.php']], 'plugin overview: one row per file, name of the first multisite that reported one');
    $pieApi = new Api();
    $html = (new NetworkThemeUsageWidget($networkInventory, $pieApi))->render();
    check($html === '<pie-chart><p class="rrze-msm-widget-footnote">No theme usage yet from: Old &lt;s&gt;.</p>' && $pieApi->pie['website_counts'] === true, 'theme usage: ring chart of the MSM, multisites without usage numbers named');
    check($pieApi->pie['items'] === [['label' => 'FAU', 'value' => 11, 'accent' => 'category'], ['label' => 'Child', 'value' => 1, 'accent' => 'category']], 'theme usage: websites per theme added up over the multisites, most first');
    $ownInventory->themeUsage = [];
    $html = (new NetworkThemeUsageWidget(new NetworkInventory(new InventorySource($ownInventory, new SoftwareSource($ownInventory, $ownReader), 'https://a.example', 'Own'), [$withFigures], 'https://a.example'), $pieApi))->render();
    check(array_column($pieApi->pie['items'], 'value') === [4, 1] && str_contains($html, 'No theme usage yet from: Local.'), 'theme usage: own multisite without usage index not counted, but named');
    $statusApi = new Api();
    $html = (new NetworkStatusDistributionWidget(new NetworkTotals($ownInventory, [$withFigures, $withoutFigures], $ownSoftware), $statusApi))->render();
    check(str_starts_with($html, '<pie-chart>') && str_contains($html, 'No figures yet from: Eta &lt;b&gt;') && $statusApi->pie['website_counts'] === true, 'status distribution: ring chart with footnote of the sum');
    check($statusApi->pie['items'] === [['label' => 'Active and public', 'value' => 100, 'status_key' => 'active_public'], ['label' => 'Active, excluded from search engines', 'value' => 10, 'status_key' => 'active_private'], ['label' => 'Archived', 'value' => 5, 'status_key' => 'archived'], ['label' => 'Blocked', 'value' => 0, 'status_key' => 'blocked'], ['label' => 'Marked for deletion', 'value' => 5, 'status_key' => 'deleted']], 'status distribution: WordPress states added up, in the order and colours of the MSM');
    $GLOBALS['super_admin'] = false;
    $hiddenPie = new Api();
    (new NetworkThemeUsageWidget($networkInventory, $hiddenPie))->render();
    (new NetworkStatusDistributionWidget(new NetworkTotals($ownInventory, [$withFigures], $ownSoftware), $hiddenPie))->render();
    check($hiddenPie->pie === [] && !str_contains($overview->render(), 'Local') && ($tableApi->filterTable = []) === [] && !str_contains($plugins->render(), 'filter-table') && $tableApi->filterTable === [], 'new widgets: nothing for other users');
    $GLOBALS['super_admin'] = true;

    // Sections of the tab "Network", drawn by the MSM.
    $settings = settings(true, '192.0.2.0/24');
    $tab = new NetworkSettingsTab($settings, new ConnectionPolicy($settings), new Logger(), new PartnersTab(new ConnectionPolicy($settings), $keys, $store, 'https://a.example', 'A'));
    check($tab instanceof SettingsTabSectionsInterface && array_keys($tab->getSections()) === [Config::SECTION_SETTINGS, Config::SECTION_PARTNERS], 'sections settings and partners, in this order');
    check(preg_grep('/^[a-z][a-z0-9_-]{2,63}$/', array_keys($tab->getSections())) === array_keys($tab->getSections()), 'section slugs match the MSM pattern');
    check(str_contains($tab->renderFields(), 'name="msm-network[enabled]"') && $tab->renderAdditional() === '', 'without setSection(): settings');
    $tab->setSection(Config::SECTION_PARTNERS);
    check($tab->renderFields() === '', 'section partners: no MSM form');
    $tab->setSection('nonsense');
    check(str_contains($tab->renderFields(), 'name="msm-network[enabled]"'), 'unknown section: settings');
    check(!str_contains($tab->renderFields(), 'rrze-msm-subtabs'), 'no own sub tab navigation');
    $tab = new NetworkSettingsTab($settings, new ConnectionPolicy($settings), new Logger());
    $tab->setSection(Config::SECTION_PARTNERS);
    check($tab->getSections() === [] && str_contains($tab->renderFields(), 'name="msm-network[enabled]"'), 'without partners: no sections, settings only');
    check(str_contains($tab->renderFields(), '<div class="rrze-msm-network rrze-msm-network-settings">'), 'settings: inside the wrapper of the plugin');
    check(str_contains((new PartnersTab(new ConnectionPolicy($settings), $keys, $store, 'https://a.example', 'A'))->renderAdditional(), '<div class="rrze-msm-network rrze-msm-network-settings rrze-msm-network-partners">'), 'partners: inside the wrapper of the plugin');

    // Wrapper around the own widgets (plugin review 22.12.2026).
    // A widget of another plugin, for wrapAll().
    final class FixedTestWidget implements \RRZE\MultisiteManager\Extension\WidgetInterface {
        private string $id;

        public function __construct(string $id) {
            $this->id = $id;
        }

        public function getId(): string {
            return $this->id;
        }

        public function getTitle(): string {
            return 'Other';
        }

        public function getDescription(): string {
            return '';
        }

        public function getAvailableWidths(): array {
            return ['50'];
        }

        public function getDefaultWidth(): string {
            return '50';
        }

        public function render(): string {
            return '<p>Other</p>';
        }
    }

    $foreign = new FixedTestWidget('other-plugin');
    $framed = WidgetFrame::wrapAll([$status, $foreign]);
    check($framed[0] instanceof WidgetFrame && $framed[0]->getWidget() === $status && $framed[1] instanceof WidgetFrame, 'wrapAll: every given widget framed');
    check($framed[0]->getId() === $status->getId() && $framed[0]->getTitle() === $status->getTitle() && $framed[0]->getDescription() === $status->getDescription() && $framed[0]->getAvailableWidths() === $status->getAvailableWidths() && $framed[0]->getDefaultWidth() === $status->getDefaultWidth(), 'frame passes ID, title, description and widths on');
    check($framed[0]->render() === '<div class="rrze-msm-network">' . $status->render() . '</div>', 'frame: widget markup inside the wrapper');
    check(WidgetFrame::wrapAll($framed)[0] === $framed[0], 'frame not wrapped twice');
    check(WidgetFrame::wrapAll(['x']) === ['x'], 'non-widgets passed on unchanged (the MSM refuses them)');

    finish('dashboard');
}
