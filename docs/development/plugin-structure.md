# Plugin Structure, Conventions and Developer Setup

- **Version:** 0.3 (proposed)
- **Date:** 2026-10-16
- **Status:** Proposed. Awaiting owner approval at gate G5 (architecture approved).
- **Binding source:** [`docs/architecture/canonical-spec.md`](../architecture/canonical-spec.md) **v1.2-draft** (including Part B §15–§21), cited below as **CS §n**. Where this document and the canonical spec differ, the canonical spec wins. The issues this document raised against v1.1 are resolved in v1.2 ([§13](#13-issues-found-in-canonical-spec), with status); new observations against v1.2 are in §13.2.
- **Aligned with (same draft round):** [`system-architecture.md`](../architecture/system-architecture.md) (SA: modules M01–M23, interfaces §5.3), [`hooks-and-filters.md`](../architecture/hooks-and-filters.md) (HF: hook, filter and Action Scheduler names), [`api-specification.md`](../architecture/api-specification.md) (API: routes), [`data-model.md`](../architecture/data-model.md) (DM), [`synchronization-engine.md`](../architecture/synchronization-engine.md) (SE: BR-###), [`security.md`](../architecture/security.md), [`compatibility-matrix.md`](../compatibility/compatibility-matrix.md), [`background-processing-and-performance.md`](../architecture/background-processing-and-performance.md) (BPP: worker, jobs, lanes, AIMD), [`sync-modes-and-field-rules.md`](../architecture/sync-modes-and-field-rules.md) (SMF: relationships, modes, rule resolution). Hook, route and interface names here follow those documents. This document adds the file layout, coding conventions and the developer workflow.
- **Labels:** [V] verified against an official source (via search extracts; see [Sources](#sources)) · [K] working knowledge, to re-verify in Phase 3 · [P] proposal, pending approval.

This is a planning document. Code blocks are short illustrations, not plugin source.

---

## 1. Goals of the structure

1. **One plugin, three roles.** The same code runs as `node`, `hub` or `hub_node` (CS §2, SA M02). Role-specific modules are only **enabled** when the site has that role. A Node never registers Hub routes or Hub actions.
2. **Module boundaries match the architecture.** Each folder under `src/` is one module from SA §5 (Detection, Outbox, Hub/Intake …). Cross-module calls go through the interfaces in `src/Contracts/` (SA §5.3).
3. **WordPress-native.** WooCommerce CRUD for products, Action Scheduler for background work, the REST API for transport and admin, and `@wordpress/*` packages for the UI. No framework.
4. **Testable without WordPress where possible.** Pure domain logic has no WordPress calls and is unit-tested in isolation: rules evaluation, backoff, signing, conflict detection, snapshot hashing and stock rebasing. Code that touches WordPress sits behind thin adapters and is covered by integration tests.

---

## 2. Directory and file tree [P]

The plugin folder and main file use the slug `svmpforge-product-sync` (CS §1).

```
svmpforge-product-sync/
├── svmpforge-product-sync.php        Main file: header, constants, guards, bootstrap hooks (§3)
├── uninstall.php                     Data removal, only when opted in (§3.6)
├── readme.txt                        WordPress-format readme (Stable tag, changelog, FAQ, privacy)
├── LICENSE                           GPL-2.0-or-later
├── composer.json / composer.lock     PSR-4 autoload for Svmpforge\ProductSync; Strauss config; dev tools
├── package.json / package-lock.json  @wordpress/scripts build, lint, Jest, Playwright
├── webpack.config.js                 Extends the wp-scripts config; WooCommerce dependency-extraction plugin (§7.1)
├── phpcs.xml.dist                    WPCS 3 + WooCommerce sniffs + PHPCompatibilityWP (§6.1)
├── phpstan.neon.dist                 PHPStan + WordPress extension + WooCommerce stubs (§6.2)
├── phpunit.xml.dist                  Suites: unit, integration, contract
├── playwright.config.ts              E2E projects: single-site, network
├── .wp-env.json                      Single-site development and integration tests (§9.2)
├── .distignore                       Files left out of the release zip (§11)
├── .editorconfig  .nvmrc  .gitattributes
├── .github/
│   ├── workflows/ci.yml  nightly.yml  release.yml
│   ├── PULL_REQUEST_TEMPLATE.md
│   └── CODEOWNERS
├── bin/
│   ├── install-wp-tests.sh           From `wp scaffold plugin-tests`, extended to install WooCommerce
│   └── build-release.sh              Reproducible zip (§11)
├── dev/                              Never shipped (listed in .distignore)
│   ├── docker-compose.network.yml    Hub + 3 Nodes + proxy + toxiproxy (§9.3)
│   ├── caddy/Caddyfile               Local TLS for hub.test, node-a.test …
│   ├── mu-plugins/svmp-dev.php       Trust the local CA; dev clock offset; `wp svmp-dev seed`; fault switches (HTTP codes, slow
│   │                                 applies, load hints); test-only `wp svmp-test audit|dataset normalize` and `wp svmp perf snapshot`
│   └── seed/                         Seed profiles (catalog sizes, attribute sets, local image pool)
├── languages/
│   └── svmpforge-product-sync.pot    `wp i18n make-pot`; JS JSON files added at build
├── assets/
│   ├── src/                          React admin app (§2.2)
│   ├── build/                        wp-scripts output: *.js, *.css, *.asset.php (git-ignored, shipped in the zip)
│   └── images/                       Local SVG icons only; no remote assets
├── vendor-prefixed/                  Strauss output, only if a runtime package is ever added (§4)
├── templates/                        Classic PHP views (meta box, data tab, notices)
│   ├── admin/meta-box-sync.php
│   ├── admin/product-data-tab-sync.php
│   └── admin/variation-sync-status.php
├── src/                              PHP, namespace Svmpforge\ProductSync\ (§2.1)
└── tests/                            (§2.3)
```

### 2.1 `src/` by module

Class names are StudlyCaps (CS §1), with one class per file and the file named after the class (PSR-4). Namespaces follow folders, for example `Svmpforge\ProductSync\Hub\Dispatcher\LaneDispatcher`. SA module IDs are given in brackets.

```
src/
├── Plugin.php                         Composition root: builds the container, enables modules by role
├── functions.php                      The single global accessor svmp() (read-only container access for integrators)
│
├── Contracts/                         Interfaces from SA §5.3: Module, RoleManager, ChangeDetector, ApplyContext, Outbox,
│                                      Signer, NonceStore, TransportClient, HubIntake, RuleEngine, Router, LaneDispatcher,
│                                      RetryPolicy, CircuitBreaker, Applier, ProductTypeAdapter, StockApplier, MediaSync,
│                                      TermMapper, IdentityMap, ConflictDetector, Reconciler, DigestProvider, HealthMonitor,
│                                      Metrics, Logger, AuditLog.
│                                      Added for v1.2 [P]: RelationshipRepository, RuleResolver, PayloadFilter, ProductStateStore,
│                                      JobRepository, JobPhase, CheckpointStore, CounterStore, LaneScheduler, CapacityController,
│                                      LeaseManager, Watchdog, RunnerHeartbeat, ProgressProvider
│
├── Core/                              [M01]
│   ├── Container.php                  Lightweight service container (§4)
│   ├── Requirements.php               PHP ≥ 8.1, WP, WC (CS §3), sodium/sodium_compat, json, InnoDB check
│   ├── Activator.php                  Activation routine (§3.4)
│   ├── Deactivator.php                Deactivation routine (§3.5)
│   ├── FeatureCompatibility.php       before_woocommerce_init declarations (§3.3)
│   ├── Clock.php                      SystemClock in production; FrozenClock/OffsetClock in tests
│   ├── DbClock.php                    DB time (UTC_TIMESTAMP) for leases and watchdog, immune to worker-host skew (BPP RK-15) [P]
│   ├── RunnerHeartbeat.php            svmp_runner_seen (time, mode cron-loop|daemon, pid, host); read by Site Health, banners, job start check
│   ├── Ulid.php                       ULIDs for evt_/dlv_/gp_/gv_/gm_/gt_/ga_/rul_/cfl_/rel_/job_ (CS §4, §15, §17); no external library
│   ├── Options.php                    Typed access to svmp_* options; autoload decided per option
│   ├── Settings.php                   Settings schema (defaults, sanitisers, REST exposure, security group)
│   ├── Scheduler.php                  Wrapper over Action Scheduler (async, recurring, unique, groups "svmp" and "svmp-lane-{site_id}")
│   ├── MaintenanceLock.php            Migration lock; signed endpoints answer 503 + Retry-After while locked
│   └── Maintenance/Cleanup.php        Daily svmp_cleanup retention job (CS §10)
│
├── Roles/                             [M02]
│   ├── Role.php                       Backed enum: Node 'node', Hub 'hub', HubNode 'hub_node', Unconfigured
│   └── RoleManager.php                Role, svmp_site_id, pairing state; which modules are enabled; hub_node warning (CS §2)
│
├── Detection/                         Node [M03] — CS §5.3 rules 3–5, §5.4
│   ├── ProductListener.php            woocommerce_new_product / woocommerce_update_product
│   ├── VariationListener.php          new / update / before_delete product_variation hooks
│   ├── LifecycleListener.php          trash, untrash, delete hooks (product, product_variation)
│   ├── OrderStockListener.php         reduce/restore order item stock, restock refunded item → stock.adjusted; sets "order context"
│   ├── StockFallbackListener.php      *_set_stock fallback → delta = new − _svmp_stock_baseline (skipped in order context)
│   ├── StockSetDetector.php           Admin-typed quantity on the edit screen → stock.set
│   ├── TermListener.php               created/edited/delete_term for product_cat, product_tag, product_brand, pa_*
│   ├── AttributeListener.php          woocommerce_attribute_added / _updated / _deleted
│   ├── DurableCapture.php             Synchronous _svmp_dirty + outbox row "collecting" (coalesced per GPID); "ready" at shutdown
│   ├── CollectingSweep.php            5-minute sweep promoting leftover "collecting" rows (PHP fatal safety)
│   ├── SnapshotBuilder.php            Full snapshot of sync-eligible fields via WC getters (create, self-healing, reconcile)
│   ├── FieldDeltaBuilder.php          Changed-field values only + field_hashes for every sync-eligible field (CS §5.3 rule 1)
│   ├── FieldHasher.php                sha256 per field and of the canonical JSON snapshot → _svmp_hash
│   ├── OwnershipGuard.php             Copies emit only for fields they control (one-way) or for incoming_fields (two-way, CS §15);
│   │                                  else _svmp_modified_fields (BR-017/018)
│   ├── DriftTracker.php               Marks a copy "Drift" on a local edit to a source-controlled field; applies local_edit_policy
│   │                                  (protect_excluded_only | allow_and_keep | allow_until_next_change) from the cached relationship
│   ├── DuplicateGuard.php             woocommerce_product_duplicate_before_save: strips _svmp_* (CS §4)
│   └── ImportGuard.php                Ignores _svmp_* CSV columns; tags actor "import"
│
├── Outbox/                            Node [M04]
│   ├── OutboxRepository.php           svmp_outbox: collecting → ready → sending → sent | rejected (SE §3.1)
│   ├── OutboxPusher.php               svmp_push_outbox: ≤ 20 events and ≤ 1 MB per POST; on 413 split in half (CS §6.1)
│   └── OutboxEntry.php                Readonly value object
│
├── Transport/                         [M05]
│   ├── HttpClient.php                 WP HTTP API; sslverify on; no redirects; parallel requests for lanes (Requests multi [K])
│   ├── SignedClient.php               Adds X-Svmp-* headers; verifies X-Svmp-Response-Signature (CS §9.2)
│   ├── ErrorClassifier.php            svmp_code first, then HTTP status → temporary/permanent (CS §7, §11)
│   ├── Backoff.php                    1…128 min, then 128-min cap, ±20 % jitter, 1–15 attempts (CS §7)
│   └── RetryAfter.php                 Parses Retry-After, cap 1 h
│
├── Rest/                              [M06]
│   ├── RestRegistrar.php              Routes under svmp/v1, by role; Cache-Control: no-store on signed routes
│   ├── AbstractController.php         Shared schema, permission_callback helpers, error mapping
│   ├── Schema/                        Envelope and payload JSON schemas (PHP arrays for args/validate_callback)
│   ├── Node/
│   │   ├── PairController.php         POST /node/pair (X25519 + HMAC transcript)
│   │   ├── ApplyController.php        POST /node/apply (phase "fields" | "media" | resolve)
│   │   ├── ApplyBatchController.php   POST /node/apply-batch (≤ 25 items, ≤ 2 MB, per-item results, incomplete:true / E1008; CS §17.3, §18.4)
│   │   ├── SnapshotController.php     GET  /node/product/{id}/snapshot (self-healing full snapshot, CS §5.3 rule 1)
│   │   ├── ExportController.php       Discover (keyset ID pages), link lookup, export batch; names per BPP §14 I-4 [P, Phase 3]
│   │   ├── DigestController.php       GET  /node/digest?page= (keyset-paged; also the job Verify phase)
│   │   └── HealthController.php       GET  /node/health (signed probe, CS §7)
│   │   (every Node response carries X-Svmp-Load, added by Node\Applier\LoadHintEmitter)
│   ├── Hub/
│   │   ├── EventsController.php       POST /hub/events → accepted{gpid,gvids} | duplicate{gpid} | rejected{code}
│   │   ├── HeartbeatController.php    POST /hub/heartbeat
│   │   └── PairCompleteController.php POST /hub/pair/complete
│   └── Admin/                         Cookie + wp_rest nonce; capability per route (CS §9.6; routes in API doc)
│       ├── DashboardController.php    ├── DeliveriesController.php   ├── LanesController.php
│       ├── FailuresController.php     ├── ConflictsController.php    ├── ProductsController.php
│       ├── LinkReviewController.php   ├── LocalProductsController.php├── SitesController.php
│       ├── ConnectionController.php   ├── RulesController.php        ├── LogsController.php
│       ├── AuditController.php        ├── NotificationsController.php├── SavedFiltersController.php
│       ├── JobsController.php         Create (from the setup wizard), list, detail, pause, resume, cancel, restart, resume-failed;
│       │                              bulk-action jobs (API doc) share the same entity [P]
│       ├── ProgressController.php     GET admin/jobs?state=active (all active jobs, one request) and GET admin/jobs/{id}/progress;
│       │                              ETag / If-None-Match → 304; reads persisted counters and samples only (CS §19)
│       ├── SetupController.php        Setup wizard: dry run (counts, skip reasons, estimates), runner check (CS §17, §18.1)
│       ├── RelationshipsController.php Relationships, modes, incoming_fields, local_edit_policy, overrides; overwrite-impact preview
│       ├── PerformanceController.php  Presets, caps, windows per destination; live AIMD state (svmp_lanes)
│       ├── HealthController.php       Destination health: lane, circuit, p95, error rate, backoff_until, last load hint, runner
│       ├── ReconciliationController.php Scopes (product, site, job), findings, repair → reconcile job
│       └── SettingsController.php
│
├── Hub/
│   ├── Registry/                      [M17 hub side]
│   │   ├── SiteRegistry.php           svmp_sites; registered host and approved media/CDN hosts
│   │   ├── PairingService.php         Hub side of pairing, re-adopt mode (CS §9.1)
│   │   └── HealthMonitor.php          Last contact, probe result; "offline" vs "Background runner may be missing" (CS §7)
│   ├── Intake/                        [M07]
│   │   ├── EventIntake.php            One transaction: event, GPID/GVID, stock_seq, rule-set version, deliveries (CS §6.2)
│   │   ├── SenderGuard.php            Rejects emitting_site ≠ authenticated sender (CS §5.3 rule 4c)
│   │   └── RateLimiter.php            Token bucket 20/s burst 60; object cache, svmp_rate_limits fallback (CS §9.6)
│   ├── Relationships/                 CS §15
│   │   ├── Relationship.php           Readonly value object (rel_ ID, source_site, destination_site, mode, status, incoming_fields,
│   │   │                              local_edit_policy, conflict_policy, rule_set_id, overrides)
│   │   ├── RelationshipMode.php       enum: one_way (default), two_way
│   │   ├── LocalEditPolicy.php        enum: protect_excluded_only (default, D-29), allow_and_keep, allow_until_next_change
│   │   ├── RelationshipRepository.php svmp_relationships; routing = active relationships only
│   │   ├── IncomingFieldGuard.php     Copy-originated product events: allowed only for two_way incoming_fields; else E2010
│   │   │                              (dropped, logged, Drift; never dead-lettered, never holds the lane)
│   │   ├── ProposedChange.php         Two-way change → conflict check → resolve apply to the source → v+1
│   │   └── OverwriteImpact.php        Counts for confirmations: mode change, field excluded → synced, new incoming field
│   ├── ProductState/                  CS §5.3 rule 1, §17.4
│   │   ├── ProductStateRepository.php svmp_product_state: gpid, source_site, version, fields_blob (gzip JSON), field_versions
│   │   ├── StateMerger.php            Merges changed-field values; records the source version per field
│   │   ├── HashVerifier.php           Compares merged state with the event's field_hashes → SnapshotRequester on mismatch
│   │   ├── SnapshotRequester.php      GET /node/product/{id}/snapshot (signed)
│   │   └── DeltaBuilder.php           Fields changed after the destination's applied version; full eligible set when none applied
│   ├── Rules/                         [M08]
│   │   ├── RuleSet.php                Immutable, versioned (rul_ IDs)
│   │   ├── RuleRepository.php         svmp_rules (all versions kept)
│   │   ├── RuleResolver.php           Pure: product → relationship override → destination defaults → network defaults;
│   │   │                              exclusions win at the same level; returns value + provenance (Inherited | Overridden | Locked)
│   │   ├── PayloadFilter.php          Pure: omits every excluded key (absent never means empty); used for realtime, full snapshot,
│   │   │                              link, verify and reconcile payloads (CS §16, SMF §5.2)
│   │   ├── FieldApplicability.php     Fields per product type and implemented adapter (CS §16)
│   │   ├── FieldMapping.php           Meta key renames, term / tax-class / shipping-class maps per destination
│   │   ├── PriceRule.php              Sync on/off, multiplier, rounding, currency guard
│   │   ├── RuleEngine.php             Pure: (event, destination, rule-set version) → decision (eligible, excluded{rule_id}, filters);
│   │   │                              delegates field decisions to RuleResolver
│   │   ├── FieldOwnership.php         Who may write a field: the source (one_way), or the source plus incoming_fields (two_way) (CS §15)
│   │   ├── Exclusion.php              Exclusions at product, relationship-override, destination-default and network-default levels;
│   │   │                              exclusions win at the same level (CS §16)
│   │   ├── Conditions/                Category, Tag, Brand, Type, SkuPattern, Status, Price, StockStatus, Meta (allow-list)
│   │   ├── DeletionPolicy.php         enum: draft (default), trash, delete, ask, unlink (BR-050)
│   │   ├── InventoryModel.php         enum: shared (default), source_authoritative, independent
│   │   └── TypeSupport.php            Unsupported product types excluded up front with a reason (CS §5.3 rule 6)
│   ├── Router/                        [M09]
│   │   ├── DestinationResolver.php    Destinations = active relationships from the source (CS §15) + exclusions; never the emitting site
│   │   └── ImpactPreview.php          "This rule affects N products on M websites"
│   ├── Dispatcher/                    [M10]
│   │   ├── LaneDispatcher.php         Executes the plan from Lanes\LaneScheduler: parallel sends (Requests multi), single apply or
│   │   │                              apply-batch; called by the worker and by svmp_dispatch_lane (group svmp-lane-{site_id})
│   │   ├── OrderingGuard.php          Ordering key = parent GPID across priority classes; never N+1 while N processing (CS §6.3)
│   │   ├── Supersede.php              Newer realtime version marks the pending bulk item skipped_stale (CS §18.3)
│   │   ├── Reaper.php                 processing > 5 min → pending (CS §6.4); invoked by Lanes\Watchdog
│   │   ├── CircuitBreaker.php         5 temporary failures / 10 min → held; probe every 2 min (svmp_lane_probe)
│   │   ├── ApplyPhases.php            fields phase, then media phase; partial handling (CS §6.5)
│   │   ├── DeliveryRepository.php     svmp_deliveries (incl. job_id, priority 0/5/9; CS §17.1)
│   │   ├── AttemptRepository.php      svmp_attempts
│   │   ├── DeliveryStatus.php         enum of the 13 statuses with is_final() (CS §6.1)
│   │   └── RetryPolicy.php            Manual retry resets attempts, same IDs; blocked for E3401
│   ├── Lanes/                         CS §18 (BPP §6, §7)
│   │   ├── LaneRepository.php         svmp_lanes: lease, concurrency, batch_size, rpm_limit, latency_p95_ms, error_rate, backoff_until
│   │   ├── LaneScheduler.php          Pure slot planner: realtime may use all C slots; bulk + media ≤ max(1, C-1); ≥ 1 slot reserved
│   │   │                              for waiting realtime; realtime first in each slot; round-robin across lanes; global cap 8
│   │   ├── PriorityClass.php          enum: Realtime 0, Bulk 5, Reconcile 9
│   │   ├── Capacity/
│   │   │   ├── AimdController.php     Pure: +5 batch then +1 concurrency after 5 healthy batches; halve on 429/503/timeout/p95 > 10 s
│   │   │   │                          or load hint; honours Retry-After; emits E1007 on slow-down
│   │   │   ├── LoadHintParser.php     X-Svmp-Load: q, t, m (+ optional l); malformed → ignored
│   │   │   ├── TokenBucket.php        Per-destination rpm_limit (default 120/min)
│   │   │   ├── Presets.php            Shared 10/1/30, Managed 25/2/120, VPS 50/4/300, Custom
│   │   │   └── Windows.php            Maintenance / quiet hours: bulk paused, realtime continues
│   │   ├── Leases/LeaseManager.php    lease_owner / lease_until on lanes and jobs; 2 min, renewed per batch; DbClock; lock_token guard
│   │   └── Watchdog.php               Every minute (svmp_lane_watchdog) and on Hub admin REST calls / heartbeat intake: stalled jobs,
│   │                                  re-queue, Reaper (CS §18.2)
│   ├── Jobs/                          CS §17, §19 (BPP §4, §5, §10)
│   │   ├── Job.php                    Readonly value object (job_ ID, type, source_site, filter, state, phase, priority_class, lease…)
│   │   ├── JobType.php                enum: initial_sync, resync, reconcile, apply_rules
│   │   ├── JobState.php               enum: queued, running, paused, retrying, completed, completed_with_errors, failed, cancelled,
│   │   │                              stalled; transition table; is_final()
│   │   ├── PauseReason.php            enum: admin, backpressure, maintenance_window, circuit_open, hub_storage, source_unreachable
│   │   ├── JobRepository.php          svmp_jobs
│   │   ├── JobTargetRepository.php    svmp_job_targets (per-destination counters, checkpoint, state)
│   │   ├── JobRunner.php              Advances one job step per worker iteration under a lease; never driven by a browser request
│   │   ├── JobControls.php            Pause, resume, cancel, restart from checkpoint, restart from scratch, resume failed (E5005)
│   │   ├── DryRun.php                 Counts, skip reasons, time estimate from a sample batch, Hub storage and destination disk estimates
│   │   ├── Phases/
│   │   │   ├── JobPhase.php           Interface: start(), step(budget), is_done(), checkpoint()
│   │   │   ├── DiscoverPhase.php      Keyset pages of 500 from the source (no OFFSET); discovered / eligible / skipped_by_reason
│   │   │   ├── LinkPhase.php          SKU/GTIN matching in pages of 500; ambiguous → Needs review (uses Reconciler\InitialLinker)
│   │   │   ├── TransferPhase.php      Export batches (25 / ≤ 200 objects) → bulk deliveries; single-item chunked batches for huge parents [P]
│   │   │   ├── MediaPhase.php         Separate phase, lower slot share; fields never wait for images
│   │   │   ├── CatchUpPhase.php       Waits for realtime deliveries that superseded bulk items; counts skipped_stale
│   │   │   └── VerifyPhase.php        Keyset digest comparison; re-queue once; report remaining differences
│   │   ├── Checkpoints.php            Commit-then-advance; ≤ 1 batch rework after a crash
│   │   ├── Counters.php               Per-batch counter buffer, flushed in the same transaction as delivery status changes;
│   │   │                              recount() for `wp svmp jobs recount` (never COUNT(*) on the progress path)
│   │   ├── Samples.php                svmp_job_samples: one row per job per minute (succeeded, failed, processing)
│   │   └── ProgressCalculator.php     Pure: percent (skipped not in denominator), rate (last 5 samples), avg_item_ms, ETA rules
│   │                                  (≥ 5 samples, ≥ 1 %, CV < 0.5, else "Calculating…"), ETag value
│   ├── Conflicts/                     [M15]
│   │   ├── ConflictDetector.php       Same GPID + field, different emitting sites, window, base_version; only two_way incoming_fields
│   │   │                              and stock.set can conflict (CS §8)
│   │   ├── ConflictPolicy.php         enum: source_wins, master_wins, latest_wins, manual
│   │   ├── ConflictRepository.php     svmp_conflicts (cfl_ IDs, 180-day retention)
│   │   └── ConflictResolver.php       Sends the chosen value to the source as a resolve apply; source emits v+1
│   ├── Reconciler/                    [M16]
│   │   ├── Reconciler.php             svmp_reconcile: nightly and on demand; pages GET /node/digest; large scopes run as a reconcile job
│   │   ├── DigestComparer.php         Pure: version/hash/stock/stock_seq mismatches → reconcile deliveries or stock reconcile
│   │   └── InitialLinker.php          SKU linking within type; variations within linked parent; dry run; Needs review
│   ├── Metrics/                       [M18]
│   │   ├── MetricsCollector.php       Counters on status transitions
│   │   ├── HourlyRollup.php           svmp_metrics_hourly
│   │   └── MetricsRepository.php
│   └── Notifications/                 CS §13
│       ├── NotificationDispatcher.php svmp_send_notification; throttle 1 per event type per site per hour
│       ├── EmailChannel.php           wp_mail
│       └── WebhookChannel.php         Signed outbound webhooks (Slack, Teams, generic)
│
├── Node/
│   ├── Applier/                       [M11]
│   │   ├── Applier.php                Inbox → validate → map with refs/target_local_id → adapter → result (CS §6.5)
│   │   ├── ApplyContext.php           Implements Contracts\ApplyContext: request-scoped flag; run(callable), is_active() (CS §5.3 rule 4a)
│   │   ├── InboxRepository.php        svmp_inbox; in-progress duplicate → 503 E1006
│   │   ├── BatchApplier.php           apply-batch: per-item inbox check, apply and result; idempotent per item
│   │   ├── ApplyBudget.php            Time budget (20 s) and memory budget (75 % of memory_limit) → incomplete:true, E1008 (CS §18.4)
│   │   ├── BatchEfficiency.php        wp_defer_term_counting + one recount; variable sync once per parent; wp_cache_flush_runtime()
│   │   │                              between items; transients once per product (CS §18.5)
│   │   ├── PresentKeysOnly.php        Calls setters only for keys present in the payload; never defaults missing keys (CS §16)
│   │   ├── LoadHintEmitter.php        X-Svmp-Load: q=<inbox depth>; t=<apply ms>; m=<memory %>[; l=<loadavg>]
│   │   ├── StockApplier.php           wc_update_product_stock + inbox insert in one transaction; rebase sets on stock_seq; E3401
│   │   ├── LocalMapRepository.php     svmp_local_map (gpid, local_id, kind) for digests and reconciliation
│   │   └── ApplyResult.php            applied | skipped_stale | skipped_excluded | failed (+ partial for media)
│   ├── Adapters/                      [M11a]
│   │   ├── AdapterRegistry.php        Filter svmp_product_type_adapters
│   │   ├── SimpleAdapter.php          ├── VariableAdapter.php          ├── VariationAdapter.php
│   │   ├── GroupedAdapter.php         └── ExternalAdapter.php
│   ├── Media/                         [M12]
│   │   ├── MediaImporter.php          wp_safe_remote_get, 30 s, no redirects, DNS-pinned; media_handle_sideload
│   │   ├── HostGuard.php              source_media_hosts only; HTTPS; private ranges blocked (CS §6.5, §9.6)
│   │   ├── FileValidator.php          wp_check_filetype_and_ext allow-list, 10 MB
│   │   └── MediaDeduplicator.php      _svmp_sha256
│   ├── Terms/                         [M13]
│   │   ├── TermMapper.php             gt_ ↔ local term, hierarchy, product_brand
│   │   └── AttributeMapper.php        ga_ attribute taxonomies; local attributes inline
│   ├── Pairing/
│   │   ├── PairingCode.php            128-bit, 15-min TTL, single use; stores hash(code) + encrypted ephemeral X25519 key
│   │   └── KeyAgreement.php           X25519 + HKDF-SHA256 bound to both site_ids (CS §9.1)
│   ├── Heartbeat/HeartbeatSender.php  svmp_heartbeat every 60 s
│   ├── Digest/DigestBuilder.php       Keyset page-wise gpid, version, hash, stock, stock_seq
│   └── Export/                        Source side of jobs (CS §17.3)
│       ├── DiscoverScanner.php        WHERE ID > :cursor ORDER BY ID LIMIT 500, ID-only reads; filter evaluation
│       ├── ExportCursorRepository.php svmp_export_cursors (checkpoint per job and phase)
│       └── BatchExporter.php          Snapshot batches for Transfer (25 products / ≤ 200 objects)
│
├── Identity/                          [M14]
│   ├── IdentityMap.php                Hub: svmp_map; assigns GPID/GVID/GMID/GTID/GAID
│   ├── TermMapRepository.php          Hub: svmp_term_map
│   ├── ProductSyncMeta.php            Node: typed _svmp_* access through WC_Product::get_meta / update_meta_data
│   └── CloneGuard.php                 Install fingerprint (install ID + home_url hash); "Suspected copy"; E2008 (CS §9.5)
│
├── Security/
│   ├── Signer/
│   │   ├── CanonicalRequest.php       METHOD \n REST_ROUTE \n canonical_query \n timestamp \n nonce \n hex(sha256(body))
│   │   ├── RequestSigner.php          ├── SignatureVerifier.php (hash_equals, ±300 s, key ID, site status)
│   │   ├── ResponseSigner.php         X-Svmp-Response-Signature over request nonce + status + sha256(body)
│   │   └── NonceStore.php             wp_cache_add fast path; svmp_nonces authority; 900 s (CS §9.3)
│   ├── Secrets/
│   │   ├── KeyProvider.php            SVMP_ENCRYPTION_KEY (required on the Hub); salt-derived fallback on Nodes with warning
│   │   ├── KeyCheck.php               Key check value; mismatch → "Re-pair required" E2009 (CS §9.4)
│   │   ├── SecretBox.php              sodium_crypto_secretbox (sodium_compat fallback)
│   │   ├── SecretRepository.php       Per-site secrets and key IDs
│   │   └── KeyRotation.php            Either side; 10-minute grace
│   ├── Capabilities/
│   │   ├── Capability.php             svmp_view, svmp_operate, svmp_resolve_conflicts, svmp_manage_rules, svmp_manage_connections, svmp_view_audit
│   │   ├── CapabilityInstaller.php    Activation; filter svmp_capabilities_map; removal on uninstall
│   │   └── RoutePermissions.php       Route → capability map used by every permission_callback
│   └── Privacy/
│       ├── PolicyText.php             wp_add_privacy_policy_content
│       └── AuditExporterEraser.php    Personal data exporter and eraser for audit rows
│
├── Logging/                           [M19, M20]
│   ├── Logger.php                     svmp_node_log on Nodes; attempts/events on the Hub; optional wc_get_logger mirror
│   ├── Redactor.php                   Authorization, X-Svmp-Signature, X-Svmp-Response-Signature, cookies, secrets
│   ├── AuditLogger.php                svmp_audit_log on the Hub; local audit on Nodes in svmp_node_log, category 'audit', 365 days (CS §9.6)
│   └── ErrorCode.php                  Catalogue of SVMP-E#### with kind, admin message, recommended action
│
├── Admin/                             [M21, M21a, M23]
│   ├── Pages/
│   │   ├── AdminMenu.php              WooCommerce → Product Sync via wc_admin_register_page() (CS §1)
│   │   ├── AppAssets.php              Enqueue build/index.js with index.asset.php; wp_set_script_translations
│   │   └── BootData.php               Inline JSON: role, site_id, capabilities, settings (never secrets)
│   ├── ProductIntegration/            CS §14
│   │   ├── ProductListColumn.php      "Product Sync" column (prefetched per page, no per-row queries)
│   │   ├── StatusFilter.php           Sync-status filter dropdown on the products list
│   │   ├── RowActions.php             Resync, Sync details
│   │   ├── BulkActions.php            Resync now, Don't sync, Sync again
│   │   ├── SyncMetaBox.php            Side meta box
│   │   ├── ProductDataTab.php         "Product Sync" data tab
│   │   ├── SourceFieldLock.php        Read-only rendering, with a note, of source-controlled fields on copies
│   │   └── VariationStatusLine.php    woocommerce_product_after_variable_attributes
│   ├── AdminBarStatus.php             Connection-status admin bar item
│   ├── Notices/NoticeManager.php      Dismissible, capability-gated notices
│   ├── SiteHealth/SiteHealthTests.php, DebugInfo.php
│   └── StatusTools.php                WooCommerce → Status → Tools entries
│
├── Cli/                               [M22] (final list in the operations doc)
│   ├── Command.php                    `wp svmp` root
│   ├── StatusCommand.php              wp svmp status
│   ├── QueueCommand.php               wp svmp queue list [--status=]; wp svmp retry <delivery_id>; wp svmp replay --site=
│   ├── LaneCommand.php                wp svmp lane pause|resume <site_id>
│   ├── OutboxCommand.php              wp svmp outbox flush
│   ├── ReconcileCommand.php           wp svmp reconcile --site= [--product=]
│   ├── PairCommand.php                wp svmp pair
│   ├── WorkerCommand.php              wp svmp worker [--max-runtime=55|300] [--memory-limit=256M]: cron-loop or daemon mode; runner
│   │                                  heartbeat; watchdog; lane scheduling; job steps; due AS actions in svmp* groups; SIGTERM-graceful
│   │                                  where pcntl exists (CS §18.1, BPP §3.4)
│   ├── JobsCommand.php                wp svmp jobs list|start|pause|resume|cancel|restart|recount
│   ├── LinkCommand.php                wp svmp link --by=sku --dry-run   [P, addition to SA M22]
│   └── DoctorCommand.php              wp svmp doctor (Site Health checks + clock skew to Hub)   [P, addition]
│
└── Db/
    ├── Schema/
    │   ├── Schema.php                 dbDelta runner; svmp_db_version
    │   ├── HubTables.php              svmp_sites, svmp_events, svmp_deliveries, svmp_attempts, svmp_map, svmp_term_map, svmp_rules,
    │   │                              svmp_conflicts, svmp_audit_log, svmp_metrics_hourly, svmp_nonces, svmp_rate_limits;
    │   │                              v1.2: svmp_relationships, svmp_product_state, svmp_jobs, svmp_job_targets, svmp_job_samples,
    │   │                              svmp_lanes
    │   └── NodeTables.php             svmp_outbox, svmp_inbox, svmp_local_map, svmp_node_log, svmp_nonces, svmp_pairing;
    │                                  v1.2: svmp_export_cursors
    └── Migrations/
        ├── Migrator.php               Ordered, idempotent, locked, resumable (svmp_run_migration for large data)
        ├── Migration.php              Interface: id(), up(), is_batched()
        └── Versions/M0001Initial.php …
```

Repositories live inside the module that owns the table. Only `Db\Schema` knows the DDL; the column definitions are in `data-model.md`.

### 2.2 `assets/src/` React app [P]

Screen IDs match `docs/design/ui-concept.md` §3. Screens added in v1.2 map to the Round 3 artboards in `docs/design/mockups/` (file name in brackets); their S-numbers are assigned when ui-concept is aligned in Phase 2.

```
assets/src/
├── index.tsx                          Entry: registers the wc-admin page(s), mounts <App/>
├── app/
│   ├── App.tsx                        Role-aware shell (Hub console vs website plugin navigation)
│   ├── routes.ts                      Route table; deep links via ?page=wc-admin&path=/svmp/…
│   └── ErrorBoundary.tsx
├── screens/
│   ├── hub/
│   │   ├── Dashboard/                 S01 (Main.dc.html)
│   │   ├── Products/                  S02 all, S09 primary, S10 synced (one screen with preset filters)
│   │   ├── SyncMonitor/               S03 (Monitor.dc.html)
│   │   ├── FailedSyncs/               S04 (Failures.dc.html; "Failed" = retry_scheduled + needs_admin, CS §6.1)
│   │   ├── ProductDetail/             S05 + S06 (ProductDetail.dc.html: relationship, field comparison, variations, conflict tab)
│   │   ├── Websites/                  S07, with ConnectionWizard (S16) (Websites.dc.html)
│   │   ├── SetupWizard/               New (SetupWizard.dc.html): source, destinations, mode, rules preview, preset, dry run with
│   │   │                              estimates and runner check, start → JobDetail
│   │   ├── Jobs/                      New (Jobs.dc.html): active and history; state glyph + label + last change; actions by capability
│   │   ├── JobDetail/                 New (JobDetail.dc.html): initial sync dashboard: phase stepper, per-destination counters,
│   │   │                              rate chart + table, ETA / "Calculating…", pause reason, errors, "Updated N s ago from server"
│   │   ├── Performance/               New (Performance.dc.html): presets, caps, windows, live AIMD state per destination
│   │   ├── Relationships/             New (Relationships.dc.html): one-way / two-way, incoming_fields, local_edit_policy,
│   │   │                              per-store rules with provenance labels, overwrite warnings, "Apply to existing copies"
│   │   ├── Health/                    New (Health.dc.html): destination health: lane, circuit, p95, error rate, backoff, load hint, runner
│   │   ├── Reconciliation/            New (Reconcile.dc.html): scope, findings per field, repair as a reconcile job
│   │   ├── WebsiteDetail/             S08
│   │   ├── LinkReview/                "Needs review" queue for initial linking
│   │   ├── Logs/                      S12
│   │   ├── Audit/                     Audit log (svmp_view_audit)
│   │   ├── RetryManagement/           S13
│   │   ├── Conflicts/                 S14
│   │   ├── Rules/                     S15 (Rules.dc.html: network default rules)
│   │   ├── Diagnostics/               S17
│   │   ├── Settings/                  S18
│   │   ├── Notifications/             S19 (channels, recipients, throttling)
│   │   └── Permissions/               S20 (read-only view of capability holders in v1 [P])
│   └── node/
│       ├── ThisSite/                  This website dashboard
│       ├── SentProducts/              Primary products (sent from here)
│       ├── ReceivedProducts/          Synced products (received here), incl. Drift and Modified copy filters
│       ├── ActivityLog/               S11 (incoming and outgoing)
│       └── Connection/                Pairing code, Hub URL, "Suspected copy" / "Re-pair required" states
├── components/
│   ├── StatusBadge.tsx                Glyph + text + colour; never colour alone
│   ├── SourceTag.tsx                  "★ Source" / "Copy" / "Detached"
│   ├── KpiCard.tsx  KpiRow.tsx
│   ├── charts/ActivityChart.tsx  ChartTableFallback.tsx  palette.ts
│   ├── DataTable/                     Sorting, column chooser, row selection, server pagination, internal scroll
│   ├── FilterBar/  FilterChips.tsx  SavedFilters.tsx
│   ├── BulkActionBar.tsx
│   ├── ConfirmDialog.tsx              Wraps @wordpress/components Modal; returns focus
│   ├── EmptyState.tsx  ErrorState.tsx  LoadingSkeleton.tsx
│   ├── FieldDiff.tsx                  Source vs copy comparison
│   ├── Timeline.tsx                   Distribution and attempt history
│   ├── LaneHealthStrip.tsx
│   ├── RuleBuilder/                   Condition rows, action, target sites, impact preview
│   ├── Redacted.tsx                   Diagnostic blocks with a copy button
│   ├── LiveFeed.tsx                   aria-live="polite", pause control
│   ├── jobs/JobStateBadge.tsx         Nine job states (CS §17.2): glyph + label + last change time; pause reason
│   ├── jobs/PhaseStepper.tsx          Discover → Link → Fields → Media → Catch-up → Verify
│   ├── jobs/CounterGrid.tsx           Per-destination counters from svmp_job_targets; skipped by reason
│   ├── jobs/RateChart.tsx             Samples chart with ChartTableFallback
│   ├── jobs/EtaLabel.tsx              Server-computed ETA or "Calculating…"; never interpolated client-side
│   ├── UpdatedAgo.tsx                 "Updated N s ago from server" from the response's updated_at
│   ├── ProvenanceBadge.tsx            Inherited (global) / Overridden for this destination / Locked by product setting
│   ├── OverwriteWarningDialog.tsx     Counts of copies affected before saving a mode or rule change
│   └── CapacityMeter.tsx              Current vs max batch/concurrency, backoff_until, last load hint
├── data/                              @wordpress/data stores, one per domain
│   ├── index.ts                       Registers all stores
│   ├── sites/ 'svmp/sites'   deliveries/ 'svmp/deliveries'   events/ 'svmp/events'   products/ 'svmp/products'
│   ├── rules/ 'svmp/rules' (draft vs saved rule set, dirty flag)   conflicts/ 'svmp/conflicts'
│   ├── metrics/ 'svmp/metrics'   logs/ 'svmp/logs'   audit/ 'svmp/audit'   notifications/ 'svmp/notifications'
│   ├── jobs/ 'svmp/jobs' (active list + per-job progress, ETag per resource)   relationships/ 'svmp/relationships'
│   ├── lanes/ 'svmp/lanes' (performance controls and destination health)   setup/ 'svmp/setup' (wizard draft, dry run)
│   ├── settings/ 'svmp/settings'   session/ 'svmp/session' (boot data, capabilities, role)
│   └── each store: actions.ts, reducer.ts, selectors.ts, resolvers.ts, thunks.ts, types.ts
├── api/
│   ├── client.ts                      apiFetch wrappers, path builders, error → ErrorCode mapping
│   └── polling.ts                     CS §19: 5 s while visible and a job runs, 30 s idle, stopped while document.hidden
│                                      (Page Visibility API); sends If-None-Match, keeps data on 304; one request for all active jobs;
│                                      never uses WordPress Heartbeat
├── hooks/                             useCapability, usePolling, useUrlState
├── i18n/                              Shared status labels and error messages
└── styles/                            SCSS; tokens mapped to --wp-admin-theme-color (CS §14)
```

### 2.3 `tests/`

```
tests/
├── bootstrap/                         unit.php (no WP), integration.php (WP test suite + WooCommerce)
├── unit/                              Mirrors src/: Backoff, RuleEngine, CanonicalRequest, KeyAgreement, DigestComparer,
│                                      ConflictDetector, stock rebase, Ulid, ErrorClassifier, DeliveryStatus
├── integration/                       WP + WC: CRUD apply, listeners, REST routes, dbDelta, migrations, capabilities
├── contract/                          REST request/response and signing vectors (request and response)
│   └── fixtures/                      envelope-*.json, signature-vectors.json, response-signature-vectors.json
├── js/                                Jest: stores and components (@testing-library/react)
├── e2e/
│   ├── single-site/                   wp-env: product screens, admin app, a11y (axe)
│   └── network/                       Docker Compose Hub + 3 Nodes: distributed scenarios, fault injection
├── perf/                              Performance test plan harness (PTP §3): k6 scenarios (storefront TTFB, admin polling),
│                                      dataset normalize scripts and snapshot manifests (D-1k … D-100kV), Toxiproxy fault schedules,
│                                      result records → docs/testing/results/
└── helpers/                           Product factories (on WooCommerce test helpers), FakeHub, FakeNode (incl. load-hint and
                                       429/503 profiles), FrozenClock, WorkerHarness (in-process worker iterations with expired leases)
```

Details are in [`docs/testing/test-strategy.md`](../testing/test-strategy.md).

---

## 3. Bootstrap sequence

### 3.1 Main file header [V for field names; values P]

```php
<?php
/**
 * Plugin Name:          Svmpforge Product Sync for WooCommerce
 * Description:          Synchronise products across a network of WooCommerce websites.
 * Version:              0.1.0
 * Requires at least:    6.9
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               Svmpforge
 * License:              GPL-2.0-or-later
 * Text Domain:          svmpforge-product-sync
 * Domain Path:          /languages
 * WC requires at least: 10.8
 * WC tested up to:      11.x.y   (a concrete version at each release)
 */
```

- `Requires Plugins` takes a comma-separated list of WordPress.org slugs and is available since WP 6.5. WordPress then blocks activation until WooCommerce is active, and blocks WooCommerce's deactivation while we are active [V]. A runtime check is still needed (§3.2), because WooCommerce can disappear without being deactivated: a deleted folder, `--skip-plugins`, or a failed update.
- WooCommerce reads `WC requires at least` and `WC tested up to` for its compatibility warnings [V]. The values follow CS §3 (WC 10.8 minimum, which itself requires WP 6.9). `Requires at least` tracks "WooCommerce's minimum at release, at least 6.9" (CS §3).
- If distribution goes through WordPress.org (D-01), no `Update URI` header is set. For private distribution, `Update URI` points at the private update channel [K].

### 3.2 Load order [P]

| Step | When | What |
|---|---|---|
| 1 | File include | `defined( 'ABSPATH' ) \|\| exit;`. Define `SVMP_VERSION`, `SVMP_PLUGIN_FILE`, `SVMP_PLUGIN_DIR`, `SVMP_PLUGIN_URL`. PHP version guard in syntax that parses on old PHP; below 8.1 it shows an admin notice and stops (CS §3). Require `vendor/autoload.php`, with an admin notice instead of a fatal error if it is missing. |
| 2 | File include | `register_activation_hook()`, `register_deactivation_hook()`. These must be called at file scope with the main file. |
| 3 | `before_woocommerce_init` | `FeatureCompatibility::declare()` (§3.3). |
| 4 | `plugins_loaded`, priority **20** (HF §1.1) | `Plugin::boot()`. Check `class_exists( 'WooCommerce' )` and `Requirements::check()` (WC version, sodium or sodium_compat, PHP). On failure, register only the admin notice ("Product Sync needs WooCommerce X.Y or later and is inactive") and return. `SVMP_DISABLE` also stops here. |
| 5 | `plugins_loaded` (same call) | Build the container and bind every module's services. Then call `register()` on each module whose `is_enabled_for( $role )` is true: Core, Security, Logging, Rest and Admin always; Detection, Outbox and Node\* for `node`/`hub_node`; Hub\* for `hub`/`hub_node`. `Unconfigured` enables only Admin (setup screen) and the Node pairing routes. Storefront requests on a Node enable only detection, ApplyContext and the outbox writer (SA §5.4). Run pending migrations under the maintenance lock (HF §1.1). |
| 6 | `init` | `load_plugin_textdomain()` for non-WordPress.org distribution. No translated string is produced before `init`: since WP 6.7, loading a text domain too early triggers a `_load_textdomain_just_in_time` notice [K]. `register_post_meta()` for `_svmp_*` with `show_in_rest => false` (HF §1.1). |
| 7 | `rest_api_init` | `RestRegistrar` registers routes for the enabled roles. |
| 8 | `admin_menu` (priority 60) / `admin_enqueue_scripts` | `AdminMenu` registers the wc-admin page; `AppAssets` enqueues only on our pages. |
| 9 | `action_scheduler_init` [K] | Ensure the recurring actions exist: `svmp_heartbeat` (Node, 60 s), `svmp_cleanup` (both, daily), `svmp_reconcile` (Hub, nightly), `svmp_lane_watchdog` (Hub, 1 min; covers lanes **and** jobs, CS §18.2) (HF §1.1), the per-minute job sampler (Hub, only while a job is active) and the 5-minute collecting sweep (Node). Each is created with `as_schedule_recurring_action()` and guarded by `as_has_scheduled_action()`. These actions are a safety net: on the Hub, `wp svmp worker` (cron loop or daemon) is the required runner and also executes due `svmp*` actions (CS §18.1). |
| 10 | Hub admin REST requests and heartbeat intake | Call `Lanes\Watchdog::maybe_run()` (rate-limited to once per minute across requests) so stalled work is detected even if Action Scheduler is not running (CS §18.2). No other processing runs in browser-originated requests. |

### 3.3 WooCommerce feature declarations [V]

```php
add_action( 'before_woocommerce_init', static function (): void {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SVMP_PLUGIN_FILE, true );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SVMP_PLUGIN_FILE, true );
    }
} );
```

This goes in the main file, following WooCommerce's HPOS recipe book. Without the declaration WooCommerce treats the plugin as "uncertain", which counts as incompatible for HPOS [V]. Orders and order items are read only through WC APIs (`wc_get_order()`, `$order->get_items()`), never through `posts`/`postmeta` (CS §3).

### 3.4 Activation (`Activator`) [P]

1. Refuse **network activation** on multisite with a clear `wp_die()` message, because network activation is not supported in v1 (CS §3). Per-site activation is allowed.
2. Run `Requirements::check()`. If PHP is below 8.1 or WooCommerce is missing or too old, refuse with a notice that names the required version (CS §3).
3. Create Node tables with `dbDelta`. Hub tables are created when the Hub role is chosen, so pure Nodes stay lean. Set `svmp_db_version`. Do **not** schedule recurring actions here (HF §1.1).
4. Add capabilities to `administrator` and `shop_manager` (CS §9.6 table) through `CapabilityInstaller` (filter `svmp_capabilities_map`).
5. Generate the install ID used by clone detection (CS §9.5).
6. Set a short-lived option that redirects the first admin page load to the setup screen (role choice). No HTTP calls during activation.
7. Choosing the Hub role requires `SVMP_ENCRYPTION_KEY` to be defined (CS §9.4). Without it the setup screen explains how to add it and does not continue.

### 3.5 Deactivation (`Deactivator`)

- Unschedule every `svmp_*` action (group `svmp` and every `svmp-lane-*` group).
- Heartbeats stop. The Hub keeps sending until probes fail, then the circuit holds the lane (CS §7). That is the intended behaviour.
- Keep all data, secrets and capabilities. Reactivation resumes, and the outbox is intact.

### 3.6 Uninstall (`uninstall.php`)

- Guarded by `defined( 'WP_UNINSTALL_PLUGIN' )`.
- Data is removed **only** when the option `svmp_delete_data_on_uninstall` is true (default false, HF §1.1). Otherwise only scheduled actions are removed.
- When the option is on, uninstall:
  - drops all `svmp_*` tables
  - deletes `svmp_*` options and transients
  - removes our capabilities from all roles
  - removes `_svmp_*` product, attachment and term meta
- **Exception to the CRUD rule:** loading 50,000 products through CRUD just to delete meta is too slow for uninstall. Uninstall uses the WordPress API `delete_post_meta_by_key()` / `delete_metadata()` for `_svmp_*` keys. This is the only place product meta is touched outside WC CRUD, and the code says so.
- Multisite: runs per site where the plugin was active (`get_sites()` loop with `switch_to_blog()`).

---

## 4. Dependency injection [P]

A small container in `Core\Container` (target: under 150 lines, no reflection autowiring):

```php
$c->set( RuleEngine::class, fn( Container $c ) => new Hub\Rules\RuleEngine( $c->get( Clock::class ) ) );
$c->get( RuleEngine::class ); // shared instance by default; factory() returns a new instance each time
```

- **Modules** implement `Contracts\Module` (SA §5.3): `is_enabled_for( Role $role ): bool` and `register(): void`. `register()` adds hooks and does no work. Each module also binds its services in a static `services( Container )` method [P]. Every service can therefore be resolved, for example lazily by an Action Scheduler callback (SA §5.4), but hooks are added only for enabled modules.
- Constructor injection only. Domain classes never call the container. Only `Plugin`, the modules and WordPress callback adapters touch it.
- Every boundary that tests replace has an interface: `Clock`, `TransportClient`, `Scheduler`, repositories, `KeyProvider`.
- **Hook callbacks use `[ $object, 'method' ]` arrays**, not closures or first-class callables, so third parties can `remove_action()` them. The objects are reachable through `svmp()->get( Class::class )` for that purpose (documented, read-only).
- No PSR-11 package in v1, which avoids a shared Composer dependency that could clash with other plugins. The interface follows the PSR-11 shape so it can be adopted later.

**Composer runtime dependencies:** v1 aims for **zero** runtime packages. ULIDs, HKDF (`hash_hkdf()`), X25519 (`sodium_crypto_scalarmult`), schema validation (`rest_validate_value_from_schema()` [K]) and HTTP are covered by PHP or WordPress. If a runtime package is ever needed, it is prefixed with **Strauss** into `vendor-prefixed/` (CS §1) [V for Strauss's purpose and setup].

---

## 5. PHP coding standards and conventions

### 5.1 Standards

| Rule | Decision |
|---|---|
| Style | WordPress Coding Standards 3.x via PHPCS, installed per project with Composer. Since WPCS 3.0 that is the only supported install method [V]. Rulesets: `WordPress-Extra`, `WordPress-Docs`, `WooCommerce-Core` from `woocommerce/woocommerce-sniffs` [V], and `PHPCompatibilityWP` with `testVersion 8.1-` [K]. |
| PSR-4 exception | Exclude `WordPress.Files.FileName` for `src/`, so files use PSR-4 names instead of `class-*.php`. Class names are StudlyCaps (CS §1). Methods and properties stay `snake_case`, as WPCS expects. |
| `strict_types` | **Yes, in every file under `src/`** [P]. It catches type bugs in the sync engine, where silent coercion is dangerous (prices, quantities, versions, sequence numbers). Rule that makes this safe with WordPress: **hook callbacks accept loose input** (`int\|string $product_id`, `mixed $value`) and cast explicitly, because WordPress passes numeric strings in many hooks. The main file, `uninstall.php` and `templates/` do not declare strict types. |
| PHP 8.1 features | **Allowed:** enums (statuses, policies, roles), readonly properties, constructor promotion, `match`, nullsafe `?->`, `never`, `new` in initialisers, union types, and first-class callables inside our own code (not for hooks). **Not allowed:** anything from 8.2 or later (readonly classes, DNF types, standalone `true`/`null`/`false` types, constants in traits), because the minimum is 8.1 (CS §3). **Named arguments:** only when calling our own code. Never with WordPress or WooCommerce functions, whose parameter names are not covered by backward compatibility [K]. |
| Prefixes | Namespace `Svmpforge\ProductSync\…`. Global symbols (functions, constants, options, transients, hooks, Action Scheduler hooks, meta and tables) use `svmp_` / `SVMP_` / `_svmp_` (CS §1). The only global function is `svmp()`. |
| Docblocks | Every public method has one. Public hooks and filters carry `@since`; `@throws` is added where relevant. |

### 5.2 Hook naming

| Kind | Pattern | Examples (from HF) |
|---|---|---|
| Actions we fire | `svmp_{object}_{past_tense}` for "after" events, `svmp_before_{verb}` for pre-events (HF §2.1) | `svmp_event_recorded`, `svmp_event_received`, `svmp_delivery_status_changed`, `svmp_before_apply`, `svmp_after_apply`, `svmp_conflict_resolved` |
| Filters | `svmp_{noun}` | `svmp_sync_eligible_fields`, `svmp_product_snapshot`, `svmp_product_type_adapters`, `svmp_media_allowed_mimes`, `svmp_media_max_bytes`, `svmp_capabilities_map` |
| Action Scheduler hooks | group `svmp`; lanes in group `svmp-lane-{site_id}` (CS §6.3) | `svmp_push_outbox`, `svmp_emit_product`, `svmp_apply_media`, `svmp_heartbeat`, `svmp_dispatch_lane`, `svmp_lane_probe`, `svmp_lane_watchdog`, `svmp_reconcile`, `svmp_bulk_action`, `svmp_send_notification`, `svmp_cleanup`. Proposed here as additions: `svmp_sweep_collecting`, `svmp_rollup_metrics`, `svmp_run_migration`, `svmp_run_job` (kick a job step when no worker is running), `svmp_sample_jobs` [P] |

`hooks-and-filters.md` is the authoritative hook list; this table only fixes the naming pattern. Public hooks are treated as API: renaming one requires a deprecation cycle with `do_action_deprecated()` / `apply_filters_deprecated()` (HF §2.1).

### 5.3 Data access rules

1. **Products, variations and their meta go only through WooCommerce CRUD:** `wc_get_product()`, `WC_Product_*` setters, `$product->update_meta_data()`, `$product->save()`. Never `update_post_meta()`, `get_post_meta()` or SQL on `posts`/`postmeta` for products. This keeps lookup tables, caches and hooks correct, and survives future storage changes. The one exception is uninstall (§3.6). Nodes never scan meta by value on the hot path; they use `refs`/`target_local_id` from the Hub and `svmp_local_map` (CS §4).
2. **Inbound writes** run inside `ApplyContext::run()`, with **no user switch** (CS §6.6).
3. **Stock** changes go through `wc_update_product_stock()`, inside one transaction with the inbox insert (CS §5.3 rule 3).
4. **Every query with variables uses `$wpdb->prepare()`.** Table names come from `$wpdb->prefix . 'svmp_…'` constants; identifiers use the `%i` placeholder (WP 6.2+) [K]. `ORDER BY` columns and directions come from an allow-list, never from input.
5. Custom tables are written only by repositories. Hub intake and stock applies use explicit transactions (`START TRANSACTION` / `COMMIT` / `ROLLBACK` through `$wpdb->query()`), which need InnoDB (CS §3).
6. No unbounded queries. Every list query has a `LIMIT`, and batch work pages by primary key (keyset pagination), not `OFFSET`.
7. Options that hold large or frequently written data use `autoload = false`.

### 5.4 Escaping, sanitising, nonces

- **Escape late in PHP output:** `esc_html()`, `esc_attr()`, `esc_url()`, `wp_kses_post()`; translated output with `esc_html__()` / `esc_html_e()` (CS §9.6).
- **Sanitise early:** REST `args` with `type`, `enum`, `sanitize_callback` and `validate_callback`; `wc_clean()`, `wp_kses_post()` (descriptions, always, whatever the sender, CS §6.6), `wc_format_decimal()` (prices), `absint()`, `sanitize_title()`. `$_GET`/`$_POST` values are read with `wp_unslash()` and then sanitised, which WPCS enforces.
- **Remote data is untrusted.** Product names, descriptions, SKUs, term names and error messages that arrive from other websites are treated as user input on every screen, because of the risk of stored XSS across the network.
- **Classic forms** (meta box, data tab, bulk and row actions) use `wp_nonce_field()` / `check_admin_referer()` plus `current_user_can()`.
- **REST:** every route has a `permission_callback`. Admin routes check a capability from `RoutePermissions`. Hub↔Node routes pass only after `SignatureVerifier` succeeds. `__return_true` is forbidden.
- Forbidden: `eval`, `unserialize()` on remote data (JSON only), `extract()`, and `dangerouslySetInnerHTML` (except `wp_kses_post` previews, CS §9.6).

### 5.5 Internationalisation

- Use the text domain `svmpforge-product-sync` everywhere, as a literal string (no variables or constants). `WordPress.WP.I18n` enforces this with `text_domain` set.
- Placeholders use `sprintf()`, with a `/* translators: */` comment on the line above every string that has placeholders. Use numbered placeholders (`%1$s`) when there is more than one, `_n()` for plurals and `_x()` for context.

  ```php
  /* translators: 1: number of products, 2: website name */
  _n( '%1$s product will no longer sync to %2$s.', '%1$s products will no longer sync to %2$s.', $count, 'svmpforge-product-sync' );
  ```
- Never concatenate translated fragments. No HTML inside strings, except simple links passed through `wp_kses()` with an allow-list.
- Error codes (`SVMP-E1002`) are never translated; their messages are.
- Dates and numbers use `wp_date()` and `number_format_i18n()`. Stored times are UTC.

### 5.6 Assets and privacy

- **No external CDN assets.** All JS, CSS, fonts and images ship in the zip. The UI uses the system font stack (CS §14). The IBM Plex fonts in the Round 1 mockups are not used unless the owner approves them, and then they are bundled locally (OFL licence).
- No remote calls except to paired Hub/Nodes, approved media hosts and configured notification webhooks (CS §13). No telemetry in v1.
- No customer personal data is synced or logged (CS §9.6). `actor` carries internal IDs only (CS §5.2).

### 5.7 Accessibility of the admin UI (WCAG 2.2 AA)

These rules apply to the React app and to the classic touch-points.

- Use `@wordpress/components` controls, which bring labels, focus handling and ARIA, instead of custom widgets. Classic screens follow WordPress list-table conventions (CS §14).
- Every control has a visible label. Icon-only buttons have an `aria-label` and a tooltip.
- Status is never shown by colour alone; it always has a glyph and text (CS §14, ui-concept §2).
- Focus is visible on every interactive element (2.4.7), and sticky headers or bulk bars never hide it (2.4.11 Focus Not Obscured).
- Targets are at least 24 × 24 CSS px (2.5.8).
- Dialogs trap focus and return it to the trigger; Escape closes them.
- Charts have a data-table alternative and a text summary (1.1.1, 1.4.1).
- Live regions use `aria-live="polite"` for the activity feed and for bulk-action results, never `assertive` for routine updates.
- The pairing code can be pasted and copied (3.3.8 Accessible Authentication), with no CAPTCHA-style tasks.
- Any drag-and-drop, such as rule ordering, has a button alternative (2.5.7).
- `prefers-reduced-motion` is respected. Contrast is at least 4.5:1 for text and 3:1 for UI components.
- Testing uses axe (tags `wcag2a`, `wcag2aa`, `wcag21aa`, `wcag22aa`) plus manual keyboard and screen-reader passes (test strategy §11).

---

## 6. Static analysis configuration

### 6.1 PHPCS (`phpcs.xml.dist`) outline [V for packages and standards; values P]

```xml
<ruleset name="Svmpforge Product Sync">
  <file>svmpforge-product-sync.php</file><file>uninstall.php</file><file>src</file><file>templates</file>
  <arg name="extensions" value="php"/><arg name="parallel" value="8"/>
  <config name="minimum_wp_version" value="6.9"/>
  <config name="testVersion" value="8.1-"/>
  <rule ref="WordPress-Extra"/><rule ref="WordPress-Docs"/><rule ref="WooCommerce-Core"/><rule ref="PHPCompatibilityWP"/>
  <rule ref="WordPress.WP.I18n"><properties><property name="text_domain" type="array"><element value="svmpforge-product-sync"/></property></properties></rule>
  <rule ref="WordPress.NamingConventions.PrefixAllGlobals"><properties><property name="prefixes" type="array"><element value="svmp"/><element value="Svmpforge\ProductSync"/></property></properties></rule>
  <rule ref="WordPress.Files.FileName"><exclude-pattern>src/*</exclude-pattern></rule>
</ruleset>
```

Dev packages: `wp-coding-standards/wpcs:^3`, `woocommerce/woocommerce-sniffs`, `phpcompatibility/phpcompatibility-wp`, with `dealerdirect/phpcodesniffer-composer-installer` allowed as a Composer plugin [V]. Confirm the newest WPCS release line on Packagist before pinning. One search result mentioned a 4.x line that the official repository did not confirm [K].

### 6.2 PHPStan [V for packages; level P]

- `phpstan/phpstan` 2.x, `szepeviktor/phpstan-wordpress` (which loads the WordPress stubs) and `php-stubs/woocommerce-stubs` through `bootstrapFiles` [V]. Check whether the WooCommerce stubs include the Action Scheduler functions; if not, add a small local stub file [K].
- Level **6** from Phase 4, raised to **8** before release (Phase 11, hardening). A baseline file is allowed only for gaps in third-party stubs, and it is reviewed every phase.
- Risk: the stub packages' maintainer has announced reduced involvement, so long-term updates are not guaranteed [V]. Mitigation: pin versions, and keep the option of generating our own stubs from WooCommerce source with `php-stubs/generator` [K].

---

## 7. JavaScript conventions

### 7.1 Build

- `@wordpress/scripts` provides `build`, `start`, `lint-js`, `lint-style`, `format` and `test-unit-js` [V]. Each entry point emits an `*.asset.php` file with its dependencies and version, which `wp_enqueue_script()` uses [V].
- `webpack.config.js` replaces the default dependency-extraction plugin with `@woocommerce/dependency-extraction-webpack-plugin`. `@woocommerce/*` imports then become externals (for example `wc-components`) instead of being bundled (CS §14) [V].
- **TypeScript** [P, K]: wp-scripts compiles `.ts/.tsx` through Babel, and CI type-checks with `tsc --noEmit`. If the owner prefers plain JS, use JSDoc types with `// @ts-check`.
- Entry points: `index` (the admin app) and `product-integration` (a small script for the meta box, list actions and admin bar item).
- The Node.js version is pinned in `.nvmrc`; CI runs `npm ci`.

### 7.2 Packages and patterns

- **UI packages:** `@wordpress/components`, `@wordpress/element` and `@wordpress/icons`; `@woocommerce/components` only where stable (CS §14).
- **Admin page registration:** PHP calls `wc_admin_register_page( [ 'id' => 'svmp', 'path' => '/svmp', … ] )`, and JS adds the page through the `woocommerce_admin_pages_list` filter (`@wordpress/hooks`) [K, verify the current contract in Phase 3]. If `wc_admin_register_page` is unavailable, fall back to `add_submenu_page( 'woocommerce', … )` (HF §1.3).
- **State:**
  - Stores are created with `@wordpress/data`'s `createReduxStore()` + `register()`.
  - Selectors are pure, resolvers fetch, and writes go through thunks that call `apiFetch`.
  - Components read with `useSelect` and write with `useDispatch`. No component calls `apiFetch` directly.
- **Transport:** `@wordpress/api-fetch` with root and nonce middleware. The boot data carries `wp_create_nonce( 'wp_rest' )` (HF §1.3). On `rest_cookie_invalid_nonce` the client refreshes the nonce once (from the heartbeat API) and retries.
- **Polling:** per CS §19: 5 s while the tab is visible and a job is running, 30 s when idle, none while the tab is hidden; `If-None-Match` with the last ETag, 304 keeps the store unchanged; one request covers all active jobs. WordPress Heartbeat is not used for progress. No WebSockets in v1. The UI never triggers processing and never simulates progress.
- **Errors:** every REST error shows its `SVMP-E####` code, its translated message and the recommended action.
- **i18n:**
  - `__()`, `_n()`, `_x()` and `sprintf()` from `@wordpress/i18n`, with the same text domain.
  - Translator comments (`// translators: %s: website name`) are extracted by `wp i18n make-pot`.
  - PHP calls `wp_set_script_translations( 'svmp-admin', 'svmpforge-product-sync', SVMP_PLUGIN_DIR . 'languages' )`, and the JSON files come from `wp i18n make-json` [V].
- **Lint:** the wp-scripts ESLint and Stylelint configs, with the `@wordpress/eslint-plugin` i18n rules (text domain check) and the `jsx-a11y` rules turned on.
- **Tests:** Jest + `@testing-library/react` for components and stores.

---

## 8. Configuration constants

| Constant | Purpose | Source |
|---|---|---|
| `SVMP_ENCRYPTION_KEY` | Key for secrets at rest. **Required on the Hub**, strongly recommended on Nodes. | CS §9.4 |
| `SVMP_ALLOW_PRIVATE_HOSTS` | Allow private, loopback and link-local ranges (development, internal networks) | CS §9.6 |
| `SVMP_DEV_ALLOW_HTTP` | Allow plain HTTP, honoured only when `wp_get_environment_type() === 'local'` | CS §9.6 |
| `SVMP_DISABLE` | Emergency kill switch: the plugin boots only its admin notice | [P] |
| `SVMP_LOG_LEVEL` | `error` (default) … `debug` (auto-reverts after 24 h per security.md) | [P] |
| `SVMP_DEV_CLOCK_OFFSET` | Clock offset in seconds, read only by the dev mu-plugin | [P], dev only |
| `SVMP_JOB_TIMEOUT` | Seconds a job's source may be unreachable before the job becomes `failed` (E5005); default 21600 (6 h) | CS §21; constant [P] (PTP FI-12 uses 900) |

---

## 9. Developer setup guide

### 9.1 Prerequisites

You need:
- Docker (Desktop, or Engine with Compose v2)
- the Node.js LTS version from `.nvmrc`
- PHP 8.1+ and Composer locally, for linting outside containers
- WP-CLI (optional)

Clone the repository, then run `composer install && npm ci && npm run build`.

### 9.2 Single-site environment: wp-env

Use it for day-to-day UI work, PHP integration tests and single-site E2E tests.

```json
{
  "core": "WordPress/WordPress#7.0",
  "phpVersion": "8.3",
  "plugins": [ "https://downloads.wordpress.org/plugin/woocommerce.latest-stable.zip", "." ],
  "port": 8888, "testsPort": 8889,
  "config": { "WP_DEBUG": true, "SCRIPT_DEBUG": true, "WP_ENVIRONMENT_TYPE": "local", "SVMP_ENCRYPTION_KEY": "dev-only-key" },
  "lifecycleScripts": { "afterStart": "bash dev/wp-env-after-start.sh" }
}
```

- `port`, `testsPort` and `lifecycleScripts.afterStart` are documented wp-env options. A git-ignored `.wp-env.override.json` holds per-machine overrides [V].
- `afterStart` sets permalinks, finishes WooCommerce setup (store address, currency), and sets the role to `hub_node` for single-site testing.
- Integration tests: `npm run test:php:integration` runs PHPUnit inside the `tests-cli` container.

**Why wp-env is not enough for the network:** several wp-env instances can run side by side, each from its own directory with its own ports. But each instance has its own Docker network, and its site URL is `localhost:<port>`, which inside a container points at that container itself. Hub → Node calls therefore fail unless every site is rewritten to `host.docker.internal` and private hosts are allowed [K]. The setup below avoids this.

### 9.3 Network environment: Docker Compose (Hub + 3 Nodes) [P]

`dev/docker-compose.network.yml`:

| Service | Purpose |
|---|---|
| `proxy` (Caddy) | TLS for `hub.test`, `node-a.test`, `node-b.test` and `node-c.test` with Caddy's internal CA. This exercises the HTTPS rules of CS §6.5 and §9.6 for real, so `SVMP_DEV_ALLOW_HTTP` is not needed. |
| `toxiproxy` | Sits between the proxy and each site for fault injection (latency, timeouts, resets, 503s) |
| `db` | One MariaDB 10.6 (or MySQL 8.0) server with four databases |
| `hub`, `node-a`, `node-b`, `node-c` | `wordpress:php8.x-apache` images with the plugin folder bind-mounted and WooCommerce installed; `DISABLE_WP_CRON=true`; `WP_ENVIRONMENT_TYPE=local` |
| `runner-*` | One per site. Hub: `wp svmp worker --max-runtime=55 --memory-limit=256M` in a loop (cron-loop mode), or a daemon variant with `--max-runtime=300` to mirror production (CS §18.1). Nodes: the same worker command, or `wp action-scheduler run --batch-size=25` every 5 s [V for the AS command and flags]. Stopping a runner container is how stalled-job tests are run. |
| `mailpit` | Catches notification e-mails (CS §13) |
| `webhook-sink` | Records outbound notification webhooks for assertions |

- The dev mu-plugin `dev/mu-plugins/svmp-dev.php` (never shipped) adds Caddy's root CA to WordPress HTTP requests (through the `http_request_args` filter / `sslcertificates`) [K]. It also defines `SVMP_ALLOW_PRIVATE_HOSTS`, because container IPs are private.
- Hostnames resolve through Compose network aliases. On the host machine, add the four names to `/etc/hosts`, pointing at 127.0.0.1.
- npm scripts:
  - `net:up`, `net:down`
  - `net:reset` (drop the databases and reinstall)
  - `net:pair` (WP-CLI pairs the three nodes with the hub using generated codes)
  - `net:seed`, `net:logs`
- The PHP version of each service is an environment variable, so compatibility runs reuse the same file.

### 9.4 Seed data

- `wp svmp-dev seed --profile=small|1k|10k|50k` (dev mu-plugin) creates products through WC CRUD:
  - simple, variable (with a configurable number of variations), grouped and external products
  - categories three levels deep, tags, brands, and global attributes (`pa_color`, `pa_size`)
  - tax and shipping classes
  - images from a local pool in `dev/seed/images`, with no internet access needed
- Runs are deterministic with a `--seed` value, so they can be compared.
- For quick volume, WooCommerce's Smooth Generator plugin is an alternative [K]. Our seeder is preferred, because it repeats the same attribute and term sets every run.
- Profiles also create **overlapping SKUs** on nodes for the initial-linking tests, including duplicates, type mismatches and products without a SKU.

### 9.5 Action Scheduler and cron

- In development, neither the Hub nor the Nodes rely on WP-Cron. Use the runner containers, or run `wp action-scheduler run --group=svmp` by hand (lanes use `svmp-lane-*` groups) [V].
- Action Scheduler's defaults are 25 actions per batch, 1 concurrent batch and a 30 s time limit (CS §2) [V].
- Inspect the queues at WooCommerce → Status → Scheduled Actions [K].
- `wp svmp doctor` reports the Action Scheduler backlog, past-due actions, the last heartbeat and the clock skew.

### 9.6 Debugging

- Set `XDEBUG_MODE=debug` on any site service to enable Xdebug. Path mappings are documented for VS Code and PhpStorm.
- `WP_DEBUG_LOG` writes to `wp-content/debug.log`. `SVMP_LOG_LEVEL=debug` writes full, redacted request/response pairs to the node log.
- Query Monitor is installed in the dev images for REST and query profiling.
- **Correlation:** every log line carries `event_id`, `delivery_id` and `site_id`. You can follow one event from the origin's outbox, through the Hub, to each Node.
- **Time travel:** `SVMP_DEV_CLOCK_OFFSET` (dev only) tests skew and backoff without waiting.

---

## 10. Git workflow and review

### 10.1 Workflow [P]

- **Branching:** trunk-based. `main` is always releasable. Branches are short-lived: `feat/…`, `fix/…`, `chore/…`, `docs/…`.
- **Commits:** Conventional Commits, squash-merged. The PR title becomes the changelog line.
- **Required checks on PRs:** PHPCS, PHPStan, PHPUnit unit + integration (reduced matrix), JS lint + Jest, build, Plugin Check and contract tests (test strategy §13).
- **Reviewers:** at least one. Two for `Security/`, `Transport/`, `Hub/Dispatcher/`, `Node/Applier/` and `Db/Migrations/` (CODEOWNERS).
- **Versioning:** SemVer. PRs and the changelog call out DB schema changes and envelope `schema` changes. The Hub accepts schema S and S-1 and supports Nodes one minor version older (CS §12). A PR that breaks this is rejected.

### 10.2 Review checklist

- [ ] Every new route, action and form has a capability check; classic forms have a nonce.
- [ ] Input is sanitised early and output escaped late; remote strings are treated as untrusted.
- [ ] Every query with variables uses `$wpdb->prepare()`; ORDER BY is allow-listed; a LIMIT is present.
- [ ] Products are touched only through WC CRUD; inbound writes are wrapped in `ApplyContext::run()` with no user switch.
- [ ] Stock writes and inbox inserts share one transaction.
- [ ] No secrets or signatures appear in logs, exceptions, REST responses or Site Health output; no customer personal data appears anywhere.
- [ ] Error paths return a catalogued `SVMP-E####`, classified by code first (CS §7, §11).
- [ ] Behaviour stays idempotent under retry and duplicate delivery, and no new loop path appears (CS §5.3 rule 4).
- [ ] Payloads to a destination contain no key for a field that destination excludes; Node code writes only keys present in the payload (CS §16).
- [ ] No processing runs inside a browser-originated request except the rate-limited watchdog check (CS §18.1, §18.2); progress comes only from persisted counters (CS §19).
- [ ] Long-running work is checkpointed, holds a lease on DB time, and respects the time/memory budgets (CS §17.3, §18.2, §18.4).
- [ ] Batch sizes and memory are bounded; no N+1 queries over products or deliveries; no `COUNT(*)` over deliveries on dashboard or progress paths; keyset pagination, never OFFSET.
- [ ] Strings are translatable with the right domain and translator comments, without concatenation.
- [ ] UI is keyboard reachable and labelled, status is not colour-only, and axe is clean.
- [ ] Hooks are named per §5.2, documented with `@since`, and listed in `hooks-and-filters.md`.
- [ ] A migration is included and tested if the schema changed, and `svmp_db_version` is bumped.
- [ ] Tests are added at the right level, and the PR references the test-case catalog IDs.
- [ ] The canonical spec, its dependent documents and `docs/change-log.md` are updated in the same PR if behaviour changed.

---

## 11. Release packaging [P]

1. Bump the version in three places: the plugin header `Version`, `SVMP_VERSION` and the `readme.txt` `Stable tag`. Set `WC tested up to` and `Tested up to`.
2. `composer install --no-dev --optimize-autoloader --classmap-authoritative` (run Strauss first if any runtime package exists).
3. `npm ci && npm run build`.
4. `wp i18n make-pot . languages/svmpforge-product-sync.pot`, then `wp i18n make-json languages --no-purge` for bundled translations.
5. Build the zip with `wp dist-archive` [K], which honours `.distignore`. It excludes `dev/`, `tests/`, `assets/src/`, `node_modules/`, tooling configuration files and `.github/`.
6. Run **Plugin Check** on the built zip in a clean wp-env: `wp plugin check svmpforge-product-sync`. Runtime checks need `--require` pointing at PCP's `cli.php`, per its readme [V]. The release needs zero errors, and every warning is reviewed.
7. Smoke test: install the zip on the network environment (Hub first, then Nodes, CS §12), upgrade from the previous release, and run the E2E smoke suite.
8. Publish a SHA-256 checksum, a signed git tag and GitHub release notes generated from the changelog. The update channel depends on decision D-01: WordPress.org, the Woo Marketplace (with QIT checks), or a private update server [V: QIT is Marketplace-only and in closed beta].

---

## 12. Open items for Phase 3

- Verify every [K] hook signature in CS §5.4 and §5.3 rule 3 against WooCommerce 10.8 and the latest 11.x.
- Verify the wc-admin page registration contract and the Requests multi-request API used for lane parallelism.
- Decide how to DNS-pin media downloads with the WP HTTP API (for example `http_api_curl` with `CURLOPT_RESOLVE` [K]) and how it behaves with the streams transport.
- Choose TypeScript or JS (§7.1) and the chart library (CS §14).
- Confirm the WPCS release line and whether the stub packages cover Action Scheduler.
- Spike Hub intake throughput on Action Scheduler with a real runner and with `wp svmp worker`, to inform the D-09/D-31 targets.
- Spikes for v1.2 (roadmap Phase 3, S-8…S-12): keyset discover at 100k, apply-batch budgets and efficiency (is ≤ 160 ms per simple product reachable?), leases on DB time with two workers, `svmp_product_state` size and merge cost (D-30), progress endpoint with ETag at 1M delivery rows.
- Confirm `wp_cache_flush_runtime()` availability and `wp_defer_term_counting()` effect during apply-batch (CS §18.5 [K]).
- Confirm `pcntl` availability for graceful `SIGTERM` handling in the worker, and the fallback when it is missing.
- Decide the capability for Performance controls (`svmp_manage_connections` or a new one) and add it to `RoutePermissions`.
- Resolve the §13.2 observations with the spec owner.

---

## 13. Issues found in canonical spec

> **Resolved in canonical spec v1.2 — see [`spec-review-resolutions.md`](../architecture/spec-review-resolutions.md).** The table below keeps the original issues (raised against v1.1-draft) for traceability. Where the original "proposed fix" and the spec differ, **the spec wins**; the Status column says what the spec now requires. New observations against v1.2 are in §13.2.

### 13.1 Issues raised against v1.1 (all resolved)

| ID | Section | Issue | Proposed fix (original) | Status |
|---|---|---|---|---|
| ISS-01 | §6.1 `partial` | `partial` was marked **final**, but its meaning said it is "retried while the media error is temporary". | Treat `partial` as final only when every remaining media error is permanent. | **Resolved (CS §6.1):** `partial` is not final while a media error is temporary and becomes final once it is permanent; fields are never re-applied. The `fields_applied` flag proposal was not needed. Tests: TC-211. |
| ISS-02 | §7 permanent errors | Every E2xxx went straight to `needs_admin`, so a lane-level auth or identity error would dead-letter every queued delivery in turn. | First delivery to `needs_admin`, lane `held` (auth). | **Resolved (CS §7), differently:** E2001–E2004, E2007–E2009 hold the **whole lane** (`held`, reason `auth`) and **no** delivery is dead-lettered one by one; the lane drains automatically after the fix. E2006 and E2010 apply to a single item. Tests: TC-229, TC-MODE-21. |
| ISS-03 | §5.3 rule 3, §4 | `_svmp_stock_baseline` was used but not defined, with no update rule. | Add it to §4 with its update rule. | **Resolved (CS §4):** defined in the Node meta table; updated after every emitted or applied stock change. Tests: TC-214. |
| ISS-04 | §2, §9.6 vs §10 | Nodes keep a local audit log, but no Node audit table existed. | Add `svmp_audit_log` to Nodes, or use `svmp_node_log` category `audit`. | **Resolved (CS §9.6):** `svmp_node_log` with `category = 'audit'`, kept 365 days (other node log rows 14 days). `Logging\AuditLogger` writes there on Nodes. |
| ISS-05 | §6.1, §7 | A single event larger than the batch limit could not be split and never synced, with no specific code. | Max event size at outbox time; reject locally with new code E3106. | **Resolved (CS §11):** **SVMP-E3106** (event > 1 MB after gzip); the product is **excluded with a reason** (not merely rejected). Tests: TC-230. |
| — | ui-concept (dependent document) | ui-concept §5 said retries take "about 6 hours" and §2 specified IBM Plex fonts. | Update in Design Round 2. | **Resolved in CS (§6.1 UI text, §14 system font stack);** ui-concept itself still to be aligned in Phase 2 (roadmap Phase 2). |

### 13.2 Observations against canonical spec v1.2 (open, for the spec owner)

Each has a proposed fix; none is assumed approved. Where another document raised the same point, it is cited.

| ID | Section | Issue | Proposed fix | Status |
|---|---|---|---|---|
| ISS-18 | §15 vs §8, §21 | §15 says one-way reverse edits are rejected with **SVMP-E2006**; §8 and §21 define **E2010** for exactly this case, and §7 treats E2006 as "permission or route". | Change §15 to E2010. This document, the test cases (TC-MODE-04) and SMF §3.2 already use E2010. | Open (also SMF §3.2 note) |
| ISS-19 | §6.1 copy statuses vs §15, §21 | "Drift" is used by §15 and §21 but is missing from the §6.1 list of copy statuses shown in the UI. | Add "Drift" to the §6.1 copy-status list with its glyph and wording. | Open |
| ISS-20 | §17.3 vs API | Discover, link lookup and export-batch endpoints are described but not named (`Rest/Node/ExportController` is a placeholder). | Name them, for example `POST /node/discover`, `POST /node/link-lookup`, `POST /node/export-batch` (BPP §14 I-4). | Open (BPP I-4) |
| ISS-21 | §18.1 vs PT-01 | A per-minute `wp action-scheduler run` alone cannot meet PT-01 p50 ≤ 5 s. | Require the cron-loop mode (`--max-runtime=55`, 1 s idle poll) or the daemon for PT-01 (BPP §14 I-7). | Open (BPP I-7) |
| ISS-22 | §17.3 batch cap | Batch 25 with a 200-object cap cannot hold one parent with > 200 variations. | Single-item batch with chunked variation apply and checkpoint (BPP §14 I-8); `Jobs\Phases\TransferPhase` is planned that way [P]. | Open (BPP I-8) |
| ISS-23 | §18.2 naming | The spec calls it "the watchdog"; the hook list uses `svmp_lane_watchdog`, which now also covers jobs. | Keep the hook name for compatibility with HF and document that it covers lanes and jobs; or rename before the first release. | Open |
| ISS-24 | §17.2, §18.4 | Job pause reasons are described in prose (backpressure, maintenance window, circuit breaker) but not enumerated; BPP and the tests also use `hub_storage` and `source_unreachable`. | Add an enumerated `pause_reason` list to §17.1/§17.2 (`Jobs\PauseReason`). | Open |

---

## Sources

- WordPress plugin header requirements: https://developer.wordpress.org/plugins/plugin-basics/header-requirements/ [V]
- Plugin dependencies in WP 6.5 (`Requires Plugins`): https://make.wordpress.org/core/2024/03/05/introducing-plugin-dependencies-in-wordpress-6-5/ [V]
- `WP_Plugin_Dependencies::read_dependencies_from_plugin_headers`: https://developer.wordpress.org/reference/classes/wp_plugin_dependencies/read_dependencies_from_plugin_headers/ [V]
- WooCommerce example plugin header: https://developer.woocommerce.com/docs/extensions/core-concepts/example-header-plugin-comment/ [V]
- WooCommerce version support policy: https://developer.woocommerce.com/docs/contribution/contributing/version-support-policy/ [V]
- HPOS recipe book (`declare_compatibility`): https://developer.woocommerce.com/docs/features/high-performance-order-storage/recipe-book/ [V]
- WordPress Coding Standards: https://github.com/WordPress/WordPress-Coding-Standards [V]
- WooCommerce sniffs: https://packagist.org/packages/woocommerce/woocommerce-sniffs and https://developer.woocommerce.com/testing-extensions-and-maintaining-quality-code/setting-up-linting/ [V]
- PHPStan WordPress extension: https://packagist.org/packages/szepeviktor/phpstan-wordpress [V]
- WooCommerce stubs: https://packagist.org/packages/php-stubs/woocommerce-stubs [V]
- `@wordpress/scripts`: https://developer.wordpress.org/block-editor/getting-started/devenv/get-started-with-wp-scripts/ [V]
- WooCommerce dependency extraction webpack plugin: https://developer.woocommerce.com/2020/11/16/woocommerce-dependency-extraction-webpack-plugin/ [V]
- JS translations (`wp_set_script_translations`, `make-json`): https://developer.wordpress.org/block-editor/how-to-guides/internationalization/ [V]
- wp-env: https://make.wordpress.org/core/2020/03/03/wp-env-simple-local-environments-for-wordpress/ and https://www.npmjs.com/package/@wordpress/env [V]
- Action Scheduler WP-CLI (`wp action-scheduler run`): the bundled `docs/wp-cli.md`, via a mirror: https://cdn.jsdelivr.net/wp/plugins/segment-for-wp-by-in8-io/trunk/includes/action-scheduler/docs/wp-cli.md [V, via mirror]
- Plugin Check (PCP): https://wordpress.org/plugins/plugin-check/ [V]
- Strauss: https://github.com/BrianHenryIE/strauss [V]
- QIT: https://qit.woo.com/docs/managed-tests/phpstan/ and https://github.com/woocommerce/qit-cli [V]
