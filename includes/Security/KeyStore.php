<?php

namespace RRZE\MsmNetwork\Security;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Support\NetworkLock;

defined('ABSPATH') || exit;

// base64 encodes keys and signatures for JSON and options; nothing is
// obfuscated (the functions are flagged because they can be misused so).
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

/**
 * The own Ed25519 key pair of this multisite (workbook 1.3, decision of
 * 17.12.2026). The secret key is stored encrypted (sodium secretbox with a
 * key derived from AUTH_KEY and a fixed purpose) in a network option and
 * never leaves this class: no getter, no output in forms, logs or REST
 * answers. Only the public key and its fingerprint are shown.
 *
 * Limit: protects the key if only the database leaks, not if files and
 * database are accessible together (AUTH_KEY is in wp-config.php).
 *
 * Key change (rotate()): the previous key pair is kept, encrypted the same
 * way, for Config::KEY_ROTATION_GRACE seconds, so requests to partners that
 * have not received the new key can still be signed (sign(..., true)).
 */
final class KeyStore {
    public const OPTION_NAME = 'rrze_msm_network_keypair';

    public const STATUS_OK = 'ok';
    public const STATUS_MISSING = 'missing';
    public const STATUS_UNREADABLE = 'unreadable';
    public const STATUS_NO_AUTH_KEY = 'no_auth_key';
    public const STATUS_NO_SODIUM = 'no_sodium';

    // 2: previous key pair after a key change (0.1.0-9).
    private const FORMAT_VERSION = 2;
    // Name of the network-wide lock around generate().
    private const LOCK_KEY = 'msm_network_keypair';

    private string $authKey;
    private ?string $status = null;
    private string $publicKey = '';
    private ?NetworkLock $lock = null;

    public function __construct(string $authKey) {
        $this->authKey = $authKey;
    }

    public static function fromWordPress(): self {
        return new self(defined('AUTH_KEY') ? (string)AUTH_KEY : '');
    }

    /**
     * Network-wide lock for generate(): two first knocks at the same time
     * must not create two key pairs (plugin review 22.12.2026).
     */
    public function useLock(NetworkLock $lock): void {
        $this->lock = $lock;
    }

    public function getStatus(): string {
        if ($this->status === null) {
            $this->status = $this->determineStatus();
        }

        return $this->status;
    }

    public function isReady(): bool {
        return $this->getStatus() === self::STATUS_OK;
    }

    /** Raw public key (32 bytes), "" if there is no readable key pair. */
    public function getPublicKey(): string {
        return $this->isReady() ? $this->publicKey : '';
    }

    public function getFingerprint(): string {
        return $this->isReady() ? self::fingerprint($this->publicKey) : '';
    }

    /**
     * Creates a new key pair. Refused if a readable one exists (replacing it
     * breaks every pairing) or AUTH_KEY/sodium are missing.
     */
    public function generate(): bool {
        $token = '';
        $status = '';
        $created = false;

        if ($this->lock !== null) {
            $token = $this->lock->acquire(self::LOCK_KEY);

            if ($token === '') {
                return false;
            }

            // Read again under the lock: another request may have created
            // the key pair meanwhile.
            $this->status = null;
        }

        try {
            $status = $this->getStatus();

            if ($status === self::STATUS_MISSING || $status === self::STATUS_UNREADABLE) {
                update_site_option(self::OPTION_NAME, array_merge(['version' => self::FORMAT_VERSION], $this->newKeyPair()));
                $this->status = null;
                $created = $this->isReady();
            }
        } finally {
            if ($this->lock !== null) {
                $this->lock->release(self::LOCK_KEY, $token);
            }
        }

        return $created;
    }

    /**
     * Key change: a new key pair; the current one becomes the previous one
     * for Config::KEY_ROTATION_GRACE seconds. Refused without a readable key
     * or while a previous key is still kept (one change at a time).
     */
    public function rotate(): bool {
        $stored = get_site_option(self::OPTION_NAME, null);

        if (!$this->isReady() || $this->hasPrevious() || !is_array($stored)) {
            return false;
        }

        update_site_option(self::OPTION_NAME, array_merge(['version' => self::FORMAT_VERSION], $this->newKeyPair(), [
            'previous' => [
                'public_key' => $stored['public_key'],
                'secret_key' => $stored['secret_key'],
                'retired_at' => time(),
            ],
        ]));
        $this->status = null;

        return $this->isReady();
    }

    /** A previous key is kept and its grace period has not ended. */
    public function hasPrevious(): bool {
        return $this->getPreviousPublicKey() !== '';
    }

    /** Raw previous public key, "" if none (or its grace period ended). */
    public function getPreviousPublicKey(): string {
        $previous = $this->readPrevious();

        return $previous === null ? '' : $previous['public_key'];
    }

    /** End of the grace period of the previous key, 0 if none. */
    public function getPreviousExpiry(): int {
        $previous = $this->readPrevious();

        return $previous === null ? 0 : $previous['retired_at'] + Config::KEY_ROTATION_GRACE;
    }

    /** Deletes the previous key (all partners have the new one). */
    public function dropPrevious(): void {
        $stored = get_site_option(self::OPTION_NAME, null);

        if (is_array($stored) && isset($stored['previous'])) {
            unset($stored['previous']);
            update_site_option(self::OPTION_NAME, $stored);
        }
    }

    /**
     * Raw Ed25519 signature of the message, "" without a readable key.
     * $previous: with the previous key (key change); "" if there is none.
     */
    public function sign(string $message, bool $previous = false): string {
        $secretKey = $previous ? $this->readPreviousSecretKey() : $this->readSecretKey();
        $signature = '';

        if ($secretKey === '') {
            return '';
        }

        $signature = sodium_crypto_sign_detached($message, $secretKey);
        sodium_memzero($secretKey);

        return $signature;
    }

    /** Hex groups of SHA-256 of the public key, for comparing by eye. */
    public static function fingerprint(string $publicKey): string {
        return implode(' ', str_split(substr(hash('sha256', $publicKey), 0, 32), 4));
    }

    private function determineStatus(): string {
        $secretKey = '';

        if (!function_exists('sodium_crypto_sign_detached')) {
            return self::STATUS_NO_SODIUM;
        }

        if (!$this->hasUsableAuthKey()) {
            return self::STATUS_NO_AUTH_KEY;
        }

        if (!is_array(get_site_option(self::OPTION_NAME, null))) {
            return self::STATUS_MISSING;
        }

        $secretKey = $this->decryptSecretKey();

        if ($secretKey === '') {
            return self::STATUS_UNREADABLE;
        }

        sodium_memzero($secretKey);

        return self::STATUS_OK;
    }

    private function hasUsableAuthKey(): bool {
        return strlen($this->authKey) >= Config::MIN_AUTH_KEY_LENGTH && $this->authKey !== Config::WP_CONFIG_SAMPLE_KEY;
    }

    private function readSecretKey(): string {
        return $this->isReady() ? $this->decryptSecretKey() : '';
    }

    /** New key pair as stored: public key, encrypted secret key, time. */
    private function newKeyPair(): array {
        $keyPair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keyPair);
        $value = [
            'public_key' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
            'secret_key' => $this->encrypt($secretKey),
            'created_at' => time(),
        ];

        sodium_memzero($secretKey);
        sodium_memzero($keyPair);

        return $value;
    }

    private function encrypt(string $secretKey): string {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($secretKey, $nonce, $this->deriveKey()));
    }

    /**
     * Previous key pair within its grace period, with the raw public key;
     * null if none, expired, or the current key is not readable.
     *
     * @return array{public_key: string, secret_key: string, retired_at: int}|null
     */
    private function readPrevious(): ?array {
        $stored = get_site_option(self::OPTION_NAME, null);
        $previous = is_array($stored) ? ($stored['previous'] ?? null) : null;
        $publicKey = '';

        if (!$this->isReady() || !is_array($previous) || !is_string($previous['public_key'] ?? null) || !is_string($previous['secret_key'] ?? null)) {
            return null;
        }

        if ((int)($previous['retired_at'] ?? 0) + Config::KEY_ROTATION_GRACE < time()) {
            return null;
        }

        $publicKey = (string)base64_decode($previous['public_key'], true);

        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }

        return ['public_key' => $publicKey, 'secret_key' => $previous['secret_key'], 'retired_at' => (int)$previous['retired_at']];
    }

    /** Decrypted previous secret key, "" if there is none or it is unusable. */
    private function readPreviousSecretKey(): string {
        $previous = $this->readPrevious();

        return $previous === null ? '' : $this->openSecretKey($previous['public_key'], $previous['secret_key']);
    }

    /**
     * Decrypted secret key or "" if it cannot be read: other AUTH_KEY (salts
     * changed), damaged value, or a secret key that does not belong to the
     * stored public key. Sets $publicKey on success.
     */
    private function decryptSecretKey(): string {
        $stored = get_site_option(self::OPTION_NAME, null);
        $publicKey = '';
        $secretKey = '';

        if (!is_array($stored) || !is_string($stored['public_key'] ?? null) || !is_string($stored['secret_key'] ?? null)) {
            return '';
        }

        $publicKey = (string)base64_decode($stored['public_key'], true);
        $secretKey = $this->openSecretKey($publicKey, $stored['secret_key']);

        if ($secretKey !== '') {
            $this->publicKey = $publicKey;
        }

        return $secretKey;
    }

    /**
     * Decrypts a stored secret key; "" if it cannot be read (other AUTH_KEY,
     * damaged) or does not belong to $publicKey.
     */
    private function openSecretKey(string $publicKey, string $stored): string {
        $encrypted = (string)base64_decode($stored, true);
        $secretKey = '';

        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($encrypted) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }

        $secretKey = sodium_crypto_secretbox_open(
            substr($encrypted, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($encrypted, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->deriveKey()
        );

        if (!is_string($secretKey) || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return '';
        }

        if (!hash_equals($publicKey, sodium_crypto_sign_publickey_from_secretkey($secretKey))) {
            sodium_memzero($secretKey);
            return '';
        }

        return $secretKey;
    }

    /** Key of the secretbox: AUTH_KEY is never used directly (workbook 1.3). */
    private function deriveKey(): string {
        $base = sodium_crypto_generichash($this->authKey, '', SODIUM_CRYPTO_GENERICHASH_BYTES);

        return sodium_crypto_generichash(Config::KEY_DERIVATION_CONTEXT, $base, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
