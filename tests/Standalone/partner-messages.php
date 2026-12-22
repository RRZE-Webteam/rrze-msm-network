<?php
/**
 * Regression for the reason "outside the allowed address ranges" of an
 * outgoing request (tests/Support/test-network.php):
 * - the message names all addresses of the partner host outside the ranges
 *   (IPv4 and IPv6 at once), at most Config::MAX_REFUSED_ADDRESSES;
 * - stored with the result and the failed request, also after "unreachable:";
 * - an invalid address in the detail is not shown.
 * Run: php tests/Standalone/partner-messages.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/test-network.php';

    if (!function_exists('__')) {
        function __($text, $domain = 'default') {
            return $text;
        }
    }

    if (!function_exists('_n')) {
        function _n($single, $plural, $number, $domain = 'default') {
            return $number === 1 ? $single : $plural;
        }
    }

    use RRZE\MsmNetwork\Admin\PartnerMessages;
    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Network\HttpResult;
    use RRZE\MsmNetwork\Pairing\ActionResult;
    use RRZE\MsmNetwork\Pairing\PartnerStore;

    $ranges = '192.0.2.0/24';
    $a = new TestNetwork('a.example.org', '192.0.2.10', $ranges);
    // Outside the ranges of A.
    $c = new TestNetwork('c.example.org', '203.0.113.30', $ranges . "\n203.0.113.0/24");

    $result = $a->act('knock', $c->url);
    check($result->getCode() === ActionResult::UNREACHABLE && $result->getDetail() === HttpResult::ERROR_ADDRESS_NOT_ALLOWED . '@203.0.113.30', 'A: knock at C refused with the resolved address of C');
    check(str_contains(PartnerMessages::result($result->getCode(), $result->getDetail()), '(address outside: 203.0.113.30;'), 'message names the address of C');
    check($a->partner($c)['outbound'] === PartnerStore::OUTBOUND_FAILED && str_ends_with($a->partner($c)['outbound_error'], '@203.0.113.30'), 'A: failed request stored with the address');
    check(str_contains(PartnerMessages::result(ActionResult::UNREACHABLE, 'unreachable:address_not_allowed@2001:db8::1'), '(address outside: 2001:db8::1;'), 'IPv6 address after a result prefix shown');
    check(str_contains(PartnerMessages::result(ActionResult::UNREACHABLE, 'address_not_allowed@203.0.113.30,2001:db8::1'), '(addresses outside: 203.0.113.30, 2001:db8::1;'), 'IPv4 and IPv6 address named at once');
    $many = implode(',', array_map('long2ip', range(ip2long('203.0.113.1'), ip2long('203.0.113.1') + Config::MAX_REFUSED_ADDRESSES)));
    $text = PartnerMessages::result(ActionResult::UNREACHABLE, 'address_not_allowed@' . $many . ',<b>');
    check(substr_count($text, '203.0.113.') === Config::MAX_REFUSED_ADDRESSES && !str_contains($text, '<b>'), 'at most MAX_REFUSED_ADDRESSES shown, invalid entries dropped');
    $text = PartnerMessages::result(ActionResult::UNREACHABLE, 'address_not_allowed@<b>x</b>');
    check(!str_contains($text, '<b>') && str_contains($text, 'allowed address ranges of this multisite.'), 'invalid address not shown');
    check(str_ends_with(PartnerMessages::result(ActionResult::UNREACHABLE, HttpResult::ERROR_ADDRESS_NOT_ALLOWED), 'allowed address ranges of this multisite.'), 'without address: previous message');

    finish('partner-messages');
}
