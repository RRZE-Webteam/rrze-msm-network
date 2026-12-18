<?php

namespace RRZE\MsmNetwork\Security;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Support\NetworkLock;
use RRZE\MsmNetwork\Support\NetworkOption;

defined('ABSPATH') || exit;

/**
 * Nonces of signed requests that were already used (protection against
 * replays), per sender, until Config::NONCE_TTL has passed. Network option
 * changed under a network-wide lock, so two copies of the same request
 * arriving at once cannot both pass.
 */
final class NonceStore {
    public const OPTION_NAME = 'rrze_msm_network_nonces';
    public const RESULT_OK = 'ok';
    public const RESULT_REPLAYED = 'replayed';
    public const RESULT_BUSY = 'busy';
    public const RESULT_FULL = 'full';

    private const LOCK_KEY = 'msm_network_nonces';

    private NetworkLock $lock;

    public function __construct(NetworkLock $lock) {
        $this->lock = $lock;
    }

    public function useOnce(string $sender, string $nonce, int $now): string {
        $key = substr(hash('sha256', $sender . "\n" . $nonce), 0, 32);
        $token = $this->lock->acquire(self::LOCK_KEY);
        $stored = [];
        $nonces = [];
        $storedKey = '';
        $expires = 0;
        $result = self::RESULT_OK;

        if ($token === '') {
            return self::RESULT_BUSY;
        }

        $stored = NetworkOption::readFresh(self::OPTION_NAME, []);
        $stored = is_array($stored) && is_array($stored['nonces'] ?? null) ? $stored['nonces'] : [];

        foreach ($stored as $storedKey => $expires) {
            if (is_string($storedKey) && (int)$expires > $now) {
                $nonces[$storedKey] = (int)$expires;
            }
        }

        if (isset($nonces[$key])) {
            $result = self::RESULT_REPLAYED;
        } elseif (count($nonces) >= Config::MAX_STORED_NONCES) {
            $result = self::RESULT_FULL;
        } else {
            $nonces[$key] = $now + Config::NONCE_TTL;
            update_site_option(self::OPTION_NAME, ['version' => 1, 'nonces' => $nonces]);
        }

        $this->lock->release(self::LOCK_KEY, $token);

        return $result;
    }
}
