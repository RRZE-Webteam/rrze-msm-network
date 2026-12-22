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
 *   invalid email;
 * - installed software (SoftwareSource/SoftwareAnswer): versions, plugins
 *   with network activation and number of websites, themes with parent and
 *   network enabling, must-use plugins; null from older partners; checks
 *   of versions, paths, duplicates and the limit of entries.
 * Run: php tests/Standalone/inventory.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/test-network.php';

    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Inventory\InventoryAnswer;
    use RRZE\MsmNetwork\Inventory\InventoryFetcher;
    use RRZE\MsmNetwork\Inventory\SoftwareAnswer;
    use RRZE\MsmNetwork\Inventory\FiguresAnswer;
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

    $b->software->plugins = [
        'zeta/zeta.php' => ['name' => 'Zeta', 'version' => '2.0.1'],
        'akismet/akismet.php' => ['name' => 'Akismet', 'version' => '5.3'],
        'hello.php' => ['name' => 'Hello <b>Dolly</b>', 'version' => '1.7.2'],
    ];
    $b->software->networkPlugins = ['akismet/akismet.php'];
    $b->software->muPlugins = ['rrze-mu.php' => ['name' => 'RRZE MU', 'version' => '1.0']];
    $b->software->themes = [
        'fau-child' => ['name' => 'FAU Child', 'version' => '1.1', 'parent' => 'fau', 'network' => false],
        'fau' => ['name' => 'FAU', 'version' => '3.2.1', 'parent' => '', 'network' => true],
    ];
    $b->inventory->pluginUsage = ['akismet/akismet.php' => 40, 'zeta/zeta.php' => 3];
    $b->inventory->themeUsage = ['fau' => 90];
    $bFigures = [
        'sites_total' => 120, 'sites_active' => 110, 'users_total' => 900, 'super_admins' => 4,
        'plugins_total' => 3, 'plugins_network_active' => 1, 'themes_total' => 2, 'themes_network_enabled' => 1,
        'storage_used_bytes' => 9000000000, 'storage_volume_bytes' => null, 'storage_capacity_bytes' => 50000000000,
        'site_status' => ['active_public' => 100, 'active_private' => 10, 'archived' => 6, 'blocked' => 1, 'deleted' => 3],
        'operational_status' => ['automatic' => 100, 'technically_reachable' => 15, 'provisioning' => 1, 'dns_missing' => 2, 'technically_unreachable' => 1, 'out_of_service' => 1],
    ];
    $b->inventory->figures = $bFigures;
    $bSoftware = [
        'wordpress' => '7.2',
        'php' => '8.3.6',
        'database' => '10.11.6-MariaDB',
        'plugins' => [
            ['file' => 'akismet/akismet.php', 'name' => 'Akismet', 'version' => '5.3', 'network' => true, 'sites' => 40],
            ['file' => 'hello.php', 'name' => 'Hello Dolly', 'version' => '1.7.2', 'network' => false, 'sites' => 0],
            ['file' => 'zeta/zeta.php', 'name' => 'Zeta', 'version' => '2.0.1', 'network' => false, 'sites' => 3],
        ],
        'themes' => [
            ['stylesheet' => 'fau', 'name' => 'FAU', 'version' => '3.2.1', 'parent' => '', 'network' => true, 'sites' => 90],
            ['stylesheet' => 'fau-child', 'name' => 'FAU Child', 'version' => '1.1', 'parent' => 'fau', 'network' => false, 'sites' => 0],
        ],
        'mu_plugins' => [['file' => 'rrze-mu.php', 'name' => 'RRZE MU', 'version' => '1.0']],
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
        'uploads_bytes' => 9000000000,
        'database_bytes' => 3000000000,
        'software' => $bSoftware,
        'figures' => $bFigures,
    ], 'A: name, address, admin email, counts, storage and software of B (uploads as WordPress counts them, not the storage analysis; plugins and themes sorted, markup removed, websites from the usage index)');
    check($a->inventoryOf($c)['data']['figures'] === null, 'A: C before its first dashboard run: no figures');
    check($a->inventoryOf($c)['data']['software']['plugins'] === [] && $a->inventoryOf($c)['data']['software']['wordpress'] === '7.2', 'A: software of C without plugins');
    check($a->inventoryOf($c)['data']['websites_total'] === null && $a->inventoryOf($c)['data']['uploads_bytes'] === null && $a->inventoryOf($c)['error'] === '', 'A: C before its first dashboard run: counts null, no error');
    check($b->logger->count('RRZE-MSM-Network: Partner request') >= 1 && in_array('inventory', array_column(array_column($b->logger->entries, 2), 'endpoint'), true), 'B: request of A logged as audit with endpoint inventory');
    check($a->logger->count('RRZE-MSM-Network: Inventory received') === 2, 'A: first answers of B and C logged as audit');

    $b->inventory->snapshot['plugin_count'] = 81;
    $b->inventory->snapshot['filesystem_bytes'] = null;
    $a->fetchInventory();
    check($a->inventoryOf($b)['data']['plugins'] === 81 && $a->inventoryOf($b)['data']['uploads_bytes'] === 9000000000 && !array_key_exists('files_bytes', $a->inventoryOf($b)['data']), 'A: second run updates; uploads independent of the storage analysis, no file value');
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
    check($parsed['software'] === null && InventoryAnswer::parse(array_merge($valid, ['software' => 'x']), 'https://b.example.org')['software'] === null, 'answer: no software (partner before 0.1.7-1) gives null');

    // Figures checks.
    $figures = FiguresAnswer::parse(['sites_total' => '5', 'users_total' => -1, 'super_admins' => 2, 'secret' => 1, 'site_status' => ['active_public' => 4, 'deleted' => -2, 'other' => 9], 'operational_status' => 'x']);
    check($figures['sites_total'] === null && $figures['users_total'] === null && $figures['super_admins'] === 2 && !isset($figures['secret']), 'figures: strings and negative numbers null, unknown keys dropped');
    check($figures['site_status'] === ['active_public' => 4, 'active_private' => 0, 'archived' => 0, 'blocked' => 0, 'deleted' => 0] && array_sum($figures['operational_status']) === 0 && count($figures['operational_status']) === 6, 'figures: every state key present, invalid and unknown values 0');
    check(FiguresAnswer::parse(null) === null && InventoryAnswer::parse($valid, 'https://b.example.org')['figures'] === null, 'figures: none from older partners');

    // Software checks.
    $software = SoftwareAnswer::parse([
        'wordpress' => '7.2<script>', 'php' => 8.3, 'database' => '10.11.6-MariaDB-0+deb12u1',
        'plugins' => [
            ['file' => '../../wp-config.php', 'name' => 'X', 'version' => '1'],
            ['file' => '../evil.php', 'name' => 'X', 'version' => '1'],
            ['file' => 'a/b/c.php', 'name' => 'X', 'version' => '1'],
            ['file' => 'readme.txt', 'name' => 'X', 'version' => '1'],
            ['file' => 'ok/ok.php', 'name' => 'Ok', 'version' => '1.0 beta', 'network' => 'yes', 'sites' => -1],
            ['file' => 'ok/ok.php', 'name' => 'Duplicate', 'version' => '2'],
            'not an entry',
        ],
        'themes' => [['stylesheet' => 'child', 'name' => 'Child', 'version' => '1', 'parent' => '../evil', 'network' => true, 'sites' => 4]],
        'mu_plugins' => 'none',
    ]);
    check($software['wordpress'] === '' && $software['php'] === '' && $software['database'] === '10.11.6-MariaDB-0+deb12u1', 'software: invalid versions become "", database version kept');
    check($software['plugins'] === [['file' => 'ok/ok.php', 'name' => 'Ok', 'version' => '', 'network' => false, 'sites' => null]], 'software: paths outside, nested too deep, not PHP and duplicates dropped; invalid version, flag and number cleaned');
    check($software['themes'] === [['stylesheet' => 'child', 'name' => 'Child', 'version' => '1', 'parent' => '', 'network' => true, 'sites' => 4]] && $software['mu_plugins'] === [], 'software: invalid parent dropped, list of wrong type empty');
    $many = [];
    for ($i = 0; $i < Config::MAX_SOFTWARE_ENTRIES + 5; $i++) {
        $many[] = ['file' => 'p' . $i . '/p.php', 'name' => 'P', 'version' => '1'];
    }
    check(count(SoftwareAnswer::parse(['plugins' => $many])['plugins']) === Config::MAX_SOFTWARE_ENTRIES, 'software: at most MAX_SOFTWARE_ENTRIES per list');
    $c->inventory->pluginUsage = [];
    $c->software->plugins = ['x/x.php' => ['name' => 'X', 'version' => '1']];
    $answer = inventoryRequest($a, $c);
    check($answer['status'] === 200 && array_key_exists('sites', $answer['body']['software']['plugins'][0]) && $answer['body']['software']['plugins'][0]['sites'] === null, 'C: number of websites null before the first usage run of the MSM');

    finish('inventory');
}
