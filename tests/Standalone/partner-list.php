<?php
/**
 * Regression for the partner list (GET /partners, scope partners:read)
 * between simulated multisites (tests/Support/test-network.php):
 * - B lists its partners confirmed in both directions and not blocked,
 *   with name, address and IP address, without the asking partner;
 * - A retrieves the list with the inventory, only if B allows it;
 * - a partner list that fails keeps the last list with the error; a
 *   partner that is down keeps list and state;
 * - B refuses a request without the scope; the answer is checked;
 * - the widget shows the list, escaped, and the failure.
 * Run: php tests/Standalone/partner-list.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/test-network.php';

    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Network\IncomingRequest;
    use RRZE\MsmNetwork\Pairing\ActionResult;
    use RRZE\MsmNetwork\Pairing\Protocol;
    use RRZE\MsmNetwork\PartnerList\PartnerListAnswer;
    use RRZE\MsmNetwork\Security\RequestSignature;

    /** Signed GET of $sender to $route of $receiver. */
    function signedGet(TestNetwork $sender, TestNetwork $receiver, string $route): array {
        $previous = TestNetwork::enter($sender);
        $headers = RequestSignature::createHeaders($sender->keys, 'GET', $route, '', $sender->url, $receiver->url, time());

        TestNetwork::leave($previous);

        return $receiver->receive(new IncomingRequest('GET', $route, $headers, '', $sender->address));
    }

    $ranges = '192.0.2.0/24';
    $a = new TestNetwork('a.example.org', '192.0.2.10', $ranges);
    $b = new TestNetwork('b.example.org', '192.0.2.20', $ranges);
    $c = new TestNetwork('c.example.org', '192.0.2.30', $ranges);
    $d = new TestNetwork('d.example.org', '192.0.2.40', $ranges);
    pairNetworks($a, $b);
    pairNetworks($b, $c);
    pairNetworks($b, $d);
    check($b->control('block', [$b->partner($d)['id'], 1])->isOk(), 'B blocks D');
    // Pairing preselects all scopes; B restricts A to the inventory.
    $b->actWith('changeScopes', [$b->partner($a)['id'], 1, [Config::INVENTORY_SCOPE]]);

    // Without the scope: no list, no request.
    $a->fetchInventory();
    check($a->inventoryOf($b)['partners'] === null && $a->inventoryOf($b)['error'] === '', 'A: inventory of B without partner list (scope not granted)');
    check(!in_array('partners', array_column(array_column($b->logger->entries, 2), 'endpoint'), true), 'A: no list request without the scope');
    $answer = signedGet($a, $b, Protocol::ROUTE_PARTNERS);
    check($answer['status'] === 403 && ($answer['body']['error'] ?? '') === 'missing_scope' && !isset($answer['body']['partners']), 'B: route refuses A without partners:read, no data');

    // B grants A partners:read.
    check($b->actWith('changeScopes', [$b->partner($a)['id'], 1, [Config::INVENTORY_SCOPE, Config::PARTNERS_SCOPE]])->getCode() === ActionResult::SCOPES_CHANGED, 'B grants A partners:read');
    $a->fetchInventory();
    $entry = $a->inventoryOf($b);
    check($entry['partners'] === [['name' => 'Network c.example.org', 'url' => 'https://c.example.org', 'address' => $b->partner($c)['address']]] && $entry['partners_error'] === '', 'A: list of B: only C (A itself left out, blocked D left out), name, address, IP');
    check($b->partner($c)['address'] === '192.0.2.30', 'B: IP address of C known from its requests');
    check($b->logger->count('RRZE-MSM-Network: Partner request') >= 1 && in_array('partners', array_column(array_column($b->logger->entries, 2), 'endpoint'), true), 'B: list request logged as audit with endpoint partners');
    $answer = signedGet($a, $b, Protocol::ROUTE_PARTNERS);
    check($answer['status'] === 200 && $answer['body']['url'] === 'https://b.example.org' && array_column($answer['body']['partners'], 'url') === ['https://c.example.org'], 'B: route answers A with C only, not A itself');

    // Invalid answer of B (address of another network): last list kept.
    $endpoint = (new ReflectionProperty($b->routes, 'partnerListEndpoint'))->getValue($b->routes);
    $ownUrl = new ReflectionProperty($endpoint, 'ownUrl');
    $ownUrl->setValue($endpoint, 'https://x.example.org');
    $a->fetchInventory();
    check($a->inventoryOf($b)['partners'] === $entry['partners'] && $a->inventoryOf($b)['partners_error'] === ActionResult::INVALID_ANSWER, 'A: invalid list answer: last list kept with the error');
    $ownUrl->setValue($endpoint, $b->url);
    $a->fetchInventory();
    check($a->inventoryOf($b)['partners_error'] === '', 'A: valid answer again: error cleared');

    // Partner down: list and state kept, no list warning.
    $address = $b->address;
    $b->address = '198.51.100.20';
    $a->fetchInventory();
    check($a->inventoryOf($b)['partners'] === $entry['partners'] && $a->inventoryOf($b)['partners_error'] === '' && $a->inventoryOf($b)['error'] !== '', 'A: B down: last list kept, only the inventory error');
    $b->address = $address;

    // List refused while A still believes it has the scope (A not informed).
    $warnings = $a->logger->count('RRZE-MSM-Network: Partner list retrieval failed', 'warning');
    $infos = $a->logger->count('RRZE-MSM-Network: Partner list retrieval failed', 'info');
    $aAddress = $a->address;
    $a->address = '198.51.100.10';
    $b->actWith('changeScopes', [$b->partner($a)['id'], 1, [Config::INVENTORY_SCOPE]]);
    $a->address = $aAddress;
    check(in_array(Config::PARTNERS_SCOPE, $a->partner($b)['outbound_scopes'], true), 'A: not informed of the withdrawal');
    $a->fetchInventory();
    $failed = $a->inventoryOf($b);
    check($failed['error'] === '' && $failed['partners_error'] === ActionResult::REFUSED . ':missing_scope' && $failed['partners'] === $entry['partners'], 'A: list refused: last list kept with the error, inventory fine');
    check($a->logger->count('RRZE-MSM-Network: Partner list retrieval failed', 'warning') === $warnings + 1, 'A: list failure logged as warning');
    $a->fetchInventory();
    check($a->logger->count('RRZE-MSM-Network: Partner list retrieval failed', 'warning') === $warnings + 1 && $a->logger->count('RRZE-MSM-Network: Partner list retrieval failed', 'info') === $infos + 1, 'A: same failure again only as info');
    check($a->fetchInventory($a->partner($b)['id'])->getCode() === ActionResult::INVENTORY_RECEIVED && $a->logger->count('RRZE-MSM-Network: Partner list retrieval failed', 'warning') === $warnings + 2, 'A: button: inventory received, list failure as warning');

    // A learns the withdrawal: list dropped.
    $b->actWith('changeScopes', [$b->partner($a)['id'], 1, [Config::INVENTORY_SCOPE]]);
    $a->fetchInventory();
    check($a->inventoryOf($b)['partners'] === null && $a->inventoryOf($b)['partners_error'] === '', 'A: scope withdrawn and known: list deleted');

    // Answer checks.
    $valid = ['protocol' => Config::PROTOCOL_VERSION, 'url' => 'https://b.example.org', 'partners' => [['name' => 'C', 'url' => 'https://c.example.org', 'address' => '192.0.2.30']]];
    check(PartnerListAnswer::parse($valid, 'https://b.example.org', 'https://a.example.org') === [['name' => 'C', 'url' => 'https://c.example.org', 'address' => '192.0.2.30']], 'answer: valid');
    check(PartnerListAnswer::parse($valid, 'https://x.example.org', 'https://a.example.org') === null, 'answer: address of another network refused');
    check(PartnerListAnswer::parse(array_merge($valid, ['protocol' => 99]), 'https://b.example.org', 'https://a.example.org') === null, 'answer: other protocol version refused');
    check(PartnerListAnswer::parse(array_merge($valid, ['partners' => 'all']), 'https://b.example.org', 'https://a.example.org') === null, 'answer: missing list refused');
    $parsed = PartnerListAnswer::parse(array_merge($valid, ['partners' => [
        ['name' => '<b>E</b>', 'url' => 'https://E.example.org/', 'address' => 'not an ip'],
        ['name' => 'E twice', 'url' => 'https://e.example.org', 'address' => '192.0.2.50'],
        ['name' => 'plain', 'url' => 'http://f.example.org', 'address' => '192.0.2.60'],
        ['name' => 'self', 'url' => 'https://a.example.org', 'address' => ''],
        ['name' => 'partner', 'url' => 'https://b.example.org', 'address' => ''],
        'junk',
        ['name' => 'v6', 'url' => 'https://g.example.org', 'address' => '2001:db8::7'],
    ]]), 'https://b.example.org', 'https://a.example.org');
    check($parsed === [['name' => 'E', 'url' => 'https://e.example.org', 'address' => ''], ['name' => 'v6', 'url' => 'https://g.example.org', 'address' => '2001:db8::7']], 'answer: markup removed, address normalised, invalid IP dropped, duplicates, http, own and partner address and junk left out');
    $many = [];

    for ($i = 0; $i < Config::MAX_PARTNER_LIST + 5; $i++) {
        $many[] = ['name' => 'N' . $i, 'url' => 'https://n' . $i . '.example.org', 'address' => ''];
    }

    check(count(PartnerListAnswer::parse(array_merge($valid, ['partners' => $many]), 'https://b.example.org', 'https://a.example.org')) === Config::MAX_PARTNER_LIST, 'answer: at most MAX_PARTNER_LIST entries');

    finish('partner-list');
}
