<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Config;

defined('ABSPATH') || exit;

/** Permissions of a partner (Config::SCOPES). */
final class Scopes {
    /**
     * Known scopes from any input, without duplicates, in the order of
     * Config::SCOPES; everything else is dropped.
     *
     * @return list<string>
     */
    public static function filter(mixed $value): array {
        $values = is_array($value) ? $value : [];
        $scopes = [];
        $scope = '';

        foreach (Config::SCOPES as $scope) {
            if (in_array($scope, $values, true)) {
                $scopes[] = $scope;
            }
        }

        return $scopes;
    }

    /** Scopes of $scopes that are also in $allowed. */
    public static function intersect(array $scopes, array $allowed): array {
        return array_values(array_intersect(self::filter($scopes), self::filter($allowed)));
    }

    public static function has(array $scopes, string $scope): bool {
        return in_array($scope, self::filter($scopes), true);
    }
}
