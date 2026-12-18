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
| `storage.uploads_bytes` | upload directories of all websites: storage analysis where available, otherwise the value counted by WordPress (as the widget *Network storage usage* of the MSM) |
| `storage.database_bytes` | database |

All values come from the network snapshot the MSM has already stored (`Inventory::getNetworkSnapshot()` of the extension interface); nothing is measured on request. Before the first dashboard run of the MSM the numbers are `null`. The data is as current as the last dashboard run there.

The admin email is the only personal datum of the exchange, if the address belongs to a person and not to a team.

## Access

* `permission_callback` with `PartnerAuthenticator::authorize()` and the scope `inventory:read`: allowed range, valid signature, partner allowed here with that scope, not blocked. Otherwise 403 (`missing_scope`, `not_allowed`, `blocked` …), without data.
* Every request is logged as audit entry `Partner request` (endpoint `inventory`).

## Retrieval

`Inventory\InventoryFetcher`, for partners with outbound state `accepted`, the scope `inventory:read` granted by them, and not blocked here:

* **Background:** WP-Cron event `rrze_msm_network_inventory_refresh` on the main site only, with the interval of the setting *Inventory retrieval* (twice a day, once a day, once a week; default once a day), only schedules of WordPress itself. The event is scheduled while the network function is on and at least one range is allowed, scheduled again (first run in a minute) when the interval changes, and removed when connections are not possible, on deactivation and on deletion. A run holds the lock `msm_network_inventory`, so two runs never overlap.
* **Button** "Retrieve inventory" in the partner row (section *Partners*), for one partner.
* **Answer check** (`InventoryAnswer::parse()`): protocol version, the address must be the partner's, numbers must be integers of at least 0 (otherwise `null`), the name is cleaned like a partner name, an invalid email is dropped.
* **Failure** (unreachable, refused, invalid answer): the last inventory is kept with the error; the widget shows it with a warning. Other partners are not affected.
* **Partner no longer allowed** (scope withdrawn, blocked here, removed): it is no longer asked, its stored inventory is deleted at the next run, and its widget disappears.

## Storage

Network option `rrze_msm_network_inventory` (`Inventory\InventoryStore`): per partner ID the last valid answer (`data`), its time (`fetched_at`), the last attempt (`checked_at`) and the error of the last attempt (`error`).

## Dashboard

One widget per partner with a stored inventory (`Dashboard\InventoryWidget`, ID `msm_network_inventory_<partner ID>`, default width half): name, address, admin email, websites (with active ones), themes, plugins, storage used (uploads and database), time of the retrieval and of the measurement there. The widgets are created on every request from the stored inventories (`rrze_msm_extension_widgets`) and added to the view *Network* (`rrze_msm_extension_views`); the MSM adds widgets that appear later in the definition once to a saved view. Content for super admins only.

## Logging

| Channel | Message | When |
| --- | --- | --- |
| info (audit) | `Partner request` (endpoint `inventory`) | a partner retrieved the inventory here |
| info (audit) | `Inventory received` | first answer of a partner, answer after a failure, button |
| warning | `Inventory retrieval failed` | first failure after a success (reason) |
| info | `Inventory received`, `Inventory retrieval failed` | the same result again in the background run (only with info logging of the MSM) |
| warning | `Partner action failed` (action `inventory`) | button failed |
