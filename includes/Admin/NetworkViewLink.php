<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\Api;

defined('ABSPATH') || exit;

/**
 * Address of the dashboard view "Network" of the MSM, where the inventory
 * widgets of the partners are; from the MSM (Api::getDashboardViewUrl(),
 * interface 1.12.0, since 0.1.11-2). Until then the plugin built it with
 * the undocumented query parameter "view".
 */
final class NetworkViewLink {
    private Api $api;

    public function __construct(Api $api) {
        $this->api = $api;
    }

    /** Not escaped; with $widgetId a jump to that widget of the view. */
    public function url(string $widgetId = ''): string {
        return $this->api->getDashboardViewUrl(Config::VIEW_SLUG, $widgetId);
    }
}
