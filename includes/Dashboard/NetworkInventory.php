<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Inventory\InventoryAnswer;
use RRZE\MsmNetwork\Inventory\InventorySource;

defined('ABSPATH') || exit;

/**
 * Inventories of this multisite and of all partners with a stored inventory
 * as columns, own first, then the partners by name: for the widgets
 * "Network overview", "Plugin overview", "Theme overview" and "Network-wide
 * theme usage". The own inventory is built as partners receive it
 * (InventorySource) and checked like their answers (InventoryAnswer), so
 * all columns have the same format. Built once per request.
 */
final class NetworkInventory {
    private InventorySource $source;
    /** @var list<array{0: array, 1: array}> partner record and inventory entry */
    private array $partners;
    private string $ownUrl;
    private ?array $columns = null;

    public function __construct(InventorySource $source, array $partners, string $ownUrl) {
        $this->source = $source;
        $this->partners = $partners;
        $this->ownUrl = $ownUrl;
    }

    /**
     * @return list<array{own: bool, name: string, data: array, entry: array|null}>
     *   data: stored inventory (InventoryAnswer); entry: inventory entry of a
     *   partner (fetched_at, error), null for the own multisite
     */
    public function columns(): array {
        $own = null;
        $pair = [];

        if ($this->columns !== null) {
            return $this->columns;
        }

        $this->columns = [];
        $own = InventoryAnswer::parse(array_merge($this->source->build(), ['protocol' => Config::PROTOCOL_VERSION]), $this->ownUrl);

        if ($own !== null) {
            $this->columns[] = ['own' => true, 'name' => __('Local', 'rrze-msm-network'), 'data' => $own, 'entry' => null];
        }

        foreach ($this->partners as $pair) {
            $this->columns[] = ['own' => false, 'name' => self::partnerName($pair), 'data' => (array)$pair[1]['data'], 'entry' => $pair[1]];
        }

        return $this->columns;
    }

    /** Name the partner network reported, else the name of its record. */
    private static function partnerName(array $pair): string {
        $name = (string)($pair[1]['data']['name'] ?? '');

        return $name !== '' ? $name : PartnerList::name($pair[0]);
    }
}
