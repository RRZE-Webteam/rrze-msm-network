# Development

## Structure

```text
rrze-msm-network.php    Bootstrap: header, autoloader, text domain, start via rrze_msm_loaded
uninstall.php           Removes the network options when the plugin is deleted
package.json            Central metadata: version, compatibility, repository, author, languages, build paths
includes/
  Main.php              Wires the parts together (tabs, REST routes, admin actions, assets)
  Plugin.php            Paths, URLs and header data of the plugin file
  Config.php            Fixed values and limits (no option or hook names)
  Settings.php          Network settings, the only place that reads and writes them
  Network/              Address ranges, connection rule, sender address, URLs, HTTP client
  Security/             Own key pair, request signatures, used nonces
  Pairing/              Partner storage, pairing protocol (actions of admins, endpoints)
  Rest/                 REST routes (adapter to Pairing\PairingEndpoints)
  Support/              Network-wide lock and fresh reading of network options
  Admin/                Settings tab "Network" with its sections, partner actions, messages, admin assets
  Inventory/            Inventory exchange: endpoint, source, retrieval, storage, cron (doc/inventory.md)
  PartnerList/          Partner list: endpoint, source, answer check (doc/inventory.md)
  Views/                Takeover of dashboard views: endpoint, answer check, takeover and restore (doc/views.md)
  Dashboard/            Dashboard view "Network" and its widgets
src/sass/               SCSS sources; files without leading "_" become build/css/<name>.css
src/js/                 JavaScript sources; each file becomes build/js/<name>.js
build/css, build/js     Generated assets, never edit by hand
languages/              POT catalog and German translations (de_DE du, de_DE_formal Sie)
scripts/                Build scripts (Node.js) and PHP tooling
tests/Standalone/       Regression tests without WordPress
tests/Support/          Shared setup of the standalone tests
doc/                    This documentation
```

Namespace `RRZE\MsmNetwork`, text domain `rrze-msm-network`, option and transient prefix `rrze_msm_network_`.

## Start and extension interface

The plugin never uses internal classes of the Multisite Manager. It starts in the callback of `rrze_msm_loaded`, which the MSM fires on `init` (priority 5) with an `Extension\Api` object. Before the plugin registers anything, `start()` checks network activation, PHP and WordPress versions and the version of the interface (`Config::REQUIRED_EXTENSION_API_VERSION`, compatible: same major version, at least this version). If the action does not come (MSM inactive, its storage failed), `checkStarted()` on `init` 20 shows an admin notice with the reason.

Logging goes through `Api::getLogger('rrze-msm-network')` only (entries carry the context field `plugin`). Messages start with `RRZE-MSM-Network:`.

## Tab "Network" and dashboard

The plugin registers one tab (`Admin\NetworkSettingsTab`, slug `msm-network`) with the sections *Settings* and *Partners* (`SettingsTabSectionsInterface`, extension interface 1.1.0). The MSM draws the sub tabs, chooses the section (`extension_section`) and calls `setSection()` before rendering and saving. In the section *Partners* `renderFields()` returns `""`, so the MSM draws no form there; the partner forms come from `Admin\PartnersTab` in `renderAdditional()` and return to the section with `Api::getSettingsTabUrl()` (`Admin\PartnersLink`). The plugin requires extension interface 1.12.0 (`Config::REQUIRED_EXTENSION_API_VERSION`): `Views` (1.3.0) for the takeover of dashboard views, `Inventory::getDashboardFigures()` and `Api::getStatusKeyClasses()` (1.4.0) for the network sums, `Api::renderSegmentedBars()` and `Api::getSiteStatusColors()` (1.5.0) for the widget "Network websites", `Api::getStorageColors()` (1.6.0) for the widget "Network storage", `Api::renderStackedBars()` (1.7.0) for the stacked bars of both widgets with tooltip, values and table; the bars are drawn by the MSM, so their markup stays its own (`Api::renderSegmentedBars()` is no longer used); `Api::renderPieChart()` (1.8.0) for the ring charts *Network-wide theme usage* and *Network-wide status distribution*, `Api::renderFilterTable()` (1.9.0) for the plugin and theme overview (filter, rows per page, pagination by the MSM), `Api::getPluginDetailsUrl()` and `Api::getThemeDetailsUrl()` (1.10.0) for the links of locally installed plugins and themes there, status cells and hidden column labels of `renderFilterTable()` (1.11.0) for the version status, the action `rrze_msm_extension_enqueue_assets` and `Api::getDashboardViewUrl()` (1.12.0) for the admin assets and the link to the view *Network*. The dashboard widgets use only the classes the MSM documents for widget content (`rrze-msm-notice`, `rrze-msm-table`, `rrze-msm-widget-footnote` since 1.2.0, `rrze-msm-stat-*` since 1.4.0), so they need no styles of their own; only the side scrolling of wide tables comes from the admin CSS of the plugin (`src/sass/_dashboard.scss`).

The dashboard view `msm-network` comes with `rrze_msm_extension_views`, the widgets `msm_network_status` and `msm_network_requests` with `rrze_msm_extension_widgets` (`Dashboard\`). They read stored state only. Partner names, IP addresses and requests are shown to super admins with `manage_network_options` only, like the tab; other users of the MSM dashboard see whether the network function is on. The status widget lists every known partner record, also open requests; its column "State" says how far the pairing is (blocked here or by the partner, request waiting for a decision here, paired, requested and waiting for the partner, allowed on one side only, not paired), and while requests wait for a decision here a warning with a link to the section *Partners* stands above the table.

## Build

Requirements: Node.js 20+, npm 10+, WP-CLI (`wp i18n make-pot`) and gettext (`msginit`, `msgmerge`, `msgfmt`) for the languages.

```bash
npm ci
```

| Command | Does |
| --- | --- |
| `npm run dev` | Dev assets (not minified, source maps), languages, version `x.y.z-n+1`, readme.txt |
| `npm run start` / `npm run watch` | Dev assets, rebuilt on every change in `src/` |
| `npm run build` | Production assets (minified, no source maps), languages, metadata sync, readme.txt; version unchanged |
| `npm run prod` | Like `build`, version `x.y.z+1` (patch) |
| `npm run release` | Like `build`, version `x.y+1.0` (minor) |
| `npm run build:assets` / `build:assets:dev` | Only the CSS and JS |
| `npm run languages` | POT catalog, update and compile the catalogs of `package.json` → `languages` |
| `npm run readme` | readme.txt from package.json |
| `npm run version:sync` | Copies version and compatibility from package.json into header, readme.txt, `Config.php` and POT without changing the version |
| `npm run check` | `composer check` (lint, standalone tests, PHPCS) |

`build`, `prod` and `release` are run by the maintainer only (workbook rule 3).

### Scripts

* `scripts/build-assets.js`: compiles `src/sass/*.scss` (not `_*.scss`) with Sass and bundles `src/js/*.js` with esbuild into the folders of `package.json` → `target`. `dev`: readable, with source maps; `prod`: minified, source maps removed.
* `scripts/build-version.js dev|prod|release|sync`: raises the version in `package.json` and writes version and compatibility (`wprequires`, `wptestedup`, `phprequires`, `requiresplugins`) into the plugin header, `readme.txt`, `includes/Config.php` (`REQUIREMENTS`) and the POT header. Fails if a target field is missing.
* `scripts/build-readme.js`: writes `readme.txt` from `package.json`.
* `scripts/build-languages.js`: reads text domain and languages from `package.json`, creates the POT catalog, creates a missing catalog with `msginit`, merges without fuzzy matching and compiles with `msgfmt --check`.
* `scripts/lint-php.php`, `scripts/run-standalone-tests.php`: PHP tooling for `composer check`.

The scripts were taken from the Multisite Manager; `build-languages.js` reads the text domain and languages from `package.json` instead of having them in the script, and `build-version.js` also synchronises `Requires Plugins`.

### Languages

German in two forms, as in the MSM: `de_DE` (informal "du") and `de_DE_formal` ("Sie"). Other German locales (`de_AT`, `de_CH` …) get `de_DE` (`Languages::findMofile()`). After new or changed texts: `npm run languages`, translate the new entries in **both** `.po` files, then `npm run languages` again to compile. `tests/Standalone/languages.php` fails if the formal catalog contains du forms. Add a language by adding its locale to `package.json` → `languages`.

## Assets

`build/css/rrze-msm-network-admin.css` and `build/js/rrze-msm-network-admin.js` are loaded only on the settings tabs of the plugin (`Admin\Assets`); the CSS also on the MSM dashboard (since 0.1.9-5) for the side scrolling of the wide overview tables. Since 0.1.11-2 the MSM says where it is: `Admin\Assets` listens to the action `rrze_msm_extension_enqueue_assets` (interface 1.12.0) and loads on screen `settings` with tab `msm-network` (CSS and JS) and on screen `dashboard` (CSS); it reads no page or tab parameter itself. Until 0.1.11-1 it recognised the pages by the slug prefix `rrze-multisite-manager` and the parameter `tab`. The script keeps the switch text in step, and asks before buttons with `data-confirm`.

Every output of the plugin sits inside the wrapper class `rrze-msm-network` (`Config::WRAPPER_CLASS`): the settings sections in their outer `div`, each dashboard widget through `Dashboard\WidgetFrame`, which `Main::addWidgets()` puts around the own widgets only (since 0.1.12-1, plugin review). All CSS is scoped below it, and it uses only own custom properties `--rrze-msm-network-*` (`src/sass/_settings.scss`), defined on the wrapper.

## Tests

```bash
composer install
composer check
```

* `tests/Standalone/address-ranges.php`: parsing, normalising and matching of address ranges, the list format, the connection rule, reading stored settings.
* `tests/Standalone/settings-tab.php`: the settings tab with test doubles of the MSM interface: field names, saving, rejected input, trusted proxies, interval of the inventory retrieval, capability check, escaping, audit entries, status notices.
* `tests/Standalone/rest-routes.php`: the REST routes exist only with the network function on and at least one range, only on the main site.
* `tests/Standalone/dashboard.php`: the dashboard widgets (interface, states of the network function, partner list with escaping, sorting and the state of the pairing, warning with link for requests waiting here, times and admins of requests and decisions in both columns of the partner table, requests with decisions first, details only for super admins, network sums: addition, unknown values, storage limit, tiles, order and colour keys of the states, footnote; network websites: one bar per multisite, order, lengths, segments, legend, text alternative) and the sections of the tab "Network".
* `tests/Standalone/inventory.php`: inventory exchange between simulated multisites: fields from the MSM snapshot, installed software (versions, plugins, themes, must-use plugins, usage numbers, answer checks of paths and versions, limit of entries; `tests/Support/fixed-software-reader.php`), cron run and button, logging of changes, failure keeps the last data, scope withdrawn, blocked, answer checks, the real route without the scope. The simulated multisites are shared with `pairing.php` (`tests/Support/test-network.php`).
* `tests/Standalone/partner-list.php`: partner list between simulated multisites: who is listed (both directions, not blocked, not the asking partner, with IP), retrieval only with the scope, failure and invalid answer keep the last list, partner down, logging, answer checks, refusal of the real route.
* `tests/Standalone/views.php`: takeover of dashboard views between simulated multisites (Views double of the MSM): refusal without the scope, takeover, backup and restore, failures without change, logging, answer checks, forms.
* `tests/Standalone/inventory-schedule.php`: the cron event of the retrieval: default daily, scheduled again only when the interval changes, removed when switched off, only schedules of WordPress.
* `tests/Standalone/languages.php`: choice of the translation catalog, du/Sie forms.
* `tests/Standalone/failed-knocks.php`: refused incoming requests kept at the receiver with sender IP and reason (back-check failed because of an IPv6 address outside the ranges, false sender), removed by an accepted request, not kept for invalid signatures and blocked partners; limit, expiry, removal, section in the tab, reason in the log; the reason sent to the sender, its check and the messages from the view of the sender; a back-check refused by the sender because the receiver's requests come from another address than its DNS address (`TestNetwork::$source`), with that address on both sides and both multisites named with URL and IP address; the button to allow the address (only where this side can fix it), adding it (single entry with note, skipping allowed ones, audit entry without addresses) and the request then accepted; own addresses without loopback.
* `tests/Standalone/rest-restriction.php`: warning about the REST restriction of RRZE Settings: not shown without RRZE Settings, with the restriction off or with a covering entry (route, prefix, slashes, spaces); shown with the entry and the link for partial, similar or missing entries; in the tab only while connections are possible; the option of RRZE Settings stays unchanged.
* `tests/Standalone/partner-messages.php`: reason "outside the allowed address ranges" names all addresses of the partner host outside the ranges, IPv4 and IPv6 at once (result, stored request, limit, invalid entries not shown).
* `tests/Standalone/transport.php`: `Network\WordPressTransport`: User-Agent of the crawler rules; the address pin is set in `http_api_curl`, an unpinnable handle gets an empty URL (cURL fails before connecting), an answer without the hook is discarded.
* `tests/Standalone/security.php`: key pair (also generated under the network lock), request signatures (every signed part), replay protection, sender address behind proxies, network URLs, address check and pinning of the HTTP client.
* `tests/Standalone/pairing.php`: the whole pairing between simulated multisites (each with its own storage; requests run through the real endpoints, including the nested back-check) and the refused cases: foreign address, impersonation, replay, passing on, changed key, foreign request id, rate limit, expiry, network function off; and the scopes: asking, granting fewer (never more), changing, informing the partner, `authorize()` with a missing scope, old records without scope fields.

`tests/Support/msm-doubles.php` holds test doubles of the MSM interface (`SettingsTabInterface`, `Logger`, `Api` with locks).

The tests run without WordPress and fail on PHP warnings. They do not cover the integration into the MSM settings page, the redirect of the MSM after saving, the WordPress REST and HTTP APIs (routing, headers, cURL pinning, TLS), real DNS, a real database or concurrent requests; check these on two test multisites.
