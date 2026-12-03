# Data Model

- **Version:** 0.2-draft
- **Date:** 2026-10-16
- **Status:** Proposed. Awaiting owner approval.
- **Binding source:** `docs/architecture/canonical-spec.md` **v1.2** (the "spec"). Section references such as "spec §10" point there. This document adds the physical design (columns, types, indexes, the queries each index serves, retention mechanics, migrations). It does not change any name, ID format, status or code from the spec. Where the spec leaves a gap, the gap is filled with a clearly labelled **[P]** proposal. Issues raised against spec v1.0 are resolved in v1.2; see [§18](#18-issues-found-in-canonical-spec-resolved).
- **What changed in 0.2:** aligned with spec v1.2. New tables `svmp_nonces`, `svmp_rate_limits`, `svmp_pairing`, `svmp_local_map`, `svmp_relationships`, `svmp_product_state`, `svmp_jobs`, `svmp_job_targets`, `svmp_job_samples`, `svmp_lanes`, `svmp_export_cursors`. `svmp_deliveries` gains `job_id`, `priority`, `phase`, `stock_seq` and a new lane-claim index. Outbox states are now `collecting` / `ready` / `sent`. Attribute taxonomies get `ga_` IDs in `svmp_term_map`. Retention follows spec §10. New sections: lane claim query (§4.3.1), counter flush (§4.15), keyset scans (§12.4), capacity for 100k products (§17).

Verification labels follow the spec: **[V]** verified via official sources (see [Sources](#19-sources)), **[K]** working knowledge that must be re-verified in Phase 3, **[P]** our proposal.

---

## 1. Scope and principles

| Principle | Rule |
|---|---|
| Tables | `{$wpdb->prefix}svmp_*`, InnoDB, `utf8mb4` via `$wpdb->get_charset_collate()`, created and upgraded with `dbDelta()` (spec §10). |
| Roles | Hub tables exist only on a site whose role includes Hub. Node tables exist only on a site whose role includes Node. A Hub+Node site has both sets; `svmp_nonces` is shared (spec §10). |
| Product data | Products, variations, terms and attachments stay in WordPress/WooCommerce storage. Nodes store only identity and sync state on them, as meta (spec §4). The Hub keeps one canonical, compressed field state per GPID in `svmp_product_state` (spec §5.3 rule 1, §17.4); that is the only copy of product content outside WooCommerce. |
| Orders | We store **no order data**. See [§15 HPOS](#15-hpos-note). |
| Time | All `*_at` columns are UTC `datetime`, written by PHP (`gmdate( 'Y-m-d H:i:s' )`). No `DEFAULT CURRENT_TIMESTAMP` and no zero-date defaults, so the schema works under MySQL strict mode (`NO_ZERO_DATE`) [K]. Where sub-second precision matters (token buckets) a `bigint` of milliseconds is used. |
| JSON | JSON is stored in `longtext` (or `longblob` when compressed), never the MySQL `JSON` type. MariaDB reports `JSON` as `longtext`, which would make `dbDelta()` try to alter the column on every run [K]. JSON is validated in PHP. |
| IDs | Every table has a surrogate `id bigint(20) unsigned AUTO_INCREMENT` primary key (InnoDB clusters by it; inserts stay append-only). Spec IDs (`evt_…`, `dlv_…`, `gp_…`, `rel_…`, `job_…`) are `varchar(32)` with a `UNIQUE KEY`. ULIDs are canonical upper-case Crockford base32, so the case-insensitive table collation does not create false duplicates. |
| Foreign keys | None. See [§3](#3-referential-integrity-without-foreign-keys). |
| Writes | Hub intake runs in one InnoDB transaction (spec §6.2). Status changes use conditional updates (`UPDATE … SET status = %s WHERE id = %d AND status = %s`) so concurrent workers cannot both claim a row. Job counters are updated in the same transaction as the delivery status changes they count, once per batch (§4.15). |
| No `COUNT(*)` on hot paths | Dashboards and job progress read persisted counters (`svmp_job_targets`, `svmp_metrics_hourly`, `svmp_events.deliveries_open`), never `COUNT(*)` over deliveries (spec §17.1, §19). |
| No `OFFSET` | All long scans use keyset pagination (`WHERE id > :cursor ORDER BY id LIMIT n`) (spec §17.3, §12.4 below). |

### 1.1 ID column sizes

| ID (spec §4, §15, §17) | Example length | Column |
|---|---|---|
| `site_id` | `site_` + 8 = 13 | `varchar(16)` |
| GPID / GVID / media / term / attribute taxonomy | `gp_`/`gv_`/`gm_`/`gt_`/`ga_` + 26 = 29 | `varchar(32)` |
| `event_id` / `delivery_id` | `evt_`/`dlv_` + 26 = 30 | `varchar(32)` |
| Rule set, conflict | `rul_` / `cfl_` + 26 = 30 | `varchar(32)` |
| Relationship, job | `rel_` / `job_` + 26 = 30 | `varchar(32)` |
| Key ID, pairing ID **[P]** | `k_` / `pr_` + 26 | `varchar(32)` |

### 1.2 `dbDelta()` formatting rules we follow

`dbDelta()` parses SQL with regular expressions, so formatting matters [V: Trac #10404, #20634, #34873; tutsplus]:

1. `CREATE TABLE` in upper case, one column per line.
2. **Two spaces** between `PRIMARY KEY` and `(`; the primary key has no name. A single space makes `dbDelta()` rebuild the index on every run [V: Trac #34873].
3. Use `KEY`, not `INDEX`. Every `KEY` / `UNIQUE KEY` has a name; unnamed keys are duplicated on each run [V].
4. Key column lists are written without spaces after commas (`(site_id,status)`), and identifiers are not quoted with backticks.
5. Lower-case column types, consistent across versions. Integer display widths (`bigint(20)`) follow WordPress core style; WordPress ignores display-width differences reported by MySQL 8 [K: verify the core fix for MySQL 8.0.19+].
6. `dbDelta()` never drops columns or indexes. Removals are done by step migrations ([§13](#13-schema-versioning-and-migration-runner)).
7. No `FOREIGN KEY` clauses (not supported by `dbDelta()`'s parser) [K].

### 1.3 Table inventory

| Table | Role | Section | Spec |
|---|---|---|---|
| `svmp_sites` | Hub | §4.1 | §2, §7, §9.5 |
| `svmp_events` | Hub | §4.2 | §5, §6.2 |
| `svmp_deliveries` | Hub | §4.3 | §6, §17.1, §18.3 |
| `svmp_attempts` | Hub | §4.4 | §7 |
| `svmp_map` | Hub | §4.5 | §4 |
| `svmp_term_map` | Hub | §4.6 | §4 |
| `svmp_rules` | Hub | §4.7 | §16 |
| `svmp_conflicts` | Hub | §4.8 | §8 |
| `svmp_audit_log` | Hub | §4.9 | §9.6 |
| `svmp_metrics_hourly` | Hub | §4.10 | §19 |
| `svmp_rate_limits` | Hub | §4.11 | §9.6 |
| `svmp_relationships` | Hub | §4.12 | §15 |
| `svmp_product_state` | Hub | §4.13 | §5.3 rule 1, §17.4 |
| `svmp_jobs`, `svmp_job_targets`, `svmp_job_samples` | Hub | §4.14 | §17, §19 |
| `svmp_lanes` | Hub | §4.16 | §18.2, §18.4 |
| `svmp_nonces` | both (shared) | §5.0 | §9.3 |
| `svmp_outbox` | Node | §5.1 | §5.3 rule 5, §6.1 |
| `svmp_inbox` | Node | §5.2 | §5.3, §6.5 |
| `svmp_node_log` | Shared (local diagnostic and Node audit log; every role writes it) | §5.3 | §9.6 (local audit) |
| `svmp_local_map` | Node | §5.4 | §4 |
| `svmp_pairing` | Node | §5.5 | §9.1 |
| `svmp_export_cursors` | Node | §5.6 | §17.3 |

---

## 2. Entity-relationship diagram

Relationships are enforced by application code (no database foreign keys). The `svmp_outbox → svmp_events → svmp_inbox` chain crosses websites: the same `event_id` value appears on the emitting Node, the Hub and each destination Node. The export path (`/node/export`, spec §17.3) also produces `svmp_events` rows (with `origin = export`), so bulk and realtime work share one delivery pipeline.

```mermaid
erDiagram
    %% ---------- HUB ----------
    svmp_sites {
        bigint id PK
        varchar site_id UK "site_xxxxxxxx"
        varchar status
        varchar identity_state
        varchar circuit_state
        datetime last_contact_at
    }
    svmp_relationships {
        bigint id PK
        varchar relationship_id UK "rel_ ULID"
        varchar source_site FK
        varchar destination_site FK
        varchar mode "one_way|two_way"
        varchar status
        varchar rule_set_id FK
    }
    svmp_rules {
        bigint id PK
        varchar rule_id "rul_ ULID"
        int set_version
        varchar scope "network|site|relationship"
        varchar scope_id
        tinyint is_active
    }
    svmp_events {
        bigint id PK
        varchar event_id UK "evt_ ULID, from emitting Node"
        varchar type
        varchar emitting_site FK
        varchar source_site FK
        varchar gpid
        varchar ordering_gpid
        int version
        bigint stock_seq
        varchar origin "event|export|proposal"
    }
    svmp_product_state {
        bigint id PK
        varchar gpid UK "gp_/gv_"
        varchar source_site FK
        int version
        longblob fields_blob "gzip JSON"
        longtext field_versions
    }
    svmp_deliveries {
        bigint id PK
        varchar delivery_id UK "dlv_ ULID"
        varchar event_id FK
        varchar site_id FK "destination"
        varchar job_id FK "nullable"
        tinyint priority "0|5|9"
        varchar phase "fields|media"
        varchar ordering_gpid
        bigint stock_seq
        varchar status
    }
    svmp_attempts {
        bigint id PK
        varchar delivery_id FK
        varchar batch_ref
        smallint attempt_no
        varchar outcome
    }
    svmp_jobs {
        bigint id PK
        varchar job_id UK "job_ ULID"
        varchar type
        varchar source_site FK
        varchar state
        varchar phase
        datetime lease_until
    }
    svmp_job_targets {
        bigint id PK
        varchar job_id FK
        varchar site_id FK
        int eligible
        int succeeded
        int failed_perm
        longtext checkpoint
    }
    svmp_job_samples {
        bigint id PK
        varchar job_id FK
        datetime sampled_at
        int succeeded
    }
    svmp_lanes {
        bigint id PK
        varchar site_id UK
        varchar lease_owner
        datetime lease_until
        tinyint concurrency
        smallint batch_size
        int rpm_limit
    }
    svmp_map {
        bigint id PK
        varchar gpid "gp_/gv_/gm_"
        varchar kind
        varchar site_id FK
        bigint local_id
        varchar role "source|copy|detached"
        int applied_version
        bigint applied_stock_seq
    }
    svmp_term_map {
        bigint id PK
        varchar gtid "gt_ or ga_ ULID"
        varchar kind "term|attribute_taxonomy"
        varchar taxonomy
        varchar site_id FK
        bigint local_term_id
    }
    svmp_conflicts {
        bigint id PK
        varchar conflict_id UK "cfl_"
        varchar gpid
        varchar field
        varchar relationship_id FK
        varchar status
    }
    svmp_audit_log {
        bigint id PK
        datetime occurred_at
        varchar category
        varchar action
    }
    svmp_metrics_hourly {
        bigint id PK
        datetime bucket_start
        varchar site_id
        varchar metric
    }
    svmp_rate_limits {
        bigint id PK
        varchar bucket_key UK
        bigint tokens_milli
        bigint refilled_ms
    }

    svmp_sites ||--o{ svmp_relationships : "source_site"
    svmp_sites ||--o{ svmp_relationships : "destination_site"
    svmp_relationships }o--|| svmp_rules : "rule_set_id (overrides)"
    svmp_sites ||--o{ svmp_events : "emits"
    svmp_events ||--o{ svmp_deliveries : "fans out to"
    svmp_sites ||--o{ svmp_deliveries : "is destination of"
    svmp_deliveries ||--o{ svmp_attempts : "has"
    svmp_product_state ||--o{ svmp_events : "gpid (state after event)"
    svmp_product_state ||--o{ svmp_map : "gpid"
    svmp_jobs ||--o{ svmp_job_targets : "one per destination"
    svmp_jobs ||--o{ svmp_job_samples : "one per minute"
    svmp_jobs ||--o{ svmp_deliveries : "job_id"
    svmp_sites ||--|| svmp_lanes : "one lane per destination"
    svmp_sites ||--o{ svmp_map : "holds local copies"
    svmp_sites ||--o{ svmp_term_map : "holds local terms"
    svmp_map ||--o{ svmp_map : "parent_gpid (variation to product)"
    svmp_term_map ||--o{ svmp_term_map : "parent_gtid (category tree)"
    svmp_events ||--o{ svmp_conflicts : "event_id_a / event_id_b"
    svmp_relationships ||--o{ svmp_conflicts : "two_way only"
    svmp_sites ||--o{ svmp_metrics_hourly : "per-site buckets"
    svmp_sites ||--o{ svmp_rate_limits : "site:{site_id} bucket"

    %% ---------- NODE ----------
    svmp_outbox {
        bigint id PK
        varchar event_id UK "evt_ ULID, assigned here"
        varchar type
        bigint object_id
        varchar status "collecting|ready|sending|sent|rejected"
    }
    svmp_inbox {
        bigint id PK
        varchar event_id UK
        varchar delivery_id
        bigint stock_seq
        varchar state
    }
    svmp_local_map {
        bigint id PK
        varchar gid UK "gp_/gv_/gm_/gt_/ga_"
        varchar kind
        bigint local_id
    }
    svmp_pairing {
        bigint id PK
        char code_hash UK
        text eph_private_enc
        varchar status
        datetime expires_at
    }
    svmp_export_cursors {
        bigint id PK
        varchar job_id
        varchar phase
        bigint cursor_out
        int page_seq
    }
    svmp_node_log {
        bigint id PK
        datetime logged_at
        varchar category "sync|audit|…"
        varchar code
    }
    svmp_nonces {
        bigint id PK
        char nonce_hash UK
        datetime expires_at
    }
    wp_posts_product {
        bigint ID PK "product / product_variation / attachment"
    }
    wp_postmeta_svmp {
        bigint post_id FK
        varchar meta_key "_svmp_*"
    }

    svmp_outbox }o--|| wp_posts_product : "object_id"
    svmp_inbox }o--o| wp_posts_product : "local_id"
    svmp_local_map }o--|| wp_posts_product : "local_id (cache of _svmp_gpid)"
    wp_posts_product ||--o{ wp_postmeta_svmp : "identity meta"
    svmp_outbox ||--o| svmp_events : "same event_id (cross-site)"
    svmp_events ||--o{ svmp_inbox : "same event_id (cross-site)"
    svmp_export_cursors }o--|| svmp_jobs : "same job_id (cross-site)"
```

---

## 3. Referential integrity without foreign keys

WordPress core and WooCommerce do not use database foreign keys, and `dbDelta()` cannot manage them [K]. We keep integrity in code:

| Mechanism | Where |
|---|---|
| **Single-transaction intake.** Event insert, GPID/GVID assignment (`svmp_map` source row), `stock_seq` assignment, `svmp_product_state` merge, rule evaluation and all `svmp_deliveries` rows commit together or not at all (spec §6.2). | Hub `POST /hub/events`, export intake |
| **Natural-key uniqueness.** `UNIQUE KEY` on `event_id`, `delivery_id`, (`event_id`,`site_id`), (`gpid`,`site_id`), (`site_id`,`kind`,`local_id`), (`gtid`,`site_id`), (`source_site`,`destination_site`), (`job_id`,`site_id`), `nonce_hash`, `bucket_key`. Duplicate inserts fail cleanly and are treated as "already done". | All tables |
| **Parent-before-child deletes.** Cleanup deletes attempts → deliveries → events, and samples → targets → jobs, in that order, in batches. | `svmp_cleanup` |
| **Orphan sweep.** The daily cleanup runs bounded anti-join checks (attempts whose delivery no longer exists; map rows for a purged site; `svmp_local_map` rows whose post is gone) and deletes or logs them. | `svmp_cleanup` |
| **Soft references to WordPress objects.** `svmp_map.local_id`, `svmp_local_map.local_id`, `svmp_outbox.object_id` and `svmp_inbox.local_id` point at posts that a user may delete. Every read revalidates (`wc_get_product()` returns `false` → treat as missing, log, and repair the map). | Hub + Node |
| **Site disconnect.** Disconnecting a site is a soft state (`status = 'revoked'`). Its copies become `detached` (spec §4 role values; resolutions "Disconnect semantics"); pending deliveries are cancelled and audited. Rows remain until the retention window passes. A "purge site data" admin action deletes them in batches. | Hub |
| **Relationship removal.** Deleting a relationship sets `status = 'draft'` first; open deliveries along it are cancelled; copies are kept and marked `detached` only if no other relationship routes that GPID to that destination [P]. | Hub |

---

## 4. Hub tables

Placeholders in SQL: `{$p}` = `$wpdb->prefix`, `{$cc}` = `$wpdb->get_charset_collate()`.

### 4.1 `svmp_sites`

**Purpose.** Registry of every paired website (spec §2, §4, §7, §9). One row per Node, including the Hub's own Node role when the Hub is also a store.

```sql
CREATE TABLE {$p}svmp_sites (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  site_id varchar(16) NOT NULL,
  name varchar(190) NOT NULL DEFAULT '',
  url varchar(255) NOT NULL,
  rest_base varchar(255) NOT NULL DEFAULT '',
  host varchar(190) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  identity_state varchar(12) NOT NULL DEFAULT 'ok',
  install_id varchar(32) NOT NULL DEFAULT '',
  home_url_hash char(64) NOT NULL DEFAULT '',
  is_self tinyint(1) unsigned NOT NULL DEFAULT 0,
  is_master tinyint(1) unsigned NOT NULL DEFAULT 0,
  key_id varchar(32) NOT NULL DEFAULT '',
  secret_enc text NULL,
  key_created_at datetime NULL DEFAULT NULL,
  prev_key_id varchar(32) NOT NULL DEFAULT '',
  prev_secret_enc text NULL,
  prev_secret_expires_at datetime NULL DEFAULT NULL,
  media_hosts text NULL,
  circuit_state varchar(12) NOT NULL DEFAULT 'closed',
  circuit_opened_at datetime NULL DEFAULT NULL,
  consecutive_failures smallint(5) unsigned NOT NULL DEFAULT 0,
  first_failure_at datetime NULL DEFAULT NULL,
  last_heartbeat_at datetime NULL DEFAULT NULL,
  last_contact_at datetime NULL DEFAULT NULL,
  last_probe_ok_at datetime NULL DEFAULT NULL,
  last_success_at datetime NULL DEFAULT NULL,
  runner_state varchar(16) NOT NULL DEFAULT 'unknown',
  plugin_version varchar(20) NOT NULL DEFAULT '',
  event_schema smallint(5) unsigned NOT NULL DEFAULT 1,
  wp_version varchar(20) NOT NULL DEFAULT '',
  wc_version varchar(20) NOT NULL DEFAULT '',
  currency char(3) NOT NULL DEFAULT '',
  weight_unit varchar(8) NOT NULL DEFAULT '',
  dimension_unit varchar(8) NOT NULL DEFAULT '',
  settings longtext NULL,
  paired_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY site_id (site_id),
  KEY status (status),
  KEY host (host)
) {$cc};
```

| Column | Type | Meaning |
|---|---|---|
| `site_id` | varchar(16) | Spec §4 format `site_` + 8 base32. Assigned by the Hub at pairing; kept on re-adopt (spec §9.1 step 7). |
| `url`, `rest_base` | varchar(255) | Base URL and the REST base discovered at pairing (works for plain permalinks; the signed route is the same either way, spec §9.2). |
| `host` | varchar(190) | Lower-cased host of `url`. The **registered host**: requests from another host are rejected with E2008 (spec §9.5), and media may come only from this host plus `media_hosts` (spec §6.5). |
| `status` | varchar(20) | `pending` (pairing), `active`, `paused`, `offline`, `disabled`, `revoked`. `offline` = no signed contact for 3 minutes **and** a failed probe (spec §7). `disabled` maps to E2007. **[P]** value list. |
| `identity_state` | varchar(12) | `ok`, `suspect` (install fingerprint mismatch, spec §9.5 → E2008, sync paused), `repair` (key check failed, E2009, "Re-pair required"). |
| `install_id`, `home_url_hash` | | The Node's install fingerprint reported at pairing and on every heartbeat (spec §9.5). |
| `is_self`, `is_master` | tinyint | Hub's own Node role; designated site for `master_wins` (spec §8). |
| `key_id`, `secret_enc`, `key_created_at` | | Current key (sent as `X-Svmp-Key-Id`) and the shared secret encrypted with `sodium_crypto_secretbox` (spec §9.4). Never logged, never returned by REST. |
| `prev_key_id`, `prev_secret_enc`, `prev_secret_expires_at` | | Previous secret during the 10-minute rotation grace (spec §9.1 step 6). Cleared by cleanup after expiry. |
| `media_hosts` | text JSON | Admin-approved media/CDN hosts for this source, sent as `source_media_hosts` (spec §6.5). ≤ 10 entries. |
| `circuit_*`, `consecutive_failures`, `first_failure_at` | | Circuit breaker: opens after 5 consecutive temporary failures within 10 minutes (spec §7). The lane's capacity state lives in `svmp_lanes`. |
| `last_heartbeat_at`, `last_contact_at`, `last_probe_ok_at` | datetime | Heartbeat; any signed Node → Hub request (counts as heartbeat, spec §7); last successful probe. |
| `runner_state` | varchar(16) | `ok`, `missing` ("Background runner may be missing": heartbeats missing but probes succeed, spec §7), `unknown`. |
| `plugin_version`, `event_schema`, `wp_version`, `wc_version` | | Reported by heartbeat (spec §12). |
| `currency`, `weight_unit`, `dimension_unit` | | Reported by heartbeat; used for unit/currency guards (spec §16 price rules). |
| `settings` | longtext JSON | Small per-site values not queried by SQL, e.g. negotiated request compression `{"gzip": true}` (both sides advertised it at pairing/heartbeat; api-specification.md §1.2). Destination-site rule defaults live in `svmp_rules` with `scope = 'site'`. |

**Indexes.**

| Index | Query served |
|---|---|
| `UNIQUE site_id` | Signature check: `SELECT … WHERE site_id = %s` on every inbound request (cached in object cache group `svmp`, 60 s). |
| `status` | Watchdog and dispatcher: `WHERE status IN ('active','offline')`; dashboard site list. |
| `host` | E2008 check, duplicate-URL detection at pairing, media host check. |

**Retention.** Kept while paired. A `revoked` row is kept for audit and history until an admin purges the site. **Growth.** One row per website. Negligible.

---

### 4.2 `svmp_events`

**Purpose.** Durable, de-duplicated log of every event accepted from a Node, plus export items and proposed changes (spec §5, §6.2, §15, §17.3). Source of truth for timelines, replays and conflict detection.

```sql
CREATE TABLE {$p}svmp_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id varchar(32) NOT NULL,
  type varchar(32) NOT NULL,
  origin varchar(10) NOT NULL DEFAULT 'event',
  emitting_site varchar(16) NOT NULL,
  source_site varchar(16) NOT NULL,
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  gpid varchar(32) NOT NULL DEFAULT '',
  ordering_gpid varchar(32) NOT NULL DEFAULT '',
  version int(10) unsigned NOT NULL DEFAULT 0,
  base_version int(10) unsigned NOT NULL DEFAULT 0,
  job_id varchar(32) NOT NULL DEFAULT '',
  occurred_at datetime NOT NULL,
  received_at datetime NOT NULL,
  actor_type varchar(12) NOT NULL DEFAULT 'system',
  actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  actor_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  changed_fields text NULL,
  stock_target varchar(32) NOT NULL DEFAULT '',
  stock_seq bigint(20) unsigned NOT NULL DEFAULT 0,
  stock_delta int(11) NULL DEFAULT NULL,
  stock_set int(11) NULL DEFAULT NULL,
  base_stock_seq bigint(20) unsigned NOT NULL DEFAULT 0,
  stock_reason varchar(8) NOT NULL DEFAULT '',
  event_schema smallint(5) unsigned NOT NULL DEFAULT 1,
  payload_encoding varchar(8) NOT NULL DEFAULT 'json',
  payload longblob NULL,
  payload_sha256 char(64) NOT NULL DEFAULT '',
  state varchar(12) NOT NULL DEFAULT 'routed',
  reject_code varchar(16) NOT NULL DEFAULT '',
  deliveries_total smallint(5) unsigned NOT NULL DEFAULT 0,
  deliveries_open smallint(5) unsigned NOT NULL DEFAULT 0,
  final_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY event_id (event_id),
  KEY gpid_version (gpid,version),
  KEY source (source_site,source_id),
  KEY stock_target_seq (stock_target,stock_seq),
  KEY received_at (received_at),
  KEY state_final (state,final_at)
) {$cc};
```

| Column | Meaning |
|---|---|
| `event_id` | `evt_` ULID assigned by the emitting Node (spec §4) at outbox insert, or at export time for export items. Unique: a repeated POST returns `duplicate{gpid}` (spec §6.1). |
| `type` | One of the spec §5.1 event types. |
| `origin` **[P]** | `event` (outbox), `export` (job export item, spec §17.3), `proposal` (two-way change from a destination, spec §15 mode B). |
| `emitting_site` | Envelope `emitting_site` = the authenticated sender (spec §5.2, §5.3 rule 4c). |
| `source_site`, `source_id` | The product's source store and its local ID. Equals `emitting_site` for product events; differs for stock events from a copy store and for proposals. |
| `gpid` | GPID for product events, GVID for variation events, `gm_` for media, `gt_`/`ga_` for term events. Assigned during intake when the envelope has `null` and **returned in the intake result** (spec §4, §6.1). |
| `ordering_gpid` | The parent GPID: the lane ordering key (spec §6.3). Equals `gpid` for product events; the parent's GPID for variation and variation-stock events. |
| `version`, `base_version` | Source version and the version the emitter based its change on (spec §5.2, §8). |
| `job_id` | Set for `origin = export`. |
| `actor_type`, `actor_id`, `actor_order_id` | Envelope `actor`; internal IDs only, never customer data (spec §5.2). |
| `changed_fields` | JSON array. Used for conflict detection without decoding the payload. |
| `stock_target`, `stock_seq`, `stock_delta`, `stock_set`, `base_stock_seq`, `stock_reason` | Stock events (spec §5.2 `stock`). `stock_seq` is assigned by the Hub at intake, monotonic per `stock_target` (§4.13 holds the counter). |
| `payload_encoding`, `payload` | Envelope with **changed field values only** plus `field_hashes` (spec §5.3 rule 1). `gzip` (`gzdeflate()`) above 2 KB. `NULL` for export items (their fields go straight into `svmp_product_state`) and after payload pruning. |
| `state`, `reject_code` | `routed`, `rejected` (kept for diagnostics, with the `SVMP-E####` code, e.g. E2010), `final` (all deliveries final). |
| `deliveries_total`, `deliveries_open` | Maintained with delivery transitions. `deliveries_open` reaching 0 sets `state = 'final'` and `final_at`. |

**Indexes.**

| Index | Query served |
|---|---|
| `UNIQUE event_id` | Intake dedupe; ack lookups. |
| `gpid_version` | Product timeline `WHERE gpid = %s ORDER BY version DESC LIMIT 50`; conflict window check (latest events for a GPID). |
| `source` | GPID resolution when the envelope has `gpid = null`; "events for local product X". |
| `stock_target_seq` | `stock.set` rebase: deltas with `stock_seq > base_stock_seq` for one target (spec §5.3 rule 3); stock reconcile. |
| `received_at` | Monitor time-range listing, keyset `WHERE received_at < %s ORDER BY received_at DESC, id DESC`. |
| `state_final` | Cleanup `WHERE state = 'final' AND final_at < %s ORDER BY final_at LIMIT 500`. |

**Retention.** Final events 30 days after `final_at` (spec §10). Payload pruning **[P]**: 7 days after `final_at`, `payload = NULL`. `rejected` rows 30 days after `received_at`. Non-final events are never auto-deleted.

**Growth.** `rows/day = E` (accepted events per day) + export items during jobs (one per product per job). Delta payloads are much smaller than full snapshots: typical price/stock edits < 1 KB; description edits 2–8 KB before compression.

---

### 4.3 `svmp_deliveries`

**Purpose.** One row per (event, routed destination). The per-destination work queue, status machine (spec §6.1), priority classes (spec §18.3), job membership (spec §17.1) and dead-letter store. Delivery rows carry **no payload**: the apply body is built at send time from `svmp_product_state` filtered by the destination's effective rules and its `applied_version` (spec §5.3 rule 1), so a bulk item sent late still carries current data.

```sql
CREATE TABLE {$p}svmp_deliveries (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  delivery_id varchar(32) NOT NULL,
  event_id varchar(32) NOT NULL,
  site_id varchar(16) NOT NULL,
  relationship_id varchar(32) NOT NULL DEFAULT '',
  job_id varchar(32) NULL DEFAULT NULL,
  type varchar(32) NOT NULL,
  gpid varchar(32) NOT NULL DEFAULT '',
  ordering_gpid varchar(32) NOT NULL DEFAULT '',
  version int(10) unsigned NOT NULL DEFAULT 0,
  stock_target varchar(32) NOT NULL DEFAULT '',
  stock_seq bigint(20) unsigned NOT NULL DEFAULT 0,
  priority tinyint(3) unsigned NOT NULL DEFAULT 0,
  phase varchar(8) NOT NULL DEFAULT 'fields',
  status varchar(20) NOT NULL DEFAULT 'pending',
  is_final tinyint(1) unsigned NOT NULL DEFAULT 0,
  reason varchar(20) NOT NULL DEFAULT 'event',
  rule_id varchar(32) NOT NULL DEFAULT '',
  rule_set_version int(10) unsigned NOT NULL DEFAULT 0,
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  max_attempts smallint(5) unsigned NOT NULL DEFAULT 8,
  next_attempt_at datetime NULL DEFAULT NULL,
  locked_until datetime NULL DEFAULT NULL,
  lock_token varchar(32) NOT NULL DEFAULT '',
  last_error_code varchar(16) NOT NULL DEFAULT '',
  last_error_message text NULL,
  last_http_status smallint(5) unsigned NOT NULL DEFAULT 0,
  target_local_id bigint(20) unsigned NOT NULL DEFAULT 0,
  result_local_id bigint(20) unsigned NOT NULL DEFAULT 0,
  applied_version int(10) unsigned NOT NULL DEFAULT 0,
  media_total smallint(5) unsigned NOT NULL DEFAULT 0,
  media_done smallint(5) unsigned NOT NULL DEFAULT 0,
  media_json longtext NULL,
  warnings text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  first_sent_at datetime NULL DEFAULT NULL,
  fields_applied_at datetime NULL DEFAULT NULL,
  completed_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY delivery_id (delivery_id),
  UNIQUE KEY event_site (event_id,site_id),
  UNIQUE KEY job_item (job_id,site_id,gpid),
  KEY lane_claim (site_id,status,priority,created_at),
  KEY lane_retry (site_id,status,next_attempt_at),
  KEY final_status (is_final,status),
  KEY ordering (site_id,ordering_gpid,status),
  KEY job_site_status (job_id,site_id,status),
  KEY status_updated (status,updated_at),
  KEY gpid_site (gpid,site_id)
) {$cc};
```

| Column | Meaning |
|---|---|
| `delivery_id` | `dlv_` ULID (spec §4). Reused on every retry (spec §7). |
| `event_id`, `site_id` | Event and **destination** site. `UNIQUE (event_id, site_id)` makes intake idempotent. |
| `relationship_id` | The relationship that routed this delivery (spec §15: no relationship, no route). Empty for `resolve` deliveries to the source. |
| `job_id` | `NULL` for realtime deliveries, `job_…` for job items (spec §17.1). `UNIQUE (job_id, site_id, gpid)` makes job fan-out idempotent (one item per product per destination per job); MySQL/MariaDB unique indexes allow any number of `NULL`s, so realtime rows are not constrained [K]. A Verify re-queue resets the existing item row instead of inserting a new one. Variation pages of a very large parent (§4.3.2) use the first GVID of the page as `gpid`. |
| `type`, `gpid`, `version`, `ordering_gpid` | Copied from the event so lane queries never join `svmp_events`. |
| `stock_target`, `stock_seq` | For stock deliveries: the Hub-assigned sequence. The lane never sends `stock_seq = n+1` for a target before `n` is final or dead-lettered (§4.3.1). |
| `priority` | `0` realtime, `5` bulk, `9` reconcile (spec §17.1, §18.3). |
| `phase` | `fields` or `media` (spec §6.5). After a successful `fields` apply with media pending, the row returns to `pending` with `phase = 'media'`; media uses the lane's media slot share (spec §18.3) and never blocks fields. |
| `status` | Exactly the spec §6.1 delivery statuses. |
| `is_final` | 1 for final statuses per spec §6.1: `succeeded`, `partial`, `excluded`, `cancelled`, `skipped_stale`. `needs_admin`, `conflict`, `awaiting_approval`, `held`, `paused` are **not** final and are never auto-deleted. |
| `reason` | `event`, `reconcile`, `resync`, `initial_sync`, `apply_rules`, `manual_resync`, `proposal` (two-way change forwarded to the source as a `resolve`-type apply, spec §15), `conflict_resolution`. |
| `rule_id`, `rule_set_version` | Rule that excluded this delivery (`excluded{rule_id}`, spec §6.2) and the rule-set version evaluated. |
| `attempts`, `max_attempts` | Count (reset by manual retry) and cap 1–15, default 8 (spec §7). |
| `locked_until`, `lock_token` | Claim of one request: `locked_until = now + 300 s`. The **delivery reaper** returns `processing` rows older than 5 minutes to `pending` (spec §6.4); it handles a single hung request. This is **separate from the 2-minute worker leases** on lanes and jobs (`svmp_lanes.lease_until`, `svmp_jobs.lease_until`, spec §18.2), which detect a dead worker; an expired worker lease never by itself resets a delivery. |
| `last_error_*` | Latest error (spec §11). Message redacted, ≤ 1 KB. |
| `target_local_id` | The destination's local ID from `svmp_map`, sent as `target_local_id` (spec §4 "Lookups on Nodes"). 0 for creates. |
| `result_local_id`, `applied_version`, `warnings` | From the apply result. |
| `media_total`, `media_done` | Media items of this delivery; `partial` when media failed permanently (E4102–E4105). |
| `media_json` | The media objects the destination asked for in its fields result (`media[]`). When fields are applied and media is pending, the delivery moves to `phase = 'media'`, `status = 'pending'`, `attempts = 0`, and the lane sends this list in the media phase with its own slot share (spec §18.3). Schema version 2. |

**Indexes.**

| Index | Query served |
|---|---|
| `UNIQUE delivery_id` | Ack, retry, admin actions by ID. |
| `UNIQUE event_site` | Idempotent intake; "deliveries of this event". |
| `lane_claim` | **Lane claim** (§4.3.1): `WHERE site_id = %s AND status = 'pending' AND priority = %d ORDER BY created_at, id LIMIT %d` — equality on three columns, ordered by the fourth (InnoDB appends the PK `id`), so no filesort. Due retries: `WHERE site_id = %s AND status = 'retry_scheduled' AND priority = %d AND next_attempt_at <= %s ORDER BY created_at, id` (same prefix; `next_attempt_at` filtered on the small retry set). Also "release held lane": `WHERE site_id = %s AND status = 'held'`. |
| `lane_retry` | Schema version 4. Due retries of one lane in time order, without reading the whole retry set of a store that was down for hours: "does this lane have work" (`WHERE site_id = %s AND status = 'retry_scheduled' AND next_attempt_at <= %s LIMIT 1`), and bringing retries forward when the store answers again (`… AND next_attempt_at > %s`, after a successful probe or a heartbeat with a new plugin version). |
| `final_status` | Schema version 4. The console's open-work counts on every poll, index-only: `WHERE is_final = 0 GROUP BY status` (badges, Overview), held and failing items per site, the next retry time (`AND status = 'retry_scheduled'`). |
| `UNIQUE job_item` | Idempotent job fan-out (`INSERT IGNORE` per page); "is this product already queued for this destination in this job"; keyset recount by `gpid`. |
| `ordering` | Ordering-key guard: `SELECT ordering_gpid FROM … WHERE site_id = %s AND ordering_gpid IN (…) AND status = 'processing'`; stock-sequence guard (same key, `type LIKE 'stock.%'`, `status IN ('pending','retry_scheduled','processing')`, `stock_seq < %d`). |
| `job_site_status` | Job item lists (`WHERE job_id = %s AND site_id = %s AND status = 'needs_admin' AND id > %d ORDER BY id LIMIT 100`), job cancel (`… status IN ('pending','retry_scheduled','held','paused')`), counter recount (§4.15). |
| `status_updated` | Cleanup, once per final status: `WHERE status = %s AND updated_at < now − 30 d ORDER BY updated_at LIMIT 500` (final rows are not updated after `completed_at`). Failures screen `WHERE status = 'needs_admin' ORDER BY updated_at DESC, id DESC`; watchdog `WHERE status = 'processing' AND updated_at < now − 5 min`; live status counts (index-only). |
| `gpid_site` | Product detail: per-copy status `WHERE gpid = %s`; supersede check "is there a newer pending realtime delivery for this GPID and site". |

Ten secondary indexes (including the two extra unique keys; schema version 4) is the upper bound we accept on the busiest table; every proposed addition must name the query it serves and replace one if possible. `lane_retry` and `final_status` were added because their queries run on every dispatch tick and every console poll, and no existing index serves them (`lane_claim` has `priority` between `status` and `next_attempt_at`; no index starts with `is_final`).

#### 4.3.1 Lane claim algorithm [P]

One lane per destination (spec §6.3), driven by the action `svmp_dispatch_lane` in group `svmp-lane-{site_id}`. The worker holds the lane lease in `svmp_lanes` (§4.16). Per iteration, with current capacity `C = svmp_lanes.concurrency` and batch size `B`:

1. **Slots** (spec §18.3): realtime may use all `C` slots; bulk and media together at most `max(1, C − 1)`; whenever realtime items are waiting, at least 1 slot is reserved for them. Reconcile (priority 9) uses only slots bulk leaves free. The weights are filterable (`svmp_lane_priority_weights`).
2. **Candidates, by class, oldest first** (index `lane_claim (site_id,status,priority,created_at)`):
   ```sql
   SELECT id, ordering_gpid, gpid, type, version, stock_target, stock_seq, phase
   FROM {$p}svmp_deliveries
   WHERE site_id = %s AND status = 'pending' AND priority = %d
   ORDER BY created_at, id
   LIMIT %d            -- window = 4 × B, so blocked keys can be skipped
   ```
   plus the same query with `status = 'retry_scheduled' AND next_attempt_at <= %s`, merged in PHP by `created_at`. Run for priority 0, then 5, then 9, until the slots of the iteration are filled.
3. **Ordering-key constraint** (spec §6.3, §18.3): from the window, drop every row whose `ordering_gpid` has a `processing` delivery on this lane (one `IN (…)` query through `ordering`), and keep only the **first** row per `ordering_gpid` in the window. For stock rows, also drop a row if an older `stock_seq` for the same `stock_target` on this lane is `pending`, `retry_scheduled` or `processing`. A `needs_admin` older delta does not block: E3401 already triggered a stock reconcile (spec §5.3 rule 3).
4. **Supersede:** a bulk row whose GPID already has a newer realtime delivery for this site, or whose `version` is below `svmp_map.applied_version`, is closed as `skipped_stale` without a request (spec §17.3 step 5).
5. **Claim** each chosen row: `UPDATE … SET status = 'processing', lock_token = %s, locked_until = %s, updated_at = %s WHERE id = %d AND status IN ('pending','retry_scheduled')`. Rows with 0 affected rows were taken by someone else (should not happen while the lease holds) and are skipped.
6. **Send:** realtime singles via `POST /node/apply`; bulk/reconcile rows grouped into `POST /node/apply-batch` (≤ 25 items, ≤ 2 MB, spec §17.3), up to `C` requests in parallel.
7. **Flush** results and job counters in one transaction per batch (§4.15).

#### 4.3.2 Large variable products [P]

Spec §17.3: a parent with more than 200 variations is exported alone, and its variations come in pages of 100 that are applied **in order behind the parent**. Each page is its own export event and its own delivery: `type = 'variation.updated'`, `ordering_gpid` = the parent GPID, `gpid` = the first GVID of the page, and the page's GVID list in the event payload. Because all pages share the parent's ordering key, the lane's ordering constraint (one `processing` delivery per key) applies them strictly after the parent and one after another; a page whose parent delivery is not final gets E3301 (temporary) and waits.

#### 4.3.3 Export pull backpressure [P]

The job worker pulls the next export page (`GET /node/export`) only while, for **every** destination of the job, the open job items (`svmp_job_targets.pending + processing + retrying`) stay below `2 × svmp_lanes.concurrency × svmp_lanes.batch_size` (spec §17.3). This bounds the per-destination backlog (e.g. managed preset: 2 × 2 × 25 = 100 open items) and keeps `svmp_deliveries` growth proportional to apply speed, not to source speed.

---

### 4.4 `svmp_attempts`

**Purpose.** One row per network attempt. Debug and audit trail behind "Retrying" and "Needs admin". For batched requests the row is per **request**, not per item, to keep 100k-product jobs from writing 100k attempt rows per destination [P].

```sql
CREATE TABLE {$p}svmp_attempts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  delivery_id varchar(32) NOT NULL DEFAULT '',
  batch_ref varchar(32) NOT NULL DEFAULT '',
  item_count smallint(5) unsigned NOT NULL DEFAULT 1,
  site_id varchar(16) NOT NULL,
  attempt_no smallint(5) unsigned NOT NULL DEFAULT 1,
  started_at datetime NOT NULL,
  duration_ms int(10) unsigned NOT NULL DEFAULT 0,
  http_status smallint(5) unsigned NOT NULL DEFAULT 0,
  outcome varchar(20) NOT NULL,
  error_code varchar(16) NOT NULL DEFAULT '',
  error_message text NULL,
  response_excerpt text NULL,
  load_hint varchar(64) NOT NULL DEFAULT '',
  request_bytes int(10) unsigned NOT NULL DEFAULT 0,
  is_probe tinyint(1) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY delivery_attempt (delivery_id,attempt_no),
  KEY batch_ref (batch_ref),
  KEY started_at (started_at),
  KEY site_started (site_id,started_at)
) {$cc};
```

| Column | Meaning |
|---|---|
| `delivery_id` | Set for single applies and for **failed items** of a batch (each failed item gets its own row so its drawer shows the error). Empty for the batch-level row. |
| `batch_ref`, `item_count` | Batch request reference (`bat_` ULID [P]) and number of items. Successful batch items are not given individual rows. **Implemented [P]:** a failure of one delivery that its own request row does not describe (an item of a batch, an item that failed inside a successful response, a request that could not be built, a partial media result) is recorded as an *item record*: `delivery_id` set, `batch_ref` of the batch (or empty), `item_count = 0`, `outcome` `http_error`, `network_error`, `item_error`, `not_sent` or `partial`. The website health panel lists requests only (`item_count > 0`); the delivery history reads both. |
| `outcome` | Node result (`applied`, `partial`, `skipped_stale`, `skipped_excluded`, `failed`, `incomplete`) or transport outcome (`timeout`, `http_error`, `connection_error`). |
| `load_hint` | Raw `X-Svmp-Load` value of the response (spec §18.4), for capacity diagnostics. |
| `response_excerpt` | ≤ 2 KB after redaction (security.md §8). |
| `is_probe` | 1 for circuit-breaker probes (spec §7). |

**Indexes.** `delivery_attempt`: delivery drawer `WHERE delivery_id = %s ORDER BY id`. `batch_ref`: batch drill-down. `started_at`: cleanup. `site_started`: website health panel (last N attempts, error rate, p95 duration).

**Retention.** 30 days (spec §10), except the most recent attempt of a non-final delivery **[P]**.

**Growth.** Realtime: `≈ E × f × (1 + r × k)`. Jobs: `≈ items / batch_size × (1 + retry rate)` + one row per failed item.

---

### 4.5 `svmp_map`

**Purpose.** Global identity map: GPID / GVID / `gm_` ↔ (`site_id`, local post ID) (spec §4), plus the Hub's per-copy sync state for the UI.

```sql
CREATE TABLE {$p}svmp_map (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  gpid varchar(32) NOT NULL,
  kind varchar(12) NOT NULL,
  site_id varchar(16) NOT NULL,
  local_id bigint(20) unsigned NOT NULL,
  parent_gpid varchar(32) NOT NULL DEFAULT '',
  role varchar(8) NOT NULL DEFAULT 'copy',
  product_type varchar(32) NOT NULL DEFAULT '',
  sku varchar(100) NOT NULL DEFAULT '',
  gtin varchar(64) NOT NULL DEFAULT '',
  sha256 char(64) NOT NULL DEFAULT '',
  applied_version int(10) unsigned NOT NULL DEFAULT 0,
  applied_stock_seq bigint(20) unsigned NOT NULL DEFAULT 0,
  snapshot_hash char(64) NOT NULL DEFAULT '',
  copy_state varchar(20) NOT NULL DEFAULT 'in_sync',
  drift tinyint(1) unsigned NOT NULL DEFAULT 0,
  drift_fields text NULL,
  modified_fields text NULL,
  excluded tinyint(1) unsigned NOT NULL DEFAULT 0,
  last_delivery_id varchar(32) NOT NULL DEFAULT '',
  last_synced_at datetime NULL DEFAULT NULL,
  link_method varchar(12) NOT NULL DEFAULT 'created',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY gpid_site (gpid,site_id),
  UNIQUE KEY site_local (site_id,kind,local_id),
  KEY parent (parent_gpid),
  KEY site_state (site_id,copy_state),
  KEY site_sku (site_id,sku),
  KEY sha256 (sha256)
) {$cc};
```

| Column | Meaning |
|---|---|
| `kind` | `product`, `variation`, `media`. |
| `role` | `source`, `copy` or `detached` (mirrors `_svmp_role`, spec §4). Exactly one `source` row per `gpid`. `detached` after disconnect or relationship removal; re-pairing relinks. |
| `product_type`, `sku`, `gtin` | Values at last sync; SKU (trimmed, same type) and GTIN matching in the Link phase (spec §4, §17.3 step 2). GTIN uniqueness errors → E3003. |
| `applied_version` | Last version applied on that site. The Hub sends only fields whose `field_versions[f] > applied_version` (spec §5.3 rule 1); `0` means "send the full eligible field set". |
| `applied_stock_seq` | Last `stock_seq` applied on that site (mirrors `_svmp_stock_seq`), used by `stock.set` rebase and digest verify. |
| `snapshot_hash` | `_svmp_hash` reported by the Node (digest, spec §7). |
| `copy_state` | UI copy status (spec §6.1) in snake_case: `in_sync`, `modified`, `partial`, `pending`, `processing`, `retrying`, `needs_admin`, `conflict`, `excluded`, `paused`, `detached`. |
| `drift`, `drift_fields` | Locally drifted source-controlled fields **by name**, as reported by the Node through the digest and heartbeat (`drift_fields`, spec §15 mode A); `drift = 1` when the list is non-empty. E2010 rejections also set it, but they are only a backstop (stale rule cache, older plugin). Cleared field by field when the next source change overwrites the value. Shown as a badge next to the copy status. |
| `link_method` | `created`, `sku_match`, `gtin_match`, `manual`, `re_adopt`. |

**Indexes.**

| Index | Query served |
|---|---|
| `UNIQUE gpid_site` | "Where does this product live?" `WHERE gpid = %s`; ack upsert; `applied_version` lookup per send. |
| `UNIQUE site_local` | Resolve (`source_site`, `source_id`) → GPID at intake; digest merge-join on the Hub side in keyset order (`WHERE site_id = %s AND kind = 'product' AND local_id > %d ORDER BY local_id LIMIT 500`). |
| `parent` | All variations of a product. |
| `site_state` | Products list filters per site and state; hourly gauges (§12). |
| `site_sku` | Link phase: `WHERE site_id = %s AND sku IN (…)` for a page of 500 destination SKUs. |
| `sha256` | Media de-duplication across the network. |

**Retention.** Kept as long as the product exists. Deleted when a `product.deleted` (force delete) succeeds on that site, or when an admin purges a site.

**Growth.** `Σ_sites (products + variations + synced attachments)`; see §17. This is the largest steady-state table.

---

### 4.6 `svmp_term_map`

**Purpose.** Global term identity (`gt_`) and attribute taxonomy identity (`ga_`) ↔ (`site_id`, local term ID / `attribute_id`) for `product_cat`, `product_tag`, `product_brand` and `pa_*` (spec §4, §5.4).

```sql
CREATE TABLE {$p}svmp_term_map (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  gtid varchar(32) NOT NULL,
  kind varchar(20) NOT NULL DEFAULT 'term',
  taxonomy varchar(32) NOT NULL,
  site_id varchar(16) NOT NULL,
  local_term_id bigint(20) unsigned NOT NULL,
  parent_gtid varchar(32) NOT NULL DEFAULT '',
  slug varchar(200) NOT NULL DEFAULT '',
  name varchar(200) NOT NULL DEFAULT '',
  role varchar(8) NOT NULL DEFAULT 'copy',
  link_method varchar(12) NOT NULL DEFAULT 'created',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY gtid_site (gtid,site_id),
  UNIQUE KEY site_term (site_id,kind,taxonomy,local_term_id),
  KEY tax_slug (taxonomy,slug(100)),
  KEY parent (parent_gtid)
) {$cc};
```

| Column | Meaning |
|---|---|
| `gtid` | `gt_` ULID for terms, `ga_` ULID for attribute taxonomies (spec §4). |
| `kind` | `term` (rows in `wp_terms`: categories, tags, brands, attribute terms) or `attribute_taxonomy` (rows in `{$wpdb->prefix}woocommerce_attribute_taxonomies`; `local_term_id` = `attribute_id`; `taxonomy` = `pa_{slug}`). Attribute taxonomies cannot hold term meta, so this map is their only identity store. |
| `taxonomy` | `product_cat`, `product_tag`, `product_brand`, `pa_{slug}`. `varchar(32)` fits the WordPress taxonomy-name limit [K]. |
| `parent_gtid` | Category hierarchy; for attribute terms, the `ga_` of their attribute taxonomy [P]. |
| `slug`, `name` | Values at last sync; `tax_slug` links an existing destination term by slug before creating one. |

**Indexes.** `gtid_site`: resolve `refs` for a destination (spec §4: the Hub sends local term/attribute IDs). `site_term`: resolve a source term to a `gtid`. `tax_slug`: slug linking. `parent`: rebuild subtree.

**Retention.** Kept while the term exists. A `term.updated` for a deleted term (`delete_term`, `woocommerce_attribute_deleted`, spec §5.4) removes that site's row. **Growth.** Usually < 100,000 rows.

---

### 4.7 `svmp_rules`

**Purpose.** Versioned rule documents (spec §10, §16) at three scopes: **network defaults**, **destination-site defaults**, and **relationship overrides**. Product-level settings live on the product (`_svmp_exclude` and per-product overrides). Each save creates a new `set_version`; all versions are kept (spec §10 "Rule set versions: All kept").

```sql
CREATE TABLE {$p}svmp_rules (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  rule_id varchar(32) NOT NULL,
  set_version int(10) unsigned NOT NULL,
  scope varchar(12) NOT NULL DEFAULT 'network',
  scope_id varchar(32) NOT NULL DEFAULT '',
  kind varchar(20) NOT NULL,
  name varchar(190) NOT NULL DEFAULT '',
  priority smallint(5) unsigned NOT NULL DEFAULT 100,
  enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
  is_active tinyint(1) unsigned NOT NULL DEFAULT 0,
  definition longtext NOT NULL,
  comment varchar(500) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY rule_version (rule_id,set_version),
  KEY active_scope (is_active,scope,scope_id,kind,priority),
  KEY set_version (set_version)
) {$cc};
```

| Column | Meaning |
|---|---|
| `rule_id` | `rul_` ULID (spec §4), stable across versions. |
| `scope`, `scope_id` | `network` (`''`), `site` (`site_id` of the destination), `relationship` (`rel_…`). Resolution order: product → relationship → destination site → network; exclusions win at the same level (spec §16). |
| `kind` | `field` (exclusions, mapping, images, categories, attributes), `product_filter`, `inventory`, `price`, `conflict`, `deletion`. Routing is no longer a rule kind: routing = active `svmp_relationships` (spec §15). |
| `definition` | JSON validated by schema on save. |
| `is_active` | 1 for the current version of each (`rule_id`). Activation flips `is_active` in one transaction. |

**Indexes.** `active_scope`: intake loads the active rules per scope (`WHERE is_active = 1 AND scope IN ('network','site','relationship') AND scope_id IN ('', %s, %s)`), compiled and cached per `(relationship_id, max set_version)` in object cache group `svmp`. `rule_version`: "which rule applied" on a delivery. `set_version`: diff two versions.

**Retention.** All versions kept (spec §10). **Growth.** Small (thousands of rows).

---

### 4.8 `svmp_conflicts`

**Purpose.** Conflict records and history (spec §8), including the losing values. Only fields in a two-way relationship's `incoming_fields`, and `stock.set`, can conflict (spec §8, §15).

```sql
CREATE TABLE {$p}svmp_conflicts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  conflict_id varchar(32) NOT NULL,
  gpid varchar(32) NOT NULL,
  field varchar(64) NOT NULL,
  relationship_id varchar(32) NOT NULL DEFAULT '',
  policy varchar(16) NOT NULL,
  status varchar(12) NOT NULL DEFAULT 'open',
  event_id_a varchar(32) NOT NULL,
  site_a varchar(16) NOT NULL,
  version_a int(10) unsigned NOT NULL DEFAULT 0,
  value_a longtext NULL,
  event_id_b varchar(32) NOT NULL,
  site_b varchar(16) NOT NULL,
  base_version_b int(10) unsigned NOT NULL DEFAULT 0,
  value_b longtext NULL,
  resolution varchar(12) NOT NULL DEFAULT '',
  resolved_value longtext NULL,
  resolved_by bigint(20) unsigned NOT NULL DEFAULT 0,
  resolved_at datetime NULL DEFAULT NULL,
  result_version int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY conflict_id (conflict_id),
  KEY status_created (status,created_at),
  KEY gpid_field (gpid,field)
) {$cc};
```

`conflict_id` is `cfl_` + ULID (spec §4). `policy`: `source_wins`, `master_wins`, `latest_wins`, `manual`. `status`: `open`, `resolved`, `dismissed`. `result_version`: the v+1 the **source** emits after applying the resolution (spec §8).

**Indexes.** `status_created`: conflict queue. `gpid_field`: open-conflict check at intake; product history.

**Retention.** 180 days (spec §10) after `resolved_at`; open conflicts are never auto-deleted.

---

### 4.9 `svmp_audit_log`

**Purpose.** Admin actions on the Hub with user, IP and before/after values (spec §9.6). Readable only with `svmp_view_audit`.

```sql
CREATE TABLE {$p}svmp_audit_log (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  occurred_at datetime NOT NULL,
  category varchar(20) NOT NULL DEFAULT 'admin',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_login varchar(60) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  action varchar(64) NOT NULL,
  object_type varchar(32) NOT NULL DEFAULT '',
  object_id varchar(64) NOT NULL DEFAULT '',
  before_value longtext NULL,
  after_value longtext NULL,
  context text NULL,
  PRIMARY KEY  (id),
  KEY occurred_at (occurred_at),
  KEY object (object_type,object_id),
  KEY user_occurred (user_id,occurred_at),
  KEY category_action (category,action,occurred_at)
) {$cc};
```

`category`: `admin`, `connection`, `rules`, `job`, `system`, `notification` (every notification delivery, spec §13). `action` examples: `rules.save`, `relationship.create`, `relationship.mode_change`, `job.create`, `job.cancel`, `site.pause`, `delivery.retry`, `conflict.resolve`, `site.connect`, `site.disconnect`, `key.rotate`, `product.unlink`, `notification.sent`. Secrets appear as `"[redacted]"`.

Nodes record their own admin actions in `svmp_node_log` with `category = 'audit'`, kept 365 days (spec §9.6, §5.3 below); spec §10 lists `svmp_audit_log` as a Hub table.

**Retention.** 365 days (spec §10). Personal-data exporter/eraser (§14).

---

### 4.10 `svmp_metrics_hourly`

**Purpose.** Pre-aggregated counters and gauges for dashboards and charts (§12). Unchanged from 0.1 except new metrics in §12.1.

```sql
CREATE TABLE {$p}svmp_metrics_hourly (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  bucket_start datetime NOT NULL,
  site_id varchar(16) NOT NULL DEFAULT '',
  metric varchar(48) NOT NULL,
  count_value bigint(20) NOT NULL DEFAULT 0,
  sum_value bigint(20) NOT NULL DEFAULT 0,
  max_value bigint(20) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY bucket_site_metric (bucket_start,site_id,metric),
  KEY metric_bucket (metric,bucket_start),
  KEY site_metric_bucket (site_id,metric,bucket_start)
) {$cc};
```

Writes: `INSERT … ON DUPLICATE KEY UPDATE count_value = count_value + VALUES(count_value), …`, buffered per request/batch and flushed once (`VALUES()` is deprecated in MySQL 8.0.20+ but MariaDB lacks the row-alias form; wrapped in a helper [K]).

**Retention.** 400 days (spec §10). **Growth.** `24 × metrics × (sites + 1)` rows/day.

---

### 4.11 `svmp_rate_limits`

**Purpose.** DB fallback for token buckets when no persistent object cache exists (spec §9.6: Hub intake 20 req/s, burst 60 per site), plus per-IP failure buckets and pairing-attempt buckets.

```sql
CREATE TABLE {$p}svmp_rate_limits (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  bucket_key varchar(64) NOT NULL,
  tokens_milli bigint(20) NOT NULL DEFAULT 0,
  refilled_ms bigint(20) unsigned NOT NULL DEFAULT 0,
  rate_milli_per_s int(10) unsigned NOT NULL DEFAULT 20000,
  burst_milli int(10) unsigned NOT NULL DEFAULT 60000,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY bucket_key (bucket_key),
  KEY updated_at (updated_at)
) {$cc};
```

`bucket_key`: `site:{site_id}`, `ipfail:{sha1(ip)}`, `pair:{sha1(ip)}` [P]. **Atomic consume** in one statement (no read-modify-write race):

```sql
UPDATE {$p}svmp_rate_limits
SET tokens_milli = LEAST(burst_milli, tokens_milli + (%d - refilled_ms) * rate_milli_per_s DIV 1000) - 1000,
    refilled_ms = %d, updated_at = %s
WHERE bucket_key = %s
  AND LEAST(burst_milli, tokens_milli + (%d - refilled_ms) * rate_milli_per_s DIV 1000) >= 1000
```

1 affected row = allowed; 0 = limited (or bucket missing → `INSERT IGNORE` a full bucket and retry once). With a persistent object cache the same algorithm runs in `wp_cache_*` and this table is not touched.

**Retention.** Rows idle > 1 day deleted by cleanup [P]. **Growth.** ≤ sites + recent failing IPs.

---

### 4.12 `svmp_relationships`

**Purpose.** Directed `source → destination` pairs with mode and overrides (spec §15). Routing is exactly the set of `active` rows.

```sql
CREATE TABLE {$p}svmp_relationships (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  relationship_id varchar(32) NOT NULL,
  source_site varchar(16) NOT NULL,
  destination_site varchar(16) NOT NULL,
  mode varchar(8) NOT NULL DEFAULT 'one_way',
  status varchar(8) NOT NULL DEFAULT 'draft',
  incoming_fields text NULL,
  included_since longtext NULL,
  local_edit_policy varchar(24) NOT NULL DEFAULT 'protect_excluded_only',
  conflict_policy varchar(16) NOT NULL DEFAULT 'source_wins',
  rule_set_id varchar(32) NOT NULL DEFAULT '',
  overrides longtext NULL,
  revision int(10) unsigned NOT NULL DEFAULT 1,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY relationship_id (relationship_id),
  UNIQUE KEY pair (source_site,destination_site),
  KEY destination_status (destination_site,status)
) {$cc};
```

| Column | Meaning |
|---|---|
| `relationship_id` | `rel_` ULID. |
| `mode` | `one_way` (default) or `two_way`. |
| `status` | `active`, `paused`, `draft`. |
| `incoming_fields` | JSON array; two-way only; default empty (spec §15 mode B). |
| `included_since` | JSON `{ field: "2026-10-16 14:31:20" }`: when each field last became synced for this relationship (spec §16 "Enforcement data"). Written whenever a rule change re-includes a field. Used at send time (§4.13) so lagging deliveries never back-fill a re-included field. |
| `local_edit_policy` | `protect_excluded_only` (default, pending D-29), `allow_and_keep`, `allow_until_next_change`. |
| `conflict_policy` | Spec §8 policies. |
| `rule_set_id`, `overrides` | `rule_id` of the relationship-scope rule in `svmp_rules` (history), and the current compiled override JSON (fast path for intake). Both are written in one transaction. |
| `revision` | Optimistic lock for admin edits (`UPDATE … WHERE id = %d AND revision = %d`). |

**Indexes.** `UNIQUE pair`: intake routing (`WHERE source_site = %s AND status = 'active'` — left prefix) and the two-way check for a proposal (`WHERE source_site = %s AND destination_site = %s`). `destination_status`: "what flows into this site", destination dashboards.

**Retention.** Kept until deleted by an admin (audited). **Growth.** ≤ sites² ; typically < 100 rows.

---

### 4.13 `svmp_product_state`

**Purpose.** Hub canonical field state per GPID (and per GVID) (spec §5.3 rule 1, §17.4). Source of every outbound apply body and of the self-healing check against the source's `field_hashes`. Also holds the per-target stock sequence counter.

```sql
CREATE TABLE {$p}svmp_product_state (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  gpid varchar(32) NOT NULL,
  parent_gpid varchar(32) NOT NULL DEFAULT '',
  source_site varchar(16) NOT NULL,
  product_type varchar(32) NOT NULL DEFAULT '',
  title varchar(190) NOT NULL DEFAULT '',
  sku varchar(100) NOT NULL DEFAULT '',
  version int(10) unsigned NOT NULL DEFAULT 0,
  fields_encoding varchar(8) NOT NULL DEFAULT 'gzip',
  fields_blob longblob NULL,
  field_versions longtext NULL,
  field_hashes longtext NULL,
  field_changed_at longtext NULL,
  state_hash char(64) NOT NULL DEFAULT '',
  stock_seq bigint(20) unsigned NOT NULL DEFAULT 0,
  needs_snapshot tinyint(1) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY gpid (gpid),
  KEY parent (parent_gpid),
  KEY source_updated (source_site,updated_at),
  KEY needs_snapshot (needs_snapshot,updated_at),
  KEY sku (sku)
) {$cc};
```

| Column | Meaning |
|---|---|
| `gpid` | `gp_` for products, `gv_` for variations (own row, own `version`) [P]. |
| `version` | Latest source version merged. |
| `title`, `sku` | The product's name and SKU from `fields`, kept for the admin queue's search and sort (schema 3). Variations keep their own SKU and an empty title (they are found through their parent). |
| `fields_blob` | `gzdeflate( wp_json_encode( fields ) )` of all sync-eligible fields (spec §17.4). |
| `field_versions` | JSON `{ field: version_in_which_it_last_changed }`. Outbound delta = fields with `field_versions[f] > svmp_map.applied_version`, then filtered by effective rules (spec §16). |
| `field_changed_at` | JSON `{ field: datetime }`: when each field last changed at the source (spec §16 "Enforcement data"). **Send rule:** a field goes into an outbound delta only if `field_versions[f] > svmp_map.applied_version` **and**, when the relationship has `included_since[f]`, `field_changed_at[f] ≥ included_since[f]`. A value that changed before the field was re-included is therefore never sent by an ordinary (possibly lagging) delivery; only an explicit `apply_rules` job back-fills it (spec §16). |
| Deleted meta | When an allow-listed meta key is deleted at the source, the state keeps a tombstone (`fields["meta:_key"] = {"deleted": true}` with its own version and timestamp), and outbound deltas carry it as an explicit **`meta_deleted`** marker, never as an absent field (spec §16). |
| `field_hashes` | JSON `{ field: sha256 }` from the last event; compared with the merged state. Mismatch or missing field → `needs_snapshot = 1` → `GET /node/product/{id}/snapshot` (spec §5.3 self-healing). |
| `stock_seq` | Last `stock_seq` assigned for this stock target (`gp_` for simple, `gv_` for variations). Incremented with `UPDATE … SET stock_seq = LAST_INSERT_ID(stock_seq + 1) WHERE gpid = %s` inside the intake transaction (atomic, no gap on commit) [K: `LAST_INSERT_ID(expr)` pattern]. |

**Write pattern.** Intake: `SELECT … FOR UPDATE` by `gpid`, merge changed values (only if `event.version > state.version`), recompute `field_versions` for changed fields, write back in the same transaction as the event and deliveries. Export items replace the whole blob.

**Indexes.** `UNIQUE gpid`: every intake and every send. `parent`: variable-product apply (parent + variations in one body). `source_updated`: per-source verify scope. `needs_snapshot`: self-healing worker `WHERE needs_snapshot = 1 ORDER BY updated_at LIMIT 50`. `sku`: the queue's search by SKU (prefix match).

**Retention.** Kept while the GPID exists (deleted with `product.deleted` on the source). **Growth.** ≈ 1–2 KB compressed per product (spec §17.4, to be measured; D-30), ≈ 0.3–0.6 KB per variation.

---

### 4.14 Jobs: `svmp_jobs`, `svmp_job_targets`, `svmp_job_samples`

**Purpose.** Persistent jobs for initial sync, resync, reconciliation and rule application (spec §17), with server-side progress (spec §19).

```sql
CREATE TABLE {$p}svmp_jobs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  job_id varchar(32) NOT NULL,
  type varchar(16) NOT NULL,
  source_site varchar(16) NOT NULL,
  filter_json longtext NULL,
  options_json text NULL,
  state varchar(24) NOT NULL DEFAULT 'queued',
  phase varchar(12) NOT NULL DEFAULT 'discover',
  priority_class varchar(10) NOT NULL DEFAULT 'bulk',
  source_cursor varchar(255) NOT NULL DEFAULT '',
  discovered int(10) unsigned NOT NULL DEFAULT 0,
  progress_rev int(10) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  started_at datetime NULL DEFAULT NULL,
  finished_at datetime NULL DEFAULT NULL,
  last_progress_at datetime NULL DEFAULT NULL,
  lease_owner varchar(64) NOT NULL DEFAULT '',
  lease_until datetime NULL DEFAULT NULL,
  pause_reason varchar(32) NOT NULL DEFAULT '',
  error_summary text NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY job_id (job_id),
  KEY state_lease (state,lease_until),
  KEY source_state (source_site,state),
  KEY finished_at (finished_at)
) {$cc};

CREATE TABLE {$p}svmp_job_targets (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  job_id varchar(32) NOT NULL,
  site_id varchar(16) NOT NULL,
  relationship_id varchar(32) NOT NULL DEFAULT '',
  state varchar(24) NOT NULL DEFAULT 'queued',
  discovered int(10) unsigned NOT NULL DEFAULT 0,
  eligible int(10) unsigned NOT NULL DEFAULT 0,
  skipped_by_reason text NULL,
  pending int(10) unsigned NOT NULL DEFAULT 0,
  processing int(10) unsigned NOT NULL DEFAULT 0,
  retrying int(10) unsigned NOT NULL DEFAULT 0,
  succeeded int(10) unsigned NOT NULL DEFAULT 0,
  skipped int(10) unsigned NOT NULL DEFAULT 0,
  failed_temp int(10) unsigned NOT NULL DEFAULT 0,
  failed_perm int(10) unsigned NOT NULL DEFAULT 0,
  cancelled int(10) unsigned NOT NULL DEFAULT 0,
  media_pending int(10) unsigned NOT NULL DEFAULT 0,
  media_done int(10) unsigned NOT NULL DEFAULT 0,
  media_failed int(10) unsigned NOT NULL DEFAULT 0,
  checkpoint longtext NULL,
  counters_rev int(10) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY job_site (job_id,site_id),
  KEY site_state (site_id,state)
) {$cc};

CREATE TABLE {$p}svmp_job_samples (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  job_id varchar(32) NOT NULL,
  sampled_at datetime NOT NULL,
  succeeded int(10) unsigned NOT NULL DEFAULT 0,
  failed int(10) unsigned NOT NULL DEFAULT 0,
  processing int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY job_minute (job_id,sampled_at)
) {$cc};
```

| Column | Meaning |
|---|---|
| `svmp_jobs.type` | `initial_sync`, `resync`, `reconcile`, `apply_rules` (spec §17.1). The nightly reconciliation is a `reconcile` job; its results are the job's targets, counters and the deliveries it created (no separate results table). |
| `state` | `queued`, `running`, `paused`, `retrying`, `completed`, `completed_with_errors`, `failed`, `cancelled`, `stalled` (spec §17.2). |
| `phase` | `discover`, `link`, `transfer`, `media`, `catch_up`, `verify` (spec §17.3). |
| `source_cursor` | Hub's committed cursor into the source scan (opaque, from `/node/export`). Mirrors the Node's `svmp_export_cursors` (§5.6). |
| `discovered` | Source-side discovery count (same for all targets); per-target `eligible` differs by destination rules. |
| `progress_rev` | Incremented with every counter flush; the progress endpoint's **ETag** is `"{job_id}:{progress_rev}"` → `304` when unchanged (spec §19). |
| `lease_owner`, `lease_until` | Job worker lease (2 min, renewed per batch, spec §18.2). |
| `pause_reason` | `admin`, `backpressure`, `maintenance_window`, `circuit_open`, `source_unreachable`. |
| `svmp_job_targets` counters | See the bucket table below. `skipped_by_reason` is JSON (`{"type":12,"filter":340,"excluded":5}`) of discovery-time skips. |
| `checkpoint` | JSON per target: `{ "phase": "transfer", "link_cursor": "…", "verify_cursor": "…", "requeued_once": true }`. |
| `svmp_job_samples` | One row per job per minute: totals across targets (spec §19). |

**Counter buckets [P].** Each job delivery is counted in exactly one bucket, so `pending + processing + retrying + succeeded + skipped + failed_perm + cancelled = eligible` once Transfer has enqueued everything:

| Delivery status | Bucket |
|---|---|
| `pending`, `held`, `paused`, `conflict`, `awaiting_approval` | `pending` |
| `processing` | `processing` |
| `retry_scheduled` | `retrying` (and `failed_temp += 1` per temporary failure, monotonic) |
| `succeeded`, `partial` | `succeeded` (`partial` also `media_failed += 1`) |
| `skipped_stale`, `excluded` | `skipped` |
| `needs_admin` | `failed_perm` |
| `cancelled` | `cancelled` |

Derived (spec §19): `percent = (succeeded + failed_perm + skipped) / eligible`; final state `completed_with_errors` when `failed_perm + media_failed > 0`.

**Indexes.** `UNIQUE job_id`. `state_lease`: watchdog `WHERE state IN ('running','retrying') AND lease_until < %s` and "active jobs" (`state IN ('queued','running','paused','retrying','stalled')`) — one request for all active jobs (spec §19). `source_state`: "is a job already running for this source" (one active `initial_sync` per source/destination pair [P]). `finished_at`: cleanup. `UNIQUE job_site`: counter flush target and progress read. `site_state`: destination health panel ("jobs touching this site"). `UNIQUE job_minute`: idempotent sampling (`INSERT IGNORE`).

**Retention [P]** (spec §10 is silent): jobs and targets 90 days after `finished_at`; samples 30 days after the job finishes. Job deliveries follow delivery retention.

**Growth.** One job row + N target rows per job; ~140 samples for a 2.3 h job. Negligible.

---

### 4.15 Counter flush design [P]

Spec §17.1: counters are updated in the same transaction as the delivery status changes, batched per worker, never per row; the dashboard never counts deliveries.

**Per batch result (lane worker, one destination):**

```sql
START TRANSACTION;
-- 1. one conditional UPDATE per delivery (each carries its own result_local_id / applied_version)
UPDATE {$p}svmp_deliveries
   SET status = %s, is_final = %d, applied_version = %d,
       result_local_id = %d, completed_at = %s, updated_at = %s, lock_token = ''
 WHERE id = %d AND status = 'processing' AND lock_token = %s;
-- … PHP adds the transition to an in-memory delta only when affected_rows = 1
-- 2. one UPDATE per (job_id, site_id) touched by the batch
UPDATE {$p}svmp_job_targets
   SET processing = processing - %d, succeeded = succeeded + %d, retrying = retrying + %d,
       failed_temp = failed_temp + %d, failed_perm = failed_perm + %d, skipped = skipped + %d,
       media_pending = media_pending + %d, counters_rev = counters_rev + 1, updated_at = %s
 WHERE job_id = %s AND site_id = %s;
-- 3. one UPDATE per job touched
UPDATE {$p}svmp_jobs SET progress_rev = progress_rev + 1, last_progress_at = %s, lease_until = %s
 WHERE job_id = %s AND lease_owner = %s;
-- 4. svmp_events.deliveries_open decrements, grouped per event (realtime only; export events too)
COMMIT;
```

- Deltas are computed from rows actually transitioned (`affected_rows = 1`), so a reaper race or a duplicate result can never double-count.
- Lock contention is low: one lane worker per destination writes that destination's target row; the job row is shared by N lanes but updated once per batch. If step 3 affects 0 rows (lease lost), the transaction still commits steps 1–2 (the delivery results are true) and the worker raises E5004 and stops [P].
- The watchdog's per-minute sample reads `SUM(...)` over the job's N target rows (N small) and inserts one `svmp_job_samples` row.
- **Repair:** `wp svmp jobs recount <job_id>` (and an automatic run when a job finishes) recomputes buckets with a keyset scan over `job_item` (`WHERE job_id = %s AND site_id = %s AND gpid > %s ORDER BY gpid LIMIT 1000`) and overwrites the counters inside one short transaction per target.
- Realtime (non-job) deliveries feed only `svmp_metrics_hourly` and `svmp_events.deliveries_open`.

**As implemented (Phase 9) [P].** The job worker does not keep deltas. After each step it refreshes the counters with one grouped read of the job's deliveries (`SELECT site_id, status, phase, COUNT(*) … WHERE job_id = %s GROUP BY …`, covered by `job_site_status`) and writes only the target rows that changed (`counters_rev + 1`, `progress_rev + 1`). The counters therefore always equal a recount: `wp svmp jobs recount` runs the same read, and drift from a crashed worker cannot occur. The dashboard and the progress API still never count deliveries; they read `svmp_job_targets`. Bucket mapping: `pending`, `paused`, `awaiting_approval`, `conflict` → pending; `processing`; `retry_scheduled`, `held` → retrying; `succeeded`; `skipped_stale`, `excluded` → skipped; `needs_admin` → failed_perm; `cancelled`. A delivery in the **media phase** has its fields applied, so its product is on the store: it counts as `succeeded` whatever its status, and its images are counted apart, in images (0.14.0-beta.3): `media_done` = images copied (`SUM(media_done)`), `media_pending` = images still to copy on open media deliveries, `media_failed` = images missing on media deliveries that ended otherwise (`partial`, `needs_admin`, `cancelled`). Images that wait for a retry therefore never hold the product count back; the job still waits for them before it finishes, and ends `completed_with_errors` when `failed_perm + media_failed > 0`. The same read is run by the watchdog before it marks a job stalled, and after each run of the delivery engine (`JobRunner::refresh()`), so a job page shows a batch's results as soon as they are recorded. The cost is one index range read per job per worker step. It is measured in Phase 10, and the delta design above remains the fallback if that read shows up at D-100k.

---

### 4.16 `svmp_lanes`

**Purpose.** Per-destination lane lease and adaptive capacity state (spec §18.2, §18.4). One row per destination site.

```sql
CREATE TABLE {$p}svmp_lanes (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  site_id varchar(16) NOT NULL,
  state varchar(12) NOT NULL DEFAULT 'open',
  hold_reason varchar(24) NOT NULL DEFAULT '',
  lease_owner varchar(64) NOT NULL DEFAULT '',
  lease_until datetime NULL DEFAULT NULL,
  preset varchar(16) NOT NULL DEFAULT 'managed',
  concurrency tinyint(3) unsigned NOT NULL DEFAULT 2,
  max_concurrency tinyint(3) unsigned NOT NULL DEFAULT 3,
  batch_size smallint(5) unsigned NOT NULL DEFAULT 25,
  max_batch smallint(5) unsigned NOT NULL DEFAULT 25,
  rpm_limit int(10) unsigned NOT NULL DEFAULT 120,
  tokens_milli bigint(20) NOT NULL DEFAULT 0,
  tokens_refilled_ms bigint(20) unsigned NOT NULL DEFAULT 0,
  latency_p95_ms int(10) unsigned NOT NULL DEFAULT 0,
  latency_window longtext NULL,
  error_rate decimal(5,4) NOT NULL DEFAULT 0.0000,
  healthy_streak smallint(5) unsigned NOT NULL DEFAULT 0,
  last_load_hint varchar(64) NOT NULL DEFAULT '',
  queue_depth_trend smallint(6) NOT NULL DEFAULT 0,
  backoff_until datetime NULL DEFAULT NULL,
  windows_json text NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY site_id (site_id),
  KEY lease_until (lease_until)
) {$cc};
```

| Column | Meaning |
|---|---|
| `state`, `hold_reason` | `open`, `held` (`auth` — any of E2001, E2002, E2003, E2004, E2007, E2008, E2009 holds the whole lane and drains automatically once fixed (spec §7); `circuit_open`; `node_outdated`), `paused` (admin). |
| `lease_owner`, `lease_until` | Lease: `UPDATE … SET lease_owner = %s, lease_until = now + 120 s WHERE site_id = %s AND (lease_until IS NULL OR lease_until < %s OR lease_owner = %s)`; renewed every batch (spec §18.2). |
| `preset` | `shared` (10/1/30), `managed` (25/2/120), `vps` (50/4/300), `custom` (spec §18.4 presets). |
| `concurrency`, `batch_size` | Current AIMD values within `1..max_concurrency` and `5..max_batch`. |
| `rpm_limit`, `tokens_*` | Per-destination outbound token bucket (default 120 req/min). |
| `latency_p95_ms`, `latency_window` | p95 apply time over the last 50 requests (ring buffer JSON). |
| `error_rate`, `healthy_streak` | AIMD inputs: +1 step after 5 healthy batches; halve on 429/503/timeout/p95 > 10 s or `m > 85` / growing `q` (spec §18.4). |
| `backoff_until` | Honoured `Retry-After` (≤ 1 h). |
| `windows_json` | Maintenance / quiet hours: bulk paused, realtime continues. |

Global Hub outbound concurrency (default 8) is an option (`svmp_hub_concurrency`), enforced with a counting semaphore in the object cache or a `svmp_rate_limits` row [P].

**Retention.** Kept while the site exists. **Growth.** One row per destination.

---

## 5. Node tables

### 5.0 `svmp_nonces` (both roles, shared)

**Purpose.** Authoritative replay store (spec §9.3). `wp_cache_add()` is the fast path; this table decides.

```sql
CREATE TABLE {$p}svmp_nonces (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  nonce_hash char(64) NOT NULL,
  site_id varchar(16) NOT NULL DEFAULT '',
  expires_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY nonce_hash (nonce_hash),
  KEY expires_at (expires_at)
) {$cc};
```

`nonce_hash = sha256( site_id . "|" . nonce )`. Insert with `INSERT IGNORE`; 0 affected rows → replay (E2005). Recorded only **after** the signature is valid (api-specification.md §3.4). `expires_at = now + 900 s`.

**Retention.** 900 s (spec §10): cleanup deletes `WHERE expires_at < now` in batches every 10 minutes and opportunistically (1 in 100 requests). **Growth.** ≤ request rate × 900 s, e.g. 20 req/s × 900 ≈ 18,000 rows peak per sender.

### 5.1 `svmp_outbox`

**Purpose.** Durable queue of locally detected changes waiting to be accepted by the Hub (spec §5.3 rule 5, §6.1).

```sql
CREATE TABLE {$p}svmp_outbox (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id varchar(32) NOT NULL,
  type varchar(32) NOT NULL,
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  gpid varchar(32) NOT NULL DEFAULT '',
  coalesce_key varchar(48) NOT NULL DEFAULT '',
  version int(10) unsigned NOT NULL DEFAULT 0,
  changed_fields text NULL,
  stock_delta int(11) NULL DEFAULT NULL,
  payload longtext NULL,
  payload_bytes int(10) unsigned NOT NULL DEFAULT 0,
  status varchar(12) NOT NULL DEFAULT 'collecting',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  next_attempt_at datetime NULL DEFAULT NULL,
  result_code varchar(16) NOT NULL DEFAULT '',
  last_error_message text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  sent_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY event_id (event_id),
  KEY status_next (status,next_attempt_at),
  KEY coalesce (coalesce_key,status),
  KEY status_updated (status,updated_at),
  KEY sent_at (sent_at)
) {$cc};
```

| Column | Meaning |
|---|---|
| `event_id` | `evt_` ULID assigned **here** (spec §4). Never changes. |
| `coalesce_key` | `p:{object_id}` for product/variation events (one key per GPID or, before a GPID exists, per local object) [P]; empty for stock deltas (never coalesced). |
| `changed_fields`, `payload` | Union of changed fields; the envelope with changed values only plus `field_hashes` (spec §5.3 rule 1). `NULL` while `collecting`. |
| `payload_bytes` | Used to pack batches ≤ 1 MB (spec §6.1). |
| `status` | `collecting` (written synchronously in the change hook together with `_svmp_dirty`), `ready` (built at `shutdown`, or by the 5-minute sweep), `sending` (claimed by `svmp_push_outbox`), `sent` (Hub answered `accepted` or `duplicate`, or `rejected` with E2010 = dropped by design), `rejected` (other permanent rejections; needs admin on the Node). |
| `result_code` | Last Hub code, e.g. `SVMP-E2010` on a dropped one-way reverse edit (spec §21: dropped, logged, copy marked Drift — not dead-lettered), or `SVMP-E3106` when the event is larger than 1 MB after gzip (spec §11): the row goes `rejected` and the product is excluded with reason `too_large` (`_svmp_exclude` reason note, shown on the product screen). The Node checks the gzip size before sending; the Hub re-checks at intake. |

**Coalescing.** In the change hook: `INSERT` a `collecting` row, or if a row with the same `coalesce_key` is `collecting` or `ready`, update it (union `changed_fields`, bump `version`, `status = 'collecting'`). At `shutdown` the row becomes `ready` with the built payload. Stock deltas are inserted `ready` immediately, one row each (spec §5.3 rule 5).

**Indexes.** `status_next`: push batch `WHERE status = 'ready' AND (next_attempt_at IS NULL OR next_attempt_at <= %s) ORDER BY id LIMIT 20` (then trimmed to ≤ 1 MB). `coalesce`: coalescing lookup. `status_updated`: 5-minute sweep `WHERE status = 'collecting' AND updated_at < now − 5 min`, and stuck `sending` recovery. `sent_at`: cleanup.

**Retention.** `sent` 7 days (spec §6.1, §10); `rejected` 30 days **[P]**; `collecting`/`ready` never auto-deleted.

**Growth.** Changes per day after coalescing. Initial sync does not use the outbox (it uses `/node/export`).

### 5.2 `svmp_inbox`

**Purpose.** Inbound de-duplication and stored result per `event_id` (spec §5.3 rule 4d, §6.5). The only protection against double-applying a stock delta; stock update and inbox insert run in **one transaction** (spec §5.3 rule 3).

```sql
CREATE TABLE {$p}svmp_inbox (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id varchar(32) NOT NULL,
  delivery_id varchar(32) NOT NULL DEFAULT '',
  phase varchar(8) NOT NULL DEFAULT 'fields',
  type varchar(32) NOT NULL,
  gpid varchar(32) NOT NULL DEFAULT '',
  version int(10) unsigned NOT NULL DEFAULT 0,
  stock_seq bigint(20) unsigned NOT NULL DEFAULT 0,
  stock_delta int(11) NULL DEFAULT NULL,
  local_id bigint(20) unsigned NOT NULL DEFAULT 0,
  state varchar(12) NOT NULL DEFAULT 'processing',
  result_status varchar(20) NOT NULL DEFAULT '',
  result longtext NULL,
  received_at datetime NOT NULL,
  processed_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY event_phase (event_id,phase),
  KEY state (state),
  KEY received_at (received_at),
  KEY local_id (local_id),
  KEY gpid_seq (gpid,stock_seq)
) {$cc};
```

**Concurrency.** Insert the row with `state = 'processing'`. A duplicate key means seen: `done` → return the stored `result`; `processing` and younger than 120 s → **503 with SVMP-E1006** (temporary, spec §6.5); older → presumed dead, taken over. For stock deltas the `INSERT`, `wc_update_product_stock()` and `state = 'done'` commit together.

`phase`: `fields` / `media`, because the same `event_id` is applied in two phases (spec §6.5). `result_status`: `applied`, `skipped_stale`, `skipped_excluded`, `failed` (fields), `applied`, `partial`, `failed` (media).

**Indexes.** `UNIQUE event_phase`: dedupe. `state` (schema version 4): the `q` value of `X-Svmp-Load` on every answer (`COUNT(*) WHERE state = 'processing'`, index-only). `received_at`: cleanup. `local_id`: product screen "recent inbound changes". `gpid_seq`: `stock.set` rebase — Σ applied deltas with `stock_seq > base_stock_seq` for one target.

**Retention.** **30 days minimum, never configurable lower** (spec §10); must exceed the maximum retry horizon (spec §7: 15 attempts ≈ 19 h). A delta older than retention is refused with E3401 (spec §5.3 rule 3).

**Growth.** ≈ inbound deliveries to this Node; an initial sync of 100k products adds 100k rows (≈ 40 MB) for 30 days.

### 5.3 `svmp_node_log`

**Purpose.** Local operational log and, on Node-only sites, the **local audit log** (spec §9.6).

```sql
CREATE TABLE {$p}svmp_node_log (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  logged_at datetime NOT NULL,
  level varchar(10) NOT NULL,
  category varchar(20) NOT NULL DEFAULT 'sync',
  code varchar(16) NOT NULL DEFAULT '',
  message text NOT NULL,
  context longtext NULL,
  event_id varchar(32) NOT NULL DEFAULT '',
  local_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  ip varchar(45) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY logged_at (logged_at),
  KEY category_logged (category,logged_at),
  KEY event_id (event_id),
  KEY local_logged (local_id,logged_at)
) {$cc};
```

`category`: `sync`, `media`, `stock`, `pairing`, `audit`, `reconcile`, `export`, `identity` (clone detection), `migration`. `audit` rows are the Node's local audit log (spec §9.6). `ip` is filled only for `audit` rows (readable with `svmp_view_audit`). Critical entries also go to `wc_get_logger()` source `svmp` [K].

**Retention.** 14 days (spec §10); `category = 'audit'` rows 365 days (spec §9.6). **Growth.** Mostly warnings; < 5 % of deliveries at level `warning`.

### 5.4 `svmp_local_map`

**Purpose.** Local lookup table global ID ↔ local ID for reconciliation, digests and export (spec §4 "Lookups on Nodes"). The hot apply path uses the Hub's `target_local_id` and `refs` and never scans meta by value; this table serves keyset scans and the fallback when a hint is wrong. It is a **cache of meta**: `_svmp_gpid` / `_svmp_gtid` stay authoritative, and `wp svmp doctor --fix` rebuilds the table from meta.

```sql
CREATE TABLE {$p}svmp_local_map (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  gid varchar(32) NOT NULL,
  kind varchar(20) NOT NULL,
  local_id bigint(20) unsigned NOT NULL,
  parent_local_id bigint(20) unsigned NOT NULL DEFAULT 0,
  role varchar(8) NOT NULL DEFAULT 'copy',
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY gid (gid),
  UNIQUE KEY kind_local (kind,local_id),
  KEY role_kind_local (role,kind,local_id)
) {$cc};
```

`kind`: `product`, `variation`, `media`, `term`, `attribute_taxonomy`. Written inside `ApplyContext` after a successful save, and when the source stores a GPID returned by the intake result.

**Indexes.** `UNIQUE gid`: fallback lookup by GPID. `UNIQUE kind_local`: "is this post linked". `role_kind_local`: digest keyset `WHERE role = %s AND kind = 'product' AND local_id > %d ORDER BY local_id LIMIT 500` (§12.4).

**Retention.** Kept while linked; deleted with the post (`deleted_post` hook) and by the orphan sweep. **Growth.** Products + variations + synced media + terms on this site (e.g. 100k + 300k media ≈ 400k rows ≈ 50 MB).

### 5.5 `svmp_pairing`

**Purpose.** One-time pairing codes and the ephemeral X25519 key of the Node side (spec §9.1).

```sql
CREATE TABLE {$p}svmp_pairing (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  pair_id varchar(32) NOT NULL DEFAULT '',
  code_hash char(64) NOT NULL,
  mode varchar(10) NOT NULL DEFAULT 'new',
  eph_public varchar(64) NOT NULL,
  eph_private_enc text NOT NULL,
  expected_hub_host varchar(190) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'active',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  pending_secret_enc text NULL,
  pending_key_id varchar(32) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  expires_at datetime NOT NULL,
  used_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY code_hash (code_hash),
  KEY status_expires (status,expires_at)
) {$cc};
```

| Column | Meaning |
|---|---|
| `code_hash` | `hash(code)` (spec §9.1): `HKDF-SHA256(code, salt = "svmp/v1 pair", info = "code-key")` (api-specification.md §5.1), which is also the HMAC key for the pairing transcript (security.md §6.1). The code itself is never stored. |
| `mode` | `new` or `re_adopt` (keeps the existing `site_id`, spec §9.1 step 7). |
| `eph_public`, `eph_private_enc` | Ephemeral X25519 key pair generated with the code; private key encrypted with secretbox (spec §9.4). Wiped when the row leaves `active`. |
| `status` | `active`, `pending_confirm` (after `/node/pair`, waiting for `/hub/pair/complete`), `used`, `expired`, `cancelled` (replaced by a newer code), `revoked`. At most one `active` row. `varchar(20)`: `pending_confirm` does not fit in 12. |
| `attempts` | Failed HMAC checks; 5 invalidate the code. |
| `pending_secret_enc`, `pending_key_id` | Derived secret held until confirmation (10 minutes). |

**Retention.** 128-bit code, 15-minute TTL, single use. Rows leaving `active` keep only metadata; deleted after 1 day [P].

### 5.6 `svmp_export_cursors`

**Purpose.** Checkpoint of a discovery, link-scan or export scan on this Node (spec §17.3), so a repeated or resumed Hub request returns the same page and the Node UI can show job progress.

```sql
CREATE TABLE {$p}svmp_export_cursors (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  job_id varchar(32) NOT NULL,
  action varchar(12) NOT NULL,
  parent_local_id bigint(20) unsigned NOT NULL DEFAULT 0,
  filter_hash char(64) NOT NULL DEFAULT '',
  page_seq int(10) unsigned NOT NULL DEFAULT 0,
  cursor_in bigint(20) unsigned NOT NULL DEFAULT 0,
  cursor_out bigint(20) unsigned NOT NULL DEFAULT 0,
  last_page_ids longtext NULL,
  items_served int(10) unsigned NOT NULL DEFAULT 0,
  status varchar(12) NOT NULL DEFAULT 'open',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY job_action (job_id,action),
  KEY status_updated (status,updated_at)
) {$cc};
```

| Column | Meaning |
|---|---|
| `action` | `mode` of `GET /node/export` (api-specification.md §5.6): `ids` (discover, pages of 500), `link` (SKU/GTIN link candidates, pages of 500), `snapshots` (≤ 25 products / ≤ 200 objects), `variations` (pages of 100 for a parent with > 200 variations). |
| `parent_local_id` | Set for `variations` pages: the large parent being paged. |
| `filter_hash` | sha256 of the job filter; a request with another filter for the same job is refused. |
| `page_seq`, `cursor_in`, `cursor_out`, `last_page_ids` | The Hub sends `page_seq` and `after_id`. If `page_seq` equals the stored one, the Node rebuilds the same page from `last_page_ids` (idempotent retry). If `page_seq` = stored + 1 and `after_id = cursor_out`, it advances. The Hub's committed cursor (`svmp_jobs.source_cursor` / target `checkpoint`) is the commit point; this row is the served position. |
| `status` | `open`, `done`, `cancelled` (job cancelled; further pages refused). |

**Retention.** Deleted 7 days after `done`/`cancelled` or 7 days idle [P]. **Growth.** One row per job per action.

---

## 6. Options

All options are prefixed `svmp_`. Autoload is set with the boolean `$autoload` argument (WordPress stores `on`/`off`; `yes`/`no` deprecated since 6.7) [V]. Only small values read on most requests are autoloaded. On deactivation the plugin calls `wp_set_option_autoload_values()` to switch its autoloaded options off [V].

| Option | Role | Autoload | Content |
|---|---|---|---|
| `svmp_db_version` | both | yes | Integer schema version (spec §10). |
| `svmp_role` | both | yes | `hub`, `node`, `hub_node` **[P]**. |
| `svmp_site_id` | Node | yes | This Node's `site_id`. |
| `svmp_hub_site_id` | Hub | yes | The Hub's own identity, bound into pairing (spec §9.1 step 4) [P]. |
| `svmp_install_id` | both | yes | Random install ID; with a hash of `home_url` forms the install fingerprint (spec §9.5). |
| `svmp_identity_state` | Node | yes | `ok`, `suspect` ("Suspected copy": sync paused, spec §9.5), `repair` (E2009). |
| `svmp_key_check` | both | no | secretbox of a fixed string; failure to decrypt → "Re-pair required" (spec §9.4, E2009). |
| `svmp_settings` | both | yes | Small array: enabled flag, log level, media max size. < 2 KB. |
| `svmp_hub_url` | Node | no | Hub base URL. |
| `svmp_node_credentials` | Node | no | `{key_id, secret_enc, prev_key_id, prev_secret_enc, prev_expires_at}` (spec §9.4). |
| `svmp_hub_concurrency` | Hub | no | Global outbound concurrency, default 8 (spec §18.4). |
| `svmp_retry_policy` | Hub | no | `{max_attempts: 8, retry_after_cap_s: 3600}` (spec §7). |
| `svmp_reconcile_schedule` | Hub | no | Nightly time; creates a `reconcile` job (spec §7). |
| `svmp_migration_state`, `svmp_migration_lock`, `svmp_cleanup_state` | both | no | §13, §11. |
| `svmp_remove_data_on_uninstall` | both | no | `no` by default (§14). |
| `svmp_last_heartbeat` | Node | no | Last heartbeat response (not autoloaded). |

Removed in 0.2: `svmp_pairing_code` (now `svmp_pairing`), `svmp_lane_concurrency` (now `svmp_lanes`), `svmp_rules_version` (rule versions are per scope; the cache key is the max active `set_version`).

## 7. Transients and object cache

Transients are a cache only. Code must work if any of them disappears.

| Key | TTL | Purpose |
|---|---|---|
| object cache `svmp:nonce:{sha256}` | 900 s | Fast replay check with `wp_cache_add()`; `svmp_nonces` is the authority (spec §9.3). |
| object cache `svmp:rate:{bucket}` | — | Token buckets with a persistent cache; else `svmp_rate_limits` (§4.11). |
| `svmp_dash_summary` / `…_{site_id}` | 30 s | Dashboard tiles (§12). |
| `svmp_site_health_{site_id}` | 60 s | Connection test result. |
| object cache `svmp:rules:{relationship_id}:{version}` | 1 day | Compiled effective rules. |
| object cache `svmp:jobs_active` | 5 s | Body + ETag of the active-jobs response (spec §19, PT-08). |

## 8. Post, term and attachment meta

Keys are from spec §4. All are protected (leading underscore) and registered with `show_in_rest => false`. On a **copy**, the applier writes them through the CRUD object (`$product->update_meta_data()` before `save()`, inside `ApplyContext`). On a **source**, change capture writes them with `update_post_meta()` at `shutdown`, after WooCommerce's own save: a second `save()` would fire every product hook again and capture the product a second time (implementation decision, Phase 5).

| Object | Key | Value |
|---|---|---|
| Product | `_svmp_gpid` | `gp_` ULID |
| Variation | `_svmp_gpid` | `gv_` ULID (spec §4: same key) |
| Product, variation | `_svmp_role` | `source`, `copy` or `detached` |
| Product, variation | `_svmp_source_site` | Source `site_id` |
| Product, variation | `_svmp_source_id` | Source local ID |
| Product, variation | `_svmp_version` | Last emitted (source) or last applied (copy) version |
| Product, variation | `_svmp_stock_seq` | Last applied `stock_seq` (copies and, for deltas from other stores, the source) |
| Product, variation | `_svmp_stock_baseline` | Stock value after the last applied or emitted stock change; the fallback `*_set_stock` listener emits `new − baseline` as a delta (spec §4, §5.3 rule 3) |
| Product, variation | `_svmp_modified_fields` | JSON array of fields edited locally on a copy |
| Product | `_svmp_exclude` | Per-product exclusion (`all` or JSON array of `site_id`s), or `too_large` when a change exceeded 1 MB after gzip (E3106; the store stops emitting the product) |
| Product, variation | `_svmp_hash` | sha256 of the per-field hashes of the last synced snapshot (spec §5.3 rule 1) |
| Product, variation | `_svmp_field_hashes` | JSON `{ field: sha256 }` of the last emitted (source) or applied (copy) state. The source compares it with the current fields to find `changed_fields`; the copy uses it for no-op suppression (spec §5.3 rule 1) |
| Product, variation | `_svmp_dirty` | Change marker written synchronously by the change hook, cleared when the outbox row becomes `ready` (spec §5.3 rule 5) |
| Attachment | `_svmp_gpid`, `_svmp_sha256` | `gm_` ULID; file checksum |
| Term | `_svmp_gtid` | `gt_` ULID (attribute taxonomies have no meta; see §4.6) |

**Hot-path lookups.** The Hub sends `target_local_id` and `refs` with every apply (spec §4); the Node verifies the hinted post's `_svmp_gpid` (one primary-key read). If the hint is wrong it uses `svmp_local_map` (§5.4), never a `meta_value` scan.

**Hazards handled (spec §4).**
- **Duplicate:** `woocommerce_product_duplicate_before_save` [K] strips every `_svmp_*` key from the duplicate and its variations, so the duplicate becomes a new source product.
- **CSV import:** `_svmp_*` columns are ignored (importer parsed-data filter, see hooks-and-filters.md §1.2); CSV export skips them.
- **Direct SQL** bypasses all of this (spec §5.4); nightly reconciliation detects drift.

## 9. Relationship to WooCommerce storage

We do not create or alter WooCommerce tables. Product writes go through CRUD, which keeps `wc_product_meta_lookup` and (when enabled) the attribute lookup table updated [V]. Apply batches defer term counting and variable price sync (spec §18.5); see `docs/compatibility/woocommerce-product-mapping.md` §10.

## 10. Hub+Node on one site

Both sets of tables exist; `svmp_nonces` is shared. The Hub delivers to its own Node role through the same code path but in-process (no HTTP) **[P]**, still inside `ApplyContext`, still recording deliveries, attempts and inbox rows. The UI warns about this topology (spec §2).

## 11. Retention and cleanup job

Daily Action Scheduler action `svmp_cleanup` (group `svmp`) (spec §10), plus a 10-minute nonce sweep. Each step deletes in batches of 500 by primary key, re-schedules itself at a 20-second budget, and records counts in `svmp_cleanup_state`. Deletes use `DELETE … WHERE id IN (…)` after selecting IDs through the retention index.

**Spec §10 retention (binding):**

| Data | Kept for | Table / rule |
|---|---|---|
| Events and deliveries in a final state | 30 days | `svmp_events` (`final_at`), `svmp_deliveries` (`is_final = 1`, `completed_at`) |
| Attempts | 30 days | `svmp_attempts.started_at` (latest attempt of a non-final delivery kept [P]) |
| Outbox rows once sent | 7 days | `svmp_outbox.sent_at` |
| **Inbox** | **30 days minimum, never configurable lower** | `svmp_inbox.received_at`; must exceed the max retry horizon |
| Node log | 14 days | `svmp_node_log` (except `category = 'audit'`) |
| Conflicts | 180 days | `svmp_conflicts.resolved_at` |
| Rule set versions | All kept | `svmp_rules` |
| Audit log | 365 days | `svmp_audit_log`; Node `svmp_node_log` rows with `category = 'audit'` (spec §9.6) |
| Hourly metrics | 400 days | `svmp_metrics_hourly.bucket_start` |
| Nonces | 900 s | `svmp_nonces.expires_at` |

**Additions for tables the spec does not cover [P]:**

| Data | Kept for |
|---|---|
| Event payloads | Pruned 7 days after `final_at` |
| Rejected events, rejected outbox rows | 30 days |
| Jobs and job targets | 90 days after `finished_at` |
| Job samples | 30 days after the job finished |
| Export cursors | 7 days after done/cancelled or idle |
| Pairing rows | 1 day after leaving `active` |
| Rate-limit rows | 1 day idle |
| `svmp_product_state`, `svmp_map`, `svmp_local_map`, `svmp_lanes`, `svmp_relationships` | While the object exists |

**Order:** attempts → deliveries → events; job samples → job targets → jobs; conflicts; audit; metrics; expired `prev_secret_*`; outbox; inbox; node log; export cursors; pairing; rate limits; orphan sweep (§3).

Retention values are filterable (`svmp_cleanup_retention`), but the inbox minimum (30 days) and the "rules all kept" rule cannot be lowered.

## 12. Dashboard metrics and query patterns

Goal: no dashboard or progress request runs `COUNT(*)` over events, deliveries, attempts or the map.

### 12.1 Metrics written to `svmp_metrics_hourly`

| Metric | Type | Written when |
|---|---|---|
| `events_received`, `events_rejected` | counter | Intake (`site_id` = emitter) |
| `events_dropped_e2010` | counter | One-way reverse edit dropped (spec §21) |
| `deliveries_created` | counter | Intake / export fan-out (`site_id` = destination) |
| `deliveries_succeeded`, `…_partial`, `…_skipped_stale`, `…_excluded`, `…_needs_admin`, `…_retried` | counter | Transition into the status |
| `apply_latency_ms`, `e2e_latency_ms` | sum/count/max | Ack (spec §20 PT-01) |
| `lane_capacity_decrease`, `lane_capacity_increase` | counter | AIMD step (spec §18.4) |
| `conflicts_opened`, `stock_deltas_applied`, `media_bytes` | counter / sum | As named |
| `backlog_open` | gauge | Hourly sampler: non-final deliveries per site and priority |
| `copies_<state>` | gauge | Hourly sampler: `svmp_map` per `copy_state` per site |

### 12.2 Query patterns

| UI element | Query |
|---|---|
| KPI tiles, throughput chart | `svmp_metrics_hourly` via `metric_bucket`; ≤ 24 × n rows per day of range. |
| Live "Needs admin / Retrying / Held" | `SELECT site_id, status, COUNT(*) … WHERE status IN (…) GROUP BY site_id, status` — index-only on `status_updated`, bounded by backlog; cached 30 s. |
| **Active jobs** (one request for all, spec §19) | `SELECT … FROM svmp_jobs WHERE state IN ('queued','running','paused','retrying','stalled')` (`state_lease`) + `SELECT … FROM svmp_job_targets WHERE job_id IN (…)` (`job_site`). ETag = hash of the `progress_rev` values. |
| Job progress, rate, ETA | Targets (counters) + last 5–60 `svmp_job_samples` rows (`job_minute`). |
| Failures list | Keyset on `status_updated` (`(updated_at, id) < (%s, %d)`), no `OFFSET`. |
| Job failed items | Keyset on `job_site_status`. |
| Destination health/capacity | `svmp_lanes` row + `svmp_attempts.site_started` last 50 rows. |
| Product timeline | `svmp_events.gpid_version` + `svmp_deliveries.gpid_site`. |

### 12.3 Counter correctness

Hourly metrics are display-only; decisions read source tables. `wp svmp metrics rebuild --from=… --to=…` recomputes buckets **[P]**. Job counters are kept exact by §4.15 and can be repaired by `wp svmp jobs recount`.

### 12.4 Keyset scans [P]

| Scan | Query | Index |
|---|---|---|
| Discovery on the source Node (spec §17.3) | `SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type = 'product' AND post_status IN (…) ORDER BY ID LIMIT 500` — ID-only read; filters (category, brand, SKU pattern…) applied per page with one `IN (…)` query on `term_relationships` / `wc_product_meta_lookup`; meta for the page primed with one `update_meta_cache()` call | `PRIMARY` (range on ID; products are a fraction of posts, so the scan reads more rows than it returns — acceptable for 500-row pages [K: measure in load test]) |
| Export snapshots | Same keyset; `wc_get_products( [ 'include' => $ids ] )` per batch of ≤ 25 parents / 200 objects | `PRIMARY` |
| Digest on a Node (spec §7, §17.3 verify) | `SELECT gid, local_id FROM svmp_local_map WHERE role = %s AND kind = 'product' AND local_id > %d ORDER BY local_id LIMIT 500`, then one meta prime for version/hash/stock/stock_seq | `role_kind_local` |
| Hub side of digest compare | `svmp_map WHERE site_id = %s AND kind = 'product' AND local_id > %d ORDER BY local_id LIMIT 500` — merge-joined in PHP with the Node page | `site_local` |
| Link scan on a destination | `wc_product_meta_lookup` (`sku`, `global_unique_id`) for unlinked products, keyset by `product_id` [K: lookup table columns] | lookup table PK |
| Job item lists by bucket | `svmp_deliveries WHERE job_id = %s AND site_id = %s AND status = %s AND id > %d ORDER BY id` | `job_site_status` |
| Job recount | `… WHERE job_id = %s AND site_id = %s AND gpid > %s ORDER BY gpid` | `UNIQUE job_item` |
| Cleanup | `WHERE <date> < %s ORDER BY <date> LIMIT 500` then delete by `id` | retention indexes |

## 13. Schema versioning and migration runner

### 13.1 Version model

- `svmp_db_version` (integer) is the schema version, independent of the plugin version. `Schema::VERSION` holds the target. Nothing has shipped yet. Schema version 1 was the first complete set of tables; **version 2** adds `svmp_deliveries.media_json`, which `dbDelta()` adds with no step migration; **version 3** adds `svmp_product_state.title` and `.sku` (with an index on `sku`), filled on every save and backfilled for older rows in small background batches; **version 4** (0.14.0-beta.5) adds the indexes `svmp_deliveries.lane_retry`, `svmp_deliveries.final_status` and `svmp_inbox.state`, which `dbDelta()` adds on upgrade. Step migrations (for what `dbDelta()` cannot do) start when one is needed.
- **Schema definition** (`Schema::tables( $roles )`) returns the complete current `CREATE TABLE` statements for the site's role(s). Running it through `dbDelta()` creates missing tables, columns and indexes.
- **Step migrations** handle what `dbDelta()` cannot: drops, renames, type changes, backfills (`Migrations\M0002_…` with `up()`, `is_batched()`, `run_batch( $cursor ): ?cursor`). Example of a future batched step: backfilling a new derived column of `svmp_deliveries`.
- Downgrades are not supported. If `svmp_db_version` > `Schema::VERSION`, the plugin pauses sync and the Node apply endpoint returns `SVMP-E5003` **[P]**.

### 13.2 Triggers

| Trigger | Behaviour |
|---|---|
| Activation hook | Run the full runner synchronously. |
| `admin_init` | If `(int) get_option('svmp_db_version') < Schema::VERSION`, run the runner (guarded by lock). |
| `upgrader_process_complete` | **Only sets a flag** and schedules `svmp_migrate`; the old plugin code is still loaded in that request [K]. |
| `plugins_loaded` on REST/cron requests | If behind, schedule `svmp_migrate` and answer Node apply/heartbeat with **503 + `Retry-After: 60`** (temporary, E1001). |
| WP-CLI | `wp svmp db status`, `wp svmp db migrate [--dry-run] [--batch-size=<n>]`. |

### 13.3 Locking and ordering

1. Acquire the lock: `add_option( 'svmp_migration_lock', time(), '', false )` (atomic insert); stale after 10 minutes.
2. Run `dbDelta( Schema::tables() )`.
3. Run each step > current version in order; batched steps record state and schedule backfills; `svmp_db_version` advances only if the code tolerates partially backfilled data.
4. Release the lock. Log to `svmp_node_log` (category `migration`) and, on the Hub, the audit log (`system.migrate`).

### 13.4 Batched backfills

Action `svmp_migrate_backfill` `{step, cursor}`, group `svmp`, unique; up to 500 rows per run by primary key within 20 seconds; progress in Site Health and `wp svmp db status`.

### 13.5 Role changes

Adding the Hub role runs `dbDelta()` for Hub tables. Removing a role never drops tables automatically; "Remove Hub data" (`svmp_manage_connections`) drops them after a typed confirmation.

## 14. Uninstall behaviour

`uninstall.php`:

1. If `svmp_remove_data_on_uninstall` is not `yes` **and** `SVMP_REMOVE_ALL_DATA` is not `true`: remove scheduled actions (`as_unschedule_all_actions( '', [], 'svmp' )` and lane groups `svmp-lane-*` [K]), capabilities and autoloaded options; **keep** tables and `_svmp_*` meta (deleting identity meta silently breaks every link if the plugin is reinstalled).
2. If full removal is enabled: unschedule actions; `DROP TABLE IF EXISTS` for all `svmp_*` tables of both roles; delete options and transients; delete post and term meta `LIKE '\_svmp\_%'` in batches of 5,000; remove capabilities.
3. A paired Node sends a best-effort "site leaving" notice **[P]**.

**Privacy.** The audit log and Node `audit` log rows store user IDs, logins and IPs; exporter/eraser callbacks are registered (spec §9.6) [K].

## 15. HPOS note

The plugin stores **no order data**. Order-driven stock changes become `stock.adjusted` events carrying only the delta, the stock target and `actor.order_id` (an internal ID, spec §5.2). Orders are read only through WooCommerce APIs (`wc_get_order()`), so the data model is identical with HPOS on or off (spec §3).

## 16. Multisite

- No network activation in v1 (spec §3). Each sub-site gets its own tables via its own `$wpdb->prefix`, its own options, meta and Action Scheduler queue.
- **Site deletion:** add the plugin's tables to the `wpmu_drop_tables` filter [K].
- **Network uninstall:** iterate `get_sites()` in pages, `switch_to_blog()`, run §14, `restore_current_blog()`.

## 17. Capacity estimates

### 17.1 Realtime baseline (unchanged from 0.1)

Assumptions: 10 websites, 20,000 products × 3 variations, E = 5,000 events/day, f = 8, r = 5 %, k = 2.

| Table | Rows retained | Approx. size |
|---|---|---|
| `svmp_events` | 150,000 | ~75 MB rows + ~30 MB payloads (deltas, 7 d) |
| `svmp_deliveries` | 1.2 M | ~1.0 GB with indexes |
| `svmp_attempts` | 1.32 M | ~0.4 GB |
| `svmp_map` | ~1.6 M | ~0.7 GB |
| `svmp_product_state` | 80,000 | ~60 MB |
| `svmp_metrics_hourly` | 1.6 M | ~0.2 GB |

### 17.2 100,000 products × N destinations (initial sync, spec §20 PT-02) [P]

Assumptions: one source, N destinations, 3 images per product; "simple" = 100k simple products; "variable" = 100k parents × 6 variations. Sizes include indexes; ±50 % until the Phase 10 load test.

| Table | Formula | Simple, N = 1 | Simple, N = 5 | Variable, N = 5 |
|---|---|---|---|---|
| `svmp_product_state` (Hub) | GPIDs (+ GVIDs) | 100k rows ≈ 150–200 MB | same | 700k rows ≈ 0.45–0.6 GB |
| `svmp_map` (Hub) | (products + variations + media) × (N + 1) | 800k ≈ 0.35 GB | 2.4 M ≈ 1.1 GB | 6 M ≈ 2.7 GB |
| `svmp_events` (export items, no payload) | products × jobs | 100k ≈ 50 MB | 100k ≈ 50 MB | 100k ≈ 50 MB |
| `svmp_deliveries` (one per parent per destination, plus media phase on the same row) | products × N | 100k ≈ 85 MB | 500k ≈ 0.43 GB | 500k ≈ 0.43 GB |
| `svmp_attempts` (per batch request + failed items) | products / 25 × N × 1.1 | 4.4k | 22k | 22k (+ failed items) |
| `svmp_job_targets` / samples | N / ~140 per job | trivial | trivial | trivial |
| Node `svmp_inbox` (each destination) | products (+ media phase rows) | 200k ≈ 80 MB | same per destination | same |
| Node `svmp_local_map` (each site) | products + variations + media | 400k ≈ 50 MB | same | 1 M ≈ 125 MB |
| Node `svmp_export_cursors` | per job | 3 rows | 3 rows | 3 rows |

Observations:
- `svmp_map` dominates long-term Hub storage at high N and with variations; D-30 (storage budget) must consider it, not only `svmp_product_state`.
- Job deliveries leave the table 30 days after completion, so an initial sync is a temporary peak of `products × N` rows.
- Throughput target PT-02 (≥ 12 products/s) means ~0.5 batches/s per destination at batch 25: per batch the Hub writes 25 delivery updates + 1 target update + 1 job update + 1 attempt row in one transaction — well within InnoDB limits; the binding constraint is destination apply time (spec §18.5).

These are planning numbers [P], to be replaced by measurements (D-09, D-30).

## 18. Issues found in canonical spec (resolved)

**Resolved in canonical spec v1.2 — see [`spec-review-resolutions.md`](spec-review-resolutions.md).** The original table is kept for traceability (prefix DM-I in the resolutions document). Where the spec chose differently from the proposal, the spec wins and this document follows it.

| ID | Spec section | Issue | Proposed fix | Status |
|---|---|---|---|---|
| I-01 | §9, §10 | The nonce check needs "a DB fallback", but §10 lists no table for it. Transients in the options table are a poor fit (2 writes per request, no efficient expiry sweep). | Add a small table on both roles: `svmp_nonces (id, site_id varchar(16), nonce_hash char(64), expires_at datetime, PRIMARY KEY (id), UNIQUE KEY site_nonce (site_id,nonce_hash), KEY expires_at (expires_at))`. Insert-or-fail gives atomic replay detection; cleanup deletes expired rows every 10 minutes. It can also hold the per-minute rate counter when no persistent object cache exists. | Resolved (§9.3, §10: `svmp_nonces` with unique `nonce_hash`; rate limits get their own `svmp_rate_limits`) |
| I-02 | §10 | No retention is defined for `svmp_outbox`. | `sent` 7 days, `rejected` 30 days, `pending` never auto-deleted. | Resolved (§6.1, §10: sent rows 7 days) |
| I-03 | §5.3 rule 2, §6.3, §11 | Ordering is per GPID, but variations have their own GVID and versions. A `variation.created` can be dispatched before its parent's `product.created` is applied (e.g. the parent is in `retry_scheduled`), and the Node then fails with `E3301 variation parent missing`, which §11 classifies as **permanent** → `needs_admin` for a purely transient ordering problem. | Order deliveries by `ordering_gpid` = parent product GPID for variation and variation-stock events, and do not dispatch a child while any older delivery for the same `ordering_gpid` on that lane is non-final. Additionally treat E3301 as temporary for the first 3 attempts when the Hub knows the parent delivery is still open. | Resolved (§6.3 parent GPID ordering key; §7/§11 E3301 temporary while parent not final) |
| I-04 | §5.3 rule 3, §7, §10 | Inbox retention (30 days) "must exceed the maximum retry horizon", but: (a) with 15 attempts the backoff sum is 2¹⁵ − 1 = 32,767 min ≈ 22.8 days, +20 % jitter ≈ 27.3 days — almost 30; (b) `held` and `paused` deliveries have **no** horizon, and a manual retry of a `needs_admin` delivery resets the count. A `stock.adjusted` redelivered after its inbox row was deleted would be **applied twice**. Snapshot events are safe (version check), stock deltas are not. | (1) The Hub records `first_sent_at`; before sending a `stock.adjusted` delivery whose `created_at` is older than `inbox_retention − 2 days`, it does not send it but moves it to `needs_admin` with a new code (proposal `SVMP-E3401 stock delta expired`) and asks for reconciliation (`stock.set` from the source). (2) Node cleanup never deletes inbox rows younger than 30 days and the minimum is not filterable below 30. | Resolved (§5.3 rule 3 E3401 + stock reconcile, manual replay blocked; §7 backoff capped at 128 min; §10 inbox ≥ 30 days) |
| I-05 | §6.1, §10 | "Final state" is used for retention but not defined; retention for `svmp_conflicts` and `svmp_rules` is not defined. | Final = `succeeded`, `partial`, `excluded`, `cancelled`, `skipped_stale`. `needs_admin`, `conflict`, `awaiting_approval`, `held`, `paused` are never auto-deleted. Resolved conflicts 365 days; unreferenced rule versions > 365 days may be pruned. | Resolved (§6.1 "Final?" column; §10 conflicts 180 days, rule set versions all kept) |
| I-06 | §2 ("local mapping cache"), §10 | The Node is said to keep a local mapping cache, but no Node table exists for it, and searching `_svmp_gpid` by value in `wp_postmeta` is unindexed (scan of all `_svmp_gpid` rows). | Hub sends `target_local_id` (from `svmp_map`) in every apply request; Node verifies it against `_svmp_gpid` (O(1)) and falls back to a cached meta query only when the hint is wrong. "Local mapping cache" = object-cache group `svmp`. No new table needed. | Resolved (§4: `target_local_id` + `refs`, plus Node table `svmp_local_map`) |
| I-07 | §4, §5.4 | Global attribute taxonomies (`woocommerce_attribute_taxonomies` rows behind `pa_*`) have no identity in §4 and cannot hold term meta. | Store them in `svmp_term_map` with pseudo-taxonomy `wc_attribute` and `local_term_id` = `attribute_id`, matched by attribute slug at first link. | Resolved (§4: `ga_` IDs in `svmp_term_map`; modelled with `kind = 'attribute_taxonomy'`) |
| I-08 | §9, §10 | The audit log must record Node-side admin actions (pairing code generation, key rotation, disconnect), but `svmp_audit_log` is a Hub-only table. | Node-only sites record audit entries in `svmp_node_log` with `channel = 'audit'` and 365-day retention; or make `svmp_audit_log` a shared (both roles) table. | Resolved (§9.6: `svmp_node_log` with `category = 'audit'`, 365 days) |
| I-09 | §4 | Rules and conflicts have no ID format. | `rul_` + ULID and `cfl_` + ULID. | Resolved (§4) |
| I-10 | §6.4 vs §6.1, §6.6 | The Node apply result statuses (`applied|skipped_stale|skipped_excluded|failed`) have no way to report "fields applied, media failed", yet the delivery must become `partial`. | Either add `partial` to the apply result statuses, or define: `applied` + a `warnings[]` entry with an `E41xx` code ⇒ Hub sets `partial`. The second keeps the spec list unchanged; this document assumes it, and stores `partial` only as a derived inbox `result_status`. | Resolved (§6.5 two-phase apply; media phase returns `applied | partial | failed`; §6.1 `partial`) |
| I-11 | §5.4 | Term hooks list `product_cat`, `product_tag`, `pa_*` but not `product_brand`, which is a core WooCommerce taxonomy since 9.6 [V]. | Add `product_brand` to the term hooks and to term sync (see mapping doc). | Resolved (§5.4) |

**New observations against v1.2 (for the next spec revision):**
- §10 gives no retention for `svmp_jobs`, `svmp_job_targets`, `svmp_job_samples`, `svmp_export_cursors`, `svmp_pairing` and `svmp_rate_limits`; §11 above proposes values.

## 19. Sources

- dbDelta formatting: <https://core.trac.wordpress.org/ticket/34873>, <https://core.trac.wordpress.org/ticket/10404>, <https://core.trac.wordpress.org/ticket/20634>, <https://core.trac.wordpress.org/ticket/11322>, <https://code.tutsplus.com/custom-database-tables-maintaining-the-database--wp-28455t>
- Option autoload values and functions: <https://developer.wordpress.org/reference/functions/wp_set_option_autoload_values/>, <https://developer.wordpress.org/reference/functions/wp_autoload_values_to_autoload/>, <https://developer.wordpress.org/reference/functions/wp_set_options_autoload/>
- Product lookup tables: <https://hooks.wbcomdesigns.com/reference/functions/wc_update_product_lookup_tables/>, <https://developer.woocommerce.com/docs/wc-cli/wc-cli-commands/wc-palt/>
- WooCommerce Brands in core (9.6): <https://developer.woocommerce.com/2025/01/17/enabling-brands-update-for-woocommerce-9-6>
