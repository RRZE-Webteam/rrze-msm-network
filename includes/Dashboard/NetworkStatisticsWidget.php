<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget "Network statistics": the tiles of the MSM widget "Key
 * figures" (websites, users, plugins, themes, storage) as the sum over this
 * multisite and all partners with figures (NetworkTotals; wish of the user,
 * 22.12.2026). Plugins and themes count once in the network, however many
 * multisites have them (wish of the user, 22.12.2026; NetworkTotals).
 */
final class NetworkStatisticsWidget implements WidgetInterface {
    private NetworkTotals $totals;

    public function __construct(NetworkTotals $totals) {
        $this->totals = $totals;
    }

    public function getId(): string {
        return Config::WIDGET_NETWORK_STATISTICS;
    }

    public function getTitle(): string {
        return __('Network statistics', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return __('Key figures of this multisite and all partner multisites added up: websites, accounts and storage. Plugins and themes count once in the network, however many multisites have them. Accounts are added up per multisite: a person with accounts on several multisites may be counted more than once. Partner values are those of the last inventory retrieval.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half', 'third'];
    }

    public function getDefaultWidth(): string {
        return 'half';
    }

    public function render(): string {
        $totals = [];
        $sum = [];

        if (!PartnerList::canSeeDetails()) {
            return '<p>' . esc_html__('Only super admins can see the partners of this multisite.', 'rrze-msm-network') . '</p>';
        }

        $totals = $this->totals->totals();

        if ($totals['figures'] === null) {
            return PartnerList::notice(__('There are no figures yet. They appear after the first dashboard run of the Multisite Manager.', 'rrze-msm-network'), 'info');
        }

        $sum = $totals['figures'];

        return StatTiles::render([
            /* translators: %s: number of active websites. */
            self::tile(__('Sites', 'rrze-msm-network'), $sum['sites_total'], __('of which %s active', 'rrze-msm-network'), $sum['sites_active']),
            // Accounts, not persons: the same person on several multisites
            // counts once per account (wish of the user, 22.12.2026; comparing
            // the account lists of all partners would be too costly).
            /* translators: %s: number of super admins. */
            self::tile(__('Accounts', 'rrze-msm-network'), $sum['users_total'], __('of which %s super admins', 'rrze-msm-network'), $sum['super_admins']),
            /* translators: %s: number of network-active plugins. */
            self::tile(__('Plugins', 'rrze-msm-network'), $sum['plugins_total'], __('of which %s are network-active', 'rrze-msm-network'), $sum['plugins_network_active']),
            /* translators: %s: number of network-enabled themes. */
            self::tile(__('Themes', 'rrze-msm-network'), $sum['themes_total'], __('of which %s are network-enabled', 'rrze-msm-network'), $sum['themes_network_enabled']),
            [
                'label' => __('Storage usage', 'rrze-msm-network'),
                'value' => $sum['storage_used_bytes'] === null ? __('not measured', 'rrze-msm-network') : (string)size_format($sum['storage_used_bytes']),
                /* translators: %s: sum of the storage volumes. */
                'detail' => $totals['limit_bytes'] !== null ? sprintf(__('of %s', 'rrze-msm-network'), size_format($totals['limit_bytes'])) : '',
            ],
        ]) . StatTiles::footnote($totals);
    }

    /** $detail: text with %s for the second number; no detail if it is unknown. */
    private static function tile(string $label, ?int $value, string $detail, ?int $part): array {
        return [
            'label' => $label,
            'value' => StatTiles::number($value),
            'detail' => $part === null ? '' : sprintf($detail, number_format_i18n($part)),
        ];
    }
}
