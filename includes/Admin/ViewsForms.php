<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MultisiteManager\Extension\Views;

defined('ABSPATH') || exit;

/**
 * Forms of the view takeover in the section "Partners": the button per
 * partner and, after a takeover, the way back to the previous views.
 */
final class ViewsForms {
    /** Button "Take over dashboard views" of a partner; $label: name for screen readers. */
    public static function takeOver(string $partnerId, string $label): string {
        return self::form(
            PartnerActionHandler::OP_VIEWS,
            $partnerId,
            __('Take over dashboard views', 'rrze-msm-network'),
            $label,
            __('Replace all dashboard views of this multisite with those of the partner? The current views are kept and can be restored once.', 'rrze-msm-network')
        );
    }

    /** Notice with "Restore previous views" while the MSM keeps a backup; "" otherwise. */
    public static function restore(Views $views): string {
        $time = $views->getBackupTime();

        if ($time === 0) {
            return '';
        }

        return '<h2>' . esc_html__('Dashboard views', 'rrze-msm-network') . '</h2><p>' . esc_html(sprintf(
            /* translators: %s: date and time. */
            __('The dashboard views were replaced with those of a partner on %s. The views before that are kept.', 'rrze-msm-network'),
            wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time)
        )) . '</p>' . self::form(
            PartnerActionHandler::OP_RESTORE_VIEWS,
            '',
            __('Restore previous views', 'rrze-msm-network'),
            '',
            __('Restore the dashboard views from before the takeover? The views taken over are replaced.', 'rrze-msm-network')
        );
    }

    private static function form(string $op, string $partnerId, string $text, string $label, string $confirm): string {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . PartnerActionHandler::formFields($op, $partnerId)
            . '<button type="submit" class="button" data-confirm="' . esc_attr($confirm) . '">' . esc_html($text)
            . ($label !== '' ? '<span class="screen-reader-text">: ' . esc_html($label) . '</span>' : '')
            . '</button></form>';
    }
}
