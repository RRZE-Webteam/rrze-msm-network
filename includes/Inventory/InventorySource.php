<?php

namespace RRZE\MsmNetwork\Inventory;

use RRZE\MultisiteManager\Extension\Inventory;

defined('ABSPATH') || exit;

/**
 * Summary of the own inventory for partners (GET /inventory): name, address
 * and admin email of the network, numbers of websites, plugins and themes
 * and the storage used. Only values the MSM has already stored
 * (Inventory::getNetworkSnapshot(), last dashboard run); nothing is measured
 * on request. Counts are null before the first dashboard run of the MSM.
 * With the installed software (SoftwareSource), read from WordPress on
 * every request, and the key figures and website states of the MSM
 * dashboard (Inventory::getDashboardFigures(), null before its first run).
 */
final class InventorySource {
    private Inventory $inventory;
    private string $ownUrl;
    private SoftwareSource $software;
    private string $ownName;

    public function __construct(Inventory $inventory, SoftwareSource $software, string $ownUrl, string $ownName) {
        $this->inventory = $inventory;
        $this->software = $software;
        $this->ownUrl = $ownUrl;
        $this->ownName = $ownName;
    }

    public function build(): array {
        $snapshot = $this->inventory->getNetworkSnapshot() ?? [];

        return [
            'url' => $this->ownUrl,
            'name' => $this->ownName,
            'admin_email' => (string)sanitize_email((string)get_site_option('admin_email', '')),
            'recorded_at' => self::count($snapshot, 'recorded_at'),
            'websites' => [
                'total' => self::count($snapshot, 'websites_total'),
                'active' => self::count($snapshot, 'websites_active'),
            ],
            'plugins' => self::count($snapshot, 'plugin_count'),
            'themes' => self::count($snapshot, 'theme_count'),
            'storage' => self::storage($snapshot),
            'software' => $this->software->build(),
            // Key figures and website states as the MSM widgets show them.
            'figures' => FiguresAnswer::parse($this->inventory->getDashboardFigures()),
        ];
    }

    /**
     * Storage of the network from the network row of the MSM metric history,
     * only values WordPress counts itself (decision of the user, 22.12.2026:
     * large networks have no storage analysis for all websites):
     * - uploads_bytes: uploads of all websites as WordPress counts them
     *   (until 0.1.9-1 the file value of the storage analysis where known);
     * - database_bytes: the whole active database.
     *
     * @return array{uploads_bytes: int|null, database_bytes: int|null}
     */
    public static function storage(array $snapshot): array {
        return [
            'uploads_bytes' => self::count($snapshot, 'space_used_bytes'),
            'database_bytes' => self::count($snapshot, 'database_bytes'),
        ];
    }

    private static function count(array $snapshot, string $field): ?int {
        return is_int($snapshot[$field] ?? null) ? max(0, $snapshot[$field]) : null;
    }
}
