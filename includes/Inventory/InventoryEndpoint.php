<?php

namespace RRZE\MsmNetwork\Inventory;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\IncomingRequest;
use RRZE\MsmNetwork\Pairing\EndpointResponse;
use RRZE\MsmNetwork\Pairing\PartnerAuthenticator;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

/**
 * GET /inventory: summary of the own inventory (InventorySource) for a
 * partner allowed here with the scope inventory:read. Reads stored values
 * only.
 */
final class InventoryEndpoint {
    private PartnerAuthenticator $authenticator;
    private InventorySource $source;
    private Logger $logger;

    public function __construct(PartnerAuthenticator $authenticator, InventorySource $source, Logger $logger) {
        $this->authenticator = $authenticator;
        $this->source = $source;
        $this->logger = $logger;
    }

    /** @return array{error: array|null, partner: array|null} */
    public function authorize(IncomingRequest $request): array {
        return $this->authenticator->authorize($request, Config::INVENTORY_SCOPE, 'inventory');
    }

    public function handle(IncomingRequest $request, array $partner): array {
        $this->logger->audit('RRZE-MSM-Network: Partner request', ['partner' => $partner['url'], 'address' => $request->getClientAddress(), 'endpoint' => 'inventory', 'result' => 'ok']);

        return EndpointResponse::ok(200, $this->source->build());
    }
}
