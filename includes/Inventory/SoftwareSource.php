<?php

namespace RRZE\MsmNetwork\Inventory;

use RRZE\MultisiteManager\Extension\Inventory;

defined('ABSPATH') || exit;

/**
 * Installed software of this network for partners (field "software" of
 * GET /inventory): versions of WordPress, PHP and the database server;
 * plugins with version, network-wide activation and number of websites
 * using them; themes with version, parent theme, network-wide enabling and
 * number of websites; must-use plugins. The numbers of websites come from
 * the plugin and theme usage index of the MSM (null before its first
 * complete run). Sorted by file or stylesheet; the receiver checks
 * everything again (SoftwareAnswer).
 */
final class SoftwareSource {
    private Inventory $inventory;
    private SoftwareReader $reader;

    public function __construct(Inventory $inventory, SoftwareReader $reader) {
        $this->inventory = $inventory;
        $this->reader = $reader;
    }

    public function build(): array {
        return [
            'wordpress' => $this->reader->wordpress(),
            'php' => $this->reader->php(),
            'database' => $this->reader->database(),
            'plugins' => $this->plugins(),
            'themes' => $this->themes(),
            'mu_plugins' => $this->muPlugins(),
        ];
    }

    private function plugins(): array {
        $network = array_fill_keys($this->reader->networkPlugins(), true);
        $usage = $this->inventory->getPluginUsage();
        $items = self::sorted($this->reader->plugins());
        $list = [];
        $file = '';
        $item = [];

        foreach ($items as $file => $item) {
            $list[] = [
                'file' => (string)$file,
                'name' => $item['name'],
                'version' => $item['version'],
                'network' => isset($network[$file]),
                'sites' => self::sites($usage, (string)$file),
            ];
        }

        return $list;
    }

    private function themes(): array {
        $usage = $this->inventory->getThemeUsage();
        $items = self::sorted($this->reader->themes());
        $list = [];
        $stylesheet = '';
        $item = [];

        foreach ($items as $stylesheet => $item) {
            $list[] = [
                'stylesheet' => (string)$stylesheet,
                'name' => $item['name'],
                'version' => $item['version'],
                'parent' => $item['parent'],
                'network' => $item['network'],
                'sites' => self::sites($usage, (string)$stylesheet),
            ];
        }

        return $list;
    }

    private function muPlugins(): array {
        $items = self::sorted($this->reader->muPlugins());
        $list = [];
        $file = '';
        $item = [];

        foreach ($items as $file => $item) {
            $list[] = ['file' => (string)$file, 'name' => $item['name'], 'version' => $item['version']];
        }

        return $list;
    }

    /** Websites using it; null while the usage index of the MSM is empty. */
    private static function sites(array $usage, string $key): ?int {
        return $usage === [] ? null : (int)($usage[$key] ?? 0);
    }

    private static function sorted(array $items): array {
        ksort($items, SORT_STRING);

        return $items;
    }
}
