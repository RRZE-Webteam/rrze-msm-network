/* eslint-disable no-console */
'use strict';

// Generates the POT catalog with WP-CLI and updates and compiles the catalogs
// of the languages listed in package.json ("languages"). Text domain and
// languages come from package.json, so this script needs no project-specific
// changes.

var childProcess = require('child_process');
var fs = require('fs');
var path = require('path');

var pluginRoot = process.cwd();
var pkg = JSON.parse(fs.readFileSync(path.join(pluginRoot, 'package.json'), 'utf8'));
var textdomain = typeof pkg.textdomain === 'string' && pkg.textdomain.trim() !== '' ? pkg.textdomain.trim() : String(pkg.name || '');
var locales = Array.isArray(pkg.languages) ? pkg.languages : [];
var languagesDir = path.join(pluginRoot, 'languages');
var potFile = path.join(languagesDir, textdomain + '.pot');

function run(command, args) {
    var result = childProcess.spawnSync(command, args, {
        cwd: pluginRoot,
        stdio: 'inherit'
    });

    if (result.error) {
        throw result.error;
    }

    if (result.status !== 0) {
        throw new Error(command + ' failed with exit code ' + String(result.status));
    }
}

if (textdomain === '') {
    throw new Error('package.json has no "textdomain" or "name"');
}

run('wp', [
    'i18n',
    'make-pot',
    '.',
    potFile,
    '--domain=' + textdomain,
    '--exclude=node_modules,vendor,build,tests,.git'
]);

// Restore the package-driven POT metadata after WP-CLI generated the catalog.
run(process.execPath, [path.join(pluginRoot, 'scripts', 'build-version.js'), 'sync']);

locales.forEach(function updateCatalog(locale) {
    var poFile = path.join(languagesDir, textdomain + '-' + locale + '.po');
    var moFile = path.join(languagesDir, textdomain + '-' + locale + '.mo');

    if (!fs.existsSync(poFile)) {
        // New language: start from the POT catalog. Translate the entries,
        // then run this script again.
        run('msginit', ['--no-translator', '--locale=' + locale, '--input=' + potFile, '--output-file=' + poFile]);
    }

    // Never carry a translation over to a changed source string. A fuzzy
    // match can be semantically wrong and is omitted from compiled catalogs.
    run('msgmerge', ['--update', '--no-fuzzy-matching', '--backup=none', poFile, potFile]);
    run('msgfmt', ['--check', '--output-file=' + moFile, poFile]);
});

console.log('Language catalogs updated and compiled: ' + (locales.length ? locales.join(', ') : 'none'));
