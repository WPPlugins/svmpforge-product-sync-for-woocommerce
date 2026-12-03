# Security Architecture and Threat Model

- **Version:** 0.2-draft
- **Date:** 2026-10-16
- **Status:** Proposed. Awaiting owner approval (Gate G5).
- **Binding source:** `docs/architecture/canonical-spec.md` **v1.2** §9 (Security), §6.5–§6.6 (media, apply context), §7 (retries, lane holds), §10 (retention), §11/§21 (error codes), §15 (relationship modes). This document elaborates it. Issues raised against spec v1.0 are resolved in v1.2; see §13.
- **What changed in 0.2:** aligned with spec §9 as revised in v1.1/v1.2: X25519 + HKDF pairing with `hash(code)` storage and re-adopt mode; signed responses and `Cache-Control: no-store`; `svmp_nonces` table; key check value and "Re-pair required" (E2009); install fingerprint and "Suspected copy" (E2008); E2010 enforcement of one-way relationships; six capabilities incl. `svmp_view_audit`; downloads off by default; `SVMP_DEV_ALLOW_HTTP` only in `local`; `SVMP_ENCRYPTION_KEY` required on the Hub; site-level auth errors hold the lane; negotiated gzip with a decompression cap; new threats for bulk jobs and backpressure.
- **Related:** `api-specification.md` (signing, endpoints), `hooks-and-filters.md` (hooks, CLI), `data-model.md` (tables).

**Labels:** **[V]** verified against an official source (URLs in §14), **[K]** working knowledge, re-verify in Phase 3, **[P]** our proposal.

---

## 1. Scope, assets and trust boundaries

### 1.1 Assets

| Asset | Where | Why it matters |
|---|---|---|
| Per-site shared secrets | Hub `svmp_sites.secret_enc`; Node option `svmp_node_credentials` (encrypted) | Anyone holding one can push events as that site or apply changes to that Node |
| Pairing material | Node `svmp_pairing` (`code_hash`, encrypted ephemeral X25519 private key) | During the 15-minute window it can authenticate a pairing |
| Product catalogue integrity (prices, stock, descriptions, media) | All stores; Hub `svmp_product_state` | Wrong prices/stock = direct financial loss, overselling |
| Relationships and rules | Hub `svmp_relationships`, `svmp_rules` | Control where data goes and which direction is allowed; a malicious change can exfiltrate or overwrite catalogues |
| Admin accounts / capabilities | Each site | Gate every admin action |
| Logs, audit log | `svmp_node_log` (incl. `category = 'audit'`), `svmp_attempts`, `svmp_audit_log` | Payload fragments, IPs, user IDs |
| Server-side network position | Every Node (downloads media) | SSRF pivot into the hosting network |
| Availability of sync and of the storefront | Hub queue, lanes, Node apply | Stock sync outage → overselling; a bulk job could degrade a destination storefront (spec §20 PT-03) |

### 1.2 Trust boundaries

```
 [Admin browser] --cookie+wp_rest nonce--> (B1) [WP admin + svmp/v1/admin/*]
 [Node] --HMAC signed HTTPS, signed response--> (B2) [Hub svmp/v1/hub/*]
 [Hub]  --HMAC signed HTTPS, signed response--> (B3) [Node svmp/v1/node/*]  (incl. Hub-pulled GET /node/export)
 [Node] --HTTPS GET (media, no redirects, DNS-pinned)--> (B4) [Source host / approved media host]
 [Hub]  --HTTPS POST--> (B5) [Email / Slack / Teams / webhook receiver]
 [Other plugins/themes on same WP] (B6) — same PHP process, fully trusted by WordPress
```

B6 is out of scope as an attacker: a malicious plugin on the same site can read any secret. Each WordPress install is as trustworthy as its least trustworthy plugin.

**Key principle:** a Node trusts the Hub for *routing and directives*, never for *code, credentials, or network destinations beyond the approved set*. The Hub trusts a Node only for (a) events about products whose source is that Node, (b) stock deltas from that Node, and (c) proposals for fields listed in a **two-way** relationship's `incoming_fields` (spec §15). Everything else from a Node is rejected with E2006 (wrong sender) or E2010 (relationship mode).

---

## 2. Threat model (STRIDE)

"Spec" points to canonical-spec sections; "API" to api-specification.md.

| # | Threat | STRIDE | Attack | Impact | Mitigations | Residual risk |
|---|---|---|---|---|---|---|
| T1 | **Rogue site injection** | S, T | Fake events to `/hub/events` or fake applies to `/node/apply` | Catalogue overwrite across the network | HMAC per-site secret (Spec §9.2); unknown site `E2004`; `emitting_site` must equal the authenticated sender (`E2006`, Spec §5.3 4c); routing only along active relationships (Spec §15); pairing needs a 128-bit one-time code, 15-min TTL, single use, 5-attempt limit (Spec §9.1) | Theft of a secret (T5) |
| T2 | **Replay** | S, T | Resend a captured request | Duplicate stock deltas, rollback | Timestamp ±300 s (`E2002`); 128-bit nonce, `wp_cache_add` + `svmp_nonces` unique `nonce_hash`, 900 s (`E2005`, Spec §9.3); inbox dedupe per `event_id`; version gate; `stock_seq` ordering and E3401 for stale deltas (Spec §5.3 rule 3) | None material |
| T3 | **MITM / proxy tampering** | T, I | Intercept or alter Hub↔Node traffic, or a caching proxy serves a stale signed response | Altered catalogue data, wrong `local_id` in the map, stale digests | HTTPS + `sslverify` forced; HMAC over method, REST route, sorted query, time, nonce and body (Spec §9.2); **signed responses** bound to the request nonce and status (Spec §9.2, API §3.6); `Cache-Control: no-store, private` on every signed route; `redirection => 0`; the secret is never transmitted (X25519, Spec §9.1) | Compromised TLS endpoint that also holds the secret |
| T4 | **Compromised Node** | S, T, E | Attacker controls one store | Malicious data for products it is source of; stock deltas | Blast radius: only its own products, stock deltas, and two-way `incoming_fields`; it can remove only itself from the network (`/hub/disconnect`, API §6.7); one-way reverse edits rejected with **E2010** (§4.4); every value re-sanitized on each destination (§5); no code, serialized PHP, or URLs outside approved media hosts; "Disable site" (`E2007`, lane held); reconcile shows anomalies; rate limit 20 req/s | Bad data for its own products until detected |
| T5 | **Stolen secret** (DB dump, backup leak) | S | Use a secret from a leaked backup | Impersonate a site | secretbox keyed by `SVMP_ENCRYPTION_KEY` (**required on the Hub**, Spec §9.4); rotation with 10-min grace; immediate revocation on disconnect; per-site secrets | Leak of DB **and** `wp-config.php`; Node installs without the constant (salt-derived key) |
| T6 | **SSRF via media URL** | I, E | Internal URL, redirect, DNS rebinding | Metadata theft, port scans | Only the source's registered host + admin-approved `source_media_hosts` (Spec §6.5); HTTPS; `wp_safe_remote_get` [V]; 30 s, **no redirects**, **DNS-pinned** to the resolved public IP; private/loopback/link-local/CGNAT/ULA blocked unless `SVMP_ALLOW_PRIVATE_HOSTS` (Spec §9.6); 10 MB cap | Approved host itself compromised |
| T7 | **XSS via synced content** | T, E | `<script>` in descriptions, names, terms | Stored XSS in admin/storefront | `wp_kses_post` **always**, whatever the sender (Spec §6.6); `wc_clean` for text; output escaping; no `dangerouslySetInnerHTML` except kses'd previews; applies run with **no user switch**, never as an administrator (Spec §6.6), so `unfiltered_html` never applies | Bugs in the kses allow-list; theme output |
| T8 | **Privilege escalation via admin REST** | E | Low-privilege user calls `admin/*` routes | Change relationships/rules, start jobs, connect a rogue site, read audit IPs | `permission_callback` with specific caps on every route [V]; six caps (§4); relationships/rules/`initial_sync` jobs need `svmp_manage_rules`; connections `svmp_manage_connections`; audit `svmp_view_audit`; `svmp_admin_rest_permission` can only deny | Admin misassigning caps |
| T9 | **CSRF** | T, E | Malicious page drives the admin's browser | As T8 | `wp_rest` nonce enforced by core [V]; classic screens use `check_admin_referer` / `woocommerce_meta_nonce`; destructive actions need typed confirmation; overwrite-causing changes need a preview `confirm_token` (API §7) | None material |
| T10 | **DoS / queue flooding** | D | Floods, oversize or compressed bodies, huge batches | Hub DB growth, blocked lanes | Body limits before signature (1 MB events, 2 MB apply-batch); gzip only when negotiated, decompression capped (zip-bomb guard, API §1.2); E3106 for events > 1 MB after gzip; per-IP failure buckets; per-site bucket 20/s burst 60 (`svmp_rate_limits`); per-destination lanes; circuit breaker; coalescing; retention | Volumetric HTTP attacks (host/WAF) |
| T11 | **Data exfiltration via logs** | I | Logs or exports contain secrets, PII or full payloads | Credential leak, privacy breach | Redaction (§8); payloads not logged at `info`; exports audited and rate-limited; audit IPs only with `svmp_view_audit` (Spec §9.6); retention | `svmp_view` sees product data (by design) |
| T12 | **Malicious files** | T, E | Polyglot images, SVG, huge files; downloadable-file paths | RCE, XSS, disclosure | `wp_check_filetype_and_ext` allow-list jpg/jpeg/png/gif/webp/avif ∩ `get_allowed_mime_types()`; SVG never; 10 MB; `media_handle_sideload`; sha256 dedupe. **Downloadable files are off by default**; when enabled the URL must be on the **source host** (Spec §9.6), `https` only, and pass WooCommerce Approved Download Directories [V] | Image library vulnerabilities |
| T13 | **SQL injection** | T, I, E | Filters, `orderby`, rule conditions, export filters | DB compromise | `$wpdb->prepare()`; enum-mapped `orderby`; `esc_like`; rule conditions compiled from a validated AST; export `filter` validated by schema on the Node; PHPCS `WordPress.DB` | None material |
| T14 | **Repudiation** | R | Admin denies a change | Accountability | Append-only Hub audit log and Node local audit (`svmp_node_log`, `category = 'audit'`, 365 days, Spec §9.6); rule versions all kept (Spec §10); relationship revisions audited | DB super-user |
| T15 | **Rogue Hub** | S | Social engineering: "paste this code into our Hub" | Attacker overwrites the Node's catalogue | Code generated on the Node; optional expected-Hub-URL pin; Node shows the Hub URL after pairing; new relationships start as `draft` and destination overwrites need preview counts; Node can pause receiving or disconnect | Admin error |
| T16 | **Hub compromise** | all | Attacker owns the Hub | Push data to every Node | Nodes accept data only (no code, options, users, non-allow-listed meta, URLs outside approved hosts); deletion policy default `draft`; Node "pause receiving"; dedicated Hub install recommended, warning when the Hub is also a store (Spec §2) | Catalogue vandalism network-wide |
| T17 | **Relationship-mode bypass** | T | A destination (or a plugin on it) edits source-controlled fields via REST/import and the change is pushed back | One-way copy silently overwrites the source and every sibling | One-way: copies never emit product events for fields they do not control (Spec §5.3 rule 4b); the Hub re-checks and rejects with **E2010**, drops the event, logs it and marks the copy **Drift** (Spec §15, §21); two-way: only `incoming_fields`, forwarded as a proposal to the source with conflict detection (Spec §8); filter `svmp_relationship_allows_change` can only narrow | Admin enabling two-way for too many fields |
| T18 | **Clone / staging copy** | S, T | A staging copy of a Node (same secret) starts syncing, or a cloned Hub | Staging edits hit production; double stock deltas | Install fingerprint = random install ID + hash of `home_url` (Spec §9.5); mismatch → "Suspected copy", sync paused, notice; Hub rejects requests from a different registered host with **E2008** and holds the lane; admin must re-pair or confirm the move | Clone that also rewrites `home_url` and install ID (requires DB-level intent) |
| T19 | **Key or salt change** | D | Salts rotated during incident response, or `SVMP_ENCRYPTION_KEY` changed | All secrets undecryptable; floods of E2001 | **Key check value** detects it at boot → "Re-pair required" (**E2009**) instead of silent failures (Spec §9.4); peers see E2009 and hold the lane as a whole (Spec §7) | Re-pairing effort |
| T20 | **Bulk job abuse / storefront degradation** | D, T | An operator starts an `initial_sync` against the wrong destination, or a job overloads a destination | Mass overwrite; slow storefront | `initial_sync`/`apply_rules` need `svmp_manage_rules`; dry-run counts and `confirm_token` for overwrites; jobs created as audited records; adaptive backpressure (AIMD, `X-Svmp-Load`, Node time/memory budgets, presets, quiet hours; Spec §18.4); the Hub stops pulling while ~2 × concurrency × batch items are open per destination (Spec §17.3); realtime always keeps a slot | Wrongly confirmed overwrite |

---

## 3. Mitigation mapping to canonical spec

| Canonical requirement | Threats | Implemented in |
|---|---|---|
| §9.1 one-time code (128-bit, 15 min, single use), `hash(code)` + encrypted ephemeral X25519 key, HKDF bound to both `site_id`s, `pair/complete`, rotation (10-min grace), re-adopt | T1, T5, T15 | API §5.1, §5.8, §6.3; §6 below |
| §9.2 canonical string (REST route + sorted query), headers, `hash_equals`, signed responses, `Cache-Control: no-store` | T1, T2, T3 | API §3 |
| §9.3 nonces: `wp_cache_add` + `svmp_nonces`, 900 s | T2 | API §3.5; data-model §5.0 |
| §9.4 secretbox, `SVMP_ENCRYPTION_KEY` (required on Hub), key check value, E2009 | T5, T19 | §6 below |
| §9.5 install fingerprint, "Suspected copy", E2008 | T18 | §6.6 below |
| §9.6 capabilities incl. `svmp_view_audit`; cookie + `wp_rest`; `permission_callback` everywhere | T8, T9, T11 | §4 below; API §2, §12 |
| §9.6 validation, sanitizers, escaping | T7, T13 | §5 below |
| §6.5 / §9.6 SSRF: approved hosts, 30 s, no redirects, DNS pinning, private ranges | T6 | §7 below |
| §6.6 apply without user switch, `wp_kses_post` always | T7, T8 | §5.1 below |
| §9.6 rate limit 20/s burst 60, DB fallback (`svmp_rate_limits`) | T10 | API §9 |
| §9.6 downloads off by default, source host only | T12 | §7 below |
| §9.6 `SVMP_DEV_ALLOW_HTTP` only in `local` | T3 | §10 below |
| §7 site-level auth errors hold the lane | T18, T19 | API §8 |
| §15 / §21 E2010 one-way enforcement | T17 | §4.4 below |
| §17–§18 job controls, backpressure | T20 | API §7.9–§7.10 |
| §9.6 audit (Hub table + Node `category = 'audit'`) | T14 | API §7.14 |
| §10 retention | T11, privacy | §9 below |

---

## 4. Capability model

### 4.1 Capabilities (spec §9.6)

| Capability | Grants | Default holders |
|---|---|---|
| `svmp_view` | Dashboards and logs | administrator, shop_manager |
| `svmp_operate` | Retry, resync, pause, unlink | administrator, shop_manager |
| `svmp_resolve_conflicts` | Resolve conflicts | administrator, shop_manager |
| `svmp_manage_rules` | Rules and exclusions | administrator |
| `svmp_manage_connections` | Pairing, keys, disconnect | administrator |
| `svmp_view_audit` | Audit log (contains IP addresses) | administrator |

**Installation** [K]: on activation, `get_role( $role )->add_cap( $cap )` for each pair of the filterable `svmp_capabilities_map`; option `svmp_caps_version` re-syncs after updates; removed on full uninstall. Multisite: per sub-site. The `administrator` role always receives all six, so a site cannot lock itself out [P].

### 4.2 Capability × screen × action matrix

✔ = required capability. Product-level actions also require `edit_post` on that product [K]. **V** view, **O** operate, **X** resolve conflicts, **R** manage rules, **C** manage connections, **A** view audit.

| Screen / surface | Action | V | O | X | R | C | A |
|---|---|---|---|---|---|---|---|
| Dashboard | View KPIs, charts, feed | ✔ | | | | | |
| Sync monitor | View deliveries, lanes, saved filters (own) | ✔ | | | | | |
| Sync monitor | Retry / cancel / pause / resume delivery; bulk; pause lane; pause all | | ✔ | | | | |
| Sync monitor | Shared saved filters | | | | ✔ | | |
| Failures | View, redacted diagnostics | ✔ | | | | | |
| Failures | Retry now / retry all (E3401 blocked) | | ✔ | | | | |
| Product details | View relationship, comparison, timeline, effective rules | ✔ | | | | | |
| Product details | Resync / reconcile / unlink | | ✔ | | | | |
| Product details | Product-level settings, exclusions | | | | ✔ | | |
| Conflicts / proposed changes | View | ✔ | | | | | |
| Conflicts | Resolve | | | ✔ | | | |
| Link review | Link / ignore | | ✔ | | | | |
| Websites | View sites, health, capacity | ✔ | | | | | |
| Websites | Test connection, pause / enable | | ✔ | | | | |
| Websites | Connect (code), re-adopt, media hosts, rotate key, disconnect, confirm identity | | | | | ✔ | |
| Relationships | View | ✔ | | | | | |
| Relationships | Create, change mode / `incoming_fields` / policies, activate, delete, preview | | | | ✔ | | |
| Relationships | Pause | | ✔ | | | | |
| Rules (network / site / relationship) | View, effective rules, fields | ✔ | | | | | |
| Rules | Validate, preview, save, restore | | | | ✔ | | |
| Jobs | View, progress, items | ✔ | | | | | |
| Jobs | Create `resync`, `reconcile`; pause / resume / cancel / restart | | ✔ | | | | |
| Jobs | Create `initial_sync`, `apply_rules` (data overwrite risk) | | | | ✔ | | |
| Performance | Lane presets, limits, windows, Hub concurrency | | | | ✔ | | |
| Node: Connection | Generate / revoke code, rotate, disconnect, identity repair | | | | | ✔ | |
| Node: Connection | Pause / resume receiving | | ✔ | | | | |
| Logs | View, search, export CSV (audit rows excluded) | ✔ | | | | | |
| Audit log (Hub and Node) | View / export | | | | | | ✔ |
| Notifications | Read own in-app notifications | ✔ | | | | | |
| Notifications | Configure channels (URLs are secrets) | | | | | ✔ | |
| Settings | Sync group | | | | ✔ | | |
| Settings | Security group (media limits, downloads, retention, audit IP mode) | | | | | ✔ | |
| Settings / store connection | Reset everything (`admin/reset`, type RESET): disconnects every website and deletes all sync data and logs; products stay. Also requires `manage_options` | | | | | ✔ | |
| Products list / edit screen | Status column, meta box, tab | ✔ | | | | | |
| Products list | Resync now / Sync again | | ✔ | | | | |
| Products list / edit screen | Don't sync (exclude) | | | | ✔ | | |
| WooCommerce → Status → Tools | Reset caches | `manage_woocommerce` + O | | | | | |
| WP-CLI | All commands | shell access (audit actor `cli`) | | | | | |

### 4.3 Meta capabilities [P]

| Meta cap | Args | Maps to (default) |
|---|---|---|
| `svmp_resolve_conflict` | `conflict_id` | `svmp_resolve_conflicts` |
| `svmp_operate_site` | `site_id` | `svmp_operate` |
| `svmp_edit_relationship` | `relationship_id` | `svmp_manage_rules` |
| `svmp_start_job` | `job type`, `destination site_id` | `svmp_manage_rules` for `initial_sync`/`apply_rules`, else `svmp_operate` |
| `svmp_exclude_product` | `post_id` | `svmp_manage_rules` **and** `edit_post` |

Integrators can restrict, e.g., a shop manager to one destination's lane through `map_meta_cap`.

### 4.4 Enforcing relationship direction (E2010)

| Layer | Rule |
|---|---|
| Node (copy) | Never emits product events for fields it does not control (spec §5.3 rule 4b). For two-way relationships it may emit only `incoming_fields`. Local edits to source-controlled fields only update `_svmp_modified_fields`. Source-controlled fields are read-only on the edit screen (`protect_excluded_only`, spec §15). |
| Drift reporting | Local drift is reported **by field name** through the digest and heartbeat (`drift_fields`, spec §15) and shown as Drift; it is never pushed back as a change. |
| Hub intake (backstop) | E2010 is a backstop for stale rule caches or older plugins (spec §15). For every product event whose `emitting_site` is not the GPID's source: look up the relationship `source → emitting_site`. One-way, missing, not `active`, or any field outside `incoming_fields` → `rejected{SVMP-E2010}` for those fields (allowed fields of a two-way relationship continue as a proposal). The event is **dropped and logged**, `svmp_map.drift = 1`, metric `events_dropped_e2010`, never dead-lettered (spec §21). |
| Source apply | A proposal reaches the source only as a `resolve` apply; the source remains the only writer and emits v+1 (spec §15). |
| Extension | `svmp_relationship_allows_change` can only narrow. |
| Re-included fields | `included_since` per field on the relationship and per-field change timestamps in `svmp_product_state` stop lagging deliveries from back-filling a re-included field; deleted allow-listed meta travels only as an explicit `meta_deleted` marker (spec §16). |
| Admin changes | Switching to two-way or adding `incoming_fields` requires `svmp_manage_rules`, a preview with overwrite counts and a `confirm_token`; audited as `relationship.mode_change`. |

---

## 5. Data validation, sanitization and escaping

### 5.1 Principles

1. **Validate, then sanitize, then use; escape on output** [V].
2. Signed payloads are validated **after** signature verification and again on each Node before writing; Nodes do not trust the Hub's validation.
3. Reject (`E3101`/`E3102`, 400/422) structural problems; sanitize only free text and HTML.
4. Every inbound value goes through WooCommerce CRUD setters [K].
5. **Applies run with no user switch** (user 0); the signed channel is the authorization; `wp_set_current_user()` is never called with an administrator; descriptions are always passed through `wp_kses_post` whatever the sender (spec §6.6).
6. Absent ≠ empty: excluded fields are omitted and never cleared (spec §16).

### 5.2 Rules per field type

| Field type | Examples | Validation | Sanitization | Storage path |
|---|---|---|---|---|
| Plain text, short | `name`, term names, `alt` | string ≤ 200 (name ≤ 400), no control chars | `wc_clean()` | CRUD setter |
| Rich HTML | `description`, `short_description`, term descriptions, purchase note | ≤ 1 MiB / ≤ 64 KiB; whole event ≤ 1 MB after gzip (E3106) | `wp_kses_post()` always | setter |
| Price / decimal | prices, weight, dimensions | `^-?\d{1,12}(\.\d{1,8})?$` or `''`; prices ≥ 0 | `wc_format_decimal()` | setter |
| Integer | `stock_quantity`, `stock_seq`, deltas, IDs | range-checked (stock ±1e9, delta ±1e6) | `absint()` / `intval()` | setter / `wc_update_product_stock()` |
| Boolean | `manage_stock`, `featured`, … | JSON boolean | — | setter |
| Enum | `status`, `stock_status`, `backorders`, `tax_status`, `catalog_visibility`, `type` | value in WC's list [K] | — | setter |
| Slug | slugs, `tax_class`, `shipping_class` | ≤ 200 after `sanitize_title()`; classes must exist (E3104/E3105) | `sanitize_title()` | setter |
| SKU / GTIN | `sku`, `global_unique_id` | ≤ 100, trimmed; uniqueness (E3001 / E3003) | `wc_clean()` | setter |
| Date | sale dates | RFC 3339 or null | `WC_DateTime` | setter |
| URL | media `src`, external URL, download URL | `https` (media/download), `http(s)` external URL, ≤ 2048, `wp_http_validate_url()` | `esc_url_raw()` | setter / download |
| Global IDs | `gp_`/`gv_`/`gm_`/`gt_`/`ga_`/`evt_`/`dlv_`/`rel_`/`job_` | regex per prefix (API §12) | — | own tables / meta |
| JSON lists | `_svmp_modified_fields`, `_svmp_exclude`, `incoming_fields` | arrays of enum field names / `site_id`s ≤ 200 | rebuilt from validated values | meta / table |
| Custom meta (allow-listed) | `svmp_meta_allow_list` keys | ≤ 3 levels, ≤ 64 KiB; **no** serialized PHP | `wc_clean()` | `update_meta_data()` |
| Export filter (`GET /node/export`) | categories, SKU pattern, status | schema; SKU glob only | rebuilt from validated values | query builder |
| Admin search / `orderby` | | ≤ 100 / enum | `sanitize_text_field()`, `esc_like` | query |
| Rule conditions | `if` tree | schema; SKU glob only, no regex | rebuilt AST | `svmp_rules` |

### 5.3 Escaping (output)

| Context | Function [V] |
|---|---|
| HTML text in PHP templates | `esc_html()`, `esc_html__()` |
| HTML attribute | `esc_attr()` |
| URL | `esc_url()` |
| Inline JS data | `wp_json_encode()` via `wp_add_inline_script()` |
| Rich HTML preview | `wp_kses_post()` at output |
| React | JSX escaping; `dangerouslySetInnerHTML` only for kses'd previews (ESLint `react/no-danger` allow-list) [P] |
| Admin notices with links | `wp_kses()` with a minimal allow-list |
| CLI output | Strip control characters (terminal escape injection) [P] |

### 5.4 CSV export safety

Cells starting with `=`, `+`, `-`, `@`, `\t`, `\r` are prefixed with `'`. UTF-8 with BOM, RFC 4180 quoting, redacted context.

---

## 6. Secrets, pairing, identity

### 6.1 What is stored

| Secret | Size | Where | Format |
|---|---|---|---|
| Site shared secret (per key id) | 32 bytes | Hub `svmp_sites` (`key_id`, `secret_enc`, `prev_*`); Node option `svmp_node_credentials` (autoload off) | `v1:base64(nonce‖box)`; states active / pending_confirm / superseded (grace) / revoked |
| Pairing code | 128-bit | **Never stored.** The Node stores `code_hash = HKDF-SHA256(code, salt "svmp/v1 pair", info "code-key")` in `svmp_pairing` (spec §9.1) | 32 bytes hex |
| Ephemeral X25519 private key (Node, while a code is active) | 32 bytes | `svmp_pairing.eph_private_enc` (spec §9.1) | secretbox; wiped when the row leaves `active` |
| Pending derived secret | 32 bytes | `svmp_pairing.pending_secret_enc`, ≤ 10 min | secretbox |
| Notification secrets (webhook signing secret, Slack/Teams URL) | 32 bytes / URL | Hub channel config | secretbox |
| Encryption key | 32 bytes | `SVMP_ENCRYPTION_KEY` in `wp-config.php` — never in the DB | — |
| Key check value | — | option `svmp_key_check` | secretbox of a fixed string |

**Why `code_hash` is safe enough:** the code has 128 bits of entropy, so the hash cannot be brute-forced. `code_hash` is the HMAC key for the pairing transcript (API §5.1), so a DB reader *during the 15-minute window* could answer a pairing as the Node — but the attacker would also need the encrypted ephemeral private key's key (`SVMP_ENCRYPTION_KEY` or salts) to derive the session secret, and the window is single-use and visible on the Node's Connection screen. The code alone never yields the secret (spec §9.1 step 4).

### 6.2 Pairing (spec §9.1)

1. Node admin (`svmp_manage_connections`) generates a code: 128-bit, Crockford base32, shown once, 15-minute TTL, single use, optional expected-Hub URL, optional "allow re-adoption". The Node creates the X25519 key pair (`sodium_crypto_box_keypair` / scalar mult, sodium_compat [V]) and stores `code_hash` + encrypted private key.
2. Hub admin enters URL and code. The Hub sends `POST /node/pair` with its X25519 public key, a 32-byte nonce and `HMAC(code_key, T1)`; the code is not sent.
3. The Node verifies the MAC (`hash_equals`; 5 failures invalidate the code) and returns its public key, nonce and `HMAC(code_key, T2)`.
4. Both derive `secret = HKDF-SHA256(X25519(priv, peer_pub), salt = hub_nonce‖node_nonce, info = "svmp/v1 site-secret" ‖ hub_site_id ‖ node_site_id ‖ key_id ‖ H(T2))` — bound to both `site_id`s.
5. `POST /hub/pair/complete`, signed with the new secret, confirms; both sides activate the key (key IDs `k_…`).
6. **Rotation** from either side, X25519 again, old key accepted 600 s (spec §9.1 step 6).
7. **Re-adopt** (Hub disaster recovery): keeps the Node's `site_id` and identity meta; the new Hub runs a full digest reconcile (spec §9.1 step 7). Requires the Node admin to opt in at code generation, so an attacker-run Hub cannot silently "adopt" a paired Node.

### 6.3 Encryption at rest (spec §9.4)

- `sodium_crypto_secretbox( $plaintext, $nonce24, $key32 )`; stored as `"v1:" . base64( nonce . ciphertext )` [P]; random nonce per encryption.
- Key: `SVMP_ENCRYPTION_KEY` (32 bytes base64). **Required on the Hub**: the Hub role cannot be enabled without it. On Nodes strongly recommended; fallback `hash_hkdf( 'sha256', AUTH_KEY . SECURE_AUTH_SALT, 32, 'svmp-secretbox-v1' )` [P] with an admin notice and Site Health "recommended".
- **Key check value** (`svmp_key_check`): decrypted at boot. Failure means the key or salts changed → the site enters **"Re-pair required"** (SVMP-E2009): signed routes answer E2009, outbound sync stops, an admin notice explains the cause. Peers receiving E2009 **hold the whole lane** (reason `auth`) rather than dead-lettering items (spec §7).
- sodium is bundled with PHP but compile-optional [V]; WordPress ships sodium_compat [V]. Site Health reports native vs polyfill.
- Plaintext secrets live only in local variables; `sodium_memzero()` where practical [K]. Secrets are never returned, logged, or shown after creation.

**Introducing or changing `SVMP_ENCRYPTION_KEY`:** the plugin detects that `svmp_key_check` decrypts with the fallback, re-wraps all secrets (`wp svmp encryption rewrap --from-fallback`) [P]; for a change, set `SVMP_ENCRYPTION_KEY_PREVIOUS` temporarily [P]. Without the previous key, the site goes to "Re-pair required".

### 6.4 Shared-secret rotation

1. From the Hub (site card, `wp svmp rotate-key <site_id>`) or the Node (Connection).
2. `/node/rotate-key` or `/hub/rotate-key`, signed with the current key, fresh X25519 key and nonce.
3. New secret under a new `key_id`; old key `superseded`.
4. Send with the new key at once; accept the old key 600 s.
5. Old key revoked; ciphertext deleted by `svmp_cleanup`.
6. Audit `key.rotate` on both sides; `svmp_key_rotated`; notification on revocation (`alert.key_revoked`, spec §13).
7. Recommended every 90 days (Site Health warns > 180 days) [P].

In-flight retries are re-signed at send time.

### 6.5 Key revocation (compromise)

| Scenario | Action | Effect |
|---|---|---|
| Suspected Node compromise | Hub → site → "Disable" (`E2007`, lane held), then "Disconnect" | Keys revoked at once; deliveries cancelled; copies `detached` |
| Suspected Hub compromise | Each Node → "Pause receiving" and "Disconnect" | Node rejects Hub calls (`E2003`/`E2004`) |
| Leaked backup with secrets | Rotate every key (`wp svmp rotate-key --all`), emergency `grace = 0` [P] | Old keys useless |
| Leaked `SVMP_ENCRYPTION_KEY` | New constant + rotate all keys | |

### 6.6 Identity and clone detection (spec §9.5)

| Element | Rule |
|---|---|
| Fingerprint | Random `svmp_install_id` (created at activation) + `sha256(home_url())`. Sent at pairing and with every heartbeat and health response. |
| Node side | If the stored `home_url` hash differs from the current one, or the install ID changed (DB copied to a new install), the Node enters **"Suspected copy"**: outbound sync and inbound applies pause (`identity_state = suspect`), an admin notice offers "Re-pair" or "Confirm the move". |
| Hub side | A request from a host other than the registered `svmp_sites.host`, or a heartbeat with a different fingerprint, is refused with **SVMP-E2008**; the site's `identity_state = suspect`; its lane is held (reason `auth`); `alert.identity_mismatch`. |
| Resolution | "Confirm the move" requires `svmp_manage_connections` on **both** sides (Node `admin/connection/identity`, Hub `admin/sites/{id}/confirm-identity`) and is audited; or re-pair (staging copies should be disconnected). |
| Staging guidance | Staging sites must not keep production credentials; the operations guide recommends `wp svmp sites disconnect` on the staging copy or re-pairing it to a staging Hub. |

---

## 7. Media and file handling (SSRF and upload safety)

Normative order on a Node for each media item (spec §6.5):

1. Scheme `https` (except `SVMP_DEV_ALLOW_HTTP` in `local`). Hostname (not IP literal) in the source's registered host ∪ `source_media_hosts` (admin-approved per source, sent by the Hub), narrowed by `svmp_media_allowed_hosts`. Else `E4105`.
2. Resolve; reject private/loopback/link-local/CGNAT/ULA/multicast/unspecified addresses unless `SVMP_ALLOW_PRIVATE_HOSTS`. **Pin** the resolved IP for the request (`CURLOPT_RESOLVE` via `http_api_curl` [K]).
3. Existing `_svmp_sha256` → reuse attachment.
4. `wp_safe_remote_get` / `download_url( $url, 30 )` with `redirection => 0`, `limit_response_size => 10 MB`, `reject_unsafe_urls` [V].
5. Size ≤ 10 MB (`E4104`); a `Content-Length` without content coding must equal the bytes received (`E4101`); sha256 must match if provided — or, since the download came over HTTPS from an approved host, the file must be a complete image (`wp_getimagesize()` with a size) of an allowed type: a CDN or image optimizer at the source re-compressed or converted it (kept, reported as `served_differently`). Anything else (a web page from a WAF, a cut-off file) is refused with `E4101` and the reason.
6. `wp_check_filetype_and_ext()` against jpg, jpeg, png, gif, webp, avif ∩ `get_allowed_mime_types()` (`E4103`); `wp_getimagesize()` must succeed.
7. Filename rebuilt (`sanitize_file_name( "{slug}-{short-gmid}.{ext}" )`).
8. `media_handle_sideload()` inside `ApplyContext`; meta `_svmp_gpid`, `_svmp_sha256`.
9. Temp file always unlinked.
10. Failure → media phase `partial` / `failed` (delivery `partial`), host logged without query string.

**Downloadable product files:** **off by default** (spec §9.6). When an admin enables them (security settings, `svmp_manage_connections`), only the download *name + URL* is synced, never the file; the URL must be `https` on the **source host**; WooCommerce Approved Download Directories must approve it on the destination [V]; `file://`, local paths and `..` are rejected.

---

## 8. Logging and redaction rules

| Rule | Detail |
|---|---|
| Never logged | Shared secrets, pairing codes, `code_hash`, ephemeral private keys, `SVMP_ENCRYPTION_KEY`, notification secrets/URLs, cookies, `Authorization`, `X-WP-Nonce`, `X-Svmp-Signature`, `X-Svmp-Response-Signature`, `X-Svmp-Nonce` |
| Redacted to `[redacted]` | Context keys matching `secret`, `password`, `pass`, `token`, `key` (except `key_id`), `signature`, `nonce`, `cookie`, `authorization`, `code`/`mac` (pairing), plus `svmp_log_redact_keys`; URL query strings |
| Truncated | Peer error messages ≤ 1,000 chars; response excerpts ≤ 2 KB after redaction; HTML error pages stored as content type + 200 chars |
| Payloads | Field values not logged at `info`/`warning`/`error`; at `debug` only `changed_fields` and hashes; debug auto-reverts after 24 h [P] |
| Customer data | None in payloads by design; `actor` carries internal IDs only (`order_id`), never names or emails (spec §5.2) |
| IPs | Hub audit log and Node `svmp_node_log` rows with `category = 'audit'` only. Other logs store `site_id`. Rate-limit blocks log the IP at `warning` with 14-day retention. |
| Load hints | `X-Svmp-Load` values are stored in `svmp_attempts.load_hint`; they contain no secrets |
| Log injection | Structured fields; control characters stripped; escaped at render |
| Access | Logs: `svmp_view` (audit rows excluded). Audit: `svmp_view_audit`. Exports audited. |

---

## 9. Privacy / GDPR

### 9.1 Personal data inventory

| Data | Personal? | Where | Retention (spec §10) | Lawful basis (suggested) |
|---|---|---|---|---|
| Product catalogue | No (unless merchants put personal data in product text) | All sites, Hub `svmp_product_state` | While the product exists | — |
| Customer / order data | **Not synced.** Stock events carry quantity, target and an internal order ID | — | — | — |
| Admin user ID, login in audit logs | Yes | Hub `svmp_audit_log`; Node `svmp_node_log` (`category = 'audit'`) | 365 days | Legitimate interest |
| Admin IP address | Yes | Same | 365 days; optional `truncated` / `none` mode [P] | Legitimate interest |
| Rule, relationship and job authors, conflict resolvers | Yes (user ID) | `svmp_rules`, `svmp_relationships`, `svmp_jobs`, `svmp_conflicts` | With the record (rules: all kept; conflicts 180 days; jobs 90 days [P]) | Legitimate interest |
| Notification recipients | Yes | Hub channel config | Until removed | Legitimate interest |

### 9.2 Data subject requests

Exporter and eraser (`wp_privacy_personal_data_exporters` / `…_erasers`) cover audit rows on both roles [K]; erasure anonymises (`user_id → 0`, `ip → ''`) and keeps the action record [P].

### 9.3 Suggested privacy policy text

Registered with `wp_add_privacy_policy_content( 'Svmpforge Product Sync', $text )` on `admin_init` [V]:

> **Product Sync.** This website uses Svmpforge Product Sync to keep its product catalogue synchronized with other online stores operated by [Company]. Product information (such as names, descriptions, prices, stock levels and images) is exchanged with [Hub URL]. No customer or order personal data is shared; when stock changes because of an order, only the quantity and an internal order reference number are transmitted.
>
> For security and accountability, actions taken by site administrators in Product Sync (for example changing sync rules or connecting a store) are recorded together with the administrator's user account and IP address. These records are kept for [365] days and are only accessible to site administrators.

### 9.4 External services disclosure

The plugin contacts only URLs configured by the site's administrators (the Hub, connected stores, approved media hosts, optional Slack/Teams/webhook endpoints). No telemetry, no phone-home, no third-party CDN [P, depends on D-01]. Stated in `readme.txt` under "External services" [V].

---

## 10. Secure defaults checklist

| # | Default | Value |
|---|---|---|
| 1 | Role after activation | None until setup completes; only setup `admin/*` routes |
| 2 | Signed routes | HTTPS only; HTTP only with `SVMP_DEV_ALLOW_HTTP` **and** `wp_get_environment_type() === 'local'` (spec §9.6) |
| 3 | Redirects on peer calls and media | 0 |
| 4 | TLS verification | Always on |
| 5 | Caching of signed traffic | `Cache-Control: no-store, private` on every signed response |
| 6 | Response integrity | Every signed response carries `X-Svmp-Response-Signature`; unsigned 2xx rejected |
| 7 | Private-IP media | Blocked (`SVMP_ALLOW_PRIVATE_HOSTS` off); DNS pinned |
| 8 | Media | jpg, jpeg, png, gif, webp, avif; 10 MB; SVG impossible |
| 9 | Downloadable files | Off; when on, source host only |
| 10 | Encryption key | Required on the Hub; warning on Nodes until set |
| 11 | New relationships | `draft`, `one_way`, `incoming_fields = []`, `local_edit_policy = protect_excluded_only` (D-29) |
| 12 | New products on destinations | Draft (`create_status = draft`) until opted into publish [P] |
| 13 | Deletion policy | Move copies to Draft (D-23) |
| 14 | Conflict policy | `source_wins` |
| 15 | Caps | Only administrators manage rules, connections and view the audit log |
| 16 | Overwrites | Preview counts + `confirm_token` required |
| 17 | Request compression | Off unless both sides negotiate it; decompression capped |
| 18 | Log level | `warning`; `debug` auto-expires in 24 h |
| 19 | Data on uninstall | Kept (opt-in deletion) |
| 20 | Custom meta sync | None (empty allow-list) |
| 21 | Pairing code | 15 min, single use, 5 attempts, optional Hub URL pin; re-adopt only if opted in |
| 22 | REST index | Signed routes `show_in_index => false` |
| 23 | `_svmp_*` meta | `show_in_rest => false`; stripped on duplicate; ignored on CSV import and skipped on export |

---

## 11. Security test checklist (for the test catalogue)

**Signing and transport**
- [ ] Each signed route rejects: each missing header, malformed timestamp, skew ±301 s (`E2002`), wrong signature (`E2001`), unknown site (`E2004`), revoked key (`E2003`), disabled site (`E2007`), replayed nonce (`E2005`), 1-byte body change, **query parameter change or reordering that changes values**, route change, method change.
- [ ] Pretty and plain permalinks produce the same signature for the same route.
- [ ] api-specification.md §3.3 vectors (request with and without query, response) reproduce byte-for-byte in PHP.
- [ ] Response signature: altered body, altered status, response replayed from another request (different nonce) → rejected; unsigned 2xx → E2001.
- [ ] Every signed response has `Cache-Control: no-store, private`.
- [ ] Old key accepted at +599 s after rotation, rejected at +601 s.
- [ ] Two concurrent requests with the same nonce: exactly one succeeds, with and without a persistent object cache (`svmp_nonces` unique key).
- [ ] Nonce not recorded when the signature is invalid.
- [ ] gzip: without negotiation → rejected; with negotiation, signature verified over compressed bytes; decompression bomb → `413`; event > 1 MB after gzip → E3106.

**Pairing and identity**
- [ ] Expired code (`410`); 6th attempt fails even with the right code; reuse fails; Hub URL pin enforced; wrong `hub_mac` / `node_mac` fail; `pair/complete` with a wrong secret fails; pending secrets discarded after 10 min.
- [ ] The code never appears on the wire, in logs or in the DB; knowing the code and the full transcript does not yield the secret (unit test with a fixed X25519 vector).
- [ ] Re-adopt refused unless opted in; keeps `site_id` and meta; triggers a full reconcile job.
- [ ] Changing salts → "Re-pair required" (E2009), peers hold the lane as a whole, no per-item dead letters.
- [ ] DB copied to another host → "Suspected copy" on the Node; Hub returns E2008 and holds the lane; "confirm move" needs both sides.

**Relationships**
- [ ] One-way: a copy's edit to a source-controlled field via REST/import is not emitted; a forged event is rejected with E2010, dropped, logged, copy marked Drift, not dead-lettered.
- [ ] Two-way: field in `incoming_fields` becomes a proposal → source applies → v+1 reaches all copies; field outside the list → E2010.
- [ ] Enabling two-way or re-including a field without `confirm_token` → `409 svmp_confirmation_required`.

**Admin REST**
- [ ] Every `admin/*` route returns 401/403 for logged-out, no nonce, subscriber, and shop manager on R/C/A routes; automated iteration over `rest_get_server()->get_routes()`.
- [ ] Audit endpoints require `svmp_view_audit`; logs exclude audit rows without it.
- [ ] `initial_sync` creation requires `svmp_manage_rules`.
- [ ] `orderby`/`search`/export `filter` fuzzing → 400 or safe results; queries prepared.

**Input / output, SSRF, DoS, secrets**
- [ ] XSS corpus in all text fields → sanitized and escaped in every surface (list column, meta box, tab, React, CSV, CLI).
- [ ] Unknown field → E3101; serialized PHP in allow-listed meta → rejected.
- [ ] Media URLs: `http://`, IP literal, `localhost`, `169.254.169.254`, `[::1]`, encoded IPs, DNS to 10.x, 302 to internal, DNS rebinding → refused; polyglots, SVG-as-PNG, 10 MB + 1 → refused; temp files cleaned.
- [ ] Downloads off by default; when on, a URL on another host or `file://` → rejected.
- [ ] 21 events or > 1 MB per batch → `413` and split; per-site bucket → `429`; `apply-batch` over 2 MB → `413`; a bulk job never starves realtime (one slot reserved).
- [ ] grep logs, `debug.log`, exports and Site Health copy for a known secret, code, `code_hash`, signature → zero matches.

**Tooling**
- [ ] PHPCS WordPress-Extra + Security sniffs; Plugin Check; QIT security (Marketplace, D-01); `npm audit` / `composer audit`; Strauss-prefixed dependencies.

---

## 12. WordPress.org / WooCommerce Marketplace review requirements (security-relevant)

| Requirement | Source | How we comply |
|---|---|---|
| Unique prefixes | Review practice [K] | `Svmpforge\ProductSync`, `svmp_`, `_svmp_*`; Strauss-prefixed vendors (spec §1) |
| No obfuscated code | Detailed Plugin Guidelines [V] | Readable PHP; unminified React source shipped or linked [K] |
| No remote code | Detailed Plugin Guidelines [V] | JSON data only between peers; heartbeat `advice` is an enum |
| No tracking without consent; disclose external services | Detailed Plugin Guidelines [V] | No telemetry; "External services" section |
| Sanitize, validate, escape; nonces; capability checks | Plugin security handbook [V] | §4, §5 |
| WP HTTP API, not raw cURL | Review practice [K] | `wp_safe_remote_*`; `http_api_curl` only for DNS pinning |
| Don't bundle libraries WordPress ships | Review practice [K] | Core sodium_compat; WooCommerce's Action Scheduler |
| Privacy policy content | Privacy handbook [V] | §9.3 |
| Marketplace: security best practices, QIT, support for the latest WP/WC majors | Marketplace docs [V] | QIT in CI; spec §3 follows WooCommerce's **L-1** WordPress policy |
| HPOS compatibility | WooCommerce [V] | `before_woocommerce_init` |

---

## 13. Issues found in canonical spec (resolved)

**Resolved in canonical spec v1.2 — see [`spec-review-resolutions.md`](spec-review-resolutions.md).** The original table is kept for traceability (prefix SEC-S in the resolutions document). The security issues tracked in `api-specification.md` §13 (I-1 to I-11) and `hooks-and-filters.md` §5 (H-1 to H-4) are resolved there as well.

| ID | Canonical § | Problem | Proposed fix | Status |
|---|---|---|---|---|
| S-1 | §6 step 4 / §9 | The Node apply runs as user 0 (signed request, no cookie). Some WooCommerce/third-party code paths check `current_user_can()` during `save()`, and kses behaviour can depend on the current user. There is a temptation to `wp_set_current_user( admin )` to "make it work", which would give every inbound payload administrator privileges (including `unfiltered_html`). | State explicitly: the apply path never switches to a privileged user. Sanitization is explicit (§5) and does not depend on the current user. If a code path needs a user, use a dedicated no-login system user with only product capabilities — never `unfiltered_html`/`manage_options` [P]. Decision D-08 should record this. | Resolved (§6.6: no user switch, `wp_kses_post` always) |
| S-2 | §6 / §9 | Downloadable product files are not covered. Syncing a download *file path* could expose server files on the destination; syncing a URL relies on Approved Download Directories. | Sync download URLs only (no file copy), `https` + approved media hosts, rely on WooCommerce Approved Download Directories (§7) [V]. | Resolved (§9.6: off by default; URL must be on the source host) |
| S-3 | §9 caps | `svmp_view` grants "Dashboards and logs" to shop managers. Logs contain product data only (fine), but also peer error messages that might include hosting details. | Keep, but enforce §8 redaction and truncation; mark diagnostics view as V-level only after redaction. No change to the canonical table. | Resolved (§9.6 kept as is; audit data moved behind `svmp_view_audit`; redaction in §8 here) |
| S-4 | §2 | A store acting as Hub *and* Node puts all site secrets on a storefront with a larger attack surface. | Keep allowed, but show a persistent warning and a Site Health item; require `SVMP_ENCRYPTION_KEY` for this configuration [P]. | Resolved (§2 warning; §9.4 `SVMP_ENCRYPTION_KEY` required on every Hub) |


---

## 14. Sources

- Plugin Handbook — Security: https://developer.wordpress.org/plugins/security/
- Plugin Handbook — Securing output: https://developer.wordpress.org/plugins/security/securing-output/
- Plugin Handbook — Data validation: https://developer.wordpress.org/plugins/security/data-validation/
- Plugin Handbook — Nonces: https://developer.wordpress.org/plugins/security/nonce/
- REST API authentication: https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/
- REST API changes in 5.5 (`permission_callback`): https://make.wordpress.org/core/2020/07/22/rest-api-changes-in-wordpress-5-5/
- Application Passwords integration guide: https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/
- `wp_safe_remote_post()`: https://developer.wordpress.org/reference/functions/wp_safe_remote_post/
- `download_url()`: https://developer.wordpress.org/reference/functions/download_url/
- PHP sodium installation: https://www.php.net/manual/en/sodium.installation.php
- WordPress sodium_compat: https://core.trac.wordpress.org/ticket/45806
- Suggesting privacy policy text: https://developer.wordpress.org/plugins/privacy/suggesting-text-for-the-site-privacy-policy/
- Detailed Plugin Guidelines: https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/
- WooCommerce Approved Download Directories: https://woocommerce.com/document/approved-download-directories
- WooCommerce Marketplace submission requirements: https://developer.woocommerce.com/docs/woo-marketplace/submitting-your-product/
- WooCommerce webhooks (reference for signature scheme): https://developer.woocommerce.com/docs/apis/rest-api/v2/webhooks/
- `map_meta_cap` (mirror; confirm on developer.wordpress.org): https://wp-kama.com/hook/map_meta_cap
