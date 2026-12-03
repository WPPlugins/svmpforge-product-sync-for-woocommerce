# Performance, Fault-Injection and Recovery Test Plan

- **Version:** 0.1-draft
- **Date:** 2026-10-16
- **Status:** Proposed, awaiting owner approval of D-09 (reference environment and targets).
- **Binding inputs:** [`../architecture/canonical-spec.md`](../architecture/canonical-spec.md) v1.2 §17–§20 (targets PT-01…PT-08) and [`../architecture/background-processing-and-performance.md`](../architecture/background-processing-and-performance.md).
- **Supersedes:** the provisional targets and reference hardware in [`test-strategy.md`](test-strategy.md) §7.3 (see background-processing doc §14, I-9). The fault list in test-strategy §6 still applies to functional tests; this plan adds the at-volume versions.

Labels: **[V]** verified via search extract, **[K]** working knowledge to verify, **[P]** our proposal.

---

## 1. Objectives

The plan exists to produce **measured evidence** for each canonical target and to decide whether the product may state "supports 100k products" (canonical §20). Every test has an ID, a pass rule, and a result record (§9).

| Target | Canonical target (R1, healthy destination) | Primary tests | Supporting tests |
|---|---|---|---|
| PT-01 | Realtime source save → destination applied: p50 ≤ 5 s, p95 ≤ 30 s with server cron on source and Hub. Without source cron: best effort, reported | PERF-01 | PERF-02, PERF-15 |
| PT-02 | 100,000 simple products, fields only, 1 destination: ≥ 12 products/s sustained (≈ 2.3 h). Variable × 6 variations: ≥ 3 parents/s | PERF-03, PERF-04, PERF-04b | PERF-05, PERF-06, PERF-13 |
| PT-03 | During bulk: destination storefront p95 TTFB degrades ≤ 25%, destination CPU average ≤ 70%; Hub CPU < 75% | PERF-07, PERF-06 | PERF-11 |
| PT-04 | Worker peak memory ≤ 256 MB; no single request > 25 s | PERF-08 | all PERF (always collected) |
| PT-05 | During bulk, realtime p95 latency ≤ 2 × PT-01 (p50 ≤ 10 s, p95 ≤ 60 s) | CONC-02 | CONC-03, CONC-08 |
| PT-06 | Faults: 0 lost events, 0 duplicate products, 0 double-applied stock deltas; resume from checkpoints with ≤ 1 batch of rework per destination | FI-01…FI-15, REC-01, REC-04 | CONC-06 |
| PT-07 | Stalled job detected ≤ 3 min; recovered ≤ 2 min after runner returns | REC-02 | REC-03, FI-11 |
| PT-08 | Progress request p95 ≤ 150 ms; polling ≤ 1 request / 5 s per open tab | PERF-10 | CONC-09 |

Secondary objectives (report, no pass/fail unless stated): media phase throughput, shared-hosting behaviour (R2), Hub storage growth versus the estimates in background-processing §12, digest/verify durations.

---

## 2. Environments

### 2.1 R1: reference environment (canonical §20; confirm with owner, D-09)

| Role | Count | Spec |
|---|---|---|
| Hub | 1 | 4 vCPU, 8 GB RAM, SSD; PHP 8.3 FPM with 8 workers (`pm = static`, `pm.max_children = 8`), OPcache on; MySQL 8.0 (InnoDB buffer pool 3 GB) on the same host; Redis object cache; `DISABLE_WP_CRON`; `wp svmp worker --max-runtime=300 --memory-limit=256M` under systemd + cron safety net |
| Source Node A | 1 | 2 vCPU, 4 GB RAM, PHP 8.2 FPM (4 workers), 60 s request timeout, `memory_limit = 256M`, MySQL 8.0 local, Redis, cron loop `wp svmp worker --max-runtime=55` every minute |
| Destination Nodes B, C | 2 | Same as A (managed-hosting-like limits). For PERF-03/04 only B is a destination; C joins for PERF-06 and concurrency tests |
| Load generator | 1 | 2 vCPU, separate host; k6, probe scripts, Toxiproxy control |
| Observability | 1 (may share with load generator) | Prometheus + node_exporter + mysqld_exporter + php-fpm exporter, Grafana; log shipping |

"Hub + 3 Nodes" = Hub, A, B, C. Store roles: A source for all jobs unless stated; B and C destinations; C also acts as a second source in CONC-01.

**Software pinning** (record in every result): WordPress, WooCommerce, bundled Action Scheduler version (3.x with WC 10.8 and 4.0.x with WC 11.x [V: AS 4.0.0 ships with WC 11.0]), PHP, MySQL, Redis, plugin commit SHA, theme (Storefront), list of active plugins (only WooCommerce + Svmpforge + test fault mu-plugin by default).

Each test that targets PT-03 or PT-05 is also run once with a **"realistic plugin set"** on B (an SEO plugin, a cache plugin, a search/index plugin) to show the effect of third-party hooks; that run is reported, not pass/fail [P].

### 2.2 R2: shared-hosting profile (alternate)

| Item | Value |
|---|---|
| Destination | 1 vCPU (CPU quota via cgroups `cpu.max = 100000 100000`), 1.5 GB RAM, PHP 8.2 FPM with **3** workers, 30 s request timeout, `memory_limit = 256M`, MySQL with `max_connections = 30`, no object cache |
| Runner | WP-Cron + AS async only (no system cron) in variant R2a; cPanel-style cron every minute in variant R2b |
| Preset | Shared hosting (batch 10, concurrency 1, 30 rpm) |
| Purpose | Prove the plugin protects a weak destination (no 5xx caused by the plugin, storefront stays up) and publish realistic rates. **No 100k claim is made for R2.** |

### 2.3 R3: managed-WordPress-like (optional alternate)

2 vCPU / 4 GB, 60 s timeout, cron loop every minute, Redis, no long-running daemons allowed (Hub uses cron loop mode). Used to validate the managed preset and PT-01 in cron-loop mode.

### 2.4 Network topology

```mermaid
flowchart LR
    LG[Load generator<br/>k6, probes, toxiproxy-cli] -->|storefront HTTP| B
    LG -->|storefront HTTP| C
    LG -->|admin edits via WP-CLI over SSH| A
    subgraph net [Private network, netem 20–40 ms RTT between sites]
      Hub[(Hub)]
      A[Node A source]
      B[Node B dest]
      C[Node C dest]
      TP{{Toxiproxy}}
    end
    A -- Node→Hub --> TP --> Hub
    Hub -- Hub→Node --> TP --> B
    Hub --> TP --> C
    B -- media download --> A
    C -- media download --> A
    OBS[Prometheus/Grafana] -.-> Hub & A & B & C
```

- Every Hub↔Node and Node→Hub path passes through **Toxiproxy** so faults can be injected per link (latency, timeout, reset_peer, bandwidth, down).
- `tc netem` adds a base RTT of 30 ms ± 5 ms between site hosts [P] to avoid unrealistically fast LAN results.
- Media downloads (destination → source) also pass through a Toxiproxy listener to allow bandwidth caps (default 100 Mbit/s per destination).
- All hosts run chrony; record max clock offset at test start (must be < 50 ms except in FI-09).
- TLS on all links (self-signed CA trusted by the hosts), so TLS cost is included.

---

## 3. Tools

| Need | Tool | Notes |
|---|---|---|
| Storefront load and TTFB | **k6** [V]: `http_req_waiting` is the TTFB phase; thresholds e.g. `http_req_waiting: ['p(95)<…']` | Scenario: home, category page, product page, search, add-to-cart via Store API; 10–20 VUs constant-arrival-rate |
| Realtime latency | Hub metrics (`e2e_latency_ms`, from `occurred_at` to `succeeded`) **and** an external probe (edits a product on A via WP-CLI with a marker value; polls B's Store API / WP-CLI until the marker appears) | The probe validates the Hub's internal clocked numbers; both are reported |
| PHP profiling | Tideways or New Relic APM on dedicated profiling runs; xhprof/XHGui sampled at 1% | Never on throughput runs used for pass/fail (observer overhead) |
| Query analysis | MySQL slow log (`long_query_time = 0.5`, `log_queries_not_using_indexes` on profiling runs), `performance_schema` statement digests, `EXPLAIN ANALYZE` of hot queries | |
| Dev-time inspection | Query Monitor | Development only; disabled on all perf runs |
| Host metrics | node_exporter, mysqld_exporter, php-fpm status page exporter, `pidstat -r` for worker RSS | CPU, load, memory, IO wait, FPM busy/idle workers, InnoDB history list length |
| Action Scheduler | `wp action-scheduler` status counts by group, AS table row counts per hour, past-due count | Also counts AS actions created on destinations per applied product (lookup regeneration) |
| Plugin internals | `wp svmp perf snapshot --json` [P test command]: `svmp_lanes` (concurrency, batch, p95, backoff), job counters, samples, runner heartbeat | Captured every 10 s by the harness |
| Fault injection | Toxiproxy; fault mu-plugin on Nodes (503/429/fatal/slow per route, per percentage); `docker kill`/`systemctl`; libfaketime; small loopback filesystem for disk-full | |
| UI polling behaviour | Playwright (headless Chromium) with request interception; `page.evaluate` toggling visibility via a background tab | Counts requests per tab per minute, 304 ratio |
| Invariant audit | `wp svmp-test audit` [P test harness command] | §6.4 |

---

## 4. Datasets

### 4.1 Generator

- **WooCommerce Smooth Generator** exists and is maintained by WooCommerce (github.com/woocommerce/wc-smooth-generator) [V]. It generates simple, variable and grouped products with descriptions, prices and images, and is driven by WP-CLI: `wp wc generate products <n> --type=simple|variable`; `wp help wc generate` lists commands [V]. Flags for "exactly 6 variations" and for image behaviour are **not verified** [K] — check the README at Phase 3.
- Because tests need **deterministic SKUs, variation counts and image sets**, the harness post-processes generated data with a test-only WP-CLI command (`wp svmp-test dataset normalize`) [P]:
  - SKUs: `PT-S-000001…` for simple, `PT-V-000001` for parents, `PT-V-000001-01…06` for variations.
  - Each variable parent: 2 attributes (`pa_color` × 3 terms, `pa_size` × 2 terms) → exactly 6 variations.
  - Prices, stock (manage stock on for 80%), weights deterministic from a seed.
- If Smooth Generator cannot produce the required shape within 2 h for 100k, the fallback is the test-only seeder creating products through WC CRUD in batches of 500 with `wp_defer_term_counting` [P].
- Generation runs once; the result is captured as a **snapshot** (mysqldump + uploads tarball + sha256 manifest). Every run restores from snapshot, so all runs start identical.

### 4.2 Profiles

| ID | Simple | Variable parents × variations | Images | Terms | Use |
|---|---|---|---|---|---|
| D-1k | 1,000 | 300 × 6 | 3 per parent from pool | 50 cats, 200 tags | Smoke, CI perf job |
| D-10k | 10,000 | 2,000 × 6 | 3 per parent | 200 / 1,000 | R2 runs, quick regressions |
| **D-100k** | **100,000** | **20,000 × 6 = 120,000 variations** | 3 per parent (main + 2 gallery) | 500 cats (3 levels), 5,000 tags, 10 global attributes × 20 terms | PT-02…PT-06 |
| D-100kV | 0 | 100,000 × 6 = 600,000 variations | 1 per parent | as D-100k | PERF-04b (needed to claim "100k variable products") |
| D-link | B pre-loaded with 50% of A's SKUs (same type), 1% duplicated SKUs on B, 0.5% type mismatches | — | — | — | PERF-13, link correctness |

**Images.** Two variants [P]:
- *Pool* (default): 2,000 distinct JPEGs (800–2,000 px, 80–400 KB, mean ≈ 200 KB) assigned round-robin. Exercises sha256 dedupe and keeps the dataset portable (~0.4 GB originals).
- *Unique* (PERF-05 worst case): 30,000 unique images for a 10,000-product subset, to measure true per-image cost without dedupe; results are extrapolated, clearly labelled.

Generated content must contain no personal data; descriptions are lorem-style text with some HTML (lists, links, `<img>` tags pointing to the source host) to exercise `wp_kses_post`.

---

## 5. Measurement rules

1. **Warm-up:** each run starts with 5 min of steady storefront load and a 1,000-item warm-up job that is excluded from results.
2. **Sustained rate** = items reaching a final state between the 1% and 99% completion marks, divided by the elapsed time between those marks (excludes ramp-up and tail).
3. **Repeats:** pass/fail tests run **3 times**; the result is the **worst** of the three for pass/fail, the median for publication; if the spread between runs exceeds 15%, the run set is invalid and the cause is investigated [P].
4. **Percentiles** are computed over all samples in the window, not averaged from per-minute percentiles.
5. **Clock:** latency uses Hub DB time for internal metrics and the probe host for external; offsets are recorded.
6. **No observers** (Query Monitor, xhprof full mode, APM with tracing at 100%) on pass/fail runs.
7. **Baseline first:** PT-03 compares against a 30-minute baseline on the same host with the same k6 scenario and no sync traffic, taken immediately before the job.
8. **Invariant audit** (§6.4) runs at the end of every PERF, FI, CONC and REC test.

---

## 6. Test catalogue

Conventions: "Std network" = R1 Hub + A + B (+ C where stated), D-100k restored, managed-WP preset unless stated. "Job" = `initial_sync` A→targets, fields only unless stated.

### 6.1 Load tests (PERF)

| ID | Setup | Procedure | Metrics | Pass criteria |
|---|---|---|---|---|
| PERF-01 Realtime latency baseline (PT-01) | Std network, A→B and A→C linked (after a completed initial sync), cron loop on A, daemon on Hub, no job running | Probe edits 1 product/s on A for 30 min (mix: 50% price, 20% stock set, 20% title/description, 10% variation price); 20 orders/min on B and C (stock deltas) | e2e latency per destination (Hub metric and probe), per change type; Hub/Node CPU | p50 ≤ 5 s and p95 ≤ 30 s for every destination and change type (Hub metric); probe within 10% of Hub metric |
| PERF-02 Realtime without source cron (PT-01 note) | As PERF-01 but A has no system cron (WP-Cron + AS async + shutdown fast kick); storefront traffic on A 2 req/s | Same | Same | Report only. Must show "Background runner may be missing" on A in UI |
| PERF-03 Initial sync 100k simple (PT-02) | Std network, B empty, target B only; media disabled | Start job from UI; close browser; run to completion | Sustained products/s; time per phase; lane batch/concurrency over time; Node apply p50/p95 per item; Hub/Node CPU and memory; AS rows created; DB growth | ≥ 12 products/s sustained; job `completed`; verify phase clean; PT-04 holds |
| PERF-04 Initial sync 20k variable × 6 (PT-02) | As PERF-03, variable parents only (scope filter) | Same | Parents/s, variations/s, per-parent apply time, batch object counts | ≥ 3 parents/s sustained; all 120,000 variations linked with GVIDs; verify clean |
| PERF-04b Initial sync 100k variable × 6 | D-100kV on A, target B | Same | Same; Hub `svmp_product_state` size | ≥ 3 parents/s sustained; required before claiming "100k variable products" |
| PERF-05 Media phase | After PERF-03 (fields done), images *pool* then *unique* subset | Enable media; run | Images/s, bytes/s, per-image apply time, subsize CPU, uploads growth, `partial` count | Report rate. Pass: no request > 25 s; worker ≤ 256 MB; fields of new realtime changes still meet PT-05 during media |
| PERF-06 Initial sync to several destinations (Hub load, PT-03 Hub) | Std network with B and C empty (the "Hub + 3 Nodes" topology); optional extension run with a 4th Node D (same spec as B) to reach 3 destinations | One job A→{B, C} (and A→{B, C, D} in the extension run) | Hub CPU, FPM busy workers, MySQL QPS, Hub global concurrency usage, per-target rates, source export time | Hub CPU < 75% average over job; each target ≥ 80% of its PERF-03 single-destination rate [P] |
| PERF-07 Storefront impact during bulk (PT-03) | As PERF-03 plus k6 storefront scenario on B (constant 10 req/s) | 30 min baseline, then job, k6 continuous | B p95 TTFB (`http_req_waiting`) baseline vs during; B CPU average; FPM saturation; WC term recount time; Redis hit rate | p95 TTFB during job ≤ 1.25 × baseline; B CPU average ≤ 70%; k6 error rate < 0.5% |
| PERF-08 Memory and request duration (PT-04) | Collected on all PERF runs; dedicated run with D-100k mixed and media | Track worker RSS (`pidstat`), `memory_get_peak_usage` logged per worker iteration and per apply-batch; access logs with request time | Peak memory per process type; max request duration per endpoint | Worker peak ≤ 256 MB; Node apply-batch peak ≤ 75% of `memory_limit` (self-protection); **no request > 25 s** on any host |
| PERF-09 Query plans and slow log | Hub with 1 M deliveries (synthetic backfill), 2.4 M map rows; Nodes with D-100k | `EXPLAIN ANALYZE` on every hot query in background-processing §8.1; run PERF-03 with slow log at 0.5 s | Rows examined, filesort/temporary, query time p95 | No full table scan or filesort on lane pull, ordering guard, watchdog, progress, discover, digest; 0 plugin queries > 0.5 s in the slow log |
| PERF-10 Progress endpoint (PT-08) | Hub with 3 active jobs and 1 M delivery rows; 5 browser tabs (Playwright) | Poll for 30 min; switch 2 tabs to hidden for 10 min | Endpoint p50/p95 (server time), 304 ratio, requests per tab per minute (visible/hidden/idle) | p95 ≤ 150 ms; visible+running ≤ 12 req/min/tab; hidden = 0 req; idle ≤ 2 req/min; ≥ 70% of responses 304 during steady progress [P] |
| PERF-11 Shared-hosting destination (R2a, R2b) | R2 destination, D-10k on A, shared preset | Initial sync fields; k6 storefront on R2 at 2 req/s | Rate, R2 CPU quota throttling, 5xx count, storefront error rate, AIMD trajectory | Report rate. Pass: ≤ 30 req/min from Hub honoured; 0 PHP fatal/timeout caused by the plugin; storefront error rate < 1% |
| PERF-12 24 h soak | Std network + C, steady realtime (PERF-01 mix at 0.2 edits/s, 10 orders/min/store), nightly reconcile at hour 12 | Run 24 h | Latency trend, memory trend of daemon, DB growth/h, AS table growth, cleanup duration | No upward memory trend > 10% over 24 h; latency p95 stays within PT-01; reconcile clean |
| PERF-13 Link phase at 100k | D-link on B | Initial sync with linking | Link pages/s, matches, ambiguous → review count | 0 wrong links (audit by SKU/type), 100% of ambiguous and type-mismatch items in "Needs review"; link phase ≤ 30 min [P] |
| PERF-14 Verify / digest | After PERF-03 | Run Verify; then nightly reconcile | Digest page time, verify duration | Digest page ≤ 2 s p95; verify of 100k ≤ 60 min [P] |
| PERF-15 Two-way realtime | 1,000 products in a `two_way` relationship A↔B with `incoming_fields = [regular_price]` | Edits on B, 1/s for 15 min | B→Hub→A→all latency | p95 ≤ 2 × PT-01 p95 (two hops) [P]; 0 loops (event count = expected) |

### 6.2 Failure-injection tests (FI) — PT-06

Common setup for FI: PERF-03 job running at ≥ 25% progress, with PERF-01 realtime traffic (0.5 edits/s) and 20 orders/min on B and C (shared stock). Common pass criteria (**PT-06 invariants**), checked by the audit (§6.4) after the network drains: **0 lost events, 0 duplicate products, 0 double-applied stock deltas, rework ≤ 1 batch per destination per interruption**, job reaches `completed` (or the stated final state) without manual DB edits.

| ID | Fault | Procedure | Metrics (in addition to invariants) | Additional pass criteria |
|---|---|---|---|---|
| FI-01 Kill destination | `docker kill` B (PHP + DB) | Kill for 10 min, restart | Time to circuit open, lane `held`, target `paused (destination offline)`; drain time after restart | Other destination (C) rate drop ≤ 10%; B resumes ≤ 3 min after health probe succeeds |
| FI-02 503 storm | Fault mu-plugin on B: 503 for 100% of apply-batch for 5 min, then 50% for 5 min; once with `Retry-After: 30`, once without | Observe | AIMD trajectory (batch, concurrency), E1007 count, backoff_until | Batch and concurrency halve on first signal; `Retry-After` honoured (no request to B before it elapses); recovery to ≥ 80% of pre-fault rate within 10 min after storm ends |
| FI-03 Timeouts | Toxiproxy latency 35 s on Hub→B for 20% of requests; then `timeout` toxic | 10 min each | E1002 count, lost acks | Inbox returns stored results on retries (count of "duplicate in inbox" hits = number of timed-out-after-apply requests) |
| FI-04 Hub PHP-FPM restart | `systemctl restart php8.3-fpm` on Hub ×5 at 2-min intervals | Observe | Intake errors on Nodes, outbox backlog | Node outboxes drain; no event loss; worker (CLI) unaffected |
| FI-05 Hub worker SIGKILL | `kill -9` the worker mid-batch ×10 at random times | systemd restarts it | Rework per kill (items sent twice without a recorded failure) | Rework ≤ batch_size per destination per kill; reaper returns orphaned `processing` rows within 5 min |
| FI-06 Hub MySQL restart | `systemctl restart mysql` on Hub ×3 | Observe | Worker exit codes, transaction rollbacks, counters vs recount | Counters equal `wp svmp jobs recount` exactly; job resumes ≤ 5 min |
| FI-07 Destination MySQL restart | Restart B's MySQL ×3 during apply | Observe | E5001 rate | Apply transactions (stock + inbox) never half-applied |
| FI-08 Disk full | (a) B uploads on a 2 GB loopback FS filled to 100% during media; (b) Hub DB volume filled to 98% | Observe, then free space | Error codes, states | (a) Fields unaffected; media → `partial`/retry; no corrupted attachments. (b) Job `paused (hub_storage)`; no partial batch commits; resumes after space freed |
| FI-09 Clock skew | libfaketime on B: +299 s, then +301 s; separately skew the Hub worker host by +120 s vs DB host | 10 min each | E2002 count; lease behaviour | +299 s accepted; +301 s → E2002, target `paused` with admin hint; worker-host skew does not break leases (DB time used) |
| FI-10 Network partition | Toxiproxy `down` Hub↔B for 30 min; plus `reset_peer` after response headers on 10% of applies (lost ack) | Observe | Probe results, circuit state, duplicate-inbox hits | Lane `held` then drains in order; lost acks produce no double apply |
| FI-11 Runner stopped | Stop Hub daemon and disable cron safety net for 15 min | Observe UI and states; restart | Time to `stalled`; time to resume | Overlaps REC-02: stalled ≤ 3 min; recovered ≤ 2 min (PT-07); realtime still drained by AS fallback (report latency) |
| FI-12 Source down | (a) A down during Discover for 10 min; (b) A down during Transfer beyond a test job timeout (`SVMP_JOB_TIMEOUT=900` test config) | Observe; restore A; resume | States, error codes | (a) Target paused (source unreachable), resumes at the same cursor. (b) Job `failed` with E5005, "Resume" continues from checkpoint with ≤ 1 batch rework |
| FI-13 429 with Retry-After | Fault mu-plugin: 429 `Retry-After: 120` on B for 5 min | Observe | Requests to B during backoff | 0 requests to B before Retry-After elapses (cap 1 h); realtime to B waits, not dropped |
| FI-14 Poison items | 50 products on A crafted to throw in B's adapter (fault hook) and 5 parents with 300 variations | Observe | `needs_admin` count; time-budget hits (E1008) | Exactly the 50 items go `needs_admin`; others unaffected; large parents complete via chunked apply; job `completed_with_errors` |
| FI-15 Plugin upgrade mid-job | Deploy a new plugin build with a schema migration on Hub during Transfer | Observe | Maintenance-lock duration; 503s | Job resumes after lock; checkpoints readable; ≤ 1 batch rework |

### 6.3 Concurrency tests (CONC)

| ID | Setup | Procedure | Metrics | Pass criteria |
|---|---|---|---|---|
| CONC-01 Simultaneous jobs | A and C each have D-100k-sized catalogues (C a re-SKUed copy); B empty | Jobs A→B and C→B at the same time, then add A→C | Per-job rate; B parallel applies (never above Node admission limit); fairness | B never exceeds `node_max_parallel_applies`; each job's rate within ±20% of the other [P]; PT-03 on B holds |
| CONC-02 Realtime during bulk (PT-05) | PERF-03 running | PERF-01 realtime mix at 1 edit/s + 20 orders/min on B/C for the whole job | Realtime e2e latency p50/p95 per class; slot usage per class | Realtime p50 ≤ 10 s and p95 ≤ 60 s; bulk never occupies all C slots when C ≥ 2 |
| CONC-03 Stock at volume during bulk | Shared stock, 1,000 hot products, PERF-03 running | 50 orders/min per store on A, B, C for 1 h (Black-Friday pattern); 2% refunds | Stock ledger per product; stock delta latency | Final stock on every store = expected ledger (0 drift); 0 double-applied deltas; stock delta p95 within PT-05 |
| CONC-04 Two-way conflicts at volume | 1,000 products in `two_way` A↔B (`incoming_fields = [regular_price, sale_price]`), `source_wins` and separately `latest_wins` | 200 products edited on A and B within the 30 s window; 800 edited on one side only; repeated 3 times | Conflicts created; resolution outcomes; event counts per product | Conflicts = exactly the overlapping set; non-overlapping edits propagate without conflict; final values match policy on all stores; event count per edit bounded (no loops) |
| CONC-05 One-way reverse edits at volume | One-way A→B, 5,000 products | Edit 2,000 source-controlled fields on B via REST/WP-CLI | E2010 count, Drift flags, propagation | 0 changes propagated to A or C; 2,000 Drift flags; no dead-letters created |
| CONC-06 Competing workers | Hub daemon + cron loop + a second Hub host running the worker against the same DB | PERF-03 job | Double-claims (same delivery sent by two workers within its lease), lock_token conflicts | 0 double-claims within a valid lease; throughput not lower than single worker |
| CONC-07 Admin actions under load | PERF-03 running | Every 2 min for 1 h: pause/resume, change a rule excluding 5% of products, cancel and restart a second small job | State transitions, excluded counts | Every state transition recorded with time; newly excluded items `excluded`, never back-filled when re-included; counters consistent with recount |
| CONC-08 Source bulk edit during initial sync | PERF-03 at 50% | Bulk price edit of 10,000 products on A (both already-sent and not-yet-sent ranges) | `skipped_stale` count; final values on B | All 10,000 final values on B equal A; bulk items superseded counted as skipped; verify clean |
| CONC-09 Many dashboard tabs | PERF-03 running, 20 tabs from 3 admin users | 30 min | Hub CPU attributable to polling; progress p95 | PT-08 holds; Hub CPU increase ≤ 5 percentage points vs 1 tab [P] |

### 6.4 Recovery tests (REC)

| ID | Setup | Procedure | Metrics | Pass criteria |
|---|---|---|---|---|
| REC-01 Resume after worker crash | PERF-03 at 40% | Kill worker (SIGKILL) and keep it down 6 min; restart | Checkpoint before/after; items re-sent | Resumes from checkpoint; rework ≤ 1 batch per destination |
| REC-02 Stalled detection (PT-07) | PERF-03 running | Stop all Hub runners at T0; restart at T0 + 10 min | `stalled` timestamp; UI text; `queued`→`running` timestamp; first progress after restart | `stalled` at ≤ T0 + 3 min with reason "background runner not running"; UI shows it within one poll; first progress ≤ 2 min after restart |
| REC-03 Lease lost | Two workers; PERF-03 running | `SIGSTOP` worker 1 for 4 min (lease expires), then `SIGCONT` | Late results from worker 1 | Worker 2 takes over; worker 1's late writes are rejected by `lock_token` guard; counters not double-counted |
| REC-04 Full Hub reboot | PERF-03 at 60% | `reboot` the Hub host | Time to resume; rework | Resumes without admin action; ≤ 1 batch rework per destination |
| REC-05 Restart from scratch | Completed PERF-03 job | "Restart from scratch" | Products on B before/after; new deliveries | 0 new products on B; all items `skipped_stale` or no-op `succeeded`; duration report |
| REC-06 Resume failed job | Output of FI-12b | Click "Resume" | Same | Continues from checkpoint; completes |
| REC-07 Counter accuracy | After FI-05 and FI-06 | Run `wp svmp jobs recount` | Difference | Counters equal recount exactly (0 difference) |
| REC-08 Verify repairs drift | Completed PERF-03; then modify 500 products on B by direct SQL (price) and delete 50 copies | Run Verify | Detected and re-queued counts | 550 detected; repaired once automatically; report lists any remaining |
| REC-09 Maintenance window | Window on B starting during PERF-03 for 20 min | Observe | Time from window start to last bulk request; realtime latency during window | Bulk stops within one batch (≤ 25 s) after window start; realtime meets PT-01 during window; bulk resumes automatically at window end |
| REC-10 Hub restore from backup (stretch) | Hub DB backup at 30% of job; restore at 60% | Restore, run reconcile | Convergence | No duplicate products; reconcile converges; documented manual steps ≤ those in operations guide |

### 6.5 Invariant audit (`wp svmp-test audit`) [P]

Run on Hub and every Node after each test, once all lanes are idle:

| Invariant | Check |
|---|---|
| No lost events | Every source outbox row with `sent` status has a Hub `svmp_events` row; every Hub event has one delivery per routed destination; every non-excluded delivery is final or `needs_admin` with a reason |
| No duplicate products | For each destination: `SELECT sku, COUNT(*) … GROUP BY sku HAVING COUNT(*) > 1` = 0 for synced SKUs; each GPID maps to exactly one local ID (`svmp_local_map` and `_svmp_gpid`) |
| No double-applied stock | For each stock target: final stock = baseline + Σ unique deltas (by `event_id`) applied; inbox shows each stock `event_id` once |
| Rework | Items whose fields were sent more than once without a recorded failed attempt in between, per destination per interruption |
| Field correctness | Digest comparison source vs destination for the job scope (hash per GPID, excluded fields ignored) |
| Excluded fields untouched | For destinations with exclusions: values equal the pre-test snapshot |
| Counters | Job counters equal recount |

---

## 7. Execution order

1. Smoke on D-1k (all PERF tests at small scale, CI) → fix obvious issues.
2. PERF-09 (query plans) with synthetic rows, before any long run.
3. PERF-03, PERF-04, PERF-07, PERF-08 on R1 (×3 each).
4. CONC-02, CONC-03 (realtime under bulk).
5. FI-01…FI-15, REC-01…REC-09 (each once at volume; FI-05/REC-02 ×3).
6. PERF-06, CONC-01, CONC-04…CONC-09.
7. PERF-01, PERF-12 (soak), PERF-05 (media), PERF-13/14/15.
8. R2 runs (PERF-11) and R3 PT-01 run in cron-loop mode.
9. PERF-04b if the variable-product claim is wanted.

Estimated calendar time: ~3–4 weeks of environment time including repeats [P].

---

## 8. Defect handling during performance testing

- A failed PT invariant (PT-06) is **Critical**: stop the series, fix, re-run the failed test and every FI test.
- A missed numeric target (PT-02/03/05) is **High**: profile (dedicated profiling run), record the bottleneck, decide with the owner whether to fix or adjust the target (D-09). Targets are never relaxed silently.
- Any regression > 20% versus the previous accepted run fails the weekly perf job (test-strategy §7 rule kept).

---

## 9. Result reporting template

One record per test run, stored under `docs/testing/results/<date>-<test-id>-run<n>.md` [P]:

```markdown
# <TEST-ID> run <n> — <PASS | FAIL | REPORT>
- Date/time (UTC): …            Operator: …
- Environment: R1 | R2a | R2b | R3   (host specs as measured: vCPU, RAM, disk, FPM workers)
- Versions: WP …, WC …, Action Scheduler …, PHP …, MySQL …, Redis …, plugin commit …
- Active plugins on each site: …
- Dataset: D-… (snapshot sha256 …)   Preset: …   Lane caps: …
- Network: base RTT …, toxics: …     Clock offsets at start: …
- Faults injected (time, type, duration): …

## Results
| Metric | Target | Run value | Notes |
|---|---|---|---|
| … | … | … | … |

- Sustained rate window: <1% mark time> → <99% mark time>
- Phase durations: Discover … / Link … / Fields … / Media … / Verify …
- Peak memory: worker … MB, apply-batch … MB; max request duration … s (endpoint)
- Hub CPU avg/max …; destination CPU avg/max …; storefront p95 TTFB baseline … / during …
- Invariant audit: lost events 0 | duplicates 0 | double stock 0 | rework … items | counters ok

## Graphs
- Rate over time, lane batch × concurrency over time, latency histogram, CPU/memory (links to Grafana snapshots)

## Observations and bottlenecks
- …

## Deviations from procedure
- …
```

A **summary table** per release candidate lists every test ID with the worst-of-3 result and links to the records.

---

## 10. Exit criteria for claiming "supports 100k products"

The claim may appear in the plugin's documentation, readme or marketing **only** when all of the following hold (canonical §20):

1. **PT-02:** PERF-03 passes (≥ 12 simple products/s sustained, fields only, 1 destination) on R1 in 3 of 3 runs, with run spread ≤ 15%.
2. **PT-03:** PERF-07 passes in 3 of 3 runs; PERF-06 Hub CPU criterion passes.
3. **PT-04:** PERF-08 passes, and no request > 25 s was observed in any PERF/CONC run.
4. **PT-05:** CONC-02 passes in 3 of 3 runs.
5. **PT-06:** FI-01…FI-15 and REC-01, REC-04 pass with all invariants (0 lost, 0 duplicates, 0 double stock, ≤ 1 batch rework).
6. PERF-04 passes for the variable-product rate. **To claim "100k variable products"**, PERF-04b must also pass; otherwise the claim is limited to "100,000 simple products and 20,000 variable products with 6 variations each".
7. PT-07 (REC-02) and PT-08 (PERF-10) pass — not required by canonical §20 for the claim, but required for release [P].
8. Results are **published** with the environment (R1 spec, versions, dataset, preset) and the measured numbers, including media throughput (PERF-05) reported separately, and the R2 results (PERF-11) shown as "shared hosting: measured X items/s".
9. Owner sign-off on D-09.

**Claim wording template** [P]:

> "Tested with 100,000 simple products (plus 20,000 variable products × 6 variations) synchronised to one destination on the reference environment R1 (Hub 4 vCPU / 8 GB, destinations 2 vCPU / 4 GB): fields completed at N products/s (H h M m); images are transferred in a separate phase (measured X images/s). Results depend on your hosting and plugins; see the published test report."

The claim is withdrawn if a later release regresses PERF-03 or CONC-02 by more than 20% until the regression is fixed or the published numbers are updated.

---

## 11. Sources

- Canonical spec v1.2 §17–§21 (internal) — `docs/architecture/canonical-spec.md`
- WooCommerce Smooth Generator — https://github.com/woocommerce/wc-smooth-generator ; announcement https://developer.woocommerce.com/2024/12/10/smooth-generator/ ; Packagist https://packagist.org/packages/woocommerce/wc-smooth-generator
- WooCommerce developer tools — https://developer.woocommerce.com/docs/getting-started/developer-tools/
- Grafana k6 metrics and thresholds — https://grafana.com/docs/k6/latest/using-k6/thresholds/ ; k6 results/metrics (mirror) https://www.mintlify.com/grafana/k6-docs/using-k6/metrics
- WooCommerce 11.0 (bundles Action Scheduler 4.0.0) — https://developer.woocommerce.com/2026/08/04/woocommerce-11-0/
- Action Scheduler performance — https://actionscheduler.org/perf/ ; WP-CLI — https://actionscheduler.org/wp-cli/
- MySQL InnoDB purge configuration (history list) — https://dev.mysql.com/doc/en/innodb-purge-configuration.html
- MDN Page Visibility API — https://developer.mozilla.org/en-US/docs/Web/API/Page_Visibility_API
- MDN If-None-Match — https://developer.mozilla.org/docs/Web/HTTP/Headers/If-None-Match
- Further research sources: see `docs/architecture/background-processing-and-performance.md` §15
