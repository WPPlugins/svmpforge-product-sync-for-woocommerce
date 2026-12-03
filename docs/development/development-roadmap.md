# Development Roadmap

- **Version:** 0.3 (proposed). Replaces v0.2, which was written against canonical spec v1.1 and had no jobs, relationships or performance phase.
- **Date:** 2026-10-16
- **Status:** Proposed. Nothing here is approved. Effort figures are planning ranges, not quotes.
- **Binding source:** [`docs/architecture/canonical-spec.md`](../architecture/canonical-spec.md) **v1.2-draft** (cited as **CS §n**), including Part B §15–§21, and [`spec-review-resolutions.md`](../architecture/spec-review-resolutions.md). Where this roadmap and the spec differ, the spec wins.
- **Related:** [`plugin-structure.md`](plugin-structure.md) (modules and classes), [`../architecture/background-processing-and-performance.md`](../architecture/background-processing-and-performance.md) (BPP: worker, jobs, lanes, AIMD, capacity estimates), [`../architecture/sync-modes-and-field-rules.md`](../architecture/sync-modes-and-field-rules.md) (SMF: relationships, modes, rules), [`../testing/test-strategy.md`](../testing/test-strategy.md), [`../testing/test-cases.md`](../testing/test-cases.md) (TC-###, TC-MODE/FX/JOB/PRIO/AIMD/PROG/UI-*), [`../testing/performance-test-plan.md`](../testing/performance-test-plan.md) (PTP: PERF/FI/CONC/REC tests and the "supports 100k" exit criteria), [`../product/decision-register.md`](../product/decision-register.md).

**What changed from v0.2:**
- New work from CS Part B: relationships and one-way/two-way modes (§15), a per-destination rule engine with inheritance and exclusion preservation (§16), the Hub canonical product state with incremental field deltas (§5.3 rule 1, §17.4), the jobs subsystem (§17), the worker CLI, leases, watchdog, priority lanes and AIMD (§18), the progress API (§19).
- Seven new admin screens (Round 3 mockups): Setup wizard, Jobs monitor, Job details / initial sync dashboard, Performance controls, Relationships and per-store rules, Destination health, Reconciliation.
- A dedicated **performance and load-test phase (Phase 10)** with exit criteria tied to PT-01…PT-08 (CS §20). The phase number matches the "Phase 10 load tests" named in CS §2.
- The Admin UI becomes a parallel **Track U** instead of a numbered phase, so that the backend phases keep their order.
- Effort re-estimated (§2), critical path and gates updated (§5, §7), blocking decisions marked (§1.1).
- The v0.2 pointer to "remaining spec issues ISS-01 – ISS-05" is obsolete: they are resolved in CS v1.1/v1.2 (plugin-structure §13).

## 1. Planning assumptions

The effort ranges hold only under these assumptions. If one changes, the ranges must be redone.

| # | Assumption | If wrong |
|---|---|---|
| A1 | **D-20 = (c)** (current recommendation in the decision register): the Hub is a WordPress + WooCommerce site running this plugin with a required server runner, behind a REST contract that would let a separate service replace it later (CS §2, §18.1). | If (b), a standalone service, Phases 5, 7, 9 and 10 are re-planned for a different stack: add roughly 15–30 pw and an operations track. |
| A2 | Team: 2 senior WordPress/WooCommerce PHP developers, 1 React developer familiar with `@wordpress/*`, 1 QA engineer at about 50 % (rising to 100 % in Phase 10), a designer at about 25 % through Track U, a part-time performance engineer (or a PHP developer with profiling experience) for Phase 10, and the owner available for reviews within 3 working days. | Fewer people lengthens the calendar more than the effort, because parallel tracks collapse onto the critical path. A third PHP developer shortens the calendar by about 1.5–2.5 months (§2). |
| A3 | Scale per D-09/D-31: the **design target** is 100k+ products per store, about 2–25 stores, with the reference environment R1 of CS §20. Until PT-02…PT-06 pass, the documented envelope stays about 50k products per store (CS §2). | Hundreds of sites, or 100k+ products to more than 5 destinations, are outside the WordPress Hub tier (BPP §11.1) and may force D-20 (b). |
| A4 | Distribution (D-01) is private or client use. | Commercial adds licensing, update server, WordPress.org/Marketplace review and support tooling: roughly +4–8 pw in Phases 11–12. |
| A5 | v1 scope as in §4. | Each later item has its own estimate in §4. |
| A6 | A real server runner is available on the Hub: system cron running `wp svmp worker` (cron-loop mode), or the daemon mode under systemd (CS §18.1, BPP §3.4). | Hosting without one is unsupported for the Hub. Jobs cannot meet PT-01/PT-07 there. |
| A7 | An **R1 environment** (Hub 4 vCPU / 8 GB, two or three destinations 2 vCPU / 4 GB, load generator, observability; PTP §2.1) can be provisioned for at least 6 weeks from the start of Phase 10, and a D-10k environment from Phase 7. | Without R1 the "supports 100k" claim cannot be made (CS §20); Phase 10 ends with a measured envelope on whatever environment exists. |
| A8 | Round 3 mockups (15 artboards, including the seven new screens) are close to final; Phase 2 covers states, accessibility annotations and copy, not new concepts. | New concepts in review add about 1–2 pw per screen. |

**Effort convention:** person-weeks (pw) of focused work, including unit/integration tests written by developers, excluding owner time and environment hosting cost. Ranges are low–high; the high end includes typical rework after review. **Confidence** says how much the range itself may move: High (±15 %), Medium (±30 %), Low (±50 % or more).

### 1.1 Decisions that block the plan

These decisions block a gate. A recommendation is not a decision (decision register).

| Decision | Topic | Blocks | Latest useful date | Effect of a late answer |
|---|---|---|---|---|
| **D-09 / D-31** (blocking) | Scale figures, reference environment R1, targets PT-01…PT-08 (CS §20) | **G5** (targets frozen with the architecture), **Phase 10 entry** (R1 must be procured), the "supports 100k" claim | Before G5 | Phase 10 cannot pass or fail anything; spikes S-1, S-9, S-10 have no target to measure against |
| **D-20** (blocking) | What the Hub is (WordPress Hub vs separate service) | **G5, G6** | Before G5 | If (b) after implementation starts: very high rework (A1) |
| **D-29** (blocking) | Default `local_edit_policy` for one-way relationships (CS §15) | **G4** (ProductEdit and Relationships screens), **Phase 8** default behaviour and migration of existing copies | Before G4 | Destination edit screens and Drift handling redesigned; TC-MODE-01…07 rewritten |
| **D-30** (blocking) | Hub storage budget for canonical product state (CS §17.4; ≈ 100–200 MB per 100k, BPP §12.3 estimates ≈ 230 MB with variations) | **G5** (Phase 5 storage design: full state vs high-water mark) | Before G5 | Phase 5 `ProductState` design reopened; +1–2 pw |
| D-10 | Version minimums | G5 (compatibility matrix) | Before G5 | CI matrix rework |
| D-21, D-23, D-24, D-25, D-27 | Source model, deletion default, inventory model, conflict policy/window, no order sync | G3 (PRD) | Phase 1 | PRD and Phase 8 defaults reopened |
| D-01, D-26, D-28 | Distribution, product name, dark mode/layouts | G2/G4 | Phase 1–2 | Phases 11–12 and Track U scope |

## 2. Phase overview

| Phase | Name | Effort (pw) | Confidence | Gate |
|---|---|---|---|---|
| 0 | Discovery | done (≈ 1) | — | G1 discovery complete (pending owner answers) |
| 1 | PRD and scope approval | 2–3.5 | Medium | **G2** scope approved, **G3** PRD approved |
| 2 | UI design completion (Round 3 → v1.0) | 5–8 | Medium | **G4** design approved |
| 3 | Technical architecture approval and spikes | 6–9 | Medium | **G5** architecture and targets approved, **G6** implementation authorised |
| 4 | Foundation: skeleton, roles, schema (incl. v1.2 tables), pairing, signing | 7–10 | Medium | G7 foundation demo |
| 5 | Change detection, outbox, Hub intake, identity, canonical product state and incremental deltas | 8–12 | Medium | G8 events reach the Hub |
| 6 | Applier: single and batch apply, adapters, terms, media, Node efficiency and self-protection | 11–16 | Low–Medium | G9 end-to-end create/update |
| 7 | Delivery engine: lanes with priority classes, worker CLI, leases, watchdog, AIMD, retries, circuit breaker, reconciliation, notifications | 11–16 | Medium | G10 reliability and backpressure demo |
| 8 | Relationships and modes, per-destination rule engine, conflicts, deletion policies | 10–15 | Low–Medium | G11 rules and modes demo |
| 9 | Jobs subsystem (discover, link, transfer, media, catch-up, verify) and progress API | 9–14 | Low–Medium | G12 jobs demo (D-10k) |
| U | Admin UI track (React screens incl. seven new screens, native WooCommerce touch-points) | 16–24 | Medium | G13 UI acceptance |
| 10 | Performance and load testing on R1 (PERF, FI, CONC, REC) | 6–10 (+ 3–4 calendar weeks of environment time) | Low | **G14** performance exit |
| 11 | Hardening: security review, compatibility matrix, upgrade tests | 6–9 (+ external review) | Low–Medium | G15 release candidate |
| 12 | Documentation, staging beta, release | 4–7 (+ ≥ 4 calendar weeks of beta) | Medium | G16 release approval |
| | **Total implementation (4–12 + U)** | **88–133 pw** | Low–Medium | |
| | **Total including planning (1–3)** | **≈ 101–154 pw** | | |

**Why the total grew (v0.2: 55–89 pw implementation).** Approximate increments, mid-range: canonical state and deltas +2; apply-batch, budgets and efficiency +2; worker, leases, watchdog, slots and AIMD +4; relationships, rule resolver, mapping, price rules and overwrite previews +3; jobs subsystem and progress API +11 (new phase); seven new screens and the polling model +7; the performance phase becomes a full phase with R1 runs and tuning +4 (part of the old Phase 10 moves into it); more spikes +2. Hardening shrinks slightly because performance moved out.

**Calendar (order of magnitude, for budgeting).** The backend critical path (Phases 4 → 5 → 6 → 7 → 8 → 9 → 10 → 11 → 12) is 72–109 pw. With two PHP developers on it plus QA, and partial overlap of Phase 8 with Phase 7 and of Phase 9 with Phase 8 (§5), implementation takes roughly **8–12 months**, plus the beta. A third PHP developer brings this to roughly **6.5–10 months**. It is re-estimated at G5 once the spikes are done, and again at G12 with D-10k measurements.

## 3. Phases in detail

Every phase's **Definition of done (DoD)** includes the common DoD in §3.0 plus its own items.

### 3.0 Common definition of done (implementation phases 4–12 and Track U)

- Code merged to `main` with CI green: PHPCS, PHPStan (level per plugin-structure §6.2), PHPUnit unit + integration + contract, JS lint/tests, Plugin Check without errors.
- Test cases listed for the phase are automated (or, for manual cases, executed and recorded). PTP smoke runs on D-1k are green from Phase 7 onwards (test-strategy §7.3).
- No open Critical/High defects in the phase scope.
- Hooks, REST routes, error codes and DB changes documented; canonical spec and change log updated in the same PR if behaviour changed.
- Demo to the owner on the Docker network environment (Hub + 3 Nodes); approval recorded at the gate.
- No document, readme string or UI text claims "supports 100k products" (CS §20). This holds until G14 passes with the claim conditions in PTP §10.

---

### Phase 0 — Discovery (done)

- **Objectives:** understand the reference plugin, the brief and the owner's constraints.
- **Deliverables (done):** reference analysis, open questions Group 1, decision register, Round 1–3 UI concept and mockups, canonical spec v1.0 → v1.2-draft, architecture set, background-processing and performance test plan drafts.
- **Outstanding:** owner answers for D-01, D-02, D-04, D-05, D-09/D-31, D-10, D-20 to D-30.
- **Gate G1:** discovery complete when Group 1 questions are answered.

---

### Phase 1 — PRD and scope approval

| Item | Content |
|---|---|
| Objectives | Fix the v1 scope and the requirements later phases are measured against, including the owner's high-performance requirements. |
| Included | PRD with FR/NFR IDs, user stories, business rules (BR-###), sync rules per scenario, traceability matrix, success metrics; v1 vs later scope (§4). New FR groups: relationships and modes (CS §15), per-destination rules (§16), jobs for 100k+ initial sync (§17), browser-independent background work (§18.1), accurate server-side progress (§19), protection from overload (§18.3–§18.4). NFRs = PT-01…PT-08 on R1 (§20), marked provisional until D-09/D-31. |
| Prerequisites | G1; answers to D-01, D-09/D-31, D-10, D-20, D-21, D-23, D-24, D-25, D-29, D-30. |
| Deliverables | `docs/product/prd.md`, BR updates in `synchronization-engine.md`, updated decision register. |
| Tasks | Write FR/NFR; derive BRs from CS §5–§8 and §15–§19; map owner acceptance criteria AC-01…AC-21 (test-cases §3) to FRs; record the claim rule for "100k" as an NFR. |
| Testing tasks | Review the test-case catalog against the PRD; every FR has at least one TC; every PT has at least one PTP test. |
| Acceptance criteria | Owner signs the PRD; every owner acceptance criterion maps to FRs and TCs. |
| Risks | Scope creep (extension product types, multilingual); D-20 or D-09 answered late. |
| DoD | PRD v1.0 approved; decision register updated with dates. |
| Effort | 2–3.5 pw, Medium. +0.5 pw over v0.2 for the Part B requirements. |
| Gates | **G2** scope approved; **G3** PRD approved. |

---

### Phase 2 — UI design completion (Round 3 → v1.0)

| Item | Content |
|---|---|
| Objectives | Approved, accessible designs for every v1 screen and state, including the seven new screens. |
| Included | Finish the Round 3 artboards (`docs/design/mockups/*.dc.html`): **Setup wizard** (`SetupWizard`), **Jobs monitor** (`Jobs`), **Job details / initial sync dashboard** (`JobDetail`, all nine job states of CS §17.2), **Performance controls** (`Performance`: presets, caps, windows, live AIMD values), **Relationships and per-store rules** (`Relationships`: mode, `incoming_fields`, `local_edit_policy`, Inherited / Overridden / Locked labels, overwrite warnings with counts), **Destination health** (`Health`), **Reconciliation** (`Reconcile`); plus the existing Overview, Monitor, Failures, Websites, Product detail, Rules, store Products list and Product edit. Loading/empty/error states; "Updated N s ago from server" and "Jobs continue after you close this page" copy (CS §19); Drift copy status; tablet/phone frames per D-28; align `ui-concept.md` with CS v1.2. |
| Prerequisites | G3; D-16, D-17, D-26, D-28, **D-29** (destination edit-screen behaviour). |
| Deliverables | Mockups v1.0, `docs/design/ui-concept.md` v1.0 with screen IDs for the new screens, component inventory mapped to `@wordpress/components`, accessibility annotations (focus order, labels, live regions for progress). |
| Dependencies | Can overlap with Phase 3 where independent. |
| Tasks | High-fidelity states; design review; accessibility review; copy review (error messages per CS §11 and §21; job state and pause-reason wording). |
| Testing tasks | Heuristic accessibility review; usability walkthrough with the owner on 8 tasks: find a failing destination, retry, exclude a field for one store, resolve a conflict, add a website, start an initial sync with the wizard, pause and resume a job, lower a destination's capacity. |
| Acceptance criteria | Every v1 screen and state designed; owner approval; a11y annotations complete. |
| Risks | Enterprise-SaaS look vs `@wordpress/components` constraints; dashboard density on the Job details screen. |
| DoD | G4 recorded. |
| Effort | 5–8 pw (designer + front-end developer for feasibility), Medium. |
| Gate | **G4** design approved. |

---

### Phase 3 — Technical architecture approval and spikes

| Item | Content |
|---|---|
| Objectives | Remove the big unknowns before code; approve the architecture set and freeze the targets. |
| Included | Architecture set (data model with DDL for the v1.2 tables, BPP, SMF, threat model, error-code catalog, REST contracts incl. `apply-batch`, discover/export endpoints (BPP §14 I-4), jobs and progress routes, field mapping); resolution of the open items in plugin-structure §13.2 and BPP §14; verification of every [K] hook and WordPress/WooCommerce assumption; PT targets confirmed (D-09/D-31). |
| Prerequisites | G3; **D-20, D-09/D-31, D-30** answered. |
| Deliverables | Architecture set v1.0; spike reports; final compatibility targets (D-10); PT-01…PT-08 confirmed or re-baselined; this roadmap re-estimated. |
| Spikes (time-boxed) | S-1 Action Scheduler and `wp svmp worker` throughput on the Hub (cron-loop vs daemon), lane concurrency. S-2 WC CRUD apply cost for simple and variable (6 and 50 variations) products: is ≤ 160 ms per simple product reachable (BPP §12.2, needed for PT-02)? S-3 `wc_admin_register_page` + React shell. S-4 media download with no redirects and DNS pinning, plus sideload. S-5 hook verification (CS §5.3 rule 3, §5.4) on WC 10.8 and latest 11.x. S-6 MySQL transactions for intake and for stock write + inbox insert. S-7 Requests multi-request for parallel lane sends. **New:** S-8 keyset discover over 100k product posts (`EXPLAIN`; PERF-09 preview). S-9 `apply-batch` with time and memory budgets, `wp_defer_term_counting`, deferred variable sync, `wp_cache_flush_runtime()` (CS §18.5). S-10 leases on DB time with two workers (CONC-06 preview). S-11 `svmp_product_state` size and merge cost for 100k (D-30). S-12 progress endpoint with ETag/304 over persisted counters at 1M delivery rows (PT-08 preview). |
| Testing tasks | Test strategy, test-case catalog and PTP reviewed and approved with G5; contract fixtures (signing vectors, apply-batch, progress) drafted; the invariant audit (`wp svmp-test audit`, PTP §6.5) specified. |
| Acceptance criteria | All [K] items verified or listed with a mitigation; spikes meet or re-baseline the assumptions; S-2 and S-9 show that PT-02 is plausible, or the owner accepts a re-baselined target before G5. |
| Risks | S-1/S-2 show a WordPress Hub or WC CRUD is too slow for PT-02 → re-baseline D-09 or D-20 (b). |
| DoD | G5 and G6 recorded. |
| Effort | 6–9 pw, Medium (five extra spikes). |
| Gates | **G5** architecture and targets approved; **G6** implementation authorised. |

---

### Phase 4 — Foundation: plugin skeleton, roles, schema, pairing and signing

| Item | Content |
|---|---|
| Objectives | A plugin that installs cleanly everywhere, knows its role, has all its tables, and can pair a Node with the Hub over signed requests. |
| Included | Main file, bootstrap, requirements check, feature declarations (CS §3); container and modules; role selection; `Db\Schema` for all tables (CS §10) **including the v1.2 tables** `svmp_relationships`, `svmp_product_state`, `svmp_jobs`, `svmp_job_targets`, `svmp_job_samples`, `svmp_lanes` (Hub) and `svmp_export_cursors` (Node), and the `job_id`/`priority` columns on deliveries (CS §17.1); `Migrator` and maintenance lock; six capabilities (CS §9.6); `Security\Secrets` (`SVMP_ENCRYPTION_KEY` required on the Hub, key check value / E2009); pairing with X25519 + HKDF, `/hub/pair/complete`, re-adopt, rotation; request **and response** signing, `svmp_nonces`, skew (CS §9.2–9.3); clone detection (CS §9.5); `Transport\HttpClient` with SSRF guard; heartbeat and `/node/health`; `Core\DbClock` (DB time for leases, BPP RK-15); audit log (Hub and Node); privacy text and exporter/eraser; Logger with redaction; Site Health basics incl. "server runner required on the Hub"; `wp svmp status`, `pair`, `doctor`; CI pipeline; Docker network environment; seeder skeleton. |
| Prerequisites | G6. |
| Deliverables | Installable zip; network environment; CI. |
| Dependencies | None inside implementation. |
| Tasks | Skeleton and tooling; schema + migrations; caps installer; pairing flow; signer, verifier, response signer + contract vectors; heartbeat and health monitor; disconnect → `detached`; clone guard. |
| Testing tasks | Unit: canonical request, HMAC vectors, skew, nonce window, backoff maths. Integration: activation/deactivation/uninstall, dbDelta for all tables, caps. Contract: request, response and pairing vectors. E2E: pair 3 nodes. TC-001…TC-024, TC-032, TC-175…TC-183, TC-205…TC-208, TC-222, TC-225. |
| Acceptance criteria | 3 Nodes pair in under 2 minutes each; tampered/replayed/skewed requests rejected with the right SVMP-E2xxx code; secrets never appear in logs; installs on PHP 8.1–8.4 without notices. |
| Risks | WAFs stripping `X-Svmp-*` headers; pairing cryptography (second reviewer); `sodium_compat` performance. |
| DoD | Common DoD + security review of signing code by a second developer. |
| Effort | 7–10 pw, Medium (+1 for the v1.2 schema and DB clock). |
| Gate | **G7** foundation demo. |

---

### Phase 5 — Change detection, outbox, Hub intake, identity, canonical product state

| Item | Content |
|---|---|
| Objectives | Every eligible change on any Node becomes exactly one durable event on the Hub with a global identity, carrying only changed fields, and the Hub holds a correct canonical state per product. |
| Included | Listeners for CS §5.4 and the stock hooks of §5.3 rule 3; durable capture (`_svmp_dirty`, `collecting` → `ready`, 5-minute sweep); duplicate/import guards; **incremental field deltas**: changed-field values plus `field_hashes` per sync-eligible field (CS §5.3 rule 1); envelope schema 1 with `emitting_site` and `base_version`; versioning; outbox + pusher (≤ 20 events, ≤ 1 MB, 413 split; E3106 for an oversized single event); `POST /hub/events` returning `accepted{gpid,gvids}`; intake transaction; **`svmp_product_state`** (gzip `fields_blob`, `field_versions`), state merger, hash verifier and self-healing full snapshot via `GET /node/product/{id}/snapshot`; storage design per **D-30**; unsupported types excluded up front; sender guard; rate limiter; ApplyContext; source GPID write-back; SKU initial linking (variations within parent, "Needs review"); `wp svmp link --by=sku --dry-run`. Rules stub = "all destinations" until Phase 8. |
| Prerequisites | G7; D-30. |
| Deliverables | Events and canonical state visible on the Hub (WP-CLI and a temporary admin list). |
| Dependencies | Phase 4 signing and transport. Field list from `woocommerce-product-mapping.md`. |
| Tasks | Listeners; durable capture and sweep; delta builder + field hasher; outbox; intake; identity map; `stock_seq`; product state repository, merger, hash verifier, snapshot endpoint; initial linker. |
| Testing tasks | Integration per listener; coalescing; outbox durability with Hub down; duplicate `event_id`; sender mismatch; fatal-after-save sweep; delta and self-healing cases. TC-025…TC-053, TC-198, TC-201, TC-213, TC-214, TC-216, TC-217, TC-228, TC-230, TC-231, TC-233, TC-235. |
| Acceptance criteria | 100 rapid saves on one product produce ≤ 2 events with monotonic versions; a price change produces an event with only `regular_price` (plus hashes); 3 orders produce 3 deltas; Hub down for 1 h loses nothing; a corrupted canonical state self-heals on the next change. |
| Risks | Hook signatures across WC versions; third-party plugins saving in loops; canonical state size above D-30 budget. |
| DoD | Common DoD. |
| Effort | 8–12 pw, Medium (+2 for canonical state and deltas). |
| Gate | **G8** events reach the Hub. |

---

### Phase 6 — Applier: single and batch apply, adapters, terms, media, Node efficiency

| Item | Content |
|---|---|
| Objectives | A product created or changed on one site appears correctly on the others through WC CRUD only, and a destination can apply bulk batches without timing out or degrading its storefront. |
| Included | `POST /node/apply` in two phases (`fields`, `media`) with `target_local_id` and `refs`; **`POST /node/apply-batch`** (≤ 25 items, ≤ 2 MB, per-item results, idempotent per item; CS §17.3) with the **time budget (20 s) and memory budget (75 %)** returning the processed subset and `incomplete: true` (E1008; CS §18.4); **`X-Svmp-Load` load hints** on every response; **apply efficiency** (term-count deferral with one recount, variable sync once per parent per batch, unchanged-field skip by hash, runtime cache flush, transients once per product; CS §18.5); **apply only present keys** (absent never means empty; CS §16); inbox dedupe and E1006; validation; no user switch; Simple, Variable, Variation adapters; terms (categories with hierarchy, tags, brands, attributes via GTID/GAID); tax and shipping class mapping; GTIN check; stock models with `stock_seq` rebasing and the stock + inbox transaction, E3401; media phase (allowed hosts, no redirects, DNS pinning, type/size checks, sha256 dedupe, `partial`); downloadable files off by default; `skipped_stale`; copy meta and `svmp_local_map`; modified-copy tracking; a simple single-attempt Hub dispatcher so the pipeline is testable end to end. |
| Prerequisites | G8. |
| Deliverables | End-to-end create/update/stock sync across Hub + 3 Nodes; apply-batch measured on D-10k. |
| Dependencies | Phase 5 identity map and canonical state. Spike S-9 results. |
| Tasks | Applier core; batch applier, budgets and load-hint emitter; adapters; term/attribute mapper; media importer; stock application; ApplyResult; Hub ack processing. |
| Testing tasks | Integration per adapter; media with fixture server; stock concurrency; budget cut-off. Network E2E: create on A → B, C, D. TC-054, TC-073…TC-107, TC-203, TC-209, TC-210, TC-212, TC-215, TC-218…TC-221, TC-234, TC-244, TC-AIMD-11, TC-AIMD-13. |
| Acceptance criteria | Simple and variable products (up to 50 variations) created on A appear on B, C, D with all v1 fields, terms and images; zero events generated by applies; shared stock consistent after 200 concurrent orders across 4 sites; an apply-batch never runs longer than 25 s (PT-04) on the dev network with a slowed adapter. |
| Risks | Attribute model edge cases; hotlink-protected images; WC lookup tables; real per-item cost above S-2 estimate. |
| DoD | Common DoD + loop-prevention soak (4 sites, 1 h, random edits). |
| Effort | 11–16 pw, Low–Medium (+2 for apply-batch, budgets and efficiency). |
| Gate | **G9** end-to-end create/update. |

---

### Phase 7 — Delivery engine: lanes, priorities, worker, leases, watchdog, AIMD, retries

| Item | Content |
|---|---|
| Objectives | Delivery is reliable and bounded: temporary failures never lose events, retries never duplicate, one failing site never blocks the others, bulk never starves realtime, and no destination is overloaded. |
| Included | **Worker model** (CS §18.1, BPP §3.4): `wp svmp worker --max-runtime --memory-limit` in cron-loop and daemon modes, `flock` guidance, runner heartbeat, Site Health and UI banners when the runner is missing; Node fallback without cron (inbound-triggered, AS async) with "Background runner may be missing". **Leases** on lanes and job workers (2 min, renewed per batch, DB time). **Watchdog** (every minute; also on Hub admin REST calls and heartbeat intake): reaper for `processing` > 5 min, stalled detection for jobs (used by Phase 9), re-queue (CS §18.2). **Lane scheduler with priority classes** realtime 0 / bulk 5 / reconcile 9 and weighted slots (bulk and media ≤ `max(1, C-1)`, at least one slot reserved for waiting realtime; CS §18.3), ordering key = parent GPID across classes, supersede → `skipped_stale`. **AIMD capacity per destination** (`svmp_lanes`: concurrency, batch size, rpm, p95, error rate, `backoff_until`; increase after 5 healthy batches, halve on 429/503/timeout/p95 > 10 s/load hints; E1007), per-destination token bucket (120 rpm default), Hub global concurrency 8, presets (Shared, Managed, VPS, Custom), maintenance and quiet windows (CS §18.4). Retries: classification by `svmp_code` then HTTP, backoff with jitter and 128-min cap, `Retry-After` (cap 1 h), permanent errors → `needs_admin`, manual retry with the same IDs (blocked for E3401), lane hold on site-level auth errors (CS §7). Circuit breaker + probe; `held`, `paused`, `cancelled`; offline detection; nightly and on-demand reconciliation; retention cleanup; metrics; notifications (CS §13); version handling (CS §12). WP-CLI `worker`, `queue`, `retry`, `replay`, `lane`, `reconcile`. Admin REST for lanes, performance settings and destination health (UI in Track U). |
| Prerequisites | G9. |
| Deliverables | Reliability and backpressure demo with fault injection; D-10k bulk resync (via a temporary bulk-enqueue CLI) with realtime traffic. |
| Dependencies | Phase 6 apply and apply-batch endpoints, load hints. |
| Tasks | Worker command; lease manager; watchdog; lane scheduler and slot planner; AIMD controller, token bucket, presets, windows; retry policy; breaker; attempts log; reconciler; cleanup; metrics; notification dispatcher. |
| Testing tasks | Fault suite (test-strategy §6): kill node, 503, timeouts, resets, skew, duplicates, out-of-order, lost ack, reaper, worker killed, runner stopped, lease lost. TC-055…TC-072, TC-184…TC-188, TC-200, TC-211, TC-223, TC-224, TC-229, TC-236…TC-243, TC-PRIO-01…08, TC-AIMD-01…10, TC-AIMD-12. PTP smoke on D-1k: PERF-01, FI-02, FI-05, FI-13, CONC-02, CONC-06 (small scale). |
| Acceptance criteria | With node C down for 2 h, B and D receive all changes within normal latency and C catches up in order with zero duplicates; 8 temporary failures end in `needs_admin` after ≈ 4 h 15 m (time-warped); with a D-10k bulk running, realtime edits keep a reserved slot (TC-PRIO-01); a 503 storm halves capacity and recovers (TC-AIMD-02); two workers never double-claim within a lease. |
| Risks | Action Scheduler contention at volume; MySQL deadlocks in delivery updates; AIMD oscillation (tune in Phase 10). |
| DoD | Common DoD + 24-hour soak with random faults: zero lost events, zero duplicates. |
| Effort | 11–16 pw, Medium (+4 over v0.2 for worker, leases, watchdog, slots and AIMD). |
| Gate | **G10** reliability and backpressure demo. |

---

### Phase 8 — Relationships and modes, per-destination rule engine, conflicts, deletion

| Item | Content |
|---|---|
| Objectives | Admins control what syncs where, in which direction, with field rules per destination that never overwrite what they exclude; simultaneous edits follow a stated policy. |
| Included | **Relationships** (`svmp_relationships`; CS §15): source → destination pairs, `one_way` (default) / `two_way`, status, routing only along active relationships, product creation direction. **One-way reverse edits** rejected with **E2010** (permanent, not dead-lettered; event dropped and logged; copy marked Drift) and `local_edit_policy` (`protect_excluded_only` default per **D-29**, `allow_and_keep`, `allow_until_next_change`). **Two-way**: `incoming_fields` (default empty), proposed change → conflict detection → `resolve` apply on the source → v+1 to all copies, no loop. **Rule resolver** with inheritance (product → relationship override → destination defaults → network defaults; exclusions win at the same level) and provenance (*Inherited*, *Overridden for this destination*, *Locked by product setting*) (CS §16). **Exclusion-preservation guarantee**: the Hub builds each payload at dispatch from canonical state, filtered per destination; excluded keys are omitted for every field type (scalars, rich text, prices, dates, term and reference lists, media, attributes, variation-level fields, variation structure, meta, stock) (SMF §5.2). Field applicability per product type; field mapping (meta keys, terms, tax and shipping classes); inventory model per destination; price rules (multiplier, rounding, currency guard); images main/gallery/none; attributes sync-all vs existing terms. **Overwrite warnings** with counts and dry-run previews; **re-including a field never back-fills** (explicit "Apply to existing copies" = an `apply_rules` job in Phase 9). Versioned rule sets, audit of every change, deletion policies (D-23), conflict detection with `base_version` and policies (CS §8; only `two_way` incoming fields and `stock.set` can conflict). Grouped and external adapters (small, parallel task). |
| Prerequisites | G10 (dispatcher states exist); **D-29**, D-23, D-24, D-25. The rule resolver (pure logic) can start from Phase 6. |
| Deliverables | Relationships and rules REST API, behaviour complete (UI in Track U). |
| Dependencies | Phase 5 canonical state (payload filtering); Phase 7 lanes. |
| Tasks | Relationship model and repository; incoming-field guard; Drift tracking on Nodes; rule resolver (pure, exhaustively unit-tested); payload filter; applicability table; mappers; price rules; impact preview; conflict detector/resolver; deletion flows; grouped/external adapters. |
| Testing tasks | Unit: exhaustive precedence tables (4 levels × include/exclude), conflict window boundaries. Integration + network E2E. TC-108…TC-134, TC-078, TC-079, **TC-MODE-01…21, TC-FX-01…24**. PTP: CONC-04, CONC-05 at D-1k scale; PERF-15 smoke. |
| Acceptance criteria | Every TC-FX case leaves excluded destination values byte-identical (value, `post_modified`, no save hook for that field); a one-way reverse edit never reaches the source or other copies; a two-way round trip produces exactly one new version and no further events; every SMF §8 worked configuration behaves as described; adding a 4th node needs no per-pair configuration beyond its relationships. |
| Risks | Rule complexity (custom-field conditions, mapping); evaluating many rules per event (cache resolved rules per relationship and rule-set version); editor read-only rendering is best effort on the classic editor. |
| DoD | Common DoD. |
| Effort | 10–15 pw, Low–Medium (+3 over v0.2). |
| Gate | **G11** rules and modes demo. |

---

### Phase 9 — Jobs subsystem and progress API

| Item | Content |
|---|---|
| Objectives | An initial sync, resync, reconcile or rule application of 100k+ products runs as a persistent, checkpointed background job that survives crashes and closed browsers, with accurate server-side progress. |
| Included | **Job entity** (`svmp_jobs`, `svmp_job_targets`; types `initial_sync`, `resync`, `reconcile`, `apply_rules`; CS §17.1) and **states** queued / running / paused (with reason: admin, backpressure, maintenance window, circuit breaker, Hub storage) / retrying / completed / completed_with_errors / failed / cancelled / stalled (CS §17.2). **JobRunner** with phases (CS §17.3): **Discover** (keyset pagination on the source, pages of 500, `svmp_export_cursors` checkpoint, skip reasons), **Link** (SKU/GTIN, pages of 500, ambiguous → review; exclusions preserved on linked copies), **Transfer fields** (export batches of 25 / ≤ 200 objects, bulk-priority deliveries, apply-batch; very large parents as single-item chunked batches [P, BPP §14 I-8]), **Transfer media** (own phase and slot share; fields never wait for images), **Catch-up** (realtime changes during the job supersede stale bulk items by version), **Verify** (keyset-paged digest, re-queue once, report). **Checkpoints** (commit-then-advance; ≤ 1 batch rework), **persisted counters** updated in the same transaction as delivery status changes and flushed once per batch (never `COUNT(*)`), **per-minute samples** (`svmp_job_samples`), `wp svmp jobs recount`. **Controls**: pause/resume at any phase, cancel (in-flight items finish, created copies listed), restart from checkpoints, restart from scratch (no duplicates; identity per GPID), resume a `failed` job (E5005), lease loss E5004. **Dry run** with counts, skip reasons and estimates (time from a sample batch, Hub storage, destination disk; BPP §12). Job start blocked above a threshold when the Hub runner heartbeat is missing [P, BPP RK-4]. **Progress API** (CS §19): `GET admin/jobs?state=active` (one request for all active jobs) and `GET admin/jobs/{id}/progress` with ETag / `If-None-Match` → 304; derived `percent` (skipped not in the denominator), `rate` (last 5 samples), `avg_item_ms`, ETA only after ≥ 5 samples, ≥ 1 % done and rate CV < 0.5, otherwise "Calculating…"; `updated_at` for "Updated N s ago from server". Job REST: create (from the setup wizard), list, detail, pause, resume, cancel, restart. WP-CLI `wp svmp jobs` (`list`, `start`, `pause`, `resume`, `cancel`, `recount`). Admin REST for reconciliation scopes (product, site, job). |
| Prerequisites | G11 (rules decide eligibility; `apply_rules` needs the resolver), G10 (lanes, leases, watchdog). Discover/Link/export endpoints agreed in Phase 3 (BPP §14 I-4). |
| Deliverables | D-10k initial sync to 2 destinations on the dev network, closed browser, with an injected worker crash and recovery; progress API meeting PT-08 shape at D-10k. |
| Dependencies | Phase 6 apply-batch; Phase 7 worker, scheduler, watchdog; Phase 8 resolver. |
| Tasks | Job model and repositories; runner and phase classes; discover scanner and export endpoints on Nodes; checkpoint store; counter buffer; sampler; progress calculator; ETag builder; controls; dry-run estimator; CLI. |
| Testing tasks | Unit: progress maths, ETA rules, counter buffer, checkpoint/advance ordering. Integration: phases with fakes; counters vs recount under concurrent updates. Network E2E + fault: crash, stall, source down, lease loss, changes during job. **TC-JOB-01…27, TC-PROG-01…10**, TC-053, TC-FX-17, TC-FX-19, TC-FX-23, TC-FX-24, TC-232. PTP at D-10k (rehearsal): PERF-03, PERF-10, PERF-13, PERF-14, FI-05, FI-11, FI-12, REC-01, REC-02, REC-05, REC-07, CONC-08. |
| Acceptance criteria | D-10k job completes with the browser closed from the first minute; after a SIGKILL of the worker it resumes from the checkpoint with ≤ 1 batch rework per destination; a stopped runner is shown as "Stalled: awaiting recovery" within 3 min and recovers within 2 min of the runner returning; counters equal `recount` exactly; percent never goes backwards except on an explicit restart; no "supports 100k" wording anywhere. |
| Risks | Counter drift under concurrency (RK-6); source export becoming the bottleneck; very large variable products (RK-9); Hub DB growth (RK-7, D-30). |
| DoD | Common DoD + 12-hour D-10k soak with random worker kills: invariant audit clean (PTP §6.5). |
| Effort | 9–14 pw, Low–Medium (new phase). |
| Gate | **G12** jobs demo. |

---

### Track U — Admin UI (React) and native WooCommerce touch-points (parallel)

| Item | Content |
|---|---|
| Objectives | Every approved screen works against the real API, accessibly, and never drives processing (CS §18.1). |
| Included | App shell via `wc_admin_register_page`; `@wordpress/data` stores; polling module per CS §19 (5 s visible + running, 30 s idle, paused when hidden, ETag); existing screens: Overview, Live queue (Monitor), Failed syncs, Product detail, Websites with connect wizard, Network rules, Conflicts, Logs, Audit, Notifications, Settings, Diagnostics, Node screens. **New screens:** Setup wizard (source, destinations, mode, rules preview, preset, dry run with estimates and runner check, start), Jobs monitor (active and history, state glyph + label + last change time, actions by capability), Job details / initial sync dashboard (phases, per-destination counters, rate chart with table fallback, ETA or "Calculating…", pause reason, errors with links, "Jobs continue after you close this page"), Performance controls (presets, caps, windows, live AIMD values per destination, overwrite warning on change), Relationships and per-store rules (mode, `incoming_fields`, `local_edit_policy`, provenance labels, applicability-filtered field list, overwrite warnings with counts, "Apply to existing copies" preview), Destination health (lane state, circuit, p95, error rate, `backoff_until`, last load hint, runner status), Reconciliation (scope, findings, repair as a `reconcile` job). Native touch-points: products-list column with Drift status, filter, row and bulk actions; meta box; data tab; read-only source-controlled fields per mode; variation status line; admin bar item; notices; Status → Tools; Site Health; i18n. |
| Milestones | **U1** (from Phase 5): shell, components, stores against mocked admin API from contract fixtures. **U2** (with Phase 7): Overview, Monitor, Failures, Websites, Product detail, Destination health, Performance controls. **U3** (with Phase 8): Relationships and per-store rules, Network rules, Conflicts, Product edit per mode. **U4** (with Phase 9): Setup wizard, Jobs monitor, Job details, Reconciliation. **U5**: native touch-points, a11y and i18n completion. |
| Prerequisites | G4 (designs). Admin REST contracts per backend phase. |
| Deliverables | Complete admin experience. |
| Testing tasks | Jest for stores/components (polling, ETag, visibility); Playwright single-site and network flows; axe on every screen and state; manual keyboard and screen-reader pass. TC-135…TC-170, TC-226, TC-227, **TC-UI-01…14**, TC-PROG-04, TC-PROG-07, TC-PROG-08. |
| Acceptance criteria | Owner completes the eight usability tasks of Phase 2 without help; axe: zero serious/critical; all strings translatable; lists stay responsive with 1M delivery rows; progress requests follow the visibility rules (PERF-10 shape). |
| Risks | `@woocommerce/components` instability; dashboard density; chart accessibility. |
| DoD | Common DoD + accessibility sign-off. |
| Effort | 16–24 pw, Medium (about 65 % React, 35 % PHP for touch-points and admin endpoints). |
| Gate | **G13** UI acceptance. Not on the critical path while U4 lands within 3 weeks of G12. |

---

### Phase 10 — Performance and load testing on R1

| Item | Content |
|---|---|
| Objectives | Produce measured evidence for PT-01…PT-08 on R1 (CS §20), tune defaults, and decide whether the product may state "supports 100k products". |
| Included | Provision R1 (PTP §2.1), R2 (shared-hosting profile) and optionally R3; datasets D-1k, D-10k, D-100k, D-100kV, D-link as snapshots (PTP §4); observability; the invariant audit. Execute the PTP catalogue in its order (PTP §7): PERF-01…PERF-15, FI-01…FI-15, CONC-01…CONC-09, REC-01…REC-10; three runs for every pass/fail test, worst-of-three for pass/fail. Tune AIMD constants, presets, batch sizes, indexes, transaction sizes and counter flushing; re-run affected tests after every change. Publish result records (PTP §9) and a summary per release candidate. |
| Prerequisites | G12 (jobs), G10 (lanes/AIMD); **D-09/D-31** confirmed; R1 procured (A7). Track U at least at U4 for PERF-10 and CONC-09. |
| Deliverables | Performance report with measured values for every PT; tuned defaults; updated CS §2 envelope and §20 table (via the spec change process); claim text per PTP §10 if, and only if, the exit criteria pass. |
| Dependencies | Performance engineer/QA at 100 %; developers on call for fixes. |
| Tasks | Environment build; data generation and snapshots; run series; profiling runs on misses; fixes; regression re-runs. |
| Testing tasks | PTP §6 in full. Functional regression after every fix. |
| **Exit criteria (G14)** | (1) **PT-06 invariants hold in every FI, CONC and REC test**: 0 lost events, 0 duplicate products, 0 double-applied stock deltas, ≤ 1 batch rework per destination. A failure here is Critical and blocks G14 unconditionally. (2) PT-01, PT-04, PT-07, PT-08 pass (required for release, PTP §10.7). (3) **The "supports 100k products" claim is allowed only if PT-02, PT-03, PT-04, PT-05 and PT-06 pass on R1** (PERF-03, PERF-04, PERF-07, PERF-06 Hub criterion, PERF-08, CONC-02, FI-01…FI-15, REC-01, REC-04; 3 of 3 runs, spread ≤ 15 %), results are published with the environment, and the owner signs off D-09/D-31. "100k variable products" additionally needs PERF-04b. (4) If (1) and (2) pass but (3) does not, the release may proceed **without** the claim, documenting the measured envelope (for example "tested to N products at X products/s on R1"); the owner decides, and targets are never relaxed silently (PTP §8). |
| Risks | Destination WC CRUD cost far above estimate (RK-1) → PT-02 missed; storefront impact (RK-2); R1 not representative of the owner's hosting. |
| DoD | Signed performance report; tuned defaults merged; claim decision recorded in the decision register. |
| Effort | 6–10 pw (QA/performance engineering and fixes), Low; plus 3–4 calendar weeks of environment time (PTP §7) that partly overlaps with Phase 11. |
| Gate | **G14** performance exit. |

---

### Phase 11 — Hardening: security review, compatibility, upgrades

| Item | Content |
|---|---|
| Objectives | Release-candidate quality on the supported matrix. |
| Included | Internal security review against the threat model, including the new surfaces (apply-batch, progress and jobs routes, relationship and rule APIs, worker CLI, load-hint parsing); external review or penetration test (1–3 weeks vendor calendar); compatibility matrix (test-strategy §9) incl. Action Scheduler 3.x (WC 10.8) and 4.x (WC 11.x); upgrade/migration tests; PHPStan level 8; Plugin Check clean; fixes. |
| Prerequisites | G13 (feature complete), G14 in progress or done. |
| Deliverables | Release candidate; security report and fixes; compatibility report. |
| Testing tasks | Security suite, full matrix, upgrade suite, full regression. TC-189…TC-197, TC-245 plus all. |
| Acceptance criteria | No open Critical/High security findings; all matrix cells pass or have a documented limitation; G14 passed. |
| Risks | Late fixes touching the envelope schema or the job tables. |
| DoD | Common DoD + signed security and compatibility reports. |
| Effort | 6–9 pw + external review, Low–Medium. |
| Gate | **G15** release candidate. |

---

### Phase 12 — Documentation, staging beta, release

| Item | Content |
|---|---|
| Objectives | Ship v1 with the documentation an admin, an operator and a developer need. |
| Included | Admin guide (setup wizard, relationships and modes, rules, jobs, performance controls, troubleshooting by error code incl. E1007/E1008/E2010/E5004/E5005), operations runbook (runner setup: cron loop and systemd daemon, monitoring, backup/restore, clone handling, capacity planning per BPP §11), hook and REST reference, readme.txt, changelog, published performance report and claim text (only per G14); **beta on the owner's staging network** (≥ 4 calendar weeks) with real catalogues, including one full initial sync of the largest real catalogue; release packaging. |
| Prerequisites | G15; a staging copy of the real network ("Suspected copy" re-pair, CS §9.5). |
| Deliverables | v1.0.0 zip, docs, release notes. |
| Testing tasks | Beta exit: 2 weeks with no Critical/High defects; daily reconciliation clean; owner acceptance tests AC-01…AC-21 (test-cases §3); the real-catalogue initial sync completes with a clean Verify phase. |
| Acceptance criteria | Owner acceptance criteria all pass on staging. |
| Risks | Real catalogues expose unhandled product data; owner hosting slower than R1 (publish measured rates per hosting profile). |
| DoD | Common DoD + owner sign-off. |
| Effort | 4–7 pw (+ beta calendar), Medium. |
| Gate | **G16** release approval. |

## 4. MVP (v1) vs later

| Area | v1 (MVP) | Later (with rough effort) |
|---|---|---|
| Product types | Simple, variable, variation, grouped, external | Extension types via the adapter registry: Subscriptions, Bundles, Composite, Bookings (≈ 2–5 pw each) |
| Fields | v1 field list in `woocommerce-product-mapping.md`; allow-listed meta; field mapping per destination | Arbitrary custom-meta mapping UI beyond the allow-list (≈ 3–5 pw); reviews (out of scope unless requested) |
| Relationships | One-way (default) and two-way with explicit `incoming_fields`; three `local_edit_policy` values | Per-field policy overrides (≈ 1–2 pw, pending D-29 follow-up, SMF §3.3) |
| Prices | Price rules per destination (multiplier, rounding, currency guard) | Multi-currency conversion / FX feeds (≈ 4–8 pw) |
| Jobs | Initial sync, resync, reconcile, apply_rules; checkpoints; dry run | Scheduled recurring resync jobs; job templates (≈ 1–2 pw) |
| Workers | `wp svmp worker` cron loop and daemon; Node fallback without cron | Horizontal Hub workers on several hosts as a supported, documented setup (≈ 2–3 pw; leases already allow it, CONC-06) |
| Language | Single language per site | Multilingual (WPML, Polylang) (≈ 6–12 pw) |
| Multisite | Sub-site activation as a Node | Network activation and network admin (≈ 3–6 pw) |
| Coordinator | WordPress Hub (D-20 c) | Standalone Hub service (D-20 b) (≈ 15–30 pw) |
| Scale claim | Measured envelope; "supports 100k" only if G14 condition (3) passes | Higher tiers after re-measurement |
| Orders | Not synced (D-27); only stock effects | — |
| UI | Light theme, desktop-first with responsive tables | Dark mode, full phone layouts (D-28) |
| Notifications | Notices, admin bar, email and signed webhooks with throttling (CS §13) | More channels, per-user preferences (≈ 1–2 pw) |
| Editor | Classic product editor (CS §3) | — |

## 5. Critical path and parallel work

**Critical path:** G3 → Phase 3 (spikes, targets) → Phase 4 → Phase 5 → Phase 6 → Phase 7 → Phase 8 → Phase 9 → Phase 10 → Phase 11 → Phase 12.

- Phase 8 may start in parallel with the second half of Phase 7 (the rule resolver and relationship model need only Phase 5 canonical state); G11 still follows G10.
- Phase 9 discover/export endpoints and the counter/checkpoint store can start during Phase 8; the runner needs G10 and the resolver.
- Phase 10 needs a working R1 on day one; R1 procurement starts at G12 minus 6 weeks.
- Track U is off the critical path while U4 lands within 3 weeks of G12; it becomes critical if G4 slips past the end of Phase 6.

```
Planning   P1 ──► P2 (design completion) ─────────────────┐
              └─► P3 (architecture, spikes, targets) ─────┴► G5/G6   [needs D-09/D-31, D-20, D-30; G4 needs D-29]
Backend          P4 ─► P5 ─► P6 ─► P7 ═══╗
                                    P8 ══╩═► P9 ─► P10 (R1) ─► P11 ─► P12
UI track               U1 (mocks) ─► U2 (with P7) ─► U3 (with P8) ─► U4 (with P9) ─► U5 ─► G13
Quality          CI + network env (P4) ─► fault harness (P6–P7) ─► D-1k/D-10k perf smoke (P7–P9) ─► R1 series (P10)
```

**Parallelisable work:**

| Work | Can run during | Condition |
|---|---|---|
| Docker network environment, CI pipeline | Phase 4 | One developer |
| React shell, components, stores | Phases 5–9 | Admin API contracts frozen per area; mock fixtures from contract tests |
| Media importer | Phase 6 | Shared ApplyResult contract |
| Rule resolver and payload filter (pure logic) | From Phase 6 | Rule model agreed in Phase 3 |
| AIMD controller and slot planner (pure logic) | From Phase 6 | Lane state model agreed in Phase 3 |
| Progress calculator and ETA rules (pure logic) | From Phase 7 | CS §19 formulas |
| Grouped/external adapters | Phase 8 | Adapter interface stable |
| Fault-injection harness, invariant audit, D-1k/D-10k perf jobs | Phases 6–9 (QA) | Network environment ready |
| R1 provisioning, dataset generation and snapshots | Phase 9 | D-09/D-31 confirmed |
| Native WC touch-points (PHP) | Phases 8–9 | Product status and mode APIs ready |
| Documentation drafts | From Phase 7 | — |

## 6. Top risks across the roadmap

| Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|
| D-20 decided as a standalone service after implementation starts | Low–Medium | Very high | Decide before G5; Hub logic behind interfaces and the REST contract (plugin-structure §4) |
| PT-02 not reachable: destination WC CRUD cost above ≈ 160 ms per simple product (BPP §12.2, RK-1) | Medium–High | High | Spikes S-2/S-9 before G5; apply efficiency (CS §18.5); re-baseline D-09 early rather than at G14; release without the claim (G14 rule 4) |
| Bulk jobs degrade storefronts (PT-03) | Medium | High | Node budgets, load hints, AIMD, presets, windows; PERF-07 rehearsal at D-10k in Phase 9 |
| Realtime starved by bulk (PT-05) | Low | High | Reserved realtime slot, supersede rule; TC-PRIO and CONC-02 from Phase 7 |
| Hub without a server runner on the owner's hosting | High (shared/managed) | High | A6; job start blocked without runner heartbeat; Site Health; stalled detection (PT-07) |
| Counter drift or wrong progress shown | Low | Medium | Same-transaction counters; recount command; REC-07 |
| Excluded fields overwritten by a code path that builds full payloads | Medium | High (data loss on destinations) | Payload built only from canonical state filtered per destination; "present keys only" rule on Nodes; TC-FX-* for every field type incl. full-snapshot, link and verify paths |
| Canonical state or job data exceeds Hub storage (D-30) | Medium | Medium | High-water mark design, retention, storage warning; measured in PERF-04b |
| Variation/attribute edge cases | High | Medium | Owner catalogue fixtures early; Phase 6 buffer |
| Hosting interference (WAF, header stripping, basic auth on staging) | Medium | Medium | Connection test in wizard; diagnostics; allow-lists |
| Shared stock correctness under concurrency | Medium | High | Deltas + `stock_seq` + stock/inbox transaction + E3401 + reconciliation; S-6; CONC-03 |
| R1 not available or not representative | Medium | High | A7; procure at G12 − 6 weeks; R2/R3 runs publish hosting-specific rates |
| Premature "100k" claim | Medium | High (trust) | Common DoD check; G14 rule 3; TC-245; claim withdrawn on regression (PTP §10) |
| Owner review latency | Medium | Medium | Fixed review slots per gate |

## 7. Approval gates summary

| Gate | After | Approves | Evidence |
|---|---|---|---|
| G1 | Phase 0 | Discovery complete | Answers to Group 1 |
| G2 | Phase 1 | v1 scope (§4) | Scope table signed |
| G3 | Phase 1 | PRD incl. Part B requirements | PRD v1.0 |
| G4 | Phase 2 | Designs incl. seven new screens | Mockups v1.0, a11y annotations; **D-29** answered |
| G5 | Phase 3 | Architecture, test strategy, PTP, PT targets | Architecture set, spike reports; **D-09/D-31, D-20, D-30** answered |
| G6 | Phase 3 | Start of implementation | Readiness checklist |
| G7–G12 | Phases 4–9 | Phase demo accepted | Demo + CI report + TC results (+ D-10k PTP rehearsal for G12) |
| G13 | Track U | UI acceptance | Usability tasks, axe report, screen-reader pass |
| G14 | Phase 10 | Performance exit and claim decision | PTP result records and summary; owner sign-off on D-09/D-31 |
| G15 | Phase 11 | Release candidate | Security and compatibility reports; G14 passed |
| G16 | Phase 12 | Release | Beta exit criteria; AC-01…AC-21 |
