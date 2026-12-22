<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget "Network overview" (wish of the user, 22.12.2026): the
 * table of the partner widgets (InventoryWidget) with one column per
 * multisite, this one first, then the partners by name (NetworkInventory).
 * Themes, plugins and must-use plugins as numbers, without lists; websites
 * and storage only as totals, without active websites and parts (wish of
 * the user, 22.12.2026). At least half wide because of the many columns.
 */
final class NetworkOverviewWidget implements WidgetInterface {
    private NetworkInventory $inventory;

    public function __construct(NetworkInventory $inventory) {
        $this->inventory = $inventory;
    }

    public function getId(): string {
        return Config::WIDGET_NETWORK_OVERVIEW;
    }

    public function getTitle(): string {
        return __('Network overview', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return __('Inventory of this multisite and all partner multisites side by side. Partner values are those of the last inventory retrieval; they are as current as the last dashboard run of their Multisite Manager.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half'];
    }

    public function getDefaultWidth(): string {
        return 'half';
    }

    public function render(): string {
        $columns = [];
        $html = '';
        $label = '';
        $cells = [];

        if (!PartnerList::canSeeDetails()) {
            return '<p>' . esc_html__('Only super admins can see the partners of this multisite.', 'rrze-msm-network') . '</p>';
        }

        $columns = $this->inventory->columns();

        if ($columns === []) {
            return PartnerList::notice(__('There is no inventory yet.', 'rrze-msm-network'), 'info');
        }

        $html = '<div class="rrze-msm-network-scroll"><table class="widefat striped rrze-msm-table rrze-msm-network-overview-table"><thead><tr><td></td>';

        foreach ($columns as $column) {
            $html .= '<th scope="col">' . esc_html($column['name']) . '</th>';
        }

        $html .= '</tr></thead><tbody>';

        foreach ($this->rows($columns) as $label => $cells) {
            $html .= '<tr><th scope="row">' . esc_html($label) . '</th><td>' . implode('</td><td>', $cells) . '</td></tr>';
        }

        return $html . '</tbody></table></div>' . $this->footnote($columns);
    }

    /** @return array<string, list<string>> label => escaped markup per column */
    private function rows(array $columns): array {
        $rows = [];
        $column = [];
        $data = [];
        $label = '';
        $value = '';

        foreach ($columns as $column) {
            $data = $column['data'];
            $rows[__('Name', 'rrze-msm-network')][] = esc_html((string)$data['name']);
            $rows[__('Address', 'rrze-msm-network')][] = InventoryValues::address($data);
            $rows[__('Admin email', 'rrze-msm-network')][] = InventoryValues::email($data);
            $rows[__('Websites', 'rrze-msm-network')][] = InventoryValues::number($data['websites_total']);

            foreach (self::software($data) as $label => $value) {
                $rows[$label][] = $value;
            }

            $rows[__('Storage used', 'rrze-msm-network')][] = InventoryValues::storage($data);
            $rows[__('Measured', 'rrze-msm-network')][] = $data['recorded_at'] !== null ? esc_html(InventoryValues::date((int)$data['recorded_at'])) : esc_html__('not measured', 'rrze-msm-network');
        }

        return $rows;
    }

    /** Versions and numbers; from partners before 0.1.7-1 only the numbers. */
    private static function software(array $data): array {
        if (is_array($data['software'] ?? null)) {
            return SoftwareDetails::summary($data['software']);
        }

        return [
            __('WordPress', 'rrze-msm-network') => esc_html__('not stated', 'rrze-msm-network'),
            __('PHP', 'rrze-msm-network') => esc_html__('not stated', 'rrze-msm-network'),
            __('Database', 'rrze-msm-network') => esc_html__('not stated', 'rrze-msm-network'),
            __('Themes', 'rrze-msm-network') => InventoryValues::number($data['themes']),
            __('Plugins', 'rrze-msm-network') => InventoryValues::number($data['plugins']),
            __('Must-use plugins', 'rrze-msm-network') => esc_html__('not stated', 'rrze-msm-network'),
        ];
    }

    /** Partners whose last retrieval failed: their last data is shown. */
    private function footnote(array $columns): string {
        $failed = [];
        $column = [];

        foreach ($columns as $column) {
            if ($column['entry'] !== null && (string)$column['entry']['error'] !== '') {
                $failed[] = $column['name'];
            }
        }

        if ($failed === []) {
            return '';
        }

        return '<p class="rrze-msm-widget-footnote">' . esc_html(sprintf(
            /* translators: %s: list of names of partner multisites. */
            __('The last retrieval failed for %s; shown is the last inventory received.', 'rrze-msm-network'),
            implode(', ', $failed)
        )) . '</p>';
    }
}
