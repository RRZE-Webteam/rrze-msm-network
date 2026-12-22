<?php
/**
 * Regression for the registration of the REST routes (Rest\RestRoutes):
 * the routes exist only if the network function is switched on and at least
 * one address range is allowed, and only on the main site. Switched off or
 * without a range there is no route, also not in the REST index.
 * Run: php tests/Standalone/rest-routes.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/bootstrap.php';
    require dirname(__DIR__) . '/Support/msm-doubles.php';
    require dirname(__DIR__) . '/Support/fixed-software-reader.php';

    use RRZE\MsmNetwork\Network\AddressRangeList;
    use RRZE\MsmNetwork\Network\ConnectionPolicy;
    use RRZE\MsmNetwork\Network\HttpClient;
    use RRZE\MsmNetwork\Network\HttpResult;
    use RRZE\MsmNetwork\Network\Transport;
    use RRZE\MsmNetwork\Inventory\InventoryEndpoint;
    use RRZE\MsmNetwork\Inventory\InventorySource;
    use RRZE\MsmNetwork\Inventory\SoftwareSource;
    use RRZE\MsmNetwork\PartnerList\PartnerListEndpoint;
    use RRZE\MsmNetwork\PartnerList\PartnerListSource;
    use RRZE\MsmNetwork\Views\ViewsEndpoint;
    use RRZE\MultisiteManager\Extension\Views;
    use RRZE\MsmNetwork\Pairing\Messenger;
    use RRZE\MsmNetwork\Pairing\BackCheck;
    use RRZE\MsmNetwork\Pairing\FailedKnockStore;
    use RRZE\MsmNetwork\Pairing\PairingEndpoints;
    use RRZE\MsmNetwork\Pairing\KeyEndpoint;
    use RRZE\MsmNetwork\Pairing\PartnerAuthenticator;
    use RRZE\MsmNetwork\Pairing\PartnerStore;
    use RRZE\MsmNetwork\Rest\RestRoutes;
    use RRZE\MsmNetwork\Security\KeyStore;
    use RRZE\MsmNetwork\Security\NonceStore;
    use RRZE\MsmNetwork\Settings;
    use RRZE\MsmNetwork\Support\NetworkLock;
    use RRZE\MultisiteManager\Extension\Api;
    use RRZE\MultisiteManager\Extension\Inventory;
    use RRZE\MultisiteManager\Extension\Logger;

    $GLOBALS['actions'] = [];
    $GLOBALS['routes'] = [];
    $GLOBALS['permissions'] = [];
    $GLOBALS['is_main_site'] = true;

    function add_action($hook, $callback, $priority = 10, $arguments = 1) {
        $GLOBALS['actions'][] = $hook;

        return true;
    }

    function add_filter($hook, $callback, $priority = 10, $arguments = 1) {
        $GLOBALS['actions'][] = $hook;

        return true;
    }

    function is_main_site() {
        return $GLOBALS['is_main_site'];
    }

    function register_rest_route($namespace, $route, $args = []) {
        $GLOBALS['routes'][] = $namespace . $route;
        $GLOBALS['permissions'][] = is_array($args['permission_callback'] ?? null) ? (string)$args['permission_callback'][1] : (string)($args['permission_callback'] ?? '');

        return true;
    }

    final class NoTransport implements Transport {
        public function resolve(string $host): array {
            return [];
        }

        public function send(string $method, string $url, array $headers, string $body, string $pinnedAddress): HttpResult {
            return HttpResult::failed(HttpResult::ERROR_CONNECTION);
        }
    }

    /** Routes with fresh objects, as in a new request after saving the settings. */
    function routesFor(bool $enabled, string $ranges): RestRoutes {
        $settings = new Settings();
        $lock = new NetworkLock(new Api());
        $policy = null;
        $keys = new KeyStore(str_repeat('k', 64));

        $settings->update($enabled, AddressRangeList::parse($ranges)['entries'], []);
        $settings = new Settings();
        $policy = new ConnectionPolicy($settings);
        $GLOBALS['actions'] = [];
        $GLOBALS['routes'] = [];

        return new RestRoutes(
            new PairingEndpoints(
                new PartnerAuthenticator($policy, new PartnerStore($lock), new NonceStore($lock), new Logger(), 'https://a.example.org'),
                $keys,
                new PartnerStore($lock),
                new NonceStore($lock),
                new BackCheck(new Messenger($keys, new HttpClient($policy, new NoTransport()), 'https://a.example.org'), 'https://a.example.org'),
                new FailedKnockStore(),
                new Logger(),
                'https://a.example.org',
                'A'
            ),
            new KeyEndpoint(new PartnerAuthenticator($policy, new PartnerStore($lock), new NonceStore($lock), new Logger(), 'https://a.example.org'), new PartnerStore($lock), new Logger(), 'https://a.example.org'),
            new InventoryEndpoint(new PartnerAuthenticator($policy, new PartnerStore($lock), new NonceStore($lock), new Logger(), 'https://a.example.org'), new InventorySource(new Inventory(), new SoftwareSource(new Inventory(), new FixedSoftwareReader()), 'https://a.example.org', 'A'), new Logger()),
            new PartnerListEndpoint(new PartnerAuthenticator($policy, new PartnerStore($lock), new NonceStore($lock), new Logger(), 'https://a.example.org'), new PartnerListSource(new PartnerStore($lock)), new Logger(), 'https://a.example.org'),
            new ViewsEndpoint(new PartnerAuthenticator($policy, new PartnerStore($lock), new NonceStore($lock), new Logger(), 'https://a.example.org'), new Views(), new Logger(), 'https://a.example.org'),
            $settings,
            $policy
        );
    }

    $restRoutes = routesFor(false, '');
    check($restRoutes->register() === false && $GLOBALS['actions'] === [], 'switch off, no range: no routes');
    $restRoutes->registerRoutes();
    check($GLOBALS['routes'] === [], 'switch off, no range: callback registers nothing either');

    $restRoutes = routesFor(false, '192.0.2.0/24');
    check($restRoutes->register() === false && $GLOBALS['actions'] === [], 'switch off, with range: no routes');
    $restRoutes->registerRoutes();
    check($GLOBALS['routes'] === [], 'switch off, with range: callback registers nothing either');

    $restRoutes = routesFor(true, '');
    check($restRoutes->register() === false && $GLOBALS['actions'] === [], 'switch on, no range: no routes');
    $restRoutes->registerRoutes();
    check($GLOBALS['routes'] === [], 'switch on, no range: callback registers nothing either');

    $restRoutes = routesFor(true, '192.0.2.0/24');
    check($restRoutes->register() === true && $GLOBALS['actions'] === ['rest_api_init', 'rest_request_after_callbacks'], 'switch on, with range: routes on rest_api_init, protocol errors on rest_request_after_callbacks');
    $restRoutes->registerRoutes();
    check(count($GLOBALS['routes']) === 8 && in_array('rrze-msm-network/v1/partners', $GLOBALS['routes'], true) && in_array('rrze-msm-network/v1/views', $GLOBALS['routes'], true), 'switch on, with range: eight routes, partners and views included');
    check(count($GLOBALS['permissions']) === 8 && !in_array('__return_true', $GLOBALS['permissions'], true) && count(array_unique($GLOBALS['permissions'])) === 8, 'every route has its own access check in permission_callback');

    $GLOBALS['routes'] = [];
    $GLOBALS['is_main_site'] = false;
    $restRoutes->registerRoutes();
    check($GLOBALS['routes'] === [], 'not on other sites than the main site');

    finish('rest-routes');
}
