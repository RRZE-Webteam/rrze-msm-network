# Inventory exchange (stage 2)

A partner that this multisite allowed with the scope `inventory:read` can read a summary of the inventory of this multisite. This multisite reads the inventory of every partner that allowed it the same way, and shows one dashboard widget per partner.

## What is sent

`GET /inventory` (signed like every partner request, [pairing.md](pairing.md)) answers with:

| Field | Source |
| --- | --- |
| `url`, `name` | network address and title (`site_name`) of this network |
| `admin_email` | network admin email (`admin_email` network option) |
| `recorded_at` | time of the last dashboard run of the MSM |
| `websites.total`, `websites.active` | websites of the network |
| `plugins`, `themes` | installed plugins and themes |
| `storage.uploads_bytes` | uploads of all websites as WordPress counts them (decision of the user, 22.12.2026: only WordPress values, because large networks have no MSM storage analysis for all websites). Read from `space_used_bytes` of the MSM network row (`Inventory::getNetworkSnapshot()`); the MSM fills it only since 1.4.27-1, at the end of a complete dashboard run. Without that value (older MSM, no complete run since the update) the plugin adds up `space_used_bytes` of the website rows (`Inventory::getSites()`, since 0.1.10-3); `null` only if no website has a value. Per website the MSM takes the storage analysis where it exists, otherwise the value WordPress counts. Until 0.1.9-1 this field carried the file value of the storage analysis where known (wrongly shown as "uploads"), otherwise this one |
| `storage.database_bytes` | database |
| `software` | installed software, see below (since 0.1.7-1) |
| `figures` | key figures and website states, see below (since 0.1.8-2) |

All values come from the network snapshot the MSM has already stored (`Inventory::getNetworkSnapshot()` of the extension interface); nothing is measured on request. Before the first dashboard run of the MSM the numbers are `null`. The data is as current as the last dashboard run there.

The admin email is the only personal datum of the exchange, if the address belongs to a person and not to a team.

### Key figures and website states

`figures` (since 0.1.8-2): the values of `Inventory::getDashboardFigures()` of the MSM (extension interface 1.4.0), exactly as the MSM widgets *Key figures* and *Status der Websites* show them: `sites_total`, `sites_active`, `users_total`, `super_admins`, `plugins_total`, `plugins_network_active`, `themes_total`, `themes_network_enabled`, `storage_used_bytes`, `storage_volume_bytes`, `storage_capacity_bytes`, `site_status` (`active_public`, `active_private`, `archived`, `blocked`, `deleted`) and `operational_status` (`automatic`, `technically_reachable`, `provisioning`, `dns_missing`, `technically_unreachable`, `out_of_service`). `null` before the first dashboard run of the MSM. Checked by `Inventory\FiguresAnswer` (numbers integers of at least 0 or `null`, every state key present, unknown keys dropped); `null` from partners before 0.1.8-2.

### Installed software

`software` (`Inventory\SoftwareSource`, read from WordPress on every request through `Inventory\WordPressSoftwareReader`; decision of the user, 22.12.2026: under the scope `inventory:read`, no scope of its own):

| Field | Source |
| --- | --- |
| `wordpress`, `php`, `database` | `get_bloginfo('version')`, `PHP_VERSION`, `$wpdb->db_server_info()` (without the prefix `5.5.5-` that mysqli puts before MariaDB) |
| `plugins` | `get_plugins()`: `file`, `name`, `version`, `network` (in `active_sitewide_plugins`), `sites` |
| `themes` | `wp_get_themes()` (themes without errors): `stylesheet`, `name`, `version`, `parent` (template of a child theme, otherwise `""`), `network` (enabled for the network), `sites` |
| `mu_plugins` | `get_mu_plugins()`: `file`, `name`, `version` |

`sites` is the number of websites using the plugin or theme from the usage index of the MSM (`Inventory::getPluginUsage()`, `getThemeUsage()`); `null` while the index is empty (before its first complete run). Lists sorted by file or stylesheet.

Versions tell an attacker which known weaknesses may apply. They go only to partners allowed here with `inventory:read`; who does not want that withdraws the scope.

Answers are limited to 256 KB (`Config::MAX_RESPONSE_BYTES`, before 64 KB), about 150 bytes per entry.

## Access

* `permission_callback` with `PartnerAuthenticator::authorize()` and the scope `inventory:read`: allowed range, valid signature, partner allowed here with that scope, not blocked. Otherwise 403 (`missing_scope`, `not_allowed`, `blocked` …), without data.
* Every request is logged as audit entry `Partner request` (endpoint `inventory`).

## Retrieval

`Inventory\InventoryFetcher`, for partners with outbound state `accepted`, the scope `inventory:read` granted by them, and not blocked here:

* **Background:** WP-Cron event `rrze_msm_network_inventory_refresh` on the main site only, with the interval of the setting *Inventory retrieval* (twice a day, once a day, once a week; default once a day), only schedules of WordPress itself. The event is scheduled while the network function is on and at least one range is allowed, scheduled again (first run in a minute) when the interval changes, and removed when connections are not possible, on deactivation and on deletion. A run holds the lock `msm_network_inventory`, so two runs never overlap.
* **Button** "Retrieve inventory" in the partner row (section *Partners*), for one partner. After a success the notice links to the dashboard view *Network* (`Admin\NetworkViewLink`: address from the MSM, `Api::getDashboardViewUrl('msm-network')`, interface 1.12.0, since 0.1.11-2; before, the plugin built it with the undocumented parameter `view`).
* **Answer check** (`InventoryAnswer::parse()`): protocol version, the address must be the partner's, numbers must be integers of at least 0 (otherwise `null`), the name is cleaned like a partner name, an invalid email is dropped. Software (`SoftwareAnswer::parse()`): versions only of the characters of version numbers (otherwise `""`); plugin files only as `name.php` or `folder/name.php`, stylesheets with at most one folder, no `..` (otherwise the entry is dropped); names cleaned; `sites` an integer of at least 0 or `null`; duplicates dropped; at most `Config::MAX_SOFTWARE_ENTRIES` (1000) per list. Partners before 0.1.7-1 send no software: `null`.
* **Failure** (unreachable, refused, invalid answer): the last inventory is kept with the error; the widget shows it with a warning. Other partners are not affected.
* **Partner no longer allowed** (scope withdrawn, blocked here, removed): it is no longer asked, its stored inventory is deleted at the next run, and its widget disappears.

## Partner list

`GET /partners` (`PartnerList\PartnerListEndpoint`, scope `partners:read`) answers with the other partner multisites of this multisite: `{"protocol": 1, "url": "<own address>", "partners": [{"name", "url", "address"}]}`.

* **Listed** (`PartnerListSource`): partners confirmed in both directions and not blocked, sorted by address, without the asking partner. `address` is the last known IP address of the partner (from its requests), `""` if unknown.
* **No consent of the listed partners** (decision of the user, 21.12.2026): a partner appears in the list of every partner allowed here with `partners:read`, with its IP address. A partner that does not want this has no way to object here; the grant of `partners:read` is the only control.
* **Retrieval:** with the inventory (same cycle, same button), only from partners that allow this multisite with `partners:read`, and only if the inventory request of that run succeeded. Without the scope the stored list is deleted.
* **Answer check** (`PartnerListAnswer::parse()`): protocol version, the address must be the partner's; entries without a valid HTTPS network address are dropped, addresses are normalised, names cleaned, an IP address must be one (otherwise `""`), duplicates, this multisite and the partner itself are left out, at most `Config::MAX_PARTNER_LIST` (500) entries.
* **Failure** of the list (refused, invalid answer): the last list is kept with the error; the inventory is not affected.

## Storage

Network option `rrze_msm_network_inventory` (`Inventory\InventoryStore`, format 2): per partner ID the last valid answer (`data`), its time (`fetched_at`), the last attempt (`checked_at`), the error of the last attempt (`error`), the partner list (`partners`, `null` without the scope) and the error of its last retrieval (`partners_error`).

## Dashboard

One widget per partner with a stored inventory (`Dashboard\InventoryWidget`, ID `msm_network_inventory_<partner ID>`, default width half): name, address, admin email, number of websites, versions of WordPress, PHP and database, themes, plugins and must-use plugins as number of entries whose list opens on request (`details`, `Dashboard\SoftwareDetails`: name, version, file; parent theme, network activation or enabling, websites using it), from partners before 0.1.7-1 only the numbers of themes and plugins; storage used (sum of uploads and database), time of the retrieval and of the measurement there. The row *Partner networks* (other partners of the partner, retrieved with `partners:read`) was removed on 22.12.2026 (wish of the user, 0.1.9-5); the list is still retrieved and stored, but not shown. Since 0.1.9-9 websites and storage only as totals, without brackets (active websites, uploads and database; wish of the user, 22.12.2026). Values are formatted by `Dashboard\InventoryValues`. The widgets are created on every request from the stored inventories (`rrze_msm_extension_widgets`) and added to the view *Network* (`rrze_msm_extension_views`); the MSM adds widgets that appear later in the definition once to a saved view. Content for super admins only.

## Network sums

Two widgets in the view *Network* add up the figures of this multisite and of all partners with a stored inventory (`Dashboard\NetworkTotals`; decision of the user, 22.12.2026: own plus partners):

* **Network statistics** (`Dashboard\NetworkStatisticsWidget`, ID `msm_network_statistics`): the tiles of *Key figures*: websites (of which active), accounts (of which super admins; added up per multisite, so a person with accounts on several multisites counts more than once, the widget description says so; comparing the account lists would be too costly, decision of the user, 22.12.2026), plugins (of which network-active), themes (of which network-enabled), storage usage (of the sum of the storage volumes; where a multisite knows no volume, its capacity; no detail line if one has neither). Plugins and themes are not added up but counted once in the network (wish of the user, 22.12.2026): distinct plugin files and stylesheets of the software lists of all multisites in the sum (own list from `SoftwareSource`, partners from their inventory); network-active or network-enabled if so on at least one multisite. If one multisite in the sum sent no software list (before 0.1.7-1), both numbers are "not measured" rather than a count of only part of the network. Multisites on one shared storage volume make the limit too large.
* **Network website status** (`Dashboard\NetworkSiteStatusWidget`, ID `msm_network_site_status`): the tiles of *Status der Websites*, in the same order, states without websites left out, colour keys from `Api::getStatusKeyClasses()`.

* **Network storage** (`Dashboard\NetworkStorageWidget`, ID `msm_network_storage`, wish of the user, 22.12.2026): one stacked bar per multisite, as *Network websites*, with the storage used as WordPress counts it: `uploads_bytes` and `database_bytes`, colours of file system and database from `Api::getStorageColors()` (interface 1.6.0). An unknown value is not drawn and shown as "–" in the table; the footnote names multisites without any value. Own values from `Inventory::getNetworkSnapshot()`. Partners before 0.1.9-2 may send the file value of the storage analysis as uploads.
* **Network websites** (`Dashboard\NetworkWebsitesWidget`, ID `msm_network_websites`, wish of the user, 22.12.2026): one stacked bar (design system *StackedBarChart*, drawn by the MSM through `Api::renderStackedBars()`, interface 1.7.0, since 0.1.9-4; before a SegmentedBar that showed only the total) per multisite with figures, labelled with the network name, longest first. The name links to the MSM dashboard on the main site of that network (`Config::PARTNER_DASHBOARD_PATH` after its address; no link without an http(s) address). Segments: the WordPress states of `site_status` in the order of the MSM, colours from `Api::getSiteStatusColors()`; states without websites anywhere are left out (legend, segments, table columns). The operational states are not part of the bar: they are a second split of the same websites, so the segments would count websites twice. The MSM shows the value of every segment: in the segment where it fits, as tooltip on hover and keyboard focus (part, value, share), and in the table behind the toggle *Chart / Table*. The footnote names multisites without figures.

* **Network-wide status distribution** (`Dashboard\NetworkStatusDistributionWidget`, ID `msm_network_status_distribution`, wish of the user, 22.12.2026): the ring chart of the MSM widget *Status distribution* (drawn by the MSM through `Api::renderPieChart()`, interface 1.8.0) with the WordPress states of `site_status` added up, in the order and colours of the MSM; footnote as *Network statistics*. Default width a third.

A value no multisite reported is "not measured". The footnote says how many multisites are in the sum and names those without figures (no dashboard run yet, partner with an older version); in *Network websites* only the latter, and no footnote if all have figures. The network widgets have no link "Manage partners" (wish of the user, 22.12.2026); *Network multisites* (until 0.1.11 *Network function*) and *Partner: name* keep it. Partner values are those of the last retrieval, also after a failed one. Own values are read on display (`getDashboardFigures()`, once per request for both widgets). Tiles use the classes `rrze-msm-stat-*` that the MSM documents since interface 1.4.0 (`Dashboard\StatTiles`). Content for super admins only.

## Overviews side by side

Four widgets in the view *Network* show the inventories of this multisite and of all partners with a stored inventory side by side (`Dashboard\NetworkInventory`, wish of the user, 22.12.2026). The own column is called *Local* and comes first, then the partners by name (the name the partner reported, else the name of its record). The own inventory is built as partners receive it (`InventorySource`) and checked like their answers (`InventoryAnswer`), so all columns have the same format. Content for super admins only.

* **Network overview** (`Dashboard\NetworkOverviewWidget`, ID `msm_network_overview`, widths full and half, default half): the rows of the partner widget (name, address, admin email, websites, WordPress, PHP, database, themes, plugins, must-use plugins, storage used) plus *Measured* (time of the measurement on that multisite); websites and storage used as totals only, without active websites and without uploads and database (wish of the user, 22.12.2026, 0.1.9-8; `InventoryValues::number()`, `InventoryValues::storage()`; since 0.1.9-9 also in the partner widget); themes, plugins and must-use plugins as numbers, without lists (`SoftwareDetails::summary()`). Partners before 0.1.7-1: versions and must-use plugins "not stated", themes and plugins from their counts. The footnote names partners whose last retrieval failed. The table scrolls sideways inside the widget.
* **Network plugin overview** and **Network theme overview** (renamed in 0.1.10-2, before *Plugin overview* and *Theme overview*; `Dashboard\SoftwareOverviewWidget`, IDs `msm_network_plugin_overview` and `msm_network_theme_overview`, widths full and half, default half): one row per plugin file or stylesheet, sorted by name (name of the first multisite that reported one, else the file or stylesheet), columns *Name*, *Local*, then one per partner, with the version each multisite reported; empty if it does not have it, "no version" if installed without one. Must-use plugins are not part of the plugin overview. Multisites without a software list get no column and are named below; the footnote gives the number of plugins or themes. The table is drawn by the MSM (`Api::renderFilterTable()`, interface 1.9.0, since 0.1.9-6) with the markup of its widget *Plugin overview*: filter by name (*Filter plugins:* / *Filter themes:*), selection *Show:* with the default of the MSM setting *Default number of rows in output tables*, pagination; the MSM script does this in the browser, without it all rows are shown. Since 0.1.10-2 a column after the name, with empty header (label *Version status* for screen readers), shows a status icon of the design system component *StatusIndicator* (`Api::renderFilterTable()`, interface 1.11.0; wish of the user, 22.12.2026): tick in green if all multisites that report a version report the same, triangle with "!" in red if they differ, "?" in yellow if none reports one; multisites without the entry or without a version are left out of the comparison. The word is the tooltip and is read by screen readers. Since 0.1.9-7 the name of a plugin or theme installed on this multisite links to the MSM page *Plugin details* or *Theme details* (`Api::getPluginDetailsUrl()`, `Api::getThemeDetailsUrl()`, interface 1.10.0; wish of the user, 22.12.2026); others have no link, because those pages read the local plugin or theme. Until 0.1.9-5 an own page navigation of the plugin with a fixed 20 rows (displayed wrongly, replaced at the wish of the user).
* **Network-wide theme usage** (`Dashboard\NetworkThemeUsageWidget`, ID `msm_network_theme_usage`, default width a third): the ring chart of the MSM widget *Theme usage* (`Api::renderPieChart()`, interface 1.8.0, category colours) with the websites per theme (`sites` in the software lists, from the usage index of the MSM there) added up by stylesheet, most first. Multisites without a software list or without usage numbers (index not built yet) are named in the footnote, not counted.

## Logging

| Channel | Message | When |
| --- | --- | --- |
| info (audit) | `Partner request` (endpoint `inventory`) | a partner retrieved the inventory here |
| info (audit) | `Inventory received` | first answer of a partner, answer after a failure, button |
| warning | `Inventory retrieval failed` | first failure after a success (reason) |
| info | `Inventory received`, `Inventory retrieval failed` | the same result again in the background run (only with info logging of the MSM) |
| warning | `Partner action failed` (action `inventory`) | button failed |
| info (audit) | `Partner request` (endpoint `partners`, number of entries) | a partner retrieved the partner list here |
| warning | `Partner list retrieval failed` | first failure of the list after a success, and on the button (reason) |
| info | `Partner list retrieval failed` | the same failure again in the background run |
