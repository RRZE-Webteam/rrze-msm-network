<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Network\NetworkUrl;
use RRZE\MsmNetwork\Security\KeyStore;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

/**
 * Actions of a super admin on this multisite (workbook 1.3): knock at a
 * partner with the scopes asked for, confirm an incoming request with all
 * or fewer of the requested scopes (confirming sends the counter request,
 * variant b), reject, change the scopes of a partner, remove a partner,
 * check the connection. Authorisation is checked by the caller
 * (Admin\PartnerActionHandler).
 */
final class PairingActions {
    private ConnectionPolicy $policy;
    private KeyStore $keys;
    private PartnerStore $store;
    private Messenger $messenger;
    private Outbox $outbox;
    private Logger $logger;
    private string $ownUrl;

    public function __construct(ConnectionPolicy $policy, KeyStore $keys, PartnerStore $store, Messenger $messenger, Logger $logger, string $ownUrl, string $ownName) {
        $this->policy = $policy;
        $this->keys = $keys;
        $this->store = $store;
        $this->messenger = $messenger;
        $this->outbox = new Outbox($keys, $store, $messenger, $logger, $ownUrl, $ownName);
        $this->logger = $logger;
        $this->ownUrl = $ownUrl;
    }

    /** Creates the own key pair if there is none or the stored one is unreadable. */
    public function generateKey(int $userId): ActionResult {
        $previous = $this->keys->getStatus();

        if (!$this->keys->generate()) {
            return $this->fail('generate_key', $userId, '', $previous === KeyStore::STATUS_OK ? ActionResult::KEY_EXISTS : ActionResult::NO_KEY, $previous);
        }

        $this->logger->audit('RRZE-MSM-Network: Signing key generated', [
            'user_id' => $userId,
            'previous_status' => $previous,
            'fingerprint' => $this->keys->getFingerprint(),
        ]);

        return ActionResult::success(ActionResult::KEY_GENERATED);
    }

    /**
     * @param array|null $scopes Scopes to ask for; null: the ones asked for
     *                           last time ("send request again"), for a new
     *                           partner Config::DEFAULT_REQUESTED_SCOPES.
     */
    public function knock(string $url, int $userId, ?array $scopes = null): ActionResult {
        $error = $this->checkReady(true, $userId, 'knock', $url);
        $partnerUrl = NetworkUrl::normalize($url);
        $record = null;

        if ($error !== null) {
            return $error;
        }

        if ($partnerUrl === '') {
            return $this->fail('knock', $userId, $url, ActionResult::INVALID_URL);
        }

        if ($partnerUrl === $this->ownUrl) {
            return $this->fail('knock', $userId, $url, ActionResult::OWN_URL);
        }

        if (!$this->store->begin()) {
            return $this->fail('knock', $userId, $url, ActionResult::BUSY);
        }

        $record = $this->store->findByUrl($partnerUrl);

        if ($record !== null && $record['blocked']) {
            $this->store->rollback();
            return $this->fail('knock', $userId, $url, ActionResult::BLOCKED);
        }

        if ($record !== null && $record['outbound'] === PartnerStore::OUTBOUND_ACCEPTED) {
            $this->store->rollback();
            return $this->fail('knock', $userId, $url, ActionResult::ALREADY_PAIRED);
        }

        if ($record === null && count($this->store->all()) >= Config::MAX_PARTNERS) {
            $this->store->rollback();
            return $this->fail('knock', $userId, $url, ActionResult::TOO_MANY_PARTNERS);
        }

        $record = $record ?? PartnerStore::newRecord($partnerUrl, time());
        $scopes = $scopes ?? ($record['outbound'] !== PartnerStore::OUTBOUND_NONE ? $record['outbound_scopes_requested'] : Config::DEFAULT_REQUESTED_SCOPES);

        // If this side already accepted the partner, the knock also tells it
        // so, with the scopes granted here.
        if ($record['inbound'] === PartnerStore::INBOUND_ACCEPTED) {
            return $this->outbox->sendKnock($record, $record['inbound_request'], $scopes, $record['inbound_scopes'], $userId);
        }

        return $this->outbox->sendKnock($record, '', $scopes, [], $userId);
    }

    /**
     * @param array|null $grant   Scopes granted to the partner; only requested
     *                            ones count. Null: all requested.
     * @param array|null $request Scopes asked for in the counter request; null:
     *                            Config::DEFAULT_REQUESTED_SCOPES.
     */
    public function confirm(string $id, int $userId, ?array $grant = null, ?array $request = null): ActionResult {
        $error = $this->checkReady(false, $userId, 'confirm', $id);
        $record = null;
        $statusError = '';

        if ($error !== null) {
            return $error;
        }

        if (!$this->store->begin()) {
            return $this->fail('confirm', $userId, $id, ActionResult::BUSY);
        }

        $record = $this->store->get($id);

        if ($record === null || $record['inbound'] !== PartnerStore::INBOUND_PENDING) {
            $this->store->rollback();
            return $this->fail('confirm', $userId, $id, $record === null ? ActionResult::NOT_FOUND : ActionResult::NOT_PENDING);
        }

        if ($record['blocked']) {
            $this->store->rollback();
            return $this->fail('confirm', $userId, $record['url'], ActionResult::BLOCKED);
        }

        $record['inbound'] = PartnerStore::INBOUND_ACCEPTED;
        $record['inbound_decided_at'] = time();
        $record['inbound_decided_by'] = $userId;
        // Fewer scopes than requested may be granted, never more.
        $record['inbound_scopes'] = Scopes::intersect($grant ?? $record['inbound_scopes_requested'], $record['inbound_scopes_requested']);

        if ($record['outbound'] === PartnerStore::OUTBOUND_ACCEPTED) {
            // Nothing to ask for; only tell the partner.
            $this->store->put($record);

            if (!$this->store->commit()) {
                return $this->fail('confirm', $userId, $id, ActionResult::BUSY);
            }

            $this->logger->audit('RRZE-MSM-Network: Pairing request confirmed', PartnerStore::auditContext($record, $userId));
            $statusError = $this->outbox->sendStatus($record, $record['inbound_request'], Protocol::STATUS_ACCEPTED, $record['inbound_scopes']);

            return $statusError === '' ? ActionResult::success(ActionResult::CONFIRMED) : $this->fail('confirm', $userId, $record['url'], ActionResult::REPLY_FAILED, $statusError);
        }

        // Variant b: the confirmation is answered with a counter request;
        // sendKnock() stores the confirmation together with the request.
        $error = $this->outbox->sendKnock($record, $record['inbound_request'], $request ?? Config::DEFAULT_REQUESTED_SCOPES, $record['inbound_scopes'], $userId);

        if ($error->getCode() !== ActionResult::BUSY) {
            $this->logger->audit('RRZE-MSM-Network: Pairing request confirmed', PartnerStore::auditContext($record, $userId));
        }

        // A failed counter request was logged by the Outbox.
        return $error->isOk() ? ActionResult::success(ActionResult::CONFIRMED) : ActionResult::failure(ActionResult::REPLY_FAILED, $error->getCode() . ($error->getDetail() !== '' ? ':' . $error->getDetail() : ''));
    }

    public function reject(string $id, int $userId): ActionResult {
        $record = null;
        $statusError = '';

        if (!$this->store->begin()) {
            return $this->fail('reject', $userId, $id, ActionResult::BUSY);
        }

        $record = $this->store->get($id);

        if ($record === null || $record['inbound'] !== PartnerStore::INBOUND_PENDING) {
            $this->store->rollback();
            return $this->fail('reject', $userId, $id, $record === null ? ActionResult::NOT_FOUND : ActionResult::NOT_PENDING);
        }

        $record['inbound'] = PartnerStore::INBOUND_REJECTED;
        $record['inbound_decided_at'] = time();
        $record['inbound_decided_by'] = $userId;
        $record['inbound_scopes'] = [];
        $this->store->put($record);

        if (!$this->store->commit()) {
            return $this->fail('reject', $userId, $id, ActionResult::BUSY);
        }

        $this->logger->audit('RRZE-MSM-Network: Pairing request rejected by admin', PartnerStore::auditContext($record, $userId));

        // Best effort: the partner learns it, otherwise its request expires.
        $statusError = $this->policy->canConnect() && $this->keys->isReady()
            ? $this->outbox->sendStatus($record, $record['inbound_request'], Protocol::STATUS_REJECTED, [])
            : ActionResult::DISABLED;

        if ($statusError !== '') {
            $this->logger->warning('RRZE-MSM-Network: Partner not informed of rejection', array_merge(PartnerStore::auditContext($record, $userId), ['detail' => $statusError]));
        }

        return ActionResult::success(ActionResult::REJECTED);
    }

    /**
     * Changes the scopes granted to an allowed partner (any known scopes,
     * also more than it asked for) and tells the partner. Effective here at
     * once, also if the partner cannot be informed.
     */
    public function changeScopes(string $id, int $userId, array $scopes): ActionResult {
        $error = $this->checkReady(false, $userId, 'change_scopes', $id);
        $record = null;
        $previous = [];
        $statusError = '';

        if ($error !== null) {
            return $error;
        }

        if (!$this->store->begin()) {
            return $this->fail('change_scopes', $userId, $id, ActionResult::BUSY);
        }

        $record = $this->store->get($id);

        if ($record === null || $record['inbound'] !== PartnerStore::INBOUND_ACCEPTED) {
            $this->store->rollback();
            return $this->fail('change_scopes', $userId, $id, $record === null ? ActionResult::NOT_FOUND : ActionResult::NOT_ACCEPTED);
        }

        if ($record['blocked']) {
            $this->store->rollback();
            return $this->fail('change_scopes', $userId, $record['url'], ActionResult::BLOCKED);
        }

        $previous = $record['inbound_scopes'];
        $record['inbound_scopes'] = Scopes::filter($scopes);
        $this->store->put($record);

        if (!$this->store->commit()) {
            return $this->fail('change_scopes', $userId, $id, ActionResult::BUSY);
        }

        $this->logger->audit('RRZE-MSM-Network: Partner scopes changed', array_merge(PartnerStore::auditContext($record, $userId), ['previous_inbound_scopes' => $previous]));
        $statusError = $this->outbox->sendStatus($record, $record['inbound_request'], Protocol::STATUS_ACCEPTED, $record['inbound_scopes']);

        return $statusError === '' ? ActionResult::success(ActionResult::SCOPES_CHANGED) : $this->fail('change_scopes', $userId, $record['url'], ActionResult::REPLY_FAILED, $statusError);
    }

    /** Removes the partner here only; the partner is not notified. */
    public function remove(string $id, int $userId): ActionResult {
        $record = null;

        if (!$this->store->begin()) {
            return $this->fail('remove', $userId, $id, ActionResult::BUSY);
        }

        $record = $this->store->get($id);

        if ($record === null) {
            $this->store->rollback();
            return $this->fail('remove', $userId, $id, ActionResult::NOT_FOUND);
        }

        // A block is lifted first; otherwise removing would end it and the
        // partner could knock again as a new one.
        if ($record['blocked']) {
            $this->store->rollback();
            return $this->fail('remove', $userId, $record['url'], ActionResult::BLOCKED);
        }

        $this->store->remove($id);

        if (!$this->store->commit()) {
            return $this->fail('remove', $userId, $id, ActionResult::BUSY);
        }

        $this->logger->audit('RRZE-MSM-Network: Partner removed', PartnerStore::auditContext($record, $userId));

        return ActionResult::success(ActionResult::REMOVED);
    }

    /**
     * Signed test request: does the partner accept requests of this
     * multisite, and with which scopes?
     */
    public function ping(string $id, int $userId): ActionResult {
        $error = $this->checkReady(false, $userId, 'ping', $id);
        $record = $this->store->get($id);
        $result = null;
        $data = null;
        $accepted = false;

        if ($error !== null) {
            return $error;
        }

        if ($record === null) {
            return $this->fail('ping', $userId, $id, ActionResult::NOT_FOUND);
        }

        if ($record['blocked']) {
            return $this->fail('ping', $userId, $record['url'], ActionResult::BLOCKED);
        }

        $result = $this->messenger->sendSigned('GET', $record['url'], Protocol::ROUTE_PING, null, $record['key_pending']);
        $data = $result->getJson();
        $accepted = $result->getStatus() === 200 && is_array($data) && Protocol::hasVersion($data) && ($data['status'] ?? '') === 'ok';

        if ($this->store->begin()) {
            $record = $this->store->get($id);

            if ($record !== null) {
                $record['outbound_checked_at'] = time();

                if ($result->getAddress() !== '' && $result->getError() === '') {
                    $record['address'] = $result->getAddress();
                    $record['address_at'] = time();
                }

                if ($accepted) {
                    $record['outbound'] = PartnerStore::OUTBOUND_ACCEPTED;
                    $record['outbound_scopes'] = Scopes::filter($data['scopes'] ?? null);
                } elseif ($result->getStatus() === 403 && is_array($data) && ($data['error'] ?? '') === ActionResult::BLOCKED) {
                    // The partner blocked this multisite (its message may have been lost).
                    $record['outbound'] = PartnerStore::OUTBOUND_BLOCKED;
                    $record['outbound_scopes'] = [];
                }

                $this->store->put($record);
            }

            $this->store->commit();
        }

        if ($accepted) {
            $this->logger->audit('RRZE-MSM-Network: Connection checked', ['user_id' => $userId, 'partner' => $record['url'] ?? $id, 'result' => ActionResult::PING_OK, 'scopes' => Scopes::filter($data['scopes'] ?? null)]);
            return ActionResult::success(ActionResult::PING_OK);
        }

        if ($result->getError() !== '') {
            return $this->fail('ping', $userId, (string)($record['url'] ?? $id), ActionResult::UNREACHABLE, $result->getErrorDetail());
        }

        return $this->fail('ping', $userId, (string)($record['url'] ?? $id), ActionResult::PING_NOT_ACCEPTED, Protocol::cleanCode(is_array($data) ? ($data['error'] ?? null) : null));
    }

    /**
     * Null if requests can be sent: network function on, own URL usable,
     * key readable. $createKey: create a missing key (first knock).
     */
    private function checkReady(bool $createKey, int $userId, string $action, string $partner): ?ActionResult {
        if (!$this->policy->canConnect()) {
            return $this->fail($action, $userId, $partner, ActionResult::DISABLED);
        }

        if ($this->ownUrl === '') {
            return $this->fail($action, $userId, $partner, ActionResult::OWN_URL_INVALID);
        }

        if ($createKey && $this->keys->getStatus() === KeyStore::STATUS_MISSING) {
            $this->generateKey($userId);
        }

        return $this->keys->isReady() ? null : $this->fail($action, $userId, $partner, ActionResult::NO_KEY, $this->keys->getStatus());
    }

    private function fail(string $action, int $userId, string $partner, string $code, string $detail = ''): ActionResult {
        return ActionLog::fail($this->logger, $action, $userId, $partner, $code, $detail);
    }
}
