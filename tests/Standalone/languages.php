<?php
/**
 * Regression for the choice of the bundled translation catalog
 * (Languages::findMofile()):
 * - the catalog of the locale itself wins;
 * - German variants without a catalog (de_DE_formal, de_AT, de_CH) fall back
 *   to de_DE; other languages get no catalog (English source texts);
 * - the shipped catalogs de_DE (du) and de_DE_formal (Sie) exist, the
 *   formal one without du forms; de_AT falls back to de_DE.
 * Run: php tests/Standalone/languages.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/Support/bootstrap.php';

use RRZE\MsmNetwork\Languages;

/** Translated strings of a compiled catalog (little-endian .mo, as written by msgfmt). */
function readMoTranslations(string $file): array {
    $data = (string)file_get_contents($file);
    $header = unpack('V7', substr($data, 0, 28)) ?: [];
    $count = (int)($header[3] ?? 0);
    $table = (int)($header[5] ?? 0);
    $strings = [];
    $i = 0;
    $entry = [];

    for ($i = 0; $i < $count; $i++) {
        $entry = unpack('Vlength/Voffset', substr($data, $table + $i * 8, 8)) ?: ['length' => 0, 'offset' => 0];
        $strings[] = substr($data, (int)$entry['offset'], (int)$entry['length']);
    }

    return $strings;
}

$directory = sys_get_temp_dir() . '/rrze-msm-network-languages-' . getmypid();
$domain = 'rrze-msm-network';

if (!is_dir($directory)) {
    mkdir($directory, 0700, true);
}

file_put_contents($directory . '/' . $domain . '-de_DE.mo', 'x');

check(Languages::findMofile($directory, $domain, 'de_DE') === $directory . '/' . $domain . '-de_DE.mo', 'de_DE uses its catalog');
check(Languages::findMofile($directory, $domain, 'de_DE_formal') === $directory . '/' . $domain . '-de_DE.mo', 'de_DE_formal falls back to de_DE');
check(Languages::findMofile($directory, $domain, 'de_AT') === $directory . '/' . $domain . '-de_DE.mo', 'de_AT falls back to de_DE');
check(Languages::findMofile($directory, $domain, 'de_CH_informal') === $directory . '/' . $domain . '-de_DE.mo', 'de_CH_informal falls back to de_DE');
check(Languages::findMofile($directory, $domain, 'en_US') === '', 'English: no catalog');
check(Languages::findMofile($directory, $domain, 'fr_FR') === '', 'other language: no catalog');
check(Languages::findMofile($directory, $domain, '../de_DE') === '', 'invalid locale rejected');

file_put_contents($directory . '/' . $domain . '-de_DE_formal.mo', 'x');
check(Languages::findMofile($directory, $domain, 'de_DE_formal') === $directory . '/' . $domain . '-de_DE_formal.mo', 'own catalog of the variant wins over the fallback');

unlink($directory . '/' . $domain . '-de_DE.mo');
unlink($directory . '/' . $domain . '-de_DE_formal.mo');
rmdir($directory);
check(Languages::findMofile($directory, $domain, 'de_DE') === '', 'missing directory: no catalog');

// The shipped catalogs: de_DE (du) and de_DE_formal (Sie).
$languages = dirname(__DIR__, 2) . '/languages';
$shipped = Languages::findMofile($languages, $domain, 'de_DE');
check($shipped !== '' && str_ends_with($shipped, '-de_DE.mo'), 'shipped catalog for de_DE');
check($shipped !== '' && str_contains((string)file_get_contents($shipped), 'Bitte korrigiere diese'), 'de_DE uses du');
$shipped = Languages::findMofile($languages, $domain, 'de_DE_formal');
check($shipped !== '' && str_ends_with($shipped, '-de_DE_formal.mo'), 'shipped catalog for de_DE_formal');
check($shipped !== '' && str_contains((string)file_get_contents($shipped), 'Bitte korrigieren Sie diese'), 'de_DE_formal uses Sie');
$duForms = '/\b(korrigiere|Trage|Schreibe|Fasse|deiner|deine|dein|du)\b/u';
check(preg_match($duForms, implode("\n", readMoTranslations($languages . '/' . $domain . '-de_DE.mo'))) === 1, 'du check finds du forms in de_DE');
check(preg_match($duForms, implode("\n", readMoTranslations($languages . '/' . $domain . '-de_DE_formal.mo'))) === 0, 'no du form left in de_DE_formal');
check(count(readMoTranslations($languages . '/' . $domain . '-de_DE_formal.mo')) === count(readMoTranslations($languages . '/' . $domain . '-de_DE.mo')), 'both catalogs have the same number of entries');
$shipped = Languages::findMofile($languages, $domain, 'de_AT');
check($shipped !== '' && str_ends_with($shipped, '-de_DE.mo'), 'de_AT falls back to the shipped de_DE');

finish('languages');
