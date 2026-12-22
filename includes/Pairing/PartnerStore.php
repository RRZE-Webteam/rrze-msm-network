<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Support\NetworkLock;
use RRZE\MsmNetwork\Support\NetworkOption;

defined('ABSPATH') || exit;

/**
 * Partner multisites and the state of the pairing in both directions, in a
 * network option. "inbound": may the partner call this multisite (decided
 * here), with the scopes it asked for and the scopes granted here.
 * "outbound": may this multisite call the partner (decided there), with the
 * scopes asked for and the scopes the partner reported as granted.
 * "blocked": blocked here; states and scopes are kept but have no effect
 * until it is unblocked. "key_pending": this multisite changed its key and
 * the partner has not confirmed the new one yet (requests to it are signed
 * with the previous key). "address": IP address of the partner from the
 * last exchange (its knock here, or this side reaching it), for display.
 * "previous_public_key": the partner's key before
 * its last key change, accepted until "previous_key_until" only to repeat
 * that change (KeyEndpoint).
 *
 * Changes run between begin() and commit() under a network-wide lock and
 * on a freshly read value; reading without begin() uses the cached value.
 */
final class PartnerStore {
    public const OPTION_NAME = 'rrze_msm_network_partners';

    public const INBOUND_NONE = 'none';
    public const INBOUND_PENDING = 'pending';
    public const INBOUND_ACCEPTED = 'accepted';
    public const INBOUND_REJECTED = 'rejected';

    public const OUTBOUND_NONE = 'none';
    public const OUTBOUND_REQUESTED = 'requested';
    public const OUTBOUND_ACCEPTED = 'accepted';
    public const OUTBOUND_REJECTED = 'rejected';
    public const OUTBOUND_FAILED = 'failed';
    public const OUTBOUND_BLOCKED = 'blocked';

    // 2: scopes (0.1.0-6); older records get empty scope lists.
    // 3: blocking and key change (0.1.0-9); older records are not blocked.
    // 4: last known IP address (0.1.0-10); older records: none.
    // 5: who sent the own request and when the partner decided (0.1.6-1);
    //    older records: 0 (shown without admin and decision time).
    private const FORMAT_VERSION = 5;
    private const LOCK_KEY = 'msm_network_partners';

    private const DEFAULTS = [
        'id' => '',
        'url' => '',
        'name' => '',
        'public_key' => '',
        'address' => '',
        'address_at' => 0,
        'inbound' => self::INBOUND_NONE,
        'inbound_request' => '',
        'inbound_requested_at' => 0,
        'inbound_address' => '',
        'inbound_decided_at' => 0,
        'inbound_decided_by' => 0,
        'inbound_scopes_requested' => [],
        'inbound_scopes' => [],
        'outbound' => self::OUTBOUND_NONE,
        'outbound_request' => '',
        'outbound_requested_at' => 0,
        'outbound_requested_by' => 0,
        'outbound_decided_at' => 0,
        'outbound_error' => '',
        'outbound_checked_at' => 0,
        'outbound_scopes_requested' => [],
        'outbound_scopes' => [],
        'reply_to' => '',
        'blocked' => false,
        'blocked_at' => 0,
        'blocked_by' => 0,
        'key_pending' => false,
        'previous_public_key' => '',
        'previous_key_until' => 0,
        'created_at' => 0,
        'updated_at' => 0,
    ];

    private NetworkLock $lock;
    private ?array $partners = null;
    private string $token = '';

    public function __construct(NetworkLock $lock) {
        $this->lock = $lock;
    }

    public static function idForUrl(string $url): string {
        return substr(hash('sha256', $url), 0, 16);
    }

    /** New record with defaults for a partner URL. */
    public static function newRecord(string $url, int $now): array {
        $record = self::DEFAULTS;
        $record['id'] = self::idForUrl($url);
        $record['url'] = $url;
        $record['created_at'] = $now;

        return $record;
    }

    /** Context of an audit entry about a partner. */
    public static function auditContext(array $record, int $userId): array {
        return [
            'user_id' => $userId,
            'partner' => $record['url'],
            'inbound' => $record['inbound'],
            'inbound_scopes' => $record['inbound_scopes'],
            'outbound' => $record['outbound'],
            'outbound_scopes' => $record['outbound_scopes'],
            'blocked' => $record['blocked'],
        ];
    }

    /** @return array<string, array> Partners by id. */
    public function all(): array {
        return $this->getPartners();
    }

    public function get(string $id): ?array {
        return $this->getPartners()[$id] ?? null;
    }

    public function findByUrl(string $url): ?array {
        return $this->get(self::idForUrl($url));
    }

    public function countPendingInbound(): int {
        $count = 0;
        $partner = [];

        foreach ($this->getPartners() as $partner) {
            $count += $partner['inbound'] === self::INBOUND_PENDING ? 1 : 0;
        }

        return $count;
    }

    /** Takes the lock and reads the stored value afresh. */
    public function begin(): bool {
        if ($this->token !== '') {
            return true;
        }

        $this->token = $this->lock->acquire(self::LOCK_KEY);

        if ($this->token === '') {
            return false;
        }

        $this->partners = $this->normalize(NetworkOption::readFresh(self::OPTION_NAME, []));

        return true;
    }

    /** Only between begin() and commit(). */
    public function put(array $record): void {
        $record = self::withScopes(array_intersect_key(array_replace(self::DEFAULTS, $record), self::DEFAULTS));
        $record['id'] = self::idForUrl((string)$record['url']);
        $record['updated_at'] = time();
        $this->partners = $this->getPartners();
        $this->partners[$record['id']] = $record;
    }

    /** Only between begin() and commit(). */
    public function remove(string $id): void {
        $this->partners = $this->getPartners();
        unset($this->partners[$id]);
    }

    /** Writes the changes and releases the lock. */
    public function commit(): bool {
        $value = ['version' => self::FORMAT_VERSION, 'partners' => $this->getPartners()];
        $saved = false;

        if ($this->token === '') {
            return false;
        }

        update_site_option(self::OPTION_NAME, $value);
        $saved = NetworkOption::readFresh(self::OPTION_NAME, null) === $value;
        $this->release();

        return $saved;
    }

    /** Discards the changes and releases the lock. */
    public function rollback(): void {
        $this->partners = null;
        $this->release();
    }

    private function release(): void {
        $this->lock->release(self::LOCK_KEY, $this->token);
        $this->token = '';
    }

    private function getPartners(): array {
        if ($this->partners === null) {
            $this->partners = $this->normalize(get_site_option(self::OPTION_NAME, []));
        }

        return $this->partners;
    }

    /**
     * Reads the stored value defensively (workbook rule 10) and drops
     * expired incoming requests; a record without any state left (and not
     * blocked) is dropped.
     */
    private function normalize(mixed $stored): array {
        $partners = [];
        $record = [];
        $now = time();

        if (!is_array($stored) || !is_array($stored['partners'] ?? null)) {
            return [];
        }

        foreach ($stored['partners'] as $record) {
            if (!is_array($record) || !is_string($record['url'] ?? null) || $record['url'] === '') {
                continue;
            }

            $record = self::withScopes(array_intersect_key(array_replace(self::DEFAULTS, $record), self::DEFAULTS));
            $record['id'] = self::idForUrl($record['url']);

            if ($record['inbound'] === self::INBOUND_PENDING && (int)$record['inbound_requested_at'] < $now - Config::PAIRING_REQUEST_TTL) {
                $record['inbound'] = self::INBOUND_NONE;
                $record['inbound_request'] = '';
            }

            // A block is kept even without any other state.
            if ($record['inbound'] === self::INBOUND_NONE && $record['outbound'] === self::OUTBOUND_NONE && !$record['blocked']) {
                continue;
            }

            $partners[$record['id']] = $record;
        }

        return $partners;
    }

    /** Scope lists with known scopes only; granted scopes only while accepted. */
    private static function withScopes(array $record): array {
        $record['inbound_scopes_requested'] = Scopes::filter($record['inbound_scopes_requested']);
        $record['inbound_scopes'] = $record['inbound'] === self::INBOUND_ACCEPTED ? Scopes::filter($record['inbound_scopes']) : [];
        $record['outbound_scopes_requested'] = Scopes::filter($record['outbound_scopes_requested']);
        $record['outbound_scopes'] = $record['outbound'] === self::OUTBOUND_ACCEPTED ? Scopes::filter($record['outbound_scopes']) : [];
        $record['blocked'] = $record['blocked'] === true;
        $record['key_pending'] = $record['key_pending'] === true;

        return $record;
    }
}
