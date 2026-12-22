<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;

defined('ABSPATH') || exit;

/**
 * Part of the section "Partners": incoming pairing requests that were
 * refused here after a valid signature (Pairing\FailedKnockStore), with
 * sender address, time and reason, and a button to remove an entry.
 * Nothing is shown without entries.
 */
final class FailedKnocksSection {
    /**
     * @param array<string, array> $entries FailedKnockStore::all()
     * @param Parties|null $parties this multisite; the sender is added per entry
     */
    public static function render(array $entries, ?Parties $parties = null): string {
        $parties = $parties ?? new Parties('');
        $id = '';
        $entry = [];
        $html = '';

        if ($entries === []) {
            return '';
        }

        $html .= '<h2>' . esc_html__('Refused requests of other multisites', 'rrze-msm-network') . '</h2>';
        $html .= '<p class="description">' . esc_html(sprintf(
            /* translators: %s: number of days. */
            __('These multisites sent a request with a valid signature, but it was refused here. The address is claimed by the sender and not confirmed. An entry is removed after %s days or when a request of this address is accepted.', 'rrze-msm-network'),
            number_format_i18n((int)(Config::FAILED_KNOCK_TTL / 86400))
        )) . '</p>';
        $html .= '<table class="widefat striped rrze-msm-network-failed-table">';
        $html .= '<caption class="screen-reader-text">' . esc_html__('Refused requests of other multisites', 'rrze-msm-network') . '</caption>';
        $html .= '<thead><tr>';
        $html .= '<th scope="col">' . esc_html__('Multisite', 'rrze-msm-network') . '</th>';
        $html .= '<th scope="col">' . esc_html__('Sender IP address', 'rrze-msm-network') . '</th>';
        $html .= '<th scope="col">' . esc_html__('Time', 'rrze-msm-network') . '</th>';
        $html .= '<th scope="col">' . esc_html__('Reason', 'rrze-msm-network') . '</th>';
        $html .= '<th scope="col">' . esc_html__('Actions', 'rrze-msm-network') . '</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($entries as $id => $entry) {
            $html .= '<tr><th scope="row">' . ($entry['name'] !== '' ? '<strong>' . esc_html($entry['name']) . '</strong><br>' : '') . '<code>' . esc_html($entry['url']) . '</code></th>';
            $html .= '<td><code>' . esc_html($entry['address']) . '</code></td>';
            $html .= '<td>' . esc_html((string)wp_date(get_option('date_format') . ' ' . get_option('time_format'), $entry['at'])) . '</td>';
            $html .= '<td>' . esc_html(PartnerMessages::failedKnock($entry['reason'], $entry['detail'], $parties->withPartner($entry['url'], $entry['address'])));
            $html .= AllowAddressAction::form($entry['detail'], (string)$id, $entry['url']) . '</td>';
            $html .= '<td><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            $html .= PartnerActionHandler::formFields(PartnerActionHandler::OP_DISMISS_KNOCK, (string)$id);
            $html .= '<button type="submit" class="button">' . esc_html__('Remove entry', 'rrze-msm-network');
            $html .= '<span class="screen-reader-text">: ' . esc_html($entry['url']) . '</span></button></form></td></tr>';
        }

        return $html . '</tbody></table>';
    }
}
