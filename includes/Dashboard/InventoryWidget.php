<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Admin\PartnersLink;
use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget per partner with a stored inventory (created dynamically,
 * Main::addWidgets()): name, address and admin email of the partner network,
 * number of websites, installed software (SoftwareDetails), storage used;
 * websites and storage as totals only, without brackets (wish of the user,
 * 22.12.2026).
 * Values formatted by InventoryValues. The list of the partner's own
 * partners is still retrieved but no longer shown (wish of the user,
 * 22.12.2026).
 * Reads the stored inventory only (InventoryStore); a failed retrieval
 * shows the last data with a warning.
 */
final class InventoryWidget implements WidgetInterface {
    private array $partner;
    private array $entry;
    private PartnersLink $link;

    /** $partner: record of PartnerStore; $entry: InventoryStore entry with data. */
    public function __construct(array $partner, array $entry, PartnersLink $link) {
        $this->partner = $partner;
        $this->entry = $entry;
        $this->link = $link;
    }

    public static function idFor(string $partnerId): string {
        return Config::WIDGET_INVENTORY_PREFIX . $partnerId;
    }

    public function getId(): string {
        return self::idFor((string)$this->partner['id']);
    }

    public function getTitle(): string {
        return sprintf(
            /* translators: %s: name of the partner multisite. */
            __('Partner: %s', 'rrze-msm-network'),
            $this->name()
        );
    }

    public function getDescription(): string {
        return __('Inventory of a partner multisite, as it reported it at the last retrieval. The partner sends values its Multisite Manager has already measured; they are as current as its last dashboard run.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half', 'third'];
    }

    public function getDefaultWidth(): string {
        return 'half';
    }

    public function render(): string {
        $data = (array)$this->entry['data'];
        $html = '';

        if (!PartnerList::canSeeDetails()) {
            return '<p>' . esc_html__('Only super admins can see the partners of this multisite.', 'rrze-msm-network') . '</p>';
        }

        if ($this->entry['error'] !== '') {
            $html .= PartnerList::notice(sprintf(
                /* translators: %s: date and time. */
                __('The last retrieval failed. Shown is the inventory of %s.', 'rrze-msm-network'),
                InventoryValues::date((int)$this->entry['fetched_at'])
            ), 'warning');
        }

        $html .= '<table class="widefat striped rrze-msm-table rrze-msm-network-inventory-table"><tbody>';
        $html .= $this->row(__('Name', 'rrze-msm-network'), esc_html($this->name()));
        $html .= $this->row(__('Address', 'rrze-msm-network'), InventoryValues::address($data));
        $html .= $this->row(__('Admin email', 'rrze-msm-network'), InventoryValues::email($data));
        $html .= $this->row(__('Websites', 'rrze-msm-network'), InventoryValues::number($data['websites_total']));
        $html .= $this->software($data);
        $html .= $this->row(__('Storage used', 'rrze-msm-network'), InventoryValues::storage($data));
        $html .= '</tbody></table>';

        return $html . '<p class="rrze-msm-widget-footnote">' . esc_html($this->footnote($data)) . ' <a href="' . esc_url($this->link->url()) . '">' . esc_html__('Manage partners', 'rrze-msm-network') . '</a></p>';
    }

    /**
     * Versions and lists of the installed software; from partners before
     * 0.1.7-1 only the numbers of themes and plugins.
     */
    private function software(array $data): string {
        $html = '';
        $label = '';
        $value = '';

        if (!is_array($data['software'] ?? null)) {
            return $this->row(__('Themes', 'rrze-msm-network'), InventoryValues::number($data['themes']))
                . $this->row(__('Plugins', 'rrze-msm-network'), InventoryValues::number($data['plugins']));
        }

        foreach (SoftwareDetails::rows($data['software']) as $label => $value) {
            $html .= $this->row($label, $value);
        }

        return $html;
    }

    private function name(): string {
        $name = (string)($this->entry['data']['name'] ?? '');

        return $name !== '' ? $name : PartnerList::name($this->partner);
    }

    /** $value is escaped markup. */
    private function row(string $label, string $value): string {
        return '<tr><th scope="row">' . esc_html($label) . '</th><td>' . $value . '</td></tr>';
    }

    private function footnote(array $data): string {
        $text = sprintf(
            /* translators: %s: date and time. */
            __('Retrieved %s.', 'rrze-msm-network'),
            InventoryValues::date((int)$this->entry['fetched_at'])
        );

        if ($data['recorded_at'] !== null) {
            $text .= ' ' . sprintf(
                /* translators: %s: date and time. */
                __('Measured by the partner %s.', 'rrze-msm-network'),
                InventoryValues::date((int)$data['recorded_at'])
            );
        }

        return $text;
    }
}
