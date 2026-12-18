<?php

namespace RRZE\MsmNetwork\Inventory;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Pairing\ActionLog;
use RRZE\MsmNetwork\Pairing\ActionResult;
use RRZE\MsmNetwork\Pairing\Messenger;
use RRZE\MsmNetwork\Pairing\PartnerStore;
use RRZE\MsmNetwork\Pairing\Protocol;
use RRZE\MsmNetwork\Support\NetworkLock;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

/**
 * Retrieves the inventory of the partners (GET /inventory) and stores it
 * (InventoryStore): all of them in the background (WP-Cron, refreshAll()),
 * one of them on request of an admin (refreshOne()). Only partners that
 * allow this multisite with the scope inventory:read and are not blocked
 * here; stored inventories of other partners are deleted. A failing
 * partner keeps its last inventory and blocks nothing.
 */
final class InventoryFetcher {
    private ConnectionPolicy $policy;
    private PartnerStore $partners;
    private InventoryStore $store;
    private Messenger $messenger;
    private NetworkLock $lock;
    private Logger $logger;

    public function __construct(ConnectionPolicy $policy, PartnerStore $partners, InventoryStore $store, Messenger $messenger, NetworkLock $lock, Logger $logger) {
        $this->policy = $policy;
        $this->partners = $partners;
        $this->store = $store;
        $this->messenger = $messenger;
        $this->lock = $lock;
        $this->logger = $logger;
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
            $entry['error'] = ActionResult::UNREACHABLE . ':' . $result->getError();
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
