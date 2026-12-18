<?php
/**
 * Syntax check (php -l) of all plugin PHP files and the tests.
 * Run: composer lint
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
$paths = [$root . '/rrze-msm-network.php', $root . '/uninstall.php'];
$directory = '';
$iterator = null;
$item = null;
$path = '';
$output = [];
$code = 0;
$failed = 0;

foreach (['includes', 'tests', 'scripts'] as $directory) {
    if (!is_dir($root . '/' . $directory)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $item) {
        if ($item->isFile() && $item->getExtension() === 'php') {
            $paths[] = $item->getPathname();
        }
    }
}

foreach ($paths as $path) {
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $output, $code);

    if ($code !== 0) {
        $failed++;
        fwrite(STDERR, implode("\n", $output) . "\n");
    }
}

echo count($paths) - $failed . ' of ' . count($paths) . " PHP files without syntax errors.\n";
exit($failed ? 1 : 0);
