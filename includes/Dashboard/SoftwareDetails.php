<?php

namespace RRZE\MsmNetwork\Dashboard;

defined('ABSPATH') || exit;

/**
 * Rows of the installed software of a partner for its inventory widget
 * (InventoryWidget): versions of WordPress, PHP and the database server,
 * and lists of themes, plugins and must-use plugins that open on request
 * (details element). Returns label => escaped markup. summary(): the same
 * with numbers instead of lists.
 */
final class SoftwareDetails {
    /** @return array<string, string> */
    public static function rows(array $software): array {
        return [
            __('WordPress', 'rrze-msm-network') => self::version($software['wordpress']),
            __('PHP', 'rrze-msm-network') => self::version($software['php']),
            __('Database', 'rrze-msm-network') => self::version($software['database']),
            __('Themes', 'rrze-msm-network') => self::details($software['themes'], [self::class, 'theme']),
            __('Plugins', 'rrze-msm-network') => self::details($software['plugins'], [self::class, 'plugin']),
            __('Must-use plugins', 'rrze-msm-network') => self::details($software['mu_plugins'], [self::class, 'plugin']),
        ];
    }

    /**
     * As rows(), but themes, plugins and must-use plugins only as numbers,
     * without the list (widget "Network overview", wish of the user,
     * 22.12.2026).
     *
     * @return array<string, string>
     */
    public static function summary(array $software): array {
        return [
            __('WordPress', 'rrze-msm-network') => self::version($software['wordpress']),
            __('PHP', 'rrze-msm-network') => self::version($software['php']),
            __('Database', 'rrze-msm-network') => self::version($software['database']),
            __('Themes', 'rrze-msm-network') => esc_html(number_format_i18n(count($software['themes']))),
            __('Plugins', 'rrze-msm-network') => esc_html(number_format_i18n(count($software['plugins']))),
            __('Must-use plugins', 'rrze-msm-network') => esc_html(number_format_i18n(count($software['mu_plugins']))),
        ];
    }

    private static function version(string $version): string {
        return $version !== '' ? esc_html($version) : esc_html__('not stated', 'rrze-msm-network');
    }

    /** Number of entries; the list opens on request. */
    private static function details(array $entries, callable $line): string {
        $html = '';
        $entry = [];

        if ($entries === []) {
            return esc_html__('none', 'rrze-msm-network');
        }

        $html = '<details class="rrze-msm-network-software"><summary>' . esc_html(sprintf(
            /* translators: %s: number of entries. */
            _n('%s entry', '%s entries', count($entries), 'rrze-msm-network'),
            number_format_i18n(count($entries))
        )) . '</summary><ul>';

        foreach ($entries as $entry) {
            $html .= '<li>' . $line($entry) . '</li>';
        }

        return $html . '</ul></details>';
    }

    /** Plugin or must-use plugin: name, version, activation, websites. */
    public static function plugin(array $entry): string {
        $notes = [];

        if ($entry['network'] ?? false) {
            $notes[] = __('active on the whole network', 'rrze-msm-network');
        }

        if (isset($entry['sites'])) {
            $notes[] = self::sites($entry['sites']);
        }

        return self::line($entry, $entry['file'], $notes);
    }

    /** Theme: name, version, parent theme, network enabling, websites. */
    public static function theme(array $entry): string {
        $notes = [];

        if ($entry['parent'] !== '') {
            /* translators: %s: directory of the parent theme. */
            $notes[] = sprintf(__('child theme of %s', 'rrze-msm-network'), $entry['parent']);
        }

        if ($entry['network']) {
            $notes[] = __('enabled for the network', 'rrze-msm-network');
        }

        if (isset($entry['sites'])) {
            $notes[] = self::sites($entry['sites']);
        }

        return self::line($entry, $entry['stylesheet'], $notes);
    }

    private static function sites(int $count): string {
        return sprintf(
            /* translators: %s: number of websites. */
            _n('used by %s website', 'used by %s websites', $count, 'rrze-msm-network'),
            number_format_i18n($count)
        );
    }

    /** Name (or the file) with version, notes after a dash, then the file. */
    private static function line(array $entry, string $id, array $notes): string {
        $name = $entry['name'] !== '' ? $entry['name'] : $id;
        $text = $entry['version'] !== '' ? $name . ' ' . $entry['version'] : $name;

        if ($notes !== []) {
            $text .= ' – ' . implode(', ', $notes);
        }

        return esc_html($text) . ' <code>' . esc_html($id) . '</code>';
    }
}
