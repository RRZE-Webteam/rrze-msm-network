<?php
/**
 * Regression for the allowed address ranges:
 * - AddressRange reads single addresses, CIDR networks and "start - end"
 *   ranges for IPv4 and IPv6, stores networks with their network address
 *   and rejects invalid entries with the right reason;
 * - contains() matches only addresses of the same family inside the range,
 *   IPv4-mapped IPv6 addresses as IPv4;
 * - AddressRangeList parses the settings field (comments as notes, "," and
 *   ";" as separators, duplicates, line numbers, limits) and saves nothing
 *   if one entry is invalid;
 * - ConnectionPolicy: off, on without ranges and on with ranges; nothing is
 *   allowed unless switched on and inside a range.
 * Run: php tests/Standalone/address-ranges.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/Support/bootstrap.php';

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\AddressRange;
use RRZE\MsmNetwork\Network\AddressRangeList;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Network\InvalidAddressRange;
use RRZE\MsmNetwork\Settings;

function reasonOf(string $entry): string {
    try {
        AddressRange::fromString($entry);
    } catch (InvalidAddressRange $error) {
        return $error->getReason();
    }

    return '';
}

// Canonical forms.
check(AddressRange::fromString('192.0.2.10')->toString() === '192.0.2.10', 'single IPv4');
check(AddressRange::fromString(' 2001:DB8:0:0::10 ')->toString() === '2001:db8::10', 'single IPv6, compressed and lower case');
check(AddressRange::fromString('192.0.2.77/24')->toString() === '192.0.2.0/24', 'CIDR normalised to network address');
check(AddressRange::fromString('192.0.2.7/32')->toString() === '192.0.2.7', '/32 is a single address');
check(AddressRange::fromString('2001:db8::1/48')->toString() === '2001:db8::/48', 'IPv6 CIDR');
check(AddressRange::fromString('192.0.2.10 - 192.0.2.20')->toString() === '192.0.2.10 - 192.0.2.20', 'IPv4 range');
check(AddressRange::fromString('192.0.2.10-192.0.2.10')->toString() === '192.0.2.10', 'range of one address');
check(AddressRange::fromString('10.0.0.0/8')->isIpv6() === false && AddressRange::fromString('::1')->isIpv6() === true, 'family');

// Rejected entries.
check(reasonOf('192.0.2.300') === InvalidAddressRange::INVALID_ADDRESS, 'invalid IPv4');
check(reasonOf('example.org') === InvalidAddressRange::INVALID_ADDRESS, 'host name');
check(reasonOf('') === InvalidAddressRange::INVALID_ADDRESS, 'empty');
check(reasonOf('192.0.2.0/33') === InvalidAddressRange::INVALID_PREFIX, 'IPv4 prefix too large');
check(reasonOf('2001:db8::/129') === InvalidAddressRange::INVALID_PREFIX, 'IPv6 prefix too large');
check(reasonOf('192.0.2.0/') === InvalidAddressRange::INVALID_PREFIX, 'missing prefix');
check(reasonOf('192.0.2.0/2a') === InvalidAddressRange::INVALID_PREFIX, 'non-numeric prefix');
check(reasonOf('192.0.2.0/-1') === InvalidAddressRange::INVALID_PREFIX, 'negative prefix');
check(reasonOf('192.0.2.0/24/8') === InvalidAddressRange::INVALID_PREFIX, 'two slashes');
check(reasonOf('0.0.0.0/0') === InvalidAddressRange::WHOLE_ADDRESS_SPACE, 'IPv4 /0');
check(reasonOf('::/0') === InvalidAddressRange::WHOLE_ADDRESS_SPACE, 'IPv6 /0');
check(reasonOf('0.0.0.0 - 255.255.255.255') === InvalidAddressRange::WHOLE_ADDRESS_SPACE, 'IPv4 whole range');
check(reasonOf('192.0.2.20 - 192.0.2.10') === InvalidAddressRange::REVERSED_RANGE, 'reversed range');
check(reasonOf('192.0.2.1 - 2001:db8::1') === InvalidAddressRange::MIXED_FAMILIES, 'mixed families');
check(reasonOf('::ffff:192.0.2.1') === InvalidAddressRange::IPV4_MAPPED, 'IPv4-mapped entry');
check(reasonOf('192.0.2.1 - 192.0.2.5 - 192.0.2.9') === InvalidAddressRange::INVALID_ADDRESS, 'three range parts');
check(reasonOf('fe80::1%eth0') === InvalidAddressRange::INVALID_ADDRESS, 'zone ID');

// Matching.
$network = AddressRange::fromString('192.0.2.0/24');
check($network->contains('192.0.2.0') && $network->contains('192.0.2.255'), 'CIDR bounds included');
check(!$network->contains('192.0.3.0') && !$network->contains('192.0.1.255'), 'outside CIDR');
check($network->contains('::ffff:192.0.2.9'), 'IPv4-mapped address matches IPv4 network');
check(!$network->contains('2001:db8::1'), 'IPv6 never matches IPv4 network');
check(!$network->contains('not an address') && !$network->contains(''), 'invalid address never matches');
$range = AddressRange::fromString('192.0.2.10 - 192.0.2.20');
check($range->contains('192.0.2.10') && $range->contains('192.0.2.15') && $range->contains('192.0.2.20'), 'range bounds included');
check(!$range->contains('192.0.2.9') && !$range->contains('192.0.2.21'), 'outside range');
$v6 = AddressRange::fromString('2001:db8:10::/48');
check($v6->contains('2001:db8:10:ffff::1') && !$v6->contains('2001:db8:11::1'), 'IPv6 network');
check(AddressRange::fromString('192.0.2.7/31')->contains('192.0.2.6'), 'odd prefix in the middle of a byte');
check(!AddressRange::fromString('10.0.0.0/9')->contains('10.128.0.1') && AddressRange::fromString('10.0.0.0/9')->contains('10.127.255.255'), 'prefix /9');

// List parsing.
$parsed = AddressRangeList::parse("192.0.2.0/24 # Rechenzentrum\n\n2001:db8::/48\n192.0.2.5, 198.51.100.7; 203.0.113.0/25 # Außenstelle\n192.0.2.77/24\n");
check($parsed['errors'] === [], 'valid list without errors');
check(count($parsed['entries']) === 5, 'duplicate after normalisation skipped');
check($parsed['entries'][0] === ['range' => '192.0.2.0/24', 'note' => 'Rechenzentrum'], 'note kept');
check($parsed['entries'][4] === ['range' => '203.0.113.0/25', 'note' => 'Außenstelle'], 'separators, note for the whole line');
check(AddressRangeList::format($parsed['entries']) === "192.0.2.0/24 # Rechenzentrum\n2001:db8::/48\n192.0.2.5 # Außenstelle\n198.51.100.7 # Außenstelle\n203.0.113.0/25 # Außenstelle", 'format round trip');
check(AddressRangeList::parse(AddressRangeList::format($parsed['entries']))['entries'] === $parsed['entries'], 'formatted text parses to the same entries');

$parsed = AddressRangeList::parse("192.0.2.0/24\r\nfoo\r\n192.0.2.0/40\n# only a comment");
check($parsed['entries'] === [], 'nothing saved if one entry is invalid');
check(count($parsed['errors']) === 2, 'two errors');
check($parsed['errors'][0] === ['line' => 2, 'entry' => 'foo', 'reason' => InvalidAddressRange::INVALID_ADDRESS], 'line number with CRLF');
check($parsed['errors'][1]['line'] === 3 && $parsed['errors'][1]['reason'] === InvalidAddressRange::INVALID_PREFIX, 'second error');
check(AddressRangeList::parse('')['entries'] === [] && AddressRangeList::parse('')['errors'] === [], 'empty input is valid');
check(AddressRangeList::parse("# nur Kommentar\n   \n")['entries'] === [], 'comment-only input');

$many = '';
for ($i = 0; $i <= Config::MAX_ALLOWED_RANGES; $i++) {
    $many .= '10.0.' . intdiv($i, 250) . '.' . ($i % 250) . "\n";
}
check(AddressRangeList::parse($many)['errors'][0]['reason'] === InvalidAddressRange::TOO_MANY_ENTRIES, 'too many entries');
check(AddressRangeList::parse(str_repeat('a', Config::MAX_RANGE_INPUT_LENGTH + 1))['errors'][0]['reason'] === InvalidAddressRange::INPUT_TOO_LONG, 'input too long');
check(AddressRangeList::parse(str_repeat('1', Config::MAX_RANGE_ENTRY_LENGTH + 1))['errors'][0]['reason'] === InvalidAddressRange::ENTRY_TOO_LONG, 'entry too long');
check(mb_strlen(AddressRangeList::parse('10.0.0.1 # ' . str_repeat('ä', 300))['entries'][0]['note']) === Config::MAX_RANGE_NOTE_LENGTH, 'note shortened by characters');
check(AddressRangeList::parse("10.0.0.1 # a\x07b")['entries'][0]['note'] === 'ab', 'control characters removed from note');
check(count(AddressRangeList::toRanges([['range' => '10.0.0.0/8', 'note' => ''], ['range' => 'broken', 'note' => ''], ['range' => '0.0.0.0/0', 'note' => '']])) === 1, 'unreadable stored entries are skipped');

// Connection policy.
$settings = new Settings();
$policy = new ConnectionPolicy($settings);
check($policy->getStatus() === ConnectionPolicy::STATUS_DISABLED && !$policy->canConnect(), 'default: off');
check(!$policy->isAddressAllowed('192.0.2.1'), 'default: nothing allowed');
check($settings->getAllowedRanges() === [], 'default: no ranges');

$settings->update(false, [['range' => '192.0.2.0/24', 'note' => '']]);
$policy = new ConnectionPolicy(new Settings());
check($policy->getStatus() === ConnectionPolicy::STATUS_DISABLED && !$policy->isAddressAllowed('192.0.2.1'), 'off with ranges: nothing allowed');

$settings = new Settings();
$settings->update(true, []);
$policy = new ConnectionPolicy(new Settings());
check($policy->getStatus() === ConnectionPolicy::STATUS_NO_RANGES && !$policy->canConnect() && !$policy->isAddressAllowed('192.0.2.1'), 'on without ranges: nothing allowed');

$settings = new Settings();
$settings->update(true, AddressRangeList::parse("192.0.2.0/24\n2001:db8::/48")['entries']);
$policy = new ConnectionPolicy(new Settings());
check($policy->getStatus() === ConnectionPolicy::STATUS_READY && $policy->canConnect() && $policy->getRangeCount() === 2, 'on with ranges: ready');
check($policy->isAddressAllowed('192.0.2.200') && $policy->isAddressAllowed('2001:db8::5'), 'addresses inside allowed');
check(!$policy->isAddressAllowed('198.51.100.1') && !$policy->isAddressAllowed('2001:db9::1'), 'addresses outside rejected');

// Stored values are read defensively.
$GLOBALS['site_options'][Settings::OPTION_NAME] = 'garbage';
check((new Settings())->isEnabled() === false && (new Settings())->getAllowedRanges() === [], 'non-array option');
$GLOBALS['site_options'][Settings::OPTION_NAME] = ['enabled' => 1, 'allowed_ranges' => [['range' => '10.0.0.0/8'], 'x', ['note' => 'n']]];
check((new Settings())->isEnabled() === true && (new Settings())->getAllowedRanges() === [['range' => '10.0.0.0/8', 'note' => '']], 'missing keys and broken entries');
check((new Settings())->update(true, [['range' => '10.0.0.0/8', 'note' => '']]) === true, 'update returns true');
check($GLOBALS['site_options'][Settings::OPTION_NAME]['version'] === Config::SETTINGS_FORMAT_VERSION, 'format version stored');

finish('address-ranges');
