<?php

namespace RRZE\MsmNetwork\PartnerList;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\NetworkUrl;
use RRZE\MsmNetwork\Pairing\Protocol;

defined('ABSPATH') || exit;

/**
 * Checks the answer of a partner to GET /partners. Nothing is trusted:
 * entries without a valid network address are dropped, names are cleaned,
 * an IP address must be one, duplicates, this multisite and the partner
 * itself are left out, at most Config::MAX_PARTNER_LIST entries.
 */
final class PartnerListAnswer {
    /** @return list<array{name: string, url: string, address: string}>|null null if the answer is not valid */
    public static function parse(mixed $data, string $partnerUrl, string $ownUrl): ?array {
        $list = [];
        $item = null;
        $url = '';
        $address = '';

        if (!is_array($data) || !Protocol::hasVersion($data) || ($data['url'] ?? null) !== $partnerUrl || !is_array($data['partners'] ?? null)) {
            return null;
        }

        foreach ($data['partners'] as $item) {
            $url = is_array($item) && is_string($item['url'] ?? null) ? NetworkUrl::normalize($item['url']) : '';

            if ($url === '' || $url === $partnerUrl || $url === $ownUrl || isset($list[$url])) {
                continue;
            }

            $address = is_string($item['address'] ?? null) ? $item['address'] : '';
            $list[$url] = [
                'name' => Protocol::cleanName($item['name'] ?? null),
                'url' => $url,
                'address' => filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : '',
            ];

            if (count($list) >= Config::MAX_PARTNER_LIST) {
                break;
            }
        }

        return array_values($list);
    }
}
