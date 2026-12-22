<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\HttpResult;
use RRZE\MsmNetwork\Pairing\ActionResult;
use RRZE\MsmNetwork\Pairing\BackCheck;
use RRZE\MsmNetwork\Pairing\PartnerStore;
use RRZE\MsmNetwork\Security\KeyStore;

defined('ABSPATH') || exit;

/** Texts for the codes of the pairing (results, states, partner answers). */
final class PartnerMessages {
    /** $parties: this multisite and the partner, named in the reason. */
    public static function result(string $code, string $detail, ?Parties $parties = null): string {
        $text = self::resultText($code);

        if ($code === ActionResult::PARTIAL) {
            return sprintf(
                /* translators: %s: number of partners. */
                _n('The new key could not be delivered to %s partner. It keeps working with the previous key; send the key again later.', 'The new key could not be delivered to %s partners. They keep working with the previous key; send the key again later.', (int)$detail, 'rrze-msm-network'),
                number_format_i18n((int)$detail)
            );
        }
        if ($code === ActionResult::ADDRESSES_ALLOWED) {
            return self::addressesAllowed($detail);
        }

        $reason = $detail !== '' ? self::detail($detail, $parties ?? new Parties('')) : '';

        return $reason === '' ? $text : sprintf(
            /* translators: 1: message, 2: reason. */
            __('%1$s Reason: %2$s', 'rrze-msm-network'),
            $text,
            $reason
        );
    }

    /** Result of AllowAddressAction::allow(); $detail: the added addresses. */
    private static function addressesAllowed(string $detail): string {
        $addresses = self::addresses($detail);

        return $addresses === [] ? __('These addresses are already in the allowed address ranges of this multisite.', 'rrze-msm-network') : sprintf(
            /* translators: %s: comma-separated IP addresses. */
            _n('%s was added to the allowed address ranges of this multisite. Send the failed request again.', '%s were added to the allowed address ranges of this multisite. Send the failed request again.', count($addresses), 'rrze-msm-network'),
            implode(', ', $addresses)
        );
    }

    /** Name of a scope (Config::SCOPES). */
    public static function scope(string $scope): string {
        switch ($scope) {
            case 'inventory:read':
                return __('Read the inventory (websites, plugins, themes)', 'rrze-msm-network');
            case 'partners:read':
                return __('Read the list of partner multisites', 'rrze-msm-network');
            case 'views:read':
                return __('Take over the dashboard views of the Multisite Manager', 'rrze-msm-network');
            case 'site:export':
                return __('Export websites to the partner (clone)', 'rrze-msm-network');
            default:
                return $scope;
        }
    }

    /** Comma separated names of scopes, or "none". */
    public static function scopeList(array $scopes): string {
        $names = [];
        $scope = '';

        foreach ($scopes as $scope) {
            $names[] = self::scope((string)$scope);
        }

        return $names === [] ? __('none', 'rrze-msm-network') : implode(', ', $names);
    }

    public static function keyStatus(string $status): string {
        switch ($status) {
            case KeyStore::STATUS_OK:
                return __('Key available.', 'rrze-msm-network');
            case KeyStore::STATUS_MISSING:
                return __('No key yet. It is created with the first request, or now with the button.', 'rrze-msm-network');
            case KeyStore::STATUS_UNREADABLE:
                return __('The key cannot be read, probably because the security keys (AUTH_KEY) in wp-config.php were changed. Create a new key and pair again with all partners.', 'rrze-msm-network');
            case KeyStore::STATUS_NO_SODIUM:
                return __('The PHP extension sodium is missing. Without it this multisite cannot sign requests.', 'rrze-msm-network');
            default:
                return __('AUTH_KEY in wp-config.php is missing, too short or still the placeholder. Without it the key cannot be stored securely; no pairing is possible.', 'rrze-msm-network');
        }
    }

    public static function inbound(string $state): string {
        switch ($state) {
            case PartnerStore::INBOUND_PENDING:
                return __('Request waiting for your decision', 'rrze-msm-network');
            case PartnerStore::INBOUND_ACCEPTED:
                return __('Allowed', 'rrze-msm-network');
            case PartnerStore::INBOUND_REJECTED:
                return __('Rejected', 'rrze-msm-network');
            default:
                return __('No request', 'rrze-msm-network');
        }
    }

    public static function outbound(string $state): string {
        switch ($state) {
            case PartnerStore::OUTBOUND_REQUESTED:
                return __('Requested, waiting for the partner', 'rrze-msm-network');
            case PartnerStore::OUTBOUND_ACCEPTED:
                return __('Allowed by the partner', 'rrze-msm-network');
            case PartnerStore::OUTBOUND_REJECTED:
                return __('Rejected by the partner', 'rrze-msm-network');
            case PartnerStore::OUTBOUND_FAILED:
                return __('Request failed', 'rrze-msm-network');
            case PartnerStore::OUTBOUND_BLOCKED:
                return __('Blocked by the partner', 'rrze-msm-network');
            default:
                return __('Not requested', 'rrze-msm-network');
        }
    }

    private static function resultText(string $code): string {
        switch ($code) {
            case ActionResult::KEY_GENERATED:
                return __('The key was created.', 'rrze-msm-network');
            case ActionResult::REQUEST_SENT:
                return __('The request was sent. A super admin of the partner must confirm it there.', 'rrze-msm-network');
            case ActionResult::PAIRED:
                return __('The partner had already allowed this multisite.', 'rrze-msm-network');
            case ActionResult::CONFIRMED:
                return __('The request was confirmed and the partner was informed. A counter request may now be waiting there.', 'rrze-msm-network');
            case ActionResult::REJECTED:
                return __('The request was rejected.', 'rrze-msm-network');
            case ActionResult::REMOVED:
                return __('The partner was removed from this multisite. The partner was not informed.', 'rrze-msm-network');
            case ActionResult::PING_OK:
                return __('Connection checked: the partner accepts requests of this multisite.', 'rrze-msm-network');
            case ActionResult::SCOPES_CHANGED:
                return __('The permissions of the partner were changed and the partner was informed.', 'rrze-msm-network');
            case ActionResult::NOT_ACCEPTED:
                return __('The permissions can only be changed for a partner that is allowed here.', 'rrze-msm-network');
            case ActionResult::DISABLED:
                return __('The network function is switched off or no address range is allowed (tab “Network”).', 'rrze-msm-network');
            case ActionResult::OWN_URL_INVALID:
                return __('The address of this network does not use HTTPS. Connections between multisites need HTTPS.', 'rrze-msm-network');
            case ActionResult::NO_KEY:
                return __('This multisite has no usable key.', 'rrze-msm-network');
            case ActionResult::KEY_EXISTS:
                return __('A usable key already exists; it is not replaced.', 'rrze-msm-network');
            case ActionResult::INVALID_URL:
                return __('Enter the address of the partner network with https://, e.g. https://www.example.org.', 'rrze-msm-network');
            case ActionResult::OWN_URL:
                return __('This is the address of this multisite.', 'rrze-msm-network');
            case ActionResult::BUSY:
                return __('Another change is running at the moment. Please try again.', 'rrze-msm-network');
            case ActionResult::TOO_MANY_PARTNERS:
                return __('The maximum number of partners is reached. Remove partners you no longer need.', 'rrze-msm-network');
            case ActionResult::ALREADY_PAIRED:
                return __('The partner already allows requests of this multisite.', 'rrze-msm-network');
            case ActionResult::NOT_FOUND:
                return __('This partner does not exist (any more).', 'rrze-msm-network');
            case ActionResult::NOT_PENDING:
                return __('There is no waiting request of this partner (any more).', 'rrze-msm-network');
            case ActionResult::UNREACHABLE:
                return __('The partner could not be reached.', 'rrze-msm-network');
            case ActionResult::REFUSED:
                return __('The partner refused the request.', 'rrze-msm-network');
            case ActionResult::INVALID_ANSWER:
                return __('The answer of the partner could not be read. Is RRZE MSM Network active there in a compatible version?', 'rrze-msm-network');
            case ActionResult::KEY_MISMATCH:
                return __('The partner sent a different key than at the first contact. Compare the fingerprint with the admins of the partner; if the new key is correct, remove the partner and request it again.', 'rrze-msm-network');
            case ActionResult::REPLY_FAILED:
                return __('The change applies here, but the partner could not be informed. Check the connection to the partner later.', 'rrze-msm-network');
            case ActionResult::PARTNER_BLOCKED_HERE:
                return __('The partner is blocked and was informed. Its requests are refused; this multisite sends it nothing.', 'rrze-msm-network');
            case ActionResult::UNBLOCKED:
                return __('The partner is unblocked and was informed. The previous state and permissions apply again.', 'rrze-msm-network');
            case ActionResult::KEY_ROTATED:
                return __('The key was changed and sent to all partners.', 'rrze-msm-network');
            case ActionResult::KEY_SENT:
                return __('The new key was sent and confirmed.', 'rrze-msm-network');
            case ActionResult::INVENTORY_RECEIVED:
                return __('The inventory of the partner was retrieved.', 'rrze-msm-network');
            case ActionResult::NO_INVENTORY_ACCESS:
                return __('The partner does not allow this multisite to read its inventory, or it is blocked here.', 'rrze-msm-network');
            case ActionResult::VIEWS_TAKEN_OVER:
                return __('The dashboard views of the partner were taken over. The previous views can be restored once.', 'rrze-msm-network');
            case ActionResult::KNOCK_DISMISSED:
                return __('The entry was removed.', 'rrze-msm-network');
            case ActionResult::VIEWS_RESTORED:
                return __('The previous dashboard views were restored.', 'rrze-msm-network');
            case ActionResult::NO_VIEWS_ACCESS:
                return __('The partner does not allow this multisite to take over its dashboard views, or it is blocked here.', 'rrze-msm-network');
            case ActionResult::NO_VIEWS_BACKUP:
                return __('There are no previous dashboard views to restore.', 'rrze-msm-network');
            case ActionResult::VIEWS_NOT_SAVED:
                return __('The dashboard views could not be saved. Nothing was changed.', 'rrze-msm-network');
            case ActionResult::BLOCKED:
                return __('The partner is blocked here. Unblock it first.', 'rrze-msm-network');
            case ActionResult::NOT_BLOCKED:
                return __('The partner is not blocked.', 'rrze-msm-network');
            case ActionResult::ROTATION_PENDING:
                return __('A previous key change is not complete: not all partners have confirmed the new key yet. Send it to them first.', 'rrze-msm-network');
            case ActionResult::KEY_UPDATE_PENDING:
                return __('The partner has not received the new key of this multisite yet. Send it first.', 'rrze-msm-network');
            case ActionResult::NO_KEY_UPDATE:
                return __('There is no key change to send.', 'rrze-msm-network');
            case ActionResult::ADDRESSES_NOT_ADDED:
                return sprintf(
                    /* translators: %d: maximum number of allowed address ranges. */
                    __('The addresses could not be added. Check the allowed address ranges in the section “Settings” (at most %d entries).', 'rrze-msm-network'),
                    Config::MAX_ALLOWED_RANGES
                );
            case ActionResult::PING_NOT_ACCEPTED:
                return __('The partner does not (yet) accept requests of this multisite.', 'rrze-msm-network');
            default:
                return __('The action failed.', 'rrze-msm-network');
        }
    }

    /**
     * Reason of a refused incoming request (Pairing\FailedKnockStore), from
     * the view of this multisite; $detail: why the back-check failed.
     */
    public static function failedKnock(string $reason, string $detail, ?Parties $parties = null): string {
        $parties = $parties ?? new Parties('');

        switch ($reason) {
            case 'back_check_failed':
                return sprintf(
                    /* translators: 1: URL and IP addresses of this multisite in parentheses, or empty, 2: the same of the sender, 3: reason. */
                    __('This multisite%1$s could not check the request back at the sender%2$s. Reason: %3$s', 'rrze-msm-network'),
                    $parties->own(),
                    $parties->partner(),
                    self::backCheckDetail($detail, $parties)
                );
            case 'key_mismatch':
                return __('The request came with a different key than the one known here for this address.', 'rrze-msm-network');
            case 'too_many_partners':
            case 'too_many_requests':
                return __('Too many partners or open requests here.', 'rrze-msm-network');
            case 'not_ready':
                return __('This multisite had no usable key.', 'rrze-msm-network');
            default:
                return self::detail($reason, $parties);
        }
    }

    private static function backCheckDetail(string $detail, Parties $parties): string {
        switch ($detail) {
            case '':
                return __('unknown.', 'rrze-msm-network');
            case 'not_found':
                return __('the sender knows no open request with this ID (withdrawn, already answered, or not sent by it).', 'rrze-msm-network');
            case BackCheck::INVALID_ANSWER:
                return __('the answer of the sender did not match the request (other address, key or target).', 'rrze-msm-network');
            default:
                return self::detail($detail, $parties);
        }
    }

    /**
     * Valid IP addresses of a "," separated list, at most
     * Config::MAX_REFUSED_ADDRESSES.
     *
     * @return list<string>
     */
    public static function addresses(string $joined): array {
        $addresses = [];

        foreach (array_slice(explode(',', $joined), 0, Config::MAX_REFUSED_ADDRESSES) as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /** Reason from a transport error or an error code of the partner. */
    private static function detail(string $detail, Parties $parties): string {
        $code = (string)preg_replace('/^[a-z_]+:/', '', $detail);
        $addresses = [];
        $remote = '';

        // Reason of a failed back-check sent by the partner, after "|".
        if (str_contains($code, '|')) {
            [$code, $remote] = explode('|', $code, 2);
        }

        if ($code === 'back_check_failed' && $remote !== '') {
            return sprintf(
                /* translators: 1: URL and IP address of the partner in parentheses, or empty, 2: the same of this multisite, 3: reason. */
                __('the partner%1$s could not check the request back at this multisite%2$s: %3$s', 'rrze-msm-network'),
                $parties->partner(),
                $parties->own(),
                BackCheckMessages::forRequester($remote)
            );
        }

        // Refused addresses of HttpResult::getErrorDetail() after "@".
        if (str_contains($code, '@')) {
            [$code, $joined] = explode('@', $code, 2);
            $addresses = self::addresses($joined);
        }

        // An HTTP status instead of an error code: the answer did not come
        // from this plugin (REST API blocked, plugin inactive, error page).
        if (preg_match('/^\d{3}$/', $code) === 1) {
            return sprintf(
                /* translators: %s: HTTP status code. */
                __('HTTP status %s without an answer of RRZE MSM Network. Is the plugin active there, and is the REST API open for requests without login (e.g. exception for rrze-msm-network/v1 in RRZE Settings)?', 'rrze-msm-network'),
                $code
            );
        }

        switch ($code) {
            case HttpResult::ERROR_DNS:
                return __('the host name could not be resolved.', 'rrze-msm-network');
            case HttpResult::ERROR_ADDRESS_NOT_ALLOWED:
                return $addresses === [] ? sprintf(
                    /* translators: 1: URL and IP address of the partner in parentheses, or empty, 2: the same of this multisite. */
                    __('the partner%1$s is not in the allowed address ranges of this multisite%2$s.', 'rrze-msm-network'),
                    $parties->partner(),
                    $parties->own()
                ) : sprintf(
                    /* translators: 1: URL and IP address of the partner in parentheses, or empty, 2: the same of this multisite, 3: comma-separated IP addresses the host name of the partner resolved to. */
                    _n('the partner%1$s is not in the allowed address ranges of this multisite%2$s (address outside: %3$s; every address of the partner must be allowed).', 'the partner%1$s is not in the allowed address ranges of this multisite%2$s (addresses outside: %3$s; every address of the partner must be allowed).', count($addresses), 'rrze-msm-network'),
                    $parties->partner(),
                    $parties->own(),
                    implode(', ', $addresses)
                );
            case HttpResult::ERROR_NO_CURL:
            case HttpResult::ERROR_PIN_FAILED:
                return __('the PHP extension cURL is needed for connections to partners.', 'rrze-msm-network');
            case HttpResult::ERROR_CONNECTION:
                return __('no connection (server down, firewall or certificate error).', 'rrze-msm-network');
            case 'forbidden':
                // With the address the partner saw the request coming from
                // (partners from 0.1.4-1). The network function is on there,
                // otherwise the route would not exist (HTTP 404).
                return $addresses === [] ? sprintf(
                    /* translators: 1: URL and IP address of the partner in parentheses, or empty, 2: the same of this multisite. */
                    __('the partner%1$s does not allow the address the request of this multisite%2$s came from (allowed address ranges or trusted proxies there).', 'rrze-msm-network'),
                    $parties->partner(),
                    $parties->own()
                ) : sprintf(
                    /* translators: 1: URL and IP address of the partner in parentheses, or empty, 2: the same of this multisite, 3: IP address. */
                    __('the partner%1$s saw the request of this multisite%2$s coming from the address %3$s, which is not in its allowed address ranges. Add %3$s there (or check the trusted proxies there).', 'rrze-msm-network'),
                    $parties->partner(),
                    $parties->own(),
                    $addresses[0]
                );
            case 'back_check_failed':
                return sprintf(
                    /* translators: 1: URL and IP address of the partner in parentheses, or empty, 2: the same of this multisite. */
                    __('the partner%1$s could not check the request back at this multisite%2$s (address ranges or firewall here?).', 'rrze-msm-network'),
                    $parties->partner(),
                    $parties->own()
                );
            case 'expired':
                return __('the clocks of the two servers differ by more than five minutes.', 'rrze-msm-network');
            case 'rate_limited':
                return __('too many requests; please wait an hour.', 'rrze-msm-network');
            case 'too_many_requests':
            case 'too_many_partners':
                return __('the partner has too many open requests or partners.', 'rrze-msm-network');
            case 'key_mismatch':
                return __('the partner knows a different key of this multisite.', 'rrze-msm-network');
            case 'blocked':
                return __('the partner has blocked this multisite (or is blocked here).', 'rrze-msm-network');
            case 'invalid_signature':
                return __('the signature does not match the key the partner knows of this multisite (key change not completed?).', 'rrze-msm-network');
            case 'invalid_key_proof':
            case 'key_changed':
                return __('the partner did not accept the new key.', 'rrze-msm-network');
            case 'disabled':
                return __('the network function is off here or no address range is allowed.', 'rrze-msm-network');
            case 'no_key':
                return __('this multisite has no usable key for this partner (the previous key expired after a key change?); pair again.', 'rrze-msm-network');
            case 'missing_scope':
                return __('the partner has not granted this multisite the permission needed for this request.', 'rrze-msm-network');
            case 'not_accepted':
            case 'unknown_sender':
                return __('the partner has not (yet) allowed this multisite.', 'rrze-msm-network');
            default:
                return sprintf(
                    /* translators: %s: technical error code. */
                    __('error code %s.', 'rrze-msm-network'),
                    $code
                );
        }
    }
}
