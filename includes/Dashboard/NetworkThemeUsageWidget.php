<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\Api;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget "Network-wide theme usage" (wish of the user,
 * 22.12.2026): the ring chart of the MSM widget "Theme usage" with the
 * websites per theme of this multisite and all partners added up, by
 * stylesheet. The numbers come from the software lists (NetworkInventory;
 * "sites" of each theme, from the usage index of the MSM of that
 * multisite). Multisites without a software list or without usage numbers
 * (index not built yet) are named, not counted. Drawn by the MSM
 * (Api::renderPieChart(), interface 1.8.0) in category colours.
 */
final class NetworkThemeUsageWidget implements WidgetInterface {
    private NetworkInventory $inventory;
    private Api $api;

    public function __construct(NetworkInventory $inventory, Api $api) {
        $this->inventory = $inventory;
        $this->api = $api;
    }

    public function getId(): string {
        return Config::WIDGET_NETWORK_THEME_USAGE;
    }

    public function getTitle(): string {
        return __('Network-wide theme usage', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return __('Websites per theme on this multisite and all partner multisites together. Partner values are those of the last inventory retrieval.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half', 'third'];
    }

    public function getDefaultWidth(): string {
        return 'third';
    }

    public function render(): string {
        $themes = [];
        $missing = [];
        $column = [];
        $items = [];
        $theme = [];

        if (!PartnerList::canSeeDetails()) {
            return '<p>' . esc_html__('Only super admins can see the partners of this multisite.', 'rrze-msm-network') . '</p>';
        }

        foreach ($this->inventory->columns() as $column) {
            if (!self::hasUsage($column['data'])) {
                $missing[] = $column['name'];
                continue;
            }

            foreach ($column['data']['software']['themes'] as $theme) {
                self::add($themes, $theme);
            }
        }

        foreach ($themes as $theme) {
            $items[] = ['label' => $theme['name'], 'value' => $theme['sites'], 'accent' => 'category'];
        }

        usort($items, [self::class, 'compare']);

        return $this->api->renderPieChart($items, __('No theme usage data available.', 'rrze-msm-network'), true) . self::footnote($missing);
    }

    /** Software list with usage numbers for every theme. */
    private static function hasUsage(array $data): bool {
        $theme = [];

        if (!is_array($data['software'] ?? null) || $data['software']['themes'] === []) {
            return false;
        }

        foreach ($data['software']['themes'] as $theme) {
            if (!is_int($theme['sites'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** Adds the websites of a theme; name of the first multisite that has one. */
    private static function add(array &$themes, array $theme): void {
        $id = (string)$theme['stylesheet'];

        if (!isset($themes[$id])) {
            $themes[$id] = ['name' => '', 'sites' => 0];
        }

        if ($themes[$id]['name'] === '') {
            $themes[$id]['name'] = (string)$theme['name'] !== '' ? (string)$theme['name'] : $id;
        }

        $themes[$id]['sites'] += (int)$theme['sites'];
    }

    /** Most websites first, then by name (as the MSM widget). */
    public static function compare(array $first, array $second): int {
        if ($first['value'] === $second['value']) {
            return strnatcasecmp($first['label'], $second['label']);
        }

        return $second['value'] <=> $first['value'];
    }

    private static function footnote(array $missing): string {
        if ($missing === []) {
            return '';
        }

        return '<p class="rrze-msm-widget-footnote">' . esc_html(sprintf(
            /* translators: %s: list of names of multisites. */
            __('No theme usage yet from: %s.', 'rrze-msm-network'),
            implode(', ', $missing)
        )) . '</p>';
    }
}
