<?php

namespace RRZE\MsmNetwork\Network;

use RRZE\MsmNetwork\Settings;

defined('ABSPATH') || exit;

/**
 * Decides whether this multisite may exchange data with another one. Both
 * directions use the same rule: incoming connection requests are accepted
 * and outgoing connections are made only if
 *
 * 1. the network function is switched on, and
 * 2. the address of the other multisite lies in one of the allowed ranges.
 *
 * Without any allowed range nothing is possible. Endpoints and clients of
 * later stages ask this class; it is the single place of this rule.
 */
final class ConnectionPolicy {
    public const STATUS_DISABLED = 'disabled';
    public const STATUS_NO_RANGES = 'no_ranges';
    public const STATUS_READY = 'ready';

    private Settings $settings;
    /** @var list<AddressRange>|null */
    private ?array $ranges = null;

    public function __construct(Settings $settings) {
        $this->settings = $settings;
    }

    public function getStatus(): string {
        if (!$this->settings->isEnabled()) {
            return self::STATUS_DISABLED;
        }

        return $this->getRanges() === [] ? self::STATUS_NO_RANGES : self::STATUS_READY;
    }

    /** True if connections are possible at all (switched on, at least one range). */
    public function canConnect(): bool {
        return $this->getStatus() === self::STATUS_READY;
    }

    /** True if a connection with the given IP address is allowed. */
    public function isAddressAllowed(string $address): bool {
        $range = null;

        if (!$this->canConnect()) {
            return false;
        }

        foreach ($this->getRanges() as $range) {
            if ($range->contains($address)) {
                return true;
            }
        }

        return false;
    }

    public function getRangeCount(): int {
        return count($this->getRanges());
    }

    /** @return list<AddressRange> */
    private function getRanges(): array {
        if ($this->ranges === null) {
            $this->ranges = AddressRangeList::toRanges($this->settings->getAllowedRanges());
        }

        return $this->ranges;
    }
}
