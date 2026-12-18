<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

/** Logging of failed actions of a super admin (rrze.log, warning). */
final class ActionLog {
    /**
     * Logs the failure as warning and returns it. $partner: address of the
     * partner; its id if no partner was found; "" if none.
     */
    public static function fail(Logger $logger, string $action, int $userId, string $partner, string $code, string $detail = ''): ActionResult {
        $logger->warning('RRZE-MSM-Network: Partner action failed', [
            'user_id' => $userId,
            'action' => $action,
            'partner' => $partner,
            'result' => $code,
            'detail' => $detail,
        ]);

        return ActionResult::failure($code, $detail);
    }
}
