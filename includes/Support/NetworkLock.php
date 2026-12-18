<?php

namespace RRZE\MsmNetwork\Support;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\Api;

defined('ABSPATH') || exit;

/**
 * Network-wide lock of the MSM (Api::acquireLock(), GET_LOCK without waiting)
 * with a few short attempts, for read-modify-write of network options that
 * several requests may change at the same time (partners, nonces).
 */
final class NetworkLock {
    private Api $api;

    public function __construct(Api $api) {
        $this->api = $api;
    }

    /** Token of the lock, "" if it could not be acquired. */
    public function acquire(string $key): string {
        $token = '';
        $attempt = 0;

        for ($attempt = 0; $attempt < Config::LOCK_ATTEMPTS; $attempt++) {
            $token = $this->api->acquireLock($key);

            if ($token !== '') {
                return $token;
            }

            usleep(Config::LOCK_RETRY_DELAY_MS * 1000);
        }

        return '';
    }

    public function release(string $key, string $token): void {
        if ($token !== '') {
            $this->api->releaseLock($key, $token);
        }
    }
}
