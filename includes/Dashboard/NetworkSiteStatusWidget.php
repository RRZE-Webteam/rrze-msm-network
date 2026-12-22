<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget "Network website status": the tiles of the MSM widget
 * "Status der Websites" (website states and operational states) as the sum
 * over this multisite and all partners with figures (NetworkTotals; wish of
 * the user, 22.12.2026). Like in the MSM, states without websites are not
 * shown; colour keys from Api::getStatusKeyClasses() of the MSM.
 */
final class NetworkSiteStatusWidget implements WidgetInterface {
    private NetworkTotals $totals;
    /** @var array<string, string> state key => class (Api::getStatusKeyClasses()) */
    private array $keyClasses;

    public function __construct(NetworkTotals $totals, array $keyClasses) {
        $this->totals = $totals;
        $this->keyClasses = $keyClasses;
    }

    public function getId(): string {
        return Config::WIDGET_NETWORK_SITE_STATUS;
    }

    public function getTitle(): string {
        return __('Network website status', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return __('States of the websites of this multisite and all partner multisites added up. Partner values are those of the last inventory retrieval.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half', 'third'];
    }

    public function getDefaultWidth(): string {
        return 'half';
    }

    public function render(): string {
        $totals = [];
        $states = [];
        $tiles = [];
        $key = '';
        $label = '';

        if (!PartnerList::canSeeDetails()) {
            return '<p>' . esc_html__('Only super admins can see the partners of this multisite.', 'rrze-msm-network') . '</p>';
        }

        $totals = $this->totals->totals();

        if ($totals['figures'] === null) {
            return PartnerList::notice(__('There are no figures yet. They appear after the first dashboard run of the Multisite Manager.', 'rrze-msm-network'), 'info');
        }

        $states = array_merge($totals['figures']['site_status'], $totals['figures']['operational_status']);

        // Order of the MSM widget.
        foreach (self::labels() as $key => $label) {
            if (($states[$key] ?? 0) > 0) {
                $tiles[] = [
                    'label' => $label,
                    'value' => number_format_i18n($states[$key]),
                    'key_class' => (string)($this->keyClasses[$key] ?? ''),
                ];
            }
        }

        if ($tiles === []) {
            return PartnerList::notice(__('There are no websites.', 'rrze-msm-network'), 'info') . StatTiles::footnote($totals);
        }

        return StatTiles::render($tiles) . StatTiles::footnote($totals);
    }

    /** Labels in the order of the MSM widget "Status der Websites" (also used by NetworkWebsitesWidget). */
    public static function labels(): array {
        return [
            'provisioning' => __('Provisioning in progress', 'rrze-msm-network'),
            'active_private' => __('Active, excluded from search engines', 'rrze-msm-network'),
            'active_public' => __('Active and public', 'rrze-msm-network'),
            'archived' => __('Archived', 'rrze-msm-network'),
            'deleted' => __('Marked for deletion', 'rrze-msm-network'),
            'out_of_service' => __('Out of service', 'rrze-msm-network'),
            'blocked' => __('Blocked', 'rrze-msm-network'),
            'automatic' => __('Not set / automatic', 'rrze-msm-network'),
            'technically_reachable' => __('Technically reachable', 'rrze-msm-network'),
            'dns_missing' => __('DNS missing', 'rrze-msm-network'),
            'technically_unreachable' => __('Technically unreachable', 'rrze-msm-network'),
        ];
    }
}
