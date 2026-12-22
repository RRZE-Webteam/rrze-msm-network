<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\AddressRangeList;
use RRZE\MsmNetwork\Network\ClientAddress;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Network\InvalidAddressRange;
use RRZE\MsmNetwork\Settings;
use RRZE\MultisiteManager\Extension\Logger;
use RRZE\MultisiteManager\Extension\SettingsTabInterface;
use RRZE\MultisiteManager\Extension\SettingsTabSectionsInterface;

defined('ABSPATH') || exit;

/**
 * Tab "Network" on the settings page of the Multisite Manager, with the
 * sections (sub tabs) "Settings" and "Partners", drawn by the MSM
 * (SettingsTabSectionsInterface).
 * Settings: switch for the network function, the allowed address ranges and
 * the trusted reverse proxies; the MSM draws the form, checks super admin
 * rights and the nonce and calls save(). Partners: PartnersTab, with forms
 * of its own (renderAdditional(), no MSM form).
 */
final class NetworkSettingsTab implements SettingsTabInterface, SettingsTabSectionsInterface {
    // Per user: input and errors of a rejected save, shown once after the
    // redirect of the MSM.
    private const REJECTED_INPUT_TRANSIENT = 'rrze_msm_network_rejected_settings_';

    private Settings $settings;
    private ConnectionPolicy $policy;
    private Logger $logger;
    private ?PartnersTab $partners;
    private string $section = Config::SECTION_SETTINGS;

    /** $partners: the section "Partners"; null shows the settings only. */
    public function __construct(Settings $settings, ConnectionPolicy $policy, Logger $logger, ?PartnersTab $partners = null) {
        $this->settings = $settings;
        $this->policy = $policy;
        $this->logger = $logger;
        $this->partners = $partners;
    }

    public function getSlug(): string {
        return Config::SETTINGS_TAB_SLUG;
    }

    public function getTitle(): string {
        return __('Network', 'rrze-msm-network');
    }

    /** Sections; without the partner section (tests) the tab has none. */
    public function getSections(): array {
        return $this->partners === null ? [] : [
            Config::SECTION_SETTINGS => __('Settings', 'rrze-msm-network'),
            Config::SECTION_PARTNERS => __('Partners', 'rrze-msm-network'),
        ];
    }

    /** Called by the MSM with one of getSections(). */
    public function setSection(string $section): void {
        $this->section = in_array($section, Config::SECTIONS, true) ? $section : Config::SECTION_SETTINGS;
    }

    public function renderFields(): string {
        // Section "Partners": no MSM form; its forms follow in renderAdditional().
        return $this->isPartnersSection() ? '' : $this->renderSettingsFields();
    }

    private function renderSettingsFields(): string {
        $slug = Config::SETTINGS_TAB_SLUG;
        $rejected = $this->takeRejectedInput();
        $enabled = $rejected !== null ? (bool)$rejected['enabled'] : $this->settings->isEnabled();
        $rangesText = $rejected !== null ? (string)$rejected['input'] : AddressRangeList::format($this->settings->getAllowedRanges());
        $proxiesText = $rejected !== null ? (string)($rejected['proxies_input'] ?? '') : AddressRangeList::format($this->settings->getTrustedProxies());
        $interval = $rejected !== null ? Settings::normalizeInterval($rejected['inventory_interval'] ?? null) : $this->settings->getInventoryInterval();
        $html = '';

        $html .= '<div class="rrze-msm-network-settings">';
        $html .= '<p>' . esc_html__('Connections to other multisites are still under development. These settings apply to all future connections in both directions.', 'rrze-msm-network') . '</p>';
        $html .= $rejected !== null ? $this->renderRejected($rejected) : $this->renderStatus();
        // Only while the endpoints are registered (switched on, with ranges).
        $html .= $this->policy->canConnect() ? RestRestrictionNotice::render() : '';
        $html .= '<table class="form-table" role="presentation"><tbody>';

        $html .= '<tr><th scope="row">' . esc_html__('Network function', 'rrze-msm-network') . '</th><td>';
        $html .= '<label class="rrze-msm-network-switch" for="' . esc_attr($slug . '-enabled') . '">';
        $html .= '<input type="checkbox" role="switch" class="rrze-msm-network-switch__input" id="' . esc_attr($slug . '-enabled') . '" name="' . esc_attr($slug . '[enabled]') . '" value="1" aria-describedby="' . esc_attr($slug . '-enabled-description') . '"' . checked($enabled, true, false) . '>';
        $html .= '<span class="rrze-msm-network-switch__track" aria-hidden="true"></span>';
        $html .= '<span class="rrze-msm-network-switch__label">' . esc_html__('Allow connections to other multisites', 'rrze-msm-network') . '</span>';
        $html .= '<span class="rrze-msm-network-switch__state" aria-hidden="true" data-on="' . esc_attr__('On', 'rrze-msm-network') . '" data-off="' . esc_attr__('Off', 'rrze-msm-network') . '">' . ($enabled ? esc_html__('On', 'rrze-msm-network') : esc_html__('Off', 'rrze-msm-network')) . '</span>';
        $html .= '</label>';
        $html .= '<p class="description" id="' . esc_attr($slug . '-enabled-description') . '">' . esc_html__('Switches all connections to other multisites on or off, independent of the allowed address ranges. When switched off, this multisite accepts no connection requests and does not connect to other multisites.', 'rrze-msm-network') . '</p>';
        $html .= '</td></tr>';

        $html .= '<tr><th scope="row"><label for="' . esc_attr($slug . '-allowed-ranges') . '">' . esc_html__('Allowed address ranges', 'rrze-msm-network') . '</label></th><td>';
        $html .= '<textarea class="large-text code rrze-msm-network-ranges" rows="8" id="' . esc_attr($slug . '-allowed-ranges') . '" name="' . esc_attr($slug . '[allowed_ranges]') . '" aria-describedby="' . esc_attr($slug . '-allowed-ranges-description') . '" spellcheck="false">' . esc_textarea($rangesText) . '</textarea>';
        $html .= '<div class="description" id="' . esc_attr($slug . '-allowed-ranges-description') . '">';
        $html .= '<p>' . esc_html__('Connection requests are accepted only from multisites in these address ranges, and this multisite connects only to multisites in these ranges. Without any entry, no connection is possible.', 'rrze-msm-network') . '</p>';
        $html .= '<p>' . esc_html__('One entry per line, IPv4 or IPv6:', 'rrze-msm-network') . '</p>';
        $html .= '<ul class="rrze-msm-network-formats">';
        $html .= '<li>' . esc_html__('single address, e.g. 192.0.2.10 or 2001:db8::10', 'rrze-msm-network') . '</li>';
        $html .= '<li>' . esc_html__('network in CIDR notation, e.g. 192.0.2.0/24 or 2001:db8::/48', 'rrze-msm-network') . '</li>';
        $html .= '<li>' . esc_html__('range from–to, e.g. 192.0.2.10 - 192.0.2.20', 'rrze-msm-network') . '</li>';
        $html .= '</ul>';
        $html .= '<p>' . esc_html__('Text after # is kept as a note, e.g. the name of the server. Networks are saved with their network address.', 'rrze-msm-network') . '</p>';
        $html .= '</div>';
        $html .= '</td></tr>';

        $html .= '<tr><th scope="row"><label for="' . esc_attr($slug . '-trusted-proxies') . '">' . esc_html__('Trusted proxies', 'rrze-msm-network') . '</label></th><td>';
        $html .= '<textarea class="large-text code rrze-msm-network-ranges" rows="4" id="' . esc_attr($slug . '-trusted-proxies') . '" name="' . esc_attr($slug . '[trusted_proxies]') . '" aria-describedby="' . esc_attr($slug . '-trusted-proxies-description') . '" spellcheck="false">' . esc_textarea($proxiesText) . '</textarea>';
        $html .= '<div class="description" id="' . esc_attr($slug . '-trusted-proxies-description') . '">';
        $html .= '<p>' . esc_html(sprintf(
            /* translators: %s: name of the HTTP header, e.g. X-Forwarded-For. */
            __('Addresses of the reverse proxies or load balancers in front of this multisite, in the same formats. Only for requests from these addresses the sender is taken from the header %s. Leave empty if requests reach the web server directly.', 'rrze-msm-network'),
            Config::FORWARDED_FOR_HEADER
        )) . '</p>';
        $html .= $this->renderAddressCheck();
        $html .= '</div>';
        $html .= '</td></tr>';
        $html .= IntervalField::render($interval);

        $html .= '</tbody></table>';
        $html .= '</div>';

        return $html;
    }

    public function save(array $input): bool {
        $enabled = ($input['enabled'] ?? '') === '1';
        $rangesInput = is_string($input['allowed_ranges'] ?? null) ? $input['allowed_ranges'] : '';
        $proxiesInput = is_string($input['trusted_proxies'] ?? null) ? $input['trusted_proxies'] : '';
        // Unknown values become the default (Settings::normalizeInterval()).
        $interval = Settings::normalizeInterval(is_string($input['inventory_interval'] ?? null) ? sanitize_key($input['inventory_interval']) : null);
        $previousInterval = '';
        $result = [];
        $proxies = [];
        $wasEnabled = false;
        $previousRanges = [];
        $previousProxies = [];

        // The MSM checks super admin rights and the nonce; checked again here
        // because this method changes network-wide security settings.
        if (!current_user_can('manage_network_options')) {
            return false;
        }

        $result = AddressRangeList::parse($rangesInput);
        $proxies = AddressRangeList::parse($proxiesInput);

        if ($result['errors'] !== [] || $proxies['errors'] !== []) {
            $this->keepRejectedInput($enabled, $rangesInput, $result['errors'], $proxiesInput, $proxies['errors'], $interval);
            return false;
        }

        $wasEnabled = $this->settings->isEnabled();
        $previousRanges = $this->settings->getAllowedRanges();
        $previousProxies = $this->settings->getTrustedProxies();
        $previousInterval = $this->settings->getInventoryInterval();

        if (!$this->settings->update($enabled, $result['entries'], $proxies['entries'], $interval)) {
            $this->logger->error('RRZE-MSM-Network: Network settings could not be saved', ['user_id' => get_current_user_id()]);
            return false;
        }

        if ($wasEnabled !== $enabled || $previousRanges !== $result['entries'] || $previousProxies !== $proxies['entries'] || $previousInterval !== $interval) {
            $this->logger->audit('RRZE-MSM-Network: Network settings changed', [
                'user_id' => get_current_user_id(),
                'enabled' => $enabled,
                'allowed_range_count' => count($result['entries']),
                'trusted_proxy_count' => count($proxies['entries']),
                'previous_enabled' => $wasEnabled,
                'previous_allowed_range_count' => count($previousRanges),
                'previous_trusted_proxy_count' => count($previousProxies),
                'inventory_interval' => $interval,
                'previous_inventory_interval' => $previousInterval,
            ]);
        }

        return true;
    }

    public function renderAdditional(): string {
        return $this->isPartnersSection() ? $this->partners->renderAdditional() : '';
    }

    private function isPartnersSection(): bool {
        return $this->partners !== null && $this->section === Config::SECTION_PARTNERS;
    }

    private function renderStatus(): string {
        $count = $this->policy->getRangeCount();

        switch ($this->policy->getStatus()) {
            case ConnectionPolicy::STATUS_READY:
                return $this->notice('success', sprintf(
                    /* translators: %d: number of allowed address ranges. */
                    _n(
                        'The network function is switched on. Connections are possible with multisites in %d allowed address range.',
                        'The network function is switched on. Connections are possible with multisites in %d allowed address ranges.',
                        $count,
                        'rrze-msm-network'
                    ),
                    $count
                ));
            case ConnectionPolicy::STATUS_NO_RANGES:
                return $this->notice('warning', __('The network function is switched on, but no address range is allowed. Until one is entered, this multisite accepts no connection requests and does not connect to other multisites.', 'rrze-msm-network'));
            default:
                return $this->notice('info', __('The network function is switched off. This multisite accepts no connection requests and does not connect to other multisites.', 'rrze-msm-network'));
        }
    }

    private function renderRejected(array $rejected): string {
        $html = '<div class="notice notice-error inline rrze-msm-network-errors"><p><strong>' . esc_html__('The settings were not saved. Please correct these entries:', 'rrze-msm-network') . '</strong></p>';

        if ($rejected['errors'] !== []) {
            $html .= '<p>' . esc_html__('Allowed address ranges', 'rrze-msm-network') . '</p>' . $this->renderErrors($rejected['errors']);
        }

        if (is_array($rejected['proxy_errors'] ?? null) && $rejected['proxy_errors'] !== []) {
            $html .= '<p>' . esc_html__('Trusted proxies', 'rrze-msm-network') . '</p>' . $this->renderErrors($rejected['proxy_errors']);
        }

        return $html . '</div>';
    }

    /**
     * How this multisite sees the current request of the admin: helps to
     * check the proxy setting (the address of a partner is determined the
     * same way).
     */
    private function renderAddressCheck(): string {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only shown escaped; validated as IP address before.
        $remote = isset($_SERVER['REMOTE_ADDR']) ? (string)wp_unslash($_SERVER['REMOTE_ADDR']) : '';
        $client = ClientAddress::fromServer($this->settings);

        $remote = filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '–';

        return '<p class="rrze-msm-network-address-check">' . esc_html(sprintf(
            /* translators: 1: address of the direct connection (REMOTE_ADDR), 2: address determined as sender. */
            __('Check with this page view: direct connection from %1$s, determined sender %2$s (with the saved setting).', 'rrze-msm-network'),
            $remote,
            $client !== '' ? $client : '–'
        )) . '</p>';
    }

    /** @param list<array{line: int, entry: string, reason: string}> $errors */
    private function renderErrors(array $errors): string {
        $html = '<ul>';
        $error = [];

        foreach ($errors as $error) {
            if ((int)$error['line'] > 0) {
                $html .= '<li>' . esc_html(sprintf(
                    /* translators: 1: line number, 2: the entry as entered, 3: reason why it is invalid. */
                    __('Line %1$d, “%2$s”: %3$s', 'rrze-msm-network'),
                    (int)$error['line'],
                    (string)$error['entry'],
                    $this->getReasonText((string)$error['reason'])
                )) . '</li>';
            } else {
                $html .= '<li>' . esc_html($this->getReasonText((string)$error['reason'])) . '</li>';
            }
        }

        return $html . '</ul>';
    }

    private function getReasonText(string $reason): string {
        switch ($reason) {
            case InvalidAddressRange::INVALID_PREFIX:
                return __('the network size after “/” is missing or too large (IPv4: 1 to 32, IPv6: 1 to 128).', 'rrze-msm-network');
            case InvalidAddressRange::MIXED_FAMILIES:
                return __('start and end of a range must both be IPv4 or both be IPv6 addresses.', 'rrze-msm-network');
            case InvalidAddressRange::REVERSED_RANGE:
                return __('the start of the range is greater than its end.', 'rrze-msm-network');
            case InvalidAddressRange::WHOLE_ADDRESS_SPACE:
                return __('the entry would allow every address. Enter only the address ranges of your multisites.', 'rrze-msm-network');
            case InvalidAddressRange::IPV4_MAPPED:
                return __('write IPv4 addresses in IPv4 notation, e.g. 192.0.2.10 instead of ::ffff:192.0.2.10.', 'rrze-msm-network');
            case InvalidAddressRange::ENTRY_TOO_LONG:
                return __('the entry is too long.', 'rrze-msm-network');
            case InvalidAddressRange::TOO_MANY_ENTRIES:
                return sprintf(
                    /* translators: %d: maximum number of entries. */
                    __('There are more than %d address ranges. Combine neighbouring addresses into networks or ranges.', 'rrze-msm-network'),
                    Config::MAX_ALLOWED_RANGES
                );
            case InvalidAddressRange::INPUT_TOO_LONG:
                return __('The input is too long.', 'rrze-msm-network');
            default:
                return __('this is not a valid IP address.', 'rrze-msm-network');
        }
    }

    private function notice(string $type, string $message): string {
        return '<div class="notice notice-' . esc_attr($type) . ' inline"><p>' . esc_html($message) . '</p></div>';
    }

    private function keepRejectedInput(bool $enabled, string $input, array $errors, string $proxiesInput, array $proxyErrors, string $interval): void {
        set_site_transient(self::REJECTED_INPUT_TRANSIENT . get_current_user_id(), [
            'enabled' => $enabled,
            'input' => substr($input, 0, Config::MAX_RANGE_INPUT_LENGTH),
            'errors' => $errors,
            'proxies_input' => substr($proxiesInput, 0, Config::MAX_RANGE_INPUT_LENGTH),
            'proxy_errors' => $proxyErrors,
            'inventory_interval' => $interval,
        ], Config::SETTINGS_ERROR_TTL);
    }

    /** Input and errors of the last rejected save of the current user, once. */
    private function takeRejectedInput(): ?array {
        $key = self::REJECTED_INPUT_TRANSIENT . get_current_user_id();
        $rejected = get_site_transient($key);

        if (!is_array($rejected) || !isset($rejected['input'], $rejected['errors']) || !is_array($rejected['errors'])) {
            return null;
        }

        delete_site_transient($key);

        return $rejected;
    }
}
