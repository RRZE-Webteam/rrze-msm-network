<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;

defined('ABSPATH') || exit;

/**
 * Shared parts of the widgets with one stacked bar per multisite ("Network
 * websites", "Network storage"): link of the network name to the MSM
 * dashboard of that network and the order of the bars. The bars, their
 * length, tooltip and table are drawn by the MSM (Api::renderStackedBars()).
 */
final class NetworkBarRows {
    /**
     * MSM dashboard on the main site of a network (wish of the user,
     * 22.12.2026); "" without an http(s) address.
     */
    public static function dashboardUrl(string $url): string {
        $scheme = strtolower((string)wp_parse_url($url, PHP_URL_SCHEME));

        if ($scheme !== 'https' && $scheme !== 'http') {
            return '';
        }

        return rtrim($url, '/') . '/' . Config::PARTNER_DASHBOARD_PATH;
    }

    /**
     * Rows with a numeric "total": largest first, then by name.
     *
     * @return list<array<string, mixed>>
     */
    public static function sort(array $rows): array {
        usort($rows, [self::class, 'compare']);

        return $rows;
    }

    /** Largest first, then by name. */
    private static function compare(array $a, array $b): int {
        return [$b['total'], $a['label']] <=> [$a['total'], $b['label']];
    }
}
