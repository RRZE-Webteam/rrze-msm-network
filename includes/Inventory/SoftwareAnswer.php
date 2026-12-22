<?php

namespace RRZE\MsmNetwork\Inventory;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Pairing\Protocol;

defined('ABSPATH') || exit;

/**
 * Checks the field "software" of a partner answer to GET /inventory
 * (SoftwareSource). Nothing is trusted: versions only of the characters of
 * version numbers (otherwise ""), plugin files and stylesheets only as
 * paths of WordPress (otherwise the entry is dropped), names cleaned like
 * partner names, numbers of websites integers of at least 0 or null,
 * duplicates dropped, at most Config::MAX_SOFTWARE_ENTRIES per list.
 * null if the partner sent no software (versions before 0.1.7-1).
 */
final class SoftwareAnswer {
    private const VERSION_PATTERN = '/^[A-Za-z0-9.+_~\-]{1,100}$/';
    private const FILE_PATTERN = '/^[A-Za-z0-9._\- ]{1,100}(\/[A-Za-z0-9._\- ]{1,100})?\.php$/';
    private const STYLESHEET_PATTERN = '/^[A-Za-z0-9._\-]{1,100}(\/[A-Za-z0-9._\-]{1,100})?$/';

    public static function parse(mixed $software): ?array {
        if (!is_array($software)) {
            return null;
        }

        return [
            'wordpress' => self::version($software['wordpress'] ?? null),
            'php' => self::version($software['php'] ?? null),
            'database' => self::version($software['database'] ?? null),
            'plugins' => self::entries($software['plugins'] ?? null, 'file', self::FILE_PATTERN),
            'themes' => self::entries($software['themes'] ?? null, 'stylesheet', self::STYLESHEET_PATTERN),
            'mu_plugins' => self::entries($software['mu_plugins'] ?? null, 'file', self::FILE_PATTERN),
        ];
    }

    public static function version(mixed $value): string {
        return is_string($value) && preg_match(self::VERSION_PATTERN, $value) === 1 ? $value : '';
    }

    /** @return list<array<string, string|bool|int|null>> */
    private static function entries(mixed $items, string $key, string $pattern): array {
        $list = [];
        $item = null;
        $id = '';

        if (!is_array($items)) {
            return [];
        }

        foreach ($items as $item) {
            $id = is_array($item) && is_string($item[$key] ?? null) ? $item[$key] : '';

            if (preg_match($pattern, $id) !== 1 || str_contains($id, '..') || isset($list[$id])) {
                continue;
            }

            $list[$id] = self::entry($item, $key, $id);

            if (count($list) >= Config::MAX_SOFTWARE_ENTRIES) {
                break;
            }
        }

        return array_values($list);
    }

    private static function entry(array $item, string $key, string $id): array {
        $entry = [
            $key => $id,
            'name' => Protocol::cleanName($item['name'] ?? null),
            'version' => self::version($item['version'] ?? null),
        ];

        if ($key === 'stylesheet') {
            $parent = is_string($item['parent'] ?? null) ? $item['parent'] : '';
            $entry['parent'] = preg_match(self::STYLESHEET_PATTERN, $parent) === 1 && !str_contains($parent, '..') ? $parent : '';
        }

        // Must-use plugins have neither: they always run everywhere.
        if (array_key_exists('network', $item) || array_key_exists('sites', $item)) {
            $entry['network'] = ($item['network'] ?? false) === true;
            $entry['sites'] = is_int($item['sites'] ?? null) && $item['sites'] >= 0 ? $item['sites'] : null;
        }

        return $entry;
    }
}
