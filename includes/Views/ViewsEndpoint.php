<?php

namespace RRZE\MsmNetwork\Views;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\IncomingRequest;
use RRZE\MsmNetwork\Pairing\EndpointResponse;
use RRZE\MsmNetwork\Pairing\PartnerAuthenticator;
use RRZE\MultisiteManager\Extension\Logger;
use RRZE\MultisiteManager\Extension\Views;

defined('ABSPATH') || exit;

/**
 * GET /views: the saved dashboard views of the MSM (Views::export()) for a
 * partner allowed here with the scope views:read, so it can take them over.
 */
final class ViewsEndpoint {
    private PartnerAuthenticator $authenticator;
    private Views $views;
    private Logger $logger;
    private string $ownUrl;

    public function __construct(PartnerAuthenticator $authenticator, Views $views, Logger $logger, string $ownUrl) {
        $this->authenticator = $authenticator;
        $this->views = $views;
        $this->logger = $logger;
        $this->ownUrl = $ownUrl;
    }

    /** @return array{error: array|null, partner: array|null} */
    public function authorize(IncomingRequest $request): array {
        return $this->authenticator->authorize($request, Config::VIEWS_SCOPE, 'views');
    }

    public function handle(IncomingRequest $request, array $partner): array {
        $views = $this->views->export();

        $this->logger->audit('RRZE-MSM-Network: Partner request', ['partner' => $partner['url'], 'address' => $request->getClientAddress(), 'endpoint' => 'views', 'result' => 'ok', 'count' => count($views)]);

        // An object even without views, so the answer has one shape.
        return EndpointResponse::ok(200, ['url' => $this->ownUrl, 'views' => (object)$views]);
    }
}
