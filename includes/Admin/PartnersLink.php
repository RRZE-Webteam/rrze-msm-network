<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\Api;

defined('ABSPATH') || exit;

/**
 * Address of the section "Partners" of the tab "Network", from the MSM
 * (Api::getSettingsTabUrl(), interface 1.1.0): redirect target of the
 * partner actions and link of the dashboard widgets.
 */
final class PartnersLink {
    private Api $api;

    public function __construct(Api $api) {
        $this->api = $api;
    }

    /** Not escaped. */
    public function url(): string {
        return $this->api->getSettingsTabUrl(Config::SETTINGS_TAB_SLUG, Config::SECTION_PARTNERS);
    }
}
