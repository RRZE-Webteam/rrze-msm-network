<?php
/**
 * Test doubles of the MSM extension interface (same names and methods as in
 * rrze-multisite-manager/includes/Extension), for the standalone tests.
 * Include after bootstrap.php.
 */
declare(strict_types=1);

namespace RRZE\MultisiteManager\Extension;

interface SettingsTabInterface {
    public function getSlug(): string;
    public function getTitle(): string;
    public function renderFields(): string;
    public function save(array $input): bool;
    public function renderAdditional(): string;
}

interface SettingsTabSectionsInterface {
    public function getSections(): array;
    public function setSection(string $section): void;
}

interface WidgetInterface {
    public function getId(): string;
    public function getTitle(): string;
    public function getDescription(): string;
    public function getAvailableWidths(): array;
    public function getDefaultWidth(): string;
    public function render(): string;
}

final class Logger {
    public array $entries = [];

    public function info(string $message, array $context = []): void {
        $this->entries[] = ['info', $message, $context];
    }

    public function debug(string $message, array $context = []): void {
        $this->entries[] = ['debug', $message, $context];
    }

    public function warning(string $message, array $context = []): void {
        $this->entries[] = ['warning', $message, $context];
    }

    public function error(string $message, array $context = []): void {
        $this->entries[] = ['error', $message, $context];
    }

    public function audit(string $message, array $context = []): void {
        $this->entries[] = ['audit', $message, $context];
    }

    /** Entries with this message on $level (audit = always info channel). */
    public function count(string $message, string $level = 'audit'): int {
        $count = 0;
        $entry = [];

        foreach ($this->entries as $entry) {
            $count += $entry[0] === $level && $entry[1] === $message ? 1 : 0;
        }

        return $count;
    }

    /** Messages of all entries on $level. */
    public function messages(string $level): array {
        $messages = [];
        $entry = [];

        foreach ($this->entries as $entry) {
            if ($entry[0] === $level) {
                $messages[] = $entry[1];
            }
        }

        return $messages;
    }
}

/** Stored inventory of the MSM; $snapshot null before the first dashboard run. */
final class Inventory {
    public ?array $snapshot = null;
    /** @var array<string, int> websites per plugin file / stylesheet; empty before the first usage run */
    public array $pluginUsage = [];
    public array $themeUsage = [];

    public function getNetworkSnapshot(): ?array {
        return $this->snapshot;
    }

    /** Current website rows (interface 1.0), keyed by site ID. */
    public array $sites = [];

    public function getSites(): array {
        return $this->sites;
    }

    public function getPluginUsage(): array {
        return $this->pluginUsage;
    }

    public function getThemeUsage(): array {
        return $this->themeUsage;
    }

    /** Interface 1.4.0; $figures null before the first dashboard run. */
    public ?array $figures = null;

    public function getDashboardFigures(): ?array {
        return $this->figures;
    }
}

/**
 * Saved dashboard views of one simulated MSM (interface 1.3.0). replace()
 * keeps the previous views as backup like the MSM; $failReplace simulates
 * an option that cannot be written.
 */
final class Views {
    public array $saved = [];
    public ?array $backup = null;
    public int $backupTime = 0;
    public bool $failReplace = false;

    public function export(): array {
        return $this->saved;
    }

    public function replace(array $views): bool {
        if ($this->failReplace) {
            return false;
        }

        $this->backup = $this->saved;
        $this->backupTime = time();
        $this->saved = $views;

        return true;
    }

    public function getBackupTime(): int {
        return $this->backup !== null ? $this->backupTime : 0;
    }

    public function restoreBackup(): bool {
        if ($this->backup === null) {
            return false;
        }

        $this->saved = $this->backup;
        $this->backup = null;

        return true;
    }
}

/** Locks of one simulated database; a held key cannot be taken again. */
final class Api {
    public array $locks = [];

    public function getMenuSlug(): string {
        return 'rrze-multisite-manager-dashboard';
    }

    /** Interface 1.12.0; the host differs from the real one so tests see the MSM built it. */
    public function getDashboardViewUrl(string $view, string $widgetId = ''): string {
        return 'https://a.example/wp-admin/admin.php?page=rrze-multisite-manager-dashboard&view=' . $view . ($widgetId !== '' ? '#rrze-msm-widget-' . $widgetId : '');
    }

    public function getStatusKeyClasses(): array {
        return ['active_public' => 'rrze-msm-status-active', 'dns_missing' => 'rrze-msm-status-dns-missing'];
    }

    public function getSiteStatusColors(): array {
        return ['active_public' => '#43A047', 'active_private' => '#039BE5', 'archived' => '#A15C00', 'blocked' => '#9F1239', 'deleted' => '#7F1D1D'];
    }

    public function getStorageColors(): array {
        return ['filesystem' => ['light' => '#4394e5', 'dark' => '#4394e5'], 'database' => ['light' => '#63993d', 'dark' => '#63993d']];
    }

    public function getPluginDetailsUrl(string $pluginFile): string {
        return 'https://a.example/wp-admin/admin.php?page=rrze-multisite-manager-plugin-details&plugin=' . rawurlencode($pluginFile);
    }

    public function getThemeDetailsUrl(string $stylesheet): string {
        return 'https://a.example/wp-admin/admin.php?page=rrze-multisite-manager-theme-details&theme=' . rawurlencode($stylesheet);
    }

    /** Arguments of the last renderFilterTable() call (interface 1.9.0). */
    public array $filterTable = [];

    public function renderFilterTable(array $columns, array $rows, array $args = []): string {
        $this->filterTable = ['columns' => $columns, 'rows' => $rows, 'args' => $args];

        return $rows === [] ? '' : '<filter-table>';
    }

    /** Arguments of the last renderPieChart() call (interface 1.8.0). */
    public array $pie = [];

    public function renderPieChart(array $items, string $emptyMessage, bool $websiteCounts = false): string {
        $this->pie = ['items' => $items, 'empty_message' => $emptyMessage, 'website_counts' => $websiteCounts];

        return '<pie-chart>';
    }

    /** Arguments of the last renderStackedBars() call; the MSM draws and escapes. */
    public array $stacked = [];

    public function renderStackedBars(array $rows, array $series, string $label): string {
        $this->stacked = ['rows' => $rows, 'series' => $series, 'label' => $label];

        return $rows === [] ? '' : '<stacked-bars>';
    }

    /** Arguments of the last renderSegmentedBars() call; the MSM draws and escapes. */
    public array $segmented = [];

    public function renderSegmentedBars(array $rows, array $legend, string $label): string {
        $this->segmented = ['rows' => $rows, 'legend' => $legend, 'label' => $label];

        return $rows === [] ? '' : '<segmented-bars>';
    }

    public function getSettingsTabUrl(string $tab, string $section = ''): string {
        return 'https://a.example/wp-admin/admin.php?page=rrze-multisite-manager-settings&tab=' . $tab . ($section !== '' ? '&extension_section=' . $section : '');
    }

    public function acquireLock(string $key): string {
        if (isset($this->locks[$key])) {
            return '';
        }

        $this->locks[$key] = bin2hex(random_bytes(8));

        return $this->locks[$key];
    }

    public function releaseLock(string $key, string $token): bool {
        if (($this->locks[$key] ?? '') !== $token) {
            return false;
        }

        unset($this->locks[$key]);

        return true;
    }
}
