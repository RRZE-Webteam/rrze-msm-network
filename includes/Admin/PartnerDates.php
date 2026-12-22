<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Pairing\PartnerStore;

defined('ABSPATH') || exit;

/**
 * Times of a pairing in the partner table, for both directions: when the
 * request was sent or received, and when it was allowed or rejected. For
 * decisions taken here also the login of the super admin (decision of the
 * user, 22.12.2026: only admins of this multisite, nothing is sent to or
 * taken from the partner). Escaped lines, each starting with <br>.
 */
final class PartnerDates {
    /** Column "Requests of this multisite to the partner". */
    public static function outbound(array $partner): string {
        $html = '';
        $at = (int)$partner['outbound_requested_at'];
        $by = (int)$partner['outbound_requested_by'];
        $decided = (int)$partner['outbound_decided_at'];

        if ($at > 0) {
            $html .= self::line($by > 0 ? sprintf(
                /* translators: 1: date and time, 2: login of a super admin. */
                __('Requested on %1$s by %2$s', 'rrze-msm-network'),
                self::time($at),
                self::admin($by)
            ) : sprintf(
                /* translators: %s: date and time. */
                __('Requested on %s', 'rrze-msm-network'),
                self::time($at)
            ));
        }

        if ($decided > 0 && $partner['outbound'] === PartnerStore::OUTBOUND_ACCEPTED) {
            $html .= self::line(sprintf(
                /* translators: %s: date and time. */
                __('Allowed by the partner on %s', 'rrze-msm-network'),
                self::time($decided)
            ));
        } elseif ($decided > 0 && $partner['outbound'] === PartnerStore::OUTBOUND_REJECTED) {
            $html .= self::line(sprintf(
                /* translators: %s: date and time. */
                __('Rejected by the partner on %s', 'rrze-msm-network'),
                self::time($decided)
            ));
        }

        return $html;
    }

    /** Column "Requests of the partner to this multisite". */
    public static function inbound(array $partner): string {
        $html = '';
        $at = (int)$partner['inbound_requested_at'];
        $decided = (int)$partner['inbound_decided_at'];
        $by = (int)$partner['inbound_decided_by'];

        if ($at > 0 && $partner['inbound'] !== PartnerStore::INBOUND_NONE) {
            $html .= self::line(sprintf(
                /* translators: 1: date and time, 2: IP address. */
                __('Received on %1$s from %2$s', 'rrze-msm-network'),
                self::time($at),
                (string)$partner['inbound_address']
            ));
        }

        if ($decided > 0 && $partner['inbound'] === PartnerStore::INBOUND_ACCEPTED) {
            $html .= self::line($by > 0 ? sprintf(
                /* translators: 1: date and time, 2: login of a super admin. */
                __('Allowed on %1$s by %2$s', 'rrze-msm-network'),
                self::time($decided),
                self::admin($by)
            ) : sprintf(
                /* translators: %s: date and time. */
                __('Allowed on %s', 'rrze-msm-network'),
                self::time($decided)
            ));
        } elseif ($decided > 0 && $partner['inbound'] === PartnerStore::INBOUND_REJECTED) {
            $html .= self::line($by > 0 ? sprintf(
                /* translators: 1: date and time, 2: login of a super admin. */
                __('Rejected on %1$s by %2$s', 'rrze-msm-network'),
                self::time($decided),
                self::admin($by)
            ) : sprintf(
                /* translators: %s: date and time. */
                __('Rejected on %s', 'rrze-msm-network'),
                self::time($decided)
            ));
        }

        return $html;
    }

    /** Login of a user of this network; a deleted user by its ID. */
    public static function admin(int $userId): string {
        $user = get_userdata($userId);

        return $user !== false ? (string)$user->user_login : sprintf(
            /* translators: %d: user ID. */
            __('deleted user (ID %d)', 'rrze-msm-network'),
            $userId
        );
    }

    public static function time(int $timestamp): string {
        return (string)wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp);
    }

    private static function line(string $text): string {
        return '<br><span class="description">' . esc_html($text) . '</span>';
    }
}
