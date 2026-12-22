<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Config;

defined('ABSPATH') || exit;

/**
 * Incoming pairing requests that arrived with a valid signature but were
 * refused here (back-check failed, too many requests, other key, no key),
 * so a super admin sees them with the reason (wish of the user,
 * 21.12.2026). The URL is claimed by the sender and not confirmed. Kept in
 * a network option, one entry per URL, at most Config::MAX_FAILED_KNOCKS for
 * Config::FAILED_KNOCK_TTL seconds; a later accepted request of the URL
 * removes its entry. Not locked: two refusals at the same moment may keep
 * only one of them.
 */
final class FailedKnockStore {
    public const OPTION_NAME = 'rrze_msm_network_failed_knocks';
    private const FORMAT_VERSION = 1;

    /**
     * Valid entries, newest first, per ID (PartnerStore::idForUrl()).
     *
     * @return array<string, array{url: string, name: string, address: string, at: int, reason: string, detail: string}>
     */
    public function all(): array {
        return self::normalize(get_site_option(self::OPTION_NAME, []), time());
    }

    /** Stores a refused request; $detail: reason of a failed back-check. */
    public function add(string $url, string $name, string $address, string $reason, string $detail): void {
        $entries = $this->all();
        $id = PartnerStore::idForUrl($url);

        unset($entries[$id]);
        $entries = [$id => [
            'url' => $url,
            'name' => $name,
            'address' => $address,
            'at' => time(),
            'reason' => $reason,
            'detail' => $detail,
        ]] + $entries;

        $this->save(array_slice($entries, 0, Config::MAX_FAILED_KNOCKS, true));
    }

    /** Removes the entry of an ID; false if there was none. */
    public function remove(string $id): bool {
        $entries = $this->all();

        if (!isset($entries[$id])) {
            return false;
        }

        unset($entries[$id]);
        $this->save($entries);

        return true;
    }

    public function removeUrl(string $url): void {
        if (isset($this->all()[PartnerStore::idForUrl($url)])) {
            $this->remove(PartnerStore::idForUrl($url));
        }
    }

    private function save(array $entries): void {
        if ($entries === []) {
            delete_site_option(self::OPTION_NAME);
            return;
        }

        update_site_option(self::OPTION_NAME, ['version' => self::FORMAT_VERSION, 'entries' => $entries]);
    }

    private static function normalize(mixed $stored, int $now): array {
        $entries = [];
        $id = '';
        $entry = null;

        if (!is_array($stored) || !is_array($stored['entries'] ?? null)) {
            return [];
        }

        foreach ($stored['entries'] as $id => $entry) {
            if (!is_string($id) || preg_match('/^[0-9a-f]{16}$/', $id) !== 1 || !is_array($entry)
                || !is_string($entry['url'] ?? null) || PartnerStore::idForUrl($entry['url']) !== $id
                || (int)($entry['at'] ?? 0) < $now - Config::FAILED_KNOCK_TTL) {
                continue;
            }

            $entries[$id] = [
                'url' => $entry['url'],
                'name' => (string)($entry['name'] ?? ''),
                'address' => (string)($entry['address'] ?? ''),
                'at' => (int)$entry['at'],
                'reason' => Protocol::cleanCode($entry['reason'] ?? null),
                'detail' => is_string($entry['detail'] ?? null) ? $entry['detail'] : '',
            ];
        }

        return array_slice($entries, 0, Config::MAX_FAILED_KNOCKS, true);
    }
}
