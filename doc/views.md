# Taking over dashboard views

A super admin can replace the dashboard views of this multisite with those of a partner that allows it with the scope `views:read`. Decisions of the user (21.12.2026): all views, the own views are replaced, only per button.

## What is sent

`GET /views` (`Views\ViewsEndpoint`, signed like every partner request, [pairing.md](pairing.md)) answers with `{"protocol": 1, "url": "<own address>", "views": {<slug>: {"label", "system", "extension", "widgets", "widths"}}}`: the **saved** views of *Settings → Views* of the MSM (`Views::export()` of the extension interface 1.3.0). Views that were never saved follow the defaults of the MSM and are not sent; an empty `views` means "all defaults". No personal data. Every request is logged as audit entry `Partner request` (endpoint `views`, number of views).

## Takeover

Button *Take over dashboard views* in the partner row (section *Partners*), only for partners confirmed here, not blocked and allowing `views:read`; with a confirmation in the browser.

1. `Views\ViewsTakeover::takeOver()` retrieves `GET /views`.
2. `ViewsAnswer::parse()` checks the shape: protocol version, address of the partner, views keyed by slug with an array each, at most `Config::MAX_VIEWS` (50).
3. `Views::replace()` of the MSM checks the content again (slugs, labels, widget IDs, widths, limits) and stores the views **instead of** the own saved views, system views of the MSM included. The previous saved views are kept as backup (one level: a second takeover replaces the backup).

Widgets that do not exist here (MSM widgets of a newer version, widgets of subplugins not installed here, inventory widgets of partners this multisite does not have) stay in the stored view and are skipped by the dashboard as long as they are missing. A view of a subplugin that is not active here is stored and stays hidden.

Unreachable partner, refusal, invalid answer or a failed save: nothing changes; the reason is shown and logged as warning `Partner action failed` (action `views`).

## Restore

While a backup exists, the section *Partners* shows when the views were replaced and the button *Restore previous views* (with confirmation). It stores the backup again and removes it (`Views::restoreBackup()`).

## Logging

| Channel | Message | When |
| --- | --- | --- |
| info (audit) | `Partner request` (endpoint `views`, number) | a partner retrieved the views here |
| info (audit) | `Dashboard views taken over` (partner, number of views) | takeover |
| info (audit) | `Dashboard views restored` | restore |
| warning | `Partner action failed` (action `views` or `restore_views`) | failure (reason) |

## Storage

Nothing of its own: the MSM keeps the views (`rrze_multisite_manager_dashboard_views`) and the backup (`rrze_multisite_manager_dashboard_views_backup`), removed on uninstall of the MSM.
