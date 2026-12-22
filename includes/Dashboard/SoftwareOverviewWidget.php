<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\Api;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widgets "Network plugin overview" and "Network theme overview"
 * (renamed 0.1.10-2; wish of the user,
 * 22.12.2026): every plugin (by file) or theme (by stylesheet) that a
 * multisite reported, one row each, sorted by name; one column per
 * multisite (NetworkInventory) with the version it reported, empty if it
 * does not have it. Must-use plugins are not part of the plugin overview.
 * Multisites without a software list (partners before 0.1.7-1) get no
 * column and are named below. The table is the one of the MSM widget
 * "Plugin overview" (Api::renderFilterTable(), interface 1.9.0, since
 * 0.1.9-6): filter by name, rows per page with the default of the MSM
 * setting, pagination; done by the MSM script, without it all rows. Names
 * of plugins and themes installed here link to their MSM details page
 * (interface 1.10.0, since 0.1.9-7).
 */
final class SoftwareOverviewWidget implements WidgetInterface {
    public const PLUGINS = 'plugins';
    public const THEMES = 'themes';

    private NetworkInventory $inventory;
    private Api $api;
    private string $kind;

    /** $kind: self::PLUGINS or self::THEMES. */
    public function __construct(NetworkInventory $inventory, Api $api, string $kind) {
        $this->inventory = $inventory;
        $this->api = $api;
        $this->kind = $kind === self::THEMES ? self::THEMES : self::PLUGINS;
    }

    public function getId(): string {
        return $this->kind === self::THEMES ? Config::WIDGET_THEME_OVERVIEW : Config::WIDGET_PLUGIN_OVERVIEW;
    }

    public function getTitle(): string {
        return $this->kind === self::THEMES ? __('Network theme overview', 'rrze-msm-network') : __('Network plugin overview', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return $this->kind === self::THEMES
            ? __('All themes installed on this multisite or a partner multisite, with the version each multisite reported. An empty cell: the multisite does not have the theme.', 'rrze-msm-network')
            : __('All plugins installed on this multisite or a partner multisite, with the version each multisite reported. An empty cell: the multisite does not have the plugin. Must-use plugins are not listed.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half'];
    }

    public function getDefaultWidth(): string {
        return 'half';
    }

    public function render(): string {
        $columns = [];
        $missing = [];
        $column = [];
        $rows = [];
        $html = '';

        if (!PartnerList::canSeeDetails()) {
            return '<p>' . esc_html__('Only super admins can see the partners of this multisite.', 'rrze-msm-network') . '</p>';
        }

        foreach ($this->inventory->columns() as $column) {
            if (is_array($column['data']['software'] ?? null)) {
                $columns[] = $column;
            } else {
                $missing[] = $column['name'];
            }
        }

        $rows = $this->rows($columns);

        if ($rows === []) {
            return PartnerList::notice($this->kind === self::THEMES ? __('No multisite reported any theme yet.', 'rrze-msm-network') : __('No multisite reported any plugin yet.', 'rrze-msm-network'), 'info') . self::missing($missing);
        }

        $html = $this->api->renderFilterTable($this->header($columns), $this->tableRows($rows, self::ownIndex($columns)), $this->tableArgs());

        return '<div class="rrze-msm-network-scroll">' . $html . '</div><p class="rrze-msm-widget-footnote">' . esc_html($this->count(count($rows))) . '</p>' . self::missing($missing);
    }

    /**
     * One row per plugin file or stylesheet, sorted by name; name of the
     * first multisite that reported one, else the file or stylesheet.
     *
     * @return list<array{id: string, name: string, versions: list<string|null>}> versions per column; null: not installed
     */
    private function rows(array $columns): array {
        $rows = [];
        $index = 0;
        $column = [];
        $entry = [];
        $id = '';
        $idKey = $this->kind === self::THEMES ? 'stylesheet' : 'file';

        foreach ($columns as $index => $column) {
            foreach ((array)$column['data']['software'][$this->kind] as $entry) {
                $id = (string)$entry[$idKey];

                if (!isset($rows[$id])) {
                    $rows[$id] = ['id' => $id, 'name' => '', 'versions' => array_fill(0, count($columns), null)];
                }

                if ($rows[$id]['name'] === '' && (string)$entry['name'] !== '') {
                    $rows[$id]['name'] = (string)$entry['name'];
                }

                $rows[$id]['versions'][$index] = (string)$entry['version'];
            }
        }

        foreach ($rows as $id => $entry) {
            $rows[$id]['name'] = $entry['name'] !== '' ? $entry['name'] : (string)$id;
        }

        $rows = array_values($rows);
        usort($rows, [self::class, 'compare']);

        return $rows;
    }

    public static function compare(array $first, array $second): int {
        $order = strnatcasecmp($first['name'], $second['name']);

        return $order !== 0 ? $order : strcmp($first['id'], $second['id']);
    }

    private function count(int $count): string {
        return $this->kind === self::THEMES
            ? sprintf(
                /* translators: %s: number of themes. */
                _n('%s theme in the network.', '%s themes in the network.', $count, 'rrze-msm-network'),
                number_format_i18n($count)
            )
            : sprintf(
                /* translators: %s: number of plugins. */
                _n('%s plugin in the network.', '%s plugins in the network.', $count, 'rrze-msm-network'),
                number_format_i18n($count)
            );
    }

    /**
     * Column labels: name, version status (header empty, label only for
     * screen readers; wish of the user, 22.12.2026), then one per multisite.
     */
    private function header(array $columns): array {
        $header = [__('Name', 'rrze-msm-network'), ['label' => __('Version status', 'rrze-msm-network'), 'hidden' => true]];
        $column = [];

        foreach ($columns as $column) {
            $header[] = $column['name'];
        }

        return $header;
    }

    /**
     * Rows for the MSM table: name to filter, then the version per multisite.
     * Installed here: the name links to the MSM page "Plugin details" or
     * "Theme details" (wish of the user, 22.12.2026); otherwise no link,
     * because that page reads the local plugin or theme.
     */
    private function tableRows(array $rows, ?int $ownIndex): array {
        $result = [];
        $row = [];
        $cells = [];
        $version = null;
        $entry = [];

        foreach ($rows as $row) {
            $cells = [$row['name'], self::status($row['versions'])];

            foreach ($row['versions'] as $version) {
                $cells[] = $version === null ? '' : ($version !== '' ? $version : __('no version', 'rrze-msm-network'));
            }

            $entry = ['name' => $row['name'], 'cells' => $cells];

            if ($ownIndex !== null && $row['versions'][$ownIndex] !== null) {
                $entry['url'] = $this->kind === self::THEMES ? $this->api->getThemeDetailsUrl($row['id']) : $this->api->getPluginDetailsUrl($row['id']);
            }

            $result[] = $entry;
        }

        return $result;
    }

    /**
     * Status icon of the versions (design system StatusIndicator, wish of
     * the user, 22.12.2026): tick in green if all multisites that report a
     * version report the same; "!" in red if they differ; "?" in yellow if
     * none reports a version. Multisites without the entry or without a
     * version are left out of the comparison.
     */
    private static function status(array $versions): array {
        $reported = array_unique(array_filter($versions, [self::class, 'isVersion']));

        if ($reported === []) {
            return ['status' => 'unknown', 'label' => __('No version reported', 'rrze-msm-network'), 'color' => 'warning'];
        }

        return count($reported) === 1
            ? ['status' => 'ok', 'label' => __('Same version everywhere', 'rrze-msm-network')]
            : ['status' => 'critical', 'label' => __('Different versions', 'rrze-msm-network')];
    }

    private static function isVersion(?string $version): bool {
        return $version !== null && $version !== '';
    }

    /** Column of this multisite; null if it has no software list. */
    private static function ownIndex(array $columns): ?int {
        $index = 0;
        $column = [];

        foreach ($columns as $index => $column) {
            if ($column['own']) {
                return $index;
            }
        }

        return null;
    }

    private function tableArgs(): array {
        return $this->kind === self::THEMES
            ? ['table_id' => 'msm-network-themes', 'filter_label' => __('Filter themes:', 'rrze-msm-network'), 'filter_placeholder' => __('Search by theme name', 'rrze-msm-network')]
            : ['table_id' => 'msm-network-plugins', 'filter_label' => __('Filter plugins:', 'rrze-msm-network'), 'filter_placeholder' => __('Search by plugin name', 'rrze-msm-network')];
    }

    /** Multisites without a software list; "" if none. */
    private static function missing(array $names): string {
        if ($names === []) {
            return '';
        }

        return '<p class="rrze-msm-widget-footnote">' . esc_html(sprintf(
            /* translators: %s: list of names of multisites. */
            __('No software list yet from: %s.', 'rrze-msm-network'),
            implode(', ', $names)
        )) . '</p>';
    }
}
