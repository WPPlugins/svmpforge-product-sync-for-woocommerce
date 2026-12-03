# REST API Specification (`svmp/v1`)

- **Version:** 0.2-draft
- **Date:** 2026-10-16
- **Status:** Proposed. Awaiting owner approval (Gate G5).
- **Binding source:** `docs/architecture/canonical-spec.md` **v1.2**. Names, IDs, statuses, error codes, retry rules and security parameters come from there. Where this document needs something the spec does not settle, it is marked **[P]**. Issues raised against spec v1.0 are resolved in v1.2; see [§13](#13-issues-found-in-canonical-spec-resolved).
- **What changed in 0.2:** signing canonical string per spec §9.2 (route + sorted query on its own line) with new test vectors; signed responses and `Cache-Control: no-store`; X25519 pairing (`/node/pair`, `/hub/pair/complete`, re-adopt); intake results return `gpid`/`gvids`; batch byte limits and 413 split; two-phase `/node/apply`; new `/node/apply-batch`, Hub-pulled `GET /node/export` (+ `/node/export/assign`), keyset `/node/digest` with `stock_seq`, full `/node/product/{id}/snapshot`; `X-Svmp-Load`; error codes E1006–E1008, E2008–E2010, E3003, E3106, E3401, E5004, E5005; site-level auth errors hold the whole lane; optional per-site gzip request compression; admin APIs for relationships, per-destination rules and effective-rule resolution, jobs with ETag progress, lanes and presets, destination health, reconciliation results, notifications; the two-way proposed-change flow.
- **Related:** `data-model.md`, `hooks-and-filters.md`, `security.md`.

**Verification labels** (same as the spec): **[V]** verified against an official WordPress/WooCommerce source (URLs in §14), **[K]** working knowledge, re-verify in Phase 3, **[P]** our proposal.

---

## Contents

1. [Conventions](#1-conventions)
2. [Authentication schemes](#2-authentication-schemes)
3. [Request and response signing (Hub ↔ Node)](#3-request-and-response-signing-hub--node)
4. [API versioning and plugin compatibility](#4-api-versioning-and-plugin-compatibility)
5. [Node endpoints (Hub → Node, signed)](#5-node-endpoints-hub--node-signed)
6. [Hub endpoints (Node → Hub, signed)](#6-hub-endpoints-node--hub-signed)
7. [Admin endpoints (cookie + nonce)](#7-admin-endpoints-cookie--nonce)
8. [Status codes and retry classification](#8-status-codes-and-retry-classification)
9. [Rate limits and load hints](#9-rate-limits-and-load-hints)
10. [Why not WooCommerce webhooks](#10-why-not-woocommerce-webhooks)
11. [Outbound notifications](#11-outbound-notifications)
12. [Route registration checklist](#12-route-registration-checklist)
13. [Issues found in canonical spec (resolved)](#13-issues-found-in-canonical-spec-resolved)
14. [Sources](#14-sources)

---

## 1. Conventions

### 1.1 Base URL and routes

| Item | Value |
|---|---|
| Namespace | `svmp/v1` (spec §1) |
| Pretty permalinks | `https://{site}/wp-json/svmp/v1/{route}` [V: REST API handbook] |
| Plain permalinks | `https://{site}/?rest_route=/svmp/v1/{route}` [K]. The Hub stores the discovered REST base per site at pairing (`svmp_sites.rest_base`) and never assumes `/wp-json/`. The **signed route is identical** for both forms (spec §9.2). |
| Route groups | `node/*` (only when the Node role is enabled), `hub/*` (only when the Hub role is enabled), `admin/*` (always; individual admin routes are role-specific, see the "Role" column) [P] |
| Transport | HTTPS required for `node/*` and `hub/*`. Plain HTTP only with `SVMP_DEV_ALLOW_HTTP` **and** `wp_get_environment_type() === 'local'` (spec §9.6). |

A request to a route of a role that is not enabled returns WordPress' standard `404 rest_no_route` [K].

### 1.2 Formats

| Item | Rule |
|---|---|
| Content type | `application/json; charset=utf-8`. CSV export is the only exception (§7.13). |
| Encoding | UTF-8, `JSON_UNESCAPED_SLASHES \| JSON_UNESCAPED_UNICODE` on the sender; the receiver hashes the **raw** bytes it received. |
| Timestamps | RFC 3339, UTC, second precision, `Z` suffix. Receivers accept fractional seconds and offsets and normalise to UTC. |
| IDs | Spec §4 formats: `site_` + 8 base32; `gp_`/`gv_`/`gm_`/`gt_`/`ga_`/`evt_`/`dlv_`/`rul_`/`cfl_`/`rel_`/`job_` + 26-char ULID. Validated per prefix (§12). Local WordPress IDs are integers ≥ 1. |
| Money | Strings normalised with `wc_format_decimal()` (spec §9.6). Never floats. |
| Stock | Integers, or `null` when not managed. Deltas are signed integers; `stock_seq` is an unsigned integer assigned by the Hub. |
| Unknown fields | Ignored in the envelope (forward compatibility, §4); rejected (`400`, `SVMP-E3101`) inside `fields` when not sync-eligible. |
| Excluded fields | **Omitted** from apply payloads. Absent never means empty (spec §16). |
| Max body (checked before the signature, cheap `413`) | `POST /hub/events` **1 MB** (spec §6.1); `POST /node/apply-batch` **2 MB** (spec §17.3); other signed routes 2 MiB; admin 512 KiB [P]. Limits apply to the bytes as transmitted. |
| Request compression (optional, negotiated per site) | Each side advertises `"compression": ["gzip"]` in the pairing payload and every heartbeat/health response; when both do, the Hub stores `{"gzip": true}` in `svmp_sites.settings` and senders may send `Content-Encoding: gzip` on `POST /hub/events`, `/node/apply-batch` and `/node/apply`. The **signature covers the compressed bytes as sent** (`sha256(body)` over the raw request body), so verification happens before decompression. Receivers decompress with `gzdecode()` into a capped buffer (max 8 × the body limit; larger → `413`, zip-bomb guard) [P]. Without negotiation, or for any `GET`, bodies are uncompressed. A single event larger than **1 MB after gzip** is refused with **SVMP-E3106** (spec §11). |

### 1.3 Error envelope

All errors use the WordPress REST error shape (`code`, `message`, `data.status`) [K] with plugin fields inside `data`:

```json
{
  "code": "svmp_e2001",
  "message": "Signature verification failed.",
  "data": {
    "status": 401,
    "svmp_code": "SVMP-E2001",
    "retryable": false,
    "request_id": "req_01JAB3P5W0Y2A4C6E8G0J2L4N6",
    "details": {}
  }
}
```

| Field | Rule |
|---|---|
| `code` | `svmp_e` + 4 digits for catalogued errors; `svmp_` + snake case for admin-only validation errors (e.g. `svmp_rules_stale_base`) [P]. |
| `data.svmp_code` | The spec code. **Retry classification uses this first, HTTP status second** (spec §7). |
| `data.retryable` | Sender's hint; the caller's table (§8) wins. |
| `data.request_id` | `req_` + ULID, also `X-Svmp-Request-Id`. |
| `data.details` | Structured; never secrets, headers or stack traces (security.md §8). |
| `message` | Translatable on admin routes; English and generic for auth failures on signed routes. |

### 1.4 Pagination, sorting, filtering (admin list endpoints)

| Parameter / header | Rule |
|---|---|
| `per_page` | 1–100, default 25 [V] |
| `cursor` | **Default for large collections** (deliveries, events, job items, logs, audit): opaque keyset cursor; responses return `next_cursor`. No `OFFSET` scans (spec §17.3; data-model §12.4). |
| `page` | Accepted only on small collections (sites, relationships, rules versions, jobs); WordPress `X-WP-Total` / `X-WP-TotalPages` headers [V]. |
| Totals on large collections | Never `COUNT(*)` on request. Totals come from persisted counters (job targets, metrics) or a cached capped count (≤ 100,000; `X-Svmp-Total-Capped: 1`) [P]. |
| `orderby`, `order` | Enum per endpoint; mapped to fixed column names. |
| Array filters | Repeated or comma-separated (`status=needs_admin,retry_scheduled`). |
| `search` | ≤ 100 chars: SKU, product name, `gpid`, `event_id`, `delivery_id`. |
| Date range | `after`, `before` (RFC 3339). Max 400 days. |

### 1.5 Idempotency

| Endpoint class | Mechanism |
|---|---|
| `POST /node/apply`, each item of `/node/apply-batch` | Inbox dedupe on (`event_id`, `phase`) (spec §5.3 rule 4d). A repeat returns the **stored** result with `X-Svmp-Replayed: 1` (per item: `"replayed": true`). A request still in progress returns `503` **SVMP-E1006** (temporary). Same `event_id` with a different body hash → `409 SVMP-E3002`. |
| `POST /hub/events` | Unique `event_id` on the Hub; a repeat returns `duplicate{gpid}`. |
| `GET /node/export`, `POST /node/export/assign` | `(job_id, mode, page_seq)`: a repeated `page_seq` returns the same page (data-model §5.6); assignments are idempotent per `local_id`. |
| `POST /hub/heartbeat`, `GET` routes | Naturally idempotent. |
| Pair / rotate | Keyed by `pair_id` / `rotation_id`. |
| Admin mutations | `Idempotency-Key` header (≤ 64 chars), stored per user for 24 h with the response. Required for bulk actions and job creation [P]. |

### 1.6 Common headers

| Header | Direction | When | Purpose |
|---|---|---|---|
| `X-Svmp-Request-Id` | response | always | Correlation |
| `X-Svmp-Plugin-Version`, `X-Svmp-Schema` | both | signed routes | Version and highest envelope `schema` understood (§4) |
| `X-Svmp-Server-Time` | response | signed routes; always on E2002 | Skew diagnostics |
| `X-Svmp-Response-Signature` | response | every signed route | §3.6 (spec §9.2) |
| `Cache-Control: no-store, private` | response | **every signed route**, pairing-code responses, exports | Spec §9.2: no proxy or CDN may cache signed traffic |
| `X-Svmp-Load` | response | every Node response to a signed request | `q=…; t=…; m=…[; l=…]` (spec §18.4, §9.2 below) |
| `Retry-After` | response | `429`, `503` | Seconds; the Hub caps it at 3600 (spec §7) |
| `X-Svmp-Replayed` | response | `/node/apply` repeats | `1` when the stored result is returned |
| `ETag` / `If-None-Match` | both | `GET admin/jobs`, `GET admin/jobs/{id}/progress` | `304` when unchanged (spec §19) |

---

## 2. Authentication schemes

| Scheme | Used by | How | Capability |
|---|---|---|---|
| **S — Signed** | `node/*`, `hub/*` (except `POST /node/pair`) | HMAC-SHA256 headers (spec §9.2, §3 below). No WordPress user is logged in; the request runs as user `0` (spec §6.6). The `permission_callback` **is** the signature verifier. | n/a (site identity) |
| **P — Pairing MAC** | `POST /node/pair` only | No session key exists yet. The body carries `HMAC(code_key, transcript)`; the response carries the Node's MAC (spec §9.1, §5.1). | n/a |
| **C — Cookie + nonce** | `admin/*` | Logged-in cookie plus `X-WP-Nonce` (`wp_rest`) via `@wordpress/api-fetch` [V]. Every route's `permission_callback` calls `current_user_can( <cap> )` [V]. | per endpoint |

Capability abbreviations used in §7 (spec §9.6): **V** `svmp_view`, **O** `svmp_operate`, **X** `svmp_resolve_conflicts`, **R** `svmp_manage_rules`, **C** `svmp_manage_connections`, **A** `svmp_view_audit`.

### 2.1 Why not Application Passwords

Application Passwords authenticate a user for HTTP Basic auth, and a request runs **with that user's full capabilities** [V]. We do not use them (or WooCommerce consumer keys, spec §9.6) for sync because of privilege (a leak exposes all REST routes), no replay protection, no body integrity, hosts stripping `Authorization` [K], and no per-site rotation. Admins may still use Application Passwords to script our `admin/*` routes; the same capability checks apply [K].

---

## 3. Request and response signing (Hub ↔ Node)

### 3.1 Request headers (spec §9.2)

| Header | Format | Rule |
|---|---|---|
| `X-Svmp-Site` | `site_xxxxxxxx` | **Hub → Node:** the Node's own `site_id`. **Node → Hub:** the sender's `site_id`. |
| `X-Svmp-Key-Id` | `k_` + ULID [P] | Identifies the secret (rotation grace). |
| `X-Svmp-Timestamp` | RFC 3339 UTC | ±300 s skew (spec §9.2). |
| `X-Svmp-Nonce` | 32 lowercase hex chars (128-bit) | Kept 900 s (spec §9.3). |
| `X-Svmp-Signature` | base64 (standard, padded) of 32 raw bytes | §3.2. |

### 3.2 Canonical string

Spec §9.2:

```
METHOD \n REST_ROUTE \n canonical_query \n timestamp \n nonce \n hex(sha256(body))
```

| Element | Exact definition |
|---|---|
| `secret` | The 32 **raw** bytes of the per-site secret. |
| `METHOD` | Upper-case HTTP method. |
| `REST_ROUTE` | The route under `/wp-json`, as returned by `WP_REST_Request::get_route()`, e.g. `/svmp/v1/node/apply`. Same for pretty and plain permalinks. |
| `canonical_query` | All query parameters except `rest_route`; keys and values RFC 3986-encoded (`rawurlencode`), sorted by key then value, joined with `&`. **Empty string** when there is no query (the line is still present). |
| `timestamp`, `nonce` | Exact header strings. |
| `hex(sha256(body))` | Lower-case hex SHA-256 of the raw body bytes. Empty body → `e3b0c442…b855`. |
| Separator | One LF (`0x0A`) between the six elements; no trailing LF. |
| Comparison | `hash_equals()` (spec §9.2). |

### 3.3 Test vectors

Computed with Python `hmac`/`hashlib`; use as Phase 4 unit-test fixtures.

```
secret (base64)   AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=   (bytes 0x00..0x1f)
timestamp         2026-10-16T14:31:20Z
nonce             6b1f0c9a2d4e8f7031a5c6d7e8f90a1b
```

**POST without query**

```
body (127 bytes)  {"delivery_id":"dlv_01JAB3K9Q7M2V5X8Z0C4D6F8GH","event":{"event_id":"evt_01JAB3K2N4P6R8T0V2X4Z6B8CD","type":"product.updated"}}
sha256(body)      425f9a37c6f6b428e28f12400b495e4043ba3f67c6a997a0e14f9c2bf1ebe6d8

canonical string (6 LF-separated lines; line 3 is empty):
POST
/svmp/v1/node/apply

2026-10-16T14:31:20Z
6b1f0c9a2d4e8f7031a5c6d7e8f90a1b
425f9a37c6f6b428e28f12400b495e4043ba3f67c6a997a0e14f9c2bf1ebe6d8

X-Svmp-Signature  rqZO7ZlJQxoryk2VgKrUtgIjZWVOgNzIhal6lg2F+2g=
```

**GET with query** (`?per_page=500&cursor=eyJpZCI6NTUyMX0` → sorted)

```
GET
/svmp/v1/node/digest
cursor=eyJpZCI6NTUyMX0&per_page=500
2026-10-16T14:31:20Z
6b1f0c9a2d4e8f7031a5c6d7e8f90a1b
e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855

X-Svmp-Signature  MwTb6Q99RmrIwB+LWziL0VMnOPkMR+ZCC9YAyqGv4Gw=
```

**Response signature** (§3.6) for status `200`, request nonce as above:

```
body (103 bytes)  {"delivery_id":"dlv_01JAB3K9Q7M2V5X8Z0C4D6F8GH","status":"applied","local_id":5521,"applied_version":4}
sha256(body)      b6efd533b13c680685dacd26617bef728c2cb0a5dd6da90ff7ab23eeab0be46e

string:
6b1f0c9a2d4e8f7031a5c6d7e8f90a1b
200
b6efd533b13c680685dacd26617bef728c2cb0a5dd6da90ff7ab23eeab0be46e

X-Svmp-Response-Signature  nFANS1cLXi6RA23E85bkaijldHPedvcYYLLYg7Yqt8k=
```

### 3.4 Pseudocode

**Sender**

```
function sign_request(site, key, method, route, query, body_bytes):
    ts    = utc_now().format("Y-m-d\TH:i:s\Z")
    nonce = bin2hex(random_bytes(16))
    data  = method + "\n" + route + "\n" + canonical_query(query) + "\n" + ts + "\n" + nonce + "\n" + sha256_hex(body_bytes)
    sig   = base64_encode(hash_hmac("sha256", data, key.raw_secret, binary=true))
    remember(nonce)                      # needed to verify the response signature
    return headers { X-Svmp-Site, X-Svmp-Key-Id, X-Svmp-Timestamp: ts, X-Svmp-Nonce: nonce,
                     X-Svmp-Signature: sig, X-Svmp-Plugin-Version, X-Svmp-Schema,
                     Content-Type: "application/json; charset=utf-8" }
    # Transport: wp_safe_remote_post/get, explicit timeout, redirection = 0 (§3.7).
```

**Receiver** (`permission_callback` of every signed route)

```
function verify_signed_request(request):
    if strlen(request.raw_body) > max_body(route):       return 413                     # cheap first
    if any header missing or malformed:                    return E2001 (401)
    if own_identity_state == 'repair':                     return E2009 (401, unsigned) # key check failed
    site = lookup_site(h.X-Svmp-Site)                      # Hub: svmp_sites; Node: own site_id
    if not site:                                           return E2004 (401)
    if site.status == disabled:                            return E2007 (403)
    key = site.keys[h.X-Svmp-Key-Id]
    if not key or key.revoked or grace_expired(key, 600s): return E2003 (401)
    if abs(now - parse(h.X-Svmp-Timestamp)) > 300s:        return E2002 (401, X-Svmp-Server-Time)
    data = METHOD\nget_route()\ncanonical_query(params minus rest_route)\nTS\nNONCE\nsha256_hex(raw_body)
    if not hash_equals(base64(hmac(key.raw_secret, data)), h.X-Svmp-Signature):
                                                           return E2001 (401)
    # Recorded only AFTER a valid signature, so forged traffic cannot fill the store.
    if not nonce_store.add(sha256(site_id|nonce), ttl=900s):  # wp_cache_add, then svmp_nonces INSERT IGNORE
                                                           return E2005 (401)
    if hub and request_host_or_fingerprint_mismatch(site): return E2008 (403)          # spec §9.5
    rate_limiter.consume("site:"+site_id) or               return E1004 (429, Retry-After)
    touch_last_contact(site)                               # any signed request = heartbeat (spec §7)
    request.set_param('_svmp_site', site.site_id)
    return true
```

Errors raised **before** authentication succeeds (413, E2001–E2005, E2009) are unsigned by necessity; the caller treats an unsigned 2xx as E2001 (§3.6).

### 3.5 Clock skew and replay

| Concern | Rule |
|---|---|
| Skew window | ±300 s; `SVMP-E2002` (admin fix). `X-Svmp-Server-Time` is returned; the Hub shows measured skew on the site card and in Site Health. |
| Skew self-check | Heartbeat responses include `server_time`; the Node warns at > 60 s and raises an admin notice at > 180 s [P]. |
| Nonce store | Fast path `wp_cache_add()` (atomic with a persistent object cache) [K]; authority `svmp_nonces` with unique `nonce_hash` and `INSERT IGNORE` (spec §9.3). |
| TTL | 900 s (spec §9.3). |
| Business replay | Even if the nonce store were lost, applies and intake are idempotent on `event_id`, snapshots are version-gated, and stock deltas are guarded by the inbox (spec §5.3). |

### 3.6 Response signing (spec §9.2)

Every response of a signed route carries:

```
X-Svmp-Response-Signature = base64( HMAC-SHA256( secret,
        REQUEST_NONCE + "\n" + HTTP_STATUS + "\n" + hex(sha256(RESPONSE_BODY)) ) )
```

- Binding to the request nonce prevents substituting a response from another request; the status is signed so a proxy cannot turn a `200` into a `503` or vice versa.
- The responder signs with the key it used to verify the request (also during rotation grace).
- The caller verifies before using **any** field of the body. A `2xx` with a missing or wrong response signature is treated as `SVMP-E2001`: temporary for the first 3 occurrences on a lane (to absorb a misconfigured proxy), permanent after that (lane `held`, reason `auth`) [P].
- Signed routes always send `Cache-Control: no-store, private` (spec §9.2) and never `ETag`/`Last-Modified`.
- **As implemented (0.14.0-beta.5):** every route of the `svmp/v1` namespace also sends `X-LiteSpeed-Cache-Control: no-cache`, calls LiteSpeed Cache's `litespeed_control_set_nocache` and defines `DONOTCACHEPAGE` (`rest_pre_dispatch`), because page caches that cache REST answers (LiteSpeed Cache's *Cache REST API*, on by default) replayed signed answers, which then failed verification. Signed `GET`/`HEAD` requests add the query parameter `_svmp_nc` (12 random hex characters, inside the canonical query string of §3.2; routes ignore it), so no cache can match an earlier answer. Whitespace, NUL and a UTF-8 byte-order mark that a theme or plugin prints around the JSON are stripped before decoding; when the signature fails on the raw body the caller verifies the stripped body before giving up. The two E2001 messages name the cause: *The answer was not signed* (no signature header: something else answered) and *The answer did not arrive as it was sent* (the bytes changed on the way).

### 3.7 Outbound HTTP rules

| Rule | Value |
|---|---|
| Function | `wp_safe_remote_post()` / `wp_safe_remote_get()` (`reject_unsafe_urls`, `wp_http_validate_url()`) [V]. The Hub's parallel lane requests use cURL's multi interface directly (0.14.0-beta.5, background-processing §9.5) after the same URL checks; `pre_http_request` and `http_api_curl` still apply. |
| Timeout | `/node/apply` 30 s, media phase 60 s; `/node/apply-batch` 45 s, media phase 60 s (0.14.0-beta.5; before 20 s and 30 s; the Node's own budget is 20 s, spec §18.4, and the rest covers WordPress starting, a queue at the web server and the answer); `/node/export` 30 s (Node budget 20 s); `/hub/events` 15 s; heartbeat 5 s; digest 20 s; pair/rotate 15 s; media download 30 s (spec §6.5). WordPress' default is 5 s [V]. |
| Redirects | `redirection => 0` (spec §6.5). A 3xx from a peer is `SVMP-E1003`. |
| Response size | `limit_response_size` = 8 MiB (signed; 2 MiB before 0.14.0-beta.5), 10 MB (media) [V]. A body that reaches the limit is refused as `svmp_response_too_large`, never used cut off. |
| Request bodies | JSON with `JSON_HEX_TAG`, `JSON_HEX_AMP`, `JSON_HEX_APOS`, `JSON_HEX_QUOT` (0.14.0-beta.5): `<`, `>`, `&`, `'` and `"` inside strings travel as `\u` escapes, so firewall rules that scan raw request bodies for HTML or SQL do not take product descriptions for an attack. Decoders read the same values. |
| TLS | `sslverify => true`, never configurable off. |
| User-Agent | `SvmpforgeProductSync/{version}; {home_url}` |
| Private hosts | Refused unless `SVMP_ALLOW_PRIVATE_HOSTS` (spec §9.6). Media downloads are DNS-pinned to the resolved public IP (spec §6.5). |

---

## 4. API versioning and plugin compatibility

### 4.1 Three independent version numbers

| Version | Where | Changes when |
|---|---|---|
| REST namespace | `svmp/v1` | Breaking change to route shapes or the signing algorithm; `v2` would be served alongside `v1` for ≥ 1 major release. |
| Envelope `schema` | `event.schema` (spec §5.2), `X-Svmp-Schema` | Envelope or field semantics change. Integer from `1`. |
| Plugin version | `X-Svmp-Plugin-Version`, heartbeat | Every release (semver). |

### 4.2 Compatibility rules (spec §12)

1. The Hub accepts the current schema S and S-1 and supports Nodes one minor plugin version older (spec §12).
2. Additive changes don't bump `schema`. A new sync-eligible field is sent only to Nodes whose heartbeat `capabilities.fields` lists it, so older Nodes never see E3101 for it [P].
3. Upgrade order: Hub first, then Nodes; "Pause all" is available (spec §12).
4. A Node that is too old receives `SVMP-E5003` and its lane is held (spec §12): refused at pairing with `426`; after a Hub upgrade the lane goes `held` (`node_outdated`), heartbeats still accepted.
5. A Node receiving a newer schema than it supports → `422 SVMP-E5003`.
6. The Hub receiving an unsupported `schema` → per-event `rejected{SVMP-E5003}`; the Node keeps the row (`rejected`).

---

## 5. Node endpoints (Hub → Node, signed)

All routes: auth **S** (pair: **P**), role **Node**. Every response carries `X-Svmp-Response-Signature`, `X-Svmp-Load` and `Cache-Control: no-store, private`.

| Method | Route | Purpose | Spec |
|---|---|---|---|
| POST | `/node/pair` | Pairing step 2–3 (X25519) | §9.1 |
| POST | `/node/apply` | Apply one event, phase `fields` or `media` | §6.5 |
| POST | `/node/apply-batch` | Apply ≤ 25 items (bulk, reconcile) | §17.3, §18.4 |
| GET | `/node/digest` | Keyset digest (reconcile, job verify) | §7, §17.3 |
| GET | `/node/product/{id}/snapshot` | Full snapshot for self-healing and comparison | §5.3 rule 1 |
| GET | `/node/export` | Hub-pulled discovery (`mode=ids`), link candidates (`mode=link`), snapshot and variation-page export for jobs | §17.3 |
| POST | `/node/export/assign` | Store GPIDs/GVIDs assigned to discovered source items | §4, §17.3 |
| GET | `/node/health` | Signed probe | §7 |
| POST | `/node/rotate-key` | Hub-initiated rotation | §9.1 |

### 5.1 `POST /svmp/v1/node/pair` and the pairing flow

Spec §9.1. Sequence:

```
Node admin                Node                                  Hub                        Hub admin
    | generate code -->   | svmp_pairing: code_hash, eph X25519   |                            |
    | <-- code (once) --  |   key pair (private encrypted), TTL 15 min                         |
    |                     |                                       | <-- URL + code ----------- |
    |                     | <-- POST /node/pair (hub_pub, hub_nonce, hub_mac) --               |
    |                     | verify hub_mac; derive secret          |                            |
    |                     | -- 200 (node_pub, node_nonce, node_mac) -->                         |
    |                     |                                        | verify node_mac; derive    |
    |                     | -- POST /hub/pair/complete (signed with the new secret) -->         |
    |                     | <-- 200 (signed response) ------------ | both keys active           |
```

**Keys** [P] (spec §9.1 fixes X25519 + HKDF-SHA256 bound to both `site_id`s):

```
code_key = HKDF-SHA256(ikm = code_bytes, salt = "svmp/v1 pair", info = "code-key", len = 32)
           # = the "hash(code)" the Node stores in svmp_pairing.code_hash
T1       = "svmp/v1/pair/1" \n pair_id \n mode \n hub_site_id \n node_site_id_or_empty \n
           hub_host \n node_host \n b64(hub_public_key) \n b64(hub_nonce)
hub_mac  = HMAC-SHA256(code_key, T1)
T2       = T1 \n final_node_site_id \n b64(node_public_key) \n b64(node_nonce)
node_mac = HMAC-SHA256(code_key, T2)
shared   = X25519(own_private, peer_public)                     # sodium_crypto_scalarmult [V: sodium_compat]
secret   = HKDF-SHA256(ikm = shared, salt = hub_nonce || node_nonce,
                       info = "svmp/v1 site-secret" \n hub_site_id \n final_node_site_id \n key_id \n hex(sha256(T2)),
                       len = 32)
```

The code never travels on the wire, and the code alone is not enough to compute `secret` (an X25519 private key is needed).

**Request**

```json
{
  "pair_id": "pr_01JAB3Q0000000000000000000",
  "mode": "new",
  "site_id": "site_04k2m9qa",
  "key_id": "k_01JAB3Q1000000000000000000",
  "hub": {
    "site_id": "site_hub2q7xa", "url": "https://hub.example.com", "rest_base": "https://hub.example.com/wp-json/",
    "name": "Svmpforge Hub", "plugin_version": "1.0.0", "schema_min": 1, "schema_max": 1
  },
  "hub_public_key": "base64(32 bytes)",
  "hub_nonce": "base64(32 bytes)",
  "hub_mac": "base64(32 bytes)"
}
```

| Field | Rule |
|---|---|
| `pair_id`, `key_id` | `pr_` / `k_` ULIDs |
| `mode` | `new` (Hub assigns `site_id`) or `re_adopt` (spec §9.1 step 7: `site_id` is `null`; the Node keeps and returns its existing `site_id`) |
| `hub.url`, `hub.rest_base` | `https`, ≤ 2048, `wp_http_validate_url` |
| `hub_public_key`, `hub_nonce`, `hub_mac` | base64 → exactly 32 bytes |

**Node checks:** one `active` row in `svmp_pairing` not expired, `attempts < 5`; `mode` matches the mode chosen when the code was generated; `hub.url` host equals `expected_hub_host` if one was pinned; `hash_equals(hub_mac, HMAC(code_key, T1))` (a failure increments `attempts`); for `new`, the Node is not already paired (`409 svmp_already_paired`).

**Response `200`** (no session key yet: authenticated by `node_mac`; `Cache-Control: no-store`)

```json
{
  "pair_id": "pr_01JAB3Q0000000000000000000",
  "site_id": "site_04k2m9qa",
  "node_public_key": "base64(32 bytes)",
  "node_nonce": "base64(32 bytes)",
  "node_mac": "base64(32 bytes)",
  "node": {
    "url": "https://store-eu.example.com", "rest_base": "https://store-eu.example.com/wp-json/",
    "name": "Northwind EU", "plugin_version": "1.0.0", "schema_min": 1, "schema_max": 1,
    "wp_version": "7.0.1", "wc_version": "11.1.0", "php_version": "8.3.12",
    "install_id": "inst_01JAB…", "home_url_hash": "sha256 hex",
    "currency": "EUR", "weight_unit": "kg", "dimension_unit": "cm",
    "product_count": 1840, "variation_count": 6210,
    "capabilities": { "fields": ["gtin"], "product_types": ["simple","variable","grouped","external"] },
    "linked_products": 0
  }
}
```

**Then:** the Node stores the derived secret in `svmp_pairing.pending_secret_enc` (`pending_confirm`), wipes the ephemeral private key, and schedules an immediate async call to `POST /hub/pair/complete` (§6.3). Pending secrets are discarded after 10 minutes without confirmation.

| Status | Code | When |
|---|---|---|
| 200 | — | Pending confirmation |
| 400 | `SVMP-E3101` / `E3102` | Schema invalid |
| 401 | `SVMP-E2001` | `hub_mac` invalid (counts as a failed attempt) |
| 409 | `svmp_already_paired` | `mode = new` on a paired Node |
| 409 | `SVMP-E2008` | `re_adopt`: the Node's fingerprint is `suspect` (resolve "Suspected copy" first) |
| 410 | `svmp_code_expired` | No active code, expired, used, or 5 failed attempts |
| 426 | `SVMP-E5003` | Schema ranges do not overlap |
| 429 | `SVMP-E1004` | > 10 attempts/hour per IP |

**Re-adopt** (Hub disaster recovery, spec §9.1 step 7, CS-09): the Node admin generates a code with "Allow re-adoption by a restored Hub". The Node keeps its `site_id`, `_svmp_*` meta and local map; old credentials are replaced only on `pair/complete`. The Hub creates or updates the `svmp_sites` row with the Node's `site_id` (refused if another active site holds it), sets `link_method = re_adopt` and immediately queues a full-digest `reconcile` job to rebuild `svmp_map` and `svmp_product_state` (the source's snapshots are re-fetched).

### 5.2 `POST /svmp/v1/node/apply`

Spec §6.5. Applies one event to this Node in two phases. Used for realtime (priority 0) deliveries.

**Request (`phase: "fields"`)**

```json
{
  "delivery_id": "dlv_01JAB3K9Q7M2V5X8Z0C4D6F8GH",
  "attempt": 1,
  "phase": "fields",
  "mode": "normal",
  "rules_version": 12,
  "event": {
    "event_id": "evt_01JAB3K2N4P6R8T0V2X4Z6B8CD", "type": "product.updated", "schema": 1,
    "emitting_site": "site_01abcdef", "source_site": "site_01abcdef", "source_id": 10233,
    "gpid": "gp_01JAB3J9X1Y2Z3A4B5C6D7E8F9", "gvid": null,
    "version": 4, "base_version": 3, "occurred_at": "2026-10-16T14:31:20Z",
    "actor": { "type": "user", "id": 12, "order_id": null },
    "full": false,
    "fields": { "regular_price": "49.00" },
    "variations": [],
    "stock": null
  },
  "target_local_id": 5521,
  "refs": {
    "parent_local_id": null,
    "terms": { "gt_01JAB…": 87 },
    "attributes": { "ga_01JAB…": 3 },
    "media": { "gm_01JAB…": 9912 },
    "products": { "gp_01JAC…": 5530 },
    "variations": { "gv_01JAB…": 5522 }
  },
  "directives": {
    "create_status": "draft",
    "deletion_policy": "draft",
    "inventory_model": "shared",
    "local_edit_policy": "protect_excluded_only",
    "incoming_fields": [],
    "excluded_fields": ["short_description"],
    "has_media": true
  }
}
```

| Field | Rule |
|---|---|
| `phase` | `fields` (this section) or `media` (below) |
| `mode` | `normal`, `reconcile`, `resync`, `initial_sync`, `link` (Link phase: store identity meta for a matched existing product, no field writes), `resolve` (conflict resolution or a two-way proposal applied **on the source**, §6.5) |
| `event.fields` | Only fields that changed after this destination's applied version, pass its effective rules, and changed at or after the field's `included_since` for this relationship (spec §5.3 rule 1, §16 "Enforcement data": lagging deliveries never back-fill a re-included field). `full: true` = full eligible set (no applied version, reconcile, resync). Excluded fields are absent and never cleared. ≤ 1.5 MiB. |
| `event.meta_deleted` | Array of allow-listed meta keys deleted at the source. The Node deletes exactly these keys. A meta key absent from `fields` is never deleted (spec §16). |
| `event.stock` | Stock events: `{ "target": "gv_…", "delta": -2, "set": null, "stock_seq": 119, "base_stock_seq": 118, "reason": "order" }`. For `stock.set` the Node applies `set + Σ applied deltas with stock_seq > base_stock_seq` (spec §5.3 rule 3). Product snapshots never carry `stock_quantity` except on create/initial link. |
| `target_local_id`, `refs` | Resolved by the Hub from `svmp_map` / `svmp_term_map` (spec §4). If `target_local_id` is set, the post must exist and carry the same `_svmp_gpid`, else `409 SVMP-E3002`. A missing term/attribute ref → `E3204`/`E3201`. |
| `event.emitting_site` | Must not equal this Node's `site_id` unless `mode = resolve` (spec §5.3 rule 4c). |
| `directives.local_edit_policy`, `incoming_fields`, `excluded_fields` | The relationship's local edit policy, its two-way incoming fields (`[]` for one-way) and the fields the effective rules do not send after create. The Node stores them on the copy (`_svmp_edit_policy`, `_svmp_incoming_fields`, `_svmp_excluded_fields`) and uses them to classify later local saves (sync-modes-and-field-rules §3.2). Under `allow_and_keep`, fields in `_svmp_modified_fields` are not written (`fields_kept_local` in the response). Every other field the payload carries, and every excluded field, leaves `_svmp_modified_fields`. [P] |
| `directives.deletion_policy`, `restore_status` | Lifecycle events (woocommerce-product-mapping §8). `restore_status` is the source's status, sent with `product.restored` only when `status` is synced to this store. [P] |
| `directives.reset_local_edits` | "Reset to source" (delivery reason `reset`, `full: true`): the Node forgets `_svmp_modified_fields` and writes every field that differs, and the version gate accepts the version the copy already holds. [P] |

**Processing (normative):** inbox insert (`processing`; a duplicate in progress → 503 E1006) → validate → `ApplyContext::run()` (no user switch, spec §6.6) → version gate (`version > _svmp_version`, else `skipped_stale`) → exclusion check → map via `refs` → per-field hash compare against `_svmp_hash` (unchanged fields skipped: no write, no save hooks) → WC CRUD `save()` → inbox `done` → respond. Stock deltas: `wc_update_product_stock()` and inbox insert in **one transaction**; a delta whose `stock_seq` the Node already passed, or older than inbox retention, → `409 SVMP-E3401` (spec §5.3 rule 3).

**Response `200`**

```json
{
  "delivery_id": "dlv_01JAB3K9Q7M2V5X8Z0C4D6F8GH",
  "event_id": "evt_01JAB3K2N4P6R8T0V2X4Z6B8CD",
  "phase": "fields",
  "status": "applied",
  "local_id": 5521,
  "applied_version": 4,
  "applied_stock_seq": 118,
  "local_hash": "sha256 hex",
  "fields_written": ["regular_price"],
  "fields_skipped_unchanged": [],
  "fields_kept_local": [],
  "modified_fields": [],
  "variations": [ { "gvid": "gv_01JAB…", "local_id": 5522, "status": "applied" } ],
  "warnings": [],
  "media_pending": 2
}
```

`status` ∈ `applied | skipped_stale | skipped_excluded | failed`. With `mode = resolve`, the response adds `"emitted_event_id"` and `"new_version"`: the source applied the value and emitted v+1 through its outbox (spec §8, §15).

A field is also skipped as unchanged when its value equals the copy's own current value (`_svmp_local_hashes`, the hashes of the copy's values taken after each apply). This makes the version that returns from a two-way proposal a no-op on the copy that proposed it (§6.5). `modified_fields` lists the copy's local edits that remain after the apply; the Hub stores them in `svmp_map.modified_fields` and sets `copy_state` (`in_sync`, `drift` or `modified`, sync-modes-and-field-rules §3.3). [P]

With `mode = resolve` the Node writes only fields that may come back from a copy (not identity, structure, term, media, attribute, linked-product or derived fields; the same list limits `incoming_fields`, §7.7). It skips the version gate and records the save as a normal source change outside `ApplyContext`, so v+1 carries `emitting_site` = the source. [P]

**Request (`phase: "media"`)**, sent when `media_pending > 0`, using the lane's media slot share (spec §18.3):

```json
{
  "delivery_id": "dlv_…", "attempt": 1, "phase": "media", "event_id": "evt_…", "gpid": "gp_…",
  "target_local_id": 5521,
  "media": [ { "gmid": "gm_01JAB…", "src": "https://cdn.store-us.example.com/img/ls01.jpg", "sha256": "…",
               "alt": "Linen shirt", "role": "main", "position": 0, "variation_gvid": null } ],
  "source_media_hosts": ["store-us.example.com", "cdn.store-us.example.com"]
}
```

Media rules (spec §6.5): host must be the source's registered host or an approved media host; `wp_safe_remote_get`, 30 s, no redirects, DNS-pinned, `Accept: <mime>, image/*;q=0.8, */*;q=0.5` and `Cache-Control: no-transform`; `wp_check_filetype_and_ext` jpg/jpeg/png/gif/webp/avif; 10 MB; a `Content-Length` (without content coding) must match the bytes received; the sha256 must match, or the file must be a complete image of an allowed type (a CDN or optimizer re-compressed it: kept, item `note: "served_differently"`); otherwise E4101 with the reason (a web page instead of the image, or a cut-off download); `media_handle_sideload`; dedupe by `_svmp_sha256`. Response `status` ∈ `applied | partial | failed`, with `media: [ { "gmid", "status": "applied|reused|failed", "local_id", "svmp_code", "note" } ]`. `partial` → delivery `partial`, retried while the media error is temporary (E4101).

**Status mapping**

| HTTP | Body `svmp_code` | Hub delivery status |
|---|---|---|
| 200 `applied` (fields) | — | `pending` with `phase = media` if media pending, else `succeeded` |
| 200 `applied` / `partial` (media) | — / E41xx | `succeeded` / `partial` |
| 200 `skipped_stale` | — | `skipped_stale` |
| 200 `skipped_excluded` | — | `excluded` |
| 400 | E3101, E3102 | `needs_admin` |
| 401 / 403 | E2001, E2002, E2003, E2004, E2007, E2008, E2009 | **Whole lane `held`** (reason `auth`); items are not dead-lettered one by one and drain automatically once the connection is fixed (spec §7) |
| 403 | E2006 | `needs_admin` (single item) |
| 404 | E3301 | `retry_scheduled` while the parent's delivery to this site is not final, else `needs_admin` (spec §7) |
| 409 | E3001, E3002, E3003 | `needs_admin` |
| 409 | E3401 | `needs_admin`, manual replay disabled, stock reconcile triggered (spec §5.3 rule 3) |
| 413 | — | `needs_admin` (single apply cannot be split) |
| 422 | E3103–E3105, E3201, E3204, E5003 | `needs_admin` (E5003 also holds the lane, spec §12) |
| 423 | `svmp_node_paused` [P] | `held` (not counted as an attempt) |
| 429 | E1004 / E1007 + `Retry-After` | `retry_scheduled`; lane decreases capacity (E1007) |
| 500 | E5002 | `needs_admin` (classified by code, spec §7) |
| 503 | E1006 / E5001 / E1007 | `retry_scheduled` |

### 5.3 `POST /svmp/v1/node/apply-batch`

Spec §17.3, §18.4, §18.5. Bulk and reconcile deliveries (priority 5 and 9). Each item is an independent, idempotent apply.

**Limits:** ≤ 25 items **and** ≤ 2 MB body; variations count towards a 200-object cap per batch (spec §17.3). Over a limit → `413`; the Hub halves the batch and retries (an item alone over 2 MB goes `needs_admin`).

**Request**

```json
{
  "batch_id": "bat_01JAB4…",
  "phase": "fields",
  "job_id": "job_01JAB3Z…",
  "budget": { "time_ms": 20000, "memory_pct": 75 },
  "directives": { "create_status": "draft", "deletion_policy": "draft", "inventory_model": "shared" },
  "items": [
    { "delivery_id": "dlv_…", "attempt": 1, "mode": "initial_sync",
      "event": { "event_id": "evt_…", "type": "product.updated", "gpid": "gp_…", "version": 3, "full": true,
                 "fields": { "…": "…" }, "variations": [ { "gvid": "gv_…", "version": 2, "fields": { "…": "…" } } ],
                 "stock": { "target": "gp_…", "set": 17, "stock_seq": 0, "reason": "unknown" } },
      "target_local_id": 0, "refs": { "terms": {}, "attributes": {}, "media": {} },
      "item_directives": {} }
  ]
}
```

`budget` is a hint; the Node clamps it to its own limits (filter `svmp_apply_batch_budget`, default 20 s and 75 % of `memory_limit`, spec §18.4).

**Node behaviour:** `wp_defer_term_counting( true )` for the batch with one recount at the end; variable price sync deferred to once per parent; unchanged fields skipped; `wp_cache_flush_runtime()` between items where available [K]; product transients cleared once per product (spec §18.5). Before each item the Node checks the time and memory budget; when exceeded it stops and returns the processed subset — **never a timeout**.

**Response `200`** (always 200 when authenticated and parseable)

```json
{
  "batch_id": "bat_01JAB4…",
  "incomplete": true,
  "processed": 18,
  "elapsed_ms": 20110,
  "results": [
    { "delivery_id": "dlv_…", "event_id": "evt_…", "status": "applied", "local_id": 7701, "applied_version": 3,
      "variations": [ { "gvid": "gv_…", "local_id": 7702 } ], "media_pending": 3, "replayed": false },
    { "delivery_id": "dlv_…", "status": "failed", "svmp_code": "SVMP-E3001", "message": "SKU exists but is not linked" },
    { "delivery_id": "dlv_…", "status": "not_processed", "svmp_code": "SVMP-E1008" }
  ]
}
```

Per-item outcomes map exactly like §5.2. `not_processed` items (E1008, temporary) return to `pending` without consuming an attempt; the lane treats `incomplete: true` as a capacity-decrease signal (spec §18.4). The batch request itself is one `svmp_attempts` row (data-model §4.4).

**As implemented (0.14.0-beta.5):**
- The budget is also capped by the time PHP lets the request run: the Node asks for 120 s (`set_time_limit`, where allowed) and `ignore_user_abort(true)` before the work of a signed request, and keeps a quarter of the limit (at least 5 s) for the answer.
- An exception or error of any kind while one item is saved (another plugin's save hook, WooCommerce) fails that item only: `failed`, `SVMP-E5002`, message *The store could not save it: …*; its inbox claim is released so a retry applies it. The rest of the batch goes on.
- WooCommerce's SKU lock for REST creates (`wc_product_pre_lock_on_sku`) is off while Product Sync applies (it refused SKUs that a trashed product still holds and threw a plain `Exception` that ended the request); the applier's own SKU check runs as before.
- Variable parents are synced once at the end of the batch (`WC_Product_Variable::sync()` after the last variation), not after each variation.
- In the media phase each image result is `applied`, `reused`, `failed` or `not_processed` (the batch's time ended before it started). The Hub sends a delivery with `not_processed` images again at once without using an attempt when that request copied at least one; an item refused as a whole (`svmp_code`, no `media[]`) follows its code's retry class (E3301, E1006 and holds are temporary).
- A `skipped_stale` result carries `local_id` and `applied_version`; a Hub without a map row for that copy records it (`in_sync`), so variations and images can follow.
- A create whose earlier attempt saved the product and then stopped is found by its `_svmp_gpid` (role `copy`) and finished, instead of a second product or E3002.

**Batch-level failures (0.14.0-beta.5).** A `413` halves the batch. A timeout, or an answer with status ≥ 400 that the plugin did not send (no response signature, no `svmp_code`) and that is not an overload status (429, 502, 503, 504, 508, 520–524), returns every item to `pending` without using an attempt and sets the lane's batch to `min(batch, ⌊n/2⌋)`: a product that a firewall rule blocks or that breaks the store's PHP ends up alone and only it uses attempts. A refused connection, a redirect, an overload answer or an error envelope of the plugin fails every item as for a single request.

Media for batch items is applied with `phase: "media"` batches (same endpoint, `items[].media`), in the separate media phase of the job (spec §17.3 step 4).

### 5.4 `GET /svmp/v1/node/digest`

Spec §7, §17.3 step 6. Keyset-paged digest of linked objects, read from `svmp_local_map` + primed meta (data-model §12.4).

| Query param | Rule |
|---|---|
| `cursor` | Opaque (base64url of `{"id":<last local_id>}`); absent for the first page. Spec §7's `?page=` is this cursor; numeric page offsets are not supported. |
| `per_page` | 50–1000, default 500 |
| `role` | `source` \| `copy` \| `all` (default `all`) |
| `include_variations` | `0`/`1` (default `1`) |
| `job_id` | Optional: limit to the scope of a job's filter (stored by the Node in `svmp_export_cursors` from `/node/export`) |
| `gpids` | Optional, ≤ 200 comma-separated GPIDs: return exactly these products (with their variations) instead of a page; used for the source side of a stock comparison [P] |
| `drift` | `0`/`1` (default `0`): compute `drift_fields` for copies. It loads each product, so pages are capped at 100 [P] |

**Response `200`**

```json
{
  "items": [
    { "gpid": "gp_01JAB…", "local_id": 5521, "kind": "product", "role": "copy",
      "version": 4, "hash": "9f2c…", "manage_stock": true, "stock": 17, "stock_seq": 118,
      "stock_status": "instock", "modified_fields": ["description"], "drift_fields": ["regular_price"],
      "variations": [ { "gvid": "gv_…", "local_id": 5522, "version": 2, "hash": "…", "stock": 4, "stock_seq": 77 } ] }
  ],
  "next_cursor": "eyJpZCI6NTUyMX0",
  "generated_at": "2026-10-16T02:00:04Z"
}
```

`drift_fields` lists source-controlled fields whose local value differs from the last applied value (one-way drift, spec §15); the Hub stores them in `svmp_map.drift_fields`. `modified_fields` (local edits recorded by the change hooks, cheap to read) is reported for every copy, with or without `drift=1` [P]. `drift_fields` includes them, plus edits made outside WooCommerce CRUD since the last apply. `stock_pending` is `true` while the store's outbox still holds an unsent stock change of that object: its quantity is then ahead of the Hub's `stock_seq`, so the Hub never sends a stock reconcile for it (a `stock.set` read from that quantity would apply the unsent delta twice once it arrives) [P]. The Hub merge-joins pages with `svmp_map` (`site_local` index). Mismatches create `reconcile` deliveries or a stock reconcile (`stock.set` with the latest `stock_seq`) (spec §7). Max 2 concurrent digest requests per Node.

### 5.5 `GET /svmp/v1/node/product/{id}/snapshot`

Spec §5.3 rule 1 (self-healing). `{id}` is the local product ID on this Node.

| Param | Rule |
|---|---|
| `id` (path) | `\d+`; must be a `product` with `_svmp_gpid`, else `404 svmp_product_not_linked` |
| `include` | `variations`, `media_meta` (comma list; default both) |
| `variation_cursor` | Page variations when the response would exceed 2 MiB |
| `gpid` | Optional. The GPID the Hub assigned. Used only when the product has no `_svmp_gpid` yet but a product event for it is `sending` or `sent` in the outbox: the Hub can ask for the stock baseline before the Node has processed the push response. Otherwise ignored. |

**Response `200`**

```json
{
  "gpid": "gp_…", "local_id": 10233, "role": "source", "type": "variable", "version": 4,
  "fields": { "…": "full eligible field set" },
  "field_hashes": { "regular_price": "…", "description": "…" },
  "stock": { "managed": true, "quantity": 17, "stock_seq": 118 },
  "variations": [ { "gvid": "gv_…", "local_id": 10234, "version": 2, "fields": {}, "field_hashes": {} } ],
  "variations_next_cursor": null,
  "media": [ { "gmid": "gm_…", "src": "https://…", "sha256": "…" } ]
}
```

Used when the Hub's merged state disagrees with an event's `field_hashes`, a field is missing, for product comparison (§7.5) and conflict review. The Hub replaces `svmp_product_state` for that GPID and clears `needs_snapshot`. It is also the source of a new copy's stock baseline (`directives.stock_quantity`, `stock_baseline_seq`): when that snapshot cannot be read for a stock-managed product, the create waits (E5005, temporary) rather than starting the copy without stock. Rate: 5 req/s per Node.

### 5.6 `GET /svmp/v1/node/export` (+ `POST /svmp/v1/node/export/assign`)

Spec §17.3 phases Discover, Link and Transfer. Export is **Hub-pulled** (spec §17.3): the Hub's job worker reads the Node page by page with signed `GET` requests (the query is part of the signature, §3.2); the Node never pushes bulk data.

| Why pull | Detail |
|---|---|
| Works without a Node runner | Spec §18.1: Nodes without server cron are driven by inbound Hub requests. A push design would depend on the Node's Action Scheduler during a 100k-product job. |
| One place for backpressure | The Hub owns lanes, AIMD and token buckets (spec §18.4), reads the source's `X-Svmp-Load`, and **stops pulling while about 2 × concurrency × batch items are open for any destination of the job** (spec §17.3; data-model §4.3.3). |
| Checkpoints commit on the Hub | The Hub advances `svmp_jobs.source_cursor` only after a page is durably ingested; the Node's `svmp_export_cursors` row makes retries of the same page idempotent. |
| No intake bursts | Bulk does not compete with realtime events on `/hub/events`. |

**Query parameters**

| Param | Rule |
|---|---|
| `job_id` | required, `job_` ULID |
| `mode` | `ids` (discover) \| `link` (link candidates) \| `snapshots` (default) \| `variations` |
| `cursor` | Opaque keyset cursor (base64url of `{"id":<last local_id>}`); absent on the first page. Never an offset. |
| `page_seq` | integer ≥ 1; a repeated `page_seq` returns the same page (idempotent retry) |
| `filter` | base64url JSON of the job filter, required when `page_seq = 1` for a mode; afterwards `filter_hash` (sha256 hex) is sent instead and must match (`409 svmp_export_filter_mismatch`) |
| `parent` | `mode=variations` only: local ID of the large parent |
| `limit` | `ids`/`link`: fixed 500. `snapshots`: ≤ 25 products and ≤ 200 objects (variations count). `variations`: 100. |

Example: `GET /svmp/v1/node/export?cursor=eyJpZCI6MjA0ODF9&filter_hash=9c1e…&job_id=job_01JAB3Z…&mode=snapshots&page_seq=42`.

| `mode` | Runs on | Returns (`items[]`) |
|---|---|---|
| `ids` | source | Pages of 500, keyset on post ID, ID-only reads (spec §17.3 step 1): `{ local_id, type, status, sku, gtin, variation_count, eligible, skip_reason }`. `skip_reason` ∈ `type`, `filter`, `excluded`, `too_large` (E3106). The Hub records `discovered`, `eligible`, `skipped_by_reason` and assigns GPIDs/GVIDs. |
| `link` | destination | Link candidates in pages of 500: unlinked products and variations `{ local_id, type, sku, gtin, parent_local_id }`. The Hub matches by exact trimmed SKU within the same type, then GTIN; variations within their linked parent; ambiguous → "Needs review" (spec §4, §17.3 step 2). Confirmed links are written to the destination as `mode = "link"` items of `/node/apply-batch` (identity meta only, no field writes). |
| `snapshots` | source | Batches of ≤ 25 products / ≤ 200 objects of full snapshots: `{ event_id, local_id, gpid, type, version, fields, field_hashes, variations[], stock{quantity, stock_seq}, media[] }`. The Node assigns each item an `evt_` ULID (spec §4). A parent with **more than 200 variations is returned alone**, with `variations_paged: true` and no variations. |
| `variations` | source | The variations of one large parent in pages of 100 (`parent` param), each page a separate export event. The Hub queues each page as its own delivery behind the parent (same ordering key) so pages are applied **in order after the parent** (data-model §4.3.2). |

**Response `200`**

```json
{ "job_id": "job_…", "mode": "snapshots", "page_seq": 42, "items": [ … ], "next_cursor": "eyJpZCI6MjA1MDZ9",
  "done": false, "incomplete": false, "counts": { "served": 25, "objects": 141 } }
```

`incomplete: true` means the Node hit its time budget (20 s) and returned fewer items; the next request continues from `next_cursor`. An item over 1 MB after gzip is not returned; it is listed in `skipped: [ { local_id, svmp_code: "SVMP-E3106" } ]` and the product is excluded with a reason (spec §11).

**`POST /node/export/assign`** body `{ "job_id", "assignments": [ { "local_id": 20480, "gpid": "gp_…", "gvids": { "20481": "gv_…" } } ] }` (≤ 500 entries): GPIDs/GVIDs the Hub assigned to discovered source items. The Node stores `_svmp_gpid` inside `ApplyContext` (no event is emitted) and in `svmp_local_map`. Idempotent; response `{ "stored": 500, "conflicts": [ { "local_id", "existing_gpid" } ] }` (a conflict means the product already carries another GPID → `E3002`, sent to link review).

**As implemented [P]:**
- `snapshots` items also carry `variations_paged`. The Hub assigns GPIDs and GVIDs and sends them back with one `export/assign` per page.
- The first export of a product records `_svmp_version = 1` and its field hashes, so later saves are diffed against what the Hub received.
- `link` candidates are products and variations without `_svmp_gpid`. Variations are not linked by the Hub: a variation arriving for a linked parent adopts the existing variation with the same SKU.
- Link writes are `/node/apply-batch` items `{ "mode": "link", "link": { "local_id", "gid", "source_site", "source_id" } }`, answered `{ "status": "linked" }`.
- **0.14.0-beta.5:** `link` candidates are every product that is not trashed (variations follow their parent), each with the `gpid` and `role` it carries (empty when unlinked). The Hub links unlinked products and, by the same SKU rules, products whose ID it does not know for that store (left from before a reset or from another Hub) or that the store only reported as its own (`role = source` in the Hub map) while the store is the source of no relationship (`JobRunner::relinkable()`). Copies the Hub knows, and products of a store that sends its products elsewhere, are not relinked. Such a link carries `"from_gid"`: the store accepts a link over an existing ID only when `from_gid` names it (else E3002), drops the old identity on the product and its variations (sync meta, copy edits, `svmp_local_map`, unsent outbox rows) and adopts the variations by SKU again; the Hub then retires its map and state rows of that ID for the store (`IdentityMap::retire()`).
- **0.14.0-beta.5:** a request with `page_seq = 1` and `filter` while the stored `page_seq` is higher starts the walk over (a retried or restarted job), instead of `409 svmp_export_page_gap`. A restarted initial sync whose links were checkpointed goes through Link again.
- Copies created by a job take their stock baseline from the snapshot's quantity (stored on the export event), not from an extra snapshot request.

**Hub ingestion** (one transaction per page): each snapshot item becomes an `svmp_events` row with `origin = export` (idempotent on `event_id`), replaces `svmp_product_state` if `version` ≥ the stored one, and creates one `priority = 5` delivery per job target with `INSERT IGNORE` on `UNIQUE (job_id, site_id, gpid)`. Then `source_cursor` advances. Realtime changes during the job flow normally with higher versions; stale bulk items become `skipped_stale` (spec §17.3 step 5).

| Status | Code | When |
|---|---|---|
| 409 | `svmp_export_filter_mismatch` | Different filter for the same `job_id` |
| 409 | `svmp_export_page_gap` | `page_seq` is neither the stored one nor stored + 1 |
| 410 | `svmp_export_cancelled` | Job cancelled on this Node |
| 429 / 503 | E1007 | Source overloaded; the Hub backs off (job becomes `failed` with E5005 only after the job timeout) |

### 5.7 `GET /svmp/v1/node/health`

Signed probe (circuit breaker, "Test connection", pairing wizard).

```json
{
  "site_id": "site_04k2m9qa", "server_time": "2026-10-16T14:31:21Z",
  "plugin_version": "1.0.0", "schema_min": 1, "schema_max": 1,
  "wp_version": "7.0.1", "wc_version": "11.1.0", "php_version": "8.3.12",
  "identity_state": "ok", "key_check": "ok",
  "action_scheduler": { "pending": 3, "past_due": 0, "runner": "wp-cli|wp-cron|async" },
  "outbox": { "ready": 0, "collecting": 0, "oldest_age_s": 0 },
  "inbox": { "processing": 0, "last_applied_at": "2026-10-16T14:30:02Z" },
  "memory_limit_mb": 256, "max_execution_time_s": 60,
  "receiving_paused": false
}
```

No product data, paths or secrets. Rate: 1 req/s per Node.

### 5.8 `POST /svmp/v1/node/rotate-key`

Hub-initiated rotation (spec §9.1 step 6). Signed with the **current** key.

Request `{ "rotation_id": "rot_<ULID>", "new_key_id": "k_<ULID>", "hub_public_key": "base64", "hub_nonce": "base64" }` → response `{ "rotation_id", "node_public_key", "node_nonce" }` (signed with the current key). The new secret is derived with X25519 + HKDF as in §5.1 (`info` uses `new_key_id`), with the rotation transcript `T = "svmp/v1/rotate/1\n" + rotation_id + "\n" + initiator ("hub"|"node") + "\n" + hub_site_id + "\n" + node_site_id + "\n" + new_key_id + "\n" + b64(hub_public_key) + "\n" + b64(hub_nonce) + "\n" + b64(node_public_key) + "\n" + b64(node_nonce)` in place of T2, and salt `hub_nonce ‖ node_nonce`. No code MAC is needed: the request and the response are both signed with the current key, so neither public key can be replaced in transit. Both sides send with the new key at once and accept the old key for 600 s. `409 svmp_rotation_in_progress` if another rotation started < 10 minutes ago.

---

### 5.9 Console helpers: `GET /svmp/v1/node/catalog`, `POST /svmp/v1/node/copies/unpublish` [P] (0.14.0-beta.1)

- **`GET /node/catalog?filter=<base64url JSON>&terms=1`** (signed): what the Hub's sync wizard shows for a store before any job exists — product counts by type and status, and how a job filter (product types, exclusion conditions, excluded IDs and ranges, skip drafts and private products) splits them: `eligible`, and `skipped` per reason. Counted with one grouped SQL query: each product falls into the first reason that skips it, in the export's order (§5.6), or counts as eligible. No product object is loaded, so it stays fast on catalogues with hundreds of thousands of products. With `terms=1` it also lists the store's categories, tags and brands (bounded) for the wizard's condition pickers. Read-only.
- **`POST /node/copies/unpublish`** (signed, empty body): sent by the Hub while it disconnects a store when the admin chose "set the received products to Draft" (`POST admin/sites/{id}/disconnect` with `products: "draft"`, §7.6). The store answers `202 { scheduled }` at once and switches the copies it received to Draft in the background; its own products are never touched.

### 5.10 `POST /svmp/v1/node/reset` [P] (0.14.0-beta.4)

Signed, empty body; sent by a Hub that resets itself (`POST admin/reset`, §7.18) to every connected store, in parallel, before it deletes its own data. The store resets Product Sync too: every plugin table is emptied and its options, scheduled actions and sync IDs on products, terms and users are removed, exactly as a reset started on the store; products, images and categories stay. It records `svmp_last_reset = { at, by: "hub", hub: <hub URL> }`, which its first-run screen shows. The answer `200 { reset: true }` is still signed with the key the request came with. A website that is a Hub itself only forgets this connection (its node credentials; role → `hub`): its own network is not the caller's to wipe.

## 6. Hub endpoints (Node → Hub, signed)

All routes: auth **S**, role **Hub**, `X-Svmp-Site` = the sending Node. Responses are signed and `no-store`. Rate limit: token bucket per site, 20 req/s, burst 60 (spec §9.6).

### 6.1 `POST /svmp/v1/hub/events`

Spec §6.1–§6.2. Batch from one Node's outbox: **≤ 20 events and ≤ 1 MB**. On `413` the Node splits the batch in half and retries; a single event that still gets `413` is marked `rejected` locally.

**Request**

```json
{
  "batch_id": "bat_01JAB3S0000000000000000000",
  "events": [
    { "event_id": "evt_…", "type": "product.updated", "schema": 1,
      "emitting_site": "site_04k2m9qa", "source_id": 10233, "gpid": null, "gvid": null,
      "version": 1, "base_version": 0, "occurred_at": "2026-10-16T14:31:20Z",
      "actor": { "type": "user", "id": 12, "order_id": null },
      "changed_fields": ["regular_price","images"],
      "fields": { "regular_price": "49.00", "images": [ … ] },
      "field_hashes": { "regular_price": "…", "name": "…", "images": "…" },
      "stock": null },
    { "event_id": "evt_…", "type": "stock.adjusted", "schema": 1, "emitting_site": "site_04k2m9qa",
      "source_id": 5522, "gpid": "gv_…", "occurred_at": "…", "actor": { "type": "order", "id": null, "order_id": 20931 },
      "stock": { "target": "gv_…", "delta": -2, "set": null, "base_stock_seq": 118, "reason": "order" } }
  ]
}
```

| Field | Rule |
|---|---|
| `events` | 1–20 items; > 20 or > 1 MB (transmitted) → `413` |
| Single event size | > 1 MB after gzip → `rejected{SVMP-E3106}`; the Node marks the outbox row `rejected` and excludes the product with reason `too_large` (spec §11). The Node checks this before sending. |
| `events[].emitting_site` | Must equal the authenticated `X-Svmp-Site`, else that event is `rejected{SVMP-E2006}` (spec §5.3 rule 4c) |
| Product events from a store that is **not** the GPID's source | Normally a copy never emits these (spec §5.3 rule 4b) and reports local drift by field name instead (`drift_fields`, §5.4, §6.2). As a **backstop** (stale rule cache, older plugin) the Hub checks relationships: one-way, or fields not in `incoming_fields` → `rejected{SVMP-E2010}` (dropped, logged, copy marked Drift, not dead-lettered; spec §15, §21). Allowed fields of a two-way relationship become a **proposed change** (§6.5). |
| `fields`, `field_hashes` | Changed values only, plus hashes of the source's current state (spec §5.3 rule 1) |
| `meta_deleted` | Allow-listed meta keys deleted at the source, as an explicit marker (spec §16) |
| `actor` | Internal IDs only; never customer data (spec §5.2) |
| `product_type`, `parent_source_id` | Product events carry `product_type`. **Variation** events carry the parent's GPID in `gpid` (null until assigned), their own GVID in `gvid`, and the parent's local ID in `parent_source_id`; the Hub assigns both IDs on first sight (implementation, Phase 5). |
| Stock events | Need no `version`; `stock.target` is the GPID/GVID holding the stock, or null, in which case the Hub resolves it from `source_id`. |

**Response `200`** (always 200 when authenticated and parseable)

```json
{
  "results": [
    { "event_id": "evt_…", "result": "accepted", "gpid": "gp_…", "gvids": { "10234": "gv_…", "10235": "gv_…" } },
    { "event_id": "evt_…", "result": "accepted", "gpid": "gv_…", "stock_seq": 119 },
    { "event_id": "evt_…", "result": "duplicate", "gpid": "gp_…" },
    { "event_id": "evt_…", "result": "rejected", "svmp_code": "SVMP-E2010", "retryable": false,
      "dropped_fields": ["regular_price"], "message": "Field not allowed by relationship rel_…" }
  ],
  "server_time": "2026-10-16T14:31:21Z"
}
```

Variation results carry `gpid` (the parent) and `gvid`; stock results carry `gpid` (the stock target) and `stock_seq`. Deliveries are created only along **active relationships** from the product's source (spec §15); stock events also go to the source when a copy sends them, and nothing is ever routed back to the sender.

Node behaviour: `accepted` / `duplicate` → outbox `sent`; store the returned `gpid` and `gvids` as `_svmp_gpid` inside `ApplyContext` (spec §4). `rejected` with E2010 → `sent` with `result_code = SVMP-E2010` (by design; logged and shown as Drift). Other `rejected` with `retryable:false` → `rejected` (visible in the Node log). `retryable:true` → backoff. Whole-batch `5xx` / `429` / timeout → retry the batch.

Errors: `400` malformed; `401/403` auth; `413` size; `429` rate; `503 E5001`.

### 6.2 `POST /svmp/v1/hub/heartbeat`

Every 60 s (spec §7). Any signed request also counts as contact. When `plugin_version` differs from the version the Hub last recorded for the store (the store was updated), the Hub brings that store's `retry_scheduled` deliveries forward to now (attempts kept) and schedules a dispatch: an update is often the fix for what failed there (0.14.0-beta.3).

```json
{
  "sent_at": "2026-10-16T14:31:20Z",
  "plugin_version": "1.0.0", "schema_min": 1, "schema_max": 1,
  "wp_version": "7.0.1", "wc_version": "11.1.0", "php_version": "8.3.12",
  "install_id": "inst_01JAB…", "home_url_hash": "sha256 hex",
  "outbox": { "ready": 0, "collecting": 0, "rejected": 0, "oldest_age_s": 0 },
  "action_scheduler": { "past_due": 0, "runner": "wp-cron" },
  "receiving_paused": false,
  "drift_fields": [ { "gpid": "gp_…", "fields": ["regular_price"] } ],
  "drift_more": false,
  "capabilities": { "fields": ["gtin"] }
}
```

`drift_fields` reports copies whose drift changed since the last heartbeat (≤ 100 entries; `drift_more: true` means the Hub should read the digest) (spec §15). Response: `{ "server_time", "site_status": "online", "sending_allowed": true, "min_node_version", "rules_version", "advice": [ { "id": "update_plugin", "severity": "warning" } ] }`. Data only, never commands; `advice[].id` is an enum [P]. A fingerprint mismatch returns `403 SVMP-E2008` and marks the site `suspect` (spec §9.5).

### 6.3 `POST /svmp/v1/hub/pair/complete`

Spec §9.1 step 5. Signed (scheme S) with the **new** secret and `key_id`.

Request `{ "pair_id": "pr_…", "confirm": "base64(HMAC-SHA256(secret, \"svmp/v1 pair-confirm\" \\n pair_id \\n hex(sha256(T2))))" }` → response `200 { "site_id", "status": "active", "next_steps": ["initial_link_scan"] }` (signed). Both sides move the secret to `active`. Errors: `401 E2001`, `404 svmp_pairing_unknown` (expired), repeat → `200` (idempotent). If the Node cannot reach the Hub, pairing fails: Node → Hub reachability is required.

### 6.4 `POST /svmp/v1/hub/rotate-key`

Node-initiated rotation; same shape as §5.8 with roles swapped: request `{ "rotation_id", "new_key_id", "node_public_key", "node_nonce" }` → response `{ "rotation_id", "hub_public_key", "hub_nonce" }`. The transcript uses `initiator = "node"`.

### 6.5 Two-way proposed-change flow (spec §15 mode B, §8)

```
Destination B                      Hub                                         Source A
 edit field f (f ∈ incoming_fields) |                                            |
 outbox: product.updated, emitting_site=B, base_version=v                        |
 -- POST /hub/events -------------> | check relationship A→B: two_way, f allowed  |
                                    |   else rejected{E2010} (one-way / not allowed)
                                    | record event origin=proposal                |
                                    | conflict detection (spec §8 window, base_version)
                                    |   conflict → svmp_conflicts, delivery `conflict`
                                    | else delivery to A: reason=proposal,         |
                                    |   POST /node/apply mode=resolve -----------> | save f in ApplyContext,
                                    |                                              | emit v+1 (emitting_site=A)
                                    | <---------------- result {new_version, emitted_event_id}
                                    | <---------------- POST /hub/events (v+1) --- |
 <-- apply v+1 (no-op: hash equal)  | fan out v+1 to every copy incl. B            |
```

- B does not re-emit when applying v+1 (it runs in `ApplyContext`) and v+1's field hash already matches (no-op suppression). A's event is never routed back to A (spec §5.3 rule 4c).
- Stock under shared stock is two-way by nature (deltas) and is not subject to `incoming_fields` (spec §15).
- Product creation on B is routed only along relationships where B is the source (spec §15).

---

### 6.6 Store screens: `hub/products/…` [P] (0.14.0-beta.1)

Signed by a store (Node → Hub). They serve the store's own WooCommerce Products list and product edit screen (ui-specification S28/S29); a store only ever learns about products it is the source of or holds a copy of.

| Method | Path | Body / query | Answer |
|---|---|---|---|
| GET | `/hub/products/status` | `gpids` (≤ 100, comma-separated), `detail` (`0|1`) | `{ products: { gpid: entry }, stores: [ { site_id, name } ] }` |
| POST | `/hub/products/resync` | `{ gpids }` (≤ 100) | `202 { queued }` |
| POST | `/hub/products/unlink` | `{ gpid }` | `200 { unlinked: true }`, or 404 when the caller holds no linked copy |
| GET | `/hub/products/attention` | — | `{ gpids (≤ 500), hub_url }` |

- **status**: for a copy, `{ role: "copy", source: { site_id, name, local_id, edit_url }, version, applied_version, copy_state, drift, last_synced_at, failing: null | { status, code, attempts, max_attempts }, hub_url }`; for the caller's own product, `{ role: "source", version, summary: { copies, in_sync, modified, behind, retrying: [names], failing: [names], pending: [names] }, hub_url }`. With `detail=1` (one product's edit screen) a copy adds `stock` (how stock is kept between its source and this store: `shared`, `source_authoritative` or `independent`) and a source adds `stock` (or `mixed`) and `stores`: every destination with `site_id`, `name`, `key`, `cls` and `attempt` (`[attempts, max]` while retrying) — the same classification as the Hub's product page. `stores` lists the stores the caller sends products to (its outgoing relationships).
- **resync**: a source product goes to every store again (failed deliveries are retried first); a copy gets its own copy again. `queued` counts the stores the current version is now on its way to. Audited as `product.resync` with `from_store`.
- **unlink**: the copy's map row becomes `detached` and its open deliveries are cancelled; the store keeps the product as a normal one (it sets its own `_svmp_role` to `detached` only after this answer). Audited as `copy.unlink`.
- **attention**: the caller's own products failing on another store, its copies whose latest delivery failed (`retry_scheduled`, `needs_admin`, `held`), and its drifted copies.

### 6.7 `POST /svmp/v1/hub/disconnect` [P] (0.14.0-beta.4)

Signed by a store that resets itself (`POST admin/reset`, §7.18), sent before it deletes its keys. The Hub removes the store as when an admin disconnects it (§7.6): its open deliveries are cancelled and audited, its keys are revoked at once, `site.disconnect` is audited with `initiator: "node"`, and `svmp_site_disconnected` fires with `node`. Answer `200 { disconnected: true }`.

## 7. Admin endpoints (cookie + nonce)

All routes: auth **C**, prefix `/svmp/v1/admin/`. Every mutation writes an audit entry with user, IP, before/after (spec §9.6). "Role" = which plugin role registers the route. A failed capability check → `403 rest_forbidden` / `SVMP-E2006`. Mutations that would **overwrite existing destination data** return `409 svmp_confirmation_required` with counts unless the request carries the `confirm_token` from the matching preview (spec §15 "Overwrite warnings") [P].

### 7.1 Dashboard

| Method | Path | Cap | Role | Purpose |
|---|---|---|---|---|
| GET | `admin/dashboard/metrics` | V | Hub, Node (local) | KPIs + chart series from `svmp_metrics_hourly` |
| GET | `admin/dashboard/feed` | V | Hub, Node | Activity feed (cursor) |

**Implemented [P]:** `GET admin/dashboard/metrics?range=24h|7d|14d|30d` returns `kpis` (site counts by health, open deliveries by bucket, `failed` = retrying + needs admin, `awaiting_approval`, `conflicts_open`, `copies_drift`, `products_source`, `copies_total`, `jobs_active`, range sums of `events_received` / `deliveries_succeeded` / `proposals_received`, `success_rate`, and apply-latency average and max — the hourly table stores count/sum/max, so p50/p95 arrive with the load-test phase), `series` (hourly outcome buckets; daily above 72 h) and `by_site` with `buckets_24h` health derived from the hour's outcomes (`ok`, `degraded`, `failing`, `quiet`). `GET admin/dashboard/feed?since=<id>&limit=` returns the latest delivery outcomes with SKU, route and error, keyset on the delivery id. Date-range compare, CSV export and `notifications_unread` are not implemented yet.

`GET admin/dashboard/metrics?range=24h&site_id[]=…&granularity=hour` → `{ "range", "kpis": { "events_received", "deliveries_succeeded", "deliveries_after_retry", "failed": <retry_scheduled + needs_admin>, "needs_admin", "conflicts_open", "pending", "sites_online", "sites_total", "latency_ms": { "p50", "p95" }, "drift_copies" }, "series": [ … ], "by_site": [ { "site_id", "succeeded", "failed", "health": "online", "buckets_24h": [ { "t": "2026-10-16T13:00:00Z", "succeeded": 412, "failed": 1, "health": "ok|degraded|offline" } ] } ], "errors_by_category": [ … ], "notifications_unread": 3 }`. `by_site[].buckets_24h` (24 hourly buckets from `svmp_metrics_hourly`) feeds the per-site health strip (ui-specification.md §13 A10). `notifications_unread` is also returned by the feed, so the UI needs no separate notification poll (A16). "Failed" is only the umbrella count (spec §6.1). The feed is polled every 5 s while visible, 30 s idle, paused when hidden (spec §19 transport rules).

**0.14.0-beta.5:** `kpis.attention` = `needs_admin` + `held` (what waits for a person; items that are only retried on their own are not counted), the number on the console's **Failures** item. `GET admin/dashboard/metrics?badges=1` returns only `{ kpis: { attention, jobs_active, conflicts_open } }` for the menu badges, which every screen polls.

### 7.2 Deliveries (Sync monitor)

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/deliveries` | V | Hub |
| GET | `admin/deliveries/{delivery_id}` | V | Hub |
| POST | `admin/deliveries/{delivery_id}/retry` · `…/cancel` · `…/pause` · `…/resume` | O | Hub |
| POST | `admin/deliveries/bulk` | O | Hub |
| GET | `admin/deliveries/export` (CSV) | V | Hub |
| GET | `admin/bulk-operations/{op_id}` | V | Hub, Node |
| GET/POST | `admin/saved-filters` | V | Hub, Node |
| PUT/DELETE | `admin/saved-filters/{id}` | V (own) / R (shared) | Hub, Node |

`GET admin/deliveries` query: `status[]`, `site_id[]` (destination), `source_site[]`, `relationship_id`, `job_id`, `priority[]` (`0|5|9`), `phase`, `event_type[]`, `gpid`, `error_code[]`, `category[]` (`E1`…`E5`), `attempts_min`, `search`, `after`, `before`, `orderby` (`created_at` default, `updated_at`, `next_attempt_at`), `cursor`, `per_page`.

Item: `{ "delivery_id", "event_id", "event_type", "gpid", "product_name", "sku", "source_site", "site_id", "relationship_id", "job_id", "priority", "phase", "status", "attempts", "max_attempts", "next_attempt_at", "last_error": { "svmp_code", "http_status", "message" }, "version", "stock_seq", "rule_id", "created_at", "updated_at" }`. Detail adds `attempts[]` (including the batch row for batch items), `changed_fields`, `recommended_action` and redacted diagnostics.

**Single actions** (body `{ "reason": "≤ 500" }`):

| Action | Allowed from | Result | Notes |
|---|---|---|---|
| `retry` | `needs_admin`, `retry_scheduled`, `held`, `partial`, `cancelled` | `pending`, attempts reset | Same `event_id`/`delivery_id` (spec §7). **Blocked for E3401** (`409 svmp_retry_blocked_stale_stock`). |
| `cancel` | `pending`, `retry_scheduled`, `held`, `needs_admin`, `paused`, `awaiting_approval`, `conflict` | `cancelled` | Not from `processing` (`409 svmp_invalid_transition`). |
| `pause` | `pending`, `retry_scheduled`, `held` | `paused` | |
| `resume` | `paused` | `pending` | |

**`GET admin/deliveries/export`** — same filters as the list (including `job_id`), CSV with the rules of the logs export (§7.13: ≤ 100,000 rows, streamed, CSV-injection protection, `Cache-Control: no-store`, audited, 3/min per user) (ui-specification.md §13 A9).

**Implemented [P] (Sync queue screen):** `GET admin/queue?tab=all|pend|proc|ok|fail|conf|paus&q=&source=&dest=&event=&ptype=&page=&per_page=&orderby=product|status|attempts|activity&order=asc|desc` returns one page (`items`, `total`, `page`, `pages`, `counts` per tab) of the changes that are still open plus those that ended in the last 24 hours. Tabs: `pend` = `pending`, `held`, `awaiting_approval`; `proc` = `processing`; `ok` = `succeeded`; `fail` = `retry_scheduled`, `needs_admin`, `partial`; `conf` = `conflict`; `paus` = `paused`, `excluded`, `cancelled`, `skipped_stale`. `q` matches a product name or SKU (prefix), a source or local product ID, or a delivery, event or global ID (prefix, any case). Items add the product name, SKU, type and variation count, the source and destination names, source and local IDs, changed fields or stock change, the lane state, the queue position of a pending change, the job and the request duration. The same response carries the lane cards (`lanes[]`: state, hold reason, queued, running, 24-hour success rate), `open` (queued or running), `paused_all` (`{ at, user, reason }` while everything is paused), the website list and the filter values. `GET admin/queue/{delivery_id}` adds the failure kind and category, the recommended action and fix, the attempt history (one entry per attempt; a batch item's own failure record wins over the batch request row), the last successful sync and redacted diagnostics. `POST admin/queue/bulk` `{ "action": "retry|resync|pause|resume|cancel|approve|reconcile", "delivery_ids": [ ≤ 500 ] }` → `{ done, skipped, reasons[], report }` (`resync` re-sends every synced field to copies that exist; `reconcile` checks the selected products on their destinations, §7.12). `POST admin/queue/pause-all` takes `{ "reason" }` (audited); it pauses every website's lane and keeps a lane that recovers from a hold paused until `resume-all`, which reopens only the lanes it paused.

**`POST admin/deliveries/bulk`** (requires `Idempotency-Key`): `{ "action": "retry", "ids": [...] | null, "filter": {…} | null, "expected_count": 128, "reason": "…" }`. With `filter`, `expected_count` must match (`409 svmp_bulk_count_changed`). Response `202 { "op_id": "bop_…", "count": 128 }`; processed by `svmp_bulk_action` in chunks of 100; progress at `GET admin/bulk-operations/{op_id}`. Max 50,000. (Bulk delivery operations are **not** jobs: `svmp_jobs` is reserved for the spec §17 job types.)

### 7.3 Failures

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/failures/summary` | V | Hub |
| GET | `admin/failures` | V | Hub |

Summary: `{ "temporary": 26, "needs_admin": 6, "by_category": [ { "category": "auth", "codes": ["SVMP-E2001"], "count": 2 } ] }`. Categories: transport (E1001–1003), rate / backpressure (E1004, E1007, E1008), circuit (E1005), in progress (E1006), auth / identity (E2xxx), relationship (E2010, counted separately as "Dropped by relationship mode"), SKU / identity (E3001–3003), validation (E3101–3106; E3106 = event too large), taxonomy (E3201–3301), stock (E3401), media (E4xxx), internal / jobs (E5xxx) [P]. `GET admin/failures` = deliveries pre-filtered to `retry_scheduled | needs_admin | partial`; it accepts the same filters, including `job_id` and `relationship_id` (A8).

**Implemented [P] (Failures screen):** `GET admin/failures?kind=temp|admin|part&category=&job=live|<job_id>&dest=&limit=` lists the open failures — `retry_scheduled` (temporary; `part` while only images are retried), `needs_admin` and `held` (needs admin), and `partial` while nothing newer replaced that copy, for up to 7 days — with `counts` per kind, `categories[]` (`unavail`, `auth`, `image`, `sku`, `timeout`, `invalid` (tax or shipping class), `var` (attribute or term), `rate`, `data`, `parent`, `stock`, `source`, `server`), `jobs[]`, `dests[]`, a `summary` (`retrying`, `retrying_partial`, `needs_admin`, `partial`, `recovered_today` and the share recovered without an admin retry, `max_attempts`, `horizon_s` = the back-off over the whole budget) and `eligible` (what "Retry all eligible" sends again, per website, with `offline`). `POST admin/failures/retry-all` retries every `retry_scheduled` change now with a fresh attempt budget → `{ retried, skipped, held[] }` (websites still offline). `POST admin/failures/{delivery_id}/link` (O) links the destination's unlinked product that holds the SKU (`SVMP-E3001`; stores name it in `details.local_id`, kept in the error message as "(product #N)") as the copy, then retries the change, which updates that product.

### 7.4 Conflicts

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/conflicts` · `admin/conflicts/{conflict_id}` | V | Hub |
| POST | `admin/conflicts/{conflict_id}/resolve` | X | Hub |

Detail: `{ "conflict_id": "cfl_…", "gpid", "relationship_id", "state", "policy", "field", "detected_at", "window_s": 30, "candidates": [ { "site_id", "role": "source", "event_id", "version", "value", "occurred_at" }, { "site_id", "role": "copy", "event_id", "base_version", "value", "occurred_at" } ], "held_deliveries": 6 }`.

Resolve body `{ "choice": "candidate" | "custom", "event_id", "custom_value", "note", "base_state_hash" }`. Implemented [P]: `choice` is `source`, `copy` or `custom` (the candidate by role, since a conflict has exactly two), `base_state_hash` is not checked yet (a conflict that is no longer `open` returns `409 svmp_conflict_changed`), and `POST admin/conflicts/{id}/dismiss` closes it with every store keeping what it has. `GET admin/conflicts?status=open|resolved|dismissed&gpid=&relationship_id=&cursor=`. When the source already holds the chosen value, nothing is sent and `resolve_delivery_id` is `null`. The Hub sends the chosen value to the **source** as a `resolve` apply; the source emits v+1 (spec §8). Response `200 { "conflict_id", "state": "resolved", "resolve_delivery_id" }`; `new_version` appears on the conflict once the source reports it. `409 svmp_conflict_changed` if `base_state_hash` differs.

### 7.5 Products

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/products` · `admin/products/{gpid}` | V | Hub |
| GET | `admin/products/{gpid}/comparison` · `…/timeline` | V | Hub |
| POST | `admin/products/{gpid}/resync` · `…/reconcile` | O | Hub |
| POST | `admin/products/{gpid}/unlink` | O | Hub |
| PUT | `admin/products/{gpid}/settings` (product-level rules, exclusions) | R | Hub |
| GET | `admin/link-review` | V | Hub |
| POST | `admin/link-review/{item_id}/link` · `…/ignore` | O | Hub |
| GET | `admin/proposed-changes` | V | Hub |
| GET | `admin/local-products` | V | Node |
| GET | `admin/local-products/{local_id}/status` | V | Node |
| POST | `admin/local-products/{local_id}/resync` | O | Node |
| PUT | `admin/local-products/{local_id}/exclude` | R | Node |

`GET admin/products`: `search`, `source_site`, `site_id`, `status` (`in_sync|modified|partial|pending|processing|retrying|needs_admin|conflict|excluded|paused|detached`), `drift` (bool), `product_type`, `cursor`.

`GET admin/products/{gpid}/comparison?site_id=…&only_differences=true` → `{ "fields": [ { "field": "regular_price", "source": "49.00", "copy": "45.00", "equal": false, "rule_state": "inherited|overridden|locked", "synced": true, "locally_modified": true } ] }`. Live values via `/node/product/{id}/snapshot` (cached 60 s); descriptions returned through `wp_kses_post` (spec §9.6 preview exception).

`POST …/resync` body `{ "site_ids": [...] | null }` → `202 { "delivery_ids": [...] }` (full field set, realtime priority). Bulk resync from the Products list uses `POST admin/jobs` with `type: "resync"`.

`GET admin/local-products` (Node, A11): `search`, `role` (`source|copy|detached`), `status`, `drift` (bool), `cursor` → `{ local_id, name, sku, type, gpid, role, version, status, drift_fields, last_applied_at }`, read from `svmp_local_map` + primed meta (keyset, no `OFFSET`).

`GET admin/proposed-changes?state=pending|forwarded|conflict|applied|rejected&relationship_id=…` lists `origin = proposal` events with their resolve delivery and outcome.

**Deletions awaiting approval [P]:** under the `ask` deletion policy a `product.trashed` / `product.deleted` delivery stops at `awaiting_approval`; `POST admin/deliveries/{delivery_id}/approve` (cap O) sends it (the store then deletes as for `delete`); `…/cancel` rejects it.

**Copies with local edits [P]** (implemented ahead of `admin/products`; same capability rules):

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/copies?site_id=…&state=drift|modified|in_sync&cursor=…&per_page=…` | V | Hub |
| POST | `admin/copies/{gpid-or-gvid}/{site_id}/reset` | O | Hub |

`GET admin/copies` (default: `drift` and `modified`) → `{ items: [ { gid, kind, site_id, local_id, copy_state, drift_fields, modified_fields, applied_version, last_synced_at } ], next_cursor }`. `…/reset` is "Reset to source" (sync-modes-and-field-rules §3.3): it queues one delivery with reason `reset` and realtime priority, and returns `202 { "queued": true }`, or 404 when that store holds no copy. Audited as `copy.reset`.

**Implemented [P] (0.14.0-beta.1), Products and the product page (ui-specification S18, mockup ProductDetail):**

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/products?q=&view=all|attention|conflicts|modified&site=&page=&per_page=` | V | Hub |
| GET | `admin/products/{gpid}` | V | Hub |
| POST | `admin/products/{gpid}/compare` `{ fresh }` | V | Hub |
| POST | `admin/products/{gpid}/resync` `{ site }` | O | Hub |
| POST | `admin/products/{gpid}/keep` `{ site }` | O | Hub |
| POST | `admin/products/{gpid}/exclude` `{ site }` | R | Hub |

- The list answers rows with each product's copies summary (`copies`, `in_sync`, `modified`, `missing`, `behind`, `retrying`, `failing`, `pending`, `conflicts`, `variations`) and the view counts; `q` matches name, SKU or a full `gp_` ID.
- `GET admin/products/{gpid}`: name, SKU, type, status, version, image and gallery counts, price range, the source (with `edit_url` on its store), every destination classified as `excluded`, `unlinked`, `held`, `needs_admin`, `retrying`, `paused`, `inactive`, `creating`, `queued`, `not_sent`, `missing`, `drift`, `modified`, `behind` or `in_sync` (with the reason a product is excluded, the failing delivery and its next attempt), the variation rows, the timeline and open conflicts.
- `…/compare` reads the product live on the source and on every store through `/node/product/{id}/snapshot` (§5.5) and explains each difference (`local_only`, `modified`, `drift`, `mapped`, `price_rule`, `currency`, `behind`, `different`) and who owns each field; cached for 60 s unless `fresh` is true.
- `…/resync` with `site` (`''` for every store) retries failed deliveries, then queues the current version as a `resync` delivery where none is open (creating a missing copy). `…/keep` accepts a store's changed values (clears Drift without sending anything). `…/exclude` adds the product's source ID to the relationship's "Products excluded one by one" exclusion (`exc_products`), saved as a new rules version.

**Implemented [P] (0.14.0-beta.1), the store's own screens** (cookie + nonce on the store; they ask the Hub through §6.6, signed, with an 8 s timeout and a 60 s cache, so a slow Hub only leaves the network details out):

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/store/products?ids=&detail=0|1&fresh=0|1` | V or `edit_products` | Node |
| POST | `admin/store/products/resync` `{ ids }` | O | Node |
| POST | `admin/store/products/unlink` `{ id }` | O | Node |
| GET | `admin/store/attention` | V or `edit_products` | Node |
| POST | `admin/store/attention/dismiss` | V or `edit_products` | Node |

`admin/store/products` returns, per local product (every product for users with Product Sync's view capability; the products they may edit for product editors without it), its state from this store's own data (`role`, `gpid`, `excluded`, `cls`, `label`, `detail`, `modified`, `version`) plus `network` (the §6.6 entry, or `null` when the Hub did not answer) and `hub_url`; `error` is `null`, `unreachable` or `not_connected`. `fresh=1` skips the cache (the edit screen polls with it after "Resync now"). `unlink` answers 502 and changes nothing when the Hub does not confirm; audited on the store as `copy.unlink`. `attention` → `{ count, ids, hub_url, reachable, dismissed }`; dismissing hides the notice for that user for a day. "Sync this product" on the product edit screen is saved with the product itself (`woocommerce_admin_process_product_object`, cap O) into `_svmp_product_rules`: `excluded: true`, or `destinations: { site_id: { excluded: true } }` for stores left unticked under "Only to selected stores".

### 7.6 Sites and connections

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/sites` · `admin/sites/{site_id}` | V | Hub |
| POST | `admin/sites` (connect: URL + code + mode) | C | Hub |
| PATCH | `admin/sites/{site_id}` | C | Hub |
| POST | `admin/sites/{site_id}/test` | O | Hub |
| POST | `admin/sites/{site_id}/pause` · `…/enable` | O | Hub |
| POST | `admin/sites/{site_id}/disconnect` | C | Hub |
| POST | `admin/sites/{site_id}/rotate-key` | C | Hub |
| POST | `admin/sites/{site_id}/confirm-identity` | C | Hub |
| GET | `admin/connection` | V | Node |
| POST | `admin/connection/code` · DELETE `admin/connection/code` | C | Node |
| POST | `admin/connection/test` | O | Node |
| POST | `admin/connection/pause-receiving` · `…/resume-receiving` | O | Node |
| POST | `admin/connection/rotate-key` · `…/disconnect` | C | Node |
| POST | `admin/connection/identity` (`{ "action": "confirm_move" | "repair" }`) | C | Node |

- **`POST admin/connection/code`** (Node) body `{ "expected_hub_url": "https://hub.example.com" | null, "allow_re_adopt": false }` → `201 { "code": "XXXX-…", "expires_at" }`, `Cache-Control: no-store`. 128-bit, Crockford base32, shown once; the Node stores only `code_hash` and the encrypted ephemeral key in `svmp_pairing` (spec §9.1). A new code revokes the previous one.
- **Implemented [P] (0.12.0-beta.1), the connection wizard:** connecting two sites is one flow driven from either side — enter the other site's address, approve there with that site's own admin login, watch live steps until Connected. New endpoints: public `GET /svmp/v1/info` (name, url, role, paired, plugin_version, https, `app_passwords`, `authorize_url` — nothing sensitive; the plugin's presence is already visible from the REST index); `POST admin/setup/key` (cap C — generates a key and writes `define( 'SVMP_ENCRYPTION_KEY', … )` into wp-config.php when the file is writable, never returning the material; `reason: already_set | key_invalid | not_writable`); `POST admin/connect/check { url }` (cap C — SSRF-guarded discovery via the existing `HttpClient`, the other site's facts, a `plan` — `this_hub`, `other_hub`, `choose`, or a named problem — and the `authorize-application.php` link with `app_name` and `success_url`); `POST admin/connect/finish { url, user_login, password, make }` (cap C — runs the whole connection server-to-server with the one-time WordPress application password the admin approved on the other site: remote key/role preparation when the other side becomes the Hub, remote `admin/connection/code` or remote `admin/sites` registration, then the §5.1 pairing handshake unchanged — the permanent keys still come from the pairing protocol, the approval only replaces copying the code by hand; the application password is used in memory, never stored or logged, and revoked on the other site via `wp/v2/users/me/application-passwords` once the pairing is confirmed or pending). Orchestration failures answer `200 { ok: false, step, message }` so the wizard can mark the failing step. Where application passwords are unavailable (plain-http production sites, hardened installs), the 0.11 code flow remains as the wizard's fallback.
- **Implemented [P] (0.11.0-beta.1), guided pairing:** `GET admin/connection` additionally returns `role` and `code` (`null` or `{ "status": "active" | "pending_confirm", "mode", "expires_at" }` — never the code itself), and, while unpaired, completes a `pending_confirm` pairing inline (same `confirm` as the scheduled `svmp_pairing_confirm` action, under a 15 s lock), so the store's open connect screen finishes the handshake deterministically on hosts without reliable background actions. `admin/connection` routes exist on unconfigured sites too, so a fresh install can pair; `admin/sites/{id}/pause|enable`, `admin/connection/pause-receiving|resume-receiving` and `PATCH admin/sites/{id}` are not implemented yet.
- **Implemented [P] (0.14.0-beta.1), Websites and Health screens:** `GET admin/websites` (cap V, Hub) returns this Hub and every connected website with its figures for the cards and the list (state, plugin version, environment, heartbeat, primary products, copies, pending, failed, success rate, last sync, hourly buckets, lane state and capacity), plus `server_time`. `POST admin/sites/{id}/disconnect` also takes `products: "keep" | "draft"`; with `draft` the Hub first asks the store to set what it received to Draft (§5.9) while it can still sign to it, and reports `unpublish` in the answer. `GET admin/status` (cap V, every role) returns role, identity and store facts for the console header.
- **`POST admin/sites`** (Hub) body `{ "url", "code", "name", "mode": "new" | "re_adopt" }` → runs §5.1 and waits up to 15 s for `/hub/pair/complete`; `201 { "site_id", "status": "active|connecting", "node": {…} }`. Pairing does **not** create relationships; the wizard continues with §7.7. Errors: `400 svmp_invalid_url`, `410 svmp_code_expired`, `401 E2001` (generic message), `426 E5003`, `502 E1003`. Rate: 10/hour per user.
- **`PATCH admin/sites/{id}`**: `name`, `master` (bool), `media_hosts` (≤ 10 hostnames; spec §6.5). Routing, lane and rules settings live in §7.7, §7.10 and §7.8.
- **`POST admin/sites/{id}/disconnect`** body `{ "confirm_name" }`: keys revoked at once (no grace); pending deliveries cancelled and audited; copies become `detached` (spec §4); re-pairing relinks. There is **no "transfer primary products" option in v1**: source products stay on their store; the UI must not offer it (ui-specification.md §13 A14).
- **`POST admin/sites/{id}/confirm-identity`**: clears a Hub-side `suspect` state after the admin verified a move (spec §9.5); audited.
- **`POST admin/connection/identity`** (Node, "Suspected copy"): `confirm_move` adopts the new fingerprint (the Hub must also confirm); `repair` starts re-pairing. While suspect, sync is paused.

### 7.7 Relationships (spec §15)

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/relationships` | V | Hub |
| POST | `admin/relationships` | R | Hub |
| GET | `admin/relationships/{relationship_id}` | V | Hub |
| PATCH | `admin/relationships/{relationship_id}` | R | Hub |
| DELETE | `admin/relationships/{relationship_id}` | R | Hub |
| POST | `admin/relationships/{relationship_id}/preview` | R | Hub |
| POST | `admin/relationships/{relationship_id}/activate` · `…/pause` · `…/resume` | R (activate) / O (pause, resume) | Hub |

Object:

```json
{
  "relationship_id": "rel_01JAB…", "source_site": "site_01abcdef", "destination_site": "site_04k2m9qa",
  "mode": "one_way", "status": "active",
  "incoming_fields": [],
  "local_edit_policy": "protect_excluded_only",
  "conflict_policy": "source_wins",
  "rule_set_id": "rul_01JAB…",
  "revision": 7,
  "stats": { "linked": 18402, "drift": 3, "pending": 12 },
  "created_by": 1, "updated_at": "…"
}
```

| Field | Rule |
|---|---|
| `mode` | `one_way` (default) \| `two_way` |
| `status` | `draft` (created), `active`, `paused`. Only `active` routes (spec §15). |
| `incoming_fields` | Two-way only; field keys from `GET admin/fields`; default `[]`. Must be empty when `mode = one_way` (`422`). Fields that cannot come back from a copy are refused with `422`: required and identity fields (`type`, `name`, `slug`), structure (`variations`, `attributes`, `default_attributes`), references whose IDs are local to each store (categories, tags, brands, images, upsells, cross-sells, grouped children), `downloads`, and fields WooCommerce derives (`manage_stock`, `stock_status`) [P]. |
| `local_edit_policy` | `protect_excluded_only` \| `allow_and_keep` \| `allow_until_next_change` (default pending D-29) |
| `revision` | Required on PATCH (`409 svmp_revision_conflict` if stale) |

- `GET admin/relationships?source_site=&destination_site=&status=&mode=`.
- `POST` creates in `draft`. `source_site ≠ destination_site`; the pair must be unique (`409 svmp_relationship_exists`).
- **`POST …/preview`** body = the proposed PATCH. Response:
  ```json
  { "confirm_token": "cft_…", "expires_at": "…",
    "effects": { "newly_routed_products": 1200, "would_create": 640, "would_link": 560, "needs_review": 12,
                 "would_overwrite": { "products": 812, "fields": { "regular_price": 812, "description": 95 } },
                 "two_way_fields_enabled": ["stock_status"], "estimated": false } }
  ```
  Counts come from `svmp_map` / `svmp_product_state` (indexed reads); for > 20,000 products the counts are computed by a dry-run job (§7.9, `options.dry_run`) and `estimated: true` until it finishes [P]. Required for: mode change, enabling a field in `incoming_fields`, activating a relationship onto a destination that has products, switching a field from excluded to synced (spec §15 "Overwrite warnings").
- Implemented counts [P]: `linked_copies`, `newly_routed_products` (source products without a copy there, when the relationship is or becomes active), `would_create` / `would_link` (of those, without / with a product of the same SKU known on the destination), `needs_review` (0 until the link review exists), `would_overwrite`, `two_way_fields_enabled`, `mode_change`, `policy_change`, `copies_with_local_edits`, `local_values_released` (copies whose kept values follow the source again from its next change when leaving `allow_and_keep`), `estimated: false`. Leaving `allow_and_keep` while copies keep local values also requires the token.
- `PATCH` with any of those changes requires `confirm_token`; activation does **not** back-fill existing copies by itself: the response suggests an `initial_sync` or `apply_rules` job.
- `DELETE` body `{ "confirm_name": "<destination name>" }`: cancels open deliveries along the relationship; copies become `detached` unless still routed by another relationship.

### 7.8 Rules: per-destination rules and effective-rule resolution (spec §16)

| Method | Path | Cap | Role |
|---|---|---|---|
| GET / PUT | `admin/rules/network` | V / R | Hub |
| GET / PUT | `admin/sites/{site_id}/rules` (destination-site defaults) | V / R | Hub |
| GET / PUT | `admin/relationships/{relationship_id}/rules` (overrides) | V / R | Hub |
| GET | `admin/rules/effective` | V | Hub |
| GET | `admin/fields` | V | Hub, Node |
| POST | `admin/rules/validate` · `admin/rules/preview` | R | Hub |
| GET | `admin/rules/versions` · `admin/rules/versions/{rule_id}/{version}` | V | Hub |
| POST | `admin/rules/versions/{rule_id}/{version}/restore` | R | Hub |

**Rule document** (one per scope; stored in `svmp_rules`, ≤ 256 KiB, ≤ 500 conditions):

```json
{
  "schema": 1,
  "product_types": { "include": ["simple","variable"] },
  "product_filter": { "all": [ { "attr": "category", "op": "in", "value": ["gt_…"] }, { "attr": "sku", "op": "matches", "value": "LS-*" } ] },
  "fields": {
    "regular_price": { "sync": true, "price_rule": { "multiplier": "1.10", "rounding": "0.99", "currency_guard": true } },
    "description": { "sync": false },
    "images": { "mode": "main" },
    "categories": { "mode": "map", "map": { "gt_A": "gt_B" } },
    "attributes": { "mode": "existing_terms_only" },
    "meta:_custom_key": { "sync": true, "map_to": "_dest_key" }
  },
  "inventory_model": "shared",
  "tax_class_map": { "reduced-rate": "standard" },
  "shipping_class_map": {},
  "deletion_policy": "draft",
  "base_version": 12
}
```

Condition `attr`: `category`, `tag`, `brand`, `product_id`, `sku`, `status`, `stock_status`, `price`, `meta` (allow-listed). `op`: `in`, `not_in`, `eq`, `neq`, `lt`, `gt`, `between`, `matches` (SKU glob only, ≤ 64 chars; no user regex, ReDoS [P]). Nesting ≤ 3 levels, ≤ 20 leaves. Exclusions win over inclusions at the same level (spec §16).

**`GET admin/rules/effective?relationship_id=rel_…&gpid=gp_…`** (or `&product_type=variable` without a product) → the resolved value of every applicable field with its origin:

```json
{
  "relationship_id": "rel_…", "gpid": "gp_…", "product_type": "variable",
  "fields": [
    { "field": "regular_price", "synced": true, "value": { "multiplier": "1.10" },
      "state": "overridden", "origin": { "scope": "relationship", "rule_id": "rul_…", "version": 4 } },
    { "field": "description", "synced": false, "state": "inherited", "origin": { "scope": "network", "rule_id": "rul_…", "version": 12 } },
    { "field": "images", "synced": true, "value": { "mode": "gallery" }, "state": "locked",
      "origin": { "scope": "product", "gpid": "gp_…" } }
  ],
  "eligible": true, "excluded_by": null
}
```

`state` ∈ `inherited` (*Inherited (global)*), `overridden` (*Overridden for this destination*, from site or relationship scope), `locked` (*Locked by product setting*) (spec §16 UI labels). Resolution: product → relationship → destination site → network.

**`GET admin/fields?product_types=simple,variable&site_id=…`** → `[ { "field": "external_url", "label", "applies_to": ["external"], "adapter": true, "list": false, "two_way_allowed": true } ]`. Only fields that apply to the selected types **and** have an implemented adapter are returned (spec §16 "Field applicability"; filter `svmp_field_applicability`).

- `PUT …/rules` body `{ "definition": {…}, "base_version": 12, "comment": "…", "confirm_token": "…" }` → `201 { "rule_id", "version" }`; `409 svmp_rules_stale_base`. When a field becomes synced again, the Hub records `included_since[field] = now` on every affected relationship (spec §16 "Enforcement data"). A change that **re-includes** a field never back-fills (spec §16): the response carries `{ "backfill_suggested": true }` and the UI offers an `apply_rules` job after a preview.
- `POST admin/rules/preview` body `{ "scope", "scope_id", "definition" }` → `{ "confirm_token", "would_change": { "site_04k2m9qa": { "excluded": 32, "fields_newly_synced": { "description": 812 }, "fields_newly_excluded": { "regular_price": 120 } } }, "examples": [ … ] }`.

**Implemented [P] (0.14.0-beta.1), helpers for the Settings and Relationships screens:**

- `POST admin/rules/exclusions/count` (cap V) with `{ conditions: { id: condition }, scope, scope_id }` (or `sites: [...]`): per condition, the products it matches, their copies on the stores in scope, and the first matches by name — the "matches N products" line under each exclusion.
- `POST admin/relationships/{id}/eligible` (cap V) with an optional draft `definition` of the relationship's rules: how many of the source's products those rules let through, before saving.
- `GET admin/terms?taxonomy=product_cat|product_tag|product_brand&q=` (or `&include=gt_…,gt_…`, cap V): terms the network knows, one per global term ID, named as on their source store — for category mapping and exclusion pickers.
- `GET admin/settings` / `PATCH admin/settings` (caps V / R): network settings outside the rule documents — `conflict_window` (seconds), `master_site`, `default_conflict_policy`.
- Rule documents gain, at network, site and relationship scope: `exclusions` (named rules with `id` `exc_…`, `enabled`, a `when` condition and an action `skip`, `fields` or `draft`), group `missing` behaviour for categories, tags and brands (`create`, `fail`, `skip`), and `shipping_class_missing` (`fail` or `empty`). See sync-modes-and-field-rules §4.

### 7.9 Jobs (spec §17, §19)

| Method | Path | Cap | Role |
|---|---|---|---|
| POST | `admin/jobs` | R (`initial_sync`, `apply_rules`) / O (`resync`, `reconcile`) | Hub |
| GET | `admin/jobs` | V | Hub |
| GET | `admin/jobs/{job_id}` | V | Hub |
| GET | `admin/jobs/{job_id}/progress` | V | Hub |
| GET | `admin/jobs/{job_id}/items` | V | Hub |
| POST | `admin/jobs/{job_id}/pause` · `…/resume` · `…/cancel` · `…/run` · `…/recover` · `…/restart` | O (`run` of an `initial_sync`/`apply_rules` job: R) | Hub |
| GET | `admin/jobs/drafts` · `admin/jobs/drafts/{draft_id}` | V | Hub |
| PUT / DELETE | `admin/jobs/drafts/{draft_id}` | O / R (same rule as creating that job type) | Hub |

**`POST admin/jobs`** (requires `Idempotency-Key`):

```json
{
  "type": "initial_sync",
  "source_site": "site_01abcdef",
  "destinations": ["site_04k2m9qa", "site_7mq2xk4b"],
  "filter": { "types": ["simple","variable"], "status": ["publish"], "categories": ["gt_…"] },
  "options": { "link_existing": true, "media": true, "dry_run": false, "preview_job_id": "job_…" },
  "confirm_token": "cft_…"
}
```

| Rule | Detail |
|---|---|
| `type` | `initial_sync`, `resync`, `reconcile`, `apply_rules` |
| `destinations` | Each must have an `active` relationship from `source_site` (`422 svmp_no_relationship`) |
| One active job | At most one non-final `initial_sync` per (source, destination) (`409 svmp_job_exists` with its `job_id`) [P] |
| `dry_run` | Runs Discover and Link only, then `completed` with counts (would create / link / overwrite / needs review / skipped by reason). The real job may reference it in `preview_job_id`. |
| `confirm_token` | Required when the job would overwrite existing destination data (spec §15) |

Response `201 { "job_id": "job_…", "state": "queued" }`. The job runs entirely server-side (spec §18.1: the browser never drives processing).

**`GET admin/jobs?state=active`** — one request for all active jobs (spec §19); `state` ∈ `active` (queued, running, paused, retrying, stalled) | `final` | `all`; `type`, `source_site`, `page`. Supports `If-None-Match`; `ETag` = hash of the jobs' `progress_rev` values; `304` when unchanged. Response:

```json
{
  "server_time": "2026-10-16T14:31:25Z",
  "jobs": [
    { "job_id": "job_…", "type": "initial_sync", "source_site": "site_01abcdef",
      "state": "running", "phase": "transfer", "state_changed_at": "…", "pause_reason": null,
      "totals": { "eligible": 100000, "succeeded": 41210, "failed_perm": 12, "skipped": 80, "processing": 50,
                  "retrying": 4, "pending": 58644, "media_pending": 120000, "media_done": 30500, "media_failed": 3 },
      "percent": 41.3, "rate_per_min": 742, "eta_s": 4740, "eta_state": "ok",
      "targets": [ { "site_id": "site_04k2m9qa", "state": "running", "percent": 44.0, "rate_per_min": 401 } ],
      "last_progress_at": "…" }
  ]
}
```

ETA rules (spec §19): shown only after ≥ 5 samples, ≥ 1 % done and rate coefficient of variation < 0.5; otherwise `eta_s: null, eta_state: "calculating"`. `stalled` jobs show `"stall_reason": "background_runner_not_running"`.

**`GET admin/jobs/{job_id}/progress`** — compact form of one job (`ETag: "job_…:<progress_rev>"`, `304` when unchanged) plus the last 60 samples `{ t, succeeded, failed, processing }` for the rate chart. Target p95 ≤ 150 ms (spec §20 PT-08): served from `svmp_jobs` + `svmp_job_targets` + `svmp_job_samples` and a 5 s object-cache entry.

**`GET admin/jobs/{job_id}`** adds `filter`, `options`, `phases[]` (`{ phase, started_at, finished_at }`), `targets[]` with full counters, `skipped_by_reason`, `error_summary`, `created_by`, `next_retry_at` (the job's earliest scheduled retry, or `null`) and `history[]` (the latest 500 entries, oldest first; watchdog notices in a row are one entry with `repeats` and `last_at`).

Counters (0.14.0-beta.3): a product whose fields are applied counts as `succeeded` while its images are still being copied; `media_done`, `media_pending` and `media_failed` count images (copied, still to copy, missing), so `percent` reflects products on their stores and images never hold it back. The job finishes once its images are done too.

**`GET admin/jobs/{job_id}/items?site_id=&bucket=failed_perm|retrying|skipped|cancelled|pending&cursor=`** → keyset page of deliveries (`job_site_status` index) with product name, SKU, error and recommended action.

**Controls** (spec §17.3):

| Action | Allowed from | Result |
|---|---|---|
| `pause` | `queued`, `running`, `retrying`, `stalled` | `paused` (`pause_reason = admin`); in-flight items finish |
| `resume` | `paused` (any reason except an active maintenance window, which auto-resumes) | `queued` → `running` |
| `cancel` | any non-final | `cancelled`; no new work; in-flight items finish; created copies stay and are listed (`items?bucket=…`) |
| `run` | `completed` dry-run jobs (`options.dry_run`) | Creates and queues the real job from the reviewed dry run (same filter and destinations; `confirm_token` required if overwrites were reported); response `201 { "job_id" }` |
| `recover` | `stalled` | Re-queues the job worker at once instead of waiting for the next watchdog tick (spec §17.2, §18.2); `409` if the lease is still valid |
| `restart` | `failed`, `cancelled`, `completed_with_errors`, `stalled` | body `{ "from_scratch": false }`: resumes from checkpoints; `true` re-runs Discover (never duplicates products; identity is per GPID) |

Invalid → `409 svmp_invalid_transition`.

**As implemented (Phase 9) [P]:**
- Types: `initial_sync` (discover → link → transfer → wait → verify), `resync` (no link; every synced field again, at the version the copy holds), `apply_rules` (deliveries only for products that already have a copy there; full field set under the current rules, which back-fills re-included fields), and `reconcile` (verify only).
- `options`: `link_existing` (default `true` for `initial_sync`), `dry_run`, `verify` (default `true`).
- Detail `targets[]` carries the counters plus:
  - `linked`, `needs_review` and `review[]` (first 200: `{ local_id, sku, reason: ambiguous_sku | ambiguous_gtin | type_mismatch }`);
  - `verify` `{ checked, behind, missing, drift, stock_fixed, queued, errors }`;
  - for dry runs, `dry_run` `{ would_create, would_link, would_overwrite, needs_review, skipped }`.
- `eligible` counts products **and** variations, the unit of a delivery.
- `percent` counts `skipped` (already up to date or excluded by rules at dispatch) as done.
- `Idempotency-Key` returns the same job for 24 h. The confirm token for overwrites, wizard drafts and `items` product names arrive with the admin UI.
- Verify reconciles each destination by digest (§5.4). A destination that cannot be read is reported in `errors` and does not block completion.

**Wizard drafts** (initial-sync wizard, ui-specification.md §13 A3): `PUT admin/jobs/drafts/{draft_id}` body `{ "step": 3, "type", "source_site", "destinations", "filter", "options", "relationship_changes": {…} }` stores a per-user draft (user meta, ≤ 64 KiB, kept 30 days) so the wizard can resume; `draft_id` is `drf_` + ULID chosen by the client. Drafts are not jobs and do nothing until `POST admin/jobs`. `GET admin/jobs/drafts` lists the current user's drafts. E5004 (lease lost) and E5005 (source unreachable > job timeout, default 6 h → `failed`, resumable) appear in `error_summary`.

**Implemented [P] (0.13.0-beta.1), one-call sync** (since 0.14.0-beta.1 the console's wizard lists the websites with `admin/sync/sites` and starts syncs through `admin/sync/prepare` and `…/launch` below; `admin/sync/start` remains for one-call syncs): `GET admin/sync/sites` (cap V) lists every website that can send or receive — this Hub first (`this_site`, `joined`: whether its own shop takes part), then active stores (`healthy` from the circuit) — plus the relationships. `POST admin/sync/start { source_site, destination_site, published_only }` (cap O + R) joins the Hub's own shop when it is chosen (cap C; pairing with itself in `re_adopt` mode so it keeps the Hub's site ID, row flagged `is_self`, role becomes `hub_node`; `/node/pair` is registered on Hubs for this), creates and activates the relationship through `POST admin/relationships` and `…/activate` (with the preview token when copies exist — the admin confirmed in the dialog), and starts an `initial_sync` with `link_existing` and `verify`; `201 { job_id }`, or `200 { job_id, already: true }` when the same sync is already running. `POST admin/run` (cap V, every role) runs a bounded slice — jobs (3 s) and deliveries (3 s + 2 s after new steps) on a Hub, the outbox push on a store — under an options-table lock (`{ ran: false }` when another slice holds it; stale after 60 s). The console calls it every 12 s, and continuously while a job page is open. **0.14.0-beta.5:** the lock lasts 180 s and holds a token, so only the slice that took it releases it; the slice asks for 120 s of PHP time and finishes when the page stops waiting; on a Hub it first probes held or quiet stores (§7.11) so a paused store resumes without WP-Cron; a slice that found nothing to do answers `next_in` (0 while items wait to be sent, else seconds to the next retry, at most 15), and an open job page waits that long (at least 1.5 s) instead of asking again at once. The console skips the 12 s call while a job page drives the slices or a call is still running, and stops polling while the tab is hidden.

**Implemented [P] (0.14.0-beta.1), the five-step sync wizard and the Jobs page (ui-specification S23, mockup SetupWizard):**

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/sync/catalog?site=&products=<JSON>&terms=1` | V | Hub |
| GET | `admin/sync/destinations?source=&sites=a,b` | V | Hub |
| GET · PUT | `admin/sync/draft` | R | Hub |
| POST | `admin/sync/prepare` | R | Hub |
| POST | `admin/sync/launch` | R | Hub |
| GET | `admin/jobs/overview` | V | Hub |

- `catalog`: a website's products and how the wizard's product choice splits them (eligible, skipped per reason), from `/node/catalog` (§5.9) for a store or locally for the Hub's own shop.
- `destinations`: each destination's existing relationship, its field rows (inherited value and current choice) and the speed profile of its lane.
- `draft`: the current admin's saved wizard choices (user meta), so the wizard can be left and resumed; `PUT { draft: null }` clears it.
- `prepare` `{ source_site, destinations: [ { site_id, mode, local_edit_policy, incoming_fields, fields } ], products }`: joins the Hub's own shop when it is the source or a destination (serialized: a second request waits for the first join instead of starting another), creates draft relationships where none exist, and starts a dry-run job; `201 { dry_job_id }`. Nothing reaches a store. The wizard calls it once the choices have settled and ignores answers for older choices.
- `launch` `{ dry_job_id, start: "now" | "quiet" }`: applies the reviewed choices (relationship modes and rules), activates the relationships and starts the `initial_sync` (`start_after` the next quiet hours, 01:00–06:00 store time, for `quiet`); `201 { job_id, number }`, or `200 { already: true, job_id, number, start_after, started_now }` when the same sync already exists: a job that only waits for the quiet hours is started at once when `start` is `now` (`started_now: true`, as the job page's "Start now"), and left scheduled (`start_after`) when `start` is `quiet` (since 0.14.0-beta.6).
- `jobs/overview`: the background runner, active jobs, the queue by priority class, realtime latency, job throughput and counts per state, for the Jobs page's worker strip.

### 7.10 Lanes and performance settings (spec §18)

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/lanes` · `admin/lanes/{site_id}` | V | Hub |
| PATCH | `admin/lanes/{site_id}` | R | Hub |
| POST | `admin/lanes/{site_id}/pause` · `…/resume` | O | Hub |
| POST | `admin/queue/pause-all` · `admin/queue/resume-all` | O | Hub |
| GET | `admin/performance` · `admin/performance/presets` | V | Hub |
| PATCH | `admin/performance` | R | Hub |

Lane object:

```json
{
  "site_id": "site_04k2m9qa", "state": "open", "hold_reason": null,
  "preset": "managed", "max_concurrency": 3, "max_batch": 25, "rpm_limit": 120,
  "current": { "concurrency": 2, "batch_size": 20, "latency_p50_ms": 1200, "latency_p95_ms": 3100, "error_rate": 0.01,
               "backoff_until": null, "last_load": { "q": 3, "t": 2100, "m": 61, "l": 1.4 } },
  "queue": { "realtime": 4, "bulk": 58644, "media": 120000, "reconcile": 0, "processing": 6 },
  "windows": [ { "days": ["mon","tue","wed","thu","fri"], "start": "09:00", "end": "18:00", "tz": "Europe/Berlin", "effect": "pause_bulk" } ],
  "lease": { "owner": "worker-3f2a", "until": "…" },
  "circuit": { "state": "closed", "failures": 0, "next_probe_at": null }
}
```

`PATCH admin/lanes/{site_id}`: `preset` (`shared` \| `managed` \| `vps` \| `custom`), `max_concurrency` (1–8), `max_batch` (5–50), `rpm_limit` (10–1200), `windows` (≤ 7, Phase 8). Choosing a preset sets the three values (spec §18.4 table); editing a value switches to `custom`. Values are clamped to the hard caps of background-processing §7.2 (batch 50, concurrency 8). `max_batch` is the items a lane sends per class in one tick; **one request still carries at most 25 items** (canonical §17.3), so a batch of 50 (VPS preset) goes out as two apply-batch requests.

`queue` counts are live counts of the lane's open deliveries (bounded by its backlog, cached 30 s); dashboards over time use the hourly `backlog_open_<class>` gauges.

`GET admin/performance` → `{ "hub_concurrency": 8, "priority_weights": { "realtime_reserved_slots": 1, "bulk_max_slots": "C-1", "media_share": 0.5 }, "apply_batch_budget": { "time_ms": 20000, "memory_pct": 75 }, "job_timeout_h": 6, "presets": [ { "id": "shared", "batch": 10, "concurrency": 1, "rpm": 30 }, … ] }`. `PATCH admin/performance` (ui-specification.md §13 A6): `hub_concurrency` (Hub outbound limit, 1–32), `adaptive` (bool, default `true`; when `false` lanes stay at their configured maxima and only `Retry-After`/circuit breaker apply), `priority_weights.media_share` (0.1–0.9), `apply_batch_budget.time_ms` (5,000–25,000; PT-04 forbids requests > 25 s), `apply_batch_budget.memory_pct` (50–85), `job_timeout_h` (1–72), `default_preset` (for new lanes), `quiet_hours` (network default windows; per-lane windows in `PATCH admin/lanes/{site_id}`). The slot rule "realtime always keeps ≥ 1 slot" cannot be disabled.

### 7.11 Destination health and capacity

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/sites/{site_id}/health` | V | Hub |

```json
{
  "site_id": "site_04k2m9qa", "status": "active", "identity_state": "ok", "runner_state": "ok", "runner_type": "wp-cli|wp-cron|async",
  "last_contact_at": "…", "last_heartbeat_at": "…", "skew_s": 1,
  "lane": { "…": "same as §7.10 current" },
  "recent_requests": [ { "at": "…", "kind": "apply-batch", "items": 20, "duration_ms": 3400, "http": 200, "load": "q=3; t=170; m=61" } ],
  "capacity_events": [ { "at": "…", "change": "decrease", "reason": "SVMP-E1007 m=88" } ],
  "jobs_active": [ { "job_id": "job_…", "percent": 44.0 } ],
  "recommendations": [ { "id": "enable_server_cron", "severity": "warning" } ]
}
```

Sources: `svmp_sites`, `svmp_lanes`, last 50 `svmp_attempts` (`site_started`), active job targets. The `lane` block includes capacity now/max, batch, p50/p95, error rate, last load hint and backlog per priority (`queue` as in §7.10), which covers ui-specification.md §13 A5; `GET admin/lanes` returns the same block for all destinations.

**Implemented [P] (0.14.0-beta.1):** `GET admin/health?window=15m|1h|24h` (cap V) answers the Destination health screen: per store, over the chosen window, request counts and errors by code, p50/p95 latency, throughput against the rate limit, lane limits (concurrency and batch with their maximums), circuit breaker and probe state, backlog, the store's load hint (§9.2), clock skew and environment (PHP, HPOS).

### 7.12 Reconciliation (spec §7, §17.3 step 6)

Reconciliation runs as a `reconcile` job (nightly or on demand); results are that job's counters and the deliveries it created (ui-specification.md §13 A7).

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/reconciliation/summary` | V | Hub |
| GET | `admin/reconciliation/issues` | V | Hub |
| POST | `admin/reconciliation/run` | O | Hub |
| POST | `admin/reconciliation/repair` | O | Hub |

- `GET admin/reconciliation/summary?site_id=&after=` → last run per destination and network-wide: `{ "last_run": { "job_id", "finished_at", "state" }, "next_run_at", "by_site": [ { "site_id", "checked", "in_sync", "missing", "outdated", "hash_mismatch", "stock_mismatch", "drift", "repaired", "drift_ratio" } ] }`.
- `GET admin/reconciliation/issues?job_id=&site_id=&kind=missing|outdated|hash|stock|drift|extra&state=open|repairing|repaired&cursor=` → `{ gpid, product_name, site_id, kind, source_version, copy_version, source_stock_seq, copy_stock_seq, drift_fields, repair_delivery_id, repair_status }` (keyset over the job's deliveries and `svmp_map`).
- `POST admin/reconciliation/run` body `{ "site_id": "…" | null, "gpid": "…" | null, "report_only": false }` → `202 { "job_id" }` (site or network) or `{ "delivery_ids" }` (one product).
- `POST admin/reconciliation/repair` body `{ "job_id", "issues": [ { "gpid", "site_id" } ] | null, "kind": [...] | null, "expected_count": 42 }` → creates `reconcile` deliveries (full field set) or a stock reconcile (`stock.set` with the latest `stock_seq`) for the selected issues; `409 svmp_bulk_count_changed` if the count differs. Drift on a one-way copy is repaired by re-sending the source value (overwrite); this needs a `confirm_token` from the issues preview when it would overwrite local edits under `allow_and_keep`.

Drift above the notification threshold raises `alert.reconcile_drift` (spec §13).

**Implemented [P] (0.14.0-beta.1), the Reconciliation screen:** `GET admin/reconcile?view=&site=&page=&per_page=` (cap V) lists the differences per store and per kind — `missing` copies, `outdated` versions, `drift`, `stock` differences and `lookalike` products a store already has under the same SKU — with the run history; `POST admin/reconcile/run` `{ site, repair }` (cap O) starts one reconcile job per source, covering each receiving store once; `POST admin/reconcile/fix` `{ action: "send" | "ignore", items: [ { kind, gid, site_id } ] }` (cap O) sends the current version again or accepts the store's values.

### 7.13 Logs and export

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/logs` · `admin/logs/export` | V | Hub, Node |

Params: `search`, `level[]`, `category[]`, `site_id`, `event_id`, `delivery_id`, `job_id`, `gpid`, `svmp_code`, `request_id`, `after`, `before`, `cursor`. Export: `text/csv; charset=utf-8`, `Cache-Control: no-store`, ≤ 100,000 rows (`413 svmp_export_too_large`), streamed via `rest_pre_serve_request` [K], UTF-8 BOM, CSV-injection protection (security.md §5.4), redacted context. Rate 3/min per user; audit-logged. Node log rows with `category = 'audit'` are excluded unless the user has **A** (spec §9.6).

### 7.14 Audit log

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/audit` · `admin/audit/export` | **A** (`svmp_view_audit`) | Hub, Node |

Audit entries contain IP addresses (spec §9.6), so they need `svmp_view_audit` (administrators by default). Params: `user_id`, `category` (`admin`, `connection`, `rules`, `job`, `system`, `notification`), `action` (e.g. `rules.save`, `relationship.create`, `relationship.mode_change`, `job.create`, `job.cancel`, `site.connect`, `site.disconnect`, `site.pause`, `key.rotate`, `delivery.retry`, `delivery.bulk`, `conflict.resolve`, `product.unlink`, `settings.update`, `export.logs`, `export.audit`, `code.generate`, `notification.sent`), `object_type`, `object_id`, `after`, `before`, `cursor`. Read-only.

### 7.15 Notifications (spec §13)

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/notifications` | V | Hub, Node |
| POST | `admin/notifications/{id}/read` · `admin/notifications/read-all` | V | Hub, Node |
| GET / POST | `admin/notification-channels` | C | Hub |
| PUT / DELETE | `admin/notification-channels/{id}` | C | Hub |
| POST | `admin/notification-channels/{id}/test` | C | Hub |

Channel: `{ "id": "nch_…", "type": "email|slack|teams|webhook", "name", "enabled", "events": ["alert.site_offline", …], "config": { "recipients": ["…"] } | { "url": "https://…" }, "min_severity": "warning" }`. Secrets (Slack/Teams/webhook URLs, signing secret) are write-only and masked on `GET`. Events and throttling in §11.

### 7.16 Settings

| Method | Path | Cap | Role |
|---|---|---|---|
| GET | `admin/settings` · `admin/system` | V | Hub, Node |
| PATCH | `admin/settings` | R (sync group) / C (security group) | Hub, Node |
| GET | `admin/capabilities` · `admin/capabilities/users/{user_id}` | V (own) / C (other users) | Hub, Node |
| POST | `admin/setup/role` | `manage_options` + C | Hub, Node |

`GET admin/capabilities` (A12, read-only) → `{ "caps": [ { "cap": "svmp_view_audit", "grants": "Audit log (contains IP addresses)", "roles": ["administrator"] } ], "current_user": { "id", "caps": ["svmp_view", …] } }`; the per-user form returns the same `caps` list for another user. Capabilities are changed with a role editor or `svmp_capabilities_map`, never through this API.

`POST admin/setup/role` (A13, setup wizard) body `{ "role": "hub" | "node" | "hub_node", "confirm": true }` → creates the role's tables, schedules recurring actions, registers its routes on the next request; `422` if the Hub role is requested without `SVMP_ENCRYPTION_KEY` (spec §9.4) and `409 svmp_role_set` once a role exists (role changes go through Settings → Advanced with a typed confirmation). The Hub+Node choice shows the larger-attack-surface warning (spec §2).

**Implemented [P] (0.11.0-beta.1):** `GET admin/setup` (cap V, every role) → `{ "role", "site_id", "identity_state", "paired", "dedicated_key", "https", "action_scheduler", "versions": { "plugin", "wp", "wc" } }` — never key material; the suggested `SVMP_ENCRYPTION_KEY` value is generated in the browser and never crosses the wire. `POST admin/setup/role` (cap C) accepts `role: "hub" | "node"` only (no `confirm` field; `hub_node` arises by pairing a Hub as a store), is idempotent for the current role, answers `401 E2009` for Hub without the dedicated key and `409 E3002` once a different role is configured; it sets the role, runs the migrator and audits `site.role_set`.

| Key | Range | Group | Default |
|---|---|---|---|
| `retry.max_attempts` | 1–15 | sync | 8 (≈ 4 h 15 m; 15 ≈ 19 h; spec §7) |
| `conflict.window_s` | 5–600 | sync | 30 |
| `reconcile.schedule` | `off`, `nightly`, `weekly` + hour | sync | nightly 02 |
| `media.max_mb` | 1–10 | security | 10 (spec §6.5 maximum) |
| `downloads.enabled` | bool | security | `false` (spec §9.6) |
| `retention.node_log_days` | 14–90 | security | 14 |
| `retention.audit_days` | 365–2555 | security | 365 |
| `logging.level` | `error` … `debug` | sync | `warning` (debug auto-reverts after 24 h [P]) |
| `audit.ip_mode` | `full`, `truncated`, `none` | security | `full` [P] |

Inbox retention is not a setting (fixed ≥ 30 days, spec §10). `GET admin/system` reports constants (`SVMP_ENCRYPTION_KEY` present, `SVMP_ALLOW_PRIVATE_HOSTS`, `SVMP_DEV_ALLOW_HTTP`), key-check state and runner state, never key values. Lane and performance settings are in §7.10.

### 7.17 Coverage of ui-specification.md §13 gaps

| # | Resolution in this document |
|---|---|
| A1 | §7.9: `GET/POST admin/jobs`, `POST admin/jobs/{id}/{pause\|resume\|cancel\|run\|recover\|restart}` |
| A2 | Bulk delivery operations renamed to `admin/bulk-operations/{op_id}` (§7.2); `admin/jobs/{job_id}` is only for spec §17 jobs |
| A3 | §7.9 wizard drafts `admin/jobs/drafts/{draft_id}` |
| A4 | §7.7 relationships CRUD, preview, activate/pause/resume |
| A5 | §7.10 lane object, §7.11 `admin/sites/{site_id}/health` |
| A6 | §7.10 `admin/performance` keys |
| A7 | §7.12 `admin/reconciliation/{summary,issues,run,repair}` |
| A8 | `job_id` filter on `admin/deliveries` and `admin/failures` (§7.2, §7.3) |
| A9 | `GET admin/deliveries/export` (§7.2) |
| A10 | `by_site[].buckets_24h` in `admin/dashboard/metrics` (§7.1) |
| A11 | `GET admin/local-products` (§7.5) |
| A12 | `GET admin/capabilities` (§7.16) |
| A13 | `POST admin/setup/role` (§7.16) |
| A14 | Dropped: no "transfer primary products" on disconnect in v1 (§7.6) |
| A15 | Audit endpoints require `svmp_view_audit` (§7.14, spec §9.6) |
| A16 | `notifications_unread` in the dashboard metrics and feed payloads (§7.1) |

### 7.18 Reset: start over (0.14.0-beta.4) [P]

| Method | Path | Capability | Roles |
|---|---|---|---|
| GET | `admin/reset` | `manage_options` and `svmp_manage_connections` | any |
| POST | `admin/reset` | `manage_options` and `svmp_manage_connections` | any |

**`GET admin/reset`** → `{ role, websites: [ { name, url } ], hub: <hub URL> | null, has_data, last_reset: { at, by, hub? } | null }`: what a reset would do here. `websites` are a Hub's connected stores (`pending`, `active`, `offline`; its own shop excluded), `hub` a store's Hub (unless the Hub is this website), `has_data` whether a role, plugin rows or product sync IDs exist.

**`POST admin/reset`** with `{ "confirm": "RESET" }` (exactly; otherwise `400 SVMP-E3101`, `field: confirm`):

1. A Hub sends `POST /node/reset` (§5.10) to every connected store in parallel (10 s each); a store sends `POST /hub/disconnect` (§6.7) to its Hub. Nothing waits for a website that does not answer: it is reported.
2. This website is wiped: pending scheduled actions of group `svmp` unscheduled; every `svmp_` option deleted (role, site ID, keys, settings, caches) except `svmp_db_version`, `svmp_activated_at` and `svmp_last_reset`, through `delete_option()` so object caches follow; `svmp_` transients deleted; every plugin table emptied (`TRUNCATE`, or `DELETE` without the DROP privilege); `_svmp_` post and term meta and `svmp_` user meta deleted, with their object caches. Products, images, categories and orders are not touched.
3. `svmp_last_reset = { at, by: <user display name> }` is written.

Answer `200 { websites: [ { name, url, reset } ], hub: { url, told } | null }`. The site is then unconfigured with a new site ID on its next request: the console opens on the first-run screen with the reset note, and connecting again works as on a fresh install. Products whose sync IDs were removed are plain WooCommerce products again, so a new initial sync links them by SKU (export `link` mode lists products without `_svmp_gpid`, §5.6) instead of duplicating them. CLI: `wp svmp reset [--yes]`.

---

## 8. Status codes and retry classification

Classification order (spec §7):

1. Parseable error envelope with `data.svmp_code` → the code's class (spec §11, §21).
2. Else HTTP status: temporary = network error, timeout, 408, 429, 500/502/503/504; permanent = 400, 401, 403, 404, 409, 413 (after splitting), 422.
3. Anything else (3xx, 418) → permanent `SVMP-E5999`.

| HTTP | `svmp_code` | Class | Effect |
|---|---|---|---|
| 200/201/202 | — | success | Body decides |
| 200 (apply-batch item) | E1008 | temporary | Item re-queued without an attempt; capacity decrease |
| 400 | E3101, E3102 | permanent | `needs_admin` |
| 401 / 403 | E2001, E2002, E2003, E2004, E2007, E2008, E2009 | permanent, site-level | **whole lane `held`** (reason `auth`); no per-item dead-letter, no attempts consumed; drains automatically after the admin fix (spec §7) |
| 401 | E2005 | temporary (0.14.0-beta.5; before permanent) | retried with a new nonce: a proxy or CDN that repeats a request makes the copy fail, not the next attempt |
| 403 | E2006 | permanent | single item `needs_admin` |
| 403 / per-event | E2010 | permanent, **not dead-lettered** | event dropped, logged, copy marked Drift (spec §21) |
| 404 | E3301 | temporary while the parent's delivery is not final, else permanent | |
| 408 / timeout | E1002 | temporary | |
| 409 | E3001, E3002, E3003 | permanent | `needs_admin` |
| 409 | E3401 | permanent | `needs_admin`, replay disabled, stock reconcile |
| 413 | — | split, then permanent | `/hub/events` and `/node/apply-batch` halve the batch |
| 413 / per-event | E3106 | permanent | event > 1 MB after gzip: product excluded with a reason (spec §11) |
| 422 | E3103–E3105, E3201, E3204, E5003 | permanent | |
| 423 | `svmp_node_paused` [P] | — | lane `held`, no attempt counted |
| 426 | E5003 | permanent | pairing refused |
| 429 | E1004 | temporary | honour `Retry-After` ≤ 3600 s |
| 429 / 503 | E1007 | temporary | lane halves batch and concurrency (spec §18.4) |
| 500 | E5002 | permanent | `needs_admin` |
| 500 (no code) | — | temporary | a page the plugin did not send (PHP fatal error, host error page): the message names the store's PHP error log; in a batch, items are isolated (§5.3) |
| 403 / 406 / other 4xx (no code) | — | temporary, E1001 (0.14.0-beta.5) | a firewall, security plugin, CDN or the host answered: *The store's server answered instead of Product Sync (HTTP 403, "…", server: …)*; isolated in batches (§5.3). 401 (no code) holds the lane as E2001 (password protection); 404/410 (no code) as E2007 (plugin not active) |
| 508, 520–524 (no code) | — | temporary | overload of the host or CDN: lane halves batch and concurrency |
| 502/503/504 | E1001, E5001 | temporary | |
| 503 | E1006 | temporary | duplicate request still in progress |
| conn/DNS/TLS | E1003 | temporary | |
| local | E1005 | temporary | circuit open → `held` |
| local (job) | E5004 | temporary | job lease lost / stalled; watchdog re-queues |
| local (job) | E5005 | job `failed`, resumable | source unreachable > job timeout (default 6 h) |
| local (delivery) | E5005 | temporary | create of a stock-managed product: the source's snapshot (stock baseline) could not be read; the copy is not created without it |

Every attempt uses a fresh nonce and timestamp while `event_id`/`delivery_id` stay the same (spec §7), so E2005 never hits our own retries.

---

## 9. Rate limits and load hints

### 9.1 Limits

| Scope | Limit | Response |
|---|---|---|
| Hub inbound, per authenticated site | token bucket 20 req/s, burst 60 (spec §9.6); object cache, else `svmp_rate_limits` | `429 E1004` |
| Unauthenticated failures per IP | 30 failed signature checks / 5 min → block 15 min [P] | `429` |
| `/node/pair` per IP | 10 / hour; 5 bad MACs invalidate the code | `429` / `410` |
| Hub outbound, per destination | `rpm_limit` (default 120/min) + adaptive concurrency (spec §18.4) | local wait |
| Hub outbound, global | 8 concurrent requests (spec §18.4) | local wait |
| Node `/node/apply`, `/node/apply-batch` | concurrency guard: max lane concurrency + 1; beyond → `429` (E1004) or `503` (E1007) with `Retry-After` | |
| Node `/node/digest`, `/node/export` | 2 concurrent each | `429` |
| Node `/node/product/{id}/snapshot` | 5 req/s | `429` |
| Admin, per user | 120 req/min; exports 3/min; previews 6/min; site test 6/min/site; connect 10/hour; job progress unlimited but cached 5 s | `429 svmp_rate_limited` |

Limits are filterable (`svmp_rate_limits`, hooks-and-filters.md).

### 9.2 `X-Svmp-Load` (spec §18.4)

```
X-Svmp-Load: q=12; t=850; m=63; l=1.42
```

| Key | Meaning |
|---|---|
| `q` | Inbox queue depth: inbox rows in `processing` + pending `svmp_apply_media` actions [P] |
| `t` | Apply time of this request in ms (batch: mean per item) |
| `m` | Peak memory of this request as % of `memory_limit` |
| `l` | 1-minute load average, only when `sys_getloadavg()` is available |

The Hub treats `m > 85`, a rising `q` over 3 responses, `incomplete: true`, 429/503 or p95 > 10 s as a decrease signal; 5 healthy batches (p95 < 4 s) as an increase step. The response signature covers the body and status, not headers, so `X-Svmp-Load` is unauthenticated. That is acceptable because load hints are advisory and a forged hint can only slow a lane down, never speed it up past `max_concurrency` / `rpm_limit` [P]. Values are clamped (q ≤ 100,000, t ≤ 600,000, m ≤ 100).

---

## 10. Why not WooCommerce webhooks

WooCommerce webhooks POST JSON signed with `X-WC-Webhook-Signature` (base64 HMAC-SHA256 of the body) [V]. We use them only as a reference:

| WooCommerce webhook property | Problem for us |
|---|---|
| Disabled after **5 consecutive failed deliveries** [V] | A short outage would silently stop sync. Our outbox retries ~4 h 15 m, then dead-letters visibly (spec §7). |
| Signature covers the body only; no timestamp or nonce [V] | Replays possible. Ours binds method, route, query, time, nonce and body, and signs responses. |
| No durable outbox; logs keep the last 25 deliveries [V] | No at-least-once guarantee. |
| No idempotency key | Receivers cannot dedupe. Our `event_id` is assigned at outbox insert. |
| REST representation at send time | No version gate or field deltas (spec §5.3). |
| Point-to-point | Every new site needs N webhooks; we use one Hub connection per site (spec §2). |
| No stock-delta semantics | Shared stock needs exactly-once deltas with `stock_seq` (spec §5.3 rule 3). |
| No loop prevention | Applying a copy would fire `product.updated` back. |

---

## 11. Outbound notifications (spec §13)

Email via `wp_mail` to configured recipients, plus optional signed webhooks (Slack, Teams, generic). Alerts only, never product data.

### 11.1 Events

| Event type | Spec §13 trigger | Severity |
|---|---|---|
| `alert.site_offline` | Site offline for more than 15 minutes | critical |
| `alert.site_recovered` | Site recovered | info |
| `alert.needs_admin_increased` | The needs-admin count increased | warning |
| `alert.key_revoked` | A key was revoked | critical |
| `alert.identity_mismatch` | Identity mismatch / suspected copy (E2008), or re-pair required (E2009) | critical |
| `alert.conflict_created` | A conflict was created | warning |
| `alert.reconcile_drift` | Reconciliation drift above the threshold | warning |
| `digest.daily` | Daily digest | info |
| `alert.job_finished`, `alert.job_stalled` [P] | Job reached a final state / was stalled > 15 min | info / warning |

**Throttle:** one message per event type per site per hour (spec §13). Every delivery is recorded in the audit log with `category = 'notification'`. Filterable list: `svmp_notification_events`.

### 11.2 Payload

```json
{
  "id": "ntf_01JAB3M0000000000000000001", "type": "alert.site_offline",
  "occurred_at": "2026-10-16T14:31:20Z", "severity": "critical", "network": "Svmpforge Hub",
  "site": { "site_id": "site_04k2m9qa", "name": "Northwind EU" },
  "summary": "Northwind EU has been offline for 15 minutes.",
  "counts": { "held_deliveries": 41 },
  "link": "https://hub.example.com/wp-admin/admin.php?page=wc-admin&path=/product-sync/sites/site_04k2m9qa"
}
```

Never included: secrets, headers, field values, product descriptions, customer data, admin IPs.

### 11.3 Signature (generic `webhook` channel)

```
X-Svmp-Webhook-Id:        ntf_01JAB3M0000000000000000001
X-Svmp-Webhook-Timestamp: 1792161080
X-Svmp-Webhook-Signature: v1=<hex HMAC-SHA256(secret, id + "." + timestamp + "." + raw_body)>
```

Example: secret `whsec_example_only`, body `{"type":"alert.site_offline","site_id":"site_04k2m9qa"}` → `v1=3885c32d1397fc0a542b2c0962118be422ca2820a24a632a882e9bb2cf3a01e6`. Receivers reject timestamps older than 5 minutes and dedupe on the ID. Slack/Teams use the provider's incoming-webhook URL as the credential (stored encrypted, masked).

### 11.4 Delivery

`wp_safe_remote_post`, timeout 5 s, `redirection => 0`, action `svmp_send_notification`, 3 attempts (1, 5, 15 min). After 20 consecutive failures a channel is marked `failing` and an in-app notification is raised; it is never silently disabled.

---

## 12. Route registration checklist

- Registered on `rest_api_init` with `register_rest_route( 'svmp/v1', … )` [V].
- `permission_callback` always present [V]; never `__return_true`. Signed routes use the verifier (§3.4); admin routes `current_user_can()`.
- `args` for every parameter with `type`, `required`, `enum`/`minimum`/`maximum`/`maxLength`/`pattern`, `validate_callback => 'rest_validate_request_arg'`, `sanitize_callback => 'rest_sanitize_request_arg'` [V; K: helper names].
- Signed bodies validated against a schema **after** the signature check (`rest_validate_value_from_schema()` [K]).
- Signed routes: `show_in_index => false` [K]; responses signed; `Cache-Control: no-store, private`; `X-Svmp-Load` on Node routes.
- ID patterns: `site_[a-z2-7]{8}`; ULID types `(gp|gv|gm|gt|ga|evt|dlv|bat|bop|pr|rot|k|job|drf|rel|cft|ntf|nch|sf|cfl|rul|req|inst)_[0-9A-HJKMNP-TV-Z]{26}`.

---

## 13. Issues found in canonical spec (resolved)

**Resolved in canonical spec v1.2 — see [`spec-review-resolutions.md`](spec-review-resolutions.md).** The original table is kept for traceability (prefix API-I in the resolutions document).

| ID | Canonical § | Problem | Proposed fix | Status |
|---|---|---|---|---|
| I-1 | §9 signing | "path" is undefined. (a) `/wp-json/…` vs `?rest_route=…` give different URL paths for the same route; (b) the query string is not signed, so a MITM/proxy could change `GET /node/digest?page=` parameters (and any future query-param semantics) without breaking the signature. | Sign the REST route (`get_route()`) plus a canonical, sorted query string (§3.2). Update canonical §9 formula text to say `route_and_canonical_query`. | Resolved (§9.2) |
| I-2 | §9 signing | Only requests are signed. The Hub trusts response bodies (`local_id`, `status`) to update `svmp_map`. A TLS-terminating proxy/CDN or compromised intermediary could forge results. | Add response signing bound to the request nonce (§3.6). | Resolved (§9.2 response signatures + `Cache-Control: no-store`) |
| I-3 | §9 nonce store | "transient/object cache plus a DB fallback": transients are not atomic (`get` then `set` races; two concurrent replays can both pass) and on sites without a persistent cache they are rows in `wp_options` (bloat at 20 req/s). No table for nonces is listed in §10. | Use `wp_cache_add()` (atomic with persistent caches) **and** an authoritative `svmp_nonces` table with a unique key + `INSERT IGNORE` on both roles; add the table to §10. TTL 900 s. Record the nonce only after the signature is valid. | Resolved (§9.3, §10) |
| I-4 | §9 pairing | "Both sides derive … a shared secret" does not say from what. If derived only from the code, anyone who ever saw the code (chat, screenshot, support ticket) can compute the secret. | X25519 key agreement authenticated with an HMAC key derived from the code; secret = HKDF of the DH output with both nonces (§5.1). Code never sent on the wire. Add `/hub/pair/complete` key-confirmation step. Available via ext-sodium or WordPress' bundled sodium_compat [V]. | Resolved (§9.1) |
| I-5 | §7 vs §11 | 500 is listed as temporary in §7, but `E5002` (apply exception) is "needs admin" in §11. A Node returning 500 for E5002 would be retried 8 times. | Classify by `svmp_code` first, HTTP second (§8). | Resolved (§7) |
| I-6 | §6 step 6 / §9 SSRF | "a node only fetches media from the registered host of the event's `source_site`". Many stores serve images from a CDN or offload host (different hostname), so media would always fail with `E4105`. | Per-site **admin-approved media host list** (≤ 10 hosts, set on the Hub), sent with each media apply. The Node accepts only hostnames, lists the current set read-only and logs every change [P]. Private-IP blocking still applies. | Resolved (§6.5 `source_media_hosts`) |
| I-7 | §6 step 6 | `download_url()` defaults to a 300 s timeout and follows redirects [V/K]; canonical says 30 s. Redirects to a different host bypass the "registered host" rule unless each hop is checked. | 30 s timeout, `redirection => 0`, `limit_response_size`, resolve once and pin a public IP via `http_api_curl` [K]. | Resolved (§6.5: 30 s, no redirects, DNS-pinned) |
| I-8 | §9 secrets at rest | Fallback key derived from `AUTH_KEY` + `SECURE_AUTH_SALT`: rotating WordPress salts silently makes every stored secret undecryptable, so all sites disconnect at once. | Store a key-check value and show "Re-pair required"; strongly recommend `SVMP_ENCRYPTION_KEY` (security.md §6). | Resolved (§9.4: key check value, E2009; constant required on the Hub) |
| I-9 | §10 | Pairing codes and rate-limit counters have no storage defined. | Codes: option holding the derived key; rate limits: object cache or a non-autoloaded option row per site. | Resolved (§10: `svmp_pairing`, `svmp_rate_limits` tables) |
| I-10 | §5.2 `actor.ref` | Nothing prevents a Node from putting customer names/emails in `actor.ref`. Customer PII would then be stored on the Hub. | Constrain `actor.ref` to `order #…` or null, validated on the Hub. | Resolved (§5.2: `actor` carries internal IDs only — `order_id`, no free text) |
| I-11 | §9 capabilities | No capability is named for viewing the audit log, which contains IP addresses; `svmp_view` (shop managers) would see them by default. | Require `svmp_manage_connections` to view/export audit entries (§7.9). | Resolved (§9.6: new capability `svmp_view_audit`, used in §7.14) |


---

## 14. Sources

- WordPress REST API changes in 5.5 (`permission_callback`): https://make.wordpress.org/core/2020/07/22/rest-api-changes-in-wordpress-5-5/
- `register_rest_route()`: https://developer.wordpress.org/reference/functions/register_rest_route/
- REST API handbook, Adding Custom Endpoints: https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/
- REST API handbook, Authentication: https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/
- REST API handbook, Pagination: https://developer.wordpress.org/rest-api/using-the-rest-api/pagination/
- Application Passwords integration guide: https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/
- `wp_safe_remote_post()`: https://developer.wordpress.org/reference/functions/wp_safe_remote_post/
- `WP_Http::request()` (defaults, `limit_response_size`): https://developer.wordpress.org/reference/classes/wp_http/request/
- `download_url()`: https://developer.wordpress.org/reference/functions/download_url/
- PHP sodium installation: https://www.php.net/manual/en/sodium.installation.php
- WordPress sodium_compat inclusion: https://core.trac.wordpress.org/ticket/45806
- WooCommerce REST API webhooks: https://developer.woocommerce.com/docs/apis/rest-api/v2/webhooks/
