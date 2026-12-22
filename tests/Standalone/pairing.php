<?php
/**
 * Regression for the pairing (workbook 1.3) between simulated multisites,
 * each with its own options, key, partners and nonces. The transport hands
 * requests to the endpoints of the other multisite, with the sender address
 * of its server; nested requests (back-check during a knock) work as on
 * real servers.
 * - A knocks at B, B confirms (counter request), A confirms: both sides
 *   allow each other, signed pings work in both directions;
 * - refused: foreign address, impersonation (back-check fails), replayed
 *   and passed-on requests, unknown senders, unconfirmed partners, changed
 *   key, foreign request ids, too many knocks;
 * - rejecting informs the partner; expired requests disappear;
 * - scopes: asked for with the knock, granted (all or fewer, never more)
 *   with the confirmation, changed later and reported to the partner;
 *   PartnerAuthenticator::authorize() refuses requests without the scope.
 * Run: php tests/Standalone/pairing.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/test-network.php';

    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Network\AddressRangeList;
    use RRZE\MsmNetwork\Network\ConnectionPolicy;
    use RRZE\MsmNetwork\Network\HttpClient;
    use RRZE\MsmNetwork\Network\HttpResult;
    use RRZE\MsmNetwork\Network\IncomingRequest;
    use RRZE\MsmNetwork\Network\Transport;
    use RRZE\MsmNetwork\Pairing\ActionResult;
    use RRZE\MsmNetwork\Pairing\Messenger;
    use RRZE\MsmNetwork\Pairing\PairingActions;
    use RRZE\MsmNetwork\Pairing\PairingEndpoints;
    use RRZE\MsmNetwork\Pairing\KeyEndpoint;
    use RRZE\MsmNetwork\Pairing\PartnerAuthenticator;
    use RRZE\MsmNetwork\Pairing\PartnerControl;
    use RRZE\MsmNetwork\Pairing\PartnerStore;
    use RRZE\MsmNetwork\Pairing\Scopes;
    use RRZE\MsmNetwork\Admin\ScopeFields;
    use RRZE\MsmNetwork\Pairing\Protocol;
    use RRZE\MsmNetwork\Rest\RestRoutes;
    use RRZE\MsmNetwork\Security\KeyStore;
    use RRZE\MsmNetwork\Security\NonceStore;
    use RRZE\MsmNetwork\Security\RequestSignature;
    use RRZE\MsmNetwork\Settings;
    use RRZE\MsmNetwork\Support\NetworkLock;
    use RRZE\MultisiteManager\Extension\Api;
    use RRZE\MultisiteManager\Extension\Logger;


    $ranges = "192.0.2.0/24\n2001:db8::/48";
    $a = new TestNetwork('a.example.org', '192.0.2.10', $ranges);
    $b = new TestNetwork('b.example.org', '192.0.2.20', $ranges);
    $d = new TestNetwork('d.example.org', '192.0.2.40', $ranges);
    // Outside the ranges of A and B, but allows them.
    $c = new TestNetwork('c.example.org', '203.0.113.30', $ranges . "\n203.0.113.0/24");
    // Inside the ranges, plays the attacker.
    $e = new TestNetwork('e.example.org', '192.0.2.50', $ranges);

    // A knocks at B.
    $result = $a->act('knock', 'https://B.example.org/');
    check($result->getCode() === ActionResult::REQUEST_SENT, 'A: request sent (' . $result->getCode() . ':' . $result->getDetail() . ')');
    check($a->getOption(KeyStore::OPTION_NAME) !== null, 'A: key created with the first request');
    $aB = $a->partner($b);
    $bA = $b->partner($a);
    check($aB !== null && $aB['outbound'] === PartnerStore::OUTBOUND_REQUESTED && $aB['public_key'] !== '', 'A: B requested, key of B learnt from the answer');
    check($bA !== null && $bA['inbound'] === PartnerStore::INBOUND_PENDING && $bA['inbound_address'] === '192.0.2.10' && $bA['name'] === 'Network a.example.org', 'B: request of A waiting, with address and name');
    check($bA !== null && $bA['outbound'] === PartnerStore::OUTBOUND_NONE, 'B: nothing requested from A yet');
    check(count($a->received) === 1 && str_starts_with($a->received[0]->getRoute(), Protocol::ROUTE_OUTGOING), 'B checked the request back at A');
    check($b->logger->count('RRZE-MSM-Network: Pairing request received') === 1 && $a->logger->count('RRZE-MSM-Network: Pairing request sent') === 1, 'audit entries on both sides');
    check($a->act('ping', $aB['id'])->getCode() === ActionResult::PING_NOT_ACCEPTED, 'A: ping before confirmation refused');

    // B confirms: counter request to A (variant b).
    $result = $b->act('confirm', $bA['id']);
    check($result->getCode() === ActionResult::CONFIRMED, 'B: confirmed (' . $result->getCode() . ':' . $result->getDetail() . ')');
    $aB = $a->partner($b);
    $bA = $b->partner($a);
    check($bA['inbound'] === PartnerStore::INBOUND_ACCEPTED && $bA['outbound'] === PartnerStore::OUTBOUND_REQUESTED, 'B: A allowed, counter request sent');
    check($aB['outbound'] === PartnerStore::OUTBOUND_ACCEPTED && $aB['inbound'] === PartnerStore::INBOUND_PENDING, 'A: B allowed A, counter request of B waiting');
    check($b->act('confirm', $bA['id'])->getCode() === ActionResult::NOT_PENDING, 'B: confirming twice refused');

    // A confirms the counter request: B learns it by a signed status.
    $result = $a->act('confirm', $aB['id']);
    check($result->getCode() === ActionResult::CONFIRMED, 'A: counter request confirmed (' . $result->getCode() . ':' . $result->getDetail() . ')');
    $aB = $a->partner($b);
    $bA = $b->partner($a);
    check($aB['inbound'] === PartnerStore::INBOUND_ACCEPTED && $aB['outbound'] === PartnerStore::OUTBOUND_ACCEPTED, 'A: paired in both directions');
    check($bA['inbound'] === PartnerStore::INBOUND_ACCEPTED && $bA['outbound'] === PartnerStore::OUTBOUND_ACCEPTED, 'B: paired in both directions');
    check($aB['outbound_requested_by'] === 1 && $aB['outbound_decided_at'] > 0 && $aB['inbound_decided_by'] === 1 && $aB['inbound_decided_at'] > 0, 'A: who sent the request, when B allowed it (counter request), who allowed B here and when');
    check($bA['outbound_requested_by'] === 1 && $bA['outbound_decided_at'] > 0 && $bA['inbound_decided_by'] === 1 && $bA['inbound_decided_at'] > 0, 'B: who confirmed and sent the counter request, when A allowed it (status)');
    check($a->act('ping', $aB['id'])->getCode() === ActionResult::PING_OK && $b->act('ping', $bA['id'])->getCode() === ActionResult::PING_OK, 'signed pings work in both directions');
    check($a->act('knock', 'https://b.example.org')->getCode() === ActionResult::ALREADY_PAIRED, 'A: knocking at a paired partner refused');
    check($a->act('knock', 'https://a.example.org')->getCode() === ActionResult::OWN_URL, 'A: knocking at itself refused');
    check($a->act('knock', 'http://b.example.org')->getCode() === ActionResult::INVALID_URL, 'A: HTTP address refused');

    // Scopes of the pairing: default asked for, all requested granted.
    check($aB['outbound_scopes_requested'] === Config::DEFAULT_REQUESTED_SCOPES && $bA['inbound_scopes'] === Config::DEFAULT_REQUESTED_SCOPES, 'B granted A the scopes asked for');
    check($aB['outbound_scopes'] === Config::DEFAULT_REQUESTED_SCOPES, 'A: scopes granted by B learnt from the counter request');
    check($bA['outbound_scopes'] === Config::DEFAULT_REQUESTED_SCOPES && $aB['inbound_scopes'] === Config::DEFAULT_REQUESTED_SCOPES, 'B: scopes granted by A learnt from the status');
    check($b->authorizeFrom($a, '/test', '') === 'ok' && $b->authorizeFrom($a, '/test', 'inventory:read') === 'ok', 'B: A allowed with granted scope');
    check($b->actWith('changeScopes', [$bA['id'], 1, ['inventory:read']])->isOk() && $b->authorizeFrom($a, '/test', 'views:read') === 'missing_scope', 'B: A refused without the scope');
    check($b->authorizeFrom($d, '/test', '') === 'unknown_sender', 'B: unknown multisite refused');
    check($b->logger->count('RRZE-MSM-Network: Partner request refused', 'warning') >= 2 && $b->logger->count('RRZE-MSM-Network: Partner request refused') === 0, 'B: refused partner requests logged as warning');

    // Replay of a captured request, and passing it on to a third multisite.
    $captured = $b->received[count($b->received) - 1];
    check($captured->getRoute() === Protocol::ROUTE_PING && $b->receive($captured)['body']['error'] === RequestSignature::RESULT_REPLAYED, 'captured ping of A replayed at B: refused');
    check($d->receive($captured)['body']['error'] === 'unknown_sender', 'ping of A for B passed on to D (A unknown there): refused');
    $dPairedWithA = $d->act('knock', 'https://a.example.org');
    $dA = $d->partner($a);
    // D knows the key of A now; even if D had allowed A, the ping for B fails.
    $d->setOption(PartnerStore::OPTION_NAME, ['version' => 1, 'partners' => [$dA['id'] => array_merge($dA, ['inbound' => PartnerStore::INBOUND_ACCEPTED])]]);
    $forwarded = new IncomingRequest($captured->getMethod(), $captured->getRoute(), [
        RequestSignature::HEADER_SENDER => $captured->getHeader(RequestSignature::HEADER_SENDER),
        RequestSignature::HEADER_TIMESTAMP => $captured->getHeader(RequestSignature::HEADER_TIMESTAMP),
        RequestSignature::HEADER_NONCE => $captured->getHeader(RequestSignature::HEADER_NONCE),
        RequestSignature::HEADER_SIGNATURE => $captured->getHeader(RequestSignature::HEADER_SIGNATURE),
    ], $captured->getBody(), '192.0.2.10');
    check($d->receive($forwarded)['body']['error'] === RequestSignature::RESULT_INVALID, 'ping of A for B at D, even with A known there: signature not valid for D');

    // Foreign address.
    $result = $c->act('knock', 'https://b.example.org');
    check($result->getCode() === ActionResult::REFUSED && $result->getDetail() === 'forbidden@203.0.113.30', 'C outside the ranges of B: refused, with the address B saw');
    check($result->getPartnerUrl() === 'https://b.example.org', 'C: result names the partner');
    check($b->partner($c) === null, 'B: nothing stored for C');
    check($c->partner($b)['outbound'] === PartnerStore::OUTBOUND_FAILED && $c->partner($b)['outbound_error'] === 'refused:forbidden@203.0.113.30', 'C: failed request stored as failed, with reason');
    check($c->logger->count('RRZE-MSM-Network: Pairing request failed', 'warning') === 1 && $c->logger->count('RRZE-MSM-Network: Pairing request sent') === 0, 'C: failed request logged as warning, not as sent');

    // Impersonation: E claims to be A, signs with its own key.
    $e->act('generateKey');
    $fake = knockRequest($e, $a->url, $b->url, [
        'protocol' => Config::PROTOCOL_VERSION,
        'request_id' => Protocol::newRequestId(),
        'url' => $a->url,
        'name' => 'Network a.example.org',
        'public_key' => base64_encode($e->keys->getPublicKey()),
        'reply_to' => '',
    ]);
    $answer = $b->receive($fake);
    check($answer['status'] === 409 && $answer['body']['error'] === 'key_mismatch', 'E as A with another key at B (A known): refused');
    $answer = $d->receive(knockRequest($e, 'https://f.example.org', $d->url, [
        'protocol' => Config::PROTOCOL_VERSION,
        'request_id' => Protocol::newRequestId(),
        'url' => 'https://f.example.org',
        'name' => 'F',
        'public_key' => base64_encode($e->keys->getPublicKey()),
    ]));
    check($answer['status'] === 403 && $answer['body']['error'] === 'back_check_failed', 'E as unknown F: back-check fails');
    $answer = $d->receive(knockRequest($e, $b->url, $d->url, [
        'protocol' => Config::PROTOCOL_VERSION,
        'request_id' => Protocol::newRequestId(),
        'url' => $b->url,
        'name' => 'B',
        'public_key' => base64_encode($e->keys->getPublicKey()),
    ]));
    check($answer['status'] === 403 && $answer['body']['error'] === 'back_check_failed', 'E as B (unknown at D): back-check at B fails');
    check($d->partner($b) === null, 'D: nothing stored for the false B');
    check($d->logger->count('RRZE-MSM-Network: Pairing request refused', 'warning') >= 2 && $d->logger->count('RRZE-MSM-Network: Pairing request refused') === 0, 'refused knocks logged as warning');

    // Status for a request id that is not ours.
    $previous = TestNetwork::enter($b);
    $body = (string)json_encode(['protocol' => Config::PROTOCOL_VERSION, 'request_id' => Protocol::newRequestId(), 'status' => 'rejected']);
    $statusRequest = new IncomingRequest('POST', Protocol::ROUTE_STATUS, RequestSignature::createHeaders($b->keys, 'POST', Protocol::ROUTE_STATUS, $body, $b->url, $a->url, time()), $body, $b->address);
    TestNetwork::leave($previous);
    $answer = $a->receive($statusRequest);
    check($answer['status'] === 409 && $a->partner($b)['outbound'] === PartnerStore::OUTBOUND_ACCEPTED, 'status for a foreign request id: refused, state unchanged');

    // Changing the scopes: effective at once, the partner learns it.
    $bA = $b->partner($a);
    $result = $b->actWith('changeScopes', [$bA['id'], 1, ['views:read', 'inventory:read', 'admin:everything', 'site:export']]);
    check($result->getCode() === ActionResult::SCOPES_CHANGED, 'B: scopes of A changed (' . $result->getCode() . ':' . $result->getDetail() . ')');
    check($b->partner($a)['inbound_scopes'] === ['inventory:read', 'views:read'] && $a->partner($b)['outbound_scopes'] === ['inventory:read', 'views:read'], 'more scopes than asked for may be granted; unknown ones (also site:export, no endpoint yet) dropped; A informed');
    check($b->authorizeFrom($a, '/test', 'views:read') === 'ok' && $b->authorizeFrom($a, '/test', 'site:export') === 'missing_scope', 'B: A allowed with the new scope, never with site:export');
    $b->options[PartnerStore::OPTION_NAME]['partners'][$bA['id']]['inbound_scopes'][] = 'site:export';
    check(!in_array('site:export', $b->partner($a)['inbound_scopes'], true), 'B: site:export stored by an older version is dropped on reading');
    $a->options[PartnerStore::OPTION_NAME]['partners'][$aB['id']]['outbound_decided_at'] = 12345;
    check($b->actWith('changeScopes', [$bA['id'], 1, []])->getCode() === ActionResult::SCOPES_CHANGED && $a->partner($b)['outbound_scopes'] === [], 'B: all scopes of A withdrawn, A informed');
    check($a->partner($b)['outbound_decided_at'] === 12345, 'A: time of the decision of B kept on a change of scopes');
    check($b->authorizeFrom($a, '/test', 'inventory:read') === 'missing_scope' && $b->authorizeFrom($a, '/test', '') === 'ok', 'B: A without scopes, still paired');
    check($a->act('ping', $a->partner($b)['id'])->getCode() === ActionResult::PING_OK && $a->partner($b)['outbound_scopes'] === [], 'A: ping reports the scopes of B');
    check($b->logger->count('RRZE-MSM-Network: Partner scopes changed') === 3, 'B: changes of scopes logged');

    // Rejecting: D asked A above; A rejects and D learns it.
    $aD = $a->partner($d);
    check($dPairedWithA->getCode() === ActionResult::REQUEST_SENT && $aD['inbound'] === PartnerStore::INBOUND_PENDING, 'A: request of D waiting');
    check($a->act('reject', $aD['id'])->getCode() === ActionResult::REJECTED, 'A: rejected D');
    check($a->partner($d)['inbound'] === PartnerStore::INBOUND_REJECTED && $d->partner($a)['outbound'] === PartnerStore::OUTBOUND_REJECTED, 'D: rejection received');
    check($d->act('ping', $d->partner($a)['id'])->getCode() === ActionResult::PING_NOT_ACCEPTED, 'D: ping after rejection refused');

    check($a->actWith('changeScopes', [$a->partner($d)['id'], 1, ['inventory:read']])->getCode() === ActionResult::NOT_ACCEPTED, 'A: scopes of a rejected partner cannot be changed');

    // Fewer scopes granted than asked for, never more; counter request
    // without scopes.
    $h = new TestNetwork('h.example.org', '192.0.2.80', $ranges);
    $k = new TestNetwork('k.example.org', '192.0.2.90', $ranges);
    check($h->actWith('knock', ['https://k.example.org', 1, ['views:read', 'inventory:read']])->getCode() === ActionResult::REQUEST_SENT, 'H: asked K for two scopes');
    $kH = $k->partner($h);
    check($kH['inbound_scopes_requested'] === ['inventory:read', 'views:read'], 'K: scopes asked for by H stored');
    check($k->actWith('confirm', [$kH['id'], 1, ['views:read'], []])->getCode() === ActionResult::CONFIRMED, 'K: confirmed with one scope, counter request without scopes');
    check($k->partner($h)['inbound_scopes'] === ['views:read'] && $h->partner($k)['outbound_scopes'] === ['views:read'], 'H: only the granted scope');
    check($h->partner($k)['inbound_scopes_requested'] === [], 'H: counter request of K asks for nothing');
    $hK = $h->partner($k);
    check($h->actWith('confirm', [$hK['id'], 1, ['inventory:read'], null])->getCode() === ActionResult::CONFIRMED, 'H: confirmed the counter request');
    check($h->partner($k)['inbound_scopes'] === [] && $k->partner($h)['outbound_scopes'] === [], 'H: nothing granted that K did not ask for');
    check($h->act('knock', 'https://k.example.org')->getCode() === ActionResult::ALREADY_PAIRED, 'H: paired with K');

    // Rejection that does not reach the partner (it removed this side meanwhile).
    $l = new TestNetwork('l.example.org', '192.0.2.100', $ranges);
    $h->act('knock', 'https://l.example.org');
    $h->act('remove', $h->partner($l)['id']);
    check($l->act('reject', $l->partner($h)['id'])->getCode() === ActionResult::REJECTED, 'L: rejected the request of H');
    check($l->logger->count('RRZE-MSM-Network: Partner not informed of rejection', 'warning') === 1, 'L: rejection not delivered, logged as warning');

    // Stored records: scope lists filtered, granted ones only while allowed.
    $stored = $k->getOption(PartnerStore::OPTION_NAME);
    $hId = PartnerStore::idForUrl($h->url);
    unset($stored['partners'][$hId]['inbound_scopes_requested']);
    $stored['partners'][$hId]['outbound_scopes'] = ['views:read', 'root'];
    $k->setOption(PartnerStore::OPTION_NAME, $stored);
    check($k->partner($h)['inbound_scopes_requested'] === [] && $k->partner($h)['outbound_scopes'] === ['views:read'], 'K: record without scope fields (format 1) read with empty lists, unknown scope dropped');
    $stored['partners'][$hId]['inbound'] = PartnerStore::INBOUND_PENDING;
    $stored['partners'][$hId]['inbound_scopes'] = ['views:read'];
    $k->setOption(PartnerStore::OPTION_NAME, $stored);
    check($k->partner($h)['inbound_scopes'] === [], 'K: no granted scopes while the request waits');

    check(Scopes::filter(['x', 'views:read', 'inventory:read', 'views:read', 'site:export']) === ['inventory:read', 'views:read'] && Scopes::filter('views:read') === [], 'Scopes::filter keeps known scopes only, in fixed order');
    check(Scopes::filter(['site:export', 'views:read', 'partners:read', 'inventory:read']) === ['inventory:read', 'partners:read', 'views:read'], 'Scopes::filter knows partners:read and views:read, in fixed order');
    check(Config::DEFAULT_REQUESTED_SCOPES === Config::SCOPES, 'all scopes preselected when asking a partner');
    check(ScopeFields::read(['scopes' => ['views:read', ['x']]], 'scopes') === null, 'form: group without marker is "not sent"');
    check(ScopeFields::read(['scopes_sent' => '1'], 'scopes') === [] && ScopeFields::read(['scopes_sent' => '1', 'scopes' => 'views:read'], 'scopes') === [], 'form: nothing ticked is an empty list');
    check(ScopeFields::read(['grant_sent' => '1', 'grant' => ['views:read', ['x'], 'admin']], 'grant') === ['views:read'], 'form: only known scopes taken');

    // Changed key: A loses its key, makes a new one and asks B again. The
    // services of $a cache the old key, so a fresh A (as in the next
    // WordPress request) takes over A's storage.
    $a->act('remove', $a->partner($b)['id']);
    check($a->partner($b) === null, 'A: B removed');
    $a->setOption(KeyStore::OPTION_NAME, null);
    $a2 = new TestNetwork('a.example.org', '192.0.2.10', $ranges);
    $a2->options = $a->options;
    check($a2->act('generateKey')->getCode() === ActionResult::KEY_GENERATED, 'A: new key');
    $result = $a2->act('knock', 'https://b.example.org');
    check($result->getCode() === ActionResult::REFUSED && $result->getDetail() === 'key_mismatch', 'B refuses A with a changed key (' . $result->getDetail() . ')');

    // Rate limit per address.
    $f = new TestNetwork('f.example.org', '192.0.2.60', $ranges);
    for ($i = 0; $i < Config::MAX_KNOCKS_PER_ADDRESS; $i++) {
        $f->act('knock', 'https://d.example.org');
    }
    $result = $f->act('knock', 'https://d.example.org');
    check($result->getCode() === ActionResult::REFUSED && $result->getDetail() === 'rate_limited', 'too many knocks from one address: refused');

    // Expired incoming request.
    $stored = $d->getOption(PartnerStore::OPTION_NAME);
    $fId = PartnerStore::idForUrl($f->url);
    check(isset($stored['partners'][$fId]) && $stored['partners'][$fId]['inbound'] === PartnerStore::INBOUND_PENDING, 'D: request of F waiting');
    $stored['partners'][$fId]['inbound_requested_at'] = time() - Config::PAIRING_REQUEST_TTL - 1;
    $d->setOption(PartnerStore::OPTION_NAME, $stored);
    check($d->partner($f) === null, 'D: expired request of F dropped');

    // Network function off: endpoints refuse, nothing is sent.
    $b->setOption(Settings::OPTION_NAME, ['version' => Config::SETTINGS_FORMAT_VERSION, 'enabled' => false, 'allowed_ranges' => [], 'trusted_proxies' => []]);
    $g = new TestNetwork('g.example.org', '192.0.2.70', $ranges);
    $g->options[Settings::OPTION_NAME]['enabled'] = true;
    $b2 = new TestNetwork('b.example.org', '192.0.2.20', $ranges);
    $b2->options = $b->options;
    $result = $g->act('knock', 'https://b.example.org');
    check($result->getCode() === ActionResult::REFUSED && $result->getDetail() === 'forbidden@192.0.2.70', 'B switched off: knock refused');
    check($b2->act('knock', 'https://g.example.org')->getCode() === ActionResult::DISABLED, 'B switched off: B sends nothing');

    // Blocking: P and Q pair; Q blocks P.
    $p = new TestNetwork('p.example.org', '192.0.2.110', $ranges);
    $q = new TestNetwork('q.example.org', '192.0.2.120', $ranges);
    $r = new TestNetwork('r.example.org', '192.0.2.130', $ranges);
    pairNetworks($p, $q);
    pairNetworks($p, $r);
    check($p->partner($q)['outbound'] === PartnerStore::OUTBOUND_ACCEPTED && $q->partner($p)['outbound'] === PartnerStore::OUTBOUND_ACCEPTED, 'P and Q paired');
    $qP = $q->partner($p);
    check($q->control('block', [$qP['id'], 1])->getCode() === ActionResult::PARTNER_BLOCKED_HERE, 'Q: P blocked');
    check($q->partner($p)['blocked'] && $q->partner($p)['inbound_scopes'] === Config::DEFAULT_REQUESTED_SCOPES, 'Q: block stored, state and scopes kept');
    check($p->partner($q)['outbound'] === PartnerStore::OUTBOUND_BLOCKED && $p->partner($q)['outbound_scopes'] === [], 'P: learnt that Q blocked it');
    check($q->authorizeFrom($p, '/test', '') === 'blocked' && $q->authorizeFrom($p, '/test', 'inventory:read') === 'blocked', 'Q: requests of P refused');
    $result = $p->act('ping', $p->partner($q)['id']);
    check($result->getCode() === ActionResult::PING_NOT_ACCEPTED && $result->getDetail() === 'blocked', 'P: ping refused as blocked');
    $received = count($p->received);
    $result = $p->act('knock', 'https://q.example.org');
    check($result->getCode() === ActionResult::REFUSED && $result->getDetail() === 'blocked' && count($p->received) === $received, 'P: knocking again refused, without back-check');
    check($p->partner($q)['outbound'] === PartnerStore::OUTBOUND_BLOCKED, 'P: still shown as blocked by Q after the refused knock');
    check($q->act('ping', $qP['id'])->getCode() === ActionResult::BLOCKED && $q->act('knock', 'https://p.example.org')->getCode() === ActionResult::BLOCKED, 'Q: sends nothing to a blocked partner');
    check($q->actWith('changeScopes', [$qP['id'], 1, ['views:read']])->getCode() === ActionResult::BLOCKED && $q->act('remove', $qP['id'])->getCode() === ActionResult::BLOCKED, 'Q: scopes and removal refused while blocked');
    check($q->control('block', [$qP['id'], 1])->getCode() === ActionResult::BLOCKED, 'Q: blocking twice refused');
    check($q->logger->count('RRZE-MSM-Network: Partner blocked') === 1 && $q->logger->count('RRZE-MSM-Network: Partner request refused', 'warning') >= 2, 'Q: block on the info channel, refusals as warning');

    // Unblocking: previous state and scopes apply again, P learns it.
    check($q->control('unblock', [$qP['id'], 1])->getCode() === ActionResult::UNBLOCKED, 'Q: P unblocked');
    check($p->partner($q)['outbound'] === PartnerStore::OUTBOUND_ACCEPTED && $p->partner($q)['outbound_scopes'] === Config::DEFAULT_REQUESTED_SCOPES, 'P: allowed again with the previous scopes');
    check($q->authorizeFrom($p, '/test', 'inventory:read') === 'ok' && $p->act('ping', $p->partner($q)['id'])->getCode() === ActionResult::PING_OK, 'P: requests accepted again');
    check($q->control('unblock', [$qP['id'], 1])->getCode() === ActionResult::NOT_BLOCKED, 'Q: unblocking twice refused');

    // A block is kept even if no other state is left.
    $stored = $q->getOption(PartnerStore::OPTION_NAME);
    $stored['partners'][$qP['id']] = array_merge($stored['partners'][$qP['id']], ['inbound' => 'none', 'outbound' => 'none', 'blocked' => true]);
    $q->setOption(PartnerStore::OPTION_NAME, $stored);
    check($q->partner($p) !== null && $q->partner($p)['blocked'], 'Q: blocked record without other state kept');
    $stored['partners'][$qP['id']]['blocked'] = false;
    $q->setOption(PartnerStore::OPTION_NAME, $stored);
    check($q->partner($p) === null, 'Q: record without state and without block dropped');
    $p->act('remove', $p->partner($q)['id']);
    pairNetworks($p, $q);
    check($p->partner($q)['outbound'] === PartnerStore::OUTBOUND_ACCEPTED && $q->partner($p)['inbound'] === PartnerStore::INBOUND_ACCEPTED, 'P and Q paired again');

    // Key change: R blocks P, so R cannot receive the new key.
    $oldKey = $p->keys->getPublicKey();
    $rP = $r->partner($p);
    $r->control('block', [$rP['id'], 1]);
    $result = $p->control('rotateKey', [1]);
    check($result->getCode() === ActionResult::PARTIAL && $result->getDetail() === '1', 'P: key changed, one partner not reached (' . $result->getCode() . ':' . $result->getDetail() . ')');
    check($p->keys->getPublicKey() !== $oldKey && $p->keys->getPreviousPublicKey() === $oldKey && $p->keys->getPreviousExpiry() > time(), 'P: new key, previous kept');
    check($q->partner($p)['public_key'] === base64_encode($p->keys->getPublicKey()) && $q->partner($p)['previous_public_key'] === base64_encode($oldKey), 'Q: new key of P stored, old one kept for repetitions');
    check(!$p->partner($q)['key_pending'] && $p->partner($r)['key_pending'], 'P: Q confirmed, R open');
    check($q->logger->count('RRZE-MSM-Network: Partner key changed') === 1 && $p->logger->count('RRZE-MSM-Network: Signing key changed') === 1 && $p->logger->count('RRZE-MSM-Network: Key delivery failed', 'warning') === 1, 'key change logged on both sides');
    check($p->act('ping', $p->partner($q)['id'])->getCode() === ActionResult::PING_OK, 'P: ping to Q with the new key');
    check($p->control('rotateKey', [1])->getCode() === ActionResult::ROTATION_PENDING, 'P: second key change refused while one is open');
    check($p->act('knock', 'https://r.example.org')->getCode() === ActionResult::KEY_UPDATE_PENDING, 'P: no knock with the new key at a partner that does not know it');

    // R unblocks P: P is served with the previous key, then gets the new one.
    $r->control('unblock', [$rP['id'], 1]);
    check($p->partner($r)['outbound'] === PartnerStore::OUTBOUND_ACCEPTED, 'R: unblocked P, P informed');
    check($p->act('ping', $p->partner($r)['id'])->getCode() === ActionResult::PING_OK, 'P: ping to R signed with the previous key');
    check($p->actWith('changeScopes', [$p->partner($r)['id'], 1, ['inventory:read', 'views:read']])->getCode() === ActionResult::SCOPES_CHANGED && $r->partner($p)['outbound_scopes'] === ['inventory:read', 'views:read'], 'P: status message to R signed with the previous key');
    $snapshot = $p->options;
    check($p->control('sendKey', ['', 1])->getCode() === ActionResult::KEY_SENT, 'P: new key sent to R');
    check($r->partner($p)['public_key'] === base64_encode($p->keys->getPublicKey()) && !$p->keys->hasPrevious() && $p->logger->count('RRZE-MSM-Network: Previous signing key deleted') === 1, 'R: new key stored; P: previous key deleted');
    check($p->control('sendKey', ['', 1])->getCode() === ActionResult::NO_KEY_UPDATE, 'P: nothing left to send');

    // Lost answer: P did not learn that R stored the new key.
    $p2 = new TestNetwork('p.example.org', '192.0.2.110', $ranges);
    $p2->options = $snapshot;
    $result = $p2->act('ping', $p2->partner($r)['id']);
    check($result->getCode() === ActionResult::PING_NOT_ACCEPTED && $result->getDetail() === RequestSignature::RESULT_INVALID, 'R: old key of P no longer accepted for other requests');
    check($p2->control('sendKey', [$p2->partner($r)['id'], 1])->getCode() === ActionResult::KEY_SENT && !$p2->partner($r)['key_pending'], 'P: repeated key message accepted with the old key, change completed');
    check($p2->act('ping', $p2->partner($r)['id'])->getCode() === ActionResult::PING_OK, 'P: ping to R with the new key');

    // Forged key message: proof not signed with the new key.
    $previous = TestNetwork::enter($p2);
    $timestamp = (string)time();
    $nonce = bin2hex(random_bytes(16));
    $body = (string)json_encode(['protocol' => Config::PROTOCOL_VERSION, 'public_key' => base64_encode($e->keys->getPublicKey()), 'proof' => base64_encode($p2->keys->sign(Protocol::keyProof($p2->url, $r->url, $e->keys->getPublicKey(), $timestamp, $nonce)))]);
    $forged = new IncomingRequest('POST', Protocol::ROUTE_KEY, RequestSignature::createHeadersWith($p2->keys, 'POST', Protocol::ROUTE_KEY, $body, $p2->url, $r->url, $timestamp, $nonce, false), $body, $p2->address);
    TestNetwork::leave($previous);
    $answer = $r->receive($forged);
    check($answer['status'] === 400 && $answer['body']['error'] === 'invalid_key_proof' && $r->partner($p2)['public_key'] === base64_encode($p2->keys->getPublicKey()), 'R: key without proof of possession refused, stored key unchanged');
    $answer = $r->receive(new IncomingRequest('POST', Protocol::ROUTE_KEY, [], $body, $e->address));
    check($answer['status'] === 401 && $answer['body']['error'] === 'unknown_sender', 'R: unsigned key message refused');

    // Grace period over: the previous key is not used any more.
    $stored = $p2->getOption(KeyStore::OPTION_NAME);
    $stored['previous'] = ['public_key' => base64_encode($oldKey), 'secret_key' => 'x', 'retired_at' => time() - Config::KEY_ROTATION_GRACE - 1];
    $p2->setOption(KeyStore::OPTION_NAME, $stored);
    $previous = TestNetwork::enter($p2);
    check(!$p2->keys->hasPrevious() && $p2->keys->sign('x', true) === '', 'P: previous key ignored after the grace period');
    TestNetwork::leave($previous);

    // rrze.log: requests and decisions on the info channel (audit), failures
    // as warning, nothing of either kind on the other channel.
    check($a->logger->count('RRZE-MSM-Network: Partner action failed', 'warning') >= 3, 'A: failed actions logged as warning (ping before confirmation, own address, HTTP address, ...)');
    check($a->logger->count('RRZE-MSM-Network: Connection checked') >= 2 && $b->logger->count('RRZE-MSM-Network: Connection checked') >= 1, 'successful connection checks on the info channel');
    check($a->logger->count('RRZE-MSM-Network: Pairing request confirmed') === 1 && $b->logger->count('RRZE-MSM-Network: Pairing request confirmed') === 1 && $a->logger->count('RRZE-MSM-Network: Pairing request rejected by admin') === 1, 'confirmations and rejections on the info channel');
    $wrongChannel = [];
    foreach ([$a, $b, $c, $d, $e, $f, $h, $k, $l, $p, $p2, $q, $r] as $network) {
        foreach ($network->logger->messages('audit') as $message) {
            if (preg_match('/refused|failed|not informed/i', $message)) {
                $wrongChannel[] = $message;
            }
        }
        foreach ($network->logger->messages('warning') as $message) {
            if (!preg_match('/refused|failed|not informed/i', $message)) {
                $wrongChannel[] = $message;
            }
        }
    }
    check($wrongChannel === [], 'no failure on the info channel, no success as warning (' . implode(', ', array_unique($wrongChannel)) . ')');

    // permission_callback: checked once per request, refusals in protocol format.
    check(count(TestNetwork::$allowHeader) > 30 && !in_array(false, TestNetwork::$allowHeader, true), 'second access check of a request (Allow header) gives the same result, nonce not checked again');
    $answer = $b->receive(new IncomingRequest('GET', Protocol::ROUTE_PING, [], '', '203.0.113.99'));
    check($answer['status'] === 403 && $answer['body'] === ['protocol' => Config::PROTOCOL_VERSION, 'error' => 'forbidden'] && ($answer['headers']['Cache-Control'] ?? '') === 'no-store, private', 'refused in permission_callback: protocol format, no-store');
    $answer = $a->receive(new IncomingRequest('GET', Protocol::ROUTE_PING, [], '', '192.0.2.20'));
    check($answer['status'] === 401 && $answer['body']['error'] === 'unknown_sender', 'unsigned ping refused in permission_callback');
    $previous = TestNetwork::enter($a);
    $direct = $a->routes->ping(new WP_REST_Request('GET', Protocol::ROUTE_PING, [], ''));
    $directStatus = $a->routes->status(new WP_REST_Request('POST', Protocol::ROUTE_STATUS, [], '{}'));
    $directKnock = $a->routes->knock(new WP_REST_Request('POST', Protocol::ROUTE_PAIR, [], '{}'));
    $directOutgoing = $a->routes->outgoing(new WP_REST_Request('GET', Protocol::ROUTE_OUTGOING . str_repeat('0', 32), [], '', ['request_id' => str_repeat('0', 32)]));
    TestNetwork::leave($previous);
    check($direct->get_status() === 403 && $directStatus->get_status() === 403, 'partner callbacks without a passed access check refuse');
    check($directKnock->get_status() === 403 && $directOutgoing->get_status() === 403 && $directKnock->get_data()['error'] === 'forbidden', 'pairing callbacks without a passed access check refuse');

    finish('pairing');
}
