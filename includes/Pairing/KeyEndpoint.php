<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\IncomingRequest;
use RRZE\MsmNetwork\Security\KeyStore;
use RRZE\MsmNetwork\Security\RequestSignature;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

// base64 encodes keys for options; nothing is obfuscated (the functions are
// flagged because they can be misused so).
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

/**
 * POST key: a partner changed its key (workbook 1.3). The request is signed
 * with the key stored here; the body carries the new key and a proof signed
 * with it (Protocol::keyProof()), bound to sender, receiver and this
 * request. The old key is kept until Config::KEY_ROTATION_GRACE, but only
 * to accept a repetition of this message (lost answer), never for other
 * requests.
 *
 * Limit: whoever holds the old key can change it the same way. A stolen
 * key is handled by blocking or removing the partner, not by a key change.
 */
final class KeyEndpoint {
    private PartnerAuthenticator $authenticator;
    private PartnerStore $store;
    private Logger $logger;
    private string $ownUrl;

    public function __construct(PartnerAuthenticator $authenticator, PartnerStore $store, Logger $logger, string $ownUrl) {
        $this->authenticator = $authenticator;
        $this->store = $store;
        $this->logger = $logger;
        $this->ownUrl = $ownUrl;
    }

    /**
     * Access (permission_callback): a known partner, not blocked, signed
     * with its current key or, within the grace period, its previous one.
     *
     * @return array{error: array|null, partner: array|null}
     */
    public function authorize(IncomingRequest $request): array {
        $partner = null;
        $error = $this->authenticator->authenticate($request, $partner, 'key', true);

        return ['error' => $error, 'partner' => $error === null ? $partner : null];
    }

    public function handle(IncomingRequest $request, array $partner): array {
        $address = $request->getClientAddress();
        $data = $request->getJson();
        $newKey = is_array($data) ? Protocol::decodePublicKey($data['public_key'] ?? null) : '';
        $proof = is_array($data) && is_string($data['proof'] ?? null) ? (string)base64_decode($data['proof'], true) : '';
        $record = null;
        $oldKey = '';

        if (!is_array($data) || !Protocol::hasVersion($data) || $newKey === '' || strlen($proof) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return EndpointResponse::refuse($this->logger, 400, 'invalid_request', $address, $partner['url'], 'key');
        }

        if (!sodium_crypto_sign_verify_detached($proof, Protocol::keyProof(
            $partner['url'],
            $this->ownUrl,
            $newKey,
            $request->getHeader(RequestSignature::HEADER_TIMESTAMP),
            $request->getHeader(RequestSignature::HEADER_NONCE)
        ), $newKey)) {
            return EndpointResponse::refuse($this->logger, 400, 'invalid_key_proof', $address, $partner['url'], 'key');
        }

        // Repetition after a lost answer: nothing to change.
        if (hash_equals((string)$partner['public_key'], base64_encode($newKey))) {
            return EndpointResponse::ok(200, ['status' => 'ok', 'fingerprint' => KeyStore::fingerprint($newKey)]);
        }

        if (!$this->store->begin()) {
            return EndpointResponse::refuse($this->logger, 503, 'busy', $address, $partner['url'], 'key');
        }

        $record = $this->store->get($partner['id']);

        // The key may have changed since the check (parallel request).
        if ($record === null || !hash_equals((string)$record['public_key'], (string)$partner['public_key'])) {
            $this->store->rollback();
            return EndpointResponse::refuse($this->logger, 409, 'key_changed', $address, $partner['url'], 'key');
        }

        $oldKey = (string)$record['public_key'];
        $record['previous_public_key'] = $oldKey;
        $record['previous_key_until'] = time() + Config::KEY_ROTATION_GRACE;
        $record['public_key'] = base64_encode($newKey);
        $this->store->put($record);

        if (!$this->store->commit()) {
            return EndpointResponse::refuse($this->logger, 503, 'busy', $address, $partner['url'], 'key');
        }

        $this->logger->audit('RRZE-MSM-Network: Partner key changed', [
            'partner' => $partner['url'],
            'address' => $address,
            'previous_fingerprint' => KeyStore::fingerprint(Protocol::decodePublicKey($oldKey)),
            'fingerprint' => KeyStore::fingerprint($newKey),
        ]);

        return EndpointResponse::ok(200, ['status' => 'ok', 'fingerprint' => KeyStore::fingerprint($newKey)]);
    }
}
