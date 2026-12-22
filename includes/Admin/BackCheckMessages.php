<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Network\HttpResult;
use RRZE\MsmNetwork\Pairing\BackCheck;

defined('ABSPATH') || exit;

/**
 * Reason of a failed back-check that the partner sent with its refusal
 * (Pairing\BackCheck::check()), from the view of this multisite: the
 * partner tried to reach this multisite. Both sides are named by the
 * caller (PartnerMessages).
 */
final class BackCheckMessages {
    public static function forRequester(string $detail): string {
        $addresses = [];
        $code = $detail;

        if (str_contains($detail, '@')) {
            [$code, $joined] = explode('@', $detail, 2);
            $addresses = PartnerMessages::addresses($joined);
        }

        if (preg_match('/^\d{3}$/', $code) === 1) {
            return sprintf(
                /* translators: %s: HTTP status code. */
                __('this multisite answered with HTTP status %s (is the REST API open for requests without login?).', 'rrze-msm-network'),
                $code
            );
        }

        switch ($code) {
            case HttpResult::ERROR_ADDRESS_NOT_ALLOWED:
                return $addresses === [] ? __('the partner does not allow the address of this multisite.', 'rrze-msm-network') : sprintf(
                    /* translators: %s: comma-separated IP addresses of this multisite. */
                    _n('the partner does not allow this address of this multisite: %s. Every address of this multisite must be in the allowed ranges of the partner.', 'the partner does not allow these addresses of this multisite: %s. Every address of this multisite must be in the allowed ranges of the partner.', count($addresses), 'rrze-msm-network'),
                    implode(', ', $addresses)
                );
            case 'forbidden':
                // This multisite refused the back-check of the partner
                // (Pairing\PairingEndpoints::checkAddress()); the partner
                // sends the address it was seen from (from 0.1.4-1).
                return $addresses === [] ? __('this multisite refused the check, because the address the check of the partner came from is not in the allowed address ranges of this multisite (section “Settings”, “Allowed address ranges”).', 'rrze-msm-network') : sprintf(
                    /* translators: %1$s: IP address. */
                    __('this multisite refused the check: it came from the address %1$s of the partner, which is not in the allowed address ranges of this multisite. Add %1$s with the button below or in the section “Settings” under “Allowed address ranges”.', 'rrze-msm-network'),
                    $addresses[0]
                );
            case HttpResult::ERROR_DNS:
                return __('the partner could not resolve the host name of this multisite.', 'rrze-msm-network');
            case HttpResult::ERROR_CONNECTION:
                return __('the partner got no connection to this multisite (firewall, server or certificate).', 'rrze-msm-network');
            case HttpResult::ERROR_NO_CURL:
            case HttpResult::ERROR_PIN_FAILED:
                return __('the PHP extension cURL is missing at the partner.', 'rrze-msm-network');
            case HttpResult::ERROR_DISABLED:
                return __('the network function is off at the partner.', 'rrze-msm-network');
            case 'not_found':
                return __('this multisite had no open request with this ID at the time of the check.', 'rrze-msm-network');
            case BackCheck::INVALID_ANSWER:
                return __('the answer of this multisite did not match the request (other address, key or target).', 'rrze-msm-network');
            default:
                return sprintf(
                    /* translators: %s: technical error code. */
                    __('error code %s.', 'rrze-msm-network'),
                    $code
                );
        }
    }
}
