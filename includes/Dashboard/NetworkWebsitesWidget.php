<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\Api;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget "Network websites" (wish of the user, 22.12.2026): one
 * stacked bar (design system StackedBarChart, drawn by the MSM through
 * Api::renderStackedBars(), since 0.1.9-4; before a SegmentedBar without
 * the values of the parts) per multisite with figures, named after the
 * network, split into the website states. Only the WordPress states
 * (active and public, active without search engines, archived, blocked,
 * marked for deletion): each website has exactly one of them, so the
 * segments add up to the websites of the multisite. The operational states
 * are a second, independent split and would count websites twice.
 * Bars longest first; colours of the MSM (Api::getSiteStatusColors()).
 * The name links to the MSM dashboard on the main site of that network
 * (wish of the user, 22.12.2026; NetworkBarRows).
 */
final class NetworkWebsitesWidget implements WidgetInterface {
    /** WordPress states in the order of the MSM widget "Status der Websites". */
    private const STATES = ['active_public', 'active_private', 'archived', 'blocked', 'deleted'];

    private NetworkTotals $totals;
    private Api $api;
    private string $ownName;
    private string $ownUrl;

    public function __construct(NetworkTotals $totals, Api $api, string $ownName, string $ownUrl) {
        $this->totals = $totals;
        $this->api = $api;
        $this->ownName = $ownName;
        $this->ownUrl = $ownUrl;
    }

    public function getId(): string {
        return Config::WIDGET_NETWORK_WEBSITES;
    }

    public function getTitle(): string {
        return __('Network websites', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return __('Websites of this multisite and of every partner multisite, split by their status. Partner values are those of the last inventory retrieval.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half', 'third'];
    }

    public function getDefaultWidth(): string {
        return 'half';
    }

    public function render(): string {
        $rows = [];
        $labels = [];
        $colors = [];
        $used = [];
        $series = [];
        $key = '';

        if (!PartnerList::canSeeDetails()) {
            return '<p>' . esc_html__('Only super admins can see the partners of this multisite.', 'rrze-msm-network') . '</p>';
        }

        $labels = array_intersect_key(NetworkSiteStatusWidget::labels(), array_flip(self::STATES));
        $colors = $this->api->getSiteStatusColors();
        $rows = $this->rows($used);

        if ($rows === []) {
            return PartnerList::notice(__('There are no figures yet. They appear after the first dashboard run of the Multisite Manager.', 'rrze-msm-network'), 'info')
                . StatTiles::missingFootnote($this->totals->totals());
        }

        // Only states with websites somewhere: legend, segments and table columns.
        foreach (self::STATES as $key) {
            if (isset($used[$key])) {
                $series[] = ['key' => $key, 'label' => $labels[$key], 'color' => (string)($colors[$key] ?? ''), 'color_dark' => (string)($colors[$key] ?? '')];
            }
        }

        return $this->api->renderStackedBars($rows, $series, $this->getTitle())
            . StatTiles::missingFootnote($this->totals->totals());
    }

    /**
     * One row per multisite with websites; $used collects the states with
     * websites.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array &$used): array {
        $rows = [];
        $multisite = [];
        $values = [];
        $total = 0;
        $key = '';
        $count = 0;

        foreach ($this->totals->multisites() as $multisite) {
            $values = [];
            $total = 0;

            foreach (self::STATES as $key) {
                $count = max(0, (int)($multisite['figures']['site_status'][$key] ?? 0));
                $values[$key] = ['value' => $count, 'label' => number_format_i18n($count)];
                $total += $count;

                if ($count > 0) {
                    $used[$key] = true;
                }
            }

            if ($total > 0) {
                $rows[] = [
                    'label' => $multisite['own'] ? $this->ownName : $multisite['name'],
                    'url' => NetworkBarRows::dashboardUrl($multisite['own'] ? $this->ownUrl : $multisite['url']),
                    'total' => $total,
                    'total_label' => number_format_i18n($total),
                    'values' => $values,
                ];
            }
        }

        return NetworkBarRows::sort($rows);
    }
}
