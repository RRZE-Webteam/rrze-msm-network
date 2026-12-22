<?php
/**
 * Regression for refused incoming requests (Pairing\FailedKnockStore) between
 * simulated multisites (tests/Support/test-network.php):
 * - a knock with a valid signature whose back-check fails is kept at the
 *   receiver with sender, address and reason (e.g. the IPv6 address of the
 *   sender outside the ranges of the receiver, or no open request there);
 * - the reason is logged with the warning and sent to the sender, which
 *   shows it from its own view (stored request too); a malformed reason of
 *   the partner is dropped;
 * - an accepted request of the address removes the entry; blocked senders
 *   and knocks without valid signature leave none;
 * - limit, expiry, removal and the section in the tab.
 * Run: php tests/Standalone/failed-knocks.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/test-network.php';

    $GLOBALS['options'] = ['date_format' => 'd.m.Y', 'time_format' => 'H:i'];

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

    if (!function_exists('esc_html')) {
        function esc_html($text) {
            return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
        }

        function esc_attr($text) {
            return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
        }

        function esc_url($url) {
            return htmlspecialchars((string)$url, ENT_QUOTES, 'UTF-8');
        }
    }

    if (!function_exists('esc_html__')) {
        function esc_html__($text, $domain = 'default') {
            return esc_html($text);
        }
    }

    if (!function_exists('number_format_i18n')) {
        function number_format_i18n($number, $decimals = 0) {
            return (string)$number;
        }
    }

    function get_option($name, $default = false) {
        return $GLOBALS['options'][$name] ?? $default;
    }

    function wp_date($format, $timestamp = null) {
        return date($format, (int)$timestamp);
    }

    function admin_url($path = '') {
        return 'https://example.org/wp-admin/' . $path;
    }

    function wp_nonce_field($action, $name = '_wpnonce', $referer = true, $display = true) {
        return '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '">';
    }

    use RRZE\MsmNetwork\Admin\AllowAddressAction;
    use RRZE\MsmNetwork\Admin\FailedKnocksSection;
    use RRZE\MsmNetwork\Admin\PartnerActionHandler;
    use RRZE\MsmNetwork\Admin\PartnerMessages;
    use RRZE\MsmNetwork\Admin\Parties;
    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Pairing\ActionResult;
    use RRZE\MsmNetwork\Pairing\FailedKnockStore;
    use RRZE\MsmNetwork\Pairing\PartnerStore;
    use RRZE\MsmNetwork\Pairing\Protocol;
    use RRZE\MultisiteManager\Extension\Logger;
    use RRZE\MsmNetwork\Settings;

    $ranges = '192.0.2.0/24';
    $a = new TestNetwork('a.example.org', '192.0.2.10', $ranges . "\n2001:db8:9::/48");
    $b = new TestNetwork('b.example.org', '192.0.2.20', $ranges);
    $e = new TestNetwork('e.example.org', '192.0.2.50', $ranges);
    $aId = PartnerStore::idForUrl($a->url);

    // The host name of A also resolves to an IPv6 address outside the ranges of B.
    $a->dns = ['192.0.2.10', '2001:db8:9::1'];
    $result = $a->act('knock', $b->url);
    check($result->getCode() === ActionResult::REFUSED && $result->getDetail() === 'back_check_failed|address_not_allowed@2001:db8:9::1', 'A: request refused by B (back-check), with the reason of B');
    $text = PartnerMessages::result($result->getCode(), $result->getDetail());
    check(str_contains($text, 'could not check the request back at this multisite: the partner does not allow this address of this multisite: 2001:db8:9::1.'), 'A: message names its own address that B does not allow');
    check(str_ends_with($a->partner($b)['outbound_error'], '|address_not_allowed@2001:db8:9::1') && str_contains(PartnerMessages::result(...explode(':', $a->partner($b)['outbound_error'], 2)), '2001:db8:9::1'), 'A: failed request stored with the reason of B, shown in the list');
    check($b->partner($a) === null, 'B: no partner entry for A');
    $entry = $b->failedKnocks()[$aId] ?? null;
    check($entry !== null && $entry['url'] === $a->url && $entry['name'] === 'Network a.example.org' && $entry['address'] === '192.0.2.10' && $entry['at'] > 0, 'B: refused request kept with address, name and sender IP');
    check($entry !== null && $entry['reason'] === 'back_check_failed' && $entry['detail'] === 'address_not_allowed@2001:db8:9::1', 'B: reason and refused address of the back-check kept');
    $text = $entry !== null ? PartnerMessages::failedKnock($entry['reason'], $entry['detail']) : '';
    check(str_contains($text, 'could not check the request back') && str_contains($text, '2001:db8:9::1'), 'B: message names the back-check and the address');
    $logged = array_values(array_filter($b->logger->entries, 'isRefusedKnock'));
    check($logged !== [] && ($logged[count($logged) - 1][2]['detail'] ?? '') === 'address_not_allowed@2001:db8:9::1', 'B: warning in the log with the detail');

    // Section in the tab, with the button to remove the entry.
    $html = FailedKnocksSection::render($b->failedKnocks());
    check(str_contains($html, '<code>https://a.example.org</code>') && str_contains($html, '192.0.2.10') && str_contains($html, '2001:db8:9::1') && str_contains($html, 'value="' . PartnerActionHandler::OP_DISMISS_KNOCK . '"') && str_contains($html, 'name="partner" value="' . $aId . '"'), 'tab: entry with address, reason and remove button');
    check(FailedKnocksSection::render([]) === '', 'tab: nothing without entries');

    // A no longer resolves to the IPv6 address: accepted, entry gone.
    $a->dns = [];
    $result = $a->act('knock', $b->url);
    check($result->isOk() && $b->partner($a) !== null && !isset($b->failedKnocks()[$aId]), 'A: request accepted later, entry at B removed');

    // E claims to be the unknown network F: no open request there.
    $e->act('generateKey');
    $answer = $b->receive(knockRequest($e, 'https://f.example.org', $b->url, [
        'protocol' => Config::PROTOCOL_VERSION,
        'request_id' => Protocol::newRequestId(),
        'url' => 'https://f.example.org',
        'name' => 'F',
        'public_key' => base64_encode($e->keys->getPublicKey()),
    ]));
    $entry = $b->failedKnocks()[PartnerStore::idForUrl('https://f.example.org')] ?? null;
    check($answer['body']['error'] === 'back_check_failed' && $entry !== null && $entry['address'] === '192.0.2.50' && $entry['detail'] === 'dns_failed', 'B: false F kept with the IP of E, back-check found no host');

    // Invalid signature: nothing kept.
    $before = count($b->failedKnocks());
    $answer = $b->receive(knockRequest($e, 'https://g.example.org', $b->url, [
        'protocol' => Config::PROTOCOL_VERSION,
        'request_id' => Protocol::newRequestId(),
        'url' => 'https://g.example.org',
        'name' => 'G',
        'public_key' => base64_encode($a->keys->getPublicKey()),
    ]));
    check($answer['status'] === 401 && count($b->failedKnocks()) === $before, 'B: knock with invalid signature not kept');

    // Blocked sender: nothing kept.
    check($b->control('block', [$b->partner($a)['id'], 1])->isOk(), 'B blocks A');
    $a->act('knock', $b->url);
    check(!isset($b->failedKnocks()[$aId]), 'B: request of a blocked partner not kept');

    // Limit, expiry and removal (store directly, at network B).
    $previous = TestNetwork::enter($b);
    $store = new FailedKnockStore();

    for ($i = 0; $i < Config::MAX_FAILED_KNOCKS + 5; $i++) {
        $store->add('https://n' . $i . '.example.org', '', '192.0.2.99', 'not_ready', '');
    }

    $all = $store->all();
    check(count($all) === Config::MAX_FAILED_KNOCKS && isset($all[PartnerStore::idForUrl('https://n' . (Config::MAX_FAILED_KNOCKS + 4) . '.example.org')]) && !isset($all[PartnerStore::idForUrl('https://n0.example.org')]), 'at most MAX_FAILED_KNOCKS kept, newest first');
    $stored = get_site_option(FailedKnockStore::OPTION_NAME);
    $stored['entries'][PartnerStore::idForUrl('https://n24.example.org')]['at'] = time() - Config::FAILED_KNOCK_TTL - 1;
    update_site_option(FailedKnockStore::OPTION_NAME, $stored);
    check(!isset($store->all()[PartnerStore::idForUrl('https://n24.example.org')]), 'expired entry dropped');
    check($store->remove(PartnerStore::idForUrl('https://n23.example.org')) && !$store->remove(PartnerStore::idForUrl('https://n23.example.org')), 'entry removed once');
    TestNetwork::leave($previous);

    check(str_contains(PartnerMessages::failedKnock('back_check_failed', 'not_found'), 'no open request'), 'message: sender has no open request');
    check(Protocol::cleanBackCheckDetail('address_not_allowed@192.0.2.1,2001:db8::1') === 'address_not_allowed@192.0.2.1,2001:db8::1' && Protocol::cleanBackCheckDetail('404') === '404', 'reason of the partner: code, status and addresses kept');
    check(Protocol::cleanBackCheckDetail('x@<b>') === '' && Protocol::cleanBackCheckDetail(['x']) === '' && Protocol::cleanBackCheckDetail('a@' . str_repeat('1', Config::MAX_BACK_CHECK_DETAIL + 1)) === '', 'reason of the partner: markup, other types and too long dropped');
    check(str_contains(PartnerMessages::result(ActionResult::REFUSED, 'back_check_failed|connection_failed'), 'got no connection to this multisite') && str_contains(PartnerMessages::result(ActionResult::REFUSED, 'back_check_failed|404'), 'HTTP status 404'), 'message: other reasons of the partner from the view of the sender');
    check(str_contains(PartnerMessages::result(ActionResult::REFUSED, 'back_check_failed'), 'address ranges or firewall here?'), 'message: without reason of the partner as before');
    check(PartnerMessages::result(ActionResult::KNOCK_DISMISSED, '') === 'The entry was removed.', 'message: entry removed');

    // T asks D; D reaches T at 192.0.2.60 (DNS), but its requests come from
    // 198.51.100.60 (other outgoing address), outside the ranges of T: T
    // refuses the back-check of D and names the address it saw.
    $t = new TestNetwork('t.example.org', '192.0.2.40', $ranges);
    $d = new TestNetwork('d.example.org', '192.0.2.60', $ranges);
    $d->source = '198.51.100.60';
    $result = $t->act('knock', $d->url);
    check($result->getCode() === ActionResult::REFUSED && $result->getDetail() === 'back_check_failed|forbidden@198.51.100.60', 'T: refused by D, with the address T saw D coming from');
    $entry = $d->failedKnocks()[PartnerStore::idForUrl($t->url)] ?? null;
    check($entry !== null && $entry['detail'] === 'forbidden@198.51.100.60', 'D: refused request kept with the address T saw');
    check(str_contains((string)json_encode($d->logger->entries), '"detail":"forbidden@198.51.100.60"'), 'D: address in the log');

    $parties = (new Parties($t->url, new NetworkTransport($t)))->withPartner($d->url, (string)$t->partner($d)['address']);
    $text = PartnerMessages::result($result->getCode(), $result->getDetail(), $parties);
    check(str_contains($text, 'the partner (https://d.example.org, 192.0.2.60) could not check the request back at this multisite (https://t.example.org, 192.0.2.40):'), 'T: message names both sides with URL and IP address');
    check(str_contains($text, 'it came from the address 198.51.100.60 of the partner') && !str_contains($text, 'network function'), 'T: message names the address to allow, not the network function');
    $html = FailedKnocksSection::render($d->failedKnocks(), new Parties($d->url, new NetworkTransport($d)));
    check(str_contains($html, 'This multisite (https://d.example.org, 192.0.2.60) could not check the request back at the sender (https://t.example.org, 192.0.2.40).') && str_contains($html, 'the partner (https://t.example.org, 192.0.2.40) saw the request of this multisite (https://d.example.org, 192.0.2.60) coming from the address 198.51.100.60'), 'D: entry names both sides and the address seen by T');
    check(str_contains(PartnerMessages::result(ActionResult::REFUSED, 'forbidden'), 'does not allow the address the request of this multisite came from') && !str_contains(PartnerMessages::result(ActionResult::REFUSED, 'forbidden'), '()'), 'message without address and without parties: no empty parentheses');
    // Button below the reason: only where this multisite can fix it.
    check(AllowAddressAction::addressesToAllow('back_check_failed|forbidden@198.51.100.60') === ['198.51.100.60'] && AllowAddressAction::addressesToAllow('unreachable:address_not_allowed@192.0.2.9,2001:db8::9') === ['192.0.2.9', '2001:db8::9'], 'button: addresses to allow here (refused back-check, partner outside the ranges)');
    check(AllowAddressAction::addressesToAllow('forbidden@198.51.100.60') === [] && AllowAddressAction::addressesToAllow('back_check_failed|address_not_allowed@192.0.2.9') === [] && AllowAddressAction::addressesToAllow('back_check_failed|forbidden@<b>') === [] && AllowAddressAction::addressesToAllow('back_check_failed|blocked@192.0.2.9') === [] && AllowAddressAction::addressesToAllow('other@192.0.2.9') === [], 'button: not for what the partner has to fix, nor for invalid addresses');
    $form = AllowAddressAction::form($result->getDetail(), (string)$t->partner($d)['id'], $d->url);
    check(str_contains($form, 'value="allow_addresses"') && str_contains($form, 'name="addresses" value="198.51.100.60"') && str_contains($form, 'name="note" value="d.example.org"') && str_contains($form, 'Add 198.51.100.60 to the allowed address ranges'), 'button: form with address, partner host as note and label');
    check(!str_contains($html, 'allow_addresses'), 'D: no button for what T has to fix');

    $previous = TestNetwork::enter($t);
    $tLogger = new Logger();
    $allowed = (new AllowAddressAction(new Settings(), $tLogger))->allow('198.51.100.60,<b>,192.0.2.60', 'd.example.org', 1);
    $tRanges = (new Settings())->getAllowedRanges();
    $again = (new AllowAddressAction(new Settings(), new Logger()))->allow('198.51.100.60', 'd.example.org', 1);
    $none = (new AllowAddressAction(new Settings(), new Logger()))->allow('<b>', '', 1);
    TestNetwork::leave($previous);
    check($allowed->isOk() && $allowed->getCode() === ActionResult::ADDRESSES_ALLOWED && $allowed->getDetail() === '198.51.100.60', 'T: address added, already allowed and invalid ones skipped');
    check(end($tRanges) === ['range' => '198.51.100.60', 'note' => 'd.example.org'] && count($tRanges) === 2, 'T: stored as single entry with note');
    check(count($tLogger->entries) === 1 && $tLogger->entries[0][0] === 'audit' && !str_contains((string)json_encode($tLogger->entries), '198.51.100'), 'T: change logged as audit entry, without the address');
    check($again->isOk() && $again->getDetail() === '' && str_contains(PartnerMessages::result($again->getCode(), $again->getDetail()), 'already'), 'T: adding again changes nothing');
    check(!$none->isOk(), 'T: nothing valid to add: failure');
    check(str_contains(PartnerMessages::result($allowed->getCode(), $allowed->getDetail()), '198.51.100.60 was added') , 'T: message names the added address');
    // Next page view of T: settings read again.
    $options = $t->options;
    $t = new TestNetwork('t.example.org', '192.0.2.40', $ranges);
    $t->options = $options;
    $result = $t->act('knock', $d->url);
    check($result->getCode() === ActionResult::REQUEST_SENT, 'T: request accepted by D after the address was added');

    // Own addresses without loopback (/etc/hosts: 127.0.1.1).
    $h = new TestNetwork('h.example.org', '192.0.2.90', $ranges);
    $h->dns = ['127.0.1.1', '192.0.2.90', '::1'];
    check((new Parties($h->url, new NetworkTransport($h)))->own() === ' (https://h.example.org, 192.0.2.90)', 'own addresses without loopback');

    check(Protocol::cleanAddress('198.51.100.60') === '198.51.100.60' && Protocol::cleanAddress('x') === '' && Protocol::cleanAddress(['1.2.3.4']) === '', 'address of a partner answer checked');

    finish('failed-knocks');

    function isRefusedKnock(array $entry): bool {
        return $entry[0] === 'warning' && $entry[1] === 'RRZE-MSM-Network: Pairing request refused';
    }
}
