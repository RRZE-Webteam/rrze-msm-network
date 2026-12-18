<?php
/**
 * Runs every test in tests/Standalone in its own PHP process. A test fails
 * if it exits with a non-zero code or prints a PHP warning, notice or
 * deprecation. Run: composer test:standalone
 */
declare(strict_types=1);

// Standalone CLI code: no direct web access, never inside a WordPress request.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit(1);
    }
} else {
    exit(1);
}

$root = dirname(__DIR__);
$files = glob($root . '/tests/Standalone/*.php') ?: [];
$failed = [];
$file = '';
$output = [];
$code = 0;
$text = '';

foreach ($files as $file) {
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=-1 -d display_errors=stderr ' . escapeshellarg($file) . ' 2>&1', $output, $code);
    $text = implode("\n", $output);

    if ($code !== 0 || preg_match('/PHP (Warning|Notice|Deprecated)|^(Warning|Notice|Deprecated):/m', $text) === 1) {
        $failed[] = basename($file);
        fwrite(STDERR, 'FAIL ' . basename($file) . "\n" . $text . "\n\n");
        continue;
    }

    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output, not HTML.
    echo 'ok   ' . basename($file) . "\n";
}

echo "\n" . (count($files) - count($failed)) . ' of ' . count($files) . " standalone tests passed.\n";
exit($failed ? 1 : 0);
