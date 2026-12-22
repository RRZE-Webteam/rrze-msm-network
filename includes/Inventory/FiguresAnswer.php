<?php

namespace RRZE\MsmNetwork\Inventory;

defined('ABSPATH') || exit;

/**
 * Key figures and website states of a network (field "figures" of
 * GET /inventory): the values of Inventory::getDashboardFigures() of the
 * MSM (extension interface 1.4.0), as the MSM widgets "Key figures" and
 * "Status der Websites" show them. parse() checks the answer of a partner
 * and keeps only the known keys: numbers integers of at least 0 or null,
 * every state key present (0 if missing). null if the partner sent no
 * figures (versions before 0.1.8-2, or before its first dashboard run).
 */
final class FiguresAnswer {
    public const NUMBERS = [
        'sites_total', 'sites_active', 'users_total', 'super_admins',
        'plugins_total', 'plugins_network_active', 'themes_total', 'themes_network_enabled',
        'storage_used_bytes', 'storage_volume_bytes', 'storage_capacity_bytes',
    ];
    public const SITE_STATES = ['active_public', 'active_private', 'archived', 'blocked', 'deleted'];
    public const OPERATIONAL_STATES = ['automatic', 'technically_reachable', 'provisioning', 'dns_missing', 'technically_unreachable', 'out_of_service'];

    public static function parse(mixed $figures): ?array {
        $result = [];
        $key = '';

        if (!is_array($figures)) {
            return null;
        }

        foreach (self::NUMBERS as $key) {
            $result[$key] = is_int($figures[$key] ?? null) && $figures[$key] >= 0 ? $figures[$key] : null;
        }

        $result['site_status'] = self::states($figures['site_status'] ?? null, self::SITE_STATES);
        $result['operational_status'] = self::states($figures['operational_status'] ?? null, self::OPERATIONAL_STATES);

        return $result;
    }

    /** @return array<string, int> */
    private static function states(mixed $values, array $keys): array {
        $states = [];
        $key = '';

        foreach ($keys as $key) {
            $states[$key] = is_array($values) && is_int($values[$key] ?? null) && $values[$key] >= 0 ? $values[$key] : 0;
        }

        return $states;
    }
}
