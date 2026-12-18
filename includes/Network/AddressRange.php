<?php

namespace RRZE\MsmNetwork\Network;

defined('ABSPATH') || exit;

// The exceptions carry fixed reason codes (InvalidAddressRange constants) and
// are never printed; NetworkSettingsTab maps them to translated, escaped texts.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * One allowed IPv4 or IPv6 address range: a single address, a network in CIDR
 * notation (192.0.2.0/24) or a range "start - end". Independent of WordPress.
 *
 * Addresses are compared as packed binary strings (inet_pton) of equal
 * length; for those, byte-wise string comparison equals numeric order.
 */
final class AddressRange {
    private string $start;
    private string $end;
    private string $text;

    private function __construct(string $start, string $end, string $text) {
        $this->start = $start;
        $this->end = $end;
        $this->text = $text;
    }

    /**
     * Reads one entry. Networks are stored with their network address
     * (192.0.2.7/24 becomes 192.0.2.0/24), single-address networks and ranges
     * as the address alone.
     *
     * @throws InvalidAddressRange
     */
    public static function fromString(string $entry): self {
        $entry = trim($entry);

        if (str_contains($entry, '/')) {
            return self::fromCidr($entry);
        }

        if (str_contains($entry, '-')) {
            return self::fromStartEnd($entry);
        }

        $address = self::packEntryAddress($entry);

        return new self($address, $address, (string)inet_ntop($address));
    }

    /**
     * Packed form of an address to check against the ranges, IPv4-mapped IPv6
     * addresses (::ffff:192.0.2.1) as IPv4. "" if the address is invalid.
     */
    public static function packAddress(string $address): string {
        $address = trim($address);

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return '';
        }

        $packed = (string)inet_pton($address);

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return substr($packed, 12);
        }

        return $packed;
    }

    public function contains(string $address): bool {
        $packed = self::packAddress($address);

        return $packed !== ''
            && strlen($packed) === strlen($this->start)
            && strcmp($packed, $this->start) >= 0
            && strcmp($packed, $this->end) <= 0;
    }

    /** Canonical text of the range, as it is stored and shown. */
    public function toString(): string {
        return $this->text;
    }

    public function isIpv6(): bool {
        return strlen($this->start) === 16;
    }

    private static function fromCidr(string $entry): self {
        $parts = explode('/', $entry);

        if (count($parts) !== 2) {
            throw new InvalidAddressRange(InvalidAddressRange::INVALID_PREFIX);
        }

        $address = self::packEntryAddress(trim($parts[0]));
        $prefixText = trim($parts[1]);
        $bits = strlen($address) * 8;

        if ($prefixText === '' || !ctype_digit($prefixText) || (int)$prefixText > $bits || strlen($prefixText) > 3) {
            throw new InvalidAddressRange(InvalidAddressRange::INVALID_PREFIX);
        }

        $prefix = (int)$prefixText;

        if ($prefix === 0) {
            throw new InvalidAddressRange(InvalidAddressRange::WHOLE_ADDRESS_SPACE);
        }

        $mask = self::buildMask(strlen($address), $prefix);
        $start = $address & $mask;
        $end = $start | ~$mask;
        $text = (string)inet_ntop($start);

        return new self($start, $end, $prefix === $bits ? $text : $text . '/' . $prefix);
    }

    private static function fromStartEnd(string $entry): self {
        $parts = explode('-', $entry);

        if (count($parts) !== 2) {
            throw new InvalidAddressRange(InvalidAddressRange::INVALID_ADDRESS);
        }

        $start = self::packEntryAddress(trim($parts[0]));
        $end = self::packEntryAddress(trim($parts[1]));

        if (strlen($start) !== strlen($end)) {
            throw new InvalidAddressRange(InvalidAddressRange::MIXED_FAMILIES);
        }

        if (strcmp($start, $end) > 0) {
            throw new InvalidAddressRange(InvalidAddressRange::REVERSED_RANGE);
        }

        if ($start === str_repeat("\0", strlen($start)) && $end === str_repeat("\xff", strlen($end))) {
            throw new InvalidAddressRange(InvalidAddressRange::WHOLE_ADDRESS_SPACE);
        }

        if ($start === $end) {
            return new self($start, $end, (string)inet_ntop($start));
        }

        return new self($start, $end, inet_ntop($start) . ' - ' . inet_ntop($end));
    }

    /** Packed address of an entry; IPv4-mapped notation is rejected, IPv4 must be written as such. */
    private static function packEntryAddress(string $address): string {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            throw new InvalidAddressRange(InvalidAddressRange::INVALID_ADDRESS);
        }

        $packed = (string)inet_pton($address);

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            throw new InvalidAddressRange(InvalidAddressRange::IPV4_MAPPED);
        }

        return $packed;
    }

    private static function buildMask(int $bytes, int $prefix): string {
        $mask = '';
        $i = 0;
        $bitsInByte = 0;

        for ($i = 0; $i < $bytes; $i++) {
            $bitsInByte = max(0, min(8, $prefix - $i * 8));
            $mask .= chr((0xff << (8 - $bitsInByte)) & 0xff);
        }

        return $mask;
    }
}
