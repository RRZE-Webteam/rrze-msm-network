# Pairing (stage 1)

Multisites trust each other only after a pairing that a super admin confirmed on each side. Pairing is peer-to-peer: each pair of multisites pairs on its own and can be removed on its own. A "central" multisite is just one that is paired with all others.

Not yet in this version: an expiry date for pairings. Partner requests besides pairing, key change and `ping`: `GET /inventory` with the scope `inventory:read` ([inventory.md](inventory.md)).

## Identity and key

* **Identity:** the network address of the main site (`network_home_url()`), normalised by `Network\NetworkUrl`: HTTPS only, host in lower case, optional port and path, no trailing slash. Without HTTPS there is no pairing.
* **Key:** one Ed25519 key pair per multisite (`Security\KeyStore`, network option `rrze_msm_network_keypair`). It is created on the first own request, on the first request that arrives, or with the button in the section "Partners" of the tab "Network".
* **Storage:** the secret key is encrypted with `sodium_crypto_secretbox` and a random nonce. The encryption key is derived from `AUTH_KEY` and a fixed purpose (`Config::KEY_DERIVATION_CONTEXT`) and is never `AUTH_KEY` itself. On reading, the decrypted secret key must belong to the stored public key.
* **Unusable `AUTH_KEY`:** shorter than 32 characters, the placeholder of `wp-config-sample.php`, or missing. Then there is no key and no pairing.
* **Changed salts:** if `AUTH_KEY` changes, the key becomes unreadable. The tab says so and offers a new key; all partners must then pair again.
* **What leaves the server:** only the public key and its fingerprint (SHA-256, first 128 bits in groups of four hex digits). The secret key is never shown, logged or sent.
* **Limit:** the encryption protects a leaked database. It does not protect a server where files and database are both accessible.

## Signed requests

`Security\RequestSignature`. Headers:

| Header | Content |
| --- | --- |
| `X-RRZE-MSM-Network-Sender` | network address of the sender |
| `X-RRZE-MSM-Network-Timestamp` | Unix time |
| `X-RRZE-MSM-Network-Nonce` | 32 hex digits, random |
| `X-RRZE-MSM-Network-Signature` | Ed25519 signature, base64 |

The signature covers, one per line:

1. `RRZE-MSM-NETWORK-<protocol version>`
2. method
3. REST route
4. SHA-256 of the body
5. sender
6. **receiver** (own address of the receiving multisite)
7. timestamp
8. nonce

Including the receiver means a partner cannot pass a request it received on to a third multisite.

The receiver checks in this order:

1. format
2. time window ±5 minutes (`Config::SIGNATURE_MAX_SKEW`)
3. signature
4. nonce not used before (`Security\NonceStore`, kept 15 minutes)

The nonce is recorded only after a valid signature, so unsigned requests cannot fill the store. The nonce store is changed under the network-wide lock of the MSM. If the lock cannot be taken, or the store is full, the request is refused.

## Flow

A asks B. Requests go to `<address>/?rest_route=/rrze-msm-network/v1/...` (works with and without pretty permalinks).

1. **Knock.** A super admin on A enters B's address and ticks the scopes to ask for. A stores the request first (state `requested`, random request ID), then sends `POST /pair` to B. The request is signed with A's key and carries A's address, name, public key, the request ID and the scopes asked for.
2. **Checks on B**, in this order:
   1. requests per address (10 per hour)
   2. sender address in the ranges
   3. size and fields
   4. signature with the key from the body, time window, nonce
   5. key not different from one already known for A
   6. limits for partners and open requests
3. **Back-check.** B calls `GET /pair/outgoing/<request ID>` at A's address over HTTPS. A answers only for its own open request, with its address, public key and the target address. Only if everything matches does B store the request as waiting. A's identity is therefore bound to the TLS certificate of A's host: whoever sends a request in A's name without being A fails here.
4. **B answers** with its own address, name and public key; A stores B's key from this answer (TLS-protected). From then on a different key of B is refused (`key_mismatch`); to accept a new key, remove the partner and pair again.
5. **Confirmation on B.** A super admin sees address, name, fingerprint, sender address, time and the scopes asked for, ticks the scopes to grant (all or fewer, never more) and the scopes B asks A for, and confirms or rejects. Nothing is confirmed automatically, also not for known addresses. Waiting requests expire after 24 hours.
6. **Counter request.** With the confirmation, B knocks at A (same checks), with `reply_to` set to A's request ID and `granted_scopes` with the scopes granted to A. For A this means: B allows A with these scopes. A's request to B is now `accepted`, and B's request waits on A.
7. **Confirmation on A.** A sends `POST /pair/status` (signed, `accepted`, with the scopes granted to B) to B; B marks its request to A as allowed. Rejecting sends `rejected` the same way.

**Refused requests on B.** If B refuses a knock after a valid signature (back-check failed, other key than known, too many partners or open requests, no key), B keeps it in the network option `rrze_msm_network_failed_knocks` (`Pairing\FailedKnockStore`): claimed address and name, sender IP, time, reason and, for the back-check, why it failed (`Pairing\BackCheck`: transport error with the refused addresses, error code of A such as `not_found`, HTTP status, or `invalid_answer`). The tab shows them under "Refused requests of other multisites" with a button to remove an entry. At most `Config::MAX_FAILED_KNOCKS` (20) entries, each for `Config::FAILED_KNOCK_TTL` (7 days); an accepted request of the address removes its entry. Knocks from outside the ranges, with an invalid signature and of blocked partners are not kept. The warning "Pairing request refused" in rrze.log carries the same reason as `detail`. For a failed back-check, B also sends the reason to A in the refusal (`{"error": "back_check_failed", "detail": "address_not_allowed@2001:db8::1"}`); A accepts only a code or HTTP status with an optional address list (`Protocol::cleanBackCheckDetail()`, at most `Config::MAX_BACK_CHECK_DETAIL` characters), stores it with the failed request and shows it from its own view (`Admin\BackCheckMessages`), e.g. which of its own addresses B does not allow.

**Seen address in "forbidden".** A refusal for an address outside the allowed ranges (`POST pair` and `GET pair/outgoing/<id>`) carries the address the request was seen coming from: `{"error": "forbidden", "address": "198.51.100.60"}` (`EndpointResponse::withAddress()`). It is the sender's own address, after the trusted proxies of the refusing side, and tells it which address to allow there; nothing about the ranges of the refusing side is sent. Typical cause: the outgoing address of a multisite (NAT, IPv6, proxy) differs from the address its host name resolves to. The receiver of a refusal keeps it as `forbidden@<address>` (`BackCheck::refusal()`, `Protocol::cleanAddress()`); a failed back-check passes it on to the requester (`back_check_failed|forbidden@<address>`). "forbidden" never means that the network function is off: then the routes do not exist (HTTP 404).

**Button "Add … to the allowed address ranges".** Below a reason that this side can fix itself, the tab offers to add the addresses (`Admin\AllowAddressAction`, operation `allow_addresses` of `PartnerActionHandler`): `back_check_failed|forbidden@<address>` (this side refused the back-check of the partner) and `address_not_allowed@<addresses>` (the host name of the partner resolved outside the ranges here). Shown in the notice after an action, in the row of the partner and in the list of refused requests; not for `forbidden@<address>` alone, which the partner has to fix. Each address becomes a single entry with the host of the partner as note; addresses already allowed are skipped; at most `Config::MAX_ALLOWED_RANGES` entries. Logged as audit entry "Network settings changed" with `added_from: partner_message`, without the addresses (as for the settings form). The failed request has to be sent again.

**Both sides in the messages.** Reasons that say who refuses whom name this multisite and the partner with URL and IP addresses in parentheses (`Admin\Parties`): the partner with the address last connected to (partner record, or the sender IP of a refused request), this multisite with the addresses its own host name resolves to (once per page view, through the transport), without loopback and other reserved addresses (`/etc/hosts` often maps the own host name to 127.0.1.1).

If a message cannot be delivered, the state stays visible on the tab ("Request failed" with the reason). "Send request again" sends a new request. If this side has already allowed the partner, the new request tells the partner so. "Check connection" (`GET /ping`, signed) asks whether the partner accepts requests of this multisite, and updates the state.

## Scopes

Permissions of a partner, per direction (`Config::SCOPES`, `Pairing\Scopes`):

| Scope | Allows the partner to | Used by |
| --- | --- | --- |
| `inventory:read` | read the inventory of this multisite | `GET /inventory` ([inventory.md](inventory.md)) |
| `partners:read` | read the list of the other partner multisites of this multisite, with their IP addresses | `GET /partners` ([inventory.md](inventory.md#partner-list)). Tells the partner about third networks |
| `views:read` | read the dashboard views of the Multisite Manager here, to take them over | `GET /views` ([views.md](views.md)) |
| `site:export` | have websites of this multisite exported to it (clone, pull) | not offered yet: comes with the export endpoints of the clone; granted by an older version, it is dropped |

`site:import` follows once the direction of a clone (pull or push) is decided.

* **Asking:** with the knock (preselected: `Config::DEFAULT_REQUESTED_SCOPES`, all scopes; untick what is not needed). "Send request again" asks for the same scopes as last time.
* **Granting:** with the confirmation, only scopes the partner asked for.
* **Changing:** for a partner allowed here, "Change permissions" sets any known scopes, also more than asked for. The change applies here at once; the partner learns it with a signed `POST /pair/status` (`accepted`, same request ID, new scopes). If the partner cannot be reached, it shows outdated scopes until "Check connection", whose answer carries the current scopes.
* **Unknown scopes** (newer partner, manipulated input) are dropped wherever scopes are read: request, answer, form, stored record.
* **Checking:** the `permission_callback` of every route for partners calls `Pairing\PartnerAuthenticator::authorize($request, $scope, $endpoint)` (through `PairingEndpoints::authorizePartner()`) before the callback reads or changes anything: sender address, signature with the stored partner key, nonce, partner allowed here, scope granted. Refusals: `unknown_sender` (401), `not_accepted` (403), `missing_scope` (403). `ping` needs no scope.
* **Not in WordPress roles:** scopes are stored per partner; there is no WordPress user and no capability behind them.

## Blocking

An emergency brake per partner (`Pairing\PartnerControl::block()`, button "Block").

* **Effect here, at once:** every request of the partner is refused with `blocked` (403), checked after its signature, so only the partner itself learns it. Knocks are refused before the back-check, so a blocked partner makes this side send nothing. This side sends the partner nothing but the block and unblock messages: request, confirm, permissions, check connection and remove are refused.
* **States and scopes are kept** and apply again after "Unblock".
* **The partner is told** with a signed `POST /pair/status` (`blocked`, no request id needed). It shows "Blocked by the partner". If the message is lost, its next knock or ping learns it (`blocked`).
* **Unblocking** sends the state again: `accepted` with the scopes, `pending`, `rejected`, or `none` if the partner never asked. A message from a partner that blocked this side is accepted without a matching request id, because knocks during the block change the own id.
* **Remove** is refused while blocked: removing would end the block, and the partner could knock again as a new one. A blocked record is kept even without any other state.

## Key change

Without a new pairing (`Pairing\PartnerControl::rotateKey()`, button "Change key").

1. A new key pair; the previous one is kept, encrypted the same way, for 30 days (`Config::KEY_ROTATION_GRACE`, `KeyStore::rotate()`).
2. Every partner whose key is known here is marked `key_pending`. Requests to it are signed with the **previous** key until it confirmed the new one, so the connection does not break.
3. `POST /key` to each partner: signed with the previous key; the body carries the new key and a **proof**: a signature with the new key over `RRZE-MSM-NETWORK-KEY-1`, sender, receiver, new key, timestamp and nonce of this request (`Protocol::keyProof()`). The receiver checks the request with the stored key and the proof with the new key, then stores the new key.
4. With the answer `ok`, the mark is removed. When no partner is left, the previous key is deleted.

* **Partners not reached** (unreachable, blocked) keep the mark; "Send new key" repeats it. A knock to such a partner is refused here (`key_update_pending`), because the partner would refuse the new key in it (`key_mismatch`).
* **Lost answer:** the receiver keeps the partner's previous key for 30 days, but accepts it **only** at `POST /key`; there a repetition with the already stored key is answered with `ok`. For all other requests the old key is invalid at once.
* **One change at a time:** a second change is refused while partners are still open.
* **After 30 days** the previous key is ignored; partners still open must pair again.
* **Limit:** whoever has the old key can change it the same way. A key change is for routine changes; for a stolen key, block or remove the partners and pair again. If the key is unreadable (changed `AUTH_KEY`), there is no old key to sign with: create a new key and pair again.

## States

Per partner (`Pairing\PartnerStore`, network option `rrze_msm_network_partners`), changed only under the network-wide lock:

| Field | Values | Meaning |
| --- | --- | --- |
| `inbound` | `none`, `pending`, `accepted`, `rejected` | may the partner call this multisite (decided here) |
| `outbound` | `none`, `requested`, `accepted`, `rejected`, `failed` | may this multisite call the partner (decided there) |
| `inbound_scopes_requested`, `inbound_scopes` | scope lists | asked for by the partner; granted here (empty unless `inbound` is `accepted`) |
| `outbound_scopes_requested`, `outbound_scopes` | scope lists | asked for at the partner; granted by the partner as last reported (empty unless `outbound` is `accepted`) |
| `inbound_requested_at`, `inbound_address`, `inbound_decided_at`, `inbound_decided_by` | | request of the partner received when, from where; allowed or rejected here when, by which super admin (user ID) |
| `outbound_requested_at`, `outbound_requested_by`, `outbound_decided_at` | | own request sent when, by which super admin (user ID; since format 5, 0.1.6-1); when the partner's decision arrived (counter request or status; not changed by later scope changes) |

| `blocked`, `blocked_at`, `blocked_by` | | blocked here, since, by |
| `key_pending` | | partner has not confirmed the new own key |
| `previous_public_key`, `previous_key_until` | | partner's key before its last key change, only for repeating it |

The `outbound` state can also be `blocked` (the partner blocked this multisite).

The partner table shows these times in both columns, with the login of the super admin for decisions and requests of this side (`Admin\PartnerDates`; a deleted user by its ID). Who decided at the partner is not sent (decision of the user, 22.12.2026: no personal data of admins to other multisites). Records before format 5 show no requesting admin and no decision time of the partner until the next request.

Records of format 1 (before 0.1.0-6) get empty scope lists: existing pairings keep working for `ping`, without scopes, until scopes are granted.

"Remove" deletes the partner here only; the partner is not informed and keeps its entry. Then:

* requests of the removed partner fail with `unknown_sender`;
* a new pairing is possible from both sides.

## REST routes

Main site only, and only if the network function is on **and** at least one address range is allowed (`Rest\RestRoutes::register()`, `ConnectionPolicy::canConnect()`). Otherwise the routes are not registered at all and do not appear in the REST index. No WordPress login and no capabilities are involved. Access is checked in the `permission_callback` of each route (`Rest\RestRoutes`):

| Route | `permission_callback` checks |
| --- | --- |
| `POST /pair` | requests per address, sender address (signature: with the key in the body, in the callback, because the sender is not known yet) |
| `GET /pair/outgoing/<id>` | sender address |
| `POST /pair/status` | sender address, signature with the stored partner key, nonce, not blocked |
| `GET /ping` | as status, plus partner allowed here |
| `POST /key` | as status; within 30 days after the partner's key change also its previous key |
| `GET /inventory` | as ping, plus the scope `inventory:read` |
| `GET /partners` | as ping, plus the scope `partners:read` |
| `GET /views` | as ping, plus the scope `views:read` |
| later endpoints | as ping, plus the scope |

* **Once per request:** the result is kept per request object. WordPress calls the `permission_callback` again after the callback, for the `Allow` header (`rest_send_allow_header()`); a second check would find the nonce used and log a false replay.
* **Error format:** a refusal in the `permission_callback` is a `WP_Error`; `RestRoutes::protocolError()` (filter `rest_request_after_callbacks`) turns it back into the protocol format below, only for the routes of this plugin.
* **Callbacks** refuse with 403 if they are called without a passed check.

Answers carry `Cache-Control: no-store, private`.

| Route | Signed | Purpose |
| --- | --- | --- |
| `POST /pair` | with the key in the body | knock, counter request |
| `GET /pair/outgoing/<id>` | no (TLS) | back-check of an own open request |
| `POST /pair/status` | with the stored partner key | decision about a request of this multisite, changed scopes |
| `GET /ping` | with the stored partner key | test; only for partners allowed here; answers with the scopes granted |
| `POST /key` | with the stored partner key (repetition: its previous key) | key change of the partner, with proof of the new key |
| `GET /inventory` | with the stored partner key | summary of the inventory ([inventory.md](inventory.md)) |
| `GET /partners` | with the stored partner key | other partner multisites with name, address, IP ([inventory.md](inventory.md#partner-list)) |
| `GET /views` | with the stored partner key | saved dashboard views of the MSM ([views.md](views.md)) |

Errors are JSON `{"protocol": 1, "error": "<code>"}` with HTTP 400, 401, 403, 404, 409, 413, 429 or 503. The codes are deliberately short; the reason is logged on the receiving side.

## Outgoing requests

Every outgoing request goes through `Network\HttpClient`:

1. The network function must be on.
2. The host is resolved (A and AAAA). Every resolved address must be in the allowed ranges.
3. The connection is pinned to the checked address with `CURLOPT_RESOLVE` (`Network\WordPressTransport`, action `http_api_curl`, before cURL connects):
   - If WordPress would not use cURL (no cURL, or cURL without SSL, same test as the Requests library), the request is not made (`no_curl`).
   - If the pin cannot be set in the hook (other URL, option refused), the URL of the handle is emptied, so cURL fails before connecting.
   - If the hook did not run at all, the answer is discarded (`pin_failed`).
4. Redirects are not followed. TLS is verified. Timeout is `Config::HTTP_TIMEOUT`. Answers are limited to `Config::MAX_RESPONSE_BYTES`.
5. User-Agent by the RRZE crawler rules: `FAU-RRZE-MSM-Network/<version> (+<Plugin URI>;mailto:webmaster@fau.de)` (`Config::USER_AGENT_NAME`, `Config::USER_AGENT_CONTACT`). It is a self-disclosure only; incoming requests are never authorized by it.

`wp_safe_remote_request()` is not used, because it refuses private addresses, which multisites inside an institution usually have. The allowed ranges take its place.

A knock waits while the partner checks back at this multisite. The own server therefore needs a free PHP worker during the knock.

## Logging

Everything goes through the MSM logger to rrze-log (field `plugin = rrze-msm-network`). Requests and decisions go to the **info** channel through `audit()`, always, independent of the logging options of the MSM. Failures go to **warning**.

| Channel | Message (`RRZE-MSM-Network: …`) | When |
| --- | --- | --- |
| info | `Signing key generated` | own key created |
| info | `Pairing request sent` | knock or counter request delivered (with scopes) |
| info | `Pairing request received` | knock of a partner stored (with scopes, fingerprint) |
| info | `Pairing request confirmed`, `Pairing request rejected by admin` | decision of a super admin here (with granted scopes) |
| info | `Pairing decision received` | decision of the partner (accepted or rejected, with scopes) |
| info | `Partner scopes changed` | previous and new scopes |
| info | `Partner removed` | |
| info | `Partner request` | ping of a partner answered |
| info | `Connection checked` | own ping accepted by the partner |
| warning | `Pairing request failed` | own knock not delivered or refused (with reason) |
| warning | `Pairing request refused` | knock of someone else refused (with reason; at most a few entries per address and hour) |
| warning | `Partner request refused` | status, ping and later endpoints refused (e.g. `unknown_sender`, `missing_scope`, `busy`) |
| warning | `Partner action failed` | action of a super admin failed (action, result, reason), e.g. partner unreachable, network function off, lock busy |
| warning | `Partner not informed of rejection` | rejection stored here, but not delivered |
| info | `Partner blocked`, `Partner unblocked` | block set or lifted here |
| info | `Signing key changed` | own key changed (old and new fingerprint, number of partners) |
| info | `New key delivered`, `Previous signing key deleted` | partner confirmed the new key; no partner left |
| info | `Partner key changed` | key change of a partner received (old and new fingerprint) |
| warning | `Key delivery failed` | new key not delivered to a partner (reason) |
| error | `Key changed, partners could not be marked` | key changed, but the partner list could not be saved; partners must pair again |

No secret key, no signatures. Not logged: requests to status, ping and the back-check from outside the allowed ranges (noise from scanners; knocks from outside are logged, limited per address).

## REST API restrictions (RRZE Settings)

`rrze-settings` blocks the REST API for requests without login if the restriction is on, except for namespaces in its exception list and for addresses in its allowed networks (`RestAPI\API::restAccess()` on `rest_pre_dispatch`). The routes of this plugin are called by servers without login, so on both sides of a pairing `rrze-msm-network/v1` must be in the exception list (or the partner servers in the allowed networks). Otherwise the partner answers HTTP 403 with a text instead of JSON; the tab then names this as the likely reason. An exception for the namespace does not weaken the protection of these routes: they check address, signature and pairing themselves.

RRZE Settings offers no interface to add such an exception: its filter `rrze_rest_api_public_endpoints` only offers exact routes for approval, and a declared route then needs this approval even while the restriction is off; `rrze_rest_api_approved_public_endpoints` serves RRZE Private Site. Writing its option directly would bypass its validation. So this plugin never changes RRZE Settings. Instead the tab "Network" shows a warning while connections are possible (switched on, at least one range) and RRZE Settings is active (`RRZE\Settings\RestAPI\API` exists), its restriction is on and no entry under "Allowed Namespaces and Routes" covers `/rrze-msm-network/v1` (`Network\RrzeSettingsRest`, same matching as `API::isRestwhite()`). The warning names the line to add and links to the REST API page of RRZE Settings (`Admin\RestRestrictionNotice`). IP exceptions of RRZE Settings are not evaluated; if all partners are allowed there, the warning can be ignored.

## Not tested in WordPress

The standalone tests (`security.php`, `pairing.php`) run the protocol between simulated multisites. Not covered:

* WordPress REST routing and headers
* the WordPress HTTP API with cURL pinning and TLS
* real DNS
* proxies in front of the servers
* plugins that restrict the REST API for visitors without login
* concurrent requests
