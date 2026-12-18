<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Admin\PartnersLink;
use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Pairing\PartnerStore;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget "Network function": whether it is on, and the known
 * partner multisites with name and last known IP address. Reads stored
 * state only.
 */
final class StatusWidget implements WidgetInterface {
    private ConnectionPolicy $policy;
    private PartnerStore $partners;
    private PartnersLink $link;

    public function __construct(ConnectionPolicy $policy, PartnerStore $partners, PartnersLink $link) {
        $this->link = $link;
        $this->policy = $policy;
        $this->partners = $partners;
    }

    public function getId(): string {
        return Config::WIDGET_STATUS;
    }

    public function getTitle(): string {
        return __('Network function', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return __('Shows whether this multisite can connect to other multisites, and the partner multisites known here with their last known IP address.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half', 'third'];
    }

    public function getDefaultWidth(): string {
        return 'half';
    }

    public function render(): string {
        $html = $this->renderState();

        if (!PartnerList::canSeeDetails()) {
            return $html;
        }

        return $html . $this->renderPartners();
    }

    private function renderState(): string {
        switch ($this->policy->getStatus()) {
            case ConnectionPolicy::STATUS_READY:
                return PartnerList::notice(sprintf(
                    /* translators: %s: number of allowed address ranges. */
                    _n('Network function: on (%s allowed address range).', 'Network function: on (%s allowed address ranges).', $this->policy->getRangeCount(), 'rrze-msm-network'),
                    number_format_i18n($this->policy->getRangeCount())
                ), 'success');
            case ConnectionPolicy::STATUS_NO_RANGES:
                return PartnerList::notice(__('Network function: on, but no address range is allowed. No connections are possible.', 'rrze-msm-network'), 'warning');
            default:
                return PartnerList::notice(__('Network function: off.', 'rrze-msm-network'), 'info');
        }
    }

    private function renderPartners(): string {
        $records = PartnerList::sorted($this->partners->all());
        $record = [];
        $address = '';
        $html = '';

        if ($records === []) {
            return '<p>' . esc_html__('No partner multisites are known yet.', 'rrze-msm-network') . '</p>'
                . PartnerList::partnersLink($this->link, __('Request a partner', 'rrze-msm-network'));
        }

        // Classes documented by the MSM for widget content (interface 1.2.0).
        $html .= '<table class="widefat striped rrze-msm-table rrze-msm-network-partner-table"><thead><tr>';
        $html .= '<th scope="col">' . esc_html__('Partner multisite', 'rrze-msm-network') . '</th>';
        $html .= '<th scope="col">' . esc_html__('IP address', 'rrze-msm-network') . '</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($records as $record) {
            $address = PartnerList::address($record);
            $html .= '<tr><td><a href="' . esc_url((string)$record['url']) . '">' . esc_html(PartnerList::name($record)) . '</a>'
                . ($record['blocked'] ? ' <span class="rrze-msm-network-blocked">' . esc_html__('(blocked here)', 'rrze-msm-network') . '</span>' : '')
                . '</td>';
            $html .= '<td>' . ($address !== '' ? '<code>' . esc_html($address) . '</code>' : esc_html__('unknown', 'rrze-msm-network')) . '</td></tr>';
        }

        return $html . '</tbody></table>' . PartnerList::partnersLink($this->link);
    }
}
