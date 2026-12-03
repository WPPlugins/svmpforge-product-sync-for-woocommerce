# Canonical Technical Specification (Source of Truth)

- **Version:** 1.2-draft
- **Date:** 2026-10-16
- **Status:** Proposed, awaiting owner approval.

Every other document, mockup and test plan must use the names, values and rules here. If you change this file, update the dependent documents in the same change and record it in `docs/change-log.md`.

**What changed in v1.2:** the high-performance requirements update added §15–§21: sync relationships with one-way and two-way modes, per-destination field rules, persistent jobs for initial sync of 100k+ products, the worker model, priorities and adaptive backpressure, server-side progress, and performance targets. Rule 1 in §5.3 now uses incremental field deltas, and §10 lists the new tables.

**What changed in v1.1:** this version includes the specialist review of v1.0. That review raised 60+ issues across nine documents. How each one was resolved is listed in [`spec-review-resolutions.md`](spec-review-resolutions.md). Where a dependent document's "Issues found in canonical spec" section disagrees with this file, **this file wins**.

**Verification labels:**

| Label | Meaning |
|---|---|
| **[V]** | Verified against an official WordPress or WooCommerce source, via search extracts. Direct page access is blocked in this environment. |
| **[K]** | Working knowledge of WordPress/WooCommerce core. Must be re-verified against the source or code reference in Phase 3. |
| **[P]** | Our design decision, pending owner approval. |

## 1. Product definition

| Item | Value |
|---|---|
| Plugin name (working) | Svmpforge Product Sync for WooCommerce. UI short name "Product Sync". [P] |
| Slug / text domain | `svmpforge-product-sync` |
| PHP namespace | `Svmpforge\ProductSync`. PSR-4 via Composer. Vendor dependencies are prefixed with Strauss. Classes use StudlyCaps (for example `Node\Applier\ApplyContext`). |
| Prefix | `svmp_` for functions, options, hooks and tables. Meta keys use `_svmp_*`. |
| REST namespace | `svmp/v1` |
| Admin location | **WooCommerce → Product Sync**: a React page registered with `wc_admin_register_page()`, so it gets the WooCommerce admin header [V]. |
| Plugin headers | `Requires at least`, `Requires PHP: 8.1`, `Requires Plugins: woocommerce` (WP 6.5+ [V]), `WC requires at least`, `WC tested up to` |
| Distribution | One plugin, installed on every website. The site's role (Hub, Node, or both) is chosen during setup. |

## 2. Topology: Hub and Nodes, all WordPress + WooCommerce [P]

- **Node:** every WooCommerce store. A Node:
  - detects local product changes
  - writes a durable **outbox**
  - exposes signed endpoints
  - applies inbound changes through WooCommerce CRUD only
  - keeps an inbox (deduplication), its local logs and its local audit log
- **Hub:** exactly one per network, running the same plugin in the Hub role. Recommended: a dedicated WordPress + WooCommerce install with no storefront. A store may also act as Hub and Node; this is allowed for small networks, and the UI shows a warning about the larger attack surface and shared resources.
- **The Hub owns:**
  - the site registry and the global identity map (including the attribute taxonomy identity)
  - the event log and the versioned rules
  - per-destination delivery lanes, retries and dead-letters
  - conflicts, metrics and dashboards
- **No point-to-point links.** Each Node knows only the Hub. Adding a store adds one connection.
- **Background processing:** Action Scheduler, bundled with WooCommerce [V], on both the Hub and Nodes.
  - Action Scheduler defaults to 25 actions per batch, 1 concurrent batch and a 30 s time limit, and recommends WP-CLI for throughput [V].
  - A real runner (`wp action-scheduler run` from system cron, or `DISABLE_WP_CRON` plus a system cron) is **required on the Hub** and recommended on Nodes.
  - Without one, latency depends on traffic and loopback requests. This is a documented limitation.
- **Honest scale envelope:** about 2–25 stores for a WordPress Hub. The design target is 100k+ products per store (§20). Until PT-02 to PT-06 pass, the documented envelope stays at about 50k products per store. These are estimates to validate in the Phase 10 load tests, not promises. The Hub↔Node REST contract is the same whatever the Hub is built on, so a non-WordPress Hub could replace it later without changing Nodes.
- WooCommerce must be active on the Hub. This gives one menu location and one code path, and lets the Hub resolve taxonomies and tax classes.

## 3. Compatibility targets [P] (D-10)

| Component | Minimum | Tested up to (release target) | Notes |
|---|---|---|---|
| PHP | 8.1 | 8.4 | Below 8.1 activation is refused with a clear admin notice. WooCommerce 11.6 (Feb 2027) requires PHP 8.1 [V]. |
| WordPress | WooCommerce's minimum at release, at least 6.9 | 7.0.x | WooCommerce follows an **L-1** WordPress support policy [V]. WC 11.2 requires WP 7.0 [V]. |
| WooCommerce | 10.8 | 11.x | WC 10.8 requires WP 6.9 [V]. Classic product editor only: the editor beta was removed in WC 11.0 [V]. |
| MySQL / MariaDB | 8.0 / 10.6 | — | InnoDB (required for the transactions in §5.6), utf8mb4 |
| HPOS | Declared compatible (`custom_order_tables`) | — | Order items are read only through WC APIs. Declared with `FeaturesUtil::declare_compatibility` in `before_woocommerce_init` [V]. |
| Cart/Checkout blocks | Declared compatible (`cart_checkout_blocks`) | — | The plugin produces no storefront output. |
| Multisite | Each sub-site can be a Node (activated per site). No network activation in v1. | — | Needs testing |

## 4. Identity

| ID | Format | Assigned by |
|---|---|---|
| `site_id` | `site_` + 8 base32 characters | Hub, at pairing |
| GPID (product) | `gp_` + ULID | Hub, on the first intake. **Returned in the intake result.** The source then stores `_svmp_gpid` inside `ApplyContext`. |
| GVID (variation) | `gv_` + ULID | Hub, returned per variation |
| Media | `gm_` + ULID, plus `sha256` | Hub |
| Term / attribute taxonomy | `gt_` + ULID (terms), `ga_` + ULID (attribute taxonomies) | Hub, kept in `svmp_term_map` |
| `event_id` | `evt_` + ULID | Node (origin), at outbox insert |
| `delivery_id`, `rule_set` version, `conflict_id` | `dlv_`, `rul_`, `cfl_` + ULID | Hub |

**Node meta on product and variation posts:**

| Key | Meaning |
|---|---|
| `_svmp_gpid` | Global product (or variation) ID |
| `_svmp_role` | `source`, `copy` or `detached` |
| `_svmp_source_site` | `site_id` of the source store |
| `_svmp_source_id` | Product ID on the source store |
| `_svmp_version` | Last emitted version (source) or last applied version (copy) |
| `_svmp_stock_seq` | Last applied stock sequence number |
| `_svmp_modified_fields` | Fields edited locally on a copy |
| `_svmp_exclude` | Per-product exclusion setting |
| `_svmp_hash` | sha256 of the last synced snapshot |
| `_svmp_field_hashes` | Per-field hashes of the last emitted or applied state (Phase 5; data-model §8) |
| `_svmp_dirty` | Change marker written synchronously (see §5.3) |
| `_svmp_stock_baseline` | Last stock value known to the plugin. Updated after every emitted or applied stock change, and used to compute fallback deltas. |

Attachments carry `_svmp_gpid` and `_svmp_sha256`. Terms carry `_svmp_gtid`.

**Meta that must not be copied:**
- **Duplicate:** `woocommerce_product_duplicate_before_save` [K] strips all `_svmp_*` meta from the duplicate.
- **CSV import:** `_svmp_*` columns are ignored.

**Initial linking:**
- Products and variations are matched by exact SKU (after trimming) within the same product type. Variations are matched within their linked parent.
- Ambiguous or duplicate matches go to "Needs review" and are never linked automatically.

**Lookups on Nodes:**
- The Hub sends `target_local_id` and resolved references (`refs`: local IDs for terms, attributes, media, upsells, grouped children) with every apply request.
- Nodes therefore never scan meta by value on the hot path. A local lookup table `svmp_local_map` (`gpid`, `local_id`, `kind`) exists for reconciliation and digests.

## 5. Events

### 5.1 Types

- `product.created`, `product.updated`, `product.trashed`, `product.restored`, `product.deleted`
- `variation.created`, `variation.updated`, `variation.deleted`
- `stock.adjusted`, `stock.set`
- `media.updated`
- `term.updated`

### 5.2 Envelope

```json
{
  "event_id": "evt_01JA…", "type": "product.updated", "schema": 1,
  "emitting_site": "site_01ab…", "source_id": 10233, "gpid": "gp_01JA…|null", "gvid": null,
  "version": 4, "base_version": 3,
  "occurred_at": "2026-10-16T14:31:20Z",
  "actor": { "type": "user|system|order|rest|cli|import", "id": 12, "order_id": 20931 },
  "changed_fields": ["regular_price", "images"],
  "snapshot": { },
  "stock": null
}
```

- `emitting_site` is the authenticated sender. It is the source store for product events, and can be any store for stock events.
- `actor` never contains customer personal data. Only internal IDs are allowed.
- `stock`, for stock events only: `{ "target": "gp_…|gv_…", "delta": -2, "set": null, "base_stock_seq": 118, "reason": "order|refund|cancel|manual|pos|unknown" }`.

### 5.3 Rules

1. **Incremental field deltas plus a Hub canonical state** (revised in v1.2; see §17.4).
   - **Node → Hub:** an event carries the *values of changed fields only*, plus a `field_hashes` map (sha256 per sync-eligible field) of the source's current state.
   - **Hub:** keeps a canonical state per GPID in `svmp_product_state`: field values (compressed), and for each field the source version in which it last changed.
   - **Hub → destination:** sends only the fields that changed after that destination's applied version, filtered by that destination's field rules (§16).
   - **Self-healing:**
     - If the Hub's merged state disagrees with the source's `field_hashes`, or a field is missing, the Hub requests a full snapshot from the source (`GET /node/product/{id}/snapshot`).
     - A destination with no applied version, or a reconcile request, receives the full eligible field set.
   - Processing stays order-tolerant and idempotent, because versions are monotonic and each apply is keyed by `event_id`.
   - **No-op suppression:** the Node compares each incoming value with the stored `_svmp_hash` and skips unchanged fields, so it makes no DB write and fires no save hooks when nothing changed.
2. **Versioning.**
   - The source increments `_svmp_version` per product, and per variation, on each emitted change.
   - A destination applies a snapshot only if `version > applied version`. Otherwise it acknowledges with `skipped_stale`.
   - Only the source emits versions. Conflict resolutions are sent to the source, which applies them and emits v+1.
3. **Stock under the shared-stock model (default):**
   - `stock_quantity` in a snapshot is used **only on create and initial link**. It sets the copy's baseline together with `_svmp_stock_seq`. After that, product snapshots never overwrite stock.
   - Every stock change on any store becomes a `stock.adjusted` event with a signed delta:
     - order reduce and restore: `woocommerce_reduce_order_item_stock`, `woocommerce_restore_order_item_stock` [K]
     - refund restock: `woocommerce_restock_refunded_item` [K]
     - the fallback `woocommerce_product_set_stock` / `woocommerce_variation_set_stock`, as the new value minus `_svmp_stock_baseline`, for POS, ERP, admin order edits and similar
   - An admin typing a quantity on the edit screen produces `stock.set`.
   - The Hub assigns a monotonic `stock_seq` per stock target. Deltas are applied in sequence order. A `stock.set` with `base_stock_seq = n` is rebased: the destination applies `set + Σ deltas with seq > n` that it has already applied.
   - One sale never produces two events. *Implementation note (verified in WooCommerce 10.8 source, Phase 5):* `wc_update_product_stock()` fires `woocommerce_*_set_stock` **before** `woocommerce_reduce_order_item_stock` / `woocommerce_restore_order_item_stock`, so an "order context" flag set by the order hook would arrive too late. Instead the `*_set_stock` listener writes the delta at once (reason `unknown`), and an order or refund hook that follows in the same request only adds the reason (`order`, `cancel`, `refund`) and the order ID to that event. A product **saved** with `stock_quantity` among its changes (edit screen, Quick Edit, REST, CSV) is a `stock.set`.
   - **Exactly-once:** the stock update (`wc_update_product_stock( $p, $n, 'increase'|'decrease'|'set' )` [V]) and the inbox insert run in **one DB transaction** on the destination.
   - A delta older than the destination's inbox retention is refused with **SVMP-E3401** (stale stock delta, permanent). Its delivery becomes `needs_admin`, a stock reconcile is triggered, and manual replay of it is disabled.
   - The stock model applies only to items with *Manage stock* on. Stock status and backorders follow field ownership.
   - **Source-authoritative model:** only `stock.set` from the source is used. **Independent model:** stock is not synced.
   - WooCommerce 11.0+ restores stock when an order moves to Failed [V]. The plugin reproduces whatever WooCommerce does, so this is version-dependent behaviour, not a sync rule.
4. **Loop prevention, in layers:**
   - (a) Inbound applies run inside `ApplyContext::run()`, and every listener ignores changes made inside it.
   - (b) A copy never emits product events for fields it does not control. Local edits only update `_svmp_modified_fields`. Stock deltas are the only exception.
   - (c) The Hub rejects an event whose `emitting_site` is not the authenticated sender, and never routes an event back to its emitting site.
   - (d) Inbox dedupe on `event_id`.
5. **Durable capture:**
   - The change hook synchronously writes `_svmp_dirty` and an outbox row in state `collecting`, coalesced per GPID.
   - On `shutdown` the row becomes a `ready` snapshot.
   - A 5-minute sweep promotes leftover `collecting` rows. A PHP fatal error therefore cannot lose a change.
   - Stock deltas are written as `ready` immediately and are never coalesced.
6. **Unsupported product types** (subscriptions, bundles and others without an adapter) are **excluded up front** with a reason. They are not failed. E3103 is used only if a linked product's type changes to an unsupported one.

### 5.4 Change detection hooks [K, verify each in Phase 3]

| Group | Hooks |
|---|---|
| Products | `woocommerce_new_product`, `woocommerce_update_product` |
| Variations | `woocommerce_new_product_variation`, `woocommerce_update_product_variation`, `woocommerce_before_delete_product_variation` |
| Lifecycle | `woocommerce_before_delete_product`, `wp_trash_post`, `untrashed_post`, `before_delete_post` (fallback, filtered by post type) |
| Stock | §5.3 rule 3 |
| Terms | `created_term`, `edited_term`, `delete_term` for `product_cat`, `product_tag`, `product_brand` and `pa_*` |
| Attribute taxonomies | `woocommerce_attribute_added`, `woocommerce_attribute_updated`, `woocommerce_attribute_deleted` |
| Duplicate / import guards | §4 |

Direct SQL or meta writes that bypass WooCommerce CRUD are not detected. Nightly reconciliation catches the resulting drift.

## 6. Delivery pipeline

1. **Node outbox → Hub.**
   - Action Scheduler action `svmp_push_outbox` (group `svmp`) POSTs batches to `POST /svmp/v1/hub/events`.
   - Batches hold at most 20 events **and** at most 1 MB. On a 413 response the batch is split in half.
   - Each result is `accepted{gpid,gvids}`, `duplicate{gpid}` or `rejected{code}`.
   - Outbox rows stay until accepted. Sent rows are kept 7 days.
2. **Hub intake**, in one transaction:
   - insert the event (`event_id` is unique)
   - resolve or assign the GPID/GVID
   - assign `stock_seq` to stock events
   - evaluate the rule set version
   - create one `svmp_deliveries` row per destination, with status `pending` or `excluded{rule_id}`
3. **Lanes.**
   - Each destination has one lane, driven by the Action Scheduler action `svmp_dispatch_lane` in group `svmp-lane-{site_id}`, unique per group.
   - A lane sends up to `svmp_lane_concurrency` requests (default 3) in parallel within one action, using the WordPress Requests library's multi-request support [K].
   - **Ordering key** = the parent GPID, so variation events wait behind their parent.
   - The lane never dispatches version N+1 for a key while N is `processing`.
4. **Reaper:** deliveries stuck in `processing` for more than 5 minutes return to `pending`. The same event ID makes this safe.
5. **Apply on the Node, in two phases.**
   - `POST /node/apply` with `phase: "fields"`:
     - check the inbox (a known `event_id` returns the stored result; a request still in progress returns 503 with **SVMP-E1006**, which is temporary)
     - validate, map with `refs`, and save through WC CRUD inside `ApplyContext`
     - return `applied | skipped_stale | skipped_excluded | failed` plus `local_id`, `applied_version` and warnings
   - If the event has media, the Hub then sends `phase: "media"`, and the result can be `applied | partial | failed`.
   - Media steps:
     - download with `wp_safe_remote_get`: timeout 30 s, **no redirects**, DNS-pinned to the resolved public IP
     - allowed hosts: the source's registered host plus that source's admin-approved media/CDN hosts, sent by the Hub as `source_media_hosts`
     - check type and size with `wp_check_filetype_and_ext` (jpg, jpeg, png, gif, webp, avif; 10 MB maximum)
     - check the sha256 the source sent. A CDN or image optimizer in front of the source can serve the same picture with other bytes (re-compressed or converted): such a file is kept when it is a complete image of an allowed type, and reported with the item (`note: served_differently`). A web page instead of the image (a firewall or bot protection), or a download that stopped early, fails with **SVMP-E4101** and says which. The download asks for the original format first (`Accept: <mime>, image/*;q=0.8`) and `Cache-Control: no-transform`.
     - store with `media_handle_sideload`, de-duplicated by `_svmp_sha256`
6. **Apply security context:**
   - Applies run with **no user switch**. The signed channel is the authorization.
   - Descriptions are always filtered with `wp_kses_post`, whatever the sender.
   - Applies never call `wp_set_current_user()` to an administrator.
7. **Ack.** The Hub updates the delivery, `svmp_map` and attempts. Responses are verified with the response signature (§9).

### 6.1 Statuses

**Delivery statuses:**

| Status | Final? | Meaning |
|---|---|---|
| `pending` | no | Waiting to be sent |
| `processing` | no | Being sent now |
| `succeeded` | yes | Applied at the destination |
| `partial` | no while a media error is temporary, yes once it is permanent | Fields applied, some media failed. The media part is retried. The fields are never re-applied. |
| `retry_scheduled` | no | Temporary failure; will be retried |
| `held` | no | Lane circuit open, site offline, paused, or identity suspect |
| `needs_admin` | no | Dead-letter: permanent error, or retries exhausted |
| `conflict` | no | Waiting for conflict review |
| `awaiting_approval` | no | Deletion waiting for approval |
| `excluded` | yes | Matched an exclusion rule |
| `paused` | no | Delivery or site manually paused |
| `cancelled` | yes | Cancelled by an admin |
| `skipped_stale` | yes | An equal or newer version was already applied |

**Copy statuses shown in the UI:** In sync · Modified copy · Drift (changed outside sync, reported by digest or heartbeat) · Partially synced · Pending · Processing · Retrying · Needs admin · Conflict · Excluded · Paused · Detached.

**UI wording:** "Failed" is used only for the umbrella count, which is `retry_scheduled` + `needs_admin`.

## 7. Retries, circuit breaker, heartbeat [P]

- **Classification:** by `svmp_code` first, then by HTTP status. For example, HTTP 500 carrying E5002 is permanent.
- **Temporary errors:** network, timeout, 408, 429, 500/502/503/504 without a permanent code, E1006, E5001, E4101, and E3301 while the parent's delivery to that site is not final.
- **Backoff:** 1, 2, 4, 8, 16, 32, 64, 128 minutes, then **128 minutes for every later attempt** (cap), each with ±20% jitter.
  - The default is 8 attempts, about **4 h 15 m** in total.
  - Configurable from 1 to 15 attempts; 15 attempts take about 19 h.
  - Rule: the total retry horizon must always be shorter than the inbox retention (§10).
- **429:** honour `Retry-After`, capped at 1 h.
- **Permanent errors go straight to `needs_admin`:** 400, 404 (route), 409, 413 after splitting, 422, and every E3xxx not listed as temporary.
- **Site-level authentication or identity errors** (E2001, E2002, E2003, E2004, E2007, E2008, E2009) **hold the whole lane** (`held`, reason `auth`). Items are not dead-lettered one by one. Once an admin fixes the connection, the lane drains automatically. E2006 (permission or route) and E2010 apply to a single item.
- **Manual retry** resets the attempt count, keeps the same `event_id` and `delivery_id`, and is blocked for stale stock deltas (E3401).
- **Circuit breaker per lane:** 5 consecutive temporary failures within 10 minutes opens the lane (`held`). A probe (`GET /node/health`, signed) runs every 2 minutes, and success drains the lane in order.
- **Heartbeat:**
  - Nodes send `POST /hub/heartbeat` every 60 s. Any signed Node → Hub request also counts as a heartbeat.
  - A site with no contact for 3 minutes **that also fails a probe** is shown as `offline`.
  - If heartbeats are missing but probes succeed, the site is shown as "Background runner may be missing". Lanes are only held by the circuit breaker, never by missing heartbeats alone.
- **Reconciliation:** nightly, configurable, using a signed digest `GET /node/digest?page=` that returns `gpid, version, hash, stock, stock_seq`. Mismatches create `reconcile` deliveries or stock reconcile (`stock.set` with the latest `stock_seq`). It can also be run on demand for one product or one site.

## 8. Conflicts [P]

- **What counts as a conflict:** two events for the same GPID and field, from different emitting sites, within the window (default 30 s), where the later event's `base_version` is lower than the latest applied version. Only possible for fields in a `two_way` relationship's `incoming_fields` (§15), and for `stock.set`. One-way relationships cannot produce conflicts, because reverse edits are rejected with E2010.
- **Policies:**
  - `source_wins` (default). If the source's change is the older one, the conflict is held for review.
  - `master_wins`, using a designated site
  - `latest_wins`, by `occurred_at`, with the Hub's receive time as tiebreaker
  - `manual`
- **Resolution:** the Hub sends the chosen value to the **source** as a `resolve` apply. The source saves it and emits v+1, which then reaches every copy. The losing values are stored in `svmp_conflicts` (180-day retention).

## 9. Security [P]

### 9.1 Pairing

1. A Node admin generates a one-time code (128-bit, 15-minute TTL, single use). The Node stores only `hash(code)` and an ephemeral X25519 private key, encrypted.
2. The Hub admin enters the URL and the code. The Hub calls `POST /node/pair` with its X25519 public key and an HMAC(code, transcript).
3. The Node verifies the HMAC and answers with its public key and HMAC(code, transcript).
4. Both sides derive the shared secret with **X25519 + HKDF-SHA256**, bound to both `site_id`s. The code alone is never enough to compute the secret.
5. `POST /hub/pair/complete` confirms the pairing. Keys have IDs.
6. **Rotation** works from either side, with a 10-minute grace period for the old key.
7. **Re-adopt mode** keeps an existing `site_id`. It is used for Hub disaster recovery.

### 9.2 Signing

- **Canonical string:** `METHOD \n REST_ROUTE \n canonical_query \n timestamp \n nonce \n hex(sha256(body))`.
  - `REST_ROUTE` is the route under `/wp-json`, for example `/svmp/v1/node/apply`. It is the same for pretty and plain permalinks.
  - `canonical_query` has its keys sorted and RFC 3986-encoded.
- **Request headers:** `X-Svmp-Site`, `X-Svmp-Key-Id`, `X-Svmp-Timestamp` (±300 s), `X-Svmp-Nonce` (128-bit), `X-Svmp-Signature` = base64 of the HMAC-SHA256.
- Signatures are compared with `hash_equals`.
- **Responses are signed too:** `X-Svmp-Response-Signature` = HMAC(secret, request nonce + status + sha256(body)). Every signed endpoint sends `Cache-Control: no-store, private`.

### 9.3 Replay protection

- `wp_cache_add` is the fast path. The `svmp_nonces` table, with a unique `nonce_hash` key, is the authority.
- Nonces are kept for 900 s.

### 9.4 Secrets at rest

- Encrypted with libsodium (`sodium_crypto_secretbox`; WordPress ships `sodium_compat` as a fallback [V]).
- Keyed by `SVMP_ENCRYPTION_KEY` in `wp-config.php`. This constant is **required on the Hub**. On Nodes it is strongly recommended; without it the key falls back to a derivation from the salts, and the admin is warned.
- A stored **key check value** detects a changed key or salts. The site then enters "Re-pair required" (**SVMP-E2009**) instead of failing silently.

### 9.5 Identity and clone detection

- Each install fingerprint is a random install ID plus a hash of `home_url`.
- On a mismatch, for example a staging copy, the Node enters "Suspected copy": sync is paused and an admin notice is shown. The admin can re-pair or confirm the move.
- The Hub rejects requests from a different registered host with **SVMP-E2008**.

### 9.6 Other controls

- No WooCommerce REST API consumer keys or Application Passwords are needed.
- **Admin UI:** REST with cookie auth plus the `wp_rest` nonce. Every route has a `permission_callback` capability check [V].
- **Capabilities** (added on activation, filterable through `svmp_capabilities_map`):

| Capability | Grants | Default holders |
|---|---|---|
| `svmp_view` | Dashboards and logs | administrator, shop_manager |
| `svmp_operate` | Retry, resync, pause, unlink | administrator, shop_manager |
| `svmp_resolve_conflicts` | Resolve conflicts | administrator, shop_manager |
| `svmp_manage_rules` | Rules and exclusions | administrator |
| `svmp_manage_connections` | Pairing, keys, disconnect | administrator |
| `svmp_view_audit` | Audit log (contains IP addresses) | administrator |

- **Input:**
  - JSON-schema validation through `register_rest_route` `args`
  - sanitisers: `wc_clean`, `wp_kses_post`, `wc_format_decimal`, `absint`, `sanitize_title`
- **Output:** escaped (`esc_html`, `esc_attr`, `esc_url`). React escapes by default. `dangerouslySetInnerHTML` is forbidden except for `wp_kses_post` previews.
- **SSRF:** follow §6.5. Private, loopback and link-local ranges are blocked unless `SVMP_ALLOW_PRIVATE_HOSTS` is set.
- **Development:** plain HTTP is allowed only with `SVMP_DEV_ALLOW_HTTP` **and** `wp_get_environment_type() === 'local'`.
- **Downloadable product files** are off by default. When enabled, the URL must be on the source host.
- **Rate limit** on Hub intake: a token bucket per site, 20 requests/s with a burst of 60, stored in the object cache with a DB fallback. Nodes return 429 when overloaded.
- **Audit:**
  - The Hub records rules, pause, retry, resolve, connect, disconnect, rotation and unlink, with user, IP, and before/after values.
  - Nodes record their own admin actions in `svmp_node_log` with `category = 'audit'`, kept 365 days. Other node log rows are kept 14 days.
- **Privacy:** no customer personal data is ever synced. Policy text is added with `wp_add_privacy_policy_content`. The audit log has a WordPress personal data exporter and eraser.

## 10. Database tables (`{$wpdb->prefix}svmp_*`, `dbDelta`, option `svmp_db_version`)

| Role | Tables |
|---|---|
| Hub | `svmp_sites`, `svmp_events`, `svmp_deliveries`, `svmp_attempts`, `svmp_map`, `svmp_term_map`, `svmp_rules`, `svmp_conflicts`, `svmp_audit_log`, `svmp_metrics_hourly`, `svmp_nonces`, `svmp_rate_limits` |
| Node | `svmp_outbox`, `svmp_inbox`, `svmp_local_map`, `svmp_node_log`, `svmp_nonces`, `svmp_pairing` |
| Hub (added in v1.2) | `svmp_relationships` (source→destination pairs, mode and overrides), `svmp_product_state` (canonical field state), `svmp_jobs`, `svmp_job_targets` (per-destination counters and checkpoints), `svmp_job_samples` (one progress sample per job per minute), `svmp_lanes` (lease, capacity and backpressure state) |
| Node (added in v1.2) | `svmp_export_cursors` (checkpoint of a discovery or export scan) |

A site that is both Hub and Node has both sets (`svmp_nonces` is shared).

**Retention**, enforced by the daily `svmp_cleanup` action:

| Data | Kept for |
|---|---|
| Events and deliveries in a final state | 30 days |
| Attempts | 30 days |
| Outbox rows once sent | 7 days |
| **Inbox** | **30 days minimum, never configurable lower.** Must exceed the maximum retry horizon (§7). |
| Node log | 14 days |
| Conflicts | 180 days |
| Rule set versions | All kept |
| Audit log | 365 days |
| Hourly metrics | 400 days |
| Nonces | 900 s |
| Jobs, job targets, job samples, export cursors, pairing and rate-limit rows | As proposed in `data-model.md` §11 [P], pending approval along with this spec |

## 11. Error codes (`SVMP-E####`)

**E1xxx: transport and availability (temporary)**

| Code | Meaning |
|---|---|
| 1001 | Destination unavailable (5xx) |
| 1002 | Timeout |
| 1003 | DNS, TLS or connection error |
| 1004 | Rate limited (429) |
| 1005 | Circuit open |
| 1006 | Duplicate request still in progress |

**E2xxx: authentication, authorization and identity (permanent; admin fix)**

| Code | Meaning |
|---|---|
| 2001 | Bad signature |
| 2002 | Clock skew |
| 2003 | Key revoked |
| 2004 | Unknown site |
| 2005 | Replayed nonce |
| 2006 | Permission denied |
| 2007 | Site disabled |
| 2008 | Site identity mismatch or suspected clone |
| 2009 | Encryption key check failed: re-pair required |

**E3xxx: data and validation (permanent unless noted)**

| Code | Meaning |
|---|---|
| 3001 | SKU exists on the destination but is not linked |
| 3002 | Identity mismatch |
| 3003 | GTIN / global unique ID already in use |
| 3101 | Invalid field |
| 3102 | Missing required field |
| 3103 | Unsupported product type (the type changed after linking) |
| 3104 | Tax class missing |
| 3105 | Shipping class missing |
| 3106 | Event too large (> 1 MB after gzip, for example a huge description or meta). The product is excluded with a reason. |
| 3201 | Attribute missing |
| 3204 | Attribute term missing |
| 3301 | Variation parent missing. Temporary while the parent's delivery is not final, permanent after that. |
| 3401 | Stale stock delta |

**E4xxx: media**

| Code | Meaning | Kind |
|---|---|---|
| 4101 | Fetch failed | Temporary |
| 4102 | Not found at source | Permanent, delivery becomes `partial` |
| 4103 | File type not allowed | Permanent |
| 4104 | File too large | Permanent |
| 4105 | Host not allowed | Permanent |

**E5xxx: internal**

| Code | Meaning | Kind |
|---|---|---|
| 5001 | Database error | Temporary |
| 5002 | Apply exception | Needs admin |
| 5003 | Schema/version mismatch: update the plugin | Needs admin |
| 5999 | Unknown | Needs admin |

## 12. Versions between Hub and Nodes

- The envelope carries `schema`. The Hub accepts the current schema S and S-1, and supports Nodes one minor plugin version older.
- **Upgrade order:** the Hub first, then the Nodes, with "Pause all" available.
- A Node that is too old receives E5003, and its lane is held.

## 13. Notifications [P]

- Email via `wp_mail` to configured recipients, plus optional signed outbound webhooks (Slack, Teams, generic).
- **Events:**
  - site offline for more than 15 minutes
  - site recovered
  - the needs-admin count increased
  - a key was revoked, or an identity mismatch occurred
  - a conflict was created
  - a reconciliation found drift above a threshold
  - a daily digest
- Throttled to one message per event type per site per hour. Every delivery is recorded in the audit log under the category `notification`.

## 14. UI framework [P]

- **Stack:**
  - React with `@wordpress/scripts`, `@wordpress/components`, `@wordpress/data`, `@wordpress/api-fetch` and `@wordpress/i18n`
  - `@woocommerce/components` only where stable (for example `SummaryList` / `SummaryNumber` and `TableCard`)
  - dependencies are externalised with the WooCommerce dependency-extraction webpack plugin [V]
- **Charts:** evaluated in Phase 3 (`@woocommerce/components` Chart vs a small library). Requirements: one axis, a table fallback, a colour-blind-safe palette, and status colours reserved for outcomes.
- **Native touch-points in classic PHP:**
  - **Products list:** a "Product Sync" column, a sync-status filter dropdown, row actions (Resync, Sync details) and bulk actions (Resync now, Don't sync, Sync again)
  - **Product edit screen:**
    - a "Product Sync" product data tab (`woocommerce_product_data_tabs` / `_panels` [K])
    - a side meta box
    - read-only rendering, with a note, for source-controlled fields on copies
    - a per-variation status line (`woocommerce_product_after_variable_attributes` [K])
  - **Admin notices:** dismissible and capability-gated
  - **Admin bar:** a connection-status item
  - **Other:** WooCommerce → Status → Tools entries, `wp svmp …` WP-CLI commands, Site Health tests and debug info
- **Style:**
  - WordPress admin colour variables (`--wp-admin-theme-color`, default `#2271b1`)
  - system font stack, 13px base
  - WooCommerce status-pill colours, always paired with a glyph and a text label
  - WordPress list-table conventions: views, `tablenav`, bulk actions with Apply, row actions, and Screen Options for columns

---

# Part B: High-performance requirements (added in v1.2)

## 15. Sync relationships and modes [P]

- **Relationship:** a directed pair `source → destination`, stored in `svmp_relationships`. Fields:

| Field | Meaning |
|---|---|
| `id` (`rel_…`) | Relationship ID |
| `source_site`, `destination_site` | The two stores |
| `mode` | `one_way` or `two_way` |
| `status` | `active`, `paused` or `draft` |
| `incoming_fields` | Two-way only: fields the destination may send back |
| `local_edit_policy` | How local edits on the destination are handled (below) |
| `conflict_policy` | Conflict rule for this relationship |
| `rule_set_id` and override JSON | Field and product rules (§16) |
| `created_by`, `updated_at` | Audit fields |

- **Routing** is the set of active relationships. The Hub never routes along a pair that has no relationship.
- **Mode A, `one_way` (default).**
  - The source is the only writer for every synced field.
  - The destination's edits to source-controlled fields are **never** sent back. Normally the copy never emits them (§5.3 rule 4b). Local drift is reported by field name through the digest and heartbeat (`drift_fields`). E2010 is a backstop for stale rule caches or older plugins: the Hub rejects such an event, and the copy is flagged "Drift".
  - `local_edit_policy` options:
    - `protect_excluded_only` (**default**): source-controlled fields are shown read-only on the destination's edit screen. An edit that slips through another channel (REST, import, another plugin) is overwritten the next time the source changes that field. It is reported as Drift and never pushed back.
    - `allow_and_keep`: the field becomes destination-owned for that product, and later source changes to it are skipped (shown as "Modified copy").
    - `allow_until_next_change`: the local value stays until the source changes that field.
- **Mode B, `two_way`.**
  - The destination may send changes for the fields listed in `incoming_fields` only. The default list is empty, so the admin must choose fields explicitly.
  - A change made on the destination B travels B → Hub, where it becomes a **proposed change**. The Hub runs conflict detection (§8), then forwards it to the **source** A as a `resolve`-type apply. A saves it and emits version v+1, which is distributed to every copy, including B.
  - On B, v+1 is a no-op, because the field hash already matches. One writer (the source) is kept, which makes loops impossible:
    - B's change is not re-emitted by B, because the apply runs in `ApplyContext`.
    - A's re-emission carries A as emitting site, and it is not routed back as a new change.
  - Stock under shared stock is always two-way by nature, through deltas. It is configured separately (§16).
- **Product creation direction:**
  - Products created on B become new primary products of B, routed only along relationships whose source is B.
  - A one-way relationship A→B does **not** send B's own products to A.
- **Overwrite warnings:** the UI shows a confirmation with counts whenever a change would overwrite existing destination data. Examples: switching a field from excluded to synced, changing the mode, or enabling two-way for a field.

## 16. Per-destination field and product rules [P]

- **Rule resolution order (most specific wins):**
  1. product-level setting
  2. relationship override
  3. destination-site defaults
  4. network defaults

  Exclusions always win over inclusions at the same level. The UI marks every value as *Inherited (global)*, *Overridden for this destination*, or *Locked by product setting*.
- **Per destination, the admin can set:**
  - included product types
  - product filters by category, tag, brand, specific products or IDs, SKU pattern, status, stock status, price range, or allow-listed meta
  - field exclusions
  - field mapping (rename or map meta keys, map terms, tax classes and shipping classes)
  - the inventory model: shared, source-authoritative or independent
  - price rules: sync or not, multiplier, rounding, currency guard
  - images: main, gallery, or none
  - categories and tags: sync, map or none
  - attributes and variations: sync all, or only existing terms
- **Excluded field semantics (must hold):** an excluded field is **omitted** from the apply payload. The destination never writes, clears or resets it. Absent never means empty. A test exists for every field type (TC-FX-*).
  - For list fields (gallery, categories, tags, upsells), exclusion keeps the destination's list untouched.
  - For variations, an excluded variation-level field keeps each variation's local value.
- **Field applicability:** the UI shows only fields that apply to the selected product types. For example, the external URL applies only to External products, and variation stock only to Variable products. It also shows only fields with an implemented adapter.
- **Enforcement data:** `svmp_relationships` stores `included_since` per field, and `svmp_product_state` stores a per-field change timestamp. Deliveries that are already behind therefore never back-fill a newly re-included field. Deleting an allow-listed meta key is sent as an explicit `meta_deleted` marker, never as an absent field.
- **Per-field overrides** of `local_edit_policy` are proposed but not yet decided (D-32).
- **Re-including a field** never back-fills automatically. It requires a dry-run preview and an explicit "Apply to existing copies" bulk job.

## 17. Jobs: initial sync, bulk resync and reconciliation [P]

### 17.1 Entity

- **`svmp_jobs`:**

| Field | Meaning |
|---|---|
| `id` (`job_…`) | Job ID |
| `type` | `initial_sync`, `resync`, `reconcile` or `apply_rules` |
| `source_site` | Source store |
| `filter_json` | Product filter for the job |
| `state` | See §17.2 |
| `phase` | See §17.3 |
| `priority_class` | `bulk` by default |
| `created_by`, `created_at`, `started_at`, `finished_at` | Lifecycle timestamps |
| `last_progress_at` | Time of the last recorded progress |
| `lease_owner`, `lease_until` | Worker lease |
| `pause_reason` | Why the job is paused, if it is |
| `error_summary` | Summary of failures |

- **`svmp_job_targets`:** one row per destination per job, with counters:
  - `discovered`, `eligible`, `skipped_by_reason` (JSON)
  - `pending`, `processing`, `succeeded`, `failed_temp`, `failed_perm`, `retrying`, `cancelled`
  - `media_pending`, `media_done`
  - `checkpoint` and the target's own `state`
- **Counter maintenance:** counters are **persisted counters**, updated in the same transaction as each delivery status change. Each worker batches them and flushes once per batch, never once per row. The dashboard never runs `COUNT(*)` over deliveries.
- **Deliveries** gain `job_id` (nullable) and `priority` (0 = realtime, 5 = bulk, 9 = reconcile).

### 17.2 Job states

| State | Meaning |
|---|---|
| `queued` | Created and waiting for a worker |
| `running` | A worker is processing it |
| `paused` | Paused by an admin, or automatically by backpressure, maintenance window or circuit breaker, with a reason |
| `retrying` | Only retries are left |
| `completed` | All items final, none failed |
| `completed_with_errors` | Final; some items `needs_admin` or `partial` |
| `failed` | The job could not continue, for example the source became unreachable for longer than the job timeout, or authentication was lost |
| `cancelled` | Cancelled by an admin |
| `stalled` | Detected by the watchdog: no progress, none of its deliveries sent and an expired lease for 3 minutes while work is due. A job that only waits (for its deliveries' retry times, a store that is held, backed off or in its quiet hours, or a step that keeps failing and shows its error) is not stalled. Each stall is written to the job's history once. |

`stalled` is not final. The watchdog re-queues the worker, and the UI shows "Stalled: awaiting recovery" with the reason, for example "background runner not running".

### 17.3 Phases of an initial sync

1. **Discover.**
   - The source Node scans eligible IDs using **keyset pagination** (`WHERE ID > :cursor ORDER BY ID LIMIT :page` on product posts; ID-only reads). It never uses OFFSET.
   - Pages hold 500 IDs. Each page is checkpointed in `svmp_export_cursors`.
   - The Hub records `discovered` and `eligible` counts, and skip reasons such as type or filter.
2. **Link** (when the destination already has products): SKU and GTIN matching in pages of 500. Ambiguous matches go to review.
3. **Transfer fields.**
   - The source exports snapshots in batches (default 25 products, with variations counted towards a 200-object cap). A parent with more than 200 variations is sent on its own, with its variations in pages of 100 that are applied in order behind the parent.
   - Export is **Hub-pulled** (`GET /node/export`). Assigned GPIDs are returned to the source with `POST /node/export/assign` [P]. The Hub stops pulling while about 2 × concurrency × batch items are already open for any destination of the job, so the backlog per destination stays bounded.
   - The Hub fans them out as `priority = bulk` deliveries.
   - Destinations apply through `POST /node/apply-batch` (≤ 25 items and ≤ 2 MB; per-item results; idempotent per item).
4. **Transfer media:** a separate phase and its own lane share (§18.3). Fields are never blocked by images.
5. **Catch-up.** Changes made on the source during the job flow as normal **realtime** events. They carry higher versions, and stale bulk snapshots are skipped by version (`skipped_stale`). Nothing is lost and nothing is applied twice.
6. **Verify.** A digest comparison (`GET /node/digest`, keyset-paged) between source and destination for the job's scope. Missing or outdated items are listed and re-queued once automatically, then reported.

**Controls:**
- Pause and resume are allowed at any phase.
- Cancel stops new work. In-flight items finish. Created copies stay, and are listed.
- Restart resumes from the checkpoints. "Restart from scratch" re-runs Discover but never duplicates products, because identity is per GPID.

### 17.4 Canonical product state on the Hub

- `svmp_product_state` holds `gpid`, `source_site`, `version`, `fields_blob` (gzip-compressed JSON), `field_versions` (JSON) and `updated_at`.
- Estimated size: about 1–2 KB compressed per product. 100k products ≈ 100–200 MB on the Hub. To be confirmed in the load test.

## 18. Workers, priorities, rate limits and backpressure [P]

### 18.1 Worker model (decision; alternatives evaluated in `background-processing-and-performance.md`)

- **Default:** Action Scheduler as the durable queue and runner on the Hub and on Nodes [V].
- **The Hub requires a server-side runner**, either of:
  - **cron loop mode:** `wp svmp worker --max-runtime=55` every minute from system cron, with `flock` to prevent overlap. A plain per-minute `wp action-scheduler run` cannot meet PT-01.
  - a long-running worker `wp svmp worker --max-runtime=300 --memory-limit=256M`, supervised by systemd or a similar tool on VPS/dedicated hosting
- **Nodes:**
  - With a server cron (recommended): low latency.
  - Without one: work is triggered by inbound Hub requests and by Action Scheduler's async runner. Latency is best effort, and the UI reports "Background runner may be missing".
- **The browser never drives processing.** Admin pages only read state.

### 18.2 Leases and the watchdog

- Each lane and each job worker holds a lease (`lease_until`, default 2 minutes, renewed every batch). Worker leases are separate from the delivery reaper's 5-minute `processing` threshold, which handles a single request that hangs.
- A watchdog (recurring Action Scheduler action, every minute; also invoked on any Hub admin REST call and on heartbeat intake) does three things:
  - marks jobs `stalled` when the lease has expired and there has been no progress for 3 minutes
  - re-queues their workers
  - returns `processing` deliveries older than 5 minutes to `pending`

### 18.3 Priority classes per lane

| Class | Priority | Contents |
|---|---|---|
| realtime | 0 | Incremental changes, stock deltas |
| bulk | 5 | Initial sync and resync |
| reconcile | 9 | Verification and repair |

- The lane scheduler uses **weighted slots**: with concurrency C, realtime may use all C slots, and bulk and media are capped at `max(1, C-1)`. Whenever realtime items are waiting, at least 1 slot is reserved for them.
- Within a slot, realtime is picked first. A bulk job can therefore never starve live updates.
- Delivery ordering per GPID (§6.3) applies across classes, so a newer realtime version supersedes a pending bulk item for the same product, which is then `skipped_stale`.

### 18.4 Adaptive capacity per destination (AIMD)

- **State in `svmp_lanes`:** `concurrency` (1..`max_concurrency`, default max 3), `batch_size` (5..`max_batch`, default 25), `rpm_limit`, `latency_p95_ms`, `error_rate`, `backoff_until`.
- **Increase:** +1 batch step (5 items), then +1 concurrency, after every 5 consecutive healthy batches (p95 apply time < 4 s, no 429/503/timeout).
- **Decrease:** halve batch size and concurrency on 429, 503, a timeout, or p95 apply time > 10 s. Honour `Retry-After`.
- **Node load hints:** each response includes `X-Svmp-Load: q=<inbox queue depth>; t=<apply ms>; m=<memory %>`. The node may include `l=<loadavg>` when `sys_getloadavg()` is available. The Hub treats `m > 85` or a growing q as a decrease signal.
- **Node self-protection:** `apply-batch` enforces a time budget (default 20 s) and a memory budget (stop at 75% of `memory_limit`). It returns the processed subset plus `incomplete: true`, never a timeout.
- **Hub limits:** a per-destination token bucket (`rpm_limit`, default 120 requests/min), and global Hub concurrency (default 8 outbound requests).
- **Windows:** optional maintenance or quiet hours per destination, during which bulk is paused and realtime continues.
- **Presets:**

| Preset | Batch | Concurrency | RPM |
|---|---|---|---|
| Shared hosting | 10 | 1 | 30 |
| Managed WordPress | 25 | 2 | 120 |
| VPS / dedicated | 50 | 4 | 300 |
| Custom | — | — | — |

### 18.5 Node apply efficiency (WordPress/WooCommerce)

- Inside a batch:
  - `wp_defer_term_counting( true )`, with one recount at the end of the batch [V: designed for imports; effectiveness to be measured]
  - defer variable-product price sync (`WC_Product_Variable::sync`) to once per parent per batch
  - skip unchanged fields (hash compare)
  - clear the runtime object cache between items (`wp_cache_flush_runtime()` where available [K])
  - clear product transients once per product
- Media is applied in its own phase with a lower slot share.
- The plugin never writes to postmeta directly for product data. All writes go through WC CRUD.

## 19. Progress and monitoring [P]

- **Source of truth:** persisted counters (`svmp_job_targets`) and per-minute samples (`svmp_job_samples`: timestamp, succeeded, failed, processing). No browser state, no simulated progress.
- **Derived values:**
  - `percent = (succeeded + failed_perm) / eligible_items`, where `eligible_items` = eligible products × destinations. Skipped products are not eligible, so they are not in the denominator.
  - `rate` = Δsucceeded per minute over the last 5 samples
  - `avg_item_ms` from the lanes
  - **ETA** is shown only after ≥ 5 samples and at least 1% done, and when the coefficient of variation of the rate is below 0.5. Otherwise it reads "Calculating…".
- **Transport:**
  - The React UI polls `GET /svmp/v1/admin/jobs?state=active` and `GET /admin/jobs/{id}/progress` with ETag / `If-None-Match` (304 when unchanged).
  - Interval: 5 s while the tab is visible and a job is running, 30 s when idle, and paused when the tab is hidden (Page Visibility API).
  - One request covers all active jobs (no N requests).
  - WordPress Heartbeat is not used for this, so it is not loaded with extra work [V: Heartbeat ticks are uncacheable admin-ajax requests].
- **States shown:** Queued · Running · Paused (with reason) · Retrying · Completed · Completed with errors · Failed · Cancelled · Stalled, awaiting recovery.
  - Each state has a glyph, a text label and its last change time.
  - The UI always shows "Updated N s ago from server" and states that jobs continue after the browser is closed.

## 20. Performance and reliability targets (provisional; must be demonstrated, D-09) [P]

**Reference environment R1 (to be confirmed with the owner):**
- **Hub:** 4 vCPU, 8 GB RAM, PHP 8.3 FPM (8 workers), MySQL 8 on SSD, Redis object cache, system cron + `wp svmp worker`
- **Each destination:** 2 vCPU, 4 GB RAM, PHP 8.2, managed-hosting-like limits (60 s request timeout, 256 MB memory)

| ID | Target (R1, healthy destination) |
|---|---|
| PT-01 | Realtime latency from source save to destination applied: p50 ≤ 5 s, p95 ≤ 30 s with server cron on source and Hub. Without server cron on the source: best effort, reported, no target. |
| PT-02 | Initial sync of 100,000 simple products (fields only) to 1 destination: ≥ 12 products/s sustained (≈ 2.3 h). Media follows as a separate phase. 100k variable products × 6 variations: ≥ 3 parents/s. |
| PT-03 | During a bulk job, destination storefront p95 TTFB degrades by ≤ 25% and CPU averages ≤ 70%. The Hub stays below 75% CPU. |
| PT-04 | Worker peak memory ≤ 256 MB. No single request runs longer than 25 s. |
| PT-05 | While a bulk job runs, realtime p95 latency stays within 2× the PT-01 values. |
| PT-06 | Fault injection (destination killed, 503s, timeouts, Hub PHP restart, DB restart): 0 lost events, 0 duplicate products, 0 double-applied stock deltas. Jobs resume from checkpoints with ≤ 1 batch of rework per destination. |
| PT-07 | A stalled job is detected within 3 min, and recovered within 2 min of the runner becoming available. |
| PT-08 | Dashboard progress request p95 ≤ 150 ms. Polling adds ≤ 1 request / 5 s per open tab. |

**Claims:** the plugin's documentation states "supports 100k products" only after PT-02 to PT-06 pass on R1, and it publishes the measured results with the environment.

## 21. Error codes added in v1.2

| Code | Meaning | Kind |
|---|---|---|
| E1007 | Destination asked to slow down (load hint or backpressure) | Temporary; lane decreases capacity |
| E1008 | Apply batch incomplete (time or memory budget) | Temporary; the remainder is re-queued |
| E2010 | Change not allowed by the relationship mode: one-way reverse edit, or a field not in `incoming_fields` | Permanent, but not dead-lettered: the event is dropped, logged and the copy is marked Drift |
| E5004 | Job lease lost or stalled | Temporary |
| E5005 | Job source unreachable longer than the job timeout (default 6 h) | Job becomes `failed`; resumable |
