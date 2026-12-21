<?php

namespace RRZE\MsmNetwork\Rest;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Inventory\InventoryEndpoint;
use RRZE\MsmNetwork\PartnerList\PartnerListEndpoint;
use RRZE\MsmNetwork\Views\ViewsEndpoint;
use RRZE\MsmNetwork\Network\ClientAddress;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Network\IncomingRequest;
use RRZE\MsmNetwork\Pairing\EndpointResponse;
use RRZE\MsmNetwork\Pairing\KeyEndpoint;
use RRZE\MsmNetwork\Pairing\PairingEndpoints;
use RRZE\MsmNetwork\Settings;

defined('ABSPATH') || exit;

/**
 * REST routes between multisites (namespace Config::REST_NAMESPACE). Only on
 * the main site and only if connections are possible at all: network
 * function on and at least one allowed address range. Otherwise the routes
 * do not exist, also not in the REST index.
 * There is no WordPress user context: access is decided by address,
 * signature, pairing and scope, not by capabilities. The check runs in the
 * permission_callback of every route (workbook rule 7); the callback runs
 * only after it passed and gets the checked partner.
 */
final class RestRoutes {
    // Key of the protocol answer in the data of a WP_Error (protocolError()).
    private const ERROR_ANSWER = 'rrze_msm_network_answer';

    private PairingEndpoints $endpoints;
    private KeyEndpoint $keyEndpoint;
    private InventoryEndpoint $inventoryEndpoint;
    private PartnerListEndpoint $partnerListEndpoint;
    private ViewsEndpoint $viewsEndpoint;
    private Settings $settings;
    private ConnectionPolicy $policy;

    /**
     * Result of the access check per REST request (spl_object_id), with the
     * request itself so its id cannot be reused. WordPress calls the
     * permission_callback again after dispatch (rest_send_allow_header());
     * the check consumes the nonce and counts knocks, so it must run once.
     *
     * @var array<int, array{request: \WP_REST_Request, error: array|null, partner: array|null}>
     */
    private array $checked = [];

    public function __construct(PairingEndpoints $endpoints, KeyEndpoint $keyEndpoint, InventoryEndpoint $inventoryEndpoint, PartnerListEndpoint $partnerListEndpoint, ViewsEndpoint $viewsEndpoint, Settings $settings, ConnectionPolicy $policy) {
        $this->endpoints = $endpoints;
        $this->keyEndpoint = $keyEndpoint;
        $this->inventoryEndpoint = $inventoryEndpoint;
        $this->partnerListEndpoint = $partnerListEndpoint;
        $this->viewsEndpoint = $viewsEndpoint;
        $this->settings = $settings;
        $this->policy = $policy;
    }

    /** True if the routes were registered (connections possible). */
    public function register(): bool {
        if (!$this->policy->canConnect()) {
            return false;
        }

        add_action('rest_api_init', [$this, 'registerRoutes']);
        add_filter('rest_request_after_callbacks', [$this, 'protocolError'], 10, 3);

        return true;
    }

    public function registerRoutes(): void {
        // Same condition as register(): this public callback may also be
        // called on its own.
        if (!is_main_site() || !$this->policy->canConnect()) {
            return;
        }

        register_rest_route(Config::REST_NAMESPACE, '/pair', [
            'methods' => 'POST',
            'callback' => [$this, 'knock'],
            'permission_callback' => [$this, 'permitKnock'],
        ]);
        register_rest_route(Config::REST_NAMESPACE, '/pair/outgoing/(?P<request_id>[0-9a-f]{32})', [
            'methods' => 'GET',
            'callback' => [$this, 'outgoing'],
            'permission_callback' => [$this, 'permitOutgoing'],
        ]);
        register_rest_route(Config::REST_NAMESPACE, '/pair/status', [
            'methods' => 'POST',
            'callback' => [$this, 'status'],
            'permission_callback' => [$this, 'permitStatus'],
        ]);
        register_rest_route(Config::REST_NAMESPACE, '/ping', [
            'methods' => 'GET',
            'callback' => [$this, 'ping'],
            'permission_callback' => [$this, 'permitPing'],
        ]);
        register_rest_route(Config::REST_NAMESPACE, '/key', [
            'methods' => 'POST',
            'callback' => [$this, 'key'],
            'permission_callback' => [$this, 'permitKey'],
        ]);
        register_rest_route(Config::REST_NAMESPACE, '/inventory', [
            'methods' => 'GET',
            'callback' => [$this, 'inventory'],
            'permission_callback' => [$this, 'permitInventory'],
        ]);
        register_rest_route(Config::REST_NAMESPACE, '/partners', [
            'methods' => 'GET',
            'callback' => [$this, 'partners'],
            'permission_callback' => [$this, 'permitPartners'],
        ]);
        register_rest_route(Config::REST_NAMESPACE, '/views', [
            'methods' => 'GET',
            'callback' => [$this, 'views'],
            'permission_callback' => [$this, 'permitViews'],
        ]);
    }

    /** Requests per address and sender address; signature in knock(). */
    public function permitKnock(\WP_REST_Request $request): bool|\WP_Error {
        if (!isset($this->checked[spl_object_id($request)])) {
            $this->remember($request, $this->endpoints->checkKnock($this->toIncoming($request)), null);
        }

        return $this->permission($request);
    }

    public function permitOutgoing(\WP_REST_Request $request): bool|\WP_Error {
        if (!isset($this->checked[spl_object_id($request)])) {
            $this->remember($request, $this->endpoints->checkAddress($this->toIncoming($request)), null);
        }

        return $this->permission($request);
    }

    public function permitStatus(\WP_REST_Request $request): bool|\WP_Error {
        $result = [];

        if (!isset($this->checked[spl_object_id($request)])) {
            $result = $this->endpoints->authorizeStatus($this->toIncoming($request));
            $this->remember($request, $result['error'], $result['partner']);
        }

        return $this->permission($request);
    }

    /** Partner allowed here; no scope needed. */
    public function permitPing(\WP_REST_Request $request): bool|\WP_Error {
        $result = [];

        if (!isset($this->checked[spl_object_id($request)])) {
            $result = $this->endpoints->authorizePartner($this->toIncoming($request), '', 'ping');
            $this->remember($request, $result['error'], $result['partner']);
        }

        return $this->permission($request);
    }

    /** Known partner, signed with its current or (key change) previous key. */
    public function permitKey(\WP_REST_Request $request): bool|\WP_Error {
        $result = [];

        if (!isset($this->checked[spl_object_id($request)])) {
            $result = $this->keyEndpoint->authorize($this->toIncoming($request));
            $this->remember($request, $result['error'], $result['partner']);
        }

        return $this->permission($request);
    }

    /** Partner allowed here with the scope inventory:read. */
    public function permitInventory(\WP_REST_Request $request): bool|\WP_Error {
        $result = [];

        if (!isset($this->checked[spl_object_id($request)])) {
            $result = $this->inventoryEndpoint->authorize($this->toIncoming($request));
            $this->remember($request, $result['error'], $result['partner']);
        }

        return $this->permission($request);
    }

    /** Partner allowed here with the scope partners:read. */
    public function permitPartners(\WP_REST_Request $request): bool|\WP_Error {
        $result = [];

        if (!isset($this->checked[spl_object_id($request)])) {
            $result = $this->partnerListEndpoint->authorize($this->toIncoming($request));
            $this->remember($request, $result['error'], $result['partner']);
        }

        return $this->permission($request);
    }

    /** Partner allowed here with the scope views:read. */
    public function permitViews(\WP_REST_Request $request): bool|\WP_Error {
        $result = [];

        if (!isset($this->checked[spl_object_id($request)])) {
            $result = $this->viewsEndpoint->authorize($this->toIncoming($request));
            $this->remember($request, $result['error'], $result['partner']);
        }

        return $this->permission($request);
    }

    public function knock(\WP_REST_Request $request): \WP_REST_Response {
        return $this->respond($this->isPermitted($request) ? $this->endpoints->handleKnock($this->toIncoming($request)) : EndpointResponse::error(403, 'forbidden'));
    }

    public function outgoing(\WP_REST_Request $request): \WP_REST_Response {
        return $this->respond($this->isPermitted($request) ? $this->endpoints->handleOutgoing((string)$request->get_param('request_id')) : EndpointResponse::error(403, 'forbidden'));
    }

    public function status(\WP_REST_Request $request): \WP_REST_Response {
        $partner = $this->checkedPartner($request);

        return $this->respond($partner !== null ? $this->endpoints->handleStatus($this->toIncoming($request), $partner) : EndpointResponse::error(403, 'forbidden'));
    }

    public function ping(\WP_REST_Request $request): \WP_REST_Response {
        $partner = $this->checkedPartner($request);

        return $this->respond($partner !== null ? $this->endpoints->handlePing($this->toIncoming($request), $partner) : EndpointResponse::error(403, 'forbidden'));
    }

    public function key(\WP_REST_Request $request): \WP_REST_Response {
        $partner = $this->checkedPartner($request);

        return $this->respond($partner !== null ? $this->keyEndpoint->handle($this->toIncoming($request), $partner) : EndpointResponse::error(403, 'forbidden'));
    }

    public function inventory(\WP_REST_Request $request): \WP_REST_Response {
        $partner = $this->checkedPartner($request);

        return $this->respond($partner !== null ? $this->inventoryEndpoint->handle($this->toIncoming($request), $partner) : EndpointResponse::error(403, 'forbidden'));
    }

    public function partners(\WP_REST_Request $request): \WP_REST_Response {
        $partner = $this->checkedPartner($request);

        return $this->respond($partner !== null ? $this->partnerListEndpoint->handle($this->toIncoming($request), $partner) : EndpointResponse::error(403, 'forbidden'));
    }

    public function views(\WP_REST_Request $request): \WP_REST_Response {
        $partner = $this->checkedPartner($request);

        return $this->respond($partner !== null ? $this->viewsEndpoint->handle($this->toIncoming($request), $partner) : EndpointResponse::error(403, 'forbidden'));
    }

    /**
     * WordPress answers a refused permission_callback in its own error
     * format; for the routes of this plugin the answer keeps the protocol
     * format {"protocol": 1, "error": "<code>"} (doc/pairing.md).
     */
    public function protocolError(mixed $response, mixed $handler, \WP_REST_Request $request): mixed {
        $data = $response instanceof \WP_Error ? $response->get_error_data() : null;

        if (!is_array($data) || !isset($data[self::ERROR_ANSWER]) || !str_starts_with($request->get_route(), '/' . Config::REST_NAMESPACE . '/')) {
            return $response;
        }

        return $this->respond($data[self::ERROR_ANSWER]);
    }

    private function remember(\WP_REST_Request $request, ?array $error, ?array $partner): void {
        $this->checked[spl_object_id($request)] = ['request' => $request, 'error' => $error, 'partner' => $error === null ? $partner : null];
    }

    private function permission(\WP_REST_Request $request): bool|\WP_Error {
        $error = $this->checked[spl_object_id($request)]['error'];

        if ($error === null) {
            return true;
        }

        return new \WP_Error('rrze_msm_network_' . $error['body']['error'], $error['body']['error'], ['status' => $error['status'], self::ERROR_ANSWER => $error]);
    }

    /** The access check of this request ran and passed. */
    private function isPermitted(\WP_REST_Request $request): bool {
        $entry = $this->checked[spl_object_id($request)] ?? null;

        return $entry !== null && $entry['request'] === $request && $entry['error'] === null;
    }

    private function checkedPartner(\WP_REST_Request $request): ?array {
        return $this->isPermitted($request) ? $this->checked[spl_object_id($request)]['partner'] : null;
    }

    private function toIncoming(\WP_REST_Request $request): IncomingRequest {
        $headers = [];
        $name = '';
        $values = [];

        foreach ($request->get_headers() as $name => $values) {
            $headers[(string)$name] = is_array($values) ? (string)reset($values) : (string)$values;
        }

        return new IncomingRequest(
            $request->get_method(),
            $request->get_route(),
            $headers,
            (string)$request->get_body(),
            ClientAddress::fromServer($this->settings)
        );
    }

    private function respond(array $result): \WP_REST_Response {
        $response = new \WP_REST_Response($result['body'], (int)$result['status']);

        // Answers depend on the sender and change with every pairing step;
        // no proxy or page cache may keep them.
        $response->header('Cache-Control', 'no-store, private');

        return $response;
    }
}
