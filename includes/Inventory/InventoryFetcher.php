<?php

namespace RRZE\MsmNetwork\Inventory;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Pairing\ActionLog;
use RRZE\MsmNetwork\Pairing\ActionResult;
use RRZE\MsmNetwork\Pairing\Messenger;
use RRZE\MsmNetwork\Pairing\PartnerStore;
use RRZE\MsmNetwork\Pairing\Protocol;
use RRZE\MsmNetwork\PartnerList\PartnerListAnswer;
use RRZE\MsmNetwork\Support\NetworkLock;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

/**
 * Retrieves the inventory of the partners (GET /inventory) and stores it
 * (InventoryStore): all of them in the background (WP-Cron, refreshAll()),
 * one of them on request of an admin (refreshOne()). Only partners that
 * allow this multisite with the scope inventory:read and are not blocked
 * here; stored inventories of other partners are deleted. A failing
 * partner keeps its last inventory and blocks nothing. With the inventory
 * also the list of the other partner multisites of the partner
 * (GET /partners), if the partner allows it with the scope partners:read.
 */
final class InventoryFetcher {
    private ConnectionPolicy $policy;
    private PartnerStore $partners;
    private InventoryStore $store;
    private Messenger $messenger;
    private NetworkLock $lock;
    private Logger $logger;
    private string $ownUrl;

    public function __construct(ConnectionPolicy $policy, PartnerStore $partners, InventoryStore $store, Messenger $messenger, NetworkLock $lock, Logger $logger, string $ownUrl) {
        $this->policy = $policy;
        $this->partners = $partners;
        $this->store = $store;
        $this->messenger = $messenger;
        $this->lock = $lock;
        $this->logger = $logger;
        $this->ownUrl = $ownUrl;
    }

    /** Partner whose inventory this multisite may read. */
    public static function isEligible(array $record): bool {
        return $record['outbound'] === PartnerStore::OUTBOUND_ACCEPTED && !$record['blocked']
            && in_array(Config::INVENTORY_SCOPE, $record['outbound_scopes'], true);
    }

    /** Cron: all partners. Logs a change of state; repeated results only in the info log. */
    public function refreshAll(): void {
        $token = '';
        $records = [];
        $record = [];
        $id = '';
        $previous = null;
        $entry = [];

        if (!$this->policy->canConnect()) {
            return;
        }

        $token = $this->lock->acquire(Config::INVENTORY_LOCK);

        if ($token === '') {
            $this->logger->info('RRZE-MSM-Network: Inventory retrieval skipped', ['result' => ActionResult::BUSY]);
            return;
        }

        try {
            $this->store->reload();
            $records = $this->partners->all();
            $this->dropIneligible($records);

            foreach ($records as $id => $record) {
                if (!self::isEligible($record)) {
                    continue;
                }

                $previous = $this->store->get($id);
                $entry = $this->fetch($record, $previous);
                $this->store->put($id, $entry);
                $this->logRun($record, $previous, $entry);
                $this->logList($record, $previous, $entry, false);
            }

            $this->store->save();
        } finally {
            $this->lock->release(Config::INVENTORY_LOCK, $token);
        }
    }

    /** Button "Retrieve inventory" of one partner. */
    public function refreshOne(string $id, int $userId): ActionResult {
        $record = $this->partners->get($id);
        $token = '';
        $entry = [];
        $error = [];

        if (!$this->policy->canConnect()) {
            return ActionLog::fail($this->logger, 'inventory', $userId, $id, ActionResult::DISABLED);
        }

        if ($record === null || !self::isEligible($record)) {
            return ActionLog::fail($this->logger, 'inventory', $userId, $record['url'] ?? $id, ActionResult::NO_INVENTORY_ACCESS);
        }

        $token = $this->lock->acquire(Config::INVENTORY_LOCK);

        if ($token === '') {
            return ActionLog::fail($this->logger, 'inventory', $userId, $record['url'], ActionResult::BUSY);
        }

        try {
            $this->store->reload();
            $entry = $this->fetch($record, $this->store->get($id));
            $this->store->put($id, $entry);

            if (!$this->store->save()) {
                return ActionLog::fail($this->logger, 'inventory', $userId, $record['url'], ActionResult::BUSY);
            }
        } finally {
            $this->lock->release(Config::INVENTORY_LOCK, $token);
        }

        if ($entry['error'] !== '') {
            $error = explode(':', $entry['error'], 2);
            return ActionLog::fail($this->logger, 'inventory', $userId, $record['url'], $error[0], $error[1] ?? '');
        }

        $this->logger->audit('RRZE-MSM-Network: Inventory received', ['user_id' => $userId, 'partner' => $record['url']]);
        $this->logList($record, null, $entry, true);

        return ActionResult::success(ActionResult::INVENTORY_RECEIVED);
    }

    /** New stored entry: the answer, or the previous data with the error. */
    private function fetch(array $record, ?array $previous): array {
        $result = $this->messenger->sendSigned('GET', $record['url'], Protocol::ROUTE_INVENTORY, null, $record['key_pending']);
        $data = $result->getJson();
        $now = time();
        $parsed = null;
        $entry = [
            'data' => $previous['data'] ?? null,
            'fetched_at' => (int)($previous['fetched_at'] ?? 0),
            'checked_at' => $now,
            'error' => '',
        ];

        if ($result->getError() !== '') {
            $entry['error'] = ActionResult::UNREACHABLE . ':' . $result->getErrorDetail();
        } elseif ($result->getStatus() !== 200) {
            $entry['error'] = ActionResult::REFUSED . ':' . Protocol::cleanCode(is_array($data) ? ($data['error'] ?? null) : null);
        } else {
            $parsed = InventoryAnswer::parse($data, $record['url']);
            $entry['error'] = $parsed === null ? ActionResult::INVALID_ANSWER : '';
        }

        if ($parsed !== null) {
            $entry['data'] = $parsed;
            $entry['fetched_at'] = $now;
        }

        return $this->fetchList($record, $previous, $entry);
    }

    /**
     * Partner list in $entry: null without the scope; after a failed
     * inventory request (partner down) the previous list unchanged; after a
     * failed list request the previous list with the error.
     */
    private function fetchList(array $record, ?array $previous, array $entry): array {
        $result = null;
        $data = null;
        $list = null;

        $entry['partners'] = $previous['partners'] ?? null;
        $entry['partners_error'] = (string)($previous['partners_error'] ?? '');

        if (!in_array(Config::PARTNERS_SCOPE, $record['outbound_scopes'], true)) {
            $entry['partners'] = null;
            $entry['partners_error'] = '';
            return $entry;
        }

        if ($entry['error'] !== '') {
            return $entry;
        }

        $result = $this->messenger->sendSigned('GET', $record['url'], Protocol::ROUTE_PARTNERS, null, $record['key_pending']);
        $data = $result->getJson();

        if ($result->getError() !== '') {
            $entry['partners_error'] = ActionResult::UNREACHABLE . ':' . $result->getErrorDetail();
        } elseif ($result->getStatus() !== 200) {
            $entry['partners_error'] = ActionResult::REFUSED . ':' . Protocol::cleanCode(is_array($data) ? ($data['error'] ?? null) : null);
        } else {
            $list = PartnerListAnswer::parse($data, $record['url'], $this->ownUrl);
            $entry['partners_error'] = $list === null ? ActionResult::INVALID_ANSWER : '';
            $entry['partners'] = $list ?? $entry['partners'];
        }

        return $entry;
    }

    /** Removes inventories of partners that are gone or no longer allow it. */
    private function dropIneligible(array $records): void {
        $id = '';

        foreach (array_keys($this->store->all()) as $id) {
            if (!isset($records[$id]) || !self::isEligible($records[$id])) {
                $this->store->remove($id);
            }
        }
    }

    /**
     * Partner list: a failure always on the button ($always) or as change of
     * state, the same failure again only as info; success is part of the
     * entry "Inventory received".
     */
    private function logList(array $record, ?array $previous, array $entry, bool $always): void {
        $context = ['partner' => $record['url'], 'result' => $entry['partners_error']];

        if ($entry['partners_error'] === '' || $entry['error'] !== '') {
            return;
        }

        if ($always || ($previous['partners_error'] ?? '') === '') {
            $this->logger->warning('RRZE-MSM-Network: Partner list retrieval failed', $context);
        } else {
            $this->logger->info('RRZE-MSM-Network: Partner list retrieval failed', $context);
        }
    }

    private function logRun(array $record, ?array $previous, array $entry): void {
        $changed = $previous === null || ($previous['error'] === '') !== ($entry['error'] === '');
        $context = ['partner' => $record['url'], 'result' => $entry['error'] === '' ? 'ok' : $entry['error']];

        // A change (first answer, failure, recovery) always; the same result
        // again only with info logging, so a regular background run does not flood the log.
        if (!$changed) {
            $this->logger->info($entry['error'] === '' ? 'RRZE-MSM-Network: Inventory received' : 'RRZE-MSM-Network: Inventory retrieval failed', $context);
        } elseif ($entry['error'] === '') {
            $this->logger->audit('RRZE-MSM-Network: Inventory received', $context);
        } else {
            $this->logger->warning('RRZE-MSM-Network: Inventory retrieval failed', $context);
        }
    }
}
