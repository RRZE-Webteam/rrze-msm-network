<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Admin\PartnersLink;
use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Pairing\PartnerStore;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget "Network multisites" (until 0.1.11 "Network function";
 * renamed at the wish of the user, 22.12.2026): whether it is on, a notice with a
 * link while requests of other multisites wait for a decision here, and the
 * known partner multisites with name, last known IP address and the state
 * of the pairing. Reads stored state only.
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
        return __('Network multisites', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return __('Shows whether this multisite can connect to other multisites, open requests waiting for a decision here, and the partner multisites known here with their last known IP address and the state of the pairing.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half', 'third'];
    }

    public function getDefaultWidth(): string {
        return 'half';
    }

    public function render(): string {
        if (!PartnerList::canSeeDetails()) {
            return $this->renderState();
        }

        // The success notice only while no partner is paired; the table then
        // shows that the function works (wish of the user, 22.12.2026).
        // Warnings (off, no address range) stay.
        if ($this->policy->getStatus() === ConnectionPolicy::STATUS_READY && $this->hasPairedPartner()) {
            return $this->renderPending() . $this->renderPartners();
        }

        return $this->renderState() . $this->renderPending() . $this->renderPartners();
    }

    /** At least one partner paired in both directions and not blocked. */
    private function hasPairedPartner(): bool {
        $record = [];

        foreach ($this->partners->all() as $record) {
            if (self::isPaired($record)) {
                return true;
            }
        }

        return false;
    }

    /** Paired: allowed in both directions, blocked on neither side. */
    private static function isPaired(array $record): bool {
        return !$record['blocked']
            && $record['outbound'] === PartnerStore::OUTBOUND_ACCEPTED
            && $record['inbound'] === PartnerStore::INBOUND_ACCEPTED;
    }

    /** Notice with link while requests wait for a decision here. */
    private function renderPending(): string {
        $count = $this->partners->countPendingInbound();

        if ($count === 0) {
            return '';
        }

        return PartnerList::notice(sprintf(
            /* translators: %s: number of requests. */
            _n('%s request of another multisite waits for a decision here. It is not paired until a super admin confirms it.', '%s requests of other multisites wait for a decision here. They are not paired until a super admin confirms them.', $count, 'rrze-msm-network'),
            number_format_i18n($count)
        ), 'warning', $this->link, _n('Decide on the request', 'Decide on the requests', $count, 'rrze-msm-network'));
    }

    /** Short state of the pairing with $record, for the table. */
    private static function state(array $record): string {
        $inbound = $record['inbound'];
        $outbound = $record['outbound'];

        if ($record['blocked']) {
            return __('Blocked here', 'rrze-msm-network');
        }

        if ($outbound === PartnerStore::OUTBOUND_BLOCKED) {
            return __('Blocked by the partner', 'rrze-msm-network');
        }

        if ($inbound === PartnerStore::INBOUND_PENDING) {
            return __('Request waiting for your decision', 'rrze-msm-network');
        }

        if (self::isPaired($record)) {
            return __('Paired', 'rrze-msm-network');
        }

        if ($outbound === PartnerStore::OUTBOUND_REQUESTED) {
            return __('Requested, waiting for the partner', 'rrze-msm-network');
        }

        if ($inbound === PartnerStore::INBOUND_ACCEPTED) {
            return __('Allowed here only', 'rrze-msm-network');
        }

        return $outbound === PartnerStore::OUTBOUND_ACCEPTED ? __('Allowed by the partner only', 'rrze-msm-network') : __('Not paired', 'rrze-msm-network');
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
        $html .= '<th scope="col">' . esc_html__('State', 'rrze-msm-network') . '</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($records as $record) {
            $address = PartnerList::address($record);
            $html .= '<tr><td><a href="' . esc_url((string)$record['url']) . '">' . esc_html(PartnerList::name($record)) . '</a></td>';
            $html .= '<td>' . ($address !== '' ? '<code>' . esc_html($address) . '</code>' : esc_html__('unknown', 'rrze-msm-network')) . '</td>';
            // A decision needed here is emphasised; the block also by colour.
            $html .= '<td' . ($record['blocked'] ? ' class="rrze-msm-network-blocked"' : '') . '>'
                . ($record['inbound'] === PartnerStore::INBOUND_PENDING && !$record['blocked'] ? '<strong>' . esc_html(self::state($record)) . '</strong>' : esc_html(self::state($record)))
                . '</td></tr>';
        }

        return $html . '</tbody></table>' . PartnerList::partnersLink($this->link);
    }
}
