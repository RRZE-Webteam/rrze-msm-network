<?php

namespace RRZE\MsmNetwork\PartnerList;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\IncomingRequest;
use RRZE\MsmNetwork\Pairing\EndpointResponse;
use RRZE\MsmNetwork\Pairing\PartnerAuthenticator;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

/**
 * GET /partners: the other partner multisites of this multisite
 * (PartnerListSource) for a partner allowed here with the scope
 * partners:read.
 */
final class PartnerListEndpoint {
    private PartnerAuthenticator $authenticator;
    private PartnerListSource $source;
    private Logger $logger;
    private string $ownUrl;

    public function __construct(PartnerAuthenticator $authenticator, PartnerListSource $source, Logger $logger, string $ownUrl) {
        $this->authenticator = $authenticator;
        $this->source = $source;
        $this->logger = $logger;
        $this->ownUrl = $ownUrl;
    }

    /** @return array{error: array|null, partner: array|null} */
    public function authorize(IncomingRequest $request): array {
        return $this->authenticator->authorize($request, Config::PARTNERS_SCOPE, 'partners');
    }

    public function handle(IncomingRequest $request, array $partner): array {
        $list = $this->source->build($partner);

        $this->logger->audit('RRZE-MSM-Network: Partner request', ['partner' => $partner['url'], 'address' => $request->getClientAddress(), 'endpoint' => 'partners', 'result' => 'ok', 'count' => count($list)]);

        return EndpointResponse::ok(200, ['url' => $this->ownUrl, 'partners' => $list]);
    }
}
