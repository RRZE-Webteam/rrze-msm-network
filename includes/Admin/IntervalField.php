<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;

defined('ABSPATH') || exit;

/**
 * Field "Inventory retrieval" of the tab "Network": how often the
 * inventories of the partners are retrieved (Config::INVENTORY_INTERVALS).
 */
final class IntervalField {
    /** Translated names of the intervals, in the order of Config. */
    public static function labels(): array {
        return [
            'twice_daily' => __('Twice a day', 'rrze-msm-network'),
            'daily' => __('Once a day', 'rrze-msm-network'),
            'weekly' => __('Once a week', 'rrze-msm-network'),
        ];
    }

    /** Table row with the select field; $current: key of Config::INVENTORY_INTERVALS. */
    public static function render(string $current): string {
        $slug = Config::SETTINGS_TAB_SLUG;
        $key = '';
        $label = '';
        $html = '<tr><th scope="row"><label for="' . esc_attr($slug . '-inventory-interval') . '">' . esc_html__('Inventory retrieval', 'rrze-msm-network') . '</label></th><td>';

        $html .= '<select id="' . esc_attr($slug . '-inventory-interval') . '" name="' . esc_attr($slug . '[inventory_interval]') . '" aria-describedby="' . esc_attr($slug . '-inventory-interval-description') . '">';

        foreach (self::labels() as $key => $label) {
            $html .= '<option value="' . esc_attr($key) . '"' . selected($current, $key, false) . '>' . esc_html($label) . '</option>';
        }

        $html .= '</select>';
        $html .= '<p class="description" id="' . esc_attr($slug . '-inventory-interval-description') . '">' . esc_html__('How often this multisite retrieves the inventory of the partners that allow it, in the background. A partner can always be retrieved at once with "Retrieve inventory".', 'rrze-msm-network') . '</p>';

        return $html . '</td></tr>';
    }
}
