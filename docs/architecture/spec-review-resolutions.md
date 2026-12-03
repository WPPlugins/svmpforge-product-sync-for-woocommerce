# Spec Review Resolutions (canonical spec v1.0 → v1.1/v1.2)

- **Date:** 2026-10-16
- **Status:** These resolutions are built into `canonical-spec.md` v1.2. They still need owner approval along with the spec.

Every "Issues found in canonical spec" section in the documentation set is resolved as listed below. Where a document's original text conflicts with the resolution, the canonical spec wins.

## Issue ID prefixes by document

| Prefix | Document |
|---|---|
| SA- | `system-architecture.md` §14 |
| SE- | `synchronization-engine.md` §17 |
| DM-I / DM-M | `data-model.md` §18 / `woocommerce-product-mapping.md` §12 |
| API-I / SEC-S | `api-specification.md` §13 / `security.md` §13 |
| H- | `hooks-and-filters.md` §5 |
| CS- | `compatibility-matrix.md` §10 |
| ISS- | `plugin-structure.md` §13 |

## Resolutions

| Theme | Issues | Resolution (canonical section) |
|---|---|---|
| Shared stock overwritten by snapshots | SE (stock vs snapshots), DM-M-01 | Snapshot `stock_quantity` is used only on create or link (§5.3.3). |
| Ordering of set and delta; copy baseline | SE (stock.set ordering), DM-M-02, H-3 | The Hub assigns `stock_seq` per target. A set is rebased on later deltas. Each event names its stock target. An order-context flag suppresses the duplicate `set_stock` event (§5.3.3). |
| Missing refund and fallback stock hooks | SE, H-1 | Refund restock hook added. The fallback hook now emits a delta from the baseline. Variation delete hook added (§5.3.3, §5.4). |
| Exactly-once stock | SE (transaction) | The stock update and the inbox insert run in one DB transaction (§5.3.3). |
| Stock delta after inbox purge; retry horizon | DM-I-04, ISS-05, ISS-06, CS-08 | E3401 added. Manual replay is blocked. Backoff is capped at 128 min. The inbox keeps rows at least 30 days, and that minimum can't be lowered (§5.3.3, §7, §10). |
| Conflict fields and resolution versioning | SE (base_version), SE (Hub v+1 collision) | `base_version` added to the envelope. Resolution is applied by the source, which emits v+1 (§5.2, §8). |
| Lane uniqueness and concurrency | SE (AS unique semantics) | One Action Scheduler group per lane; parallel requests inside a lane action (§6.3). |
| Stuck processing | CS-03, SA | A reaper returns stuck items to pending after 5 min, and a watchdog runs too (§6.4, §18.2). |
| Variation before parent | DM-I-03, ISS-04 | The parent GPID is the ordering key. E3301 is temporary while the parent's delivery is not final (§6.3, §7). |
| Media result reporting and partial copies | SE (media), DM-I-10, ISS-11 | Apply runs in two phases. Delivery status `partial` and copy status "Partially synced" added (§6.5, §6.1). |
| Media hosts, CDN and SSRF | API-I-6, API-I-7, ISS-09 | The Hub sends `source_media_hosts`, an approved list per site. Downloads use a 30 s timeout, no redirects and DNS pinning (§6.5). |
| Signing path and query | API-I-1, SE, ISS-08 | The canonical string uses the REST route plus a sorted, RFC 3986-encoded query (§9.2). |
| Unsigned responses and stale caches | API-I-2, CS-05 | Responses are signed and every signed endpoint sends `Cache-Control: no-store` (§9.2). |
| Nonce store | API-I-3, DM-I-01, ISS-02 | `svmp_nonces` table plus `wp_cache_add`, kept 900 s (§9.3, §10). |
| Pairing secret derivation | API-I-4 | X25519 + HKDF, authenticated with the code, plus a `pair/complete` confirmation (§9.1). |
| Encryption key fallback and salt rotation | API-I-8, CS-11 | `SVMP_ENCRYPTION_KEY` required on the Hub. Key check value added, with a re-pair state, E2009 (§9.4). |
| Retry classification | API-I-5 | Classify by `svmp_code` first, then HTTP status (§7). |
| Clone and staging identity | CS-07, ISS-07 | Install fingerprint, "Suspected copy" state, E2008 (§9.5). |
| Heartbeat false offline without cron | CS-04, ISS-13, SE (one-way proof) | Any signed request counts as a heartbeat. Offline requires a failed probe, and only the circuit breaker holds a lane (§7). |
| Batch size limits | CS-06 | 20 events and 1 MB per batch, split on 413 (§6.1). apply-batch is limited to 2 MB (§17.3). |
| GPID returned to the source | ISS-03 | The intake result includes the gpid and gvids (§4, §6.1). |
| Node mapping cache, meta lookups and attribute identity | DM-I-06, DM-M-07, DM-I-07 | `target_local_id` and `refs` sent with each apply. `svmp_local_map` table. `ga_` IDs in `svmp_term_map` (§4). |
| Duplicate and import copying `_svmp_*` meta | H-2 | Stripped on duplicate and ignored on CSV import (§4). |
| Outbox lost on fatal error | H-4 | Synchronous `collecting` row and dirty marker, plus a sweep (§5.3.5). |
| Unsupported types dead-lettering | DM-M-03 | Excluded up front. E3103 is used only after a type change (§5.3.6). |
| Apply user context | DM-M-04, SEC-S-1 | No user switch, and `wp_kses_post` always applied (§6.6). |
| SKU linking for variations | DM-M-05 | Variations are matched within their linked parent (§4). |
| `product_brand` term hooks | CS-02, DM-I-11, DM-M-06 | Added (§5.4). |
| WordPress support policy | CS-01 | WooCommerce's policy is L-1; WC minimum raised to 10.8 (§3). |
| PHP below 8.1 | CS-12 | Activation refused with a notice (§3). |
| Hub disaster recovery | CS-09 | Re-adopt pairing mode plus a full digest (§9.1, §7). |
| Notifications undefined | CS-10 | §13 added. |
| Outbox, conflict and rule retention; ID formats | DM-I-02, DM-I-05, DM-I-09 | §10 retention table; `rul_` and `cfl_` IDs (§4). |
| Node-side audit and audit capability | DM-I-08, API-I-11 | Node local audit log; `svmp_view_audit` capability (§9.6). |
| PII in actor, downloadable files, Hub on a storefront | API-I-10, SEC-S-2, SEC-S-4 | `actor` carries IDs only. Downloads off by default and limited to the source host. Warning shown when the Hub is also a store (§5.2, §9.6, §2). |
| Pairing code and rate-limit storage | API-I-9 | `svmp_pairing` and `svmp_rate_limits` tables (§10). |
| Class naming | ISS-01 | StudlyCaps PSR-4 class names (`ApplyContext`) (§1). |
| HTTP for development | ISS-16 | `SVMP_DEV_ALLOW_HTTP`, allowed only in the `local` environment type (§9.6). |
| Disconnect semantics | ISS-12 | Copies become `detached`. Pending deliveries are cancelled and audited. Re-pairing relinks them (§4 role values; operations guide). |
| UI text inconsistencies | SE (6 h), ISS-10 | The UI now says "about 4 h 15 m" and uses the system font stack. "Failed" is only the umbrella count (§6.1, §14). |
| Emitting site vs source | SE | The envelope field is renamed `emitting_site` (§5.2). |
| Duplicate request in progress | SE | E1006, temporary (§11). |
| `partial` final vs retried | plugin-structure §13 (v1.1 review) | Not final while a media error is temporary. Fields are never re-applied (§6.1). |
| E2xxx dead-lettering a whole lane | plugin-structure §13, SE BR-043 | Site-level auth or identity errors hold the lane instead (§7). |
| `_svmp_stock_baseline` undefined | plugin-structure §13 | Added to the node meta list with its update rule (§4). |
| Node audit storage | plugin-structure §13 | `svmp_node_log` category `audit`, kept 365 days (§9.6). |
| Single event over 1 MB | plugin-structure §13 | E3106: the product is excluded with a reason (§11). |
| Minimums installable together | ISS-17 | Still open. Verify the WC 10.8 / WP 6.9 / PHP 8.1 combination in Phase 3. |

## Open items still needing the owner

| Decision | Topic |
|---|---|
| D-09 | Reference environment R1 and performance targets PT-01…PT-08 (§20) |
| D-10 | Version minimums |
| D-20 | WordPress-based Hub (recommended) vs a separate service |
| D-29 | Default `local_edit_policy` for one-way relationships |
| D-30 | Default Hub storage budget for canonical product state |
