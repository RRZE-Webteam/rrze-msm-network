<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\HttpResult;
use RRZE\MsmNetwork\Security\KeyStore;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

// base64 encodes keys for JSON and options; nothing is obfuscated (the
// functions are flagged because they can be misused so).
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

/**
 * Outgoing pairing messages of this multisite: knock (first or counter
 * request) and status (decision, changed scopes). Used by PairingActions.
 */
final class Outbox {
    private KeyStore $keys;
    private PartnerStore $store;
    private Messenger $messenger;
    private Logger $logger;
    private string $ownUrl;
    private string $ownName;

    public function __construct(KeyStore $keys, PartnerStore $store, Messenger $messenger, Logger $logger, string $ownUrl, string $ownName) {
        $this->keys = $keys;
        $this->store = $store;
        $this->messenger = $messenger;
        $this->logger = $logger;
        $this->ownUrl = $ownUrl;
        $this->ownName = $ownName;
    }

    /**
     * Sends a knock for $record. Must be called after PartnerStore::begin():
     * the record is stored with the new request before it is sent, because
     * the partner checks it back (GET pair/outgoing/<id>) while this request
     * waits.
     *
     * @param string $replyTo       Request of the partner this knock answers ("" if none).
     * @param array  $requested     Scopes asked for at the partner.
     * @param array  $granted       Scopes granted to the partner (with $replyTo).
     */
    public function sendKnock(array $record, string $replyTo, array $requested, array $granted, int $userId): ActionResult {
        $requestId = Protocol::newRequestId();
        $result = null;
        $outcome = null;
        $current = null;
        $data = null;
        $context = [];

        // A knock carries the own key; the partner would see a changed key
        // and refuse it (key_mismatch) until it has received the new one.
        if ($record['key_pending']) {
            $this->store->rollback();
            return ActionLog::fail($this->logger, 'knock', $userId, $record['url'], ActionResult::KEY_UPDATE_PENDING);
        }

        $record['outbound'] = PartnerStore::OUTBOUND_REQUESTED;
        $record['outbound_request'] = $requestId;
        $record['outbound_requested_at'] = time();
        $record['outbound_requested_by'] = $userId;
        $record['outbound_decided_at'] = 0;
        $record['outbound_error'] = '';
        $record['outbound_scopes_requested'] = Scopes::filter($requested);
        $record['reply_to'] = $replyTo;
        $this->store->put($record);

        if (!$this->store->commit()) {
            $this->logger->warning('RRZE-MSM-Network: Pairing request failed', array_merge(PartnerStore::auditContext($record, $userId), ['result' => ActionResult::BUSY]));
            return ActionResult::failure(ActionResult::BUSY);
        }

        $result = $this->messenger->sendSigned('POST', $record['url'], Protocol::ROUTE_PAIR, [
            'protocol' => Config::PROTOCOL_VERSION,
            'request_id' => $requestId,
            'url' => $this->ownUrl,
            'name' => $this->ownName,
            'public_key' => base64_encode($this->keys->getPublicKey()),
            'scopes' => Scopes::filter($requested),
            'reply_to' => $replyTo,
            'granted_scopes' => $replyTo !== '' ? Scopes::filter($granted) : [],
        ]);
        $data = $result->getJson();
        $outcome = $this->evaluateKnockAnswer($record, $result);

        if ($this->store->begin()) {
            $current = $this->store->get($record['id']);

            // Skipped if the partner was removed or knocked again meanwhile.
            if ($current !== null && $current['outbound_request'] === $requestId) {
                if ($result->getAddress() !== '' && $result->getError() === '') {
                    $current['address'] = $result->getAddress();
                    $current['address_at'] = time();
                }

                if ($outcome->isOk()) {
                    $current['public_key'] = base64_encode(Protocol::decodePublicKey($data['public_key'] ?? null));
                    $current['name'] = Protocol::cleanName($data['name'] ?? '');
                    $current['outbound'] = $outcome->getCode() === ActionResult::PAIRED ? PartnerStore::OUTBOUND_ACCEPTED : PartnerStore::OUTBOUND_REQUESTED;
                    // The partner had already allowed this multisite.
                    $current['outbound_decided_at'] = $outcome->getCode() === ActionResult::PAIRED ? time() : 0;
                    $current['outbound_scopes'] = $outcome->getCode() === ActionResult::PAIRED ? Scopes::filter($data['scopes'] ?? null) : [];
                } elseif ($outcome->getCode() === ActionResult::REFUSED && $outcome->getDetail() === 'blocked') {
                    // The partner blocked this multisite; its unblock message
                    // may come without the id of this request.
                    $current['outbound'] = PartnerStore::OUTBOUND_BLOCKED;
                    $current['outbound_scopes'] = [];
                } else {
                    $current['outbound'] = PartnerStore::OUTBOUND_FAILED;
                    $current['outbound_error'] = $outcome->getCode() . ($outcome->getDetail() !== '' ? ':' . $outcome->getDetail() : '');
                }

                $this->store->put($current);
            }

            $this->store->commit();
        }

        $context = array_merge(PartnerStore::auditContext($record, $userId), [
            'request_id' => $requestId,
            'reply_to' => $replyTo,
            'requested_scopes' => Scopes::filter($requested),
            'granted_scopes' => $replyTo !== '' ? Scopes::filter($granted) : [],
            'result' => $outcome->getCode(),
            'detail' => $outcome->getDetail(),
        ]);

        // Sent requests to the info channel, failures as warning (rrze.log).
        if ($outcome->isOk()) {
            $this->logger->audit('RRZE-MSM-Network: Pairing request sent', $context);
        } else {
            $this->logger->warning('RRZE-MSM-Network: Pairing request failed', $context);
        }

        return $outcome->withPartnerUrl($record['url']);
    }

    /**
     * Tells the partner the decision about its request $requestId, with the
     * granted scopes. Error code of the partner answer, "" on success.
     */
    public function sendStatus(array $record, string $requestId, string $status, array $scopes): string {
        $result = $this->messenger->sendSigned('POST', $record['url'], Protocol::ROUTE_STATUS, [
            'protocol' => Config::PROTOCOL_VERSION,
            'request_id' => $requestId,
            'status' => $status,
            'scopes' => $status === Protocol::STATUS_ACCEPTED ? Scopes::filter($scopes) : [],
        ], $record['key_pending']);
        $data = $result->getJson();

        if ($result->getError() !== '') {
            return $result->getErrorDetail();
        }

        return $result->getStatus() === 200 ? '' : Protocol::cleanCode(is_array($data) ? ($data['error'] ?? null) : (string)$result->getStatus());
    }

    /**
     * Error code of a refused knock; for a failed back-check with the
     * reason of the partner after "|", for "forbidden" with the address the
     * partner saw after "@" (PartnerMessages).
     */
    private static function refusal(array $data): string {
        $code = Protocol::cleanCode($data['error'] ?? null);
        $detail = $code === 'back_check_failed' ? Protocol::cleanBackCheckDetail($data['detail'] ?? null) : '';

        if ($code === 'forbidden') {
            return BackCheck::refusal($data);
        }

        return $detail !== '' ? $code . '|' . $detail : $code;
    }

    private function evaluateKnockAnswer(array $record, HttpResult $result): ActionResult {
        $data = $result->getJson();
        $publicKey = '';

        if ($result->getError() !== '') {
            return ActionResult::failure(ActionResult::UNREACHABLE, $result->getErrorDetail());
        }

        if ($result->getStatus() !== 200 && $result->getStatus() !== 202) {
            return ActionResult::failure(ActionResult::REFUSED, is_array($data) ? self::refusal($data) : (string)$result->getStatus());
        }

        $publicKey = is_array($data) ? Protocol::decodePublicKey($data['public_key'] ?? null) : '';

        if (!is_array($data) || !Protocol::hasVersion($data) || $publicKey === '' || ($data['url'] ?? '') !== $record['url']
            || !in_array($data['status'] ?? '', [Protocol::STATUS_PENDING, Protocol::STATUS_ACCEPTED], true)) {
            return ActionResult::failure(ActionResult::INVALID_ANSWER);
        }

        // The partner's key is learnt once (TLS of its host); a different key
        // later is refused until the partner is removed and paired again.
        if ($record['public_key'] !== '' && !hash_equals((string)$record['public_key'], base64_encode($publicKey))) {
            return ActionResult::failure(ActionResult::KEY_MISMATCH);
        }

        return ActionResult::success($data['status'] === Protocol::STATUS_ACCEPTED ? ActionResult::PAIRED : ActionResult::REQUEST_SENT);
    }
}
