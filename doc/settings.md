# Network settings

*Multisite Manager → Settings → Network*, on the main site of the network. Only super admins see the MSM settings page; saving additionally requires `manage_network_options`. The MSM draws the form, checks super admin rights and the nonce and calls `NetworkSettingsTab::save()`.

## Fields

| Field | Name | Default | Stored as |
| --- | --- | --- | --- |
| Network function (switch) | `msm-network[enabled]` | off | `enabled` (bool) |
| Allowed address ranges (text) | `msm-network[allowed_ranges]` | empty | `allowed_ranges` (list of `range`, `note`) |
| Trusted proxies (text) | `msm-network[trusted_proxies]` | empty | `trusted_proxies` (list of `range`, `note`), since format 2 |
| Inventory retrieval (select) | `msm-network[inventory_interval]` | once a day | `inventory_interval`: `twice_daily`, `daily` or `weekly` (`Config::INVENTORY_INTERVALS`), since format 3; an unknown value becomes the default |

All are stored in the network option `rrze_msm_network_settings` together with `version` (`Config::SETTINGS_FORMAT_VERSION`). `Settings` is the only class that reads or writes it; missing or broken values fall back to the defaults.

## Connection rule

`Network\ConnectionPolicy` is the single place of the rule. Connections in both directions (accepting requests, connecting to others) are allowed only if

1. the network function is switched on, and
2. the address of the other multisite lies in one of the allowed ranges.

| Status | Condition | Connections |
| --- | --- | --- |
| `disabled` | switch off (ranges are ignored) | none |
| `no_ranges` | switch on, no range | none |
| `ready` | switch on, at least one range | only with addresses inside a range |

The tab shows the status above the fields. Every pairing endpoint and every outgoing request calls the policy ([pairing.md](pairing.md)).

**Incoming:** the sender address is determined by `Network\ClientAddress`. Without trusted proxies, or if `REMOTE_ADDR` is not one of them, it is `REMOTE_ADDR`; any `X-Forwarded-For` is ignored, because every client can set it. If `REMOTE_ADDR` is a trusted proxy, `X-Forwarded-For` is read from the right, skipping further trusted proxies; the first other address is the sender. An invalid entry or more than 20 hops give no address, and the request is refused. The tab shows, for the current page view, the direct address and the sender determined with the saved setting, to check the proxy setting.

**Which list?** Trusted proxies are only the reverse proxies or load balancers in front of *this* multisite, through which requests reach it. A load balancer in front of a partner belongs in neither list of this side as proxy: its public address is what this side connects to, so it belongs in the allowed address ranges here. Example: partner B is reached through its load balancer 131.188.16.64, but its own requests leave from its internal address 10.27.20.67. On A, both addresses go to the allowed address ranges (131.188.16.64 for the requests of A to B, 10.27.20.67 for the requests of B to A, including the back-check). On B, the trusted proxies contain the address its load balancer uses towards B, if the load balancer forwards the requests of partners.

**Outgoing:** `Network\HttpClient` resolves the host before every request (A and AAAA). Every resolved address must be in the allowed ranges; the connection is then pinned to the checked address (`CURLOPT_RESOLVE`), so a DNS answer that changes between check and connection (DNS rebinding) has no effect. Redirects are not followed.

## Format of the allowed address ranges

One entry per line; several entries in one line may be separated by `,` or `;`. Text after `#` is a note that is kept with every entry of that line.

| Form | Example | Stored as |
| --- | --- | --- |
| single address | `192.0.2.10`, `2001:DB8::10` | `192.0.2.10`, `2001:db8::10` |
| CIDR network | `192.0.2.77/24`, `2001:db8::1/48` | `192.0.2.0/24`, `2001:db8::/48` (network address) |
| range from–to | `192.0.2.10 - 192.0.2.20` | `192.0.2.10 - 192.0.2.20` |

Rejected, with the line number and reason shown in the tab:

* invalid addresses, host names, zone IDs (`fe80::1%eth0`);
* prefix missing, not a number or too large (IPv4 > 32, IPv6 > 128);
* ranges with start after end or with IPv4 and IPv6 mixed;
* entries that allow every address (`0.0.0.0/0`, `::/0`, `0.0.0.0 - 255.255.255.255`);
* IPv4-mapped IPv6 notation (`::ffff:192.0.2.1`); write IPv4 as IPv4. When checking a connecting address, IPv4-mapped addresses are compared as IPv4.

Limits (`Config`): 100 entries, 100 characters per entry, 200 characters per note, 20,000 characters input. Duplicates (after normalising) are stored once. Overlapping ranges are kept as entered.

If any entry is invalid, **nothing** is saved, the switch included. The input and the errors are kept for the user in a site transient for five minutes and shown once after the redirect of the MSM, so the input is not lost; the MSM shows its general error notice as well.

## Logging

A saved change of the switch, the ranges, the proxies or the interval is written as audit entry (`RRZE-MSM-Network: Network settings changed`, always logged) with user ID, new and previous state, number of ranges and interval. The ranges themselves are not logged.
