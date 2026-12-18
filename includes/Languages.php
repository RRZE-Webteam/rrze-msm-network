<?php

namespace RRZE\MsmNetwork;

defined('ABSPATH') || exit;

/**
 * Finds the bundled translation catalog for a locale. WordPress loads
 * exactly the catalog of the locale; a site or user in "Deutsch (Sie)"
 * (de_DE_formal) would see English texts while only de_DE is shipped. This
 * class falls back to the catalog of Config::FALLBACK_LOCALES for the
 * language (the part of the locale before "_").
 */
final class Languages {
    /**
     * Path of the catalog to load, "" if none is bundled for the locale or
     * its fallback.
     */
    public static function findMofile(string $directory, string $domain, string $locale): string {
        $candidates = [$locale];
        $language = strtolower((string)strtok($locale, '_'));
        $candidate = '';
        $file = '';

        if (isset(Config::FALLBACK_LOCALES[$language]) && Config::FALLBACK_LOCALES[$language] !== $locale) {
            $candidates[] = Config::FALLBACK_LOCALES[$language];
        }

        foreach ($candidates as $candidate) {
            if (preg_match('/^[A-Za-z]{2,3}(_[A-Za-z0-9]+)*$/', $candidate) !== 1) {
                continue;
            }

            $file = rtrim($directory, '/') . '/' . $domain . '-' . $candidate . '.mo';

            if (is_readable($file)) {
                return $file;
            }
        }

        return '';
    }
}
