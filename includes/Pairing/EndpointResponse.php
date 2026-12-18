<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

/** Answers of the endpoints: ['status' => HTTP status, 'body' => JSON object]. */
final class EndpointResponse {
    public static function ok(int $status, array $body): array {
        return ['status' => $status, 'body' => array_merge(['protocol' => Config::PROTOCOL_VERSION], $body)];
    }

    public static function error(int $status, string $code): array {
        return ['status' => $status, 'body' => ['protocol' => Config::PROTOCOL_VERSION, 'error' => $code]];
    }

    /**
     * Error answer with a warning in rrze.log (workbook 1.3: also refused
     * requests). Knocks (endpoint "pair") and requests of partners are
     * logged under different messages.
     */
    public static function refuse(Logger $logger, int $status, string $reason, string $address, string $partner, string $endpoint = 'pair'): array {
        $logger->warning(
            $endpoint === 'pair' ? 'RRZE-MSM-Network: Pairing request refused' : 'RRZE-MSM-Network: Partner request refused',
            ['address' => $address, 'partner' => $partner, 'endpoint' => $endpoint, 'reason' => $reason]
        );

        return self::error($status, $reason);
    }
}
