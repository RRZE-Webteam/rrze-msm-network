<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\Api;

defined('ABSPATH') || exit;

/**
 * Address of the dashboard view "Network" of the MSM, where the inventory
 * widgets of the partners are. The dashboard is the MSM main menu page
 * (Api::getMenuSlug()); the view is chosen with the query parameter
 * "view". That parameter is not part of the documented extension interface
 * (MSM ViewManager::getCurrentView(), checked 22.12.2026); an unknown view
 * shows the default view of the MSM.
 */
final class NetworkViewLink {
    private Api $api;

    public function __construct(Api $api) {
        $this->api = $api;
    }

    /** Not escaped. */
    public function url(): string {
        return add_query_arg(['page' => $this->api->getMenuSlug(), 'view' => Config::VIEW_SLUG], admin_url('admin.php'));
    }
}
