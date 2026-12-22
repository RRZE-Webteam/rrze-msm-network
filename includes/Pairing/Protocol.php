<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Config;

defined('ABSPATH') || exit;

// base64 encodes keys and signatures for JSON and options; nothing is
// obfuscated (the functions are flagged because they can be misused so).
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

/** Routes and field checks of the pairing protocol (version Config::PROTOCOL_VERSION). */
final class Protocol {
    public const ROUTE_PAIR = '/' . Config::REST_NAMESPACE . '/pair';
    public const ROUTE_OUTGOING = '/' . Config::REST_NAMESPACE . '/pair/outgoing/';
    public const ROUTE_STATUS = '/' . Config::REST_NAMESPACE . '/pair/status';
    public const ROUTE_PING = '/' . Config::REST_NAMESPACE . '/ping';
    public const ROUTE_KEY = '/' . Config::REST_NAMESPACE . '/key';
    // Stage 2: summary of the inventory, needs the scope inventory:read.
    public const ROUTE_INVENTORY = '/' . Config::REST_NAMESPACE . '/inventory';
    // Other partner multisites, needs the scope partners:read.
    public const ROUTE_PARTNERS = '/' . Config::REST_NAMESPACE . '/partners';
    // Saved dashboard views, needs the scope views:read.
    public const ROUTE_VIEWS = '/' . Config::REST_NAMESPACE . '/views';

    public const STATUS_PENDING = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REJECTED = 'rejected';
    // Only in pair/status: the sender blocked this multisite, and "none"
    // after unblocking if there was no request.
    public const STATUS_BLOCKED = 'blocked';
    public const STATUS_NONE = 'none';

    // First line of the proof that the sender has the new key (key change).
    public const KEY_PROOF_CONTEXT = 'RRZE-MSM-NETWORK-KEY-' . Config::PROTOCOL_VERSION;

    public static function newRequestId(): string {
        return bin2hex(random_bytes(16));
    }

    public static function isRequestId(mixed $value): bool {
        return is_string($value) && preg_match('/^[0-9a-f]{32}$/', $value) === 1;
    }

    /** Raw Ed25519 public key from base64, "" if invalid. */
    public static function decodePublicKey(mixed $value): string {
        $key = is_string($value) ? (string)base64_decode($value, true) : '';

        return strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $key : '';
    }

    /** Name of a partner as plain text, shortened. */
    public static function cleanName(mixed $value): string {
        $name = is_string($value) ? (string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $value) : '';

        return trim(mb_substr(trim(wp_strip_all_tags($name)), 0, Config::MAX_PARTNER_NAME_LENGTH));
    }

    /** Error code of a partner answer, reduced to a harmless token. */
    public static function cleanCode(mixed $value): string {
        return is_string($value) && preg_match('/^[a-z_]{1,40}$/', $value) === 1 ? $value : 'unknown';
    }

    /** A single IP address of a partner answer, "" if invalid. */
    public static function cleanAddress(mixed $value): string {
        return is_string($value) && strlen($value) <= 45 && filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : '';
    }

    /**
     * Reason of a failed back-check sent by the partner (BackCheck::check()),
     * reduced to a harmless token: an error code or HTTP status, optionally
     * with "@" and a "," separated address list; "" otherwise.
     */
    public static function cleanBackCheckDetail(mixed $value): string {
        return is_string($value) && preg_match('/^[a-z_0-9]{1,40}(@[0-9a-fA-F:.,]{1,' . Config::MAX_BACK_CHECK_DETAIL . '})?$/', $value) === 1 ? $value : '';
    }

    /**
     * Text signed with the new key on a key change: binds the new key to
     * sender, receiver and this one request (timestamp and nonce of the
     * signed request).
     */
    public static function keyProof(string $sender, string $receiver, string $newPublicKey, string $timestamp, string $nonce): string {
        return implode("\n", [self::KEY_PROOF_CONTEXT, $sender, $receiver, base64_encode($newPublicKey), $timestamp, $nonce]);
    }

    public static function hasVersion(array $data): bool {
        return ($data['protocol'] ?? null) === Config::PROTOCOL_VERSION;
    }
}
