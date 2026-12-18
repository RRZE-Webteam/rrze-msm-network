<?php

namespace RRZE\MsmNetwork\Network;

defined('ABSPATH') || exit;

/** An entry of the allowed address ranges could not be read; the reason is a constant of this class. */
final class InvalidAddressRange extends \InvalidArgumentException {
    public const INVALID_ADDRESS = 'invalid_address';
    public const INVALID_PREFIX = 'invalid_prefix';
    public const MIXED_FAMILIES = 'mixed_families';
    public const REVERSED_RANGE = 'reversed_range';
    public const WHOLE_ADDRESS_SPACE = 'whole_address_space';
    public const IPV4_MAPPED = 'ipv4_mapped';
    public const ENTRY_TOO_LONG = 'entry_too_long';
    public const TOO_MANY_ENTRIES = 'too_many_entries';
    public const INPUT_TOO_LONG = 'input_too_long';

    private string $reason;

    public function __construct(string $reason) {
        parent::__construct($reason);
        $this->reason = $reason;
    }

    public function getReason(): string {
        return $this->reason;
    }
}
