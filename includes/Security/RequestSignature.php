<?php

namespace RRZE\MsmNetwork\Security;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\IncomingRequest;

defined('ABSPATH') || exit;

// base64 encodes keys and signatures for JSON and options; nothing is
// obfuscated (the functions are flagged because they can be misused so).
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

/**
 * Signed requests between multisites (workbook 1.3). The Ed25519 signature
 * covers method, route, SHA-256 of the body, sender, receiver, timestamp and
 * nonce. The receiver is part of it, so a partner cannot pass a request it
 * received on to a third multisite. The receiver checks the time window and
 * that the nonce was not used before (NonceStore).
 */
final class RequestSignature {
    public const HEADER_SENDER = 'X-RRZE-MSM-Network-Sender';
    public const HEADER_TIMESTAMP = 'X-RRZE-MSM-Network-Timestamp';
    public const HEADER_NONCE = 'X-RRZE-MSM-Network-Nonce';
    public const HEADER_SIGNATURE = 'X-RRZE-MSM-Network-Signature';

    public const RESULT_OK = 'ok';
    public const RESULT_MALFORMED = 'malformed';
    public const RESULT_EXPIRED = 'expired';
    public const RESULT_INVALID = 'invalid_signature';
    public const RESULT_REPLAYED = NonceStore::RESULT_REPLAYED;
    public const RESULT_BUSY = NonceStore::RESULT_BUSY;
    public const RESULT_FULL = NonceStore::RESULT_FULL;

    private const PREFIX = 'RRZE-MSM-NETWORK';

    public static function canonical(string $method, string $route, string $body, string $sender, string $receiver, string $timestamp, string $nonce): string {
        return implode("\n", [
            self::PREFIX . '-' . Config::PROTOCOL_VERSION,
            strtoupper($method),
            $route,
            hash('sha256', $body),
            $sender,
            $receiver,
            $timestamp,
            $nonce,
        ]);
    }

    /**
     * Headers of a signed request, [] if the own key cannot sign.
     *
     * @return array<string, string>
     */
    public static function createHeaders(KeyStore $keys, string $method, string $route, string $body, string $sender, string $receiver, int $now, bool $previousKey = false): array {
        return self::createHeadersWith($keys, $method, $route, $body, $sender, $receiver, (string)$now, bin2hex(random_bytes(16)), $previousKey);
    }

    /** As createHeaders(), with given timestamp and nonce (key change proof). */
    public static function createHeadersWith(KeyStore $keys, string $method, string $route, string $body, string $sender, string $receiver, string $timestamp, string $nonce, bool $previousKey): array {
        $signature = $keys->sign(self::canonical($method, $route, $body, $sender, $receiver, $timestamp, $nonce), $previousKey);

        if ($signature === '') {
            return [];
        }

        return [
            self::HEADER_SENDER => $sender,
            self::HEADER_TIMESTAMP => $timestamp,
            self::HEADER_NONCE => $nonce,
            self::HEADER_SIGNATURE => base64_encode($signature),
        ];
    }

    /**
     * Checks a request against the public key of the expected sender. The
     * nonce is recorded only after a valid signature, so unsigned requests
     * cannot fill the nonce store.
     *
     * @param string $publicKey Raw public key of the sender (32 bytes).
     * @param string $receiver  Own base URL.
     */
    public static function verify(IncomingRequest $request, string $publicKey, string $receiver, int $now, NonceStore $nonces): string {
        $sender = $request->getHeader(self::HEADER_SENDER);
        $timestamp = $request->getHeader(self::HEADER_TIMESTAMP);
        $nonce = $request->getHeader(self::HEADER_NONCE);
        $signature = (string)base64_decode($request->getHeader(self::HEADER_SIGNATURE), true);
        $message = '';

        if ($sender === '' || preg_match('/^\d{1,12}$/', $timestamp) !== 1 || preg_match('/^[0-9a-f]{32}$/', $nonce) !== 1) {
            return self::RESULT_MALFORMED;
        }

        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return self::RESULT_MALFORMED;
        }

        if (abs($now - (int)$timestamp) > Config::SIGNATURE_MAX_SKEW) {
            return self::RESULT_EXPIRED;
        }

        $message = self::canonical($request->getMethod(), $request->getRoute(), $request->getBody(), $sender, $receiver, $timestamp, $nonce);

        if (!sodium_crypto_sign_verify_detached($signature, $message, $publicKey)) {
            return self::RESULT_INVALID;
        }

        return $nonces->useOnce($sender, $nonce, $now);
    }
}
