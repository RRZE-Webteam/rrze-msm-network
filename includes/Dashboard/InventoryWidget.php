<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Admin\PartnersLink;
use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget per partner with a stored inventory (created dynamically,
 * Main::addWidgets()): name, address and admin email of the partner network,
 * numbers of websites, installed software (SoftwareDetails), storage used.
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
                self::date((int)$this->entry['fetched_at'])
            ), 'warning');
        }

        $html .= '<table class="widefat striped rrze-msm-table rrze-msm-network-inventory-table"><tbody>';
        $html .= $this->row(__('Name', 'rrze-msm-network'), esc_html($this->name()));
        $html .= $this->row(__('Address', 'rrze-msm-network'), '<a href="' . esc_url((string)$data['url']) . '">' . esc_html((string)$data['url']) . '</a>');
        $html .= $this->row(__('Admin email', 'rrze-msm-network'), $data['admin_email'] !== '' ? '<a href="' . esc_url('mailto:' . $data['admin_email']) . '">' . esc_html($data['admin_email']) . '</a>' : esc_html__('not stated', 'rrze-msm-network'));
        $html .= $this->row(__('Websites', 'rrze-msm-network'), $this->websites($data));
        $html .= $this->software($data);
        $html .= $this->row(__('Storage used', 'rrze-msm-network'), $this->storage($data));

        // Only if the partner allows this multisite to read its partner list.
        if (is_array($this->entry['partners'] ?? null)) {
            $html .= $this->row(__('Partner networks', 'rrze-msm-network'), $this->partnerList($this->entry['partners']));
        }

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
            return $this->row(__('Themes', 'rrze-msm-network'), self::number($data['themes']))
                . $this->row(__('Plugins', 'rrze-msm-network'), self::number($data['plugins']));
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

    private function websites(array $data): string {
        if ($data['websites_total'] === null || $data['websites_active'] === null || $data['websites_active'] === $data['websites_total']) {
            return self::number($data['websites_total']);
        }

        return esc_html(sprintf(
            /* translators: 1: number of websites, 2: number of active websites. */
            __('%1$s (%2$s active)', 'rrze-msm-network'),
            number_format_i18n($data['websites_total']),
            number_format_i18n($data['websites_active'])
        ));
    }

    private function storage(array $data): string {
        $uploads = $data['uploads_bytes'];
        $database = $data['database_bytes'];

        if ($uploads === null && $database === null) {
            return esc_html__('not measured', 'rrze-msm-network');
        }

        return esc_html(sprintf(
            /* translators: 1: total size, 2: size of the uploads, 3: size of the database. */
            __('%1$s (uploads %2$s, database %3$s)', 'rrze-msm-network'),
            size_format((int)$uploads + (int)$database),
            $uploads === null ? __('not measured', 'rrze-msm-network') : size_format($uploads),
            $database === null ? __('not measured', 'rrze-msm-network') : size_format($database)
        ));
    }

    /** Other partner multisites of the partner: name with link, IP address. */
    private function partnerList(array $networks): string {
        $html = '';
        $item = [];

        if ($networks === []) {
            $html = esc_html__('none', 'rrze-msm-network');
        } else {
            $html = '<ul class="rrze-msm-network-partner-networks">';

            foreach ($networks as $item) {
                $html .= '<li><a href="' . esc_url($item['url']) . '">' . esc_html($item['name'] !== '' ? $item['name'] : $item['url']) . '</a>';
                $html .= $item['address'] !== '' ? ' (' . esc_html($item['address']) . ')' : '';
                $html .= '</li>';
            }

            $html .= '</ul>';
        }

        if (($this->entry['partners_error'] ?? '') !== '') {
            $html .= '<p class="description">' . esc_html__('The list could not be retrieved again; shown is the last one received.', 'rrze-msm-network') . '</p>';
        }

        return $html;
    }

    private function footnote(array $data): string {
        $text = sprintf(
            /* translators: %s: date and time. */
            __('Retrieved %s.', 'rrze-msm-network'),
            self::date((int)$this->entry['fetched_at'])
        );

        if ($data['recorded_at'] !== null) {
            $text .= ' ' . sprintf(
                /* translators: %s: date and time. */
                __('Measured by the partner %s.', 'rrze-msm-network'),
                self::date((int)$data['recorded_at'])
            );
        }

        return $text;
    }

    private static function number(?int $value): string {
        return $value === null ? esc_html__('not measured', 'rrze-msm-network') : esc_html(number_format_i18n($value));
    }

    private static function date(int $time): string {
        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time);
    }
}
