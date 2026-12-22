<?php

namespace RRZE\MsmNetwork\Network;

use RRZE\MsmNetwork\Config;

defined('ABSPATH') || exit;

/**
 * Reads, never writes, the REST restriction of the plugin RRZE Settings.
 * Requests of partners carry no WordPress login; while the "General
 * Restriction" of RRZE Settings is on, they are refused with HTTP 403 unless
 * an entry under "Allowed Namespaces and Routes" covers the namespace of this
 * plugin. The check follows RRZE\Settings\RestAPI\API::isRestwhite(): an
 * entry covers the route itself and its subroutes, case-sensitive.
 * IP exceptions of RRZE Settings are not evaluated (see doc/pairing.md).
 */
final class RrzeSettingsRest {
    /** True if RRZE Settings is active on this site. */
    public static function isActive(): bool {
        return class_exists(Config::RRZE_SETTINGS_REST_CLASS);
    }

    /** True if RRZE Settings is active and refuses requests of partners. */
    public static function blocksNamespace(): bool {
        $rest = [];

        if (!self::isActive()) {
            return false;
        }

        $rest = self::restOptions();

        if (empty($rest['disabled'])) {
            return false;
        }

        return !self::covers(is_array($rest['restwhite'] ?? null) ? $rest['restwhite'] : []);
    }

    /** True if one of the entries allows every route of this plugin. */
    public static function covers(array $entries): bool {
        $namespace = self::namespacePath();
        $entry = null;

        foreach ($entries as $entry) {
            if (!is_string($entry)) {
                continue;
            }

            $entry = '/' . trim(trim($entry), '/');

            if ($entry === '/') {
                continue;
            }

            if ($namespace === $entry || str_starts_with($namespace, $entry . '/')) {
                return true;
            }
        }

        return false;
    }

    /** Entry to add in RRZE Settings, e.g. /rrze-msm-network/v1. */
    public static function namespacePath(): string {
        return '/' . Config::REST_NAMESPACE;
    }

    /** Address of the REST API settings of RRZE Settings (network admin). */
    public static function settingsUrl(): string {
        return network_admin_url('admin.php?page=' . Config::RRZE_SETTINGS_REST_PAGE) . '#' . Config::RRZE_SETTINGS_REST_ANCHOR;
    }

    /** The "rest" part of the network option of RRZE Settings. */
    private static function restOptions(): array {
        $options = get_site_option(Config::RRZE_SETTINGS_OPTION, []);

        return is_array($options) && is_array($options['rest'] ?? null) ? $options['rest'] : [];
    }
}
