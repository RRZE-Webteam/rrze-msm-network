<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Inventory\InventorySource;
use RRZE\MultisiteManager\Extension\Api;
use RRZE\MultisiteManager\Extension\Inventory;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget "Network storage" (wish of the user, 22.12.2026): one
 * stacked bar per multisite (design system StackedBarChart, drawn by the MSM
 * through Api::renderStackedBars(), since 0.1.9-4)
 * with the storage used, split into the uploads and the database. Only
 * values WordPress counts itself (decision of the user, 22.12.2026: large
 * networks have no storage analysis of the MSM for all websites). Own
 * values from the network row of the MSM metric history, partner values
 * from their last inventory (partners before 0.1.9-2 may send the file
 * value of the storage analysis instead of the uploads). Colours of file
 * system and database from Api::getStorageColors().
 */
final class NetworkStorageWidget implements WidgetInterface {
    private Inventory $inventory;
    /** @var list<array{0: array, 1: array}> partner record and inventory entry */
    private array $partners;
    private Api $api;
    private string $ownName;
    private string $ownUrl;

    public function __construct(Inventory $inventory, array $partners, Api $api, string $ownName, string $ownUrl) {
        $this->inventory = $inventory;
        $this->partners = $partners;
        $this->api = $api;
        $this->ownName = $ownName;
        $this->ownUrl = $ownUrl;
    }

    public function getId(): string {
        return Config::WIDGET_NETWORK_STORAGE;
    }

    public function getTitle(): string {
        return __('Network storage', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return __('Storage used by this multisite and every partner multisite as WordPress counts it: uploads of all websites and the database. Partner values are those of the last inventory retrieval.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half', 'third'];
    }

    public function getDefaultWidth(): string {
        return 'half';
    }

    public function render(): string {
        $sources = [];
        $pair = [];
        $rows = [];
        $row = null;
        $missing = [];
        $colors = [];
        $source = [];

        if (!PartnerList::canSeeDetails()) {
            return '<p>' . esc_html__('Only super admins can see the partners of this multisite.', 'rrze-msm-network') . '</p>';
        }

        $sources[] = [
            'name' => $this->ownName,
            'url' => $this->ownUrl,
            'missing_name' => __('this multisite', 'rrze-msm-network'),
            'storage' => InventorySource::storage($this->inventory->getNetworkSnapshot() ?? [], $this->inventory->getSites()),
        ];

        foreach ($this->partners as $pair) {
            $sources[] = [
                'name' => PartnerList::name($pair[0]),
                'url' => (string)($pair[0]['url'] ?? ''),
                'missing_name' => PartnerList::name($pair[0]),
                'storage' => (array)($pair[1]['data'] ?? []),
            ];
        }

        $colors = $this->api->getStorageColors();

        foreach ($sources as $source) {
            $row = $this->row($source);

            if ($row === null) {
                $missing[] = $source['missing_name'];
                continue;
            }

            $rows[] = $row;
        }

        if ($rows === []) {
            return PartnerList::notice(__('There are no storage values yet. They appear after the first dashboard run of the Multisite Manager.', 'rrze-msm-network'), 'info')
                . self::footnote($missing);
        }

        return $this->api->renderStackedBars(NetworkBarRows::sort($rows), [
            ['key' => 'uploads', 'label' => __('Uploads', 'rrze-msm-network'), 'color' => (string)($colors['filesystem']['light'] ?? ''), 'color_dark' => (string)($colors['filesystem']['dark'] ?? '')],
            ['key' => 'database', 'label' => __('Database', 'rrze-msm-network'), 'color' => (string)($colors['database']['light'] ?? ''), 'color_dark' => (string)($colors['database']['dark'] ?? '')],
        ], $this->getTitle()) . self::footnote($missing);
    }

    /** Bar of one multisite; null without any storage value. */
    private function row(array $source): ?array {
        $uploads = $source['storage']['uploads_bytes'] ?? null;
        $database = $source['storage']['database_bytes'] ?? null;
        $total = (is_int($uploads) ? $uploads : 0) + (is_int($database) ? $database : 0);

        if (!is_int($uploads) && !is_int($database)) {
            return null;
        }

        return [
            'label' => $source['name'],
            'url' => NetworkBarRows::dashboardUrl($source['url']),
            'total' => $total,
            'total_label' => size_format($total),
            'values' => [
                'uploads' => self::value($uploads),
                'database' => self::value($database),
            ],
        ];
    }

    /** Value of one part; unknown: null (not drawn, "–" in the table). */
    private static function value(mixed $bytes): array {
        return is_int($bytes) ? ['value' => $bytes, 'label' => size_format($bytes)] : ['value' => null, 'label' => ''];
    }

    /** Multisites without storage values; "" if none. */
    private static function footnote(array $missing): string {
        if ($missing === []) {
            return '';
        }

        return '<p class="rrze-msm-widget-footnote">' . esc_html(sprintf(
            /* translators: %s: list of multisite names. */
            __('No storage values yet from: %s.', 'rrze-msm-network'),
            implode(', ', $missing)
        )) . '</p>';
    }
}
