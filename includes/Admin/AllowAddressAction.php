<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\AddressRangeList;
use RRZE\MsmNetwork\Network\HttpResult;
use RRZE\MsmNetwork\Pairing\ActionResult;
use RRZE\MsmNetwork\Settings;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

/**
 * Button "Allow these addresses here" below a reason that this multisite
 * can fix itself, and the action behind it: adds the addresses as single
 * entries to the allowed address ranges (with the host of the partner as
 * note). Reasons with such addresses:
 * - "back_check_failed|forbidden@<address>": this multisite refused the
 *   back-check of the partner, which came from <address>;
 * - "address_not_allowed@<addresses>": the host name of the partner
 *   resolved to addresses outside the ranges of this multisite.
 * "forbidden@<address>" alone is for the partner to fix and gets no button.
 */
final class AllowAddressAction {
    public const FIELD_ADDRESSES = 'addresses';
    public const FIELD_NOTE = 'note';

    private Settings $settings;
    private Logger $logger;

    public function __construct(Settings $settings, Logger $logger) {
        $this->settings = $settings;
        $this->logger = $logger;
    }

    /**
     * Addresses this multisite would have to allow to fix the reason
     * $detail (without a leading "code:"), [] if none.
     *
     * @return list<string>
     */
    public static function addressesToAllow(string $detail): array {
        $detail = (string)preg_replace('/^[a-z_]+:/', '', $detail);
        $remote = '';

        if (str_contains($detail, '|')) {
            [$detail, $remote] = explode('|', $detail, 2);

            return $detail === 'back_check_failed' ? self::addressesOf($remote, 'forbidden') : [];
        }

        return self::addressesOf($detail, HttpResult::ERROR_ADDRESS_NOT_ALLOWED);
    }

    /** Addresses after "@" if the code before it is $code. */
    private static function addressesOf(string $detail, string $code): array {
        $parts = explode('@', $detail, 2);

        return count($parts) === 2 && $parts[0] === $code ? PartnerMessages::addresses($parts[1]) : [];
    }

    /**
     * Form with the button, "" if the reason has no addresses to allow here.
     * $id: partner or refused request (nonce), $url: URL of the partner.
     */
    public static function form(string $detail, string $id, string $url): string {
        $addresses = self::addressesToAllow($detail);
        $html = '';

        if ($addresses === []) {
            return '';
        }

        $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="rrze-msm-network-allow-address">';
        $html .= PartnerActionHandler::formFields(PartnerActionHandler::OP_ALLOW_ADDRESSES, $id);
        $html .= '<input type="hidden" name="' . esc_attr(self::FIELD_ADDRESSES) . '" value="' . esc_attr(implode(',', $addresses)) . '">';
        $html .= '<input type="hidden" name="' . esc_attr(self::FIELD_NOTE) . '" value="' . esc_attr((string)wp_parse_url($url, PHP_URL_HOST)) . '">';
        $html .= '<button type="submit" class="button">' . esc_html(sprintf(
            /* translators: %s: comma-separated IP addresses. */
            _n('Add %s to the allowed address ranges', 'Add %s to the allowed address ranges', count($addresses), 'rrze-msm-network'),
            implode(', ', $addresses)
        )) . '</button></form>';

        return $html;
    }

    /**
     * Adds the valid addresses of the "," separated list $joined that are
     * not allowed yet, each as its own entry with the note $note.
     */
    public function allow(string $joined, string $note, int $userId): ActionResult {
        $ranges = AddressRangeList::toRanges($this->settings->getAllowedRanges());
        $lines = [];
        $added = [];
        $address = '';
        $range = null;
        $parsed = [];
        $entries = [];

        foreach (PartnerMessages::addresses($joined) as $address) {
            foreach ($ranges as $range) {
                if ($range->contains($address)) {
                    continue 2;
                }
            }

            $added[] = $address;
            $lines[] = $note !== '' ? $address . ' # ' . $note : $address;
        }

        if ($added === []) {
            return PartnerMessages::addresses($joined) === [] ? ActionResult::failure(ActionResult::NOT_FOUND) : new ActionResult(ActionResult::ADDRESSES_ALLOWED, true, '');
        }

        $parsed = AddressRangeList::parse(implode("\n", $lines));
        $entries = array_merge($this->settings->getAllowedRanges(), $parsed['entries']);

        if ($parsed['errors'] !== [] || count($entries) > Config::MAX_ALLOWED_RANGES
            || !$this->settings->update($this->settings->isEnabled(), $entries)) {
            $this->logger->warning('RRZE-MSM-Network: Addresses could not be allowed', ['user_id' => $userId, 'address_count' => count($added)]);
            return ActionResult::failure(ActionResult::ADDRESSES_NOT_ADDED);
        }

        $this->logger->audit('RRZE-MSM-Network: Network settings changed', [
            'user_id' => $userId,
            'allowed_range_count' => count($entries),
            'previous_allowed_range_count' => count($entries) - count($added),
            'added_from' => 'partner_message',
        ]);

        return new ActionResult(ActionResult::ADDRESSES_ALLOWED, true, implode(',', $added));
    }
}
