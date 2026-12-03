# System Architecture

- **Version:** 0.2-draft (aligned with canonical spec v1.2)
- **Date:** 2026-10-16
- **Status:** Proposed. Awaiting owner approval (gate G5).
- **Binding source:** [`canonical-spec.md`](canonical-spec.md) v1.2. Where this document and the canonical spec disagree, the canonical spec wins. The issues this document raised against spec v1.0 (section 14) are resolved in spec v1.1/v1.2; see [`spec-review-resolutions.md`](spec-review-resolutions.md).
- **Companion documents:** [`synchronization-engine.md`](synchronization-engine.md) (workflows, business rules, scenario table), [`sync-modes-and-field-rules.md`](sync-modes-and-field-rules.md) (relationships, modes, field rules).

**Verification labels** (as defined in canonical spec, header):

| Label | Meaning |
|---|---|
| **[V]** | Confirmed against an official WordPress/WooCommerce/Action Scheduler source found by search. The URL is in section 15. |
| **[K]** | Working knowledge. Must be re-verified against source code in Phase 3. |
| **[P]** | Our proposal or design decision, pending owner approval. |

Open decisions that affect this document: D-01 (distribution), D-09 (scale, reference environment R1 and targets PT-01…PT-08), D-10 (version range), D-20 (what the coordinator is), D-21 (source model), D-23 (deletion default), D-24 (inventory model), D-25 (conflict policy), D-27 (order sync out of scope), D-29 (default `local_edit_policy`), D-30 (Hub storage budget for canonical product state). See [`../product/decision-register.md`](../product/decision-register.md).

---

## 1. Project overview

Svmpforge Product Sync for WooCommerce (slug `svmpforge-product-sync`, namespace `Svmpforge\ProductSync`, prefix `svmp_`) keeps WooCommerce product catalogues consistent across several independent WooCommerce websites. Each product has exactly one **source website** (D-21). The other websites hold **copies**. Product data, variations, media, taxonomy and stock flow through one central **Hub**. The Hub owns identity, **sync relationships** (directed `source → destination` pairs, `one_way` or `two_way`, canonical §15), per-destination rules (§16), the **canonical product state** (§17.4), routing, **jobs** for initial sync and bulk work (§17), delivery lanes with priorities and adaptive capacity (§18), retries and monitoring (§19).

The same plugin is installed on every website. Its **role** (Node, Hub, or Hub + Node) is chosen in the setup wizard.

## 2. Goals and non-goals

### 2.1 Goals

| ID | Goal |
|---|---|
| G-1 | Propagate product create, update, trash, restore and delete from the source website to every eligible destination. |
| G-2 | Keep stock correct under concurrent sales on several websites (shared stock model: signed deltas applied exactly once, plus reconciliation). |
| G-3 | Exclusions and field ownership are first-class. An exclusion always overrides a sync rule and is never reported as a failure. |
| G-4 | At-least-once delivery with effectively-once application: no duplicate products, no double-applied stock deltas, no loops. |
| G-5 | Isolation: a failing or offline destination never blocks the others (one lane per destination). |
| G-6 | Full observability: every event, delivery and attempt can be traced; admins can retry, replay, pause and resolve. |
| G-7 | WordPress-native implementation: WooCommerce CRUD only, Action Scheduler, REST API, capabilities, WP-CLI, Site Health. |
| G-8 | A Hub/Node REST contract that is stable and versioned, so the Hub can later be replaced by an external service without changing Nodes (section 11.4). |
| G-9 | Routing only along configured relationships. One writer per product: two-way changes go through the source, which emits v+1 (canonical §15). Excluded fields are never written, cleared or reset (§16). |
| G-10 | Initial sync and bulk resync of 100k+ products as persistent, resumable, server-driven jobs with real progress (§17, §19). Targets PT-01…PT-08 (§20) must be demonstrated before any scale claim. |
| G-11 | Bulk work never starves realtime updates or overloads a destination: priority classes, weighted slots and per-destination AIMD capacity (§18). |

### 2.2 Non-goals (v1)

| ID | Non-goal | Note |
|---|---|---|
| NG-1 | **Order synchronization.** Orders, customers, refunds, coupons and subscriptions are never copied between websites. | D-27. Orders are only *read*, through WC APIs, to obtain the stock effect of an order on the website where it was placed. |
| NG-2 | Peer-to-peer sync between Nodes | Each Node talks only to the Hub (canonical §2). |
| NG-3 | Non-WooCommerce platforms | D-22 recommendation. |
| NG-4 | The block-based product editor | Removed in WooCommerce 11.0. We target the classic editor (canonical §3) [V]. |
| NG-5 | Detecting writes that bypass WooCommerce CRUD (direct SQL, direct `update_post_meta`) | Caught by nightly reconciliation (canonical §5.4). |
| NG-6 | Syncing checkout stock reservations (`wc_reserved_stock`) | Reservations are local and short-lived. Only committed stock changes are synced [K]. |
| NG-7 | Multisite network activation | Per-site activation only (canonical §3). |
| NG-8 | Guaranteed sub-second latency | See section 12. |
| NG-9 | Browser-driven processing | Admin pages only read state; jobs continue with the browser closed (canonical §18.1, §19). |

## 3. Topology

### 3.1 Hub and Nodes

```mermaid
flowchart LR
  subgraph HUB["Hub (WordPress + WooCommerce, role = hub)"]
    HI["Hub Intake"]
    RL[("svmp_relationships + svmp_rules")]
    RE["Rule Engine + Router (relationships, modes)"]
    PS[("svmp_product_state (canonical field state)")]
    JO["Job Orchestrator (svmp_jobs, svmp_job_targets)"]
    LD["Lane Scheduler (priorities, AIMD, svmp_lanes)"]
    WD["Watchdog (leases, stalled jobs, reaper)"]
    IM[("Identity map svmp_map / svmp_term_map")]
    EV[("svmp_events / svmp_deliveries / svmp_attempts")]
    MON["Health, Metrics, Progress API, Admin UI"]
    HI --> PS
    HI --> RE --> EV
    RE <--> RL
    JO --> EV
    PS --> LD
    EV --> LD
    RE <--> IM
    WD -.-> JO
    WD -.-> LD
    MON --- EV
    MON --- JO
  end

  subgraph N1["Node A (store)"]
    CD1["Change Detector"] --> OB1[("svmp_outbox")]
    AP1["Applier"] --- IB1[("svmp_inbox")]
  end
  subgraph N2["Node B (store)"]
    CD2["Change Detector"] --> OB2[("svmp_outbox")]
    AP2["Applier"] --- IB2[("svmp_inbox")]
  end
  subgraph N3["Node C (store)"]
    CD3["Change Detector"] --> OB3[("svmp_outbox")]
    AP3["Applier"] --- IB3[("svmp_inbox")]
  end

  OB1 -- "POST /svmp/v1/hub/events (signed, field deltas + field_hashes)" --> HI
  OB2 -- "POST /hub/events" --> HI
  OB3 -- "POST /hub/events" --> HI
  LD -- "POST /svmp/v1/node/apply or /node/apply-batch (signed)" --> AP1
  LD -- "POST /node/apply-batch" --> AP2
  LD -- "POST /node/apply-batch" --> AP3
  JO -- "discover / export / digest (keyset-paged)" --> CD1
  N1 -. "POST /hub/heartbeat every 60 s" .-> MON
  N2 -.-> MON
  N3 -.-> MON
```

Properties (from canonical §2):

- There are no point-to-point links. Adding a website adds one connection (Node ↔ Hub).
- Both directions are signed with the per-site shared secret (canonical §9).
- Nodes initiate `hub/events` and `hub/heartbeat`. The Hub initiates `node/pair`, `node/apply`, `node/apply-batch`, `node/digest`, `node/health`, snapshot requests and job discovery/export. **Each Node must therefore be reachable from the Hub over HTTPS** (no NAT-only or basic-auth-only staging sites, unless the Hub can pass the auth layer). [P]

### 3.2 REST surface (namespace `svmp/v1`)

| Route | Side | Caller | Purpose | Defined in |
|---|---|---|---|---|
| `POST /node/pair` | Node | Hub | Complete pairing with the one-time code | canonical §9 |
| `POST /node/apply` | Node | Hub | Apply one delivery in two phases: `phase: "fields"`, then `phase: "media"` | canonical §6.5 |
| `POST /node/apply-batch` | Node | Hub | Apply ≤ 25 items / ≤ 2 MB, per-item results, idempotent per item; time and memory budgets, may return `incomplete: true` (E1008) | canonical §17.3, §18.4 |
| `GET /node/product/{id}/snapshot` | Node | Hub | Full eligible snapshot when the Hub's canonical state disagrees with `field_hashes` (self-healing), and for previews | canonical §5.3 rule 1 |
| `GET /node/digest?page=` | Node | Hub | Keyset-paged digest (`gpid, version, hash, stock, stock_seq`) for reconciliation, linking and job verification | canonical §7, §17.3 |
| `GET /node/health` | Node | Hub | Signed circuit-breaker probe | canonical §7 |
| `GET /node/export` (job phases 1 and 3) | Node | Hub | **Hub-pulled**: keyset-paged ID scan (500 per page, checkpoint in `svmp_export_cursors`) and snapshot export in batches of 25 products / 200 objects. The Hub stops pulling while about 2 × concurrency × batch items are open for any destination of the job (bounded backlog) | canonical §17.3 |
| `POST /hub/events` | Hub | Node | Batch of ≤ 20 events and ≤ 1 MB; split on 413 | canonical §6.1 |
| `POST /hub/heartbeat` | Hub | Node | Liveness, versions, queue depth | canonical §7 |
| `POST /hub/pair/complete` | Hub | Node | Pairing confirmation | canonical §9.1 |
| `/admin/*` (e.g. `GET /admin/deliveries`, `POST /admin/deliveries/{id}/retry`, `GET /admin/jobs?state=active`, `GET /admin/jobs/{id}/progress`) | Both | Admin UI (cookie + `wp_rest` nonce) | Dashboards and operations, capability-checked. Job progress is polled with ETag / `If-None-Match` | canonical §9.6, §19; route list in `api-specification.md` |

## 4. Deployment topologies

| | **T1. Dedicated Hub (recommended)** | **T2. Store as Hub ("Hub + Node")** |
|---|---|---|
| Shape | A separate WP + WC install with no storefront. All stores are Nodes. | One store runs both roles. It has both table sets (canonical §10). |
| Pros | Storefront traffic and checkout never compete with sync work. The Hub can be tuned (WP-CLI runner, larger AS batches, longer PHP limits) without risk to sales. Plugin conflicts on stores do not affect coordination. | One less site to host. Fine for 2–3 stores with low change volume. |
| Cons | One more install to host, back up and update. | Sync bursts (bulk edits, initial sync) load the selling site. A store outage stops the whole network. The Hub's own product changes travel Node → Hub over a loopback HTTP call (kept for one code path) [P]. |
| UI | — | Persistent warning in the Hub dashboard and Site Health [P]. |
| Cron | Real cron **required** (canonical §2) | Real cron **required** (it is the Hub) |
| Suggested limit | See section 11 | ≤ 3 stores, ≤ 5,000 products, no catalogue-wide bulk edits during peak trading [P, to be validated by load test] |

```mermaid
flowchart TB
  subgraph T1["T1 Dedicated Hub"]
    H1["hub.example.com (no storefront, WP-CLI runner)"]
    S1["store-a"] <--> H1
    S2["store-b"] <--> H1
    S3["store-c"] <--> H1
  end
  subgraph T2["T2 Store as Hub"]
    H2["store-a (role: hub + node)"]
    S5["store-b"] <--> H2
    S6["store-c"] <--> H2
    H2 -- "loopback: own node events" --> H2
  end
```

**Hosting requirements [P]:**

| Requirement | Hub | Node |
|---|---|---|
| PHP / WP / WC / MySQL | canonical §3 | canonical §3 |
| `sodium` extension | required (secrets at rest) | required |
| Outbound HTTPS to the other side | required | required |
| Inbound HTTPS reachable from the other side | required (`/hub/*`) | required (`/node/*`) |
| Server-side runner | **required**: cron loop mode `flock -n … wp svmp worker --max-runtime=55` every minute, or a long-running `wp svmp worker --max-runtime=300 --memory-limit=256M` supervised by systemd (canonical §18.1). A plain per-minute `wp action-scheduler run` cannot meet PT-01; a 15-minute host cron is not enough. Jobs over 1,000 products refuse to start without a recent runner check-in. | recommended (server cron gives low latency; without it work is triggered by inbound Hub requests and Action Scheduler's async runner, best effort) |
| Performance preset | VPS / dedicated or Managed (section 11.6) | matches the destination's hosting (Shared / Managed / VPS) |
| Object cache (Redis/Memcached) | recommended (nonce store, rate limiting, rule cache) | optional |
| WAF / CDN | must allow `/wp-json/svmp/v1/*` POSTs with `X-Svmp-*` headers and must not cache them | same |

## 5. Plugin component architecture

### 5.1 Module map

All modules live in one plugin. The **Role manager** decides which modules are booted on a request. The Hub-only modules are never loaded on a pure Node, and the reverse. [P]

```mermaid
flowchart TB
  subgraph CORE["Shared core"]
    BOOT["Core / Bootstrap (container, activation, migrations, compat declarations)"]
    ROLE["Role manager"]
    TR["Transport client (signed HTTP) + Signer + NonceStore"]
    LOG["Logger"]
    AUD["Audit"]
    MET["Metrics"]
    UI["Admin UI (React) + native WC touchpoints"]
    CLI["WP-CLI"]
    SH["Site Health"]
  end
  subgraph NODE["Node modules"]
    CD["Change Detector"]
    OB["Outbox + Pusher"]
    NREST["REST: node controllers"]
    APP["Applier + Product type adapters"]
    MS["Media Sync"]
    TM["Term / Attribute Mapper (node side)"]
    HB["Heartbeat sender + load hints (X-Svmp-Load)"]
    DG["Digest provider"]
    EX["Export / discovery provider (keyset cursors)"]
    BA["Batch applier (time + memory budget)"]
  end
  subgraph HUBM["Hub modules"]
    HREST["REST: hub controllers"]
    INT["Hub Intake"]
    RULE["Rule Engine"]
    RT["Router"]
    LANE["Lane Dispatcher + Retry policy + Circuit breaker"]
    IDM["Identity Map"]
    CF["Conflict Detector"]
    REC["Reconciler"]
    HH["Health monitor (heartbeat intake, offline detection)"]
    REL["Relationship manager (modes, incoming_fields, local_edit_policy)"]
    PST["Product state store (svmp_product_state)"]
    JOB["Job orchestrator (initial_sync, resync, reconcile, apply_rules)"]
    CAP["Capacity controller (AIMD, token bucket, windows)"]
    WDG["Watchdog (leases, stalled jobs, reaper)"]
    PRG["Progress service (counters, samples, ETA)"]
  end
  subgraph WRK["Runner (CLI)"]
    WK["wp svmp worker / wp action-scheduler run"]
  end
  BOOT --> ROLE
  ROLE --> NODE
  ROLE --> HUBM
  CD --> OB --> TR
  NREST --> APP --> MS
  APP --> TM
  HREST --> INT --> IDM
  INT --> CF
  INT --> RULE --> RT
  INT --> PST
  RULE <--> REL
  RT --> LANE --> TR
  PST --> LANE
  JOB --> LANE
  CAP --> LANE
  WDG --> JOB
  WDG --> LANE
  JOB --> PRG
  WK --> LANE
  WK --> JOB
  NREST --> BA --> APP
  NREST --> EX
  REC --> TR
  HB --> TR
  NODE --> LOG
  HUBM --> LOG
  HUBM --> MET
  UI --> AUD
```

### 5.2 Module responsibilities

| # | Module | Role | Responsibility | Key WordPress / WC dependencies |
|---|---|---|---|---|
| M01 | Core / Bootstrap | both | Composer/PSR-4 autoload, service container, activation (capabilities, tables via `dbDelta`, `svmp_db_version`), migrations, HPOS and Cart/Checkout blocks compatibility declarations in `before_woocommerce_init` [V], dependency check (WC active, PHP, sodium), maintenance lock during migrations | `register_activation_hook`, `dbDelta`, `FeaturesUtil::declare_compatibility` |
| M02 | Role manager | both | Stores role (`node`, `hub`, `hub_node`), `svmp_site_id`, pairing state; boots modules by role | options API |
| M03 | Change Detector | node | Listens to the hooks in canonical §5.4, filters out apply-context writes, writes `_svmp_dirty` and a `collecting` outbox row synchronously (coalesced per GPID), and at `shutdown` turns it into a `ready` event with the changed field values plus `field_hashes`; stock deltas are `ready` immediately; an order-context flag suppresses the duplicate `*_set_stock` event (canonical §5.3 rules 1, 3, 5) | WC CRUD hooks, `shutdown` |
| M04 | Outbox + Pusher | node | Durable `svmp_outbox`; assigns `event_id` and `version`; Action Scheduler action `svmp_push_outbox` sends batches of ≤ 20 events and ≤ 1 MB (split on 413); handles per-event `accepted{gpid,gvids} / duplicate / rejected{code}` and stores the returned GPID inside `ApplyContext` | `$wpdb`, Action Scheduler |
| M05 | Transport client | both | Builds and verifies signed requests (canonical §9), uses the WP HTTP API (`wp_safe_remote_post`/`get`) [K], parallel requests for lanes (14.1), error classification to `SVMP-E1xxx` | WP HTTP API, `hash_hmac`, `hash_equals`, sodium |
| M06 | REST controllers | both | `Node\PairController`, `Node\ApplyController`, `Node\DigestController`; `Hub\EventsController`, `Hub\HeartbeatController`; `Admin\*`. Each route has a `permission_callback` (signature check for machine routes, capability check for admin routes) and JSON-schema `args` | `register_rest_route` |
| M07 | Hub Intake | hub | Per event, in one DB transaction: insert into `svmp_events` (unique `event_id`), check `emitting_site` = authenticated sender, resolve/assign GPID/GVID, check the relationship mode for copy-originated events (else **E2010**, dropped and logged, copy marked Drift), assign `stock_seq` to stock events, merge the field delta into `svmp_product_state` (or request a full snapshot when `field_hashes` disagree), run conflict detection, evaluate rules, create `svmp_deliveries` rows with `priority` (and `job_id` for job work) | `$wpdb` transactions (InnoDB) |
| M08 | Rule Engine | hub | Evaluates the versioned rule set (`svmp_rules`) plus relationship overrides: resolution order product → relationship override → destination defaults → network defaults, exclusions win at the same level (canonical §16); product types and filters, field exclusions and mapping, inventory model, price rules, deletion policy, conflict policy. Pure function of (event, relationship, rule set version) | none (pure PHP) |
| M09 | Router | hub | Candidate destinations = **active relationships** whose source is the product's source, minus the emitting site (canonical §15, §5.3 rule 4c). Two-way proposals route to the **source only**. Asks the Rule Engine per destination; returns `pending` / `excluded(rule_id)` / `awaiting_approval` / `conflict` / `paused` decisions | — |
| M10 | Lane Scheduler / Dispatcher | hub | One lane per destination: Action Scheduler action `svmp_dispatch_lane` in group `svmp-lane-{site_id}` (unique per group). Lease in `svmp_lanes`. Priority classes realtime 0 / bulk 5 / reconcile 9 with weighted slots; per-GPID ordering across classes (newer realtime supersedes pending bulk → `skipped_stale`); builds each payload at dispatch from `svmp_product_state` (fields newer than the destination's applied version, filtered by rules); sends up to the lane's current concurrency in parallel; retry policy and circuit breaker | Action Scheduler, Transport |
| M11 | Applier | node | Inbox claim and dedupe (in-progress duplicate → 503 **E1006**), validation, version gate, mapping with Hub `refs`, write through WC CRUD inside `ApplyContext::run()`, applies **only keys present** (excluded = omitted), local-edit policy via `_svmp_modified_fields`, stock per inventory model (stock update + inbox insert in one transaction), result recording | `wc_get_product`, `WC_Product_*`, `$product->save()`, `wc_update_product_stock()` |
| M11a | Product type adapters | node | `SimpleAdapter`, `VariableAdapter`, `VariationAdapter`, `GroupedAdapter`, `ExternalAdapter`. Unsupported types are excluded up front at the Hub; E3103 only when a linked product's type changes to an unsupported one (canonical §5.3 rule 6) | WC product classes |
| M11b | Batch applier | node | `POST /node/apply-batch`: ≤ 25 items, ≤ 2 MB; time budget 20 s and memory budget 75% of `memory_limit`; returns processed subset + `incomplete: true` (E1008) instead of timing out; `wp_defer_term_counting( true )` with one recount per batch [V]; variable-product sync once per parent per batch; runtime cache flush between items [K]; emits `X-Svmp-Load` hints (canonical §18.4, §18.5) | WC CRUD, `wp_defer_term_counting` |
| M12 | Media Sync | node | Media phase: host allow-check against `source_media_hosts`, `wp_safe_remote_get` (30 s, no redirects, DNS-pinned), `wp_check_filetype_and_ext()`, 10 MB limit, sha256 de-dup, `media_handle_sideload()`, gallery ordering; result `applied / partial / failed` (canonical §6.5) | `wp-admin/includes/file.php`, `media.php`, `image.php` |
| M13 | Term / Attribute Mapper | both | Hub: `svmp_term_map` (GTID ↔ site term IDs, `ga_` attribute taxonomies). Node: resolve or create `product_cat`, `product_tag`, `product_brand`, `pa_*` terms and global attribute taxonomies; local (custom) attributes travel inline | `wp_insert_term`, `wc_create_attribute()` [K] |
| M14 | Identity Map | hub | `svmp_map` (gpid ↔ site_id, local_id, kind, applied version, Drift flag). Assigns GPID/GVID/GMID/GTID (ULIDs). Linking and unlinking. Node keeps product meta (`_svmp_gpid`, `_svmp_source_*`) and `svmp_local_map` for reconciliation | — |
| M15 | Conflict Detector | hub | Detects conflicting writes per canonical §8 (only `incoming_fields` of two-way relationships, and `stock.set`) and applies the relationship's conflict policy; writes `svmp_conflicts` | — |
| M16 | Reconciler | hub (driver) + node (digest) | Nightly and on-demand digest comparison; creates `reconcile` deliveries (priority 9) or stock reconcile (`stock.set` with the latest `stock_seq`); runs as a `reconcile` job for whole sites | Action Scheduler |
| M17 | Heartbeat / Health | both | Node: recurring `svmp_heartbeat` (60 s); any signed Node → Hub request also counts. Hub: last-seen per site; `offline` only after 3 min without contact **and** a failed probe; "Background runner may be missing" when heartbeats are missing but probes succeed (canonical §7) | Action Scheduler |
| M18 | Metrics | hub (+ node counters) | Hourly roll-ups in `svmp_metrics_hourly`: events, deliveries by status, latency p50/p95, retries, failures by category | — |
| M19 | Logger | both | Structured log (`svmp_node_log` on Nodes; attempts and events on the Hub); redaction of `Authorization`, `X-Svmp-Signature`, cookies, secrets; optional mirror to `wc_get_logger()` for errors [P] | `wc_get_logger()` |
| M20 | Audit | both | `svmp_audit_log`: every admin action with user, IP, before/after | — |
| M21 | Admin UI (React) | both | `wc_admin_register_page()` page under WooCommerce → Product Sync [V]; `@wordpress/components`, `@wordpress/data`, `@wordpress/api-fetch` (canonical §12) | `@wordpress/scripts` |
| M21a | Native WC touchpoints | node | Products list "Sync" column, row and bulk actions; product edit meta box, "Sync" data tab, per-variation status line; dismissible notices; Status → Tools entry (canonical §12) | `manage_edit-product_columns` [K], `woocommerce_product_data_tabs` [K] |
| M22 | WP-CLI | both | `wp svmp worker` (canonical §18.1), `wp svmp status`, `wp svmp queue list`, `wp svmp retry <delivery_id>`, `wp svmp replay --site=`, `wp svmp reconcile --site=`, `wp svmp job list/start/pause/resume/cancel/restart`, `wp svmp pair`, `wp svmp lane pause/resume`, `wp svmp outbox flush` [P: final list in the operations doc] | `WP_CLI::add_command` |
| M23 | Site Health | both | Tests: runner health (AS past-due count, last worker heartbeat), Hub reachability, clock skew, `SVMP_ENCRYPTION_KEY` present and key check value valid (E2009), sodium, REST reachable, object cache, stalled jobs; debug info section | `site_status_tests`, `debug_information` filters [K] |
| M24 | Relationship manager | hub | CRUD for `svmp_relationships` (`rel_…`): mode, status, `incoming_fields`, `local_edit_policy`, conflict policy, overrides; overwrite-warning counts and dry-run previews before saving (canonical §15, §16) | — |
| M25 | Product state store | hub | `svmp_product_state` per GPID: `version`, `fields_blob` (gzip JSON), `field_versions`, `updated_at`; merges deltas, verifies `field_hashes`, requests full snapshots on mismatch; computes per-destination payloads (canonical §5.3 rule 1, §17.4). Size ≈ 1–2 KB per product, to be confirmed (D-30) | `gzencode` |
| M26 | Job orchestrator | hub | `svmp_jobs`, `svmp_job_targets`: types `initial_sync`, `resync`, `reconcile`, `apply_rules`; phases Discover → Link → Transfer fields → Transfer media → Catch-up → Verify; checkpoints; pause/resume/cancel/restart; persisted counters flushed once per batch (canonical §17) | Action Scheduler |
| M27 | Capacity controller | hub | Per destination in `svmp_lanes`: `concurrency`, `batch_size`, `rpm_limit`, `latency_p95_ms`, `error_rate`, `backoff_until`; AIMD increase/decrease, `Retry-After`, `X-Svmp-Load` hints, token bucket (default 120 rpm), global Hub concurrency (default 8), maintenance windows, presets (canonical §18.4) | — |
| M28 | Watchdog | hub | Every minute (recurring action) and opportunistically on Hub admin REST calls and heartbeat intake: marks jobs `stalled` (lease expired + no progress 3 min), re-queues their workers, returns `processing` deliveries older than 5 min to `pending` (canonical §18.2) | Action Scheduler |
| M29 | Progress service | hub | Reads persisted counters and per-minute samples (`svmp_job_samples`); derives percent, rate, ETA (shown only when stable); serves `GET /admin/jobs?state=active` and `/admin/jobs/{id}/progress` with ETag/304 (canonical §19) | — |
| M30 | Export / discovery provider | node | Keyset-paged scans (`WHERE ID > :cursor ORDER BY ID LIMIT :page`, never OFFSET), checkpoints in `svmp_export_cursors`, batched snapshot export (canonical §17.3) | `$wpdb` (ID-only reads), WC CRUD for snapshots |

### 5.3 Module interfaces

PHP interface names and their essential methods. Value objects (`EventEnvelope`, `Delivery`, `ApplyRequest`, `ApplyResult`, `RuleDecision`, `SignedRequest`, `TransportResult`) are immutable and are defined in the data-model document. All signatures are [P].

```php
namespace Svmpforge\ProductSync\Contracts;

interface Module {                       // M01: every module implements this
    public function is_enabled_for( Role $role ): bool;
    public function register(): void;    // add hooks; must not do work
}

interface RoleManager {                  // M02
    public function role(): Role;        // NODE | HUB | HUB_NODE | UNCONFIGURED
    public function site_id(): ?string;  // "site_xxxxxxxx" once paired
    public function is_hub(): bool;
    public function is_node(): bool;
}

interface ChangeDetector {               // M03
    public function record( string $kind, int $local_id, string $field_group, Actor $actor ): void;
    public function record_stock_delta( int $local_id, float $delta, Actor $actor, string $origin_ref ): void;
    public function flush(): void;       // called on `shutdown`; writes outbox rows
}

interface ApplyContext {                 // canonical §5.3 rule 4a
    public function run( string $event_id, callable $fn ): mixed; // sets request-scoped flag
    public function is_active(): bool;
}

interface Outbox {                       // M04
    public function enqueue( EventEnvelope $e ): string;                    // returns event_id
    public function claim_batch( int $limit = 20, int $lease_s = 300 ): array; // EventEnvelope[]
    public function mark_sent( string $event_id, string $hub_status ): void;   // accepted|duplicate
    public function mark_rejected( string $event_id, string $error_code ): void;
    public function release_expired_leases(): int;                          // reaper
    public function next_version( int $local_id ): int;                     // bumps _svmp_version
}

interface Signer {                       // M05, canonical §9
    public function sign( string $method, string $route_path, string $body, Site $peer ): array; // headers
    public function verify( \WP_REST_Request $request ): VerificationResult; // E2001..E2007
}

interface NonceStore {                   // canonical §9.3: wp_cache_add fast path, svmp_nonces authority
    public function seen_or_store( string $site_id, string $nonce, int $ttl_s = 900 ): bool;
}

interface TransportClient {              // M05
    public function send( SignedRequest $r, int $timeout_s ): TransportResult;
    /** @param SignedRequest[] $rs  @return TransportResult[] keyed like $rs */
    public function send_many( array $rs, int $timeout_s ): array;
}

interface HubIntake {                    // M07
    /** @return IntakeResult[] per event: accepted | duplicate | rejected(code) */
    public function accept( Site $sender, array $envelopes ): array;
}

interface RuleEngine {                   // M08
    public function active_ruleset(): RuleSet;                               // versioned
    public function evaluate( EventEnvelope $e, Site $destination, RuleSet $rs ): RuleDecision;
    public function field_filter( EventEnvelope $e, Site $destination, RuleSet $rs ): FieldSet;
}

interface Router {                       // M09
    /** @return DestinationDecision[] */
    public function route( StoredEvent $e ): array;
}

interface LaneDispatcher {               // M10
    public function dispatch( string $site_id ): DispatchReport;            // svmp_dispatch_lane
    public function kick( string $site_id ): void;                          // enqueue unique AS action
    public function lane_state( string $site_id ): LaneState;               // open|closed|half_open|paused|offline
}

interface RetryPolicy {
    public function classify( TransportResult|ApplyResult $r ): Outcome;    // temporary|permanent|success
    public function next_attempt_at( int $attempt, ?int $retry_after_s ): ?\DateTimeImmutable; // null = exhausted
}

interface CircuitBreaker {
    public function record_success( string $site_id ): void;
    public function record_temporary_failure( string $site_id ): void;
    public function is_open( string $site_id ): bool;
    public function probe_due( string $site_id ): bool;
}

interface Applier {                      // M11
    public function apply( ApplyRequest $r ): ApplyResult;                   // phase fields|media; applied|skipped_stale|skipped_excluded|partial|failed
}

interface ProductTypeAdapter {           // M11a
    public function supports( string $wc_type ): bool;
    public function create( Snapshot $s, FieldSet $fields, MappingContext $m ): \WC_Product;
    public function update( \WC_Product $p, Snapshot $s, FieldSet $fields, MappingContext $m ): \WC_Product;
}

interface StockApplier {
    public function apply_delta( \WC_Product $p, float $delta ): StockResult;   // wc_update_product_stock increase|decrease
    public function apply_set( \WC_Product $p, float $qty ): StockResult;       // wc_update_product_stock set
}

interface MediaSync {                    // M12
    public function apply_media( MediaManifest $m, \WC_Product $p, Site $source ): MediaResult; // ok|partial
}

interface TermMapper {                   // M13
    public function resolve_terms( array $global_terms, string $taxonomy, bool $create_missing ): TermResolution;
    public function resolve_attributes( array $attributes, bool $create_missing ): AttributeResolution;
}

interface IdentityMap {                  // M14
    public function gpid_for( string $site_id, int $local_id, string $kind ): ?string;
    public function assign( string $site_id, int $local_id, string $kind ): string;         // new gp_/gv_/gm_/gt_ ULID
    public function local_id_for( string $gpid, string $site_id ): ?int;
    public function link( string $gpid, string $site_id, int $local_id, string $role ): void; // role source|copy
    public function unlink( string $gpid, string $site_id ): void;
}

interface ConflictDetector {             // M15
    public function check( StoredEvent $e ): ?Conflict;                   // null = no conflict
    public function resolve( string $conflict_id, Resolution $r, User $by ): void;
}

interface Reconciler {                   // M16
    public function run_site( string $site_id, ReconcileMode $mode ): ReconcileReport; // full|stock_only|dry_run
    public function run_product( string $gpid ): ReconcileReport;
    public function plan_initial_link( string $site_id ): LinkPlan;        // SKU match, dry run
    public function execute_link_plan( LinkPlan $plan, User $by ): void;
}

interface DigestProvider {               // node side of M16
    public function page( int $page, int $per_page, string $mode ): DigestPage; // mode: linked|unlinked
}

interface HealthMonitor {                // M17
    public function record_heartbeat( Site $s, Heartbeat $h ): void;
    public function mark_offline_sites(): array;                          // no contact 3 min AND probe failed
}

interface RelationshipRepository {       // M24, canonical §15
    /** @return Relationship[] active relationships whose source is $source_site */
    public function active_from( string $source_site ): array;
    public function between( string $source_site, string $destination_site ): ?Relationship;
    public function allows_incoming( Relationship $r, array $fields ): bool; // two_way && fields ⊆ incoming_fields
    public function overwrite_impact( Relationship $before, Relationship $after ): ImpactPreview; // counts for the warning
}

interface ProductStateStore {            // M25, canonical §5.3 rule 1, §17.4
    public function merge_delta( StoredEvent $e ): MergeResult;          // ok | needs_full_snapshot
    public function replace_full( string $gpid, Snapshot $s, int $version ): void;
    public function payload_for( string $gpid, int $applied_version, FieldSet $allowed ): FieldDelta; // full set if applied_version = 0
}

interface JobOrchestrator {              // M26, canonical §17
    public function create( JobSpec $spec, User $by ): string;           // job_…
    public function run_slice( string $job_id, Lease $lease ): SliceReport; // one batch, checkpointed
    public function pause( string $job_id, string $reason ): void;
    public function resume( string $job_id ): void;
    public function cancel( string $job_id, User $by ): void;            // in-flight items finish
    public function restart( string $job_id, bool $from_scratch ): void; // from checkpoints, or re-Discover
}

interface CapacityController {           // M27, canonical §18.4
    public function capacity( string $site_id ): LaneCapacity;           // concurrency, batch_size, slots per class
    public function record_batch( string $site_id, BatchOutcome $o ): void; // AIMD step from latency, errors, X-Svmp-Load
    public function take_tokens( string $site_id, int $n ): bool;        // per-destination rpm bucket + global Hub limit
}

interface Watchdog {                     // M28, canonical §18.2
    public function tick(): WatchdogReport;                              // stalled jobs, expired leases, stuck processing
}

interface ProgressService {              // M29, canonical §19
    public function active_jobs( ?string $if_none_match ): ProgressResponse; // 304 when unchanged
    public function job_progress( string $job_id, ?string $if_none_match ): ProgressResponse;
}

interface BatchApplier {                 // M11b, canonical §17.3, §18.4
    /** @param ApplyRequest[] $items  per-item results; incomplete=true when a budget stops the batch */
    public function apply_batch( array $items, Budget $time_and_memory ): BatchResult;
}

interface Metrics { public function increment( string $metric, array $dims = [], int $by = 1 ): void;
                    public function observe_latency( string $metric, int $ms, array $dims = [] ): void; }

interface Logger  { public function log( string $level, string $code, string $message, array $context = [] ): void; } // redacts

interface AuditLog { public function record( string $action, User $by, string $ip, array $before, array $after ): void; }
```

### 5.4 Boot and request types

| Request type | What boots [P] |
|---|---|
| Front-end (storefront, checkout) on a Node | Change Detector (stock and product hooks), `ApplyContext`, Outbox writer. No admin, no Hub modules. |
| `wp-admin` | Above + native touchpoints + React page assets on the plugin page only. |
| REST `svmp/v1/node/*` | Signer, Applier, Batch applier, Media Sync, Term Mapper, Digest, Export provider. |
| REST `svmp/v1/hub/*` | Signer, Intake, Product state store, Relationship manager, Rule Engine, Router, Identity Map, Conflict Detector, Health; Watchdog tick on heartbeat intake. |
| REST `svmp/v1/admin/*` on the Hub | Admin controllers, Progress service; Watchdog tick (cheap, rate-limited). |
| Action Scheduler (any runner) | The action's module only (lazy-loaded through the container). |
| WP-CLI (`wp svmp worker`) | All modules for the role; loops over lanes and job slices until `--max-runtime` or `--memory-limit`. |

## 6. Data flows

### 6.1 Product change, end to end

```mermaid
flowchart LR
  A["Admin saves product on source Node"] --> B["WC CRUD save fires woocommerce_update_product"]
  B --> C{"ApplyContext active?"}
  C -- yes --> X["ignored (loop prevention 4a)"]
  C -- no --> D["ChangeDetector buffers hit"]
  D --> D2["same request: _svmp_dirty + outbox row 'collecting' (coalesced per GPID)"]
  D2 --> E["shutdown: row 'ready' with changed field values + field_hashes, bump _svmp_version"]
  E --> F["enqueue unique AS action svmp_push_outbox"]
  F --> G["POST /hub/events batch <= 20 events, <= 1 MB"]
  G --> H["Hub Intake transaction: event row, GPID, merge delta into svmp_product_state, conflict check, relationships + rules, deliveries (priority 0)"]
  H --> H2{"field_hashes match merged state?"}
  H2 -- no --> H3["GET /node/product/{id}/snapshot from source, replace state"]
  H2 -- yes --> I
  H3 --> I["kick svmp_dispatch_lane per affected destination"]
  I --> J["build payload at dispatch: fields newer than destination's applied version, filtered by its rules"]
  J --> K["Node: inbox claim, version gate, apply present keys only, CRUD save in ApplyContext"]
  K --> L["result -> Hub: delivery status, svmp_map, svmp_attempts, lane AIMD sample, metrics"]
  L --> M{"media changed and included?"}
  M -- yes --> N["phase media apply"]
  M -- no --> O["done"]
  N --> O
```

### 6.2 Stock delta from an order on any website (shared stock)

```mermaid
flowchart LR
  O["Order paid / processing on Node B (a copy)"] --> R["WC reduces stock; woocommerce_reduce_order_item_stock [K]"]
  R --> S["ChangeDetector.record_stock_delta(-qty, actor=order)"]
  S --> T["outbox: stock.adjusted {target, delta -qty, base_stock_seq} ready immediately, never coalesced"]
  T --> U["Hub: assign stock_seq for the target; route to every linked site except B, incl. the source"]
  U --> V["Each destination, in stock_seq order: one transaction = wc_update_product_stock(decrease) + inbox insert, inside ApplyContext"]
```

### 6.2a Two-way proposed change (canonical §15)

```mermaid
flowchart LR
  E1["Edit of an incoming field on copy C"] --> E2["C emits product.updated (changed field only, base_version)"]
  E2 --> E3{"Hub: relationship A->C two_way and field in incoming_fields?"}
  E3 -- no --> E4["reject SVMP-E2010: dropped, logged, copy marked Drift"]
  E3 -- yes --> E5["conflict detection (relationship conflict_policy)"]
  E5 --> E6["resolve apply to source A only"]
  E6 --> E7["A saves in ApplyContext, emits v+1 (emitting_site = A)"]
  E7 --> E8["normal fan-out to B, C, D per rules; C's apply is a no-op (hash match)"]
```

### 6.2b Initial sync job (canonical §17.3)

```mermaid
flowchart LR
  J0["Admin starts initial_sync (or wp svmp job start)"] --> J1["Discover: source keyset scan, 500 IDs/page, checkpoint"]
  J1 --> J2["Link: SKU/GTIN match in pages of 500; ambiguous -> review"]
  J2 --> J3["Transfer fields: Hub pulls GET /node/export (25 products / 200 objects) while open items stay below 2 x concurrency x batch; bulk deliveries (priority 5); /node/apply-batch"]
  J3 --> J4["Transfer media: own phase and slot share"]
  J4 --> J5["Catch-up: realtime events supersede stale bulk items (skipped_stale)"]
  J5 --> J6["Verify: keyset digest compare; re-queue once, then report"]
  J6 --> J7["completed / completed_with_errors"]
```

### 6.3 Data ownership

| Data | Owner (system of record) | Copies / caches |
|---|---|---|
| Product fields | The product's source website (D-21) | Hub canonical state `svmp_product_state` (merged deltas, self-healed from full snapshots); copies |
| Relationships (mode, `incoming_fields`, `local_edit_policy`) | Hub (`svmp_relationships`) | Node caches its own relationships for edit-screen locking and to avoid emitting disallowed edits [P]; the Hub is the authority (E2010) |
| Field rules, exclusions, policies | Hub (`svmp_rules`, versioned, plus relationship overrides) | Node caches the per-site rule subset it needs for local UI hints [P] |
| Jobs, progress, lane capacity | Hub (`svmp_jobs`, `svmp_job_targets`, `svmp_job_samples`, `svmp_lanes`) | Node keeps only scan checkpoints (`svmp_export_cursors`) |
| Identity (GPID etc.) | Hub `svmp_map`, `svmp_term_map` | Node meta `_svmp_gpid`, `_svmp_gtid` |
| Stock (shared model) | No single owner. Each site's quantity converges through deltas; reconciliation compares against the source's value | — |
| Stock (source-authoritative) | Source website | Copies |
| Delivery state | Hub | Node inbox holds the per-event apply result |
| Secrets | Each side for its own pairing; encrypted at rest | never transmitted after pairing |

## 7. Background processing

Summary of the alternatives. The full evaluation, research findings and worker detail are in [`background-processing-and-performance.md`](background-processing-and-performance.md) (canonical §18.1); where they differ, that document and the spec win.

| Option | Description | Pros | Cons | Verdict |
|---|---|---|---|---|
| **A. Action Scheduler** (bundled with WooCommerce) [V] | Durable actions in DB tables; async, single and recurring actions; groups; `unique` flag; WP-CLI runner | Already present on every target site; durable; admin UI (Tools → Scheduled Actions); `as_enqueue_async_action( $hook, $args, $group, $unique, $priority )` [V]; well-understood failure handling; WP-CLI runner for throughput [V] | Default runner is conservative: batch 25, 1 concurrent batch, 30 s time limit [V]; async loopback is dispatched only from admin requests, at most once per 60 s [K, source-code extract]; without real cron, latency depends on traffic; AS logs grow | **Chosen** for scheduling and triggering. |
| B. Custom queue tables + WP-Cron | Our own job table, our own runner | Full control of ordering, leasing and lanes | Re-implements durability, locking and monitoring; WP-Cron has the same traffic dependency | **Partly adopted**: business state (outbox, deliveries, attempts) lives in our own tables; AS only carries "run lane X now" triggers. AS is the clock, our tables are the queue. |
| C. `wp-background-processing` style library | Options-based batch processing with loopback | Simple | Stores queues in options (not suited to tens of thousands of rows), weak observability, loopback-dependent | Rejected |
| D. External broker (Redis Streams, RabbitMQ, SQS) | Separate infrastructure | High throughput, real push, strong ordering primitives | Not available on typical WP hosting; extra cost and ops; violates G-7; still needs WP-side consumers triggered by HTTP or cron | Rejected for v1; remains the path for an external Hub (section 11.4) |
| E. Synchronous push on save | Call the Hub inside the save request | Lowest latency when everything is up | Slows the admin save and checkout; loses events when the Hub is down; no retry | Rejected (an optional best-effort fast path is in 12.3) |

### 7.1 Worker model (canonical §18.1)

- **Durable queue:** Action Scheduler on the Hub and on Nodes [V], carrying triggers; business state lives in our tables.
- **The Hub requires a server-side runner**, one of:
  - **cron loop mode (recommended where daemons are not allowed):** `* * * * * flock -n /tmp/svmp-worker.lock wp svmp worker --max-runtime=55 --memory-limit=256M`; each run loops for ~55 s, so the Hub is effectively always draining. A plain per-minute `wp action-scheduler run` cannot meet PT-01;
  - **daemon mode:** a long-running `wp svmp worker --max-runtime=300 --memory-limit=256M` under systemd (or similar) on VPS/dedicated hosting; it exits at the limits and the supervisor restarts it, which also picks up new plugin code after an upgrade.
- The worker also runs due Action Scheduler actions in the `svmp*` groups, so one runner line is enough per site; it records a runner heartbeat (`svmp_runner_seen`). The Hub refuses to start an `initial_sync` job with more than 1,000 eligible products when no server runner has checked in during the last 10 minutes [P, background-processing doc §3.3].
- **Nodes:** server cron recommended (low latency). Without it, Node work is triggered by inbound Hub requests and Action Scheduler's async runner; latency is best effort and the Hub shows "Background runner may be missing".
- **The browser never drives processing.** Admin pages only read state.
- A worker loop: renew its lease → run the watchdog if due → for each lane with work and tokens, dispatch one batch → run one slice of each runnable job → flush counters → repeat until a budget is reached. [P]

### 7.2 Queue design and recurring actions

**Why our own tables plus AS triggers (B within A):** delivery state needs queries that AS does not offer (per-lane ordering, per-GPID blocking, status dashboards, bulk retry, retention by status). Holding one AS action per delivery would multiply AS rows by the number of destinations and make per-GPID ordering impossible to enforce. With this design, AS holds at most one pending `svmp_dispatch_lane` action per site (unique), one `svmp_push_outbox` per Node, and recurring housekeeping actions. [P]

**Recurring and async actions (group `svmp`):**

| Hook | Side | Kind | Schedule | Purpose |
|---|---|---|---|---|
| `svmp_push_outbox` | node | async, unique | on outbox insert, and every 1 min as a safety net | Send outbox batches |
| `svmp_heartbeat` | node | recurring | 60 s | Heartbeat (canonical §7) |
| `svmp_dispatch_lane` `{site_id}` | hub | async, unique per args | on intake, on retry due, on lane close | Drain a lane |
| `svmp_retry_sweeper` | hub | recurring | 1 min | Move due `retry_scheduled` rows to `pending` and kick lanes [P] |
| `svmp_reaper` | both | recurring | 1 min | Hub: part of the watchdog (`processing` deliveries > 5 min → `pending`). Node: release expired outbox leases and inbox `applying` claims; sweep `collecting` outbox rows older than 5 min to `ready` (canonical §5.3 rule 5) |
| `svmp_health_check` | hub | recurring | 1 min | Offline detection, circuit probes |
| `svmp_watchdog` | hub | recurring | 1 min (also invoked on Hub admin REST calls and heartbeat intake) | Stalled jobs, expired leases, stuck `processing` (canonical §18.2) |
| `svmp_job_slice` `{job_id}` | hub | async, unique per job group | while a job is `running` | One checkpointed slice of a job phase [P] |
| `svmp_job_sampler` | hub | recurring | 1 min | One `svmp_job_samples` row per active job [P name] |
| `svmp_reconcile` | hub | recurring | nightly (configurable) | Digest comparison (canonical §7) |
| `svmp_metrics_rollup` | hub | recurring | hourly | `svmp_metrics_hourly` |
| `svmp_cleanup` | both | recurring | daily | Retention (canonical §10) |

The `unique` flag requires Action Scheduler 3.6 or later [K: exact version to verify; WooCommerce 10.8 bundles a much newer AS]. A unique action is skipped while a pending or running action has the same hook and group [V: per bundled AS docs]. Lane actions therefore use one group per lane, `svmp-lane-{site_id}` (canonical §6.3; resolves 14.3). Lanes and job workers additionally hold a lease (`lease_until`, default 2 min, renewed every batch), so a rare duplicate runner finds the lease taken and exits.

## 8. Concurrency and locking model [P]

| Concern | Mechanism |
|---|---|
| Two runners draining the same lane | AS uniqueness per lane group, the lane lease in `svmp_lanes` (2 min, renewed per batch), plus a row-level claim: `UPDATE svmp_deliveries SET status='processing', lease_until=NOW()+300, worker=%s WHERE delivery_id IN (...) AND status='pending'`; only rows actually updated are sent |
| Two workers on the same job | Job lease (`lease_owner`, `lease_until` in `svmp_jobs`); checkpoints in `svmp_job_targets` and `svmp_export_cursors` make a takeover resume with ≤ 1 batch of rework (PT-06) |
| Job counters vs delivery statuses | Counters updated in the same transaction as the delivery status change, batched per worker batch; dashboards never `COUNT(*)` deliveries (canonical §17.1) |
| Two outbox pushers | `claim_batch` uses the same lease pattern (`sending` + `lease_until`) |
| Same event applied twice at a Node concurrently (reaper re-dispatch while the first apply is still running) | Inbox row inserted with unique `event_id` in status `applying` before work starts. A concurrent second request finds `applying` and returns HTTP 503 + `Retry-After` with **SVMP-E1006** (temporary), never a permanent code (canonical §6.5) |
| Concurrent stock writes on a Node | `wc_update_product_stock()` with `increase`/`decrease` delegates to the data store's direct-SQL `update_product_stock()` [V: docs extract]; the stock update and the inbox insert run in **one DB transaction** (canonical §5.3 rule 3); atomicity under concurrency is [K] and is load-tested in Phase 3 (14.8) |
| Bulk and realtime for the same GPID | Per-GPID ordering across priority classes; the newer version is dispatched, the older pending bulk item becomes `skipped_stale` (canonical §18.3) |
| Hub intake | One InnoDB transaction per event; `svmp_events.event_id` unique key makes duplicates a no-op |
| Rule changes while deliveries are in flight | Each delivery stores `ruleset_version` used at routing time; dispatch builds the payload from the **active** rule set (excluded fields omitted) and marks the delivery `excluded` if a newer rule now excludes the product (BR-012). A re-included field is not back-filled (canonical §16; `sync-modes-and-field-rules.md` §7.3) |
| Migrations | Option lock `svmp_maintenance` set during schema upgrade; dispatch, push and apply return early / respond 503 while it is set |

## 9. Security architecture (summary)

Security is specified in canonical §9 and is not repeated here. Architectural placement:

- The `Signer` runs inside each machine route's `permission_callback`, before any body parsing beyond size limits. Failures return `SVMP-E2xxx` with no detail beyond the code.
- The Hub drops events whose envelope `emitting_site` differs from the authenticated `X-Svmp-Site` (canonical §5.3 rule 4c), and rejects copy-originated product events not allowed by the relationship with E2010 (canonical §15, §21).
- Media fetches use `wp_safe_remote_get` (30 s, no redirects, DNS-pinned) restricted to the source's registered host plus its admin-approved `source_media_hosts` (canonical §6.5, §9.6 SSRF).
- Responses are signed (`X-Svmp-Response-Signature`) and carry `Cache-Control: no-store, private` (canonical §9.2).
- Admin routes check `svmp_*` capabilities. The React app uses cookie auth and the `wp_rest` nonce.
- Secrets are decrypted only inside `Signer` and never reach the Logger.

## 10. Failure isolation

| Failure | Blast radius | Containment |
|---|---|---|
| One Node offline | Its lane only | Lane `held`; other lanes unaffected; drains in order on recovery |
| One product permanently failing on one Node | That delivery (and later deliveries of the same GPID on that lane, which wait behind it, see BR in sync doc) | `needs_admin`; other products continue |
| Hub offline | Whole network stops propagating; stores keep selling | Node outboxes accumulate durably; drain on Hub recovery |
| Hub DB corruption / restore from backup | Identity map and delivery state | Re-pair not required if `svmp_sites` restored; reconciliation re-derives drift; GPIDs are also stored on Nodes so the map can be rebuilt from digests [P] |
| Plugin fatal on a Node during apply | That delivery | Hub sees 5xx → temporary retry; inbox claim expires; reaper |
| Site-level auth or identity failure (E2001–E2004, E2007–E2009) | That lane | The whole lane is `held` (reason `auth`); items are not dead-lettered one by one; the lane drains automatically once an admin fixes the connection (canonical §7) |
| Event larger than 1 MB after gzip | That product | Excluded at the source with reason **E3106** (canonical §11) |
| Destination slow or overloaded during a bulk job | That lane's bulk throughput | AIMD halves batch size and concurrency on 429/503/timeout/p95 > 10 s or `m > 85`; realtime keeps ≥ 1 reserved slot; E1007 / E1008 are temporary (canonical §18.4) |
| Hub runner stopped (cron broken, worker crashed) | All dispatch and jobs | Nothing is lost (durable tables); banner "Background runner not running"; realtime lanes are still drained opportunistically by Action Scheduler's own runner with the shared-hosting preset; the watchdog marks jobs `stalled` within 3 min once any request reaches the Hub; recovery within 2 min of the runner returning (PT-07) |
| Source unreachable during a job | That job | Job items `retrying`; after the job timeout (default 6 h) the job becomes `failed` with E5005, resumable from checkpoints |
| Hub canonical state wrong or incomplete | Affected GPIDs | `field_hashes` mismatch triggers a full snapshot from the source (self-healing, canonical §5.3 rule 1) |

## 11. Scalability, performance targets and the honest ceiling of a WordPress Hub

### 11.1 What may be claimed

- The canonical envelope is **about 2–25 stores**; the **design target is 100k+ products per store**, but until PT-02 to PT-06 pass the **documented envelope stays at about 50k products per store** (canonical §2, §20). These are estimates, not promises.
- Part B of the spec sets **provisional targets PT-01…PT-08** on reference environment **R1** (canonical §20, decision D-09). They are design targets, not results.
- **Rule:** no document, UI text or listing may say "supports 100k products" (or any other scale figure) until PT-02 to PT-06 pass on R1 and the measured results are published with the environment (canonical §20, "Claims"). Until then this document's numbers are hypotheses.

**Reference environment R1 (to be confirmed with the owner):** Hub 4 vCPU / 8 GB, PHP 8.3 FPM (8 workers), MySQL 8 on SSD, Redis, system cron + `wp svmp worker`; each destination 2 vCPU / 4 GB, PHP 8.2, 60 s request timeout, 256 MB memory.

| ID | Target (R1, healthy destination) | Architecture element that must deliver it |
|---|---|---|
| PT-01 | Realtime p50 ≤ 5 s, p95 ≤ 30 s, source save → destination applied, with server cron on source and Hub | Outbox push on shutdown + unique AS action; lane kick on intake; realtime slot reservation |
| PT-02 | Initial sync 100,000 simple products (fields only) to 1 destination ≥ 12 products/s (≈ 2.3 h); 100k variable × 6 variations ≥ 3 parents/s; media as a separate phase | Keyset discovery, batched export, `/node/apply-batch`, AIMD growth to the preset's batch and concurrency, deferred term counting and variable sync |
| PT-03 | Destination storefront p95 TTFB degrades ≤ 25%, CPU ≤ 70% average; Hub < 75% CPU | AIMD decrease on load hints, rpm token bucket, windows, presets |
| PT-04 | Worker peak memory ≤ 256 MB; no request > 25 s | Node time budget 20 s and memory budget 75%; worker `--memory-limit`; batch caps (25 items, 2 MB) |
| PT-05 | Realtime p95 during a bulk job ≤ 2× PT-01 | Priority classes, weighted slots, ≥ 1 slot reserved for realtime |
| PT-06 | Fault injection: 0 lost events, 0 duplicate products, 0 double-applied deltas; resume with ≤ 1 batch rework per destination | Durable outbox, inbox, version gate, stock transaction, checkpoints, leases |
| PT-07 | Stalled job detected ≤ 3 min, recovered ≤ 2 min after runner returns | Watchdog, leases |
| PT-08 | Progress request p95 ≤ 150 ms; ≤ 1 request / 5 s per open tab | Persisted counters, samples, ETag/304, one request for all active jobs |

### 11.2 Pre-v1.2 working assumptions (kept for the load-test plan) [P]

| Assumption | Value used |
|---|---|
| Node apply time (simple product, fields phase, single apply) | 150–800 ms |
| Node apply time (variable product, 30 variations) | 2–10 s (each variation is a CRUD save) |
| Network RTT Hub ↔ Node | 20–150 ms |
| Lane concurrency | starts from the preset (section 11.6), max 3 by default |
| Destinations per event | active relationships from the product's source, minus exclusions |

### 11.3 Where the limits are

| Limit | Why | Expected order of magnitude [P, to be measured] |
|---|---|---|
| Node apply throughput | Each copy write is a full `WC_Product::save()` with hooks from every other plugin on that store; bounded by that store's PHP workers. Batching saves HTTP and bootstrap overhead, not the save itself | Single applies ~1–5 simple products/s per destination; PT-02 assumes batching + deferred counting reach ≥ 12/s on R1 — this is the riskiest target |
| Hub dispatch throughput | Worker processes × parallel requests; global Hub concurrency default 8 | ~5–20 requests/s on R1; × batch size for items/s |
| Hub DB growth | `svmp_deliveries` ≈ events × destinations, 30-day retention; `svmp_product_state` ≈ 1–2 KB × products (100k ≈ 100–200 MB, D-30) | 100k deliveries/day ≈ 3M rows |
| Catalogue-wide bulk edit | 10,000 products × 9 destinations = 90,000 deliveries at realtime priority | Hours to drain; consider running it as a `resync` job instead [P] |
| Initial sync of a large store | Variation creation and media | PT-02 (fields); media unbounded by design and reported separately |
| Heartbeat load | N requests/min | Negligible below ~200 sites |

### 11.4 Upgrade path to an external Hub (D-20 option c)

1. The Hub's behaviour is defined only by the REST contract (section 3.2), the envelope (canonical §5.2) and the signing scheme (canonical §9).
2. An external Hub (for example a service with PostgreSQL and a durable queue) implements `POST /svmp/v1/hub/events` and `POST /svmp/v1/hub/heartbeat`, and calls `node/pair`, `node/apply`, `node/digest`.
3. Migration: export `svmp_sites` (minus secrets, which are re-established by **re-pairing** or by an encrypted export with `SVMP_ENCRYPTION_KEY`), `svmp_map`, `svmp_term_map`, `svmp_rules`; pause all lanes; switch each Node's Hub URL; resume.
4. Nodes need no code change, only a new Hub URL and pairing. The `schema` field in the envelope and a `X-Svmp-Protocol` version in the heartbeat [P] allow both Hub kinds to coexist during migration.

### 11.5 How to measure

| Metric | Source | Alert threshold [P] |
|---|---|---|
| End-to-end latency p50/p95 (`occurred_at` → `succeeded`), realtime class only | `svmp_metrics_hourly` | p95 > 5 min for 15 min |
| Lane depth per priority class (pending + retry_scheduled + held) | `svmp_deliveries` (indexed counts per lane) | realtime > 1,000 or growing for 30 min |
| Lane capacity state (`concurrency`, `batch_size`, `latency_p95_ms`, `error_rate`, `backoff_until`) | `svmp_lanes` | at minimum for > 30 min |
| Job rate, ETA, stalled count | `svmp_job_targets`, `svmp_job_samples` | any job `stalled` |
| AS past-due actions in group `svmp` | Action Scheduler | > 10 past due by > 5 min |
| Node apply duration p95 | `svmp_attempts.duration_ms`, `X-Svmp-Load` `t=` | > 10 s (also an AIMD decrease signal) |
| Hub PHP worker saturation | host metrics | > 80% |

Load-test scenarios (Phase 10, against PT-01…PT-08 on R1): steady state; bulk price edit of 10k products; Black-Friday stock deltas (e.g. 50 orders/min per store across 5 stores); one store offline 24 h then recovery; initial sync of 100k simple and of 100k variable products; bulk job + realtime edits concurrently (PT-05); fault injection (PT-06); runner killed mid-job (PT-07).

### 11.6 Lanes, priority classes and adaptive capacity (canonical §18.3, §18.4)

**Priority classes per lane**

| Class | Priority | Contents | Slots with concurrency C |
|---|---|---|---|
| realtime | 0 | incremental changes, stock deltas, two-way proposals | up to C |
| bulk | 5 | initial sync, resync, `apply_rules` jobs; media phase | at most `max(1, C-1)`; at least 1 slot kept for realtime while realtime items wait |
| reconcile | 9 | verification and repair | shares the bulk cap, picked after bulk |

Within a slot realtime is picked first. Per-GPID ordering applies across classes, so a newer realtime version supersedes a pending bulk item for the same product (`skipped_stale`).

**AIMD per destination** (state in `svmp_lanes`)

```mermaid
stateDiagram-v2
  [*] --> Preset: lane created (batch, concurrency, rpm from preset)
  Preset --> Healthy
  Healthy --> Grow: 5 consecutive healthy batches (p95 < 4 s, no 429/503/timeout)
  Grow --> Healthy: batch +5 (up to max_batch), then concurrency +1 (up to max_concurrency)
  Healthy --> Backoff: 429, 503, timeout, p95 > 10 s, X-Svmp-Load m > 85 or growing q, E1007
  Backoff --> Healthy: batch and concurrency halved (min 5 / 1), Retry-After honoured via backoff_until
  Healthy --> Window: maintenance / quiet hours
  Window --> Healthy: window ends (bulk paused inside, realtime continues)
```

Limits on top of AIMD: per-destination token bucket `rpm_limit` (default 120/min), global Hub outbound concurrency (default 8), Node self-protection (20 s / 75% memory budget, `incomplete: true` → E1008).

**Presets** (canonical §18.4; starting values, AIMD adapts within the maxima)

| Preset | Batch | Concurrency | RPM | Typical host |
|---|---|---|---|---|
| Shared hosting | 10 | 1 | 30 | Shared PHP workers, 30 s limits, no real cron |
| Managed WordPress | 25 | 2 | 120 | WP Engine, Kinsta and similar |
| VPS / dedicated | 50 | 4 | 300 | Own server, PHP-FPM tuned |
| Custom | — | — | — | admin-set |

Host profiles and runner requirements per preset are in `../compatibility/compatibility-matrix.md` §5.1.

### 11.7 Progress monitoring (canonical §19)

- **Source of truth:** persisted counters in `svmp_job_targets` and per-minute samples in `svmp_job_samples`. No browser state, no simulated progress.
- **Derived:** `percent = (succeeded + failed_perm + skipped) / eligible`; `rate` = Δsucceeded per minute over the last 5 samples; `avg_item_ms` from lanes; ETA only after ≥ 5 samples, ≥ 1% done and rate coefficient of variation < 0.5, else "Calculating…".
- **Transport:** the React UI polls `GET /svmp/v1/admin/jobs?state=active` (all active jobs in one request) and `GET /admin/jobs/{id}/progress`, with ETag / `If-None-Match` (304 when unchanged). 5 s while visible and a job runs, 30 s when idle, paused when the tab is hidden. WordPress Heartbeat is not used.
- **UI states:** Queued · Running · Paused (reason) · Retrying · Completed · Completed with errors · Failed · Cancelled · Stalled, awaiting recovery; each with glyph, label and last change time, plus "Updated N s ago from server" and "Jobs continue after you close the browser".

## 12. Real-time semantics and latency

### 12.1 Semantics

- **Delivery:** at-least-once on every hop. **Application:** effectively once (inbox dedupe on `event_id`, version gate for snapshots).
- **Ordering:** per GPID per destination lane, by version, across all priority classes (canonical §6.3, §18.3). Stock deltas per stock target in `stock_seq` order. No global ordering across products.
- **Consistency:** eventual. A copy may lag the source by the latency below; stock may briefly diverge across sites (oversell window, section 12.4).

### 12.2 Latency budget

| Hop | Factor | With real cron + WP-CLI on Hub (typical) [P] | Without real cron on Node |
|---|---|---|---|
| Save → outbox row | Same request, at `shutdown` | 0 s | 0 s |
| Outbox → Hub | `svmp_push_outbox` async action. Runs via the AS async loopback (admin requests only, ≤ 1 per 60 s [K]) or the next WP-Cron / system-cron tick | 1–60 s | Unbounded on a quiet site: the next page view that triggers WP-Cron; checkout requests are front-end, so **a sale on a quiet store may wait for traffic** |
| Hub intake → dispatch | Lane flagged on intake; picked by `wp svmp worker` (daemon or cron loop mode, which polls about once per second) | < 1–5 s | n/a (Hub runner is required) |
| Dispatch → applied | Node apply time + RTT | 0.2–10 s | same |
| Media phase | Download + sideload + thumbnails | 1–30 s per image | same |
| During a bulk job | Realtime keeps ≥ 1 reserved slot and is picked first | target ≤ 2× PT-01 (PT-05) | same |
| Retry path | Backoff 1, 2, 4 … 128 min | minutes to ~4 h 15 m | same |

Target end-to-end with server cron on source and Hub: **PT-01, p50 ≤ 5 s and p95 ≤ 30 s on R1** (canonical §20). Without server cron on the source it is best effort and reported, with no target. This is not yet measured. The UI must call this "near real time", never "instant".

### 12.3 Optional fast path [P]

At `shutdown`, after the response has been flushed (`fastcgi_finish_request()` when available), the Node may attempt one direct push of the outbox with a 5 s timeout. Failure has no effect because the outbox row is durable and the AS action remains scheduled. Default **off**. It must be load-tested, because it keeps a PHP worker busy after checkout.

### 12.4 Oversell window

Under shared stock, two websites can each sell the last unit before either delta arrives. Window ≈ push latency + dispatch latency (seconds to minutes; longer if a site is offline). Mitigations [P]: real cron on Nodes; optional per-site "safety buffer" (display stock minus N) is **out of scope for v1** but noted; reconciliation flags negative stock. This is a limitation, not a guarantee.

## 13. Cross-cutting conventions

| Topic | Convention |
|---|---|
| IDs | canonical §4 (`site_`, `gp_`, `gv_`, `gm_`, `gt_`, `ga_`, `evt_`, `dlv_`, `rul_`, `cfl_`), plus `rel_` (relationships) and `job_` (jobs) from §15, §17 |
| Time | UTC everywhere, RFC 3339 on the wire, `DATETIME(6)` in tables [P] |
| JSON | Canonical JSON (sorted keys, no insignificant whitespace) for hashing `_svmp_hash` [P] |
| Errors | `SVMP-E####` (canonical §11); every failed attempt stores code, HTTP status, redacted message |
| i18n | Text domain `svmpforge-product-sync`; codes stay untranslated |
| Hooks for extenders | Filters `svmp_snapshot_fields`, `svmp_route_decision`, `svmp_apply_product_before_save`, actions `svmp_delivery_status_changed`, `svmp_event_accepted` [P, final list in the hooks doc] |

## 14. Issues found in canonical spec

> **Resolved in canonical spec v1.2 — see [`spec-review-resolutions.md`](spec-review-resolutions.md).** The table is kept as a record of the v1.0 review (prefix SA- in the resolutions document). The Status column names the canonical section that now governs; the spec wins over the "Proposed fix" text where they differ.

| # | Section | Problem | Proposed fix | Status |
|---|---|---|---|---|
| 14.1 | §6.3 / §2 | Lane concurrency of 3 cannot be reached with one unique `svmp_dispatch_lane` action per lane if each action sends one request at a time. Raising AS concurrent batches instead is discouraged by the AS docs because it multiplies loopback load [V]. | The single lane action sends up to `svmp_lane_concurrency` requests **in parallel** (WP HTTP `Requests::request_multiple` / `WpOrg\Requests\Requests::request_multiple` [K]); never two deliveries of the same GPID in one parallel batch. | Resolved: parallel requests inside one lane action (§6.3); concurrency now adaptive (§18.4) |
| 14.2 | §9 signing | "path" in the signature base string is undefined. With plain permalinks the REST URL is `/?rest_route=/svmp/v1/...`; sub-directory installs and proxies change the URL path; `GET /node/digest?page=` has a query string. | Define `path` as the REST route (`/svmp/v1/node/digest`) followed by the query string with keys sorted and RFC 3986-encoded; verifiers use `$request->get_route()` and `$request->get_query_params()`. | Resolved: REST route + sorted RFC 3986 query (§9.2) |
| 14.3 | §6.3 | "unique per lane": AS uniqueness is by hook + group [V], not by args, so `svmp_dispatch_lane {site_id}` with group `svmp` would allow only one lane action network-wide. | Use group `svmp-lane-{site_id}` for lane actions, or check `as_has_scheduled_action( hook, args, group )` before enqueueing (non-atomic; tolerate rare duplicates because rows are claimed with leases). | Resolved: group `svmp-lane-{site_id}` (§6.3) plus lane leases (§18.2) |
| 14.4 | §6.6 | Media stage "after the fields, in a separate step" does not say how the Node reports the media result to the Hub, given that `apply` is synchronous. Media for one product can exceed any reasonable HTTP timeout. | The Hub calls `POST /node/apply` twice for the same `delivery_id`: `stage: "fields"` then `stage: "media"`. The inbox key becomes (`event_id`, `stage`). Media failure → delivery `partial`. Request timeout 30 s per call; the node processes at most N images per call and returns `media_remaining` so the Hub calls again. | Resolved: two-phase apply with `phase` = `fields` / `media`, `partial` (§6.5, §6.1). Field name is `phase`, not `stage` |
| 14.5 | §5.2 | Envelope field `source_site` is used for the *emitting* site (needed for 4c), but for copy-originated stock deltas the emitter is not the product's source. The name invites bugs. | Document that `source_site` / `source_id` mean "emitting site / its local ID"; the product's source website comes from `svmp_map`. Consider renaming to `origin_site` in `schema: 2`. | Resolved: renamed `emitting_site` (§5.2) |
| 14.6 | §6.4 | Apply response for a duplicate that is *still running* is undefined. | Inbox `applying` claim; concurrent duplicate returns 503 + `Retry-After` (temporary E1001). Never 409, which is permanent in §7. | Resolved: 503 with **E1006** (temporary), not E1001 (§6.5, §11) |
| 14.7 | §7 heartbeat | Heartbeat proves Node → Hub reachability only. A WAF can block Hub → Node while heartbeats succeed. | Keep the circuit breaker as the authority for lane availability; show "Reachable from Hub: no" separately from "Heartbeat: OK" in the UI. | Resolved: circuit breaker is the authority; offline needs a failed probe; "Background runner may be missing" state (§7) |
| 14.8 | §5.3(3) | "`wc_update_product_stock()` … is atomic per site" is [K]. Public extracts show the data store reading the current stock and then adding the delta for increase/decrease in recent versions, and mention a lock under which "the change is lost" if not acquired (secondary source). | Keep [K]; in Phase 3 read `WC_Product_Data_Store_CPT::update_product_stock()` for the minimum WC version, add a concurrency test (parallel deltas), and have the Applier verify the return value and treat a null/false result as `SVMP-E5001` (temporary). | Partly resolved: stock update + inbox insert in one transaction (§5.3 rule 3); atomicity of `update_product_stock()` stays [K] for Phase 3 |
| 14.9 | §2 / §3 | Store-as-Hub is "allowed for small networks" without a stated limit. | State a soft limit in the UI warning (≤ 3 stores, ≤ 5,000 products) pending load tests. | Open: soft limit not in the spec; keep as UI guidance pending PT results (§2, §20) |

## 15. Sources

Official sources found via search (direct page access is blocked in this environment, so these were read through search extracts):

- WooCommerce developer blog, "‘Failed’ status orders will now restore reduced stock in WooCommerce 11.0" (2026-07-17): https://developer.woocommerce.com/2026/07/17/failed-order-stock-update/
- Action Scheduler API reference (`as_enqueue_async_action` signature with `$unique`, `$priority`): https://actionscheduler.org/api/
- Action Scheduler, "Background Processing at Scale" (batch size 25, 1 concurrent batch, 30 s limit, WP-CLI recommended): https://actionscheduler.org/perf/
- WooCommerce stock functions API docs (`wc_update_product_stock` operations `set`/`increase`/`decrease`): https://docs.woocommerce.com/WC-apidocs/files/woocommerce-includes-wc-stock-functions.html

Secondary references (not official; treated as [K]):

- `ActionScheduler_QueueRunner` source extract (async dispatch only in admin, ≤ once per 60 s): https://wp-kama.com/plugin/woocommerce/function/ActionScheduler_QueueRunner
- `action_scheduler_failure_period` (default 300 s): https://wp-kama.com/plugin/woocommerce/hook/action_scheduler_failure_period
- `WC_Product_Data_Store_CPT::update_product_stock`: https://wp-kama.ru/plugin/woocommerce/function/WC_Product_Data_Store_CPT::update_product_stock

Canonical-spec items already labelled [V] there (`wc_admin_register_page()`, HPOS declaration, version requirements) are relied on as stated in the canonical spec.
