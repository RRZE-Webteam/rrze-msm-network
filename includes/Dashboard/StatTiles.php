<?php

namespace RRZE\MsmNetwork\Dashboard;


defined('ABSPATH') || exit;

/**
 * Markup shared by the widgets "Network statistics" and "Network website
 * status": stat tiles as the MSM documents them (extension interface 1.4.0,
 * rrze-msm-stat-*), and the footnote that says which multisites are in the
 * sum.
 */
final class StatTiles {
    /**
     * @param list<array{label: string, value: string, detail?: string, key_class?: string}> $tiles
     *   value already formatted; everything is escaped here.
     */
    public static function render(array $tiles): string {
        $html = '';
        $tile = [];

        foreach ($tiles as $tile) {
            $html .= '<li class="rrze-msm-stat-tile"><span class="rrze-msm-stat-label">'
                . (($tile['key_class'] ?? '') !== '' ? '<span class="rrze-msm-stat-key ' . esc_attr($tile['key_class']) . '" aria-hidden="true"></span>' : '')
                . esc_html($tile['label']) . '</span>'
                . '<span class="rrze-msm-stat-value">' . esc_html($tile['value']) . '</span>'
                . (($tile['detail'] ?? '') !== '' ? '<span class="rrze-msm-stat-detail">' . esc_html($tile['detail']) . '</span>' : '')
                . '</li>';
        }

        return $html === '' ? '' : '<ul class="rrze-msm-stat-tiles">' . $html . '</ul>';
    }

    /** Which multisites the sum contains and which are missing. */
    public static function footnote(array $totals): string {
        $text = sprintf(
            /* translators: 1: number of multisites in the sum, 2: number of partners among them. */
            _n('Sum of %1$s multisite (partners: %2$s).', 'Sum of %1$s multisites (partners: %2$s).', $totals['included'], 'rrze-msm-network'),
            number_format_i18n($totals['included']),
            number_format_i18n($totals['partners'])
        );

        return self::note(trim($text . ' ' . self::missing($totals)));
    }

    /** Footnote without the sum: only multisites without figures ("" if none). */
    public static function missingFootnote(array $totals): string {
        return self::note(self::missing($totals));
    }

    private static function missing(array $totals): string {
        if ($totals['missing'] === []) {
            return '';
        }

        return sprintf(
            /* translators: %s: list of multisite names. */
            __('No figures yet from: %s (no dashboard run there yet, or an older version of the network plugin).', 'rrze-msm-network'),
            implode(', ', $totals['missing'])
        );
    }

    /**
     * No link "Manage partners" in the network widgets (wish of the user,
     * 22.12.2026); it stays in "Network multisites" and "Partner: name".
     */
    private static function note(string $text): string {
        return $text === '' ? '' : '<p class="rrze-msm-widget-footnote">' . esc_html($text) . '</p>';
    }

    public static function number(?int $value): string {
        return $value === null ? __('not measured', 'rrze-msm-network') : number_format_i18n($value);
    }
}
