<?php

namespace RRZE\MsmNetwork\Inventory;

use RRZE\MsmNetwork\Pairing\Protocol;

defined('ABSPATH') || exit;

/**
 * Checks the answer of a partner to GET /inventory and reduces it to the
 * stored fields. Nothing of the answer is trusted: strings are cleaned,
 * numbers must be integers of at least 0 (or null: not measured there),
 * the address must be the one of the partner. The installed software is
 * checked by SoftwareAnswer (null from partners before 0.1.7-1), the key
 * figures and website states by FiguresAnswer (null before 0.1.8-2).
 */
final class InventoryAnswer {
    /** Stored fields, null if the answer is not valid. */
    public static function parse(mixed $data, string $partnerUrl): ?array {
        $email = '';

        if (!is_array($data) || !Protocol::hasVersion($data) || ($data['url'] ?? null) !== $partnerUrl
            || !is_array($data['websites'] ?? null) || !is_array($data['storage'] ?? null)) {
            return null;
        }

        $email = is_string($data['admin_email'] ?? null) ? (string)sanitize_email($data['admin_email']) : '';

        return [
            'name' => Protocol::cleanName($data['name'] ?? null),
            'url' => $partnerUrl,
            'admin_email' => $email !== '' && is_email($email) ? $email : '',
            'recorded_at' => self::number($data['recorded_at'] ?? null),
            'websites_total' => self::number($data['websites']['total'] ?? null),
            'websites_active' => self::number($data['websites']['active'] ?? null),
            'plugins' => self::number($data['plugins'] ?? null),
            'themes' => self::number($data['themes'] ?? null),
            'uploads_bytes' => self::number($data['storage']['uploads_bytes'] ?? null),
            'database_bytes' => self::number($data['storage']['database_bytes'] ?? null),
            'software' => SoftwareAnswer::parse($data['software'] ?? null),
            'figures' => FiguresAnswer::parse($data['figures'] ?? null),
        ];
    }

    private static function number(mixed $value): ?int {
        return is_int($value) && $value >= 0 ? $value : null;
    }
}
