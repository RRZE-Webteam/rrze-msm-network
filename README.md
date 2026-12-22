[![Aktuelle Version](https://img.shields.io/github/package-json/v/rrze-webteam/rrze-msm-network/main?label=Version)](https://github.com/RRZE-Webteam/rrze-msm-network) [![Release Version](https://img.shields.io/github/v/release/rrze-webteam/rrze-msm-network?label=Release+Version)](https://github.com/rrze-webteam/rrze-msm-network/releases/) [![GitHub License](https://img.shields.io/github/license/rrze-webteam/rrze-msm-network)](https://github.com/RRZE-Webteam/rrze-msm-network) [![GitHub issues](https://img.shields.io/github/issues/RRZE-Webteam/rrze-msm-network)](https://github.com/RRZE-Webteam/rrze-msm-network/issues)

# RRZE MSM Network

Network operations between multisite installations for the [RRZE Multisite Manager](https://github.com/RRZE-Webteam/rrze-multisite-manager) (MSM). Subplugin of the MSM: it extends the MSM only through its documented extension interface.

Goal: link several WordPress multisite installations so that they can exchange their inventory and, later, clone websites between them. **Status: in development.** The current version pairs multisites (own key pair, signed requests, permissions per direction), exchanges inventory, partner lists and dashboard views, and shows the network in widgets of the MSM dashboard. Cloning websites is planned and not available yet.

## Contributors

RRZE-Webteam, https://www.wp.rrze.fau.de

## Copyright

GNU General Public License (GPL) Version 3

## Documentation

End-user documentation: not yet available (to be published on https://www.wp.rrze.fau.de before the first production release).

Developer documentation: [doc/](doc/README.md).

## Feedback

* https://github.com/RRZE-Webteam/rrze-msm-network/issues
* webmaster@fau.de

## Requirements

* WordPress Multisite 7.2 or newer, PHP 8.3 or newer with the extensions sodium and cURL
* HTTPS for the network address (the identity of a multisite is its HTTPS address)
* A unique `AUTH_KEY` in `wp-config.php` (the own key is stored encrypted with a key derived from it)
* The REST API must answer requests without login for the namespace `rrze-msm-network/v1` on the main site. With **RRZE Settings** and a restricted REST API, add `rrze-msm-network/v1` to the REST exceptions (or the server addresses of the partners to the allowed networks); otherwise every pairing fails with HTTP 403. This applies to both sides of a pairing. The tab "Network" warns while the exception is missing and links to the setting; this plugin does not change RRZE Settings itself.
* [RRZE Multisite Manager](https://github.com/RRZE-Webteam/rrze-multisite-manager), activated network-wide, with extension interface 1.12 or newer 1.x (from MSM 1.4.28-2)

## Installation

Install the plugin in `wp-content/plugins/rrze-msm-network` and activate it network-wide. WordPress refuses the activation while the MSM is not active (`Requires Plugins`). If the MSM is missing, incompatible or could not start its extension interface, the plugin stays inactive and shows the reason in an admin notice.

## Configuration

*Multisite Manager → Settings → Network → Settings* (super admins only):

* **Network function**: switches all connections to other multisites on or off. Off by default.
* **Allowed address ranges**: only multisites in these IPv4/IPv6 ranges may connect to this multisite, and this multisite connects only to multisites in these ranges. Single addresses, CIDR networks and ranges from–to. No default entry; without an entry no connection is possible.
* **Trusted proxies**: reverse proxies or load balancers in front of this multisite. Only for requests from them the sender address is taken from `X-Forwarded-For`.

*Multisite Manager → Settings → Network → Partners* (super admins only): own address and key fingerprint, request another multisite with the permissions (scopes) to ask for, confirm requests with all or fewer of the requested permissions, reject requests, change the permissions of a partner, block and unblock partners, change the own key without a new pairing, check or remove partners.

### Dashboard

The plugin adds the dashboard view *Network* to the MSM dashboard. Super admins can change it in *Settings → Views*.

* **Network multisites**: whether the network function is on, off, or on without an allowed address range (the notice "on" only while no partner is paired, for super admins; the warnings always); for super admins also the known partner multisites with name and last known IP address.
* **Network statistics** and **Network website status** (super admins only): the tiles of the MSM widgets *Key figures* and *Status der Websites*, added up over this multisite and all partners with a retrieved inventory; the footnote names multisites without figures ([doc/inventory.md](doc/inventory.md)).
* **Network storage** (super admins only): one stacked bar per multisite with the storage used, split into uploads and database, as WordPress counts them.
* **Network websites** (super admins only): one stacked bar per multisite, named after its network (linked to the MSM dashboard of that network), split into the website states (active and public, active without search engines, archived, blocked, marked for deletion).
* **Network overview** (super admins only, at least half wide): the table of the partner widgets with one column per multisite, this one (*Local*) first; websites and storage used as totals only, themes, plugins and must-use plugins as numbers.
* **Network plugin overview** and **Network theme overview** (super admins only, at least half wide): every plugin or theme any multisite reported, one row each by name, with the version per multisite (empty: not installed there); filter by name, rows per page (default from the MSM setting *Default number of rows in output tables*) and pagination as in the MSM widget *Plugin overview*; names of plugins and themes installed on this multisite link to their MSM details page. A column without header shows a status icon: green tick if all multisites that report a version report the same, red "!" if versions differ, yellow "?" if none reports a version.
* **Network-wide theme usage** and **Network-wide status distribution** (super admins only): the ring charts of the MSM widgets *Theme usage* and *Status distribution*, added up over this multisite and all partners.
* **Partner requests and notices** (super admins only): requests of other multisites waiting for a decision here and partners with an unconfirmed key change first, then own requests without an answer or that failed, rejections and blocks in both directions.
* **Partner: <name>**, one per partner whose inventory was retrieved (super admins only): name, address and admin email of the partner network, number of websites, versions of WordPress, PHP and database, installed themes, plugins and must-use plugins (lists that open on request), storage used (totals only), and when it was retrieved and measured. Retrieved in the background (once a day by default; twice a day or once a week in the settings) and with the button *Retrieve inventory* in the partner row (its notice links to this view); only from partners that allowed this multisite to read their inventory ([doc/inventory.md](doc/inventory.md)).

**Taking over dashboard views:** with the button *Take over dashboard views* in the partner row, super admins replace all dashboard views of this multisite with the saved views of a partner that allows it. The previous views are kept and can be restored once ([doc/views.md](doc/views.md)).

Details: [doc/settings.md](doc/settings.md), [doc/pairing.md](doc/pairing.md).

## Multisite behavior

Network activation only (`Network: true`). All settings are network-wide (network option); there are no site settings.

## External services

The plugin connects only to other multisite installations that a super admin requested as partners, over HTTPS, and only to addresses in the allowed ranges, with the User-Agent `FAU-RRZE-MSM-Network/<version>` of the RRZE crawler rules. No third-party services.

Transmitted in this version: the address (network URL) and name of the own network, its public key, random request IDs, the permissions asked for and granted, the decision about a request, and signed test requests. Partners allowed to read the inventory also get its summary: name, address and **admin email** of the network, numbers of websites, plugins and themes, storage used and the time of the measurement, the key figures and website states of the MSM dashboard (numbers of websites per state, user accounts, super admins, plugins, themes, storage), and the installed software: versions of WordPress, PHP and the database server, plugins, themes and must-use plugins with version, network activation and number of websites using them ([doc/inventory.md](doc/inventory.md)). The admin email is personal data if it belongs to a person. Partners allowed to read the partner list get name, address and last known IP address of the other partner multisites; the listed multisites are not asked. Partners allowed to take over the dashboard views get the saved views of the MSM (names, widget lists, widths; no personal data). No content of websites. Partners store the address the request came from in their partner list.

## Data storage

* Network option `rrze_msm_network_settings`: network function on/off, allowed address ranges and trusted proxies with notes.
* Network option `rrze_msm_network_keypair`: own Ed25519 key pair; the secret key encrypted (libsodium secretbox, key derived from `AUTH_KEY`). Never shown or sent. After a key change also the previous key pair, encrypted the same way, for at most 30 days.
* Network option `rrze_msm_network_partners`: partners (address, name, public key, state of the pairing and permissions in both directions, block, last known IP address, address and time of requests, time of decisions in both directions, user IDs of the local super admins who sent or decided requests (not sent to partners), the partner's previous key for 30 days after its key change).
* Network option `rrze_msm_network_nonces`: hashes of used request nonces, for 15 minutes (replay protection).
* Network option `rrze_msm_network_failed_knocks`: refused incoming pairing requests with a valid signature (claimed address and name, sender IP address, time, reason), at most 20, each for 7 days.
* Network option `rrze_msm_network_inventory`: the inventories (with installed software) and partner lists retrieved from partners (summary above, including their admin email and the IP addresses of third networks), until the partner no longer allows it or is removed.
* WP-Cron event `rrze_msm_network_inventory_refresh` on the main site (retrieval in the chosen interval), removed on deactivation.
* Site transients `rrze_msm_network_rejected_settings_<user ID>` and `rrze_msm_network_partner_result_<user ID>`: rejected input and the result of the last action, for at most five minutes; `rrze_msm_network_knocks_<hash>`: number of requests per sender address, for one hour.

On deletion of the plugin, `uninstall.php` removes the network options and the cron event of the inventory retrieval on every network. This deletes the own key and ends all pairings; partners are not informed. Deactivation keeps everything.

### Deviation from the RRZE standard: own key not in `rrze-settings`

The RRZE WordPress standard (1.2.7, 17) requires network-wide API keys on the FAU-CMS to be kept in the `rrze-settings` plugin. This plugin keeps its signing key itself (decision of the maintainers, 17.12.2026 and 18.12.2026): the key is not an API key that an admin enters, but generated by the plugin and never shown, entered or sent; only its public part leaves the server. Storing it in `rrze-settings` would add a dependency with weaker encryption and the same protection (both depend on `AUTH_KEY`). The limit is the same either way: the encryption protects a leaked database, not a server where files and database are both accessible.

## Hooks and APIs

The plugin uses the hooks of the MSM extension interface (`rrze_msm_loaded`, `rrze_msm_extension_settings_tabs`). It does not provide hooks of its own yet.

REST routes for other multisites (namespace `rrze-msm-network/v1`, main site only, registered only while the network function is on and at least one address range is allowed; otherwise they do not exist, also not in the REST index): `POST /pair`, `GET /pair/outgoing/<id>`, `POST /pair/status`, `GET /ping`, `POST /key`, `GET /inventory`, `GET /partners`, `GET /views`. They are not meant for browsers or other clients; access is decided by address range, signature and pairing ([doc/pairing.md](doc/pairing.md)).
