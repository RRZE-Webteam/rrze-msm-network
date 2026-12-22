<?php

namespace RRZE\MsmNetwork\Views;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Pairing\ActionLog;
use RRZE\MsmNetwork\Pairing\ActionResult;
use RRZE\MsmNetwork\Pairing\Messenger;
use RRZE\MsmNetwork\Pairing\PartnerStore;
use RRZE\MsmNetwork\Pairing\Protocol;
use RRZE\MultisiteManager\Extension\Logger;
use RRZE\MultisiteManager\Extension\Views;

defined('ABSPATH') || exit;

/**
 * Button "Take over dashboard views": retrieves the saved views of a
 * partner (GET /views) and stores them instead of the own ones
 * (Views::replace(), which keeps the previous views once). Only on
 * request of a super admin, never automatically (decision of the user,
 * 21.12.2026). restore() brings the previous views back.
 */
final class ViewsTakeover {
    private ConnectionPolicy $policy;
    private PartnerStore $partners;
    private Messenger $messenger;
    private Views $views;
    private Logger $logger;

    public function __construct(ConnectionPolicy $policy, PartnerStore $partners, Messenger $messenger, Views $views, Logger $logger) {
        $this->policy = $policy;
        $this->partners = $partners;
        $this->messenger = $messenger;
        $this->views = $views;
        $this->logger = $logger;
    }

    /** Partner whose views this multisite may take over. */
    public static function isEligible(array $record): bool {
        return $record['outbound'] === PartnerStore::OUTBOUND_ACCEPTED && !$record['blocked']
            && in_array(Config::VIEWS_SCOPE, $record['outbound_scopes'], true);
    }

    public function takeOver(string $id, int $userId): ActionResult {
        $record = $this->partners->get($id);
        $result = null;
        $data = null;
        $views = null;

        if (!$this->policy->canConnect()) {
            return ActionLog::fail($this->logger, 'views', $userId, $id, ActionResult::DISABLED);
        }

        if ($record === null || !self::isEligible($record)) {
            return ActionLog::fail($this->logger, 'views', $userId, $record['url'] ?? $id, ActionResult::NO_VIEWS_ACCESS);
        }

        $result = $this->messenger->sendSigned('GET', $record['url'], Protocol::ROUTE_VIEWS, null, $record['key_pending']);
        $data = $result->getJson();

        if ($result->getError() !== '') {
            return ActionLog::fail($this->logger, 'views', $userId, $record['url'], ActionResult::UNREACHABLE, $result->getErrorDetail());
        }

        if ($result->getStatus() !== 200) {
            return ActionLog::fail($this->logger, 'views', $userId, $record['url'], ActionResult::REFUSED, Protocol::cleanCode(is_array($data) ? ($data['error'] ?? null) : null));
        }

        $views = ViewsAnswer::parse($data, $record['url']);

        if ($views === null) {
            return ActionLog::fail($this->logger, 'views', $userId, $record['url'], ActionResult::INVALID_ANSWER);
        }

        if (!$this->views->replace($views)) {
            return ActionLog::fail($this->logger, 'views', $userId, $record['url'], ActionResult::VIEWS_NOT_SAVED);
        }

        $this->logger->audit('RRZE-MSM-Network: Dashboard views taken over', ['user_id' => $userId, 'partner' => $record['url'], 'count' => count($views)]);

        return ActionResult::success(ActionResult::VIEWS_TAKEN_OVER);
    }

    /** Button "Restore previous views". */
    public function restore(int $userId): ActionResult {
        if ($this->views->getBackupTime() === 0) {
            return ActionLog::fail($this->logger, 'restore_views', $userId, '', ActionResult::NO_VIEWS_BACKUP);
        }

        if (!$this->views->restoreBackup()) {
            return ActionLog::fail($this->logger, 'restore_views', $userId, '', ActionResult::VIEWS_NOT_SAVED);
        }

        $this->logger->audit('RRZE-MSM-Network: Dashboard views restored', ['user_id' => $userId]);

        return ActionResult::success(ActionResult::VIEWS_RESTORED);
    }
}
