<?php

namespace RRZE\MsmNetwork\Pairing;

defined('ABSPATH') || exit;

/**
 * Outcome of an action of a super admin (PairingActions), shown once after
 * the redirect (Admin\PartnerMessages turns the code into a text).
 */
final class ActionResult {
    // Success.
    public const KEY_GENERATED = 'key_generated';
    public const REQUEST_SENT = 'request_sent';
    public const PAIRED = 'paired';
    public const CONFIRMED = 'confirmed';
    public const REJECTED = 'rejected';
    public const REMOVED = 'removed';
    public const PING_OK = 'ping_ok';
    public const SCOPES_CHANGED = 'scopes_changed';
    public const PARTNER_BLOCKED_HERE = 'partner_blocked_here';
    public const UNBLOCKED = 'unblocked';
    public const KEY_ROTATED = 'key_rotated';
    public const KEY_SENT = 'key_sent';
    public const INVENTORY_RECEIVED = 'inventory_received';
    public const VIEWS_TAKEN_OVER = 'views_taken_over';
    public const VIEWS_RESTORED = 'views_restored';
    public const KNOCK_DISMISSED = 'knock_dismissed';
    public const ADDRESSES_ALLOWED = 'addresses_allowed';

    // Failure.
    public const DISABLED = 'disabled';
    public const OWN_URL_INVALID = 'own_url_invalid';
    public const NO_KEY = 'no_key';
    public const KEY_EXISTS = 'key_exists';
    public const INVALID_URL = 'invalid_url';
    public const OWN_URL = 'own_url';
    public const BUSY = 'busy';
    public const TOO_MANY_PARTNERS = 'too_many_partners';
    public const ALREADY_PAIRED = 'already_paired';
    public const NOT_FOUND = 'not_found';
    public const NOT_PENDING = 'not_pending';
    public const NOT_ACCEPTED = 'not_accepted';
    public const BLOCKED = 'blocked';
    public const NOT_BLOCKED = 'not_blocked';
    public const ROTATION_PENDING = 'rotation_pending';
    public const KEY_UPDATE_PENDING = 'key_update_pending';
    public const NO_KEY_UPDATE = 'no_key_update';
    public const PARTIAL = 'partial';
    public const UNREACHABLE = 'unreachable';
    public const REFUSED = 'refused';
    public const INVALID_ANSWER = 'invalid_answer';
    public const KEY_MISMATCH = 'key_mismatch';
    public const REPLY_FAILED = 'reply_failed';
    public const PING_NOT_ACCEPTED = 'ping_not_accepted';
    public const NO_INVENTORY_ACCESS = 'no_inventory_access';
    public const NO_VIEWS_ACCESS = 'no_views_access';
    public const NO_VIEWS_BACKUP = 'no_views_backup';
    public const VIEWS_NOT_SAVED = 'views_not_saved';
    public const ADDRESSES_NOT_ADDED = 'addresses_not_added';

    private string $code;
    private bool $ok;
    // Code of the transport or of the partner answer, for the message.
    private string $detail;
    // URL of the partner the action concerned, "" if none or unknown: names
    // both sides in the message (Admin\Parties).
    private string $partnerUrl = '';

    public function __construct(string $code, bool $ok, string $detail = '') {
        $this->code = $code;
        $this->ok = $ok;
        $this->detail = $detail;
    }

    public static function success(string $code): self {
        return new self($code, true);
    }

    public static function failure(string $code, string $detail = ''): self {
        return new self($code, false, $detail);
    }

    public function getCode(): string {
        return $this->code;
    }

    public function isOk(): bool {
        return $this->ok;
    }

    public function getDetail(): string {
        return $this->detail;
    }

    public function withPartnerUrl(string $url): self {
        $copy = clone $this;
        $copy->partnerUrl = $url;

        return $copy;
    }

    public function getPartnerUrl(): string {
        return $this->partnerUrl;
    }
}
