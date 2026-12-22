<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Network\RrzeSettingsRest;

defined('ABSPATH') || exit;

/**
 * Notice in the tab "Network" while RRZE Settings refuses the requests of
 * partners: what to enter there and a link to the setting. RRZE Settings
 * offers no API to add the entry, so it is not changed automatically.
 */
final class RestRestrictionNotice {
    /** Empty if RRZE Settings is missing or already allows the namespace. */
    public static function render(): string {
        $html = '';

        if (!RrzeSettingsRest::blocksNamespace()) {
            return '';
        }

        $html .= '<div class="notice notice-warning inline rrze-msm-network-rest-restriction">';
        $html .= '<p><strong>' . esc_html__('RRZE Settings blocks the requests of partners.', 'rrze-msm-network') . '</strong> ';
        $html .= esc_html__('Its general REST restriction refuses requests without login with HTTP 403. Partners send signed requests without login, so pairing and data exchange fail until the namespace of the network function is allowed there.', 'rrze-msm-network') . '</p>';
        $html .= '<p>' . esc_html__('In RRZE Settings › REST API › IP and Route Exceptions, add this line to “Allowed Namespaces and Routes” and save:', 'rrze-msm-network') . '</p>';
        $html .= '<p><code>' . esc_html(RrzeSettingsRest::namespacePath()) . '</code></p>';
        $html .= '<p>' . esc_html__('The entry lets the requests pass the restriction only; each request is still checked by its signature and the allowed address ranges. No approval under “Public Plugin Endpoints” is needed. If the addresses of all partners are allowed there as IP exceptions instead, you can ignore this notice.', 'rrze-msm-network') . '</p>';
        $html .= '<p><a href="' . esc_url(RrzeSettingsRest::settingsUrl()) . '">' . esc_html__('Open the REST API settings of RRZE Settings', 'rrze-msm-network') . '</a></p>';
        $html .= '</div>';

        return $html;
    }
}
