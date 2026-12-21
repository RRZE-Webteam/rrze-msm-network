<?php

namespace RRZE\MsmNetwork\PartnerList;

use RRZE\MsmNetwork\Pairing\PartnerStore;

defined('ABSPATH') || exit;

/**
 * The other partner multisites of this multisite, for a partner allowed with
 * the scope partners:read (GET /partners): name, address and last known IP
 * address of every partner confirmed in both directions and not blocked,
 * without the asking partner. The listed partners are not asked
 * (decision of the user, 21.12.2026).
 */
final class PartnerListSource {
    private PartnerStore $partners;

    public function __construct(PartnerStore $partners) {
        $this->partners = $partners;
    }

    /** @return list<array{name: string, url: string, address: string}> */
    public function build(array $requester): array {
        $list = [];
        $record = [];

        foreach ($this->partners->all() as $record) {
            if (!self::isListed($record) || $record['id'] === $requester['id']) {
                continue;
            }

            $list[] = [
                'name' => $record['name'],
                'url' => $record['url'],
                'address' => $record['address'],
            ];
        }

        usort($list, [self::class, 'compare']);

        return $list;
    }

    /** Confirmed in both directions and not blocked. */
    public static function isListed(array $record): bool {
        return $record['inbound'] === PartnerStore::INBOUND_ACCEPTED && $record['outbound'] === PartnerStore::OUTBOUND_ACCEPTED && !$record['blocked'];
    }

    public static function compare(array $first, array $second): int {
        return strcmp($first['url'], $second['url']);
    }
}
