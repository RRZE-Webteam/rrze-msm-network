<?php

namespace RRZE\MsmNetwork\Network;

use RRZE\MsmNetwork\Config;

defined('ABSPATH') || exit;

/**
 * Reads and writes the text form of the allowed address ranges: one entry
 * per line (or separated by "," or ";"), text after "#" is a note that is
 * kept with the entry. Independent of WordPress.
 */
final class AddressRangeList {
    /**
     * Parses the input of the settings field.
     *
     * @return array{entries: list<array{range: string, note: string}>, errors: list<array{line: int, entry: string, reason: string}>}
     */
    public static function parse(string $input): array {
        $entries = [];
        $errors = [];
        $seen = [];
        $lines = [];
        $lineNumber = 0;
        $line = '';
        $note = '';
        $item = '';
        $range = null;

        if (strlen($input) > Config::MAX_RANGE_INPUT_LENGTH) {
            return ['entries' => [], 'errors' => [['line' => 0, 'entry' => '', 'reason' => InvalidAddressRange::INPUT_TOO_LONG]]];
        }

        $lines = preg_split('/\r\n|\r|\n/', $input) ?: [];

        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;
            $note = '';

            if (str_contains($line, '#')) {
                $note = trim(substr($line, strpos($line, '#') + 1));
                $line = substr($line, 0, (int)strpos($line, '#'));
            }

            foreach (preg_split('/[,;]/', $line) ?: [] as $item) {
                $item = trim($item);

                if ($item === '') {
                    continue;
                }

                if (strlen($item) > Config::MAX_RANGE_ENTRY_LENGTH) {
                    $errors[] = ['line' => $lineNumber, 'entry' => substr($item, 0, Config::MAX_RANGE_ENTRY_LENGTH) . '…', 'reason' => InvalidAddressRange::ENTRY_TOO_LONG];
                    continue;
                }

                try {
                    $range = AddressRange::fromString($item);
                } catch (InvalidAddressRange $error) {
                    $errors[] = ['line' => $lineNumber, 'entry' => $item, 'reason' => $error->getReason()];
                    continue;
                }

                if (isset($seen[$range->toString()])) {
                    continue;
                }

                $seen[$range->toString()] = true;
                $entries[] = ['range' => $range->toString(), 'note' => self::cleanNote($note)];
            }
        }

        if (count($entries) > Config::MAX_ALLOWED_RANGES) {
            $errors[] = ['line' => 0, 'entry' => '', 'reason' => InvalidAddressRange::TOO_MANY_ENTRIES];
        }

        return ['entries' => $errors === [] ? $entries : [], 'errors' => $errors];
    }

    /**
     * Text form of stored entries for the settings field.
     *
     * @param list<array{range: string, note: string}> $entries
     */
    public static function format(array $entries): string {
        $lines = [];
        $entry = [];

        foreach ($entries as $entry) {
            $lines[] = $entry['note'] !== '' ? $entry['range'] . ' # ' . $entry['note'] : $entry['range'];
        }

        return implode("\n", $lines);
    }

    /**
     * Ranges of stored entries; entries that cannot be read (changed by hand
     * in the database) are skipped, so they never allow anything.
     *
     * @param list<array{range: string, note: string}> $entries
     * @return list<AddressRange>
     */
    public static function toRanges(array $entries): array {
        $ranges = [];
        $entry = [];

        foreach ($entries as $entry) {
            try {
                $ranges[] = AddressRange::fromString((string)($entry['range'] ?? ''));
            } catch (InvalidAddressRange $error) {
                continue;
            }
        }

        return $ranges;
    }

    private static function cleanNote(string $note): string {
        // Control characters out; the note is escaped on output.
        $note = (string)preg_replace('/[\x00-\x1F\x7F]/u', '', $note);

        return mb_substr(trim($note), 0, Config::MAX_RANGE_NOTE_LENGTH);
    }
}
