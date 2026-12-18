<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Network\IncomingRequest;
use RRZE\MsmNetwork\Network\NetworkUrl;
use RRZE\MsmNetwork\Security\NonceStore;
use RRZE\MsmNetwork\Security\RequestSignature;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

/**
 * Checks requests of known partners: address, signature with the stored
 * partner key, and for partner endpoints that the partner is allowed here
 * and has the scope (workbook 1.3). Called through PairingEndpoints from
 * the permission_callback of every route for partners (Rest\RestRoutes),
 * before the callback reads or changes anything; there is no WordPress
 * user context.
 */
final class PartnerAuthenticator {
    private ConnectionPolicy $policy;
    private PartnerStore $store;
    private NonceStore $nonces;
    private Logger $logger;
    private string $ownUrl;

    public function __construct(ConnectionPolicy $policy, PartnerStore $store, NonceStore $nonces, Logger $logger, string $ownUrl) {
        $this->policy = $policy;
        $this->store = $store;
        $this->nonces = $nonces;
        $this->logger = $logger;
        $this->ownUrl = $ownUrl;
    }

    public function isAddressAllowed(string $address): bool {
        return $this->ownUrl !== '' && $address !== '' && $this->policy->isAddressAllowed($address);
    }

    /**
     * Request of a partner that is allowed here; with $scope also granted
     * that scope ("" = no scope needed, e.g. ping).
     *
     * @return array{error: array|null, partner: array|null} error is the
     *         answer to send if the request is refused.
     */
    public function authorize(IncomingRequest $request, string $scope, string $endpoint): array {
        $address = $request->getClientAddress();
        $partner = null;
        $error = $this->authenticate($request, $partner, $endpoint);

        if ($error !== null) {
            return ['error' => $error, 'partner' => null];
        }

        if ($partner['inbound'] !== PartnerStore::INBOUND_ACCEPTED) {
            return ['error' => EndpointResponse::refuse($this->logger, 403, 'not_accepted', $address, $partner['url'], $endpoint), 'partner' => null];
        }

        if ($scope !== '' && !Scopes::has($partner['inbound_scopes'], $scope)) {
            return ['error' => EndpointResponse::refuse($this->logger, 403, 'missing_scope', $address, $partner['url'], $endpoint), 'partner' => null];
        }

        return ['error' => null, 'partner' => $partner];
    }

    /**
     * Address and signature of a known partner (its key from the pairing),
     * whatever the state of the pairing, not blocked here. Null on success,
     * with $partner set; otherwise the error answer. Requests from outside
     * the ranges are not logged (noise).
     *
     * $previousKey: also accept the partner's key before its last key change
     * (within the grace period); only for repeating that change.
     */
    public function authenticate(IncomingRequest $request, ?array &$partner, string $endpoint, bool $previousKey = false): ?array {
        $address = $request->getClientAddress();
        $sender = NetworkUrl::normalize($request->getHeader(RequestSignature::HEADER_SENDER));
        $check = '';
        $url = '';

        if (!$this->isAddressAllowed($address)) {
            return EndpointResponse::error(403, 'forbidden');
        }

        if (strlen($request->getBody()) > Config::MAX_REQUEST_BODY_BYTES) {
            return EndpointResponse::refuse($this->logger, 413, 'too_large', $address, $sender, $endpoint);
        }

        $partner = $sender === '' ? null : $this->store->findByUrl($sender);

        if ($partner === null || $partner['public_key'] === '' || $sender !== $request->getHeader(RequestSignature::HEADER_SENDER)) {
            $partner = null;
            return EndpointResponse::refuse($this->logger, 401, 'unknown_sender', $address, $sender, $endpoint);
        }

        $check = RequestSignature::verify($request, Protocol::decodePublicKey($partner['public_key']), $this->ownUrl, time(), $this->nonces);

        if ($check === RequestSignature::RESULT_INVALID && $previousKey && $partner['previous_public_key'] !== '' && (int)$partner['previous_key_until'] >= time()) {
            $check = RequestSignature::verify($request, Protocol::decodePublicKey($partner['previous_public_key']), $this->ownUrl, time(), $this->nonces);
        }

        if ($check !== RequestSignature::RESULT_OK) {
            $partner = null;
            return EndpointResponse::refuse($this->logger, $check === RequestSignature::RESULT_BUSY || $check === RequestSignature::RESULT_FULL ? 503 : 401, $check, $address, $sender, $endpoint);
        }

        // Checked after the signature, so only the partner itself learns
        // that it is blocked.
        if ($partner['blocked']) {
            $url = $partner['url'];
            $partner = null;
            return EndpointResponse::refuse($this->logger, 403, 'blocked', $address, $url, $endpoint);
        }

        return null;
    }
}
