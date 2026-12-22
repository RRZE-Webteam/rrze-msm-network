<?php
/**
 * Simulated multisite networks for the standalone tests (pairing.php,
 * inventory.php): each TestNetwork has its own options, key, partners,
 * nonces and inventory; NetworkTransport hands requests to the endpoints of
 * the target network with the sender address of its server, so nested
 * requests work as on real servers. Include instead of bootstrap.php.
 */
declare(strict_types=1);

namespace {
    require __DIR__ . '/bootstrap.php';

    if (!function_exists('sanitize_text_field')) {
        function sanitize_text_field($value) {
            return trim(wp_strip_all_tags((string)$value));
        }
    }
    if (!function_exists('sanitize_email')) {
        function sanitize_email($email) {
            return (string)preg_replace('/[^a-z0-9.@_+-]/i', '', (string)$email);
        }

        function is_email($email) {
            return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : false;
        }
    }
    require __DIR__ . '/msm-doubles.php';
    require __DIR__ . '/wp-rest-doubles.php';
    require __DIR__ . '/fixed-software-reader.php';

    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Network\AddressRangeList;
    use RRZE\MsmNetwork\Network\ConnectionPolicy;
    use RRZE\MsmNetwork\Network\HttpClient;
    use RRZE\MsmNetwork\Network\HttpResult;
    use RRZE\MsmNetwork\Network\IncomingRequest;
    use RRZE\MsmNetwork\Network\Transport;
    use RRZE\MsmNetwork\Pairing\ActionResult;
    use RRZE\MsmNetwork\Pairing\BackCheck;
    use RRZE\MsmNetwork\Pairing\FailedKnockStore;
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
    use RRZE\MsmNetwork\Inventory\InventoryEndpoint;
    use RRZE\MsmNetwork\Inventory\InventoryFetcher;
    use RRZE\MsmNetwork\Inventory\InventorySource;
    use RRZE\MsmNetwork\Inventory\InventoryStore;
    use RRZE\MsmNetwork\Inventory\SoftwareSource;
    use RRZE\MsmNetwork\PartnerList\PartnerListEndpoint;
    use RRZE\MsmNetwork\PartnerList\PartnerListSource;
    use RRZE\MsmNetwork\Views\ViewsEndpoint;
    use RRZE\MsmNetwork\Views\ViewsTakeover;
    use RRZE\MultisiteManager\Extension\Views;
    use RRZE\MultisiteManager\Extension\Api;
    use RRZE\MultisiteManager\Extension\Inventory;
    use RRZE\MultisiteManager\Extension\Logger;

    /** One simulated multisite network with its own storage and services. */
    final class TestNetwork {
        public static ?TestNetwork $current = null;
        /** @var array<string, TestNetwork> by host */
        public static array $all = [];

        public array $options = [];
        public array $transients = [];
        public string $host;
        public string $url;
        public string $address;
        /** @var list<string> Addresses the host name resolves to; [] means [$address]. */
        public array $dns = [];
        /** Address the requests of this network come from; "" means $address (e.g. NAT, other outgoing address). */
        public string $source = '';
        public Logger $logger;
        public KeyStore $keys;
        public PartnerStore $store;
        public PairingActions $actions;
        public RestRoutes $routes;
        public PartnerControl $control;
        public Inventory $inventory;
        public FixedSoftwareReader $software;
        public InventoryStore $inventoryStore;
        public InventoryFetcher $fetcher;
        public Views $views;
        public ViewsTakeover $takeover;
        /** @var list<bool> Per request of any network: the second access check (Allow header) gave the same result. */
        public static array $allowHeader = [];
        /** @var list<IncomingRequest> Requests this network received. */
        public array $received = [];

        public function __construct(string $host, string $address, string $allowedRanges) {
            $api = new Api();
            $lock = new NetworkLock($api);
            $settings = null;
            $policy = null;
            $messenger = null;

            $this->host = $host;
            $this->url = 'https://' . $host;
            $this->address = $address;
            self::$all[$host] = $this;

            $previous = self::enter($this);
            $settings = new Settings();
            $settings->update(true, AddressRangeList::parse($allowedRanges)['entries'], []);
            $policy = new ConnectionPolicy($settings);
            $this->logger = new Logger();
            $this->keys = new KeyStore(hash('sha256', $host) . hash('sha256', 'auth'));
            $this->keys->useLock($lock);
            $this->store = new PartnerStore($lock);
            $messenger = new Messenger($this->keys, new HttpClient($policy, new NetworkTransport($this)), $this->url);
            $this->actions = new PairingActions($policy, $this->keys, $this->store, $messenger, $this->logger, $this->url, 'Network ' . $host);
            $authenticator = new PartnerAuthenticator($policy, $this->store, new NonceStore($lock), $this->logger, $this->url);
            $this->control = new PartnerControl($policy, $this->keys, $this->store, $messenger, $this->logger, $this->url, 'Network ' . $host);
            $endpoints = new PairingEndpoints(
                $authenticator,
                $this->keys,
                $this->store,
                new NonceStore($lock),
                new BackCheck($messenger, $this->url),
                new FailedKnockStore(),
                $this->logger,
                $this->url,
                'Network ' . $host
            );
            $this->inventory = new Inventory();
            $this->software = new FixedSoftwareReader();
            $this->views = new Views();
            $this->takeover = new ViewsTakeover($policy, $this->store, $messenger, $this->views, $this->logger);
            $this->inventoryStore = new InventoryStore();
            $this->fetcher = new InventoryFetcher($policy, $this->store, $this->inventoryStore, $messenger, $lock, $this->logger, $this->url);
            $this->routes = new RestRoutes(
                $endpoints,
                new KeyEndpoint($authenticator, $this->store, $this->logger, $this->url),
                new InventoryEndpoint($authenticator, new InventorySource($this->inventory, new SoftwareSource($this->inventory, $this->software), $this->url, 'Network ' . $host), $this->logger),
                new PartnerListEndpoint($authenticator, new PartnerListSource($this->store), $this->logger, $this->url),
                new ViewsEndpoint($authenticator, $this->views, $this->logger, $this->url),
                $settings,
                $policy
            );
            self::leave($previous);
        }

        /** Makes $network the current one; returns the previous one. */
        /** Refused incoming requests stored here (FailedKnockStore::all()). */
        public function failedKnocks(): array {
            $previous = self::enter($this);
            $entries = (new FailedKnockStore())->all();

            self::leave($previous);

            return $entries;
        }

        public static function enter(TestNetwork $network): ?TestNetwork {
            $previous = self::$current;

            if ($previous !== null) {
                $previous->options = $GLOBALS['site_options'];
                $previous->transients = $GLOBALS['site_transients'];
            }

            $GLOBALS['site_options'] = $network->options;
            $GLOBALS['site_transients'] = $network->transients;
            self::$current = $network;

            return $previous;
        }

        public static function leave(?TestNetwork $previous): void {
            $current = self::$current;

            $current->options = $GLOBALS['site_options'];
            $current->transients = $GLOBALS['site_transients'];
            self::$current = null;

            if ($previous !== null) {
                self::enter($previous);
            }
        }

        /** Runs an action of a super admin on this network. */
        public function act(string $method, string ...$arguments): ActionResult {
            $previous = self::enter($this);
            $result = $this->actions->$method(...$arguments, ...[1]);

            self::leave($previous);

            return $result;
        }

        /** Runs a block or key action (PartnerControl) with the given arguments. */
        public function control(string $method, array $arguments): ActionResult {
            $previous = self::enter($this);
            $result = $this->control->$method(...$arguments);

            self::leave($previous);

            return $result;
        }

        /** Inventory retrieval of this network: refreshAll() (cron) or refreshOne(). */
        public function fetchInventory(string $partnerId = ''): ?ActionResult {
            $previous = self::enter($this);
            $result = null;

            if ($partnerId === '') {
                $this->fetcher->refreshAll();
            } else {
                $result = $this->fetcher->refreshOne($partnerId, 1);
            }

            self::leave($previous);

            return $result;
        }

        /** Button "Take over dashboard views" ($partnerId) or "Restore previous views" (""). */
        public function views(string $partnerId = ''): ActionResult {
            $previous = self::enter($this);
            $result = $partnerId !== '' ? $this->takeover->takeOver($partnerId, 1) : $this->takeover->restore(1);

            self::leave($previous);

            return $result;
        }

        /** Stored inventory entry of $other here (fresh InventoryStore). */
        public function inventoryOf(TestNetwork $other): ?array {
            $previous = self::enter($this);
            $entry = (new InventoryStore())->get(PartnerStore::idForUrl($other->url));

            self::leave($previous);

            return $entry;
        }

        /** Runs an action with the given arguments (user id included). */
        public function actWith(string $method, array $arguments): ActionResult {
            $previous = self::enter($this);
            $result = $this->actions->$method(...$arguments);

            self::leave($previous);

            return $result;
        }

        /**
         * authorize() of this network for a signed GET request of $sender
         * to $route: "ok" or the error code.
         */
        public function authorizeFrom(TestNetwork $sender, string $route, string $scope): string {
            $previous = self::enter($sender);
            $headers = RequestSignature::createHeaders($sender->keys, 'GET', $route, '', $sender->url, $this->url, time());
            $result = [];

            self::leave($previous);
            $previous = self::enter($this);
            $lock = new NetworkLock(new Api());
            $result = (new PartnerAuthenticator(new ConnectionPolicy(new Settings()), new PartnerStore($lock), new NonceStore($lock), $this->logger, $this->url))
                ->authorize(new IncomingRequest('GET', $route, $headers, '', $sender->address), $scope, 'test');
            self::leave($previous);

            return $result['error'] === null ? 'ok' : (string)$result['error']['body']['error'];
        }

        public function partner(TestNetwork $other): ?array {
            $previous = self::enter($this);
            $record = (new PartnerStore(new NetworkLock(new Api())))->findByUrl($other->url);

            self::leave($previous);

            return $record;
        }

        /**
         * Hands a request to this network as WordPress would: access check
         * (permission_callback), callback or the refusal in protocol format
         * (rest_request_after_callbacks), then the check again for the Allow
         * header (rest_send_allow_header()).
         */
        public function receive(IncomingRequest $request): array {
            $previous = self::enter($this);
            $route = $request->getRoute();
            $wpRequest = null;
            $permit = '';
            $callback = '';
            $params = [];
            $permission = null;
            $response = null;

            $this->received[] = $request;
            $_SERVER['REMOTE_ADDR'] = $request->getClientAddress();
            unset($_SERVER['HTTP_X_FORWARDED_FOR']);

            if ($route === Protocol::ROUTE_PAIR) {
                $permit = 'permitKnock';
                $callback = 'knock';
            } elseif (str_starts_with($route, Protocol::ROUTE_OUTGOING)) {
                $permit = 'permitOutgoing';
                $callback = 'outgoing';
                $params = ['request_id' => substr($route, strlen(Protocol::ROUTE_OUTGOING))];
            } elseif ($route === Protocol::ROUTE_STATUS) {
                $permit = 'permitStatus';
                $callback = 'status';
            } elseif ($route === Protocol::ROUTE_PING) {
                $permit = 'permitPing';
                $callback = 'ping';
            } elseif ($route === Protocol::ROUTE_KEY) {
                $permit = 'permitKey';
                $callback = 'key';
            } elseif ($route === Protocol::ROUTE_INVENTORY) {
                $permit = 'permitInventory';
                $callback = 'inventory';
            } elseif ($route === Protocol::ROUTE_PARTNERS) {
                $permit = 'permitPartners';
                $callback = 'partners';
            } elseif ($route === Protocol::ROUTE_VIEWS) {
                $permit = 'permitViews';
                $callback = 'views';
            }

            if ($permit === '') {
                self::leave($previous);
                return ['status' => 404, 'body' => []];
            }

            $wpRequest = new WP_REST_Request($request->getMethod(), $route, self::headersOf($request), $request->getBody(), $params);
            $permission = $this->routes->$permit($wpRequest);
            $response = $permission === true ? $this->routes->$callback($wpRequest) : $this->routes->protocolError($permission, [], $wpRequest);
            self::$allowHeader[] = self::samePermission($this->routes->$permit($wpRequest), $permission);
            self::leave($previous);

            return ['status' => $response->get_status(), 'body' => $response->get_data(), 'headers' => $response->get_headers()];
        }

        private static function samePermission(mixed $first, mixed $second): bool {
            if ($first === true || $second === true) {
                return $first === $second;
            }

            return $first instanceof WP_Error && $second instanceof WP_Error && $first->get_error_code() === $second->get_error_code();
        }

        private static function headersOf(IncomingRequest $request): array {
            $headers = [];
            $name = '';

            foreach ([RequestSignature::HEADER_SENDER, RequestSignature::HEADER_TIMESTAMP, RequestSignature::HEADER_NONCE, RequestSignature::HEADER_SIGNATURE] as $name) {
                if ($request->getHeader($name) !== '') {
                    $headers[$name] = $request->getHeader($name);
                }
            }

            return $headers;
        }

        public function setOption(string $name, mixed $value): void {
            $previous = self::enter($this);

            $GLOBALS['site_options'][$name] = $value;
            self::leave($previous);
        }

        public function getOption(string $name): mixed {
            $previous = self::enter($this);
            $value = $GLOBALS['site_options'][$name] ?? null;

            self::leave($previous);

            return $value;
        }
    }

    /** Delivers requests of one network to the network of the target host. */
    final class NetworkTransport implements Transport {
        private TestNetwork $sender;

        public function __construct(TestNetwork $sender) {
            $this->sender = $sender;
        }

        public function resolve(string $host): array {
            if (!isset(TestNetwork::$all[$host])) {
                return [];
            }

            return TestNetwork::$all[$host]->dns !== [] ? TestNetwork::$all[$host]->dns : [TestNetwork::$all[$host]->address];
        }

        public function send(string $method, string $url, array $headers, string $body, string $pinnedAddress): HttpResult {
            $target = TestNetwork::$all[(string)parse_url($url, PHP_URL_HOST)] ?? null;
            $query = [];
            $result = [];

            if ($target === null || $target->address !== $pinnedAddress) {
                return HttpResult::failed(HttpResult::ERROR_CONNECTION);
            }

            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $result = $target->receive(new IncomingRequest($method, (string)($query['rest_route'] ?? ''), $headers, $body, $this->sender->source !== '' ? $this->sender->source : $this->sender->address));

            return HttpResult::response($result['status'], (string)json_encode($result['body']));
        }
    }

    /** Full pairing: $x asks $y, $y confirms, $x confirms the counter request. */
    function pairNetworks(TestNetwork $x, TestNetwork $y): void {
        $x->act('knock', $y->url);
        $y->act('confirm', $y->partner($x)['id']);
        $x->act('confirm', $x->partner($y)['id']);
    }

    /** A knock built by hand by $network (e.g. an attacker), signed with its key. */
    function knockRequest(TestNetwork $network, string $senderUrl, string $receiverUrl, array $payload): IncomingRequest {
        $body = (string)json_encode($payload);
        $previous = TestNetwork::enter($network);
        $headers = RequestSignature::createHeaders($network->keys, 'POST', Protocol::ROUTE_PAIR, $body, $senderUrl, $receiverUrl, time());

        TestNetwork::leave($previous);

        return new IncomingRequest('POST', Protocol::ROUTE_PAIR, $headers, $body, $network->address);
    }
}
