<?php

namespace RRZE\MsmNetwork\Network;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Settings;

defined('ABSPATH') || exit;

/**
 * Address of the sender of a request. The multisites are behind reverse
 * proxies (decision of the user, 18.12.2026): if REMOTE_ADDR is a trusted
 * proxy, the forwarded header is read from the right, skipping further
 * trusted proxies; the first other address is the sender. Without trusted
 * proxies, or from any other REMOTE_ADDR, the header is ignored, because
 * every client can set it.
 */
final class ClientAddress {
    // More hops than this are not plausible between two servers.
    private const MAX_HOPS = 20;

    public static function fromServer(Settings $settings): string {
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as IP addresses in determine().
        $remote = isset($_SERVER['REMOTE_ADDR']) ? (string)wp_unslash($_SERVER['REMOTE_ADDR']) : '';
        $headerKey = 'HTTP_' . strtoupper(str_replace('-', '_', Config::FORWARDED_FOR_HEADER));
        $forwarded = isset($_SERVER[$headerKey]) ? (string)wp_unslash($_SERVER[$headerKey]) : '';
        // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

        return self::determine($remote, $forwarded, AddressRangeList::toRanges($settings->getTrustedProxies()));
    }

    /**
     * @param list<AddressRange> $trustedProxies
     * @return string The sender address or "" if it cannot be determined
     *                reliably (invalid REMOTE_ADDR or invalid hop).
     */
    public static function determine(string $remoteAddress, string $forwardedFor, array $trustedProxies): string {
        $remoteAddress = trim($remoteAddress);
        $hops = [];
        $hop = '';
        $index = 0;

        if (filter_var($remoteAddress, FILTER_VALIDATE_IP) === false) {
            return '';
        }

        if (!self::isTrusted($remoteAddress, $trustedProxies) || trim($forwardedFor) === '') {
            return $remoteAddress;
        }

        $hops = array_map('trim', explode(',', $forwardedFor));

        if (count($hops) > self::MAX_HOPS) {
            return '';
        }

        for ($index = count($hops) - 1; $index >= 0; $index--) {
            $hop = self::cleanHop($hops[$index]);

            if ($hop === '') {
                return '';
            }

            if (!self::isTrusted($hop, $trustedProxies)) {
                return $hop;
            }
        }

        // Only trusted proxies in the chain: the leftmost one sent it.
        return self::cleanHop($hops[0]);
    }

    /** @param list<AddressRange> $trustedProxies */
    private static function isTrusted(string $address, array $trustedProxies): bool {
        $range = null;

        foreach ($trustedProxies as $range) {
            if ($range->contains($address)) {
                return true;
            }
        }

        return false;
    }

    /** Address of one hop without brackets and port, "" if invalid. */
    private static function cleanHop(string $hop): string {
        $matches = [];

        if (preg_match('/^\[([0-9a-fA-F:.]+)\](?::\d{1,5})?$/', $hop, $matches) === 1) {
            $hop = $matches[1];
        } elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d{1,5}$/', $hop, $matches) === 1) {
            $hop = $matches[1];
        }

        return filter_var($hop, FILTER_VALIDATE_IP) === false ? '' : $hop;
    }
}
