<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Inventory\FiguresAnswer;
use RRZE\MsmNetwork\Inventory\SoftwareSource;
use RRZE\MultisiteManager\Extension\Inventory;

defined('ABSPATH') || exit;

/**
 * Sum of the key figures and website states of this multisite and of all
 * partners with a stored inventory (decision of the user, 22.12.2026: own
 * plus partners) for the widgets "Network statistics" and "Network website
 * status". Own values from the MSM (Inventory::getDashboardFigures()),
 * partner values from their last inventory (FiguresAnswer). A number is
 * null if no multisite reported it. Multisites without figures (partner
 * before 0.1.8-2, no dashboard run yet) are named, not counted.
 * Plugins and themes are not added up but counted once in the network
 * (wish of the user, 22.12.2026): distinct plugin files and stylesheets
 * of the software lists (own: SoftwareSource; partners: their inventory),
 * network-active or network-enabled if it is so on at least one multisite.
 */
final class NetworkTotals {
    private Inventory $inventory;
    /** @var list<array{0: array, 1: array}> partner record and inventory entry */
    private array $partners;
    private SoftwareSource $software;
    private ?array $totals = null;
    /** @var list<array{own: bool, name: string, url: string, figures: array}> multisites with figures, own first */
    private array $multisites = [];

    public function __construct(Inventory $inventory, array $partners, SoftwareSource $software) {
        $this->inventory = $inventory;
        $this->partners = $partners;
        $this->software = $software;
    }

    /**
     * @return array{figures: array|null, included: int, partners: int, missing: list<string>, limit_bytes: int|null}
     *   figures: summed values (FiguresAnswer keys); included: multisites in
     *   the sum; partners: partners in the sum; missing: names without
     *   figures; limit_bytes: sum of the storage volumes (capacity where no
     *   volume is known), null if one is unknown.
     */
    public function totals(): array {
        $sources = [];
        $lists = [];
        $missing = [];
        $own = null;
        $pair = [];
        $figures = null;

        if ($this->totals !== null) {
            return $this->totals;
        }

        $own = FiguresAnswer::parse($this->inventory->getDashboardFigures());

        if ($own !== null) {
            $sources[] = $own;
            $lists[] = $this->software->build();
            $this->multisites[] = ['own' => true, 'name' => '', 'url' => '', 'figures' => $own];
        } else {
            $missing[] = __('this multisite', 'rrze-msm-network');
        }

        foreach ($this->partners as $pair) {
            $figures = is_array($pair[1]['data']['figures'] ?? null) ? $pair[1]['data']['figures'] : null;

            if ($figures !== null) {
                $sources[] = $figures;
                $lists[] = $pair[1]['data']['software'] ?? null;
                $this->multisites[] = ['own' => false, 'name' => PartnerList::name($pair[0]), 'url' => (string)($pair[0]['url'] ?? ''), 'figures' => $figures];
            } else {
                $missing[] = PartnerList::name($pair[0]);
            }
        }

        $this->totals = [
            'figures' => $sources === [] ? null : array_replace(self::sum($sources), self::distinct($lists)),
            'included' => count($sources),
            'partners' => count($sources) - ($own !== null ? 1 : 0),
            'missing' => $missing,
            'limit_bytes' => $sources === [] ? null : self::limit($sources),
        ];

        return $this->totals;
    }

    /**
     * The multisites in the sum with their own figures, this multisite first
     * (name and url '': the caller knows them), for the widget "Network
     * websites".
     *
     * @return list<array{own: bool, name: string, url: string, figures: array}>
     */
    public function multisites(): array {
        $this->totals();

        return $this->multisites;
    }

    private static function sum(array $sources): array {
        $sum = [];
        $key = '';
        $source = [];

        foreach (FiguresAnswer::NUMBERS as $key) {
            $sum[$key] = null;

            foreach ($sources as $source) {
                $sum[$key] = $source[$key] === null ? $sum[$key] : (int)$sum[$key] + $source[$key];
            }
        }

        $sum['site_status'] = self::sumStates($sources, 'site_status', FiguresAnswer::SITE_STATES);
        $sum['operational_status'] = self::sumStates($sources, 'operational_status', FiguresAnswer::OPERATIONAL_STATES);

        return $sum;
    }

    /**
     * Plugins and themes counted once in the network. Without a software
     * list of every multisite in the sum (partner before 0.1.7-1) the
     * numbers are null: a count of only part of the network would look
     * complete.
     *
     * @return array<string, int|null>
     */
    private static function distinct(array $lists): array {
        $plugins = [];
        $themes = [];
        $list = null;

        foreach ($lists as $list) {
            if (!is_array($list)) {
                return array_fill_keys(['plugins_total', 'plugins_network_active', 'themes_total', 'themes_network_enabled'], null);
            }

            $plugins = self::merge($plugins, (array)($list['plugins'] ?? []), 'file');
            $themes = self::merge($themes, (array)($list['themes'] ?? []), 'stylesheet');
        }

        return [
            'plugins_total' => count($plugins),
            'plugins_network_active' => count(array_filter($plugins)),
            'themes_total' => count($themes),
            'themes_network_enabled' => count(array_filter($themes)),
        ];
    }

    /**
     * $known: key => network-wide on at least one multisite so far.
     *
     * @return array<string, bool>
     */
    private static function merge(array $known, array $entries, string $key): array {
        $entry = null;
        $id = '';

        foreach ($entries as $entry) {
            $id = is_array($entry) ? (string)($entry[$key] ?? '') : '';

            if ($id !== '') {
                $known[$id] = ($known[$id] ?? false) || ($entry['network'] ?? false) === true;
            }
        }

        return $known;
    }

    /** @return array<string, int> */
    private static function sumStates(array $sources, string $field, array $keys): array {
        $sum = array_fill_keys($keys, 0);
        $source = [];
        $key = '';

        foreach ($sources as $source) {
            foreach ($keys as $key) {
                $sum[$key] += (int)($source[$field][$key] ?? 0);
            }
        }

        return $sum;
    }

    /**
     * Storage limit like the detail line of the MSM key figures: the volume
     * of the uploads, otherwise the capacity; null if one multisite has
     * neither.
     */
    private static function limit(array $sources): ?int {
        $limit = 0;
        $source = [];
        $value = null;

        foreach ($sources as $source) {
            $value = $source['storage_volume_bytes'] ?? $source['storage_capacity_bytes'] ?? null;

            if ($value === null || $value === 0) {
                return null;
            }

            $limit += $value;
        }

        return $limit;
    }
}
