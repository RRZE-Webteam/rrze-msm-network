<?php

namespace RRZE\MsmNetwork;

defined('ABSPATH') || exit;

/**
 * Network-wide settings of the plugin and the only place that reads or
 * writes them (SPEC §16). Stored as a network option: in WordPress, "site
 * options" (get_site_option()) are options of the whole network.
 *
 * Defaults: network function off, no allowed address range, no trusted
 * proxy, inventory retrieval daily. There is no site-level override; these settings belong to the
 * network.
 */
class Settings {
    public const OPTION_NAME = 'rrze_msm_network_settings';

    private ?array $values = null;

    public function isEnabled(): bool {
        return (bool)$this->getValues()['enabled'];
    }

    /** @return list<array{range: string, note: string}> */
    public function getAllowedRanges(): array {
        return $this->getValues()['allowed_ranges'];
    }

    /**
     * Reverse proxies in front of this multisite; only from these the client
     * address is taken from the forwarded header (Network\ClientAddress).
     *
     * @return list<array{range: string, note: string}>
     */
    public function getTrustedProxies(): array {
        return $this->getValues()['trusted_proxies'];
    }

    /** Interval of the inventory retrieval, a key of Config::INVENTORY_INTERVALS. */
    public function getInventoryInterval(): string {
        return $this->getValues()['inventory_interval'];
    }

    /** $interval if it is a known interval, otherwise the default. */
    public static function normalizeInterval(mixed $interval): string {
        return is_string($interval) && isset(Config::INVENTORY_INTERVALS[$interval]) ? $interval : Config::INVENTORY_INTERVAL_DEFAULT;
    }

    /**
     * Stores the settings. The entries must already be validated
     * (AddressRangeList::parse()). $trustedProxies null keeps the stored
     * proxies, $inventoryInterval null the stored interval. Returns true if the stored values match the given ones
     * afterwards, also if nothing changed.
     *
     * @param list<array{range: string, note: string}> $allowedRanges
     * @param list<array{range: string, note: string}>|null $trustedProxies
     */
    public function update(bool $enabled, array $allowedRanges, ?array $trustedProxies = null, ?string $inventoryInterval = null): bool {
        $values = [
            'version' => Config::SETTINGS_FORMAT_VERSION,
            'enabled' => $enabled,
            'allowed_ranges' => self::normalizeRanges($allowedRanges),
            'trusted_proxies' => self::normalizeRanges($trustedProxies ?? $this->getTrustedProxies()),
            'inventory_interval' => self::normalizeInterval($inventoryInterval ?? $this->getInventoryInterval()),
        ];

        // Compared with the stored value, not with the normalised one, so an
        // older stored format is rewritten even if the content is the same.
        if (get_site_option(self::OPTION_NAME, null) === $values) {
            return true;
        }

        update_site_option(self::OPTION_NAME, $values);
        $this->values = null;

        return get_site_option(self::OPTION_NAME, null) === $values;
    }

    private function getValues(): array {
        $stored = [];

        if ($this->values === null) {
            $stored = get_site_option(self::OPTION_NAME, []);
            $stored = is_array($stored) ? $stored : [];

            // Read with fallbacks, so older or incomplete values never break
            // the plugin (workbook rule 10).
            $this->values = [
                'version' => Config::SETTINGS_FORMAT_VERSION,
                'enabled' => !empty($stored['enabled']),
                'allowed_ranges' => self::normalizeRanges(is_array($stored['allowed_ranges'] ?? null) ? $stored['allowed_ranges'] : []),
                // Since format 2; missing in older values.
                'trusted_proxies' => self::normalizeRanges(is_array($stored['trusted_proxies'] ?? null) ? $stored['trusted_proxies'] : []),
                // Since format 3; older values get the default.
                'inventory_interval' => self::normalizeInterval($stored['inventory_interval'] ?? null),
            ];
        }

        return $this->values;
    }

    /** @return list<array{range: string, note: string}> */
    private static function normalizeRanges(array $ranges): array {
        $normalized = [];
        $entry = null;

        foreach ($ranges as $entry) {
            if (!is_array($entry) || !is_string($entry['range'] ?? null) || $entry['range'] === '') {
                continue;
            }

            $normalized[] = [
                'range' => $entry['range'],
                'note' => is_string($entry['note'] ?? null) ? $entry['note'] : '',
            ];
        }

        return $normalized;
    }
}
