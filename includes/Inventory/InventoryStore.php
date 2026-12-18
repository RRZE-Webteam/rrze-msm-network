<?php

namespace RRZE\MsmNetwork\Inventory;

use RRZE\MsmNetwork\Support\NetworkOption;

defined('ABSPATH') || exit;

/**
 * Retrieved inventories of the partners, in a network option, per partner
 * ID: "data" (last valid answer, InventoryAnswer::parse(), null before the
 * first), "fetched_at" (time of that answer), "checked_at" (last attempt),
 * "error" (code of the last failed attempt, "" after a success). Written
 * only under the lock Config::INVENTORY_LOCK (InventoryFetcher).
 */
final class InventoryStore {
    public const OPTION_NAME = 'rrze_msm_network_inventory';
    // 1: first version (0.1.0-13).
    private const FORMAT_VERSION = 1;
    private const DEFAULTS = [
        'data' => null,
        'fetched_at' => 0,
        'checked_at' => 0,
        'error' => '',
    ];

    private ?array $entries = null;

    /** @return array<string, array{data: array|null, fetched_at: int, checked_at: int, error: string}> */
    public function all(): array {
        $this->entries ??= self::normalize(get_site_option(self::OPTION_NAME, []));

        return $this->entries;
    }

    public function get(string $partnerId): ?array {
        return $this->all()[$partnerId] ?? null;
    }

    /** Fresh value for a change under the lock. */
    public function reload(): void {
        $this->entries = self::normalize(NetworkOption::readFresh(self::OPTION_NAME, []));
    }

    public function put(string $partnerId, array $entry): void {
        $this->all();
        $this->entries[$partnerId] = array_intersect_key(array_replace(self::DEFAULTS, $entry), self::DEFAULTS);
    }

    public function remove(string $partnerId): void {
        $this->all();
        unset($this->entries[$partnerId]);
    }

    public function save(): bool {
        $value = ['version' => self::FORMAT_VERSION, 'partners' => $this->all()];

        return update_site_option(self::OPTION_NAME, $value) || get_site_option(self::OPTION_NAME) === $value;
    }

    private static function normalize(mixed $stored): array {
        $entries = [];
        $id = '';
        $entry = null;

        if (!is_array($stored) || !is_array($stored['partners'] ?? null)) {
            return [];
        }

        foreach ($stored['partners'] as $id => $entry) {
            if (!is_string($id) || preg_match('/^[0-9a-f]{16}$/', $id) !== 1 || !is_array($entry)) {
                continue;
            }

            $entry = array_intersect_key(array_replace(self::DEFAULTS, $entry), self::DEFAULTS);
            $entry['data'] = is_array($entry['data']) ? $entry['data'] : null;
            $entry['fetched_at'] = (int)$entry['fetched_at'];
            $entry['checked_at'] = (int)$entry['checked_at'];
            $entry['error'] = (string)$entry['error'];
            $entries[$id] = $entry;
        }

        return $entries;
    }
}
