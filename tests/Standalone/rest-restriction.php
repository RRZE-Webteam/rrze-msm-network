<?php
/**
 * Regression for the notice about the REST restriction of RRZE Settings
 * (Network\RrzeSettingsRest, Admin\RestRestrictionNotice):
 * - no notice without RRZE Settings, with the restriction off or with an
 *   entry that covers the namespace (route, prefix, slashes, spaces);
 * - notice with the entry to add and the link while the restriction is on
 *   and no entry, a partial or a similar entry covers the namespace;
 * - the settings tab shows it only while connections are possible;
 * - the option of RRZE Settings is never changed.
 * Run: php tests/Standalone/rest-restriction.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/bootstrap.php';
    require dirname(__DIR__) . '/Support/msm-doubles.php';

    use RRZE\MsmNetwork\Admin\NetworkSettingsTab;
    use RRZE\MsmNetwork\Admin\RestRestrictionNotice;
    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Network\ConnectionPolicy;
    use RRZE\MsmNetwork\Network\RrzeSettingsRest;
    use RRZE\MsmNetwork\Settings;
    use RRZE\MultisiteManager\Extension\Logger;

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

    function esc_url($url) {
        return htmlspecialchars((string)$url, ENT_QUOTES, 'UTF-8');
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

    function checked($checked, $current = true, $display = true) {
        return (string)$checked === (string)$current ? " checked='checked'" : '';
    }

    function sanitize_key($key) {
        return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$key));
    }

    function current_user_can($capability) {
        return $capability === 'manage_network_options' && $GLOBALS['can_manage_network_options'];
    }

    function get_current_user_id() {
        return 7;
    }

    function network_admin_url($path = '') {
        return 'https://a.example.org/wp-admin/network/' . $path;
    }

    /** Sets the "rest" part of the option of RRZE Settings. */
    function setRest(array $rest): void {
        $GLOBALS['site_options'][Config::RRZE_SETTINGS_OPTION] = ['general' => ['x' => 1], 'rest' => $rest];
    }

    function tabHtml(): string {
        $settings = new Settings();

        return (new NetworkSettingsTab($settings, new ConnectionPolicy($settings), new Logger()))->renderFields();
    }

    $marker = 'rrze-msm-network-rest-restriction';

    // Without RRZE Settings nothing is shown, even with its option present.
    setRest(['disabled' => 1, 'restwhite' => []]);
    check(!RrzeSettingsRest::isActive() && !RrzeSettingsRest::blocksNamespace() && RestRestrictionNotice::render() === '', 'RRZE Settings not active: no notice');

    // RRZE Settings active (stand-in for its REST class).
    class_alias(\stdClass::class, Config::RRZE_SETTINGS_REST_CLASS);
    check(RrzeSettingsRest::isActive(), 'RRZE Settings detected by its REST class');

    unset($GLOBALS['site_options'][Config::RRZE_SETTINGS_OPTION]);
    check(!RrzeSettingsRest::blocksNamespace(), 'no option (defaults of RRZE Settings): not restricted');
    setRest(['disabled' => '0', 'restwhite' => []]);
    check(!RrzeSettingsRest::blocksNamespace(), 'restriction off: no notice');

    setRest(['disabled' => 1, 'restwhite' => ['oembed']]);
    check(RrzeSettingsRest::blocksNamespace(), 'restriction on, default entry only: blocked');
    $notice = RestRestrictionNotice::render();
    check(str_contains($notice, $marker) && str_contains($notice, 'notice-warning'), 'notice shown as warning');
    check(str_contains($notice, '<code>/rrze-msm-network/v1</code>'), 'notice names the entry to add');
    check(str_contains($notice, 'href="https://a.example.org/wp-admin/network/admin.php?page=rrze-settings-rest-api#rrze-settings-rest-api-exceptions"'), 'notice links to the setting of RRZE Settings');

    $covering = ['/rrze-msm-network/v1', 'rrze-msm-network/v1/', ' /rrze-msm-network ', '/rrze-msm-network/'];
    $entry = '';

    foreach ($covering as $entry) {
        setRest(['disabled' => 1, 'restwhite' => ['oembed', $entry]]);
        check(!RrzeSettingsRest::blocksNamespace() && RestRestrictionNotice::render() === '', 'covered by entry "' . $entry . '"');
    }

    $notCovering = ['/rrze-msm-network/v1/pair', '/rrze-msm', '/RRZE-MSM-NETWORK/v1', '/', '/rrze-msm-network/v12', 42];

    foreach ($notCovering as $entry) {
        setRest(['disabled' => 1, 'restwhite' => [$entry]]);
        check(RrzeSettingsRest::blocksNamespace(), 'not covered by entry ' . var_export($entry, true));
    }

    setRest(['disabled' => 1, 'restwhite' => '']);
    check(RrzeSettingsRest::blocksNamespace(), 'empty list stored as string: blocked');
    $GLOBALS['site_options'][Config::RRZE_SETTINGS_OPTION] = 'broken';
    check(!RrzeSettingsRest::blocksNamespace(), 'unreadable option: no notice');

    // Settings tab: only while connections are possible.
    setRest(['disabled' => 1, 'restwhite' => []]);
    $before = $GLOBALS['site_options'][Config::RRZE_SETTINGS_OPTION];
    check(!str_contains(tabHtml(), $marker), 'tab: network function off, no notice');
    update_site_option(Settings::OPTION_NAME, ['enabled' => true, 'allowed_ranges' => []]);
    check(!str_contains(tabHtml(), $marker), 'tab: switched on without ranges, no notice');
    update_site_option(Settings::OPTION_NAME, ['enabled' => true, 'allowed_ranges' => [['range' => '192.0.2.0/24', 'note' => '']]]);
    check(str_contains(tabHtml(), $marker), 'tab: connections possible, notice shown');
    check($GLOBALS['site_options'][Config::RRZE_SETTINGS_OPTION] === $before, 'option of RRZE Settings unchanged');

    finish('rest-restriction');
}
