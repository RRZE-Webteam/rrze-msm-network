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
    require dirname(__DIR__) . '/Support/msm-doubles.php';

    use RRZE\MsmNetwork\Admin\NetworkSettingsTab;
    use RRZE\MsmNetwork\Admin\PartnersTab;
    use RRZE\MsmNetwork\Admin\PartnersLink;
    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Dashboard\InventoryWidget;
    use RRZE\MsmNetwork\Dashboard\RequestsWidget;
    use RRZE\MsmNetwork\Dashboard\StatusWidget;
    use RRZE\MsmNetwork\Admin\PartnerDates;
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

    function is_super_admin() {
        return $GLOBALS['super_admin'];
    }

    function current_user_can($capability) {
        return $capability === 'manage_network_options' && $GLOBALS['super_admin'];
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

    foreach ([$status, $requests] as $widget) {
        check($widget instanceof WidgetInterface, get_class($widget) . ': implements the MSM interface');
        check(preg_match('/^[a-z][a-z0-9_-]{2,63}$/', $widget->getId()) === 1 && str_starts_with($widget->getId(), 'msm_network_'), get_class($widget) . ': ID matches the MSM pattern, with the plugin prefix');
        check(array_diff($widget->getAvailableWidths(), ['full', 'half', 'third', 'quarter']) === [] && in_array($widget->getDefaultWidth(), $widget->getAvailableWidths(), true), get_class($widget) . ': widths known to the MSM');
    }

    check(preg_match('/^[a-z][a-z0-9_-]{2,63}$/', Config::VIEW_SLUG) === 1 && !in_array(Config::VIEW_SLUG, ['default', 'plugins', 'themes', 'websites', 'monitoring', 'system_environment', 'all_widgets'], true), 'view slug valid and not reserved by the MSM');

    // State of the network function.
    check(str_contains($status->render(), 'Network function: off.') && str_contains($status->render(), 'is-info'), 'status: off');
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
    check(str_contains($html, '1.200 (1.100 active)') && str_contains($html, '<td>12</td>') && str_contains($html, '<td>80</td>'), 'inventory: websites, themes, plugins');
    check(str_contains($html, '13 GB (uploads 10 GB, database 3 GB)'), 'inventory: storage used');
    check(!str_contains($html, 'is-warning') && str_contains($html, 'rrze-msm-widget-footnote') && str_contains($html, 'Measured by the partner'), 'inventory: no warning, footnote with times');
    $inventoryData = array_merge($inventoryData, ['websites_total' => null, 'websites_active' => null, 'uploads_bytes' => null, 'database_bytes' => null, 'admin_email' => '', 'recorded_at' => null]);
    $html = (new InventoryWidget($inventoryPartner, ['data' => $inventoryData, 'fetched_at' => $now - 7200, 'checked_at' => $now, 'error' => 'unreachable:connection_failed'], $link))->render();
    check(substr_count($html, 'not measured') === 2 && str_contains($html, 'not stated') && !str_contains($html, 'Measured by the partner'), 'inventory: missing values "not measured", no email "not stated"');
    check(str_contains($html, 'is-warning') && str_contains($html, 'The last retrieval failed.'), 'inventory: failed retrieval as warning, last data shown');
    check(!str_contains($html, 'Partner networks'), 'inventory: no partner list row without the scope');
    $listEntry = ['data' => $inventoryData, 'fetched_at' => $now, 'checked_at' => $now, 'error' => '', 'partners' => [['name' => 'Eta <script>x</script>', 'url' => 'https://eta.example', 'address' => '192.0.2.70'], ['name' => '', 'url' => 'https://theta.example', 'address' => '']], 'partners_error' => ''];
    $html = (new InventoryWidget($inventoryPartner, $listEntry, $link))->render();
    check(str_contains($html, 'Partner networks') && str_contains($html, '<li><a href="https://eta.example">Eta &lt;script&gt;x&lt;/script&gt;</a> (192.0.2.70)</li>') && str_contains($html, '<li><a href="https://theta.example">https://theta.example</a></li>') && !str_contains($html, '<script>'), 'inventory: partner networks with link and IP, escaped; address as name if none');
    check(!str_contains($html, 'could not be retrieved again'), 'inventory: no list warning without error');
    $html = (new InventoryWidget($inventoryPartner, array_merge($listEntry, ['partners' => [], 'partners_error' => 'refused:missing_scope']), $link))->render();
    check(str_contains($html, 'Partner networks</th><td>none') && str_contains($html, 'could not be retrieved again'), 'inventory: empty list "none", failure of the list noted');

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

    finish('dashboard');
}
