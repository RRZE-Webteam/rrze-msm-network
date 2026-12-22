<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Admin\PartnersLink;


defined('ABSPATH') || exit;

/** Shared helpers of the dashboard widgets of the network function. */
final class PartnerList {
    /**
     * Partner records and IP addresses are shown to super admins only, like
     * the tab "Network"; other users of the MSM dashboard see the state of
     * the network function only.
     */
    public static function canSeeDetails(): bool {
        return is_super_admin() && current_user_can('manage_network_options');
    }

    /** Name of a partner; its host if it sent none. */
    public static function name(array $record): string {
        $name = (string)$record['name'];

        return $name !== '' ? $name : (string)wp_parse_url((string)$record['url'], PHP_URL_HOST);
    }

    /** Last known IP address: last exchange, else the address of its request. */
    public static function address(array $record): string {
        return (string)$record['address'] !== '' ? (string)$record['address'] : (string)$record['inbound_address'];
    }

    /** Partners sorted by name (records of PartnerStore::all()). */
    public static function sorted(array $records): array {
        usort($records, [self::class, 'compareByName']);

        return $records;
    }

    public static function compareByName(array $first, array $second): int {
        return strnatcasecmp(self::name($first), self::name($second));
    }

    /**
     * Notice with the markup the MSM documents for widget content (extension
     * interface 1.2.0); $status: info, success, warning or error. With $link
     * and $label: a link to the section "Partners" after the message.
     */
    public static function notice(string $message, string $status, ?PartnersLink $link = null, string $label = ''): string {
        $prefixes = [
            'warning' => __('Warning:', 'rrze-msm-network'),
            'error' => __('Error:', 'rrze-msm-network'),
        ];

        return '<div class="rrze-msm-notice is-' . esc_attr($status) . '"><div class="rrze-msm-notice-content"><p>'
            . (isset($prefixes[$status]) ? '<span class="screen-reader-text">' . esc_html($prefixes[$status]) . ' </span>' : '')
            . esc_html($message)
            . ($link !== null && $label !== '' ? ' <a href="' . esc_url($link->url()) . '">' . esc_html($label) . '</a>' : '')
            . '</p></div></div>';
    }

    /** Link to the section "Partners"; $label "" for "Manage partners". */
    public static function partnersLink(PartnersLink $link, string $label = ''): string {
        return '<p class="rrze-msm-widget-footnote"><a href="' . esc_url($link->url()) . '">'
            . esc_html($label !== '' ? $label : __('Manage partners', 'rrze-msm-network')) . '</a></p>';
    }
}
