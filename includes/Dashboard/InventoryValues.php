<?php

namespace RRZE\MsmNetwork\Dashboard;

defined('ABSPATH') || exit;

/**
 * Values of a stored inventory (InventoryAnswer format) as escaped text, for
 * the widget of one partner (InventoryWidget) and the widget "Network
 * overview" (NetworkOverviewWidget): websites, storage, numbers, dates.
 */
final class InventoryValues {
    /**
     * Storage used: sum of uploads and database only, without the parts
     * ("not measured" if both are unknown). Websites are shown as total via
     * number() (wish of the user, 22.12.2026: no brackets).
     */
    public static function storage(array $data): string {
        if ($data['uploads_bytes'] === null && $data['database_bytes'] === null) {
            return esc_html__('not measured', 'rrze-msm-network');
        }

        return esc_html(size_format((int)$data['uploads_bytes'] + (int)$data['database_bytes']));
    }

    /** Link to the address of the network. */
    public static function address(array $data): string {
        return '<a href="' . esc_url((string)$data['url']) . '">' . esc_html((string)$data['url']) . '</a>';
    }

    /** Mail link to the admin email, "not stated" without one. */
    public static function email(array $data): string {
        return $data['admin_email'] !== ''
            ? '<a href="' . esc_url('mailto:' . $data['admin_email']) . '">' . esc_html($data['admin_email']) . '</a>'
            : esc_html__('not stated', 'rrze-msm-network');
    }

    public static function number(?int $value): string {
        return $value === null ? esc_html__('not measured', 'rrze-msm-network') : esc_html(number_format_i18n($value));
    }

    public static function date(int $time): string {
        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time);
    }
}
