<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Pairing\Scopes;

defined('ABSPATH') || exit;

/**
 * Scope checkboxes of the partner forms and reading them back
 * (PartnerActionHandler). Each group sends a hidden marker, so "nothing
 * ticked" can be told apart from "field not in the form".
 */
final class ScopeFields {
    public const FIELD_SCOPES = 'scopes';
    public const FIELD_GRANT = 'grant';
    public const FIELD_REQUEST = 'request';

    private const MARKER_SUFFIX = '_sent';

    /**
     * Fieldset with one checkbox per scope of $available.
     *
     * @param string $field   FIELD_* name.
     * @param string $idBase  Unique prefix of the ids within the page.
     * @param array  $checked Ticked scopes.
     */
    public static function render(string $field, string $idBase, string $legend, array $available, array $checked): string {
        $scope = '';
        $id = '';
        $html = '<fieldset class="rrze-msm-network-scopes"><legend>' . esc_html($legend) . '</legend>';

        $html .= '<input type="hidden" name="' . esc_attr($field . self::MARKER_SUFFIX) . '" value="1">';

        if (Scopes::filter($available) === []) {
            return $html . '<p class="description">' . esc_html__('No permissions.', 'rrze-msm-network') . '</p></fieldset>';
        }

        foreach (Scopes::filter($available) as $scope) {
            $id = $idBase . '-' . str_replace(':', '-', $scope);
            $html .= '<label for="' . esc_attr($id) . '"><input type="checkbox" id="' . esc_attr($id) . '" name="' . esc_attr($field) . '[]" value="' . esc_attr($scope) . '"'
                . (Scopes::has($checked, $scope) ? ' checked' : '') . '> ' . esc_html(PartnerMessages::scope($scope)) . '</label><br>';
        }

        return $html . '</fieldset>';
    }

    /** All known scopes. */
    public static function all(): array {
        return Config::SCOPES;
    }

    /**
     * Ticked scopes of $field from the posted data; null if the group was
     * not in the form.
     */
    public static function read(array $post, string $field): ?array {
        $values = $post[$field] ?? [];
        $scopes = [];
        $value = null;

        if (empty($post[$field . self::MARKER_SUFFIX])) {
            return null;
        }

        if (!is_array($values)) {
            return [];
        }

        foreach ($values as $value) {
            if (is_string($value)) {
                $scopes[] = sanitize_text_field($value);
            }
        }

        return Scopes::filter($scopes);
    }
}
