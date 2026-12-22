<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\Api;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget "Network-wide status distribution" (wish of the user,
 * 22.12.2026): the ring chart of the MSM widget "Status distribution" with
 * the WordPress states of the websites of this multisite and all partners
 * with figures added up (NetworkTotals). Drawn by the MSM
 * (Api::renderPieChart(), interface 1.8.0) in the colours of the states.
 */
final class NetworkStatusDistributionWidget implements WidgetInterface {
    /** States of the MSM chart, in its order. */
    private const STATES = ['active_public', 'active_private', 'archived', 'blocked', 'deleted'];

    private NetworkTotals $totals;
    private Api $api;

    public function __construct(NetworkTotals $totals, Api $api) {
        $this->totals = $totals;
        $this->api = $api;
    }

    public function getId(): string {
        return Config::WIDGET_NETWORK_STATUS_DISTRIBUTION;
    }

    public function getTitle(): string {
        return __('Network-wide status distribution', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return __('Distribution of the website states of this multisite and all partner multisites together. Partner values are those of the last inventory retrieval.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half', 'third'];
    }

    public function getDefaultWidth(): string {
        return 'third';
    }

    public function render(): string {
        $totals = [];
        $labels = NetworkSiteStatusWidget::labels();
        $items = [];
        $key = '';

        if (!PartnerList::canSeeDetails()) {
            return '<p>' . esc_html__('Only super admins can see the partners of this multisite.', 'rrze-msm-network') . '</p>';
        }

        $totals = $this->totals->totals();

        if ($totals['figures'] === null) {
            return PartnerList::notice(__('There are no figures yet. They appear after the first dashboard run of the Multisite Manager.', 'rrze-msm-network'), 'info') . StatTiles::missingFootnote($totals);
        }

        foreach (self::STATES as $key) {
            $items[] = ['label' => $labels[$key], 'value' => (int)($totals['figures']['site_status'][$key] ?? 0), 'status_key' => $key];
        }

        return $this->api->renderPieChart($items, __('There are no websites.', 'rrze-msm-network'), true) . StatTiles::footnote($totals);
    }
}
