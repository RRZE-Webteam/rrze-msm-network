<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\IncomingRequest;
use RRZE\MsmNetwork\Network\NetworkUrl;
use RRZE\MsmNetwork\Security\KeyStore;
use RRZE\MsmNetwork\Security\NonceStore;
use RRZE\MsmNetwork\Security\RequestSignature;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

// base64 encodes keys for JSON and options; nothing is obfuscated.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

/**
 * Requests of other multisites for the pairing (workbook 1.3). Access is
 * checked by the check and authorize methods, which Rest\RestRoutes calls in
 * the permission_callback (workbook rule 7); the handle* methods run only
 * after that check passed. A knock is accepted only with a valid signature, a
 * fresh nonce and a successful back-check over HTTPS at the URL the sender
 * claims; it then waits for a super admin. Nothing is ever accepted
 * automatically. A knock with a valid signature that is refused afterwards
 * is kept with the reason in FailedKnockStore (blocked partners excepted). Requests of known partners are checked by
 * PartnerAuthenticator.
 *
 * Each method returns ['status' => HTTP status, 'body' => JSON object].
 */
final class PairingEndpoints {
    private const RATE_TRANSIENT = 'rrze_msm_network_knocks_';

    // State of this multisite at the partner after a status message of it.
    private const OUTBOUND_BY_STATUS = [
        Protocol::STATUS_ACCEPTED => PartnerStore::OUTBOUND_ACCEPTED,
        Protocol::STATUS_REJECTED => PartnerStore::OUTBOUND_REJECTED,
        Protocol::STATUS_PENDING => PartnerStore::OUTBOUND_REQUESTED,
        Protocol::STATUS_BLOCKED => PartnerStore::OUTBOUND_BLOCKED,
        Protocol::STATUS_NONE => PartnerStore::OUTBOUND_NONE,
    ];

    private KeyStore $keys;
    private PartnerStore $store;
    private NonceStore $nonces;
    private BackCheck $backCheck;
    private FailedKnockStore $failed;
    private PartnerAuthenticator $authenticator;
    private Logger $logger;
    private string $ownUrl;
    private string $ownName;

    public function __construct(PartnerAuthenticator $authenticator, KeyStore $keys, PartnerStore $store, NonceStore $nonces, BackCheck $backCheck, FailedKnockStore $failed, Logger $logger, string $ownUrl, string $ownName) {
        $this->authenticator = $authenticator;
        $this->keys = $keys;
        $this->store = $store;
        $this->nonces = $nonces;
        $this->backCheck = $backCheck;
        $this->failed = $failed;
        $this->logger = $logger;
        $this->ownUrl = $ownUrl;
        $this->ownName = $ownName;
    }

    /**
     * Access to POST pair: requests per address, then the sender address.
     * Null if allowed, otherwise the error answer. The sender is not known
     * yet; the signature is checked with the key in the body (handleKnock).
     */
    public function checkKnock(IncomingRequest $request): ?array {
        $address = $request->getClientAddress();

        // Counted first, also for foreign addresses, so a scanner outside the
        // ranges fills the audit log with at most a few entries per window.
        if (!$this->countKnock($address)) {
            return EndpointResponse::error(429, 'rate_limited');
        }

        if (!$this->authenticator->isAddressAllowed($address)) {
            return EndpointResponse::withAddress($this->refuse(403, 'forbidden', $address, ''), $address);
        }

        return null;
    }

    /**
     * Access to GET pair/outgoing/<id>: sender address only (not logged).
     * The refusal names the address seen here (back-check of a partner).
     */
    public function checkAddress(IncomingRequest $request): ?array {
        $address = $request->getClientAddress();

        return $this->authenticator->isAddressAllowed($address) ? null : EndpointResponse::withAddress(EndpointResponse::error(403, 'forbidden'), $address);
    }

    /**
     * Access to POST pair/status: a known partner with a valid signature,
     * whatever the state of the pairing (also a rejection is accepted).
     *
     * @return array{error: array|null, partner: array|null}
     */
    public function authorizeStatus(IncomingRequest $request): array {
        $partner = null;
        $error = $this->authenticator->authenticate($request, $partner, 'status');

        return ['error' => $error, 'partner' => $error === null ? $partner : null];
    }

    /**
     * Access to an endpoint for partners: allowed here and, unless $scope is
     * "", granted $scope (PartnerAuthenticator::authorize()).
     *
     * @return array{error: array|null, partner: array|null}
     */
    public function authorizePartner(IncomingRequest $request, string $scope, string $endpoint): array {
        return $this->authenticator->authorize($request, $scope, $endpoint);
    }

    /** POST pair: a multisite knocks (first request or counter request); after checkKnock(). */
    public function handleKnock(IncomingRequest $request): array {
        $address = $request->getClientAddress();
        $data = null;
        $url = '';
        $publicKey = '';
        $record = null;
        $check = '';
        $name = '';

        if (strlen($request->getBody()) > Config::MAX_REQUEST_BODY_BYTES) {
            return $this->refuse(413, 'too_large', $address, '');
        }

        $data = $request->getJson();

        if (!is_array($data) || !Protocol::hasVersion($data)) {
            return $this->refuse(400, 'protocol_version', $address, '');
        }

        $url = NetworkUrl::normalize((string)($data['url'] ?? ''));
        $publicKey = Protocol::decodePublicKey($data['public_key'] ?? null);

        if ($url === '' || $url !== ($data['url'] ?? '') || $url === $this->ownUrl || $publicKey === ''
            || !Protocol::isRequestId($data['request_id'] ?? null) || $request->getHeader(RequestSignature::HEADER_SENDER) !== $url) {
            return $this->refuse(400, 'invalid_request', $address, $url);
        }

        $check = RequestSignature::verify($request, $publicKey, $this->ownUrl, time(), $this->nonces);

        if ($check !== RequestSignature::RESULT_OK) {
            return $this->refuse($check === RequestSignature::RESULT_BUSY || $check === RequestSignature::RESULT_FULL ? 503 : 401, $check, $address, $url);
        }

        $record = $this->store->findByUrl($url);
        $name = Protocol::cleanName($data['name'] ?? '');

        // Before the back-check: a blocked partner makes this side send nothing.
        if ($record !== null && $record['blocked']) {
            return $this->refuse(403, 'blocked', $address, $url);
        }

        if ($record !== null && $record['public_key'] !== '' && !hash_equals((string)$record['public_key'], base64_encode($publicKey))) {
            return $this->refuseKnock(409, 'key_mismatch', $address, $url, $name);
        }

        if ($record === null && count($this->store->all()) >= Config::MAX_PARTNERS) {
            return $this->refuseKnock(503, 'too_many_partners', $address, $url, $name);
        }

        if (($record === null || $record['inbound'] !== PartnerStore::INBOUND_PENDING) && $this->store->countPendingInbound() >= Config::MAX_PENDING_INCOMING) {
            return $this->refuseKnock(503, 'too_many_requests', $address, $url, $name);
        }

        $check = $this->backCheck->check($url, (string)$data['request_id'], $publicKey);

        if ($check !== '') {
            return $this->refuseKnock(403, 'back_check_failed', $address, $url, $name, $check);
        }

        // A first knock may arrive before this multisite has a key.
        if ($this->keys->getStatus() === KeyStore::STATUS_MISSING && $this->keys->generate()) {
            $this->logger->audit('RRZE-MSM-Network: Signing key generated', ['user_id' => 0, 'previous_status' => KeyStore::STATUS_MISSING, 'fingerprint' => $this->keys->getFingerprint()]);
        }

        if (!$this->keys->isReady()) {
            return $this->refuseKnock(503, 'not_ready', $address, $url, $name);
        }

        return $this->storeKnock($url, $data, $publicKey, $address);
    }

    /**
     * GET pair/outgoing/<id>: back-check of a partner. Answers only for an
     * open request of this multisite; the request id is random, so the
     * answer reveals nothing to anyone who did not receive the knock.
     * After checkAddress().
     */
    public function handleOutgoing(string $requestId): array {
        $partner = [];

        if (Protocol::isRequestId($requestId) && $this->keys->isReady()) {
            foreach ($this->store->all() as $partner) {
                if ($partner['outbound'] === PartnerStore::OUTBOUND_REQUESTED && hash_equals($partner['outbound_request'], $requestId)) {
                    return EndpointResponse::ok(200, [
                        'request_id' => $requestId,
                        'url' => $this->ownUrl,
                        'public_key' => base64_encode($this->keys->getPublicKey()),
                        'target' => $partner['url'],
                    ]);
                }
            }
        }

        return EndpointResponse::error(404, 'not_found');
    }

    /**
     * POST pair/status: the partner decided about a request of this
     * multisite, or changed the scopes it grants. $record: the partner from
     * authorizeStatus().
     */
    public function handleStatus(IncomingRequest $request, array $record): array {
        $address = $request->getClientAddress();
        $data = $request->getJson();
        $status = '';
        $withoutRequest = false;

        $status = is_array($data) ? (string)($data['status'] ?? '') : '';

        if (!is_array($data) || !Protocol::hasVersion($data) || !isset(self::OUTBOUND_BY_STATUS[$status])) {
            return $this->refuse(400, 'invalid_request', $address, $record['url'], 'status');
        }

        if (!$this->store->begin()) {
            return $this->refuse(503, 'busy', $address, $record['url'], 'status');
        }

        $record = $this->store->get($record['id']);

        // A block, and every message of a partner that blocked this side
        // (unblocking), needs no matching request id: the signature of the
        // partner is enough, and knocks during the block changed the own id.
        $withoutRequest = $record !== null
            && (in_array($status, [Protocol::STATUS_BLOCKED, Protocol::STATUS_NONE], true) || $record['outbound'] === PartnerStore::OUTBOUND_BLOCKED);

        if ($record === null || (!$withoutRequest && ($record['outbound_request'] === '' || !hash_equals($record['outbound_request'], (string)($data['request_id'] ?? ''))))) {
            $this->store->rollback();
            return $this->refuse(409, 'unknown_request', $address, $record['url'] ?? '', 'status');
        }

        // "none" only lifts a block of the partner; otherwise nothing changes.
        if ($status !== Protocol::STATUS_NONE || $record['outbound'] === PartnerStore::OUTBOUND_BLOCKED) {
            // Decision time only on a change, not on later scope changes.
            $record['outbound_decided_at'] = in_array($status, [Protocol::STATUS_ACCEPTED, Protocol::STATUS_REJECTED], true) && $record['outbound'] !== self::OUTBOUND_BY_STATUS[$status] ? time() : $record['outbound_decided_at'];
            $record['outbound'] = self::OUTBOUND_BY_STATUS[$status];
            $record['outbound_scopes'] = $status === Protocol::STATUS_ACCEPTED ? Scopes::filter($data['scopes'] ?? null) : [];
            $record['outbound_error'] = '';
        }

        $this->store->put($record);

        if (!$this->store->commit()) {
            return $this->refuse(503, 'busy', $address, $record['url'], 'status');
        }

        $this->logger->audit('RRZE-MSM-Network: Pairing decision received', [
            'partner' => $record['url'],
            'address' => $address,
            'request_id' => (string)($data['request_id'] ?? ''),
            'status' => $status,
            'scopes' => $record['outbound_scopes'],
        ]);

        return EndpointResponse::ok(200, ['status' => 'ok']);
    }

    /**
     * GET ping: signed test request of an allowed partner; tells its scopes.
     * $partner: from authorizePartner($request, '', 'ping').
     */
    public function handlePing(IncomingRequest $request, array $partner): array {
        $this->logger->audit('RRZE-MSM-Network: Partner request', ['partner' => $partner['url'], 'address' => $request->getClientAddress(), 'endpoint' => 'ping', 'result' => 'ok']);

        return EndpointResponse::ok(200, ['status' => 'ok', 'url' => $this->ownUrl, 'scopes' => $partner['inbound_scopes']]);
    }

    private function storeKnock(string $url, array $data, string $publicKey, string $address): array {
        $replyTo = Protocol::isRequestId($data['reply_to'] ?? null) ? (string)$data['reply_to'] : '';
        $record = null;
        $isReply = false;

        if (!$this->store->begin()) {
            return $this->refuse(503, 'busy', $address, $url);
        }

        $record = $this->store->findByUrl($url) ?? PartnerStore::newRecord($url, time());
        $record['name'] = Protocol::cleanName($data['name'] ?? '');
        $record['public_key'] = base64_encode($publicKey);

        // A knock with reply_to = our open request means: the partner
        // confirmed it (counter request, variant b), with these scopes.
        $isReply = $replyTo !== '' && $record['outbound_request'] !== '' && hash_equals($record['outbound_request'], $replyTo)
            && in_array($record['outbound'], [PartnerStore::OUTBOUND_REQUESTED, PartnerStore::OUTBOUND_FAILED], true);

        if ($isReply) {
            $record['outbound'] = PartnerStore::OUTBOUND_ACCEPTED;
            $record['outbound_decided_at'] = time();
            $record['outbound_scopes'] = Scopes::filter($data['granted_scopes'] ?? null);
            $record['outbound_error'] = '';
        }

        // The latest request id of the partner; later status messages of
        // this side (changed scopes) refer to it.
        $record['inbound_request'] = (string)$data['request_id'];
        $record['address'] = $address;
        $record['address_at'] = time();
        $record['inbound_scopes_requested'] = Scopes::filter($data['scopes'] ?? null);

        if ($record['inbound'] !== PartnerStore::INBOUND_ACCEPTED) {
            $record['inbound'] = PartnerStore::INBOUND_PENDING;
            $record['inbound_requested_at'] = time();
            $record['inbound_address'] = $address;
            $record['inbound_decided_at'] = 0;
            $record['inbound_decided_by'] = 0;
        }

        $this->store->put($record);

        if (!$this->store->commit()) {
            return $this->refuse(503, 'busy', $address, $url);
        }

        $record = $this->store->findByUrl($url) ?? $record;
        $this->failed->removeUrl($url);

        $this->logger->audit('RRZE-MSM-Network: Pairing request received', [
            'partner' => $url,
            'address' => $address,
            'request_id' => $data['request_id'],
            'reply' => $isReply,
            'requested_scopes' => $record['inbound_scopes_requested'],
            'inbound' => $record['inbound'],
            'outbound' => $record['outbound'],
            'fingerprint' => KeyStore::fingerprint($publicKey),
        ]);

        return EndpointResponse::ok(202, [
            'status' => $record['inbound'] === PartnerStore::INBOUND_ACCEPTED ? Protocol::STATUS_ACCEPTED : Protocol::STATUS_PENDING,
            'url' => $this->ownUrl,
            'name' => $this->ownName,
            'public_key' => base64_encode($this->keys->getPublicKey()),
            'scopes' => $record['inbound_scopes'],
        ]);
    }

    /**
     * Counts a knock of the address; false above the limit. Not atomic: in a
     * burst a few more may pass, which the signature and back-check catch.
     */
    private function countKnock(string $address): bool {
        $key = self::RATE_TRANSIENT . substr(hash('sha256', $address), 0, 32);
        $entry = get_site_transient($key);
        $now = time();

        if (!is_array($entry) || (int)($entry['start'] ?? 0) < $now - Config::KNOCK_RATE_WINDOW) {
            $entry = ['start' => $now, 'count' => 0];
        }

        $entry['count'] = (int)$entry['count'] + 1;
        set_site_transient($key, $entry, Config::KNOCK_RATE_WINDOW);

        // Logged once per window, not for every further attempt.
        if ($entry['count'] === Config::MAX_KNOCKS_PER_ADDRESS + 1) {
            $this->refuse(429, 'rate_limited', $address, '');
        }

        return $entry['count'] <= Config::MAX_KNOCKS_PER_ADDRESS;
    }

    /**
     * Refusal of a knock with a valid signature: also kept for the admin.
     * The reason of a failed back-check goes to the sender as "detail" (wish
     * of the user, 21.12.2026): it describes only how this side reached it.
     */
    private function refuseKnock(int $status, string $reason, string $address, string $url, string $name, string $detail = ''): array {
        $response = EndpointResponse::refuse($this->logger, $status, $reason, $address, $url, 'pair', $detail);

        $this->failed->add($url, $name, $address, $reason, $detail);

        if ($detail !== '') {
            $response['body']['detail'] = $detail;
        }

        return $response;
    }

    private function refuse(int $status, string $reason, string $address, string $partner, string $endpoint = 'pair'): array {
        return EndpointResponse::refuse($this->logger, $status, $reason, $address, $partner, $endpoint);
    }
}
