<?php

namespace RRZE\MsmNetwork\Views;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Pairing\Protocol;

defined('ABSPATH') || exit;

/**
 * Checks the answer of a partner to GET /views. Only the shape is checked
 * here (protocol, address of the partner, views keyed by a string with an
 * array each, at most Config::MAX_VIEWS); the content is checked by the MSM
 * in Views::replace().
 */
final class ViewsAnswer {
    /** Views keyed by slug, null if the answer is not valid. */
    public static function parse(mixed $data, string $partnerUrl): ?array {
        $views = [];
        $slug = '';
        $view = null;

        if (!is_array($data) || !Protocol::hasVersion($data) || ($data['url'] ?? null) !== $partnerUrl || !is_array($data['views'] ?? null)) {
            return null;
        }

        foreach ($data['views'] as $slug => $view) {
            if (is_string($slug) && is_array($view)) {
                $views[$slug] = $view;
            }

            if (count($views) >= Config::MAX_VIEWS) {
                break;
            }
        }

        return $views;
    }
}
