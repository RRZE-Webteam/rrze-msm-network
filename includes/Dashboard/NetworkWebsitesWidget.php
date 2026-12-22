<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\Api;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget "Network websites" (wish of the user, 22.12.2026): one
 * segmented bar (design system SegmentedBar, drawn by the MSM through
 * Api::renderSegmentedBars()) per multisite with figures, named after the
 * network, split into the website states. Only the WordPress states
 * (active and public, active without search engines, archived, blocked,
 * marked for deletion): each website has exactly one of them, so the
 * segments add up to the websites of the multisite. The operational states
 * are a second, independent split and would count websites twice.
 * Bars longest first; colours of the MSM (Api::getSiteStatusColors()).
 * The name links to the MSM dashboard on the main site of that network
 * (wish of the user, 22.12.2026; Config::PARTNER_DASHBOARD_PATH).
 */
final class NetworkWebsitesWidget implements WidgetInterface {
    /** WordPress states in the order of the MSM widget "Status der Websites". */
    private const STATES = ['active_public', 'active_private', 'archived', 'blocked', 'deleted'];

    private NetworkTotals $totals;
    private Api $api;
    private string $ownName;
    private string $ownUrl;

    public function __construct(NetworkTotals $totals, Api $api, string $ownName, string $ownUrl) {
        $this->totals = $totals;
        $this->api = $api;
        $this->ownName = $ownName;
        $this->ownUrl = $ownUrl;
    }

    public function getId(): string {
        return Config::WIDGET_NETWORK_WEBSITES;
    }

    public function getTitle(): string {
        return __('Network websites', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return __('Websites of this multisite and of every partner multisite, split by their status. Partner values are those of the last inventory retrieval.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half', 'third'];
    }

    public function getDefaultWidth(): string {
        return 'half';
    }

    public function render(): string {
        $rows = [];
        $labels = [];
        $colors = [];
        $used = [];
        $legend = [];
        $key = '';

        if (!PartnerList::canSeeDetails()) {
            return '<p>' . esc_html__('Only super admins can see the partners of this multisite.', 'rrze-msm-network') . '</p>';
        }

        $labels = array_intersect_key(NetworkSiteStatusWidget::labels(), array_flip(self::STATES));
        $colors = $this->api->getSiteStatusColors();
        $rows = $this->rows($labels, $colors, $used);

        if ($rows === []) {
            return PartnerList::notice(__('There are no figures yet. They appear after the first dashboard run of the Multisite Manager.', 'rrze-msm-network'), 'info')
                . StatTiles::missingFootnote($this->totals->totals());
        }

        foreach (self::STATES as $key) {
            if (isset($used[$key])) {
                $legend[] = ['label' => $labels[$key], 'color' => (string)($colors[$key] ?? ''), 'color_dark' => (string)($colors[$key] ?? '')];
            }
        }

        return $this->api->renderSegmentedBars($rows, $legend, $this->getTitle())
            . StatTiles::missingFootnote($this->totals->totals());
    }

    /**
     * One row per multisite with websites; $used collects the states shown.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $labels, array $colors, array &$used): array {
        $rows = [];
        $multisite = [];
        $parts = [];
        $spoken = [];
        $total = 0;
        $largest = 0;
        $name = '';
        $url = '';
        $key = '';
        $count = 0;
        $index = 0;

        foreach ($this->totals->multisites() as $multisite) {
            $parts = [];
            $spoken = [];
            $total = 0;
            $name = $multisite['own'] ? $this->ownName : $multisite['name'];
            $url = $multisite['own'] ? $this->ownUrl : $multisite['url'];

            foreach (self::STATES as $key) {
                $count = (int)($multisite['figures']['site_status'][$key] ?? 0);

                if ($count <= 0) {
                    continue;
                }

                $used[$key] = true;
                $total += $count;
                $spoken[] = sprintf('%1$s %2$s', $labels[$key], number_format_i18n($count));
                $parts[] = [
                    'value' => $count,
                    'color' => (string)($colors[$key] ?? ''),
                    'color_dark' => (string)($colors[$key] ?? ''),
                    /* translators: 1: website status, 2: number of websites. */
                    'title' => sprintf(__('%1$s: %2$s', 'rrze-msm-network'), $labels[$key], number_format_i18n($count)),
                ];
            }

            if ($total > 0) {
                $rows[] = [
                    'label' => $name,
                    'url' => self::dashboardUrl($url),
                    'total' => $total,
                    'value_label' => number_format_i18n($total),
                    'aria_label' => sprintf(
                        /* translators: 1: name of the network, 2: number of websites, 3: list of states with their numbers. */
                        _n('%1$s: %2$s website (%3$s)', '%1$s: %2$s websites (%3$s)', $total, 'rrze-msm-network'),
                        $name,
                        number_format_i18n($total),
                        implode(', ', $spoken)
                    ),
                    'parts' => $parts,
                ];
                $largest = max($largest, $total);
            }
        }

        usort($rows, [self::class, 'compare']);

        foreach ($rows as $index => $multisite) {
            $rows[$index]['share'] = $multisite['total'] / $largest;
            unset($rows[$index]['total']);
        }

        return $rows;
    }

    /** MSM dashboard on the main site of a network; "" without a valid URL. */
    private static function dashboardUrl(string $url): string {
        $scheme = strtolower((string)wp_parse_url($url, PHP_URL_SCHEME));

        if ($scheme !== 'https' && $scheme !== 'http') {
            return '';
        }

        return rtrim($url, '/') . '/' . Config::PARTNER_DASHBOARD_PATH;
    }

    /** Most websites first, then by name. */
    private static function compare(array $a, array $b): int {
        return [$b['total'], $a['label']] <=> [$a['total'], $b['label']];
    }
}
