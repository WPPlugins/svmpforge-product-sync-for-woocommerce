# Test Strategy

- **Version:** 0.2 (proposed)
- **Date:** 2026-10-16
- **Status:** Proposed. Reviewed with gate G5 (architecture approved).
- **Binding source:** [`docs/architecture/canonical-spec.md`](../architecture/canonical-spec.md) **v1.2-draft** (cited as **CS §n**), including Part B §15–§21, and [`spec-review-resolutions.md`](../architecture/spec-review-resolutions.md); business rules BR-### from [`synchronization-engine.md`](../architecture/synchronization-engine.md); compatibility details in [`compatibility-matrix.md`](../compatibility/compatibility-matrix.md) (its §8 test matrix is the release checklist; §9 below summarises how CI runs it). Related: [`test-cases.md`](test-cases.md) (TC-### and the TC-MODE/FX/JOB/PRIO/AIMD/PROG/UI families), [`performance-test-plan.md`](performance-test-plan.md) (**PTP**: PERF-*, FI-*, CONC-*, REC-* at volume on R1), [`../architecture/background-processing-and-performance.md`](../architecture/background-processing-and-performance.md) (BPP), [`../architecture/sync-modes-and-field-rules.md`](../architecture/sync-modes-and-field-rules.md) (SMF), [`../development/plugin-structure.md`](../development/plugin-structure.md) (tooling, environments; its §13 issues are resolved in CS v1.2), [`../development/development-roadmap.md`](../development/development-roadmap.md) (when each suite is built).
- **Labels:** [V] verified via official sources (see [Sources](#sources)) · [K] working knowledge, re-verify · [P] proposal.

## 1. What we must prove

The product is a distributed system built on WordPress. The tests must prove, in order of importance:

1. **No data loss:** temporary failures never lose an event (CS §5.3 rule 5 durable capture, §6.1 outbox, §7 retries).
2. **No duplication:** retries and duplicate deliveries never create a second product or apply a stock delta twice (CS §5.3 rules 3 and 4d: inbox + stock write in one transaction, `stock_seq`, E3401).
3. **No loops** (CS §5.3 rule 4).
4. **Correct data:** every v1 field, term, media item and variation arrives as on the source, through WooCommerce CRUD, and **every field a destination excludes stays untouched** on that destination, for every field type and on every path (realtime, full snapshot, link, verify, reconcile) (CS §16; TC-FX-*).
   - **Modes hold:** one-way reverse edits never reach the source (E2010, Drift); two-way changes travel only for `incoming_fields` and never loop (CS §15; TC-MODE-*).
   - **Resumability:** jobs of 100k+ products survive crashes, restarts and closed browsers, resume from checkpoints with ≤ 1 batch rework, and are detected when stalled (CS §17, §18.2; TC-JOB-*, PTP FI/REC).
5. **Isolation:** one failing website never blocks the others (CS §6.3 lanes, §7 circuit breaker).
6. **Security:** only paired sites can send or receive, and responses are authentic; no SSRF, XSS, CSRF, privilege escalation, clone impersonation, secret leakage or customer-data leakage (CS §9).
7. **Operability:** every delivery and job has a status and history; progress is server-side and accurate; failures are actionable (CS §6.1, §11, §19; TC-PROG-*).
   - **Bounded load:** no destination is overloaded and bulk work never starves realtime (CS §18.3–§18.4; TC-PRIO-*, TC-AIMD-*, PTP PERF-07, CONC-02).
8. **Scale and accessibility:** PT-01…PT-08 on R1 (CS §20, §7 below) and WCAG 2.2 AA.

## 2. Test levels

| Level | Purpose | Tools | Runs in | Owner |
|---|---|---|---|---|
| **Unit** (U) | Pure logic with no WordPress: backoff and jitter, canonical request and HMAC, nonce window, rule resolver (4-level inheritance, exclusions win, provenance), payload filter, conflict detector, digest comparer, field hashing and state merge, AIMD controller, weighted-slot planner, token bucket, load-hint parser, progress percent/rate/ETA rules, job state machine, ULID format, error classifier, status transitions | PHPUnit 9.6/10 with `yoast/phpunit-polyfills` [V for polyfills in WP tests]; Jest for JS | Every PR | Developers |
| **Integration** (I) | Code that touches WordPress/WooCommerce on one site: listeners on real hooks, WC CRUD apply, dbDelta and migrations, REST routes and `permission_callback`, capabilities, Action Scheduler actions, Site Health, WP-CLI | WordPress PHPUnit test suite (`WP_UnitTestCase`, scaffolded with `wp scaffold plugin-tests` [V]) with WooCommerce loaded in the bootstrap; WooCommerce test helpers (`WC_Unit_Test_Case`, `WC_Helper_Product`) copied from WooCommerce's test framework or from a packaged extract [V for the packaged extract's existence; K for current compatibility] | Every PR (reduced matrix); nightly (full matrix) | Developers |
| **Contract** (C) | The wire format between Hub and Nodes: request/response JSON schemas, per-event results, error codes, signing vectors (good and bad), schema-version negotiation | PHPUnit against REST routes using `WP_REST_Request` in-process; shared JSON fixtures under `tests/contract/fixtures`; the same fixtures drive JS mocks | Every PR | Developers |
| **Single-site E2E** (S) | Admin UI and WooCommerce touch-points in a real browser | Playwright with `@wordpress/e2e-test-utils-playwright` (`admin`, `requestUtils` fixtures) [V]; WooCommerce Playwright utilities where helpful (`@woocommerce/e2e-utils-playwright`) [V for existence; K for API]; wp-env | Every PR (smoke), nightly (full) | QA + developers |
| **Network E2E** (N) | Hub + 3 Nodes behaviour end to end | Playwright + WP-CLI helpers against the Docker Compose network (plugin-structure §9.3) | Nightly; before each gate demo | QA |
| **Fault injection** (F) | Functional behaviour under outages, slowness, skew, duplicates, reordering, worker kills, stalled runners, lease loss (§6) | Toxiproxy [K] between proxy and sites; `OffsetClock` / dev clock offset; fault mu-plugin that forces HTTP codes, load hints and slow applies | Nightly; 24 h soak before G10 and G15 | QA |
| **Load / performance** (P) | PT-01…PT-05, PT-08 on R1: PERF-01…PERF-15 (§7, PTP §6.1) | k6, Prometheus/Grafana exporters, `wp svmp perf snapshot`, MySQL slow log and `EXPLAIN ANALYZE`, Playwright for polling (PTP §3) | D-1k nightly smoke, D-10k weekly, R1 in Phase 10 and per RC | QA + performance engineer |
| **Failure injection at volume** (F) | PT-06: FI-01…FI-15 (PTP §6.2) | As above + `docker kill`/`systemctl`, libfaketime, loopback disk-full | Phase 10 and per RC | QA + performance engineer |
| **Concurrency** (CC) | PT-05 and correctness under contention: CONC-01…CONC-09 (PTP §6.3) | As above | Phase 10 and per RC (smoke subset nightly) | QA |
| **Recovery** (R) | PT-06/PT-07: REC-01…REC-10 (PTP §6.4) | As above; invariant audit | Phase 10 and per RC (REC-01/02 smoke nightly) | QA |
| **Security** (X) | Threat-model driven tests | Contract tests with malicious inputs; Playwright XSS payloads; SSRF fixture server; static: PHPCS security sniffs, PHPStan, Plugin Check; optional Semgrep rules for WordPress [K]; external review | Every PR (static); nightly (dynamic); Phase 10 review | Developers + reviewer |
| **Accessibility** (A) | WCAG 2.2 AA | `@axe-core/playwright` with tags `wcag2a`, `wcag2aa`, `wcag21aa`, `wcag22aa` [V]; manual keyboard and screen-reader passes | Nightly (axe); each UI gate (manual) | QA + designer |
| **Compatibility** | Version and environment matrix (§9) | CI matrix + network env with variable PHP/WP/WC images | Nightly (rotating cells), pre-release (all) | QA |
| **Upgrade/migration** | Upgrades from each released version with data | Snapshot DBs per release; scripted upgrade | Pre-release | Developers |
| **Regression** | Everything above | Full suite | Pre-release; after every fix in beta | QA |
| **Manual exploratory** (M) | Workflows, copy, edge cases | Charters per phase | Each gate | QA + owner |

### 2.1 Test design rules

- **Every bug fix adds a test** at the lowest level that reproduces it.
- **Determinism:** time comes from the `Clock` interface; randomness (jitter, IDs) is seedable in tests; network tests wait on conditions (delivery reaches status X), never on fixed sleeps.
- **Test data through WooCommerce APIs** (helpers, CRUD), never SQL, except tests that deliberately bypass CRUD (TC-039, TC-105).
- **Isolation:** integration tests run in transactions rolled back per test (WP test suite default); custom tables are truncated in `tear_down` because `dbDelta`-created tables are not covered by temporary-table tricks [K].
- **Traceability:** each automated test names its TC ID (`@testdox TC-063 …` or the Playwright test title), so CI reports map to the catalog and to the owner acceptance criteria (test-cases §3).

## 3. Unit and integration specifics

**Integration bootstrap:** load WordPress test suite → load WooCommerce (from `WC_DIR`, installed by `bin/install-wp-tests.sh` extension) → install WooCommerce tables (`WC_Install::install()` [K]) → load the plugin → set the role per test class (`hub`, `node`, `hub_node`).

**Fakes:**

| Fake | Used for |
|---|---|
| `FakeHub` | Node tests: records `/hub/events` requests via the `pre_http_request` filter [K] and returns scripted results |
| `FakeNode` | Hub dispatcher tests: scripted `/node/apply` responses (200, 503, 422, timeout, malformed) |
| `FrozenClock`, `OffsetClock` | Backoff, retention, skew, conflict windows |
| `InMemoryScheduler` | Assert Action Scheduler calls without running them; real AS used in a subset of tests |
| `FakeNode` load profiles | Scripted `X-Svmp-Load` hints, 429 with/without `Retry-After`, slow p95, `incomplete: true` apply-batch results (TC-AIMD-*) |
| `FakeRunner` / `WorkerHarness` | Runs `wp svmp worker` iterations in-process with a `FrozenClock` and DB time; simulates expired leases and missing runner heartbeat (TC-JOB-08, TC-236…TC-241) |

**Key integration areas:** each hook in CS §5.4 (verifies our [K] assumptions about signatures on each WooCommerce version in the matrix); ApplyContext suppression; coalescing at `shutdown`; CRUD apply updates lookup tables; apply only present keys (TC-FX-*); apply-batch budgets and efficiency (TC-AIMD-11, TC-244); counters updated in the same transaction as delivery status changes (TC-JOB-12); keyset discovery without OFFSET (TC-JOB-17); transaction rollback in intake; capability checks on every route (generated test over the route registry, TC-141).

## 4. Contract tests

- **Envelope schema 1** (CS §5.2): valid and invalid fixtures for each event type (§5.1).
- **Per-event intake results:** `accepted{gpid,gvids} | duplicate{gpid} | rejected{code}` (CS §6.1); batch limits 20 events / 1 MB and 413 splitting.
- **Apply:** `phase: "fields"` and `phase: "media"` requests with `target_local_id` and `refs`; results `applied | skipped_stale | skipped_excluded | failed` (+ `partial` for media); in-progress duplicate → 503 `SVMP-E1006` (CS §6.5).
- **Signing vectors:** a JSON file with secret, method, REST_ROUTE, canonical query, timestamp, nonce, body and expected signature (CS §9.2), plus **response-signature vectors** (request nonce + status + sha256(body)). Pairing vectors: X25519 key pairs, transcript, HMAC(code, transcript), HKDF output. Both the PHP code and any future non-WordPress Hub (CS §2) must pass the same vectors.
- **Negative vectors:** each `SVMP-E2xxx` case (CS §11).
- **Version skew:** Hub on schema S accepts S and S-1; Nodes one minor version older are supported; older → `SVMP-E5003` and lane held (CS §12, TC-178).
- **v1.2 contracts:** events with changed-field values plus `field_hashes` (CS §5.3 rule 1); `POST /node/apply-batch` (≤ 25 items, ≤ 2 MB, per-item results, `incomplete: true` with E1008); `X-Svmp-Load` header grammar (TC-AIMD-13); `GET /node/product/{id}/snapshot`; discover/export endpoints once named (BPP §14 I-4); E2010 rejection shape; admin `GET admin/jobs?state=active` and `GET admin/jobs/{id}/progress` with `ETag` / 304 (TC-PROG-01/02).
- Fixtures are versioned with the envelope `schema`; changing a fixture requires a changelog entry.

## 5. Multi-site network E2E

**Topology:** Hub `hub.test`, Nodes `node-a.test`, `node-b.test`, `node-c.test` (+ optional `node-d.test` for TC-053), each with its own DB, Action Scheduler runner and TLS via the local CA (plugin-structure §9.3).

**Harness:**

- Global setup: `net:reset` → install WooCommerce → `net:pair` → seed profile → wait until all sites `online`.
- Helpers: `createProductOn(site, data)` via the WC REST API with application passwords (test only) or WP-CLI; `waitForDelivery(event_id, site, status, timeout)` polling the Hub admin API; `expectProductOn(site, gpid, fields)`.
- UI assertions run against the Hub console and Node screens with Playwright; data assertions through WP-CLI/REST to avoid flaky UI reads.
- Each test cleans up by GPID, or the suite resets the network between groups.

**Core scenarios:** create/update/delete across 3 Nodes; each Node as origin; relationships in one-way and two-way modes with each `local_edit_policy` (TC-MODE-*); per-destination exclusions for every field type (TC-FX-*); shared-stock concurrency with `stock_seq` rebasing; conflicts resolved through the source; deletion policies; an initial sync job of D-1k with pause, cancel, crash and stalled recovery (TC-JOB-*); realtime during bulk (TC-PRIO-*); disconnect (Detached) and re-adopt; clone of a Node; notifications (Mailpit and webhook sink); add a 4th site via the setup wizard.

## 6. Fault injection

| Fault | How | Expected behaviour (CS ref) | TCs |
|---|---|---|---|
| Node down (container stopped) | `docker stop node-c` | Lane `retry_scheduled` → circuit open → `held`; `offline` once there has been no contact for 3 min **and** a probe fails; others unaffected; drain in order on recovery (§7) | TC-064, TC-065, TC-071 |
| Node runner stopped, REST up | Stop `runner-c` only | "Background runner may be missing"; lane not held (§7) | TC-071 |
| PHP fatal after product save | Fault hook fatals before `shutdown` | `collecting` row promoted by the 5-min sweep (§5.3 rule 5) | TC-217 |
| Crash inside stock apply | Kill between stock write and commit | Transaction rolled back; retry applies once (§5.3 rule 3) | TC-215 |
| Tampered response | Toxiproxy/body rewrite on the response | Response signature fails; not acked (§9.2) | TC-205 |
| Hub down | Stop hub | Node outboxes keep rows; no loss; catch-up after restart (§6.1) | TC-040 |
| HTTP 503 / 500 / 502 / 504 | Fault mu-plugin on Node | Temporary, backoff with jitter (§7) | TC-056 |
| 429 with `Retry-After` | Fault mu-plugin | Honour, cap 1 h (§7) | TC-061, TC-024 |
| Timeouts | Toxiproxy `latency` / `timeout` | `SVMP-E1002`, retry (§11) | TC-057 |
| Connection reset after the Node applied (lost ack) | Toxiproxy `reset_peer` / `limit_data` on the response | Retry → inbox returns previous result; no duplicate (§6.5) | TC-063 |
| Duplicate while still applying | Two parallel sends of one delivery | 503 `SVMP-E1006`, retried (§6.5) | TC-209 |
| Worker dies while `processing` | Kill the AS runner mid-dispatch | Reaper returns delivery to `pending` after 5 min (§6.4) | TC-200 |
| Duplicate delivery | Replay a captured signed request (new nonce) | Inbox dedupe (§5.3 rule 4d) | TC-097, TC-049 |
| Out-of-order delivery | Hold v1 in toxiproxy, let v2 pass; variation before parent | Ordering key = parent GPID; `skipped_stale` for late lower versions; E3301 temporary while parent not final (§5.3 rule 2, §6.3, §7) | TC-066, TC-070, TC-077 |
| Clock skew | `SVMP_DEV_CLOCK_OFFSET` ±299/±301 s; libfaketime on one container [K] | Within skew accepted; beyond → `SVMP-E2002` with admin hint (§9.2); whole lane `held` (reason `auth`), no delivery dead-lettered one by one (§7) | TC-016, TC-017, TC-229 |
| DB lock / deadlock | Hold a row lock on `svmp_deliveries` from a second connection | `SVMP-E5001` temporary; retried (§11) | (part of TC-048) |
| PHP fatal mid-apply | Fault hook throws inside adapter | `SVMP-E5002`; no partial product without status; inbox not marked applied | TC-048 variant |
| Cron stopped | Stop runner container | Site Health warns; heartbeat stale; nothing lost | TC-072 |
| Rate limit pressure | Burst generator | 429s, eventual success | TC-024 |
| Hub worker killed mid-job | `kill -9` the `wp svmp worker` during Transfer | Resume from checkpoint, ≤ 1 batch rework; reaper returns orphaned `processing` rows (§17.3, §18.2) | TC-JOB-05 (FI-05, REC-01) |
| All Hub runners stopped | Stop daemon and cron | Job `stalled` ≤ 3 min with reason; recovered ≤ 2 min after restart (§17.2, §18.2) | TC-JOB-08, TC-JOB-09 (REC-02, FI-11) |
| Lease lost | `SIGSTOP` one of two workers past the lease | Other worker takes over; late writes rejected; E5004 (§18.2, §21) | TC-JOB-16 (REC-03) |
| Source down during a job | Stop A during Discover / Transfer | Target paused; beyond the job timeout `failed` E5005, resumable (§17.2) | TC-JOB-15 (FI-12, REC-06) |
| Destination overload signals | Fault mu-plugin: 429/503 storms, slow p95, `X-Svmp-Load` with `m > 85` | AIMD halves capacity, honours `Retry-After`, recovers additively; E1007 (§18.4) | TC-AIMD-01…05 (FI-02, FI-13) |
| Apply over budget | Slow adapter or memory-heavy item on B | `incomplete: true` (E1008), remainder re-queued, no request > 25 s (§18.4) | TC-JOB-24, TC-AIMD-11 (FI-14) |
| Stale rule cache on a destination | Mode changed between edit and push | E2010 at the Hub, not dead-lettered, Drift; lane not held (§15, §21) | TC-MODE-04, TC-MODE-21 |

The at-volume versions of these faults (with a 100k job and realtime traffic running, three runs, invariant audit) are FI-01…FI-15 and REC-01…REC-10 in PTP; see §7.

**Soak:** 24 h on the network with a random fault schedule (one fault active at a time, 10 % of the time), random edits/orders and one D-1k resync job restarted every 4 h. Pass: invariant audit clean (zero lost events, zero duplicates, zero double-applied stock, excluded fields untouched, counters equal recount), reconciliation clean at the end. The R1 soak is PERF-12.

## 7. Performance, load, failure-injection, concurrency and recovery

The detailed plan is [`performance-test-plan.md`](performance-test-plan.md) (PTP). It **supersedes** the provisional targets and the 2 vCPU reference hardware of this section's v0.1 (BPP §14 I-9). This section defines how those tests fit the strategy; it does not repeat their procedures.

### 7.1 Test levels and ID families

| Level | IDs (PTP §6) | What it proves | Pass rule |
|---|---|---|---|
| **Load / performance** (P) | PERF-01…PERF-15 | Throughput, latency, storefront impact, memory, query plans, progress cost on R1; R2/R3 behaviour reported | Numeric PT target, worst of 3 runs (PTP §5) |
| **Failure injection at volume** (F) | FI-01…FI-15 | PT-06 invariants while a 100k job and realtime traffic run: destination killed, 503 storm, timeouts, Hub FPM/worker/MySQL restarts, disk full, skew, partition, runner stopped, source down, 429, poison items, upgrade mid-job | 0 lost events, 0 duplicate products, 0 double-applied stock deltas, ≤ 1 batch rework per destination per interruption |
| **Concurrency** (CC) | CONC-01…CONC-09 | Simultaneous jobs, realtime during bulk (PT-05), stock at volume, two-way conflicts and one-way reverse edits at volume, competing workers, admin actions under load, source bulk edit during sync, many dashboard tabs | As stated per test; invariants always |
| **Recovery** (R) | REC-01…REC-10 | Resume after crash, stalled detection (PT-07), lease loss, Hub reboot, restart from scratch, resume after failure, counter accuracy, verify repairs drift, maintenance windows, Hub restore | As stated per test; invariants always |

Functional versions of the same behaviours (small data, deterministic, every night) are TC-JOB-*, TC-PRIO-*, TC-AIMD-*, TC-PROG-* and the fault table in §6. PTP tests are the at-volume evidence; they never replace the functional cases.

**Invariant audit:** `wp svmp-test audit` (PTP §6.5) runs after every PERF, FI, CONC and REC test and after the 24 h soak (§6): no lost events, no duplicate products, no double-applied stock, rework count, field correctness by digest, excluded fields untouched, counters equal recount.

### 7.2 Targets (CS §20, provisional until D-09/D-31)

| ID | Target (R1, healthy destination) | Primary tests | Functional cases |
|---|---|---|---|
| PT-01 | Realtime source save → destination applied: p50 ≤ 5 s, p95 ≤ 30 s with server cron on source and Hub; without source cron best effort, reported | PERF-01 (PERF-02, PERF-15) | TC-054, TC-240 |
| PT-02 | 100,000 simple products, fields only, 1 destination: ≥ 12 products/s sustained; 100k variable × 6 variations: ≥ 3 parents/s | PERF-03, PERF-04, PERF-04b | TC-JOB-01, TC-JOB-17…TC-JOB-19 |
| PT-03 | During bulk: destination storefront p95 TTFB degrades ≤ 25 %, destination CPU average ≤ 70 %, Hub CPU < 75 % | PERF-07, PERF-06 | TC-AIMD-*, TC-244 |
| PT-04 | Worker peak memory ≤ 256 MB; no single request > 25 s | PERF-08 (all runs) | TC-236, TC-AIMD-11, TC-JOB-24 |
| PT-05 | While bulk runs, realtime p95 latency within 2 × PT-01 | CONC-02 (CONC-03, CONC-08) | TC-PRIO-01…TC-PRIO-03 |
| PT-06 | Faults: 0 lost events, 0 duplicate products, 0 double-applied stock deltas; resume with ≤ 1 batch rework per destination | FI-01…FI-15, REC-01, REC-04 (CONC-06) | TC-JOB-05, TC-JOB-16, §6 table |
| PT-07 | Stalled job detected ≤ 3 min; recovered ≤ 2 min after the runner returns | REC-02 (REC-03, FI-11) | TC-JOB-08, TC-JOB-09 |
| PT-08 | Progress request p95 ≤ 150 ms; polling ≤ 1 request / 5 s per open tab | PERF-10 (CONC-09) | TC-PROG-01…TC-PROG-10 |

No other numeric performance target applies. Older provisional numbers (end-to-end p95 ≤ 60 s, 10k to 3 Nodes ≤ 4 h, memory ≤ 128 MB above baseline, list endpoints ≤ 1.5 s) are withdrawn. Admin list endpoints are covered by PERF-09 query plans (no full scan or filesort) and reported times.

### 7.3 Environments, datasets and cadence

| When | Environment | Dataset (PTP §4.2) | Tests | Purpose |
|---|---|---|---|---|
| Every PR | CI | fixtures | Unit tests of AIMD controller, slot planner, progress/ETA maths; contract tests for apply-batch and progress | Logic correctness |
| Nightly (from Phase 7) | Compose network | D-1k | Smoke versions of PERF-01, PERF-03, PERF-10, FI-02, FI-05, FI-11, CONC-02, REC-01, REC-02 + invariant audit | Catch regressions early; not used for PT pass/fail |
| Weekly (from Phase 7) | Perf runner (≥ R3-like) | D-10k | PERF-03, PERF-07, PERF-08, CONC-02 at small scale | Trend; **> 20 % regression vs the previous accepted run fails the job** |
| Phase 9 rehearsal (G12) | Perf runner | D-10k | PERF-03, PERF-10, PERF-13, PERF-14, FI-05, FI-11, FI-12, REC-01, REC-02, REC-05, REC-07, CONC-08 | Shake out the jobs subsystem before R1 |
| Phase 10 (G14) and every release candidate | **R1**, R2, optional R3 | D-100k, D-100kV, D-link | Full PTP catalogue in PTP §7 order, 3 runs per pass/fail test | Evidence for PT-01…PT-08 and the claim decision |

Reference environment R1 (PTP §2.1, CS §20): Hub 4 vCPU / 8 GB, PHP 8.3 FPM (8 workers), MySQL 8 on SSD, Redis, system cron + `wp svmp worker`; destinations 2 vCPU / 4 GB, PHP 8.2, 60 s request timeout, 256 MB memory. Software versions, active plugins and dataset snapshot hash are recorded in every result (PTP §9).

### 7.4 Claim rule

"Supports 100k products" may appear in documentation, readme or UI only after PT-02…PT-06 pass on R1 as defined in PTP §10, with published results and owner sign-off on D-09/D-31 (CS §20). TC-245 checks the release artefacts for premature wording. A later regression of PERF-03 or CONC-02 by more than 20 % withdraws the claim until fixed (PTP §10).

### 7.5 Defects found in performance testing

A failed PT-06 invariant is **Critical** and stops the series (PTP §8). A missed numeric target is **High**: profile, record the bottleneck, and decide with the owner whether to fix or re-baseline D-09/D-31. Targets are never relaxed silently.

## 8. Security tests

Driven by the threat model (Phase 3). Minimum set:

| Area | Tests | TCs |
|---|---|---|
| Authentication of Hub↔Node | Tampered body/route/query/method, replay (900 s nonce store), skew, unknown site, revoked key, disabled site, rotation grace, response signatures, no-store caching | TC-013 – TC-022, TC-205, TC-206 |
| Pairing | One-time code, TTL, transcript HMAC, X25519 + HKDF (code alone insufficient), re-adopt, key check value (E2009) | TC-001 – TC-012, TC-207, TC-208 |
| Authorisation | Capability matrix (six capabilities incl. `svmp_view_audit`) per route and action; route registry audit; CSRF (missing/invalid nonce); applies run without a user switch | TC-135 – TC-143, TC-222, TC-096 |
| Spoofing | `emitting_site` ≠ sender; clone with copied secrets (E2008) | TC-023, TC-032 |
| SSRF | `source_media_hosts` allow-list; private, loopback, link-local, IPv6 ULA; DNS rebinding (download pinned to resolved public IP); no redirects; downloadable-file URLs | TC-090, TC-091, TC-221 |
| File handling | MIME spoofing, polyglot images, double extensions, size limits, filename traversal | TC-088, TC-089 |
| Stored XSS across sites | Payloads in product name, SKU, attribute names, term names, error messages from remote sites, rendered in Hub console, Node screens, WC list column, notices | TC-094 + UI payload suite |
| SQL injection | Filter/sort/search parameters on admin routes; allow-listed ORDER BY | Admin API fuzz |
| Secrets and privacy | Secrets and signatures not in logs, REST, Site Health, exceptions (grep over full-run artefacts); no customer personal data in any `svmp_*` table or envelope; exporter/eraser | TC-006, TC-149, TC-193, TC-199, TC-225 |
| DoS | Rate limit, large payloads (413), deep JSON nesting, huge variation counts; apply-batch size/byte limits; load-hint header parsing of hostile values | TC-024, TC-AIMD-13 |
| New v1.2 routes | Capability checks on jobs, progress, relationships, rules and performance routes; ETag never leaks data across users; worker CLI refuses to run as a web request | TC-JOB-26, TC-PROG-09, TC-141 |
| Static | PHPCS WordPress security sniffs (escaping, nonce, prepared SQL), PHPStan, Plugin Check | CI |
| External | Independent review or penetration test in Phase 11 (hardening) | — |

## 9. Compatibility matrix

Values follow CS §3 (subject to D-10).

| Dimension | Values |
|---|---|
| PHP | 8.1, 8.2, 8.3, 8.4 |
| WordPress | 6.9 (minimum; WooCommerce's minimum at release, L-1 policy, CS §3), 7.0.x (latest), next RC when available |
| WooCommerce | 10.8 (minimum, CS §3), latest 11.x, next RC/beta |
| Database | MySQL 8.0, MariaDB 10.6, MariaDB 11.x |
| HPOS | Authoritative with sync off; authoritative with compatibility sync on; legacy posts (TC-171 – TC-173) |
| Object cache | None; Redis |
| Checkout | Classic shortcode; Cart/Checkout blocks (TC-174) |
| Multisite | Single site; sub-site as Node (TC-196) |
| Topology | Dedicated Hub; Hub + Node on one site (TC-191) |
| Environment | Behind a CDN/WAF that may strip headers; basic-auth staging [K, documented limitation if unsupported] |

**Strategy:** every PR runs the corner cells (PHP 8.1 + WP 6.9 + WC 10.8) and (PHP 8.4 + latest WP + latest WC). Nightly rotates through the full pairwise set. Pre-release runs all cells of the PHP × WP × WC grid for integration tests and a pairwise subset for network E2E.

## 10. Upgrade and migration tests

- Keep a DB snapshot (Hub and Node) from every released version, seeded with the 1k profile and deliveries in all statuses.
- For each snapshot: install the new version, run migrations, then run the network smoke suite and a reconciliation that must be clean.
- Interrupted migration (kill during a batched migration) resumes (TC-177).
- Rolling upgrade in the documented order (Hub first, then Nodes, with "Pause all" available, CS §12): Hub on N, Nodes mixed N/N−1 for 24 h; no loss; `SVMP-E5003` and a held lane only for Nodes older than N−1 (TC-178).
- Downgrade is not supported; the plugin refuses to run with a DB schema newer than its code and shows a notice [P].

## 11. Accessibility

- **Automated:** axe on every screen and every main state (empty, loading, error, dialog open, filtered), WCAG tags `wcag2a`, `wcag2aa`, `wcag21aa`, `wcag22aa` [V]. Gate: zero serious/critical.
- **Keyboard:** scripted Playwright keyboard flows (Tab/Shift+Tab/Enter/Space/Escape/arrow keys in menus and tabs) for the five core tasks (TC-154).
- **Manual each UI gate:** NVDA + Firefox and VoiceOver + Safari on S01, S03, S04, S05, S07, S15 and the new screens (Setup wizard, Jobs monitor, Job details, Performance controls, Relationships, Destination health, Reconciliation; TC-UI-12); progress live regions must not flood screen readers; zoom 200 % and 400 % reflow; Windows high-contrast mode; reduced motion; target size and focus-not-obscured checks (WCAG 2.2: 2.4.11, 2.5.8).
- Automated tools find only part of WCAG issues, so manual passes are required for sign-off.

## 12. Environments

| Environment | Purpose | Data |
|---|---|---|
| Developer wp-env | Unit, integration, single-site E2E | Small seed |
| Developer network (Compose) | Network E2E, fault injection | Small/1k |
| CI (GitHub Actions) | PR and nightly suites | Fixtures, small seed |
| Perf runner | Nightly D-1k smoke, weekly D-10k, Phase 9 rehearsal | PTP datasets (§7.3) |
| R1 / R2 / R3 | Phase 10 and every release candidate (PTP §2) | D-100k, D-100kV, D-link snapshots |
| Staging network (owner) | Beta (Phase 12) | Copy of real catalogues; staging copies trigger "Suspected copy" and are re-paired as their own sites (CS §9.5) |

No production data in CI. Staging data is handled under the owner's data rules; logs exported from staging are redacted.

## 13. CI pipeline [P]

**On every pull request** (`.github/workflows/ci.yml`):

1. `composer validate`, `composer install`; `npm ci`.
2. **PHPCS** (WPCS 3 + WooCommerce sniffs + PHPCompatibilityWP) [V].
3. **PHPStan** (WordPress extension + WooCommerce stubs) [V].
4. **PHPUnit unit** on PHP 8.1 and 8.4.
5. **PHPUnit integration + contract** on two corner cells with a MariaDB service container.
6. **JS:** `wp-scripts lint-js`, `lint-style`, `tsc --noEmit`, `test-unit-js` [V].
7. **Build** (`wp-scripts build`), then build the release zip.
8. **Plugin Check** on the built zip in wp-env: `wp plugin check svmpforge-product-sync` (static checks; runtime checks with PCP's `--require` of `cli.php`) [V]. Errors fail the build.
9. **Single-site E2E smoke** (Playwright, wp-env) including axe on two key screens.
10. Report: JUnit + coverage; TC IDs extracted to a coverage table.

**Nightly** (`nightly.yml`): full integration matrix (rotating), network E2E on Compose, fault-injection suite, D-1k PTP smoke with invariant audit (§7.3), full axe suite, Plugin Check on `main`.

**Weekly:** D-10k PTP subset (§7.3), compared to the previous accepted run (> 20 % regression fails).

**Pre-release** (`release.yml`): full matrix, upgrade suite, 24 h soak (G10, G15), Plugin Check, build and checksum. The R1 PTP series (§7.3) is a manual, recorded campaign per release candidate, not a CI job.

**Coverage goals [P]:** line coverage ≥ 85 % for `Hub/`, `Node/Applier`, `Security/`, `Transport/`, `Outbox/`; ≥ 70 % overall. Coverage is a guide; the TC catalog is the measure of completeness.

## 14. Entry and exit criteria

| Stage | Entry | Exit |
|---|---|---|
| Phase demo (G7–G12, G13 UI) | Phase features merged; CI green | Phase TCs automated and passing; no open Critical/High; from G10 the D-1k PTP smoke is green; G12 includes the D-10k rehearsal (§7.3) |
| Performance exit (G14) | G12 passed, Track U at U4, R1 ready, D-09/D-31 confirmed | PT-06 invariants hold in every FI/CONC/REC test; PT-01, PT-04, PT-07, PT-08 pass; claim allowed only if PT-02…PT-06 pass (§7.4, PTP §10); otherwise owner decides on release with a measured envelope |
| Release candidate (G15) | Feature complete, G14 passed | Full regression green; soak passed; security findings Critical/High fixed; matrix passed |
| Beta exit (G16) | RC on staging | 2 weeks with no Critical/High defects; daily reconciliation clean; a real-catalogue initial sync with clean Verify; owner acceptance tests AC-01…AC-21 (test-cases §3) pass |

## 15. Defect severity

Same as the test-case catalog: **Critical** (data loss, duplication, loop, security breach, an excluded field overwritten on a destination, a PT-06 invariant failure), **High** (wrong data or blocked sync without loss, a missed numeric PT target), **Medium** (degraded/confusing), **Low** (cosmetic). Critical defects block any gate.

## Sources

- WordPress PHPUnit / scaffold: https://developer.wordpress.org/cli/commands/scaffold/plugin-tests/ [V]
- PHPUnit Polyfills in the WordPress test suite: https://core.trac.wordpress.org/changeset/51598 and https://core.trac.wordpress.org/changeset/56421 [V]
- WooCommerce test helpers extract (`WC_Unit_Test_Case`, `WC_Helper_Product`): https://packagist.org/packages/greys/woocommerce-phpunit-framework [V for the package; compatibility K]
- WooCommerce testing docs: https://developer.woocommerce.com/docs/contribution/testing/ and https://developer.woocommerce.com/testing-extensions-and-maintaining-quality-code/ [V]
- WooCommerce Blocks E2E (Playwright on wp-env): https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce-blocks/tests/e2e/README.md [V]
- `@wordpress/e2e-test-utils-playwright`: https://developer.wordpress.org/block-editor/reference-guides/packages/packages-e2e-test-utils-playwright/ [V]
- WordPress E2E testing overview: https://developer.wordpress.org/block-editor/contributors/code/testing-overview/e2e/ [V]
- `@axe-core/playwright`: https://www.npmjs.com/package/@axe-core/playwright [V]
- `@wordpress/scripts`: https://developer.wordpress.org/block-editor/getting-started/devenv/get-started-with-wp-scripts/ [V]
- WooCommerce linting setup (sniffs): https://developer.woocommerce.com/testing-extensions-and-maintaining-quality-code/setting-up-linting/ [V]
- PHPStan WordPress: https://packagist.org/packages/szepeviktor/phpstan-wordpress [V]; WooCommerce stubs: https://packagist.org/packages/php-stubs/woocommerce-stubs [V]
- Plugin Check: https://wordpress.org/plugins/plugin-check/ [V]
- wp-env: https://www.npmjs.com/package/@wordpress/env [V]
- Action Scheduler WP-CLI (mirror of bundled docs): https://cdn.jsdelivr.net/wp/plugins/segment-for-wp-by-in8-io/trunk/includes/action-scheduler/docs/wp-cli.md [V via mirror]
- QIT managed tests (if Marketplace distribution, D-01): https://qit.woo.com/docs/managed-tests/phpstan/ [V]
