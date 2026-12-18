<?php
/**
 * Regression for the inventory exchange (stage 2) between simulated
 * multisites (tests/Support/test-network.php):
 * - A, allowed by B with inventory:read, retrieves B's inventory (cron run
 *   and button): name, address, admin email, websites, themes, plugins,
 *   storage, taken from the stored MSM snapshot of B;
 * - before the first dashboard run of B the counts are null;
 * - logging: B logs every request (audit), A logs a change of state (first
 *   answer, failure, recovery) always and repetitions only as info;
 * - a failing partner keeps its last inventory with the error;
 * - without the scope, blocked or removed: no request, stored inventory
 *   deleted; B refuses a request without the scope;
 * - answers are checked: foreign address, wrong types, markup in the name,
 *   invalid email.
 * Run: php tests/Standalone/inventory.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/test-network.php';

    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Inventory\InventoryAnswer;
    use RRZE\MsmNetwork\Inventory\InventoryFetcher;
    use RRZE\MsmNetwork\Pairing\ActionResult;
    use RRZE\MsmNetwork\Network\IncomingRequest;
    use RRZE\MsmNetwork\Pairing\Protocol;
    use RRZE\MsmNetwork\Security\RequestSignature;

    /** Signed GET /inventory of $sender, received by $receiver through its routes. */
    function inventoryRequest(TestNetwork $sender, TestNetwork $receiver): array {
        $previous = TestNetwork::enter($sender);
        $headers = RequestSignature::createHeaders($sender->keys, 'GET', Protocol::ROUTE_INVENTORY, '', $sender->url, $receiver->url, time());

        TestNetwork::leave($previous);

        return $receiver->receive(new IncomingRequest('GET', Protocol::ROUTE_INVENTORY, $headers, '', $sender->address));
    }

    $ranges = '192.0.2.0/24';
    $a = new TestNetwork('a.example.org', '192.0.2.10', $ranges);
    $b = new TestNetwork('b.example.org', '192.0.2.20', $ranges);
    $c = new TestNetwork('c.example.org', '192.0.2.30', $ranges);
    pairNetworks($a, $b);
    pairNetworks($a, $c);
    $b->setOption('admin_email', 'webmaster@b.example.org');
    $b->inventory->snapshot = [
        'recorded_at' => 1766000000,
        'websites_total' => 120,
        'websites_active' => 110,
        'plugin_count' => 80,
        'theme_count' => 12,
        'database_bytes' => 3000000000,
        'space_used_bytes' => 9000000000,
        'filesystem_bytes' => 10000000000,
    ];

    check(InventoryFetcher::isEligible($a->partner($b)), 'A may read the inventory of B (default scope)');

    // Cron run: all partners.
    $a->fetchInventory();
    $entry = $a->inventoryOf($b);
    check($entry !== null && $entry['error'] === '' && $entry['fetched_at'] > 0, 'A: inventory of B stored');
    check($entry['data'] === [
        'name' => 'Network b.example.org',
        'url' => 'https://b.example.org',
        'admin_email' => 'webmaster@b.example.org',
        'recorded_at' => 1766000000,
        'websites_total' => 120,
        'websites_active' => 110,
        'plugins' => 80,
        'themes' => 12,
        'uploads_bytes' => 10000000000,
        'database_bytes' => 3000000000,
    ], 'A: name, address, admin email, counts and storage of B (uploads from the storage analysis)');
    check($a->inventoryOf($c)['data']['websites_total'] === null && $a->inventoryOf($c)['data']['uploads_bytes'] === null && $a->inventoryOf($c)['error'] === '', 'A: C before its first dashboard run: counts null, no error');
    check($b->logger->count('RRZE-MSM-Network: Partner request') >= 1 && in_array('inventory', array_column(array_column($b->logger->entries, 2), 'endpoint'), true), 'B: request of A logged as audit with endpoint inventory');
    check($a->logger->count('RRZE-MSM-Network: Inventory received') === 2, 'A: first answers of B and C logged as audit');

    $b->inventory->snapshot['plugin_count'] = 81;
    $b->inventory->snapshot['filesystem_bytes'] = null;
    $a->fetchInventory();
    check($a->inventoryOf($b)['data']['plugins'] === 81 && $a->inventoryOf($b)['data']['uploads_bytes'] === 9000000000, 'A: second run updates; without storage analysis the WordPress value');
    check($a->logger->count('RRZE-MSM-Network: Inventory received') === 2 && $a->logger->count('RRZE-MSM-Network: Inventory received', 'info') === 2, 'A: repeated success only as info');

    // B unreachable: last inventory kept, one warning, then info, recovery audit.
    $address = $b->address;
    $b->address = '198.51.100.20'; // outside the ranges of A: not contacted
    $a->fetchInventory();
    $entry = $a->inventoryOf($b);
    check(str_starts_with($entry['error'], ActionResult::UNREACHABLE . ':') && $entry['data']['plugins'] === 81, 'A: B unreachable, last inventory kept with the error');
    $a->fetchInventory();
    check($a->logger->count('RRZE-MSM-Network: Inventory retrieval failed', 'warning') === 1 && $a->logger->count('RRZE-MSM-Network: Inventory retrieval failed', 'info') === 1, 'A: first failure as warning, repetition as info');
    check($a->inventoryOf($c)['error'] === '', 'A: C not affected by the failure of B');
    $b->address = $address;
    $result = $a->fetchInventory($a->partner($b)['id']);
    check($result->getCode() === ActionResult::INVENTORY_RECEIVED && $a->inventoryOf($b)['error'] === '', 'A: button after recovery');

    // Scope withdrawn: B refuses, A no longer asks and deletes the inventory.
    check($a->authorizeFrom($c, Protocol::ROUTE_INVENTORY, Config::INVENTORY_SCOPE) === 'ok', 'C: allowed by A with inventory:read');
    $b->actWith('changeScopes', [$b->partner($a)['id'], 1, ['site:export']]);
    check(!InventoryFetcher::isEligible($a->partner($b)), 'A: learnt that B withdrew inventory:read');
    check($b->authorizeFrom($a, Protocol::ROUTE_INVENTORY, Config::INVENTORY_SCOPE) === 'missing_scope', 'B: refuses a request of A without the scope');
    $answer = inventoryRequest($a, $b);
    check($answer['status'] === 403 && ($answer['body']['error'] ?? '') === 'missing_scope' && !isset($answer['body']['admin_email']), 'B: route GET /inventory refuses A without the scope, no data');
    $answer = inventoryRequest($c, $a);
    check($answer['status'] === 200 && $answer['body']['url'] === 'https://a.example.org' && $answer['body']['plugins'] === null, 'A: route answers C, which A allowed with inventory:read (no snapshot yet: null)');
    $received = count($b->received);
    $a->fetchInventory();
    check($a->inventoryOf($b) === null && count($b->received) === $received, 'A: no request to B, inventory of B deleted');
    check($a->fetchInventory($a->partner($b)['id'])->getCode() === ActionResult::NO_INVENTORY_ACCESS, 'A: button refused without the scope');

    // Blocked or removed partner.
    check($a->control('block', [$a->partner($c)['id'], 1])->isOk(), 'A blocks C');
    $received = count($c->received);
    $a->fetchInventory();
    check($a->inventoryOf($c) === null && count($c->received) === $received, 'A: blocked C not asked, inventory deleted');

    // Answer checks.
    $valid = ['protocol' => Config::PROTOCOL_VERSION, 'url' => 'https://b.example.org', 'name' => 'B', 'admin_email' => 'a@b.example.org', 'recorded_at' => 1, 'websites' => ['total' => 1, 'active' => 1], 'plugins' => 1, 'themes' => 1, 'storage' => ['uploads_bytes' => 1, 'database_bytes' => 1]];
    check(InventoryAnswer::parse($valid, 'https://b.example.org') !== null, 'answer: valid');
    check(InventoryAnswer::parse($valid, 'https://c.example.org') === null, 'answer: address of another network refused');
    check(InventoryAnswer::parse(array_merge($valid, ['protocol' => 99]), 'https://b.example.org') === null, 'answer: other protocol version refused');
    check(InventoryAnswer::parse(array_merge($valid, ['websites' => 'many']), 'https://b.example.org') === null, 'answer: missing structure refused');
    $parsed = InventoryAnswer::parse(array_merge($valid, ['plugins' => -3, 'themes' => '12', 'name' => '<script>x</script>B', 'admin_email' => 'not an email']), 'https://b.example.org');
    check($parsed['plugins'] === null && $parsed['themes'] === null, 'answer: negative numbers and strings become null (not measured)');
    check(!str_contains($parsed['name'], '<') && $parsed['admin_email'] === '', 'answer: markup removed from the name, invalid email dropped');

    finish('inventory');
}
