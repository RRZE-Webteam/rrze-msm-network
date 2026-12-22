<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Security\KeyStore;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

/**
 * Blocking and key change (workbook 1.3), actions of a super admin.
 *
 * Block: every request of the partner is refused and this multisite sends
 * it nothing but the block and unblock messages; states and scopes are
 * kept and apply again after unblocking. The partner is told by a signed
 * status message.
 *
 * Key change: a new own key; every partner that knows the old one gets it
 * through POST key (signed with the old key, proof signed with the new
 * one). Until a partner confirmed it, requests to it are signed with the
 * old key (PartnerStore "key_pending", KeyStore previous key).
 *
 * Authorisation is checked by the caller (Admin\PartnerActionHandler).
 */
final class PartnerControl {
    private ConnectionPolicy $policy;
    private KeyStore $keys;
    private PartnerStore $store;
    private Messenger $messenger;
    private Outbox $outbox;
    private Logger $logger;

    public function __construct(ConnectionPolicy $policy, KeyStore $keys, PartnerStore $store, Messenger $messenger, Logger $logger, string $ownUrl, string $ownName) {
        $this->policy = $policy;
        $this->keys = $keys;
        $this->store = $store;
        $this->messenger = $messenger;
        $this->outbox = new Outbox($keys, $store, $messenger, $logger, $ownUrl, $ownName);
        $this->logger = $logger;
    }

    /** Effective here at once, also if the partner cannot be told. */
    public function block(string $id, int $userId): ActionResult {
        $record = $this->changeBlock($id, $userId, true);

        if ($record instanceof ActionResult) {
            return $record;
        }

        $this->logger->audit('RRZE-MSM-Network: Partner blocked', PartnerStore::auditContext($record, $userId));

        return $this->tell($record, $userId, 'block', Protocol::STATUS_BLOCKED, ActionResult::PARTNER_BLOCKED_HERE);
    }

    /**
     * The previous state applies again; the partner learns it (accepted with
     * the scopes, pending, rejected, or none if it never asked).
     */
    public function unblock(string $id, int $userId): ActionResult {
        $record = $this->changeBlock($id, $userId, false);
        $result = null;

        if ($record instanceof ActionResult) {
            return $record;
        }

        $this->logger->audit('RRZE-MSM-Network: Partner unblocked', PartnerStore::auditContext($record, $userId));
        $result = $this->tell($record, $userId, 'unblock', self::statusOf($record), ActionResult::UNBLOCKED);

        // A key change that the partner missed while blocked follows now.
        if ($result->isOk() && $record['key_pending'] && $this->keys->hasPrevious()) {
            $this->sendKey($id, $userId);
        }

        return $result;
    }

    /**
     * New own key; every partner that knows the current one is marked and
     * gets the new key at once. Refused while a previous change is open.
     */
    public function rotateKey(int $userId): ActionResult {
        $partner = [];
        $previousFingerprint = $this->keys->getFingerprint();
        $marked = 0;

        if (!$this->keys->isReady()) {
            return ActionLog::fail($this->logger, 'rotate_key', $userId, '', ActionResult::NO_KEY, $this->keys->getStatus());
        }

        if ($this->keys->hasPrevious()) {
            return ActionLog::fail($this->logger, 'rotate_key', $userId, '', ActionResult::ROTATION_PENDING);
        }

        // Under the lock of the partner list, so no pairing step sees the new
        // key without the marks.
        if (!$this->store->begin()) {
            return ActionLog::fail($this->logger, 'rotate_key', $userId, '', ActionResult::BUSY);
        }

        if (!$this->keys->rotate()) {
            $this->store->rollback();
            return ActionLog::fail($this->logger, 'rotate_key', $userId, '', ActionResult::NO_KEY, $this->keys->getStatus());
        }

        foreach ($this->store->all() as $partner) {
            if ($partner['public_key'] !== '') {
                $partner['key_pending'] = true;
                $this->store->put($partner);
                $marked++;
            }
        }

        if (!$this->store->commit()) {
            // The key changed, the marks are lost: partners refuse requests
            // signed with the new key until they are paired again.
            $this->logger->error('RRZE-MSM-Network: Key changed, partners could not be marked', ['user_id' => $userId]);
            return ActionResult::failure(ActionResult::BUSY);
        }

        $this->logger->audit('RRZE-MSM-Network: Signing key changed', [
            'user_id' => $userId,
            'previous_fingerprint' => $previousFingerprint,
            'fingerprint' => $this->keys->getFingerprint(),
            'partners' => $marked,
        ]);

        if ($marked === 0) {
            $this->keys->dropPrevious();
            return ActionResult::success(ActionResult::KEY_ROTATED);
        }

        $result = $this->sendKey('', $userId);

        return $result->isOk() ? ActionResult::success(ActionResult::KEY_ROTATED) : $result;
    }

    /**
     * Sends the new key to one partner ($id) or to all that have not
     * confirmed it (""). The previous key is deleted once none is left.
     */
    public function sendKey(string $id, int $userId): ActionResult {
        $partner = [];
        $open = 0;
        $failed = 0;
        $error = '';

        if (!$this->policy->canConnect()) {
            return ActionLog::fail($this->logger, 'send_key', $userId, $id, ActionResult::DISABLED);
        }

        if (!$this->keys->hasPrevious()) {
            return ActionLog::fail($this->logger, 'send_key', $userId, $id, ActionResult::NO_KEY_UPDATE);
        }

        foreach ($this->store->all() as $partner) {
            if (!$partner['key_pending'] || ($id !== '' && $partner['id'] !== $id)) {
                continue;
            }

            // Blocked partners get the key when they are unblocked.
            $error = $partner['blocked'] ? ActionResult::BLOCKED : $this->deliverKey($partner, $userId);
            $failed += $error === '' ? 0 : 1;
            $open++;
        }

        if ($open === 0 && $id !== '') {
            return ActionLog::fail($this->logger, 'send_key', $userId, $id, ActionResult::NO_KEY_UPDATE);
        }

        if ($this->countPending() === 0) {
            $this->keys->dropPrevious();
            $this->logger->audit('RRZE-MSM-Network: Previous signing key deleted', ['user_id' => $userId]);
        }

        return $failed === 0 ? ActionResult::success(ActionResult::KEY_SENT) : ActionResult::failure(ActionResult::PARTIAL, (string)$failed);
    }

    /** Error code, "" if the partner confirmed the new key. */
    private function deliverKey(array $partner, int $userId): string {
        $result = $this->messenger->sendKey($partner['url']);
        $data = $result->getJson();
        $error = '';
        $current = null;

        if ($result->getError() !== '') {
            $error = $result->getErrorDetail();
        } elseif ($result->getStatus() !== 200 || !is_array($data) || !Protocol::hasVersion($data) || ($data['status'] ?? '') !== 'ok') {
            $error = Protocol::cleanCode(is_array($data) ? ($data['error'] ?? null) : (string)$result->getStatus());
        }

        if ($error !== '') {
            $this->logger->warning('RRZE-MSM-Network: Key delivery failed', ['user_id' => $userId, 'partner' => $partner['url'], 'detail' => $error]);
            return $error;
        }

        if ($this->store->begin()) {
            $current = $this->store->get($partner['id']);

            if ($current !== null) {
                $current['key_pending'] = false;
                $this->store->put($current);
            }

            if (!$this->store->commit()) {
                return ActionResult::BUSY;
            }
        }

        $this->logger->audit('RRZE-MSM-Network: New key delivered', ['user_id' => $userId, 'partner' => $partner['url'], 'fingerprint' => $this->keys->getFingerprint()]);

        return '';
    }

    /**
     * Sets or lifts the block; the stored record, or the failure.
     *
     * @return array|ActionResult
     */
    private function changeBlock(string $id, int $userId, bool $blocked): array|ActionResult {
        $action = $blocked ? 'block' : 'unblock';
        $record = null;

        if (!$this->store->begin()) {
            return ActionLog::fail($this->logger, $action, $userId, $id, ActionResult::BUSY);
        }

        $record = $this->store->get($id);

        if ($record === null || $record['blocked'] === $blocked) {
            $this->store->rollback();
            return ActionLog::fail($this->logger, $action, $userId, $record['url'] ?? $id, $record === null ? ActionResult::NOT_FOUND : ($blocked ? ActionResult::BLOCKED : ActionResult::NOT_BLOCKED));
        }

        $record['blocked'] = $blocked;
        $record['blocked_at'] = $blocked ? time() : 0;
        $record['blocked_by'] = $blocked ? $userId : 0;
        $this->store->put($record);

        if (!$this->store->commit()) {
            return ActionLog::fail($this->logger, $action, $userId, $record['url'], ActionResult::BUSY);
        }

        return $record;
    }

    /** Status message to the partner; the block itself already applies. */
    private function tell(array $record, int $userId, string $action, string $status, string $code): ActionResult {
        $error = '';

        if (!$this->policy->canConnect() || !$this->keys->isReady()) {
            $error = ActionResult::DISABLED;
        } elseif ($record['public_key'] === '') {
            // The partner never received anything from this side.
            return ActionResult::success($code);
        } else {
            $error = $this->outbox->sendStatus($record, $record['inbound_request'], $status, $record['inbound_scopes']);
        }

        return $error === '' ? ActionResult::success($code) : ActionLog::fail($this->logger, $action, $userId, $record['url'], ActionResult::REPLY_FAILED, $error);
    }

    /** Status that tells the partner the state after unblocking. */
    private static function statusOf(array $record): string {
        switch ($record['inbound']) {
            case PartnerStore::INBOUND_ACCEPTED:
                return Protocol::STATUS_ACCEPTED;
            case PartnerStore::INBOUND_PENDING:
                return Protocol::STATUS_PENDING;
            case PartnerStore::INBOUND_REJECTED:
                return Protocol::STATUS_REJECTED;
            default:
                return Protocol::STATUS_NONE;
        }
    }

    private function countPending(): int {
        $count = 0;
        $partner = [];

        foreach ($this->store->all() as $partner) {
            $count += $partner['key_pending'] ? 1 : 0;
        }

        return $count;
    }
}
