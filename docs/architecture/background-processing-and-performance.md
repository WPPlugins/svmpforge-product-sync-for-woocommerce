# Background Processing and Performance

- **Version:** 0.1-draft
- **Date:** 2026-10-16
- **Status:** Proposed, awaiting owner approval (with canonical spec v1.2, D-09, D-20, D-30).
- **Binding inputs:** [`canonical-spec.md`](canonical-spec.md) v1.2 (Part B, §15–§21) and [`spec-review-resolutions.md`](spec-review-resolutions.md). Where this document and the canonical spec disagree, **the canonical spec wins**. Proposed changes to the spec are listed in §14 and are not in force until the spec is updated.
- **Related:** [`system-architecture.md`](system-architecture.md) §7, §11, §12 · [`synchronization-engine.md`](synchronization-engine.md) §12–§14 · [`data-model.md`](data-model.md) §4, §12, §17 · [`../testing/performance-test-plan.md`](../testing/performance-test-plan.md).

This is a planning document. It contains no plugin source code. Snippets are illustrative pseudocode.

**Verification labels** (as in canonical spec):

| Label | Meaning |
|---|---|
| **[V]** | Verified against an official or primary source via search extracts (direct page fetch is blocked in this environment). Re-check against the source in Phase 3. |
| **[K]** | Working knowledge of WordPress/WooCommerce/MySQL. Must be verified in Phase 3. |
| **[P]** | Our design decision or estimate, pending owner approval or measurement. |

---

## 1. Requirements recap

From the owner's high-performance requirements, mapped to canonical sections:

| # | Requirement | Canonical | Where handled here |
|---|---|---|---|
| R-1 | High-performance realtime sync without overloading any site | §18, PT-01, PT-03 | §6, §7, §9 |
| R-2 | Initial sync of 100,000+ products (with variations) | §17, PT-02 | §5, §12 |
| R-3 | Persistent, checkpointed background jobs that continue after the browser closes | §17.1–§17.3, §18.1 | §3, §4, §5 |
| R-4 | Accurate server-side progress; no simulated progress | §19 | §10 |
| R-5 | Per-destination rules | §16 | §9.1 (payload filtering) |
| R-6 | One-way and two-way modes | §15 | §6.5 (two-way traffic in lanes) |
| R-7 | Priorities so bulk jobs never starve realtime | §18.3, PT-05 | §6 |
| R-8 | Adaptive rate limiting and backpressure | §18.4 | §7 |
| R-9 | Stalled-job detection and recovery | §17.2, §18.2, PT-07 | §4, §5.5 |
| R-10 | Measurable targets; never claim 100k support until demonstrated | §20 | §11, §12, test plan |

**Design principles** [P]:

1. **Our tables are the queue; Action Scheduler is the clock.** Business state (jobs, deliveries, counters, checkpoints) lives in `svmp_*` tables. Action Scheduler (AS) only carries "run lane X / job Y now" triggers and recurring housekeeping (system-architecture §7).
2. **Every unit of work is idempotent and resumable.** A batch can be re-run any number of times without duplicate products or double-applied stock.
3. **The browser never drives processing** (canonical §18.1). Admin pages only read state.
4. **The destination decides how much it can take.** The Hub adapts to load hints and errors (AIMD); the Node enforces its own time and memory budgets.
5. **Realtime first.** Bulk work uses only the capacity that realtime leaves.
6. **Measure before claiming.** Every number in this document is a target or estimate until the performance test plan produces a result on R1.

---

## 2. Research findings

### 2.1 Action Scheduler throughput defaults and levers

| Finding | Label |
|---|---|
| The AS queue runner claims **25 actions per batch** by default; the filter `action_scheduler_queue_runner_batch_size` raises it (docs example: 100). A larger batch helps when actions are fast, because claiming has overhead. | [V] actionscheduler.org/perf |
| Each queue-runner request processes actions for at most **30 seconds** by default (`action_scheduler_queue_runner_time_limit`). Known host limits listed in the docs: WP Engine 60 s, Pantheon 120 s, SiteGround 120 s. | [V] actionscheduler.org/perf |
| AS runs **1 concurrent batch** by default (`action_scheduler_queue_runner_concurrent_batches`). The docs warn that raising it on web runners can substantially increase load and take a site down, because loopback requests keep firing. | [V] actionscheduler.org/perf |
| The docs say **WP-CLI is the best approach** to increase processing speed. | [V] actionscheduler.org/perf |
| `wp action-scheduler run` options: `--batch-size` (default 100), `--batches` (0 = until empty), `--hooks`, `--group`, `--cleanup-batch-size`, `--free-memory-on` (default 50), and `--force`, which runs even when the concurrent-batch limit is reached. | [V] actionscheduler.org/wp-cli, code reference mirrors |
| Filter `action_scheduler_claim_actions_order_by` (AS 3.4.0+) lets you change the ORDER BY of the claim query; dropping strict date ordering speeds up the claim and reduces deadlocks. Default order: priority, attempts, scheduled date, action ID. Extra args since 3.8.3/3.9.0. | [V] developer.woocommerce.com AS 3.4.0 post; code mirrors |
| The async request runner dispatches only in **admin** requests, at most **once every 60 s** (lock `async-request-runner`), sleeps 5 s between chained requests (`action_scheduler_async_request_sleep_seconds`), and can be disabled with `action_scheduler_allow_async_request_runner`. The WP-Cron hook is `action_scheduler_run_queue` on an `every_minute` schedule. | [V] code mirrors (not official docs) |
| WooCommerce's example "high volume" plugin raises time limit to 120 s, batch to 100, concurrency 5→10. AS 3.0's custom tables made such tweaks needed far less often. | [V] github.com/woocommerce/action-scheduler-high-volume |
| A heavily populated AS actions table can add significant per-item overhead (vendor report: ~1 s per product during imports). | [V-vendor, anecdotal] |

**Implication** [P]: our design never puts one AS action per delivery or per product. AS holds O(lanes + jobs) pending actions, not O(products). Throughput comes from our own worker loop (§3.4) that sends parallel HTTP requests inside one action, not from raising AS concurrency.

### 2.2 Action Scheduler 4.0

| Finding | Label |
|---|---|
| AS **4.0.0 ships with WooCommerce 11.0** (released 2026-08-04). | [V] developer.woocommerce.com WC 11.0 post |
| Changes named in the announcement: failed actions are **purged after 3 months**; **uniqueness checks include args**. The full list (including a daily cleanup change) was truncated in the extract. | [V, partial] developer.woocommerce.com "What's changing in AS 4.0.0" |
| A third-party summary says AS 4.0 requires WordPress 6.8+. | [Unverified] |

**Implication** [P]: our minimum is WC 10.8 (canonical §3), which bundles AS 3.x. We therefore **keep the per-lane group** (`svmp-lane-{site_id}`) for uniqueness, which works under both semantics. With AS 4.0, `unique` + args would also work, but we must not depend on it. We never rely on AS's own failed-action history (our state is in our tables), so the 3-month purge is harmless.

### 2.3 WP-Cron and `DISABLE_WP_CRON`

| Finding | Label |
|---|---|
| WP-Cron is a "virtual" cron triggered by page visits: tasks run late or not at all on quiet sites; busy sites can trigger overlapping runs; every page load performs a due-check. | [V-secondary] Kinsta, RunCloud, hosting KBs; Plugin Handbook recommends system cron [K] |
| `define( 'DISABLE_WP_CRON', true )` stops page-load spawning but does not block direct calls, so a system cron that calls `wp-cron.php` or WP-CLI still works. Set up the system cron **first**, otherwise scheduled tasks stop silently. | [V-secondary] |
| Verification commands: `wp cron event list`, `wp cron event run --due-now`, `wp cron test`. | [V-secondary] |
| PHP CLI sets `max_execution_time = 0` (unlimited) and this is hard-coded for the CLI SAPI. | [V] php.net features.commandline.differences; bug #73849 |

**Implication** [P]: a minute-granularity cron cannot by itself meet PT-01 (p50 ≤ 5 s). The cron must launch a **worker loop** that polls for work for ~55 s (§3.4). Because CLI has no execution-time limit, our worker enforces its own `--max-runtime`.

### 2.4 WordPress Heartbeat

| Finding | Label |
|---|---|
| Each Heartbeat tick is a POST to `admin-ajax.php`; it bypasses page caching and occupies a PHP worker for every tick. Default intervals reported as 15 s on the editor and 60 s elsewhere (sources differ, 15–120 s). Tunable through the `heartbeat_settings` filter. | [V-secondary] Delicious Brains, Perfmatters, hosting KBs |

**Implication** [P]: progress polling does **not** piggy-back on Heartbeat (canonical §19). A dedicated REST GET with ETag can return 304 cheaply and stops when the tab is hidden; Heartbeat payload hooks run for every plugin on every tick.

### 2.5 WooCommerce REST batch limit

| Finding | Label |
|---|---|
| WC REST batch endpoints cap create+update+delete items at **100** via `apply_filters( 'woocommerce_rest_batch_items_limit', 100, $rest_base )` in `WC_REST_Controller::check_batch_limit()`. | [V] WC code reference mirrors |
| WC 10.6 restricts Store API `per_page` to 1–100 (unrelated, same ceiling). | [V] developer.woocommerce.com 2026-02-23 |

**Implication** [P]: we do not use WC REST (canonical §9.6: no consumer keys). Our own `POST /node/apply-batch` has a lower, adaptive limit (≤ 25 items, ≤ 2 MB, ≤ 200 objects; canonical §17.3), because each item is a full `WC_Product::save()` with all third-party hooks and must fit a 20 s budget. WC's 100-item limit is a useful upper sanity bound: we never exceed it.

### 2.6 Term counting during bulk writes

| Finding | Label |
|---|---|
| `wp_defer_term_counting( true )` defers term count updates; passing `false` flushes the deferred counts. Introduced in WP 2.5.0 for bulk inserts such as imports. | [V] developer.wordpress.org |
| Trac #5377 reported ~6,500 queries saved on a 500-post import by deferring counts. | [V] core.trac.wordpress.org #5377 |
| Large WooCommerce imports re-run term recounts for each row, recounting the same categories and attributes repeatedly; a vendor defers the count to the end of the import. | [V-vendor] |
| Reported large-catalog import degradation: a 295k-product store's import throughput fell from ~15k to ~5k products/hour over six hours. | [V-forum, anecdotal] |
| WooCommerce also maintains its own product-category counts (visibility-aware) through `_wc_term_recount()` / `wc_recount_all_terms()`. Whether it honours `wp_defer_term_counting` must be checked. | [K] |

**Implication** [P]: defer core counting per batch (canonical §18.5) and **measure** WooCommerce's own recount separately. If WC recount dominates, offer a job-level option "defer WooCommerce term recount to job end" that runs one `wc_recount_all_terms()` at the end of the Transfer phase, as a separate low-priority action.

### 2.7 Runtime cache flushing

| Finding | Label |
|---|---|
| `wp_cache_flush_runtime()` (WP 6.0+) removes all items from the **in-memory** runtime cache and does not touch persistent backends (Redis/Memcached). Added for long-running cron / WP-CLI processes. Action Scheduler checks for it before use. | [V] developer.wordpress.org; make.wordpress.org 6.0 caching post (Trac #55080) |

**Implication** [P]: our WP minimum (≥ 6.9) always has it. Call it between items in apply batches and between iterations of the worker loop to keep memory flat. It does not invalidate the persistent cache, so it is safe for other requests.

### 2.8 Product lookup tables

| Finding | Label |
|---|---|
| `wc_product_meta_lookup` is maintained on save; full regeneration via `wc_update_product_lookup_tables()` queues AS work in stages. | [V] developer.woocommerce.com 3.6 post, code reference |
| WC 9.1 added an optimized fill path for the product attributes lookup table, and CLI `wp wc palt regenerate` / `regenerate_for_product <id>`. The optimized path is skipped if an extension replaced the products data store. | [V] developer.woocommerce.com 2024-06-20 |

**Implication** [P]: each copy save updates lookup tables synchronously or through AS. The perf test must count AS actions created per applied product on destinations (lookup regeneration can enqueue extra AS rows) and verify lookups are correct after a 100k job.

### 2.9 Keyset vs OFFSET pagination

| Finding | Label |
|---|---|
| OFFSET makes the server read and discard all preceding rows; keyset ("seek") pagination continues from the last seen key through an index and is stable under concurrent inserts. It cannot jump to arbitrary pages. | [V] use-the-index-luke.com/no-offset; jOOQ blog |
| Row-value comparison `WHERE (a, id) > (?, ?)` with a matching composite index; rows inserted behind the cursor are not seen. | [V-secondary] |

**Implication** [P]: all scans (discover, link, export, digest, failures list, cleanup) use keyset pagination on an indexed, immutable key (post `ID`, row `id`). Products created behind the cursor during a job are covered by realtime events (Catch-up phase), not by the scan.

### 2.10 Batch transaction sizes

| Finding | Label |
|---|---|
| Large DML should run in small, ordered, indexed chunks with autocommit; ~1,000 rows is a common starting chunk, lowered if replication lags. | [V] MariaDB "Big DELETEs" |
| Long-running transactions grow the InnoDB history list; when purge lag exceeds `innodb_max_purge_lag`, DML is delayed. | [V] dev.mysql.com InnoDB purge configuration |

**Implication** [P]: short transactions only (§8.4); never hold a transaction open across an HTTP call.

### 2.11 Congestion control (AIMD)

| Finding | Label |
|---|---|
| AIMD grows a window additively while there is no congestion and cuts it multiplicatively (typically by 1/2) on a congestion signal (loss/timeout, or explicit notification). Used in TCP congestion avoidance (RFC 5681). Multiple AIMD flows converge to fair sharing of a link; AIAD/MIMD do not. | [V] RFC 5681 summaries; Wikipedia AIMD |

**Implication** [P]: per-destination capacity uses AIMD (canonical §18.4), with 429/503/timeouts and Node load hints as the congestion signals. Several Hubs' lanes converging fairly is not relevant (one Hub), but convergence on a shared destination between realtime and bulk is handled by slots (§6), not by AIMD.

### 2.12 Conditional GET (ETag / 304)

| Finding | Label |
|---|---|
| For GET/HEAD, if the ETag matches `If-None-Match`, the server returns **304 Not Modified** with no body (and should include ETag, Cache-Control, Date, Vary). Defined in RFC 9110 §13. | [V] MDN If-None-Match |

### 2.13 Page Visibility API

| Finding | Label |
|---|---|
| `document.visibilityState` is `visible` or `hidden`; `visibilitychange` fires on change; `document.hidden` is the boolean. Intended to stop unnecessary work in background tabs. Baseline across browsers since 2015. | [V] MDN Page Visibility API |

### 2.14 Request compression

| Finding | Label |
|---|---|
| The WordPress HTTP API (`WP_Http_Encoding`) supports gzip/deflate **responses** (adds `Accept-Encoding`, decompresses on receipt). | [V] developer.wordpress.org WP_Http_Encoding |
| No evidence that WordPress REST decodes a gzip **request** body (`Content-Encoding: gzip`). PHP only parses form-encoded bodies; a plugin must read the raw body and `gzdecode()` it. | [K, not found in sources] |

**Implication** [P]: request compression is an **optional, negotiated** capability (§9.3), never assumed.

### 2.15 WooCommerce webhooks (alternative considered)

| Finding | Label |
|---|---|
| WooCommerce webhooks are delivered with `wp_remote_post()` in the background; a webhook is **disabled after more than 5 consecutive failed deliveries** (`woocommerce_max_webhook_delivery_failures`, default 5). | [V] WC REST docs; `WC_Webhook::failed_delivery` |
| Support thread: 100k pending webhook delivery actions crowding out other scheduled actions. | [V-forum] |

---

## 3. Evaluated alternatives and decision

### 3.1 Options

| # | Option | Description |
|---|---|---|
| A | WP-Cron only | Our tables + WP-Cron events, traffic-triggered |
| B | Action Scheduler + WP-Cron | AS as trigger/clock, runner via WP-Cron and AS async loopback (no server cron) |
| C | Action Scheduler + system cron | AS as trigger/clock; `DISABLE_WP_CRON`; system cron each minute runs `wp svmp worker --max-runtime=55` (or `wp action-scheduler run`) under `flock` |
| D | Long-running WP-CLI worker under systemd | `wp svmp worker --max-runtime=300 --memory-limit=256M`, restarted by systemd; AS still holds triggers and housekeeping |
| E | WooCommerce webhooks | Use WC's built-in product webhooks as the change transport |
| F | Custom queue table only | Our own runner, no AS |
| G | External broker | Redis Streams / RabbitMQ / SQS between Nodes and Hub |
| H | Separate coordination service | A non-WordPress Hub (e.g. a service with PostgreSQL and a durable queue) implementing the same REST contract (D-20 option c) |

### 3.2 Trade-off table

Scores: ● good, ◐ acceptable, ○ poor.

| Criterion | A | B | C | D | E | F | G | H |
|---|---|---|---|---|---|---|---|---|
| Available on shared hosting | ● | ● | ◐ (needs cPanel cron) | ○ | ● | ● | ○ | ○ |
| Available on managed WP | ● | ● | ● (platform cron) | ○ (no daemons, usually) | ● | ● | ○ | ○ |
| Durability of state | ● (our tables) | ● | ● | ● | ◐ (WC retries few times, then disables) | ● | ● | ● |
| Latency independent of traffic | ○ | ○ | ● (loop mode) | ● | ○ | ○ | ● | ● |
| Throughput for 100k jobs | ○ | ○ | ◐–● | ● | ○ | ○ | ● | ● |
| Load isolation from storefront PHP-FPM | ○ (runs inside visitor requests) | ◐ (loopbacks use FPM workers) | ● (CLI process) | ● | ○ | ○ | ● | ● |
| Ordering, per-GPID blocking, deltas, stock semantics | ● (ours) | ● | ● | ● | ○ (full payload, no ordering, no stock deltas) | ● | ◐ (still needs our logic) | ● |
| Observability in WP admin | ◐ | ● (AS UI + ours) | ● | ● | ◐ | ◐ | ○ | ◐ |
| Ops cost / extra infrastructure | ● none | ● none | ◐ one cron line | ◐ systemd unit | ● none | ● none | ○ broker + consumers | ○ separate app + DB |
| Re-implements solved problems | ◐ | ● no | ● no | ● no | ● no | ○ locking, retries, UI | ◐ | ○ everything |
| Fits "one plugin on every site" | ● | ● | ● | ● | ● | ● | ○ | ○ |

### 3.3 Decision [P] (consistent with canonical §18.1)

- **Queue = our tables. Trigger/clock = Action Scheduler. Throughput = our worker loop.** (B within C/D.)
- **Hub:** requires C or D. Option A/B alone is **not supported** for a Hub; the Hub refuses to start a job of type `initial_sync` with more than 1,000 eligible products when no server runner has checked in during the last 10 minutes, and shows why [P].
- **Nodes:** C or D recommended; B accepted with best-effort latency.
- **Rejected:** A (traffic-dependent, runs in visitor requests), E (no ordering, no deltas, auto-disables after failures, full payloads, no stock semantics, and it still needs a receiver with all our logic), F (re-implements AS's durable triggers and admin visibility for no gain), G for v1 (not available on target hosting; still needs WP consumers).
- **Future:** H is the documented path beyond the WordPress Hub envelope (system-architecture §11.4; D-20). The REST contract is identical, so Nodes do not change.

### 3.4 The worker (`wp svmp worker`) [P]

One command, two modes:

| Mode | Invocation | Use |
|---|---|---|
| Cron loop | `* * * * * flock -n /tmp/svmp-worker.lock wp svmp worker --max-runtime=55 --memory-limit=256M` | Shared (with cron) and managed WP |
| Daemon | systemd unit `ExecStart=wp svmp worker --max-runtime=300 --memory-limit=256M`, `Restart=always`, `RestartSec=2` | VPS / dedicated |

Illustrative loop:

```text
worker(max_runtime, memory_limit):
    register runner heartbeat (option svmp_runner_seen = now, mode, pid, host)
    while elapsed < max_runtime and memory < 0.80 × memory_limit:
        watchdog_if_due()                       // §4.2, at most once per 60 s across all workers
        lanes = lanes_with_work()               // svmp_lanes.has_work = 1, cheap indexed read
        if lanes empty: sleep(1 s); continue    // idle poll: 1 cheap query per second
        plan = schedule(lanes, global_slots = 8) // §6: weighted slots, round-robin across lanes
        responses = send_parallel(plan)          // Requests multi; each request ≤ 25 s
        record_results(responses)                // short transactions, counter flush per batch
        adjust_capacity(responses)               // §7 AIMD
        jobs_step()                              // advance discover/link/export cursors when lanes have room
        wp_cache_flush_runtime()
    release leases held by this worker; exit 0   // systemd or next cron tick restarts
```

- Leases (canonical §18.2) let several workers run safely; `flock` only prevents pile-up of cron-launched copies on one host.
- `SIGTERM` (systemd stop, deploys): finish the in-flight requests (≤ 25 s), record results, release leases, exit [P; uses `pcntl` when available, otherwise relies on leases].
- The same command also executes due AS actions in group `svmp*` (equivalent to `wp action-scheduler run --group=...`), so a site needs only one runner line [P].

### 3.5 Recommendation per deployment model

| Deployment | Hub | Node | Expected realtime latency (target) | Bulk preset |
|---|---|---|---|---|
| **Shared hosting with cPanel cron** | Not recommended. Allowed only for ≤ 3 stores and ≤ 5k products, cron loop mode, every minute | Cron loop mode (C) | Hub+source with cron loop: PT-01 target; else best effort | Shared hosting (10 / 1 / 30) |
| **Shared hosting without cron** | Not supported | B (AS async + WP-Cron), "fast kick" on shutdown (system-architecture §12.3) | Best effort: seconds to many minutes, traffic-dependent; reported, no target | Shared hosting |
| **Managed WordPress** (platform cron, WP-CLI, no daemons) | C: platform cron each minute with `--max-runtime=55`; `DISABLE_WP_CRON` | C | PT-01 | Managed WP (25 / 2 / 120) |
| **VPS / dedicated** | D: systemd daemon; plus a cron safety net `*/5 * * * * flock -n … wp svmp worker --max-runtime=55` that exits immediately if the daemon's heartbeat is fresh | D or C | PT-01 | VPS (50 / 4 / 300) |
| **Beyond the envelope** (§11) | H (future, D-20) | unchanged | — | — |

### 3.6 Fallback behaviour when the runner is missing [P]

| Condition | Detection | Behaviour |
|---|---|---|
| Hub runner heartbeat > 3 min old | `svmp_runner_seen` option | UI banner "Background runner not running" with the cron line to add; Site Health critical; running jobs become `stalled` after 3 min without progress (canonical §17.2); realtime lanes are still drained opportunistically by AS's own runner (WP-Cron / async), with one lane batch per run and the shared-hosting preset applied |
| Node runner heartbeat missing, probes succeed | Heartbeat intake (canonical §7) | "Background runner may be missing" on that site; outbox push relies on AS async/WP-Cron and the shutdown fast kick; deliveries **to** that Node are unaffected (they are Hub-driven) |
| Runner returns | Fresh heartbeat | Watchdog re-queues stalled workers within one run (PT-07: ≤ 2 min) |
| Admin opens the dashboard while runner is missing | Admin REST call | The watchdog may run as a side effect (canonical §18.2) — it only fixes state (stalled marks, re-queue), it does **not** process deliveries in the browser's request |

---

## 4. Job lifecycle

### 4.1 State machine (job level, canonical §17.2)

```mermaid
stateDiagram-v2
    [*] --> queued: admin creates job (after dry run)
    queued --> running: worker acquires lease
    running --> paused: admin pause / maintenance window / backpressure hold / lane circuit open on all targets
    paused --> queued: admin resume / window ends / circuit closes
    running --> retrying: all non-final items are retry_scheduled
    retrying --> running: retry becomes due
    running --> stalled: lease expired AND no progress or delivery sent for 3 min AND work is due
    retrying --> stalled: lease expired AND no progress 3 min AND due retries exist
    stalled --> queued: watchdog re-queues (runner available)
    running --> completed: all targets final, no failures
    running --> completed_with_errors: all targets final, some needs_admin/partial
    retrying --> completed_with_errors: retries exhausted
    running --> failed: source unreachable > job timeout (E5005) / auth lost (E2xxx)
    stalled --> failed: source unreachable > job timeout
    failed --> queued: admin resume (resumable from checkpoint)
    queued --> cancelled: admin cancel
    running --> cancelled: admin cancel (in-flight items finish)
    paused --> cancelled: admin cancel
    stalled --> cancelled: admin cancel
    completed --> [*]
    completed_with_errors --> [*]
    cancelled --> [*]
```

Notes [P]:
- `completed_with_errors` can be followed by a **new** job "Retry failed items" scoped to the job's `needs_admin` deliveries; the old job stays final for audit.
- `stalled` always carries a reason: `runner_missing`, `lease_lost` (E5004), `worker_crashed`, `db_unavailable`.
- Each target (`svmp_job_targets.state`) has its own state from the same set, so one slow destination does not block the others. The job state is derived: worst non-final target state wins (`stalled` > `running` > `retrying` > `paused` > `queued`), and the job is final only when every target is final.

### 4.2 Watchdog [canonical §18.2, detail P]

Runs every minute (recurring AS action), at the start of each worker loop iteration (at most once per 60 s across workers via an atomic `UPDATE … WHERE last_run < NOW() - 60`), on Hub admin REST calls and on heartbeat intake.

```text
watchdog():
    for job in jobs where state in (running, retrying) and lease_until < now:
        if last_progress_at < now - 3 min and work_remains(job):
            set state = stalled, reason = runner_status()            // runner_missing if svmp_runner_seen stale
    for job in jobs where state = stalled:
        if runner_available(): set state = queued, lease cleared; enqueue svmp_job_step(job) (unique group)
    UPDATE deliveries SET status = pending WHERE status = processing AND locked_until < now - 5 min   // reaper
    for lane in lanes where lease_until < now and has_work: clear lease; enqueue svmp_dispatch_lane
    sample_progress()                                                  // §10.1, one row per active job per minute
```

---

## 5. Initial sync

### 5.1 Phases

| Phase | Work | Unit / page | Checkpoint | Output |
|---|---|---|---|---|
| 1. Discover | Source scans eligible product IDs by keyset (`ID > :cursor ORDER BY ID LIMIT 500`), ID-only reads, applies type and filter rules locally where possible, returns IDs + type + SKU + GTIN + variation count + `_svmp_gpid` if present | 500 IDs | `svmp_export_cursors` on the source (`job_id`, `scope=discover`, `last_id`) and `checkpoint.discover_cursor` on the Hub | `discovered`, `eligible`, `skipped_by_reason` per target |
| 2. Link | For destinations with existing products: Hub sends SKU/GTIN pages to the destination; destination looks them up in `wc_product_meta_lookup` (`sku` index [K]) and returns matches; variations matched within linked parent | 500 SKUs | `checkpoint.link_cursor` | `svmp_map` rows (linked), "Needs review" list |
| 3. Transfer fields | Hub pulls export batches from source (keyset over the same scope); intake assigns GPIDs/GVIDs idempotently; stores canonical state; creates one `bulk` delivery per product per destination; lanes apply via `apply-batch` | 25 products, ≤ 200 objects (parent + variations), ≤ 2 MB | `checkpoint.export_cursor` on Hub (advanced in the same transaction that inserts the batch's deliveries) | deliveries `succeeded` / `failed_*`, counters |
| 4. Transfer media | Per delivery `next_stage = media`; separate slot share (§6); destination downloads from source host, dedupes by sha256 | 1 product (≤ N images) per item; up to 5 items per media batch within the time budget | Delivery stage + media counters | `media_done`, `partial` |
| 5. Catch-up | Realtime events during the job flow normally at priority 0 with higher versions; stale bulk items are `skipped_stale` | — | — | No loss, no double apply |
| 6. Verify | Keyset digest comparison of source vs destination for the job scope; mismatches re-queued **once** at `reconcile` priority, then reported | 500 rows per digest page | `checkpoint.verify_cursor` | Verify report |

Phases 3 and 4 overlap: media for product N can run while fields for product N+100 are in flight. Phase 2 must finish before Phase 3 for a given destination (otherwise creates could duplicate SKU-matched products). Phase 6 starts per target when its Transfer and Media counters are final.

**Export pull** [P, see §14 issue I-4]: the canonical spec says "the source exports snapshots in batches" but does not name the endpoint. This document assumes a Hub-driven, signed `POST /node/export-batch { job_id, after_id, limit, fields_scope }` that returns snapshots for the next IDs after `after_id` within the job's discover scope. Hub-driven pull means the Hub controls the export rate against the slowest destination's capacity (no unbounded backlog on the Hub), and the source never needs a runner for the job.

**Flow control between export and apply** [P]: the Hub exports the next batch only when `pending + processing` bulk deliveries for every active target of the job are below `2 × concurrency × batch_size` (a high-water mark). The Hub therefore never materialises 100k deliveries at once; at most a few hundred bulk rows per destination are open at any time. This bounds Hub DB growth during the job and keeps lane queries small.

### 5.2 Sequence diagram

```mermaid
sequenceDiagram
    autonumber
    actor Admin
    participant UI as Hub admin UI (browser)
    participant Hub as Hub (REST + worker)
    participant Src as Source Node A
    participant Dst as Destination Node B

    Admin->>UI: Start initial sync A→B (after dry run)
    UI->>Hub: POST /admin/jobs {type: initial_sync, source: A, targets: [B]}
    Hub->>Hub: insert svmp_jobs (queued), svmp_job_targets; enqueue svmp_job_step (unique)
    Hub-->>UI: 201 {job_id}
    Note over UI: Browser may close now. Polling only reads counters.

    loop Discover (keyset pages of 500)
        Hub->>Src: POST /node/discover {job_id, after_id, limit: 500, filter}
        Src->>Src: SELECT ID … WHERE ID > after_id ORDER BY ID LIMIT 500; save export cursor
        Src-->>Hub: {ids, types, skus, next_after_id}
        Hub->>Hub: tx: counters += page; checkpoint.discover_cursor = next_after_id
    end

    opt Destination has existing products
        loop Link (pages of 500 SKUs)
            Hub->>Dst: POST /node/link-lookup {skus, gtins}
            Dst-->>Hub: matches / ambiguous
            Hub->>Hub: tx: upsert svmp_map (linked), review list, checkpoint.link_cursor
        end
    end

    loop Transfer fields (while below high-water mark)
        Hub->>Src: POST /node/export-batch {after_id, limit: 25}
        Src-->>Hub: snapshots (≤ 200 objects, ≤ 2 MB)
        Hub->>Hub: tx: assign GPIDs, upsert svmp_product_state, insert bulk deliveries (unique job,site,gpid), checkpoint.export_cursor
        Hub-->>Src: (next call carries assigned gpids for ApplyContext write-back)
        Hub->>Dst: POST /node/apply-batch {items ≤ 25, phase: fields}
        Dst->>Dst: per item: inbox claim, CRUD save in ApplyContext, budgets
        Dst-->>Hub: per-item results + X-Svmp-Load (+ incomplete?)
        Hub->>Hub: tx: delivery statuses + counters flush; AIMD adjust
    end

    par Media phase (own slot share)
        Hub->>Dst: POST /node/apply-batch {phase: media, items}
        Dst->>Src: GET image (no redirects, pinned, allowed host)
        Dst-->>Hub: applied | partial | failed
    end

    Note over Src,Dst: Catch-up: realtime events (priority 0) keep flowing; older bulk items → skipped_stale

    loop Verify (digest pages of 500)
        Hub->>Src: GET /node/digest?after=…
        Hub->>Dst: GET /node/digest?after=…
        Hub->>Hub: diff; re-queue once (reconcile priority)
    end
    Hub->>Hub: job → completed / completed_with_errors
```

### 5.3 Checkpoint semantics [P]

- `svmp_job_targets.checkpoint` (JSON) = `{ phase, discover_cursor, link_cursor, export_cursor, verify_cursor, batch_seq, updated_at }`. The source keeps a mirror in `svmp_export_cursors` for diagnostics and to restart its own scans cheaply.
- **Commit-then-advance:** a cursor advances in the **same DB transaction** that persists the batch's effects (counters, map rows, deliveries). If the transaction does not commit, the cursor does not move, and the batch is re-run. Rework is therefore at most one batch per destination per phase (PT-06).
- **Cursors are keys, not offsets.** A cursor is the last processed post `ID` (or `(sku, id)` for link pages). Deleting or inserting products during a job never shifts it.
- **Apply progress is not a cursor.** Within Transfer, the authority is each delivery's status. Restart re-sends only non-final deliveries; final ones are never re-sent.
- **Restart from scratch** clears cursors and counters but keeps `svmp_map` and deliveries; idempotency (§5.4) prevents duplicates.

### 5.4 Idempotency [P]

| Step | Idempotency key | Effect of a repeat |
|---|---|---|
| Discover page | (`job_id`, `after_id`) | Counters recomputed for the page only if the cursor had not advanced (commit-then-advance) |
| Link page | `svmp_map` unique (`gpid`, `site_id`) | Upsert; no new rows |
| GPID assignment | `svmp_map` unique (`source_site`, `source_id`, kind) | Same GPID returned |
| Bulk delivery creation | **new unique key** (`job_id`, `site_id`, `gpid`) on `svmp_deliveries` (§8.1, §14 I-2) | `INSERT IGNORE`; no duplicate deliveries |
| Event for a bulk snapshot | Deterministic `event_id` per (job, gpid, version) [P] | Inbox dedupe on the Node |
| Apply item | Inbox `event_id` + version gate (`version > applied`) | Stored result returned, or `skipped_stale` |
| Create on destination | `target_local_id` / `svmp_local_map` / SKU-unlinked check (E3001) | No second product |
| Stock baseline | Only on create/link, inside the inbox transaction | Never double-applied |
| Media | `_svmp_sha256` dedupe | Existing attachment reused |
| Counter flush | Same transaction as status change; status transitions guarded `WHERE status = old` | A replayed result changes 0 rows, so counters do not double-count |

### 5.5 Interruptions

| Interruption | What happens | Recovery | Rework |
|---|---|---|---|
| Browser closed / admin logs out | Nothing; processing is server-side | — | 0 |
| Admin pauses | Job `paused`; no new exports/applies; in-flight requests finish and are recorded | Resume → `queued` → continues from checkpoint | 0 |
| Admin cancels | No new work; in-flight finish; non-final bulk deliveries → `cancelled`; created copies stay and are listed | — | — |
| Hub worker killed mid-batch (SIGKILL, OOM, deploy) | Uncommitted batch rolls back; claimed deliveries stay `processing`; lease expires | Watchdog: lease expiry → reaper returns deliveries > 5 min to `pending`; job `stalled` → `queued` | ≤ 1 batch per destination; Node inbox returns stored results for items it already applied |
| Hub PHP-FPM restart | Admin requests fail briefly; CLI worker unaffected (separate process) | — | 0 |
| Hub MySQL restart | Worker queries fail → worker exits non-zero; transactions roll back | systemd/cron restarts worker; leases expire; reaper | ≤ 1 batch |
| Source Node down during Discover/Export | Requests fail as temporary; job target stays `running` with no progress → `paused` (reason `source_unreachable`) after 5 failed probes [P] | Probe success resumes; after job timeout (6 h, canonical E5005) → `failed`, resumable | 0 (cursor did not advance) |
| Destination down | Lane circuit opens → `held`; that target → `paused` (reason `destination_circuit_open`); other targets continue | Probe success drains lane in order | ≤ 1 batch (lost acks resolved by inbox) |
| 503/429 storm at destination | AIMD halves batch and concurrency; honours `Retry-After` (cap 1 h); E1007 recorded | Additive increase after 5 healthy batches | 0 (retries are not rework) |
| Destination hits time/memory budget | Returns processed subset + `incomplete: true` (E1008) | Remainder re-queued at once; AIMD treats as soft signal (§7) | 0 |
| Network partition Hub↔destination after apply (lost ack) | Hub sees timeout; delivery retried | Inbox returns stored result | 0 product rework, 1 extra request |
| Hub AS runner / worker stopped | No progress; job `stalled` after 3 min (PT-07) | Runner back → re-queued within ≤ 2 min | 0 |
| Plugin upgrade mid-job | `svmp_maintenance` lock: workers stop taking work, endpoints return 503 | Lock cleared → jobs resume; schema of checkpoints versioned | ≤ 1 batch |
| Source product edited during job | Realtime event v+1 at priority 0 | Bulk item for v → `skipped_stale` | 0 |
| Source product deleted during job | Realtime `product.deleted` routed per deletion policy; export of a missing ID returns `gone` | Counter `skipped_by_reason.deleted` | 0 |
| Rule change during job | Each delivery records `rule_set_version`; dispatch re-checks exclusions (BR-012) | Newly excluded → `excluded`; newly included is **not** back-filled (canonical §16) | 0 |
| Key rotation during job | 10-minute grace for the old key (canonical §9.1) | — | 0 |
| Clock skew > 300 s on a site | E2002, permanent → target `paused` with admin hint | Fix clock, resume | 0 |
| Disk full on destination (media) | Media items fail (E4101 temporary, or E5001) → `partial`; fields phase unaffected | Admin frees disk; retry partial | media items only |
| Disk full on Hub | Inserts fail E5001; worker backs off; jobs `paused` (reason `hub_storage`) | Free space; resume | ≤ 1 batch |
| Auth lost (key revoked, E2003/E2009) | Target `failed` | Re-pair, resume | 0 |

---

## 6. Lanes, priority classes and weighted slots

### 6.1 Classes (canonical §18.3)

| Class | `priority` | Contents | Slot cap with concurrency C |
|---|---|---|---|
| realtime | 0 | Incremental changes, stock deltas, two-way proposed changes and their `resolve` applies | C (all slots) |
| bulk | 5 | Initial sync, resync, apply-rules fields | `max(1, C−1)` combined with media |
| media (sub-class of bulk) | 5 + `next_stage = media` | Image phase | `max(1, floor((C−1)/2))` within the bulk cap [P] |
| reconcile | 9 | Verify, nightly repair | Only when no realtime or bulk is waiting, 1 slot [P] |

### 6.2 Scheduling rule per lane [P, refining canonical §18.3]

At each scheduling tick the lane has `C` slots (from `svmp_lanes.concurrency`). Let `in_flight[class]` be busy slots.

```text
free = C − Σ in_flight
fill(free):
    1. realtime first: take up to `free` realtime items (per-GPID ordering applies)
    2. if realtime is still waiting: stop (all free slots went to realtime)
    3. bulk_cap = max(1, C − 1) − (in_flight.bulk + in_flight.media)
       // for C ≥ 2 this cap itself keeps ≥ 1 slot free for realtime at all times
    4. media_cap = max(1, floor((C − 1) / 2)) − in_flight.media
       give min(bulk_cap, media_cap) to media items, rest of bulk_cap to field items
    5. reconcile only if nothing else is waiting and a slot is free
```

- A "slot" is one in-flight HTTP request. A bulk request carries a batch (up to `batch_size` items); a realtime request carries up to `batch_size` realtime items too, so realtime bursts (e.g. a sale) are batched [P].
- With **C = 1**, bulk and realtime share the single slot; realtime is picked first at every tick. The worst-case realtime wait is one in-flight bulk batch (≤ 20 s Node time budget + RTT). This bound is why the Node time budget exists.
- Across lanes, the worker allocates the **global** Hub concurrency (default 8) by deficit round-robin: each lane with work gets at least one slot per round, realtime lanes first.

**Implementation note (0.14.0-beta.5).** A lane is ticked by one runner at a time, and a tick sends its requests in parallel and waits for all of them, so `in_flight` is empty whenever a tick plans. A slot kept free for live changes that are not there would therefore stay unused for the whole tick: the reservation R applies only while realtime items wait (`bulk_cap = max(1, C − R)` then, `C` otherwise). A live change that arrives during a bulk tick goes out at the next tick, after at most one bulk batch (≤ 20 s store budget + round trip), as with C = 1. When bulk fields and media share a single slot (`bulk_cap = 1`), they take turns tick by tick (`latency_window.turn`), so product fields never wait behind every image of a job. Due candidates skip variations whose parent waits for a retry or is held (`LaneScheduler::candidates()`), so a waiting variable product never fills the window and stops the rest of the lane.

### 6.3 Worked example

Destination B, `C = 3` (managed WP preset reached 3 after ramp-up), `batch_size = 25`. A 100k initial sync is running; at t=0 a shop manager on store A bulk-edits prices of 40 products, and store C sells 3 items (shared stock).

Caps for C = 3: bulk + media ≤ max(1, C−1) = **2**; media ≤ max(1, floor(2/2)) = **1**.

| Tick | Realtime waiting | In flight before tick | Free | Allocation | Rule applied |
|---|---|---|---|---|---|
| t0 | 0 | bulk 1 | 2 | **+1 media** → bulk 1, media 1; 1 slot left idle | bulk+media cap 2 reached |
| t1 | 43 (40 price edits + 3 stock deltas) | bulk 1, media 1 | 1 | **+1 realtime (batch of 25, stock deltas first by created order)** | Realtime first |
| t2 | 18 | media 1, realtime 1 (the bulk batch finished) | 1 | **+1 realtime (batch of 18)** | Realtime still waiting → bulk gets nothing |
| t3 | 0 | media 1, realtime 1 | 1 | **+1 bulk** → media 1, realtime 1, bulk 1 | bulk+media = 2 ≤ cap |
| t4 | 0 | media 1, bulk 1 (realtime done) | 1 | **none — slot stays free** | Cap reached; the free slot is the realtime reservation |
| t5 | 2 (a sale on store C) | media 1, bulk 1 | 1 | **+1 realtime (batch of 2)** immediately | No waiting for a bulk batch to finish |

So the steady state of a running job is **2 slots busy (fields + media, or 2 × fields when there is no media work) and 1 slot always free** for realtime. Realtime latency during bulk is one dispatch tick (≤ 1 s with the worker loop) plus one apply — not a bulk batch duration — which is what PT-05 measures. With C = 1 there is no free slot: realtime is picked first at the next tick and waits at most one in-flight bulk batch (≤ 20 s budget).

Expected realtime latency in this example (estimate [P]): price-edit batch of 25 at ~200 ms/item ≈ 5 s Node time + ~1 s queueing; the 40 edits complete within ~12 s; stock deltas (in the first batch) within ~6 s.

### 6.4 Supersede rule

Per-GPID ordering applies across classes (canonical §18.3): when a realtime version N+1 exists for a GPID whose bulk item at version N is still `pending`, the bulk item is marked `skipped_stale` (reason `superseded`) without being sent, and its counter moves to `skipped`.

### 6.5 Two-way traffic

A destination's change in a `two_way` relationship (`incoming_fields`) enters as a realtime event from B, becomes a proposed change, then a `resolve` apply to the source A on **A's** lane at priority 0, then v+1 to all copies at priority 0. Two-way therefore costs ≈ 1 extra realtime request on the source lane plus a no-op apply on B (hash matches). It never uses bulk slots.

---

## 7. Adaptive capacity (AIMD), load hints and self-protection

### 7.1 Per-lane state (`svmp_lanes`, canonical §18.4)

`concurrency` (1..`max_concurrency`), `batch_size` (5..`max_batch`), `rpm_limit`, `tokens`, `latency_p95_ms` (EWMA over the last 20 batches), `error_rate`, `healthy_streak`, `backoff_until`, `last_load_hint`, `lease_owner`, `lease_until`, `has_work`.

### 7.2 Algorithm

```text
on_batch_result(lane, result):
    record apply_ms, status, load_hint(q, t, m, l)
    signal = classify(result)

    classify:
      HARD  if http in {429, 503} or timeout or E1007 or apply_p95 > 10 s
            or hint.m > 85 or hint.q growing for 3 consecutive batches
      SOFT  if result.incomplete (E1008) or 4 s ≤ apply_p95 ≤ 10 s
      OK    if apply_p95 < 4 s and no errors in batch
      (permanent item errors E3xxx do not count as congestion)

    switch signal:
      HARD:
        lane.batch_size  = max(5, floor(lane.batch_size / 2))
        lane.concurrency = max(1, floor(lane.concurrency / 2))
        lane.healthy_streak = 0
        if Retry-After: lane.backoff_until = now + min(Retry-After, 1 h)
        else if 429/503 repeated 3× in 2 min: lane.backoff_until = now + 30 s × 2^k (cap 10 min)
      SOFT:
        lane.healthy_streak = 0                              // hold, do not grow
        if incomplete twice in a row: lane.batch_size = max(5, floor(lane.batch_size / 2))
      OK:
        lane.healthy_streak += 1
        if lane.healthy_streak >= 5:
            if lane.batch_size < lane.max_batch: lane.batch_size += 5
            else if lane.concurrency < lane.max_concurrency: lane.concurrency += 1
            lane.healthy_streak = 0

before_send(lane):
    if now < lane.backoff_until: skip lane (realtime too — the destination asked us to stop)
    if not token_bucket(lane, rpm_limit).take(): skip this tick
    if global_in_flight >= hub_global_concurrency: skip this tick
```

- **Realtime and backoff:** `backoff_until` applies to all classes, because a 429/503 means the destination is overloaded. Realtime items wait in order; they are not dropped [P].
- **Start state:** a new lane starts at the preset's values; a job start does not reset learned values, but a lane idle for 24 h decays to the preset [P].
- **Ceilings:** `max_batch` and `max_concurrency` come from the preset; the admin may lower them per destination, and may raise them only within hard caps (batch 50, concurrency 8) [P].

**Implementation notes (0.14.0-beta.5).**

- **Overload answers** are HARD: HTTP 429, 502, 503, 504, 508 (the entry-process limit of shared hosting: LiteSpeed, CloudLinux) and 520–524 (a CDN that gave up waiting), with timeouts, E1007, slow answers, memory over 85 % and a growing queue. Other errors are NEUTRAL and change nothing: a refused connection, a redirect, a 500, an authentication error, a firewall page.
- **Speed per unit:** `apply_ms` is the time per product of a batch (`elapsed_ms / processed`) and per downloaded image in the media phase (reused and unreached images do not count); a single request counts as one unit. A batch that fills the store's time budget on purpose is not a slow store.
- **Growth:** after 5 healthy requests, the batch grows by 5, unless a batch came back `incomplete` in the last 5 minutes (the store's time budget, not the batch size, limits a request): then concurrency grows first, and the batch only once concurrency is at its maximum.
- **Batch-level failures** (`Dispatcher::complete()`): 413 halves the batch (§9.4). A timeout, or an answer with status ≥ 400 that Product Sync did not send (no signature, no `svmp_code`) and that is not an overload answer — a firewall rule, a PHP error page — may be caused by one product: the items go back to the queue without using an attempt and the lane's batch becomes `min(batch, ⌊n/2⌋)`, so such a product ends up alone and only it uses its attempts. A refused connection, a redirect, an overload answer or an error from Product Sync fails every item of the batch normally (attempt, back-off). An answer that holds the lane (E2001–E2004, E2007–E2009; a 401, 404 or 410 that Product Sync did not send maps to E2001 or E2007) holds it.
- **Probes:** a store is marked offline after two failed probes in a row (and 3 minutes without contact); the Hub's own shop (`is_self`) is never probed. A successful probe brings that lane's `retry_scheduled` deliveries whose last error is E1001–E1007 forward to now, so a store that was down gets its waiting items when it answers, not after their back-off.

### 7.3 Node load hints

Every Node response includes `X-Svmp-Load: q=<inbox queue depth>; t=<apply ms>; m=<memory %>` and optionally `l=<loadavg 1m>` when `sys_getloadavg()` works (canonical §18.4). The Hub treats `l` as advisory only (shared hosts often report the host's load, not the account's) [P]. `q` is the number of `applying` inbox rows plus queued local AS actions in group `svmp` — a growing `q` means the Node's own runner is behind.

**Node admission control** [P]: a Node allows at most `node_max_parallel_applies` concurrent `apply-batch` requests (default 2; via an atomic counter row with lease), and answers 429 + `Retry-After: 5` beyond it. This protects the storefront's PHP-FPM pool even if the Hub misbehaves.

### 7.4 Node self-protection inside `apply-batch` (canonical §18.4)

```text
apply_batch(items):
    t0 = now; limit_mem = 0.75 × memory_limit
    wp_defer_term_counting(true)
    for item in items:
        if now − t0 > 20 s or memory_get_usage(true) > limit_mem: incomplete = true; break
        apply(item)                          // inbox, version gate, CRUD in ApplyContext, hash no-op skip
        wp_cache_flush_runtime()
    sync variable parents touched (once per parent)
    wp_defer_term_counting(false)            // one recount of affected terms
    return { results: processed, incomplete, X-Svmp-Load }
```

**Implementation notes (0.14.0-beta.5).** Before the work of a signed request the store calls `ignore_user_abort(true)` and, where the host allows it, `set_time_limit(120)` (`Core\Runtime`): shared hosts often stop PHP after 30 s, and a Hub that stops waiting must not cut a product save in half. The batch budget is `min(20 s, time left − max(5 s, limit / 4))`, so a batch ends well before whatever limit applies. The images of a product stop starting at the batch's end (25 s for a single request) and the rest returns `not_processed`; the Hub sends them again at once without using an attempt. A `Throwable` while one item saves fails that item only (E5002, "The store could not save it: …") and the batch goes on. WooCommerce's SKU lock on REST creates (`wc_product_pre_lock_on_sku`, which refuses SKUs that trashed products hold and throws a plain `Exception`) is off inside `ApplyContext`; the applier checks SKUs itself. The Hub waits 30 s for a single fields request, 45 s for a batch and 60 s for media.

The budget check happens **between** items, so one very large item (a variable product with 200 variations) can still exceed 20 s. Mitigation: the Hub splits parents above 50 variations into a dedicated single-item batch, and the Node applies variations in chunks of 50 with a checkpoint per chunk in the inbox row (`partial_variations` progress) [P].

### 7.5 Presets per hosting profile (canonical §18.4)

| Preset | Start batch | Start conc. | RPM | Max batch | Max conc. | Media slots | Node parallel applies |
|---|---|---|---|---|---|---|---|
| Shared hosting | 10 | 1 | 30 | 25 | 1 | shares the 1 slot | 1 |
| Managed WordPress | 25 | 2 | 120 | 25 | 3 | 1 | 2 |
| VPS / dedicated | 50 | 4 | 300 | 50 | 6 | 2 | 3 |
| Custom | — | — | — | ≤ 50 | ≤ 8 | — | — |

(Start values are canonical; Max / Media / Node columns are [P].)

**Throughput ceilings implied by RPM** (estimates): shared 30 req/min × 10 items = 5 items/s maximum; managed 120 × 25 = 50 items/s (not the binding constraint — Node apply time is); VPS 300 × 50 = 250 items/s.

### 7.6 Maintenance and quiet windows

- Per destination, a list of windows `{days, start, end, tz, mode}` with `mode` = `pause_bulk` (default) or `slow_bulk` (concurrency 1, batch 10) [P].
- Realtime always continues (canonical §18.4).
- A window boundary is evaluated at each scheduling tick; when a window starts, in-flight bulk batches finish and the target goes `paused` (reason `window`), resuming automatically at the end.
- Typical use: pause bulk during business hours or peak sales; run initial sync overnight.

---

## 8. Database performance

### 8.1 Hot queries and indexes

Existing indexes are from [`data-model.md`](data-model.md) §4.3. New tables and indexes are proposals [P] that the data model must add (§14, I-2).

| Hot query | Frequency | Table / index | Notes |
|---|---|---|---|
| Lane pull: next pending items for site by priority | Every scheduling tick per lane | `svmp_deliveries` **proposed** `lane_prio (site_id, status, priority, next_attempt_at, id)` | The existing `lane (site_id, status, next_attempt_at)` cannot serve `ORDER BY priority, id` without a filesort; with the high-water mark the set is small, but the index makes it O(page) regardless |
| Per-GPID ordering guard | Per candidate item | `ordering (site_id, ordering_gpid, status)` | Existing |
| Supersede check (newer pending version) | Per bulk candidate | `ordering` | Existing |
| Bulk delivery insert idempotency | Per export batch | **proposed** `UNIQUE job_item (job_id, site_id, gpid)` | `job_id` NULL for realtime: MySQL allows multiple NULLs in a unique index [K], so realtime rows are unaffected |
| Job's non-final deliveries (restart, cancel) | Rare | **proposed** `job_status (job_id, status, id)` | Keyset over `id` |
| Active jobs for dashboard | Every poll | `svmp_jobs` **proposed** `state_updated (state, updated_at)` | ≤ tens of rows |
| Watchdog: expired leases | Every minute | `svmp_jobs` **proposed** `state_lease (state, lease_until)`; `svmp_lanes` PK `site_id` (≤ 25 rows) | |
| Reaper | Every minute | `status_updated (status, updated_at)` or `locked_until` | Existing; consider `status_locked (status, locked_until)` |
| Job targets counters | Every batch | `svmp_job_targets` PK `(job_id, site_id)` | One-row UPDATE |
| Progress samples | Every minute per active job | `svmp_job_samples` PK `(job_id, sampled_at)` | ≤ 1,440 rows/job/day; purged 30 days after job final |
| Canonical state upsert | Per product per export/realtime event | `svmp_product_state` PK `gpid`, `KEY source (source_site, gpid)` | Blob compressed |
| GPID resolve by source ID | Per product in export | `svmp_map` unique on (`source_site`, `source_id`, kind) [K: verify the data-model key name] | |
| Discover scan on source | Per page | `wp_posts` PRIMARY range `ID > ?` + filter `post_type='product' AND post_status IN (…)`; or `type_status_date` [K] | Confirm with `EXPLAIN` on 100k (test plan PERF-09) |
| Variations of a parent batch | Per export batch | `wp_posts.post_parent` index [K] | `post_parent IN (25 ids) AND post_type='product_variation'` |
| Link by SKU on destination | Per link page | `wc_product_meta_lookup.sku` [K] | `IN (500 skus)`, chunked |
| Digest on Node | Per page | `svmp_local_map` keyset on `(kind, local_id)` [P] | Avoids postmeta scans |
| Due retries of a lane; retries brought forward | Every dispatch tick per lane; after a successful probe | `svmp_deliveries.lane_retry (site_id, status, next_attempt_at)` | Schema version 4 (data-model §4.3) |
| Open-work counts of the console | Every console poll | `svmp_deliveries.final_status (is_final, status)` | Schema version 4, index-only |
| Store load hint `q` | Every Node answer | `svmp_inbox.state` | Schema version 4, index-only |

### 8.2 Counter flushing and no `COUNT(*)`

- Each worker accumulates counter deltas for a batch in memory and writes them **in the same transaction** as that batch's delivery status updates: `UPDATE svmp_job_targets SET succeeded = succeeded + ?, failed_temp = failed_temp + ?, … , progress_rev = progress_rev + 1 WHERE job_id = ? AND site_id = ?` (canonical §17.1).
- Status updates are guarded (`WHERE status = 'processing' AND lock_token = ?`); the number of affected rows — not the number of results received — is what is added to the counters. A replayed or late result therefore cannot double-count.
- `svmp_jobs.last_progress_at` updates in the same transaction.
- The dashboard reads only `svmp_jobs`, `svmp_job_targets`, `svmp_job_samples`, `svmp_lanes` and `svmp_metrics_hourly`. **No `COUNT(*)` over deliveries, events, attempts or map** (data-model §12).
- Drift repair: `wp svmp jobs recount <job_id>` recomputes counters by keyset over `job_status` in pages of 1,000 [P]; display-only, as in data-model §12.3.

### 8.3 Keyset pagination everywhere

All lists and scans: discover, link, export, digest, verify, failures list, job item lists, cleanup. Pattern: `WHERE (k1, id) > (:k1, :id) ORDER BY k1, id LIMIT :n`. No OFFSET anywhere. Totals come from counters.

### 8.4 Transaction sizes [P]

| Operation | Rows per transaction | Notes |
|---|---|---|
| Export batch intake | ≤ 25 products × (1 state upsert + map upserts for parent and ≤ 200 variations + 1 delivery per destination) — target ≤ 1,000 row changes | Split into two transactions if a batch has very large variable products |
| Apply results | ≤ 50 delivery updates + 1 counter row per target + attempts inserts | One per HTTP response |
| Cleanup | `DELETE … WHERE is_final = 1 AND completed_at < ? ORDER BY id LIMIT 500` per transaction, with a 100 ms pause | MariaDB guidance ~1,000 [V]; we use 500 for shared hosts |
| Counter recount | Read-only pages of 1,000 | |
| Never | A transaction open across an HTTP call | Avoids long history lists / purge lag [V] |

### 8.5 Term counting deferral

- Node `apply-batch`: `wp_defer_term_counting(true)` … `false` around each batch [V function; effect to measure].
- WooCommerce category/tag product counts: measure in PERF-07; if significant, job option "Defer WooCommerce recount to job end" schedules one `wc_recount_all_terms()` at the end of Transfer as a separate AS action [K].
- Hub side: the Hub writes no product posts, so no term counting cost.

### 8.6 Cache handling

- `wp_cache_flush_runtime()` between items and per worker iteration [V].
- Product transients: cleared once per product (`wc_delete_product_transients` [K]) — already part of CRUD save; we do not add extra flushes.
- With a persistent object cache, WooCommerce invalidates product cache groups on save [K]; we measure cache hit rate on the storefront during bulk (PT-03 depends on it).
- We never call `wp_cache_flush()` (it would clear the persistent cache for every visitor).

### 8.7 Media phase isolation

- Separate stage, separate slot share (§6.1), counters `media_pending/media_done`.
- One media item = one product; up to 5 per media batch within the 20 s budget; large images (> 5 MB) go alone.
- Subsize generation (`wp_generate_attachment_metadata`) is the main CPU cost on the destination [K]; measured separately (PERF-05). Since 0.14.0-beta.5 a synced image is stored with its full-size file only, and the store makes the sizes a moment later in the background (`svmp_image_sizes`, `wp_update_image_subsizes()`, 20 s per run, more runs follow); filter `svmp_defer_image_sizes` (`false` makes them during the sync as before). Measured on the hostile-host harness (12 products, 36 photos of 1600 px, WooCommerce's 8 sizes): 8 s for the whole sync instead of 39 s.
- Dedupe by `_svmp_sha256` before download where the source supplies the hash, so re-runs and shared images cost one HEAD-free lookup.
- Admin options per destination (canonical §16): images main / gallery / none. "None" or "main only" is the main lever for 100k jobs on small destinations.

---

## 9. Request efficiency

### 9.1 Incremental deltas and canonical state (canonical §5.3 rule 1, §17.4)

- Node → Hub: changed fields only + `field_hashes`.
- Hub: `svmp_product_state` keeps merged field values and per-field version.
- Hub → destination: only fields changed after that destination's applied version, filtered by that destination's rules (§16). Excluded fields are **omitted**, never sent empty.
- Initial sync and reconcile: the full eligible field set for the destination.

Typical sizes (estimates [P]): realtime price change ≈ 0.5–1 KB per item; full simple snapshot ≈ 3–8 KB JSON (≈ 1–2 KB gzip); variable parent + 6 variations ≈ 15–30 KB JSON (≈ 3–6 KB gzip).

### 9.2 No-op suppression

| Layer | Mechanism |
|---|---|
| Source | Coalescing per GPID in the outbox (canonical §5.3 rule 5); no event if the snapshot hash equals `_svmp_hash` [P] |
| Hub | If the merged field hashes for the destination equal the last applied hashes in `svmp_map`, mark the delivery `succeeded` (reason `noop`) without sending [P] |
| Node | Per-field hash compare; unchanged fields skipped; if nothing changed, no `save()` and no hooks (canonical §5.3) |

### 9.3 Payload compression [P]

- **Responses:** Nodes and Hub accept `Accept-Encoding: gzip` responses through the WordPress HTTP API [V]. Most web servers compress JSON responses already.
- **Requests:** a Node advertises `caps: ["gzip_request"]` in its heartbeat only after a self-test (the Hub sends a small signed gzip request at pairing and on plugin update). Only then does the Hub send `Content-Encoding: gzip` bodies to that Node, and only for bodies > 8 KB.
- **Signature over wire bytes:** `sha256(body)` in the canonical string (canonical §9.2) is computed over the **compressed** bytes as sent, so verification happens before decompression. Unauthenticated callers can therefore never trigger decompression.
- **Decompression bomb guard:** inflate with a hard cap (decompressed ≤ 8 MB and ≤ 20× ratio); exceeding it returns 413.
- **Fallback:** a 400/415 or a WAF error on a compressed request clears the capability for that site and retries uncompressed.
- Size limits (2 MB apply-batch, 1 MB intake) apply to the **decompressed** body.

### 9.4 Batch limits

| Endpoint | Items | Size | Objects | Time budget |
|---|---|---|---|---|
| `POST /hub/events` (Node → Hub) | ≤ 20 events | ≤ 1 MB | — | — (canonical §6.1) |
| `POST /node/apply-batch` | ≤ 25 (adaptive 5..max) | ≤ 2 MB | ≤ 200 | 20 s (canonical §17.3, §18.4) |
| `POST /node/export-batch` [P] | ≤ 25 | ≤ 2 MB response | ≤ 200 | 20 s, returns `incomplete` like apply |
| `POST /node/discover`, `link-lookup`, `GET /node/digest` [P] | 500 | — | — | 10 s |
| Reference: WC REST batch | 100 | — | — | — [V] |

### 9.5 Parallel requests (0.14.0-beta.5)

The Hub sends a tick's requests through cURL's multi interface (`Transport\CurlRequest`) and waits on the network between reads (`curl_multi_select`), so waiting for a slow store costs no CPU; the WordPress HTTP API's `Requests::request_multiple()` polled in a loop without pausing, which on shared hosting counted against PHP's time limit (it counts CPU time on Linux) and the account's CPU quota. The multi handle lives for the PHP request, so later requests to the same store reuse the open connection (no new TCP and TLS handshake). The URL checks of `wp_safe_remote_request()` run first, `pre_http_request` can still answer a request, `http_api_curl` still adjusts each handle, WordPress's CA bundle and proxy settings apply, redirects are never followed, and an answer over 8 MB is refused, never cut. Signed `GET` and `HEAD` requests carry a new `_svmp_nc` query value each time (inside the signature), so a page cache or CDN cannot answer them from a stored copy; Product Sync's answers also send `Cache-Control: no-store, private`, `X-LiteSpeed-Cache-Control: no-cache` and define `DONOTCACHEPAGE`.

---

## 10. Progress monitoring

### 10.1 Data (canonical §19)

| Data | Written | Read |
|---|---|---|
| `svmp_job_targets` counters + `progress_rev` | Per batch, same transaction as status changes | Every poll |
| `svmp_jobs.last_progress_at`, `state`, `pause_reason` | Per batch / state change | Every poll |
| `svmp_job_samples (job_id, sampled_at, succeeded, failed, processing)` | Once per minute per active job (watchdog / worker; `INSERT IGNORE` on minute bucket) | ETA, rate chart |
| `svmp_lanes` (concurrency, batch, p95, backoff_until, state) | Per batch | Lane health badges |
| `svmp_runner_seen` | Worker loop each iteration (throttled to 15 s) | Freshness / runner banner |

### 10.2 Derived values

- `percent = (succeeded + failed_perm + skipped) / eligible` (canonical). Shown with one decimal; `eligible = 0` during Discover shows "Discovering… N found".
- `rate` = Δsucceeded per minute over the last 5 samples.
- **ETA** only when ≥ 5 samples, ≥ 1% done and coefficient of variation of the per-minute rate < 0.5; otherwise "Calculating…" (canonical). ETA = remaining / median(rate over last 15 samples) [P: median resists bursts]. Shown as a range (±1 CV) rounded to 10 minutes [P].
- ETA is suppressed (shows the pause reason) while the target is `paused`, `stalled` or `held`.
- Media has its own percent and ETA.

### 10.3 Transport

- **One multiplexed endpoint** for the dashboard: `GET /svmp/v1/admin/jobs?state=active` returns all active jobs with targets, counters, derived values, lane badges and runner freshness (canonical §19). The detail page adds `GET /admin/jobs/{id}/progress` (samples for the chart). A tab issues at most one of them per interval.
- **ETag:** `W/"<sum of progress_rev of active jobs>-<count>-<max(updated_at)>-<runner_bucket>"`. Computing it needs only the `state_updated` index on ≤ tens of rows. If `If-None-Match` matches, the route returns **304** with an empty body before building the payload [P; WP REST callback returns a `WP_REST_Response` with status 304 — verify behaviour with `rest_send_cors_headers`/`rest_post_dispatch` in Phase 3 [K]].
- Admin routes send `Cache-Control: private, no-cache` (must revalidate) — not `no-store`, which is reserved for signed machine routes (canonical §9.2).
- **Intervals** (canonical): 5 s visible + job running; 30 s visible + idle; paused when `document.visibilityState === 'hidden'`; an immediate fetch on `visibilitychange` → visible [V API].
- **Error backoff** [P]: on network error or 5xx: 5 → 10 → 20 → 60 s; the UI shows "Connection to server lost, retrying" and keeps last values with their age.
- Multiple tabs: each polls independently (≤ 1 request / 5 s / tab, PT-08). A `BroadcastChannel` leader election to share one poll between tabs is a later optimisation [P].
- Heartbeat is not used (§2.4).

### 10.4 UI states

| Element | States (each with glyph + text + "since HH:MM") |
|---|---|
| Job / target | Queued · Running · Paused (reason: by admin / maintenance window / destination slowed down / destination offline / source unreachable / Hub storage) · Retrying · Completed · Completed with errors · Failed (reason, "Resume" button) · Cancelled · Stalled, awaiting recovery (reason) |
| Phase line | Discovering (N found) · Linking (N matched, M need review) · Transferring fields · Transferring images · Verifying · Done |
| Lane badge | Healthy · Adapting (reduced capacity, with current batch × concurrency) · Backing off until HH:MM · Held (circuit open) · Window (bulk paused) |
| Runner | "Background runner active (cron loop / daemon), last seen N s ago" · "Background runner not running — jobs will continue when it returns" |
| Freshness | "Updated N s ago from server" (always) · "Data is older than 2 min" warning when `last_progress_at` is stale while state is Running |
| ETA | "About 2 h 10 m – 2 h 40 m" · "Calculating…" · "Paused" |
| Footer note | "Jobs run on the server and continue after you close this page." |

---

## 11. Infrastructure requirements per scale tier and honest limitations

### 11.1 Tiers [P, estimates until measured]

| Tier | Stores | Products per store (parents) | Hub size | Hub runner | Object cache | Node runner | Status of claim |
|---|---|---|---|---|---|---|---|
| S | 2–3 | ≤ 5k | Managed WP, 2 vCPU / 2–4 GB | Cron loop (C) | Optional | B acceptable | To validate (PERF small profile) |
| M | ≤ 10 | ≤ 25k | Managed WP or VPS, 2 vCPU / 4 GB | Cron loop (C) | Recommended (Redis) | C recommended | To validate |
| L | ≤ 25 | ≤ 50k | VPS 4 vCPU / 8 GB, MySQL on SSD | Daemon (D) | Required | C | Canonical envelope (§2); to validate |
| XL | ≤ 5 | 100k+ (with variations) | R1: 4 vCPU / 8 GB, PHP-FPM 8 workers, MySQL 8 SSD, Redis | Daemon (D) | Required | C required on source; destinations ≥ 2 vCPU / 4 GB | **Not claimed until PT-02…PT-06 pass on R1** (canonical §20) |
| Beyond | > 25 stores, or 100k+ × > 5 destinations | — | External Hub (H, D-20) | — | — | — | Out of v1 scope |

Hub disk (estimates, §12.3): S < 1 GB; M 1–3 GB; L 3–8 GB; XL 5–10 GB including retention.

### 11.2 Honest limitations

1. **Destination apply cost dominates.** Each copy is a full `WC_Product::save()` running every active plugin's hooks on that store. The plugin cannot make a slow store fast; it can only avoid overloading it. Throughput on a given destination is bounded by that destination's PHP workers and plugins.
2. **Shared hosting cannot do 100k quickly.** At the shared preset (≤ 5 items/s RPM ceiling; realistic 1–3 items/s), fields-only for 100k products take ~9–28 h, and images days (§12.2). This is shown as an estimate in the dry run before a job starts.
3. **Images dominate time and bandwidth** for large catalogues. Media is phase-separated so fields finish first.
4. **No server cron ⇒ no latency target.** On sites without a runner, latency depends on traffic (§2.3, §3.6).
5. **WordPress Hub ceiling.** The Hub is a PHP + MySQL application; the envelope in §11.1 is an estimate. Beyond it, D-20 option H.
6. **Third-party plugins** on destinations (SEO, search indexers, cache purgers, ERP connectors) can multiply save cost or trigger external calls per product. The dry run cannot detect this; the first batches' measured apply time is shown, and the AIMD controller adapts.
7. **Direct-SQL changes** on the source are not detected in realtime (canonical §5.4); nightly reconcile catches them.
8. **Exactly-once is per stock delta and per event**, not "the destination never sees a partial product": a crash mid-save can leave a partially written product, which the retry overwrites (idempotent full snapshot for creates).

---

## 12. Capacity estimates for 100k products (estimates only [P])

All values are **planning estimates**, to be replaced by measured numbers from the performance test plan. Assumptions: dataset D-100k (test plan §4): 100,000 simple + 20,000 variable parents × 6 variations = 120,000 variations; 3 images per parent average (main + 2 gallery), 200 KB average original size; 3 destinations; no existing products on destinations (no Link phase); managed WP preset ramping to batch 25 × concurrency 2 bulk slots.

### 12.1 Requests

| Phase | Formula | Per destination | Total (3 destinations) |
|---|---|---|---|
| Discover (source) | 120,000 parents / 500 | — | 240 (once per job, shared) |
| Export (source) | 120,000 / 25 | — | 4,800 (shared; variable batches may be smaller: 25 × 7 = 175 objects ≤ 200) |
| Apply fields | 120,000 / 25 | 4,800 | 14,400 |
| Apply media | 120,000 products / ≤ 5 per batch | ≈ 24,000 | ≈ 72,000 |
| Image downloads (destination → source) | 360,000 images | 360,000 | 1,080,000 (≈ 72 GB source egress at 200 KB) |
| Verify digests | 120,000 / 500 × 2 sides | 480 | 1,440 |
| Progress polling | 1 / 5 s per open tab | — | 720 / h per tab (mostly 304) |

### 12.2 Time (one destination)

| Item | Assumption | Estimate |
|---|---|---|
| Simple product fields | PT-02 target 12 products/s | 100,000 / 12 ≈ 8,300 s ≈ **2.3 h** |
| Required per-item apply time to hit PT-02 at 2 bulk slots × 25 items | 25 items per ≤ 4 s batch | ≤ **160 ms per simple product** on the destination — at the low end of system-architecture §11.2 (150–800 ms). If real cost is 400 ms → ~5/s → ~5.5 h; 800 ms → ~2.5/s → ~11 h |
| Variable parents (6 variations) | PT-02 target 3 parents/s | 20,000 / 3 ≈ 6,700 s ≈ **1.9 h** |
| Images | 1.5 s per image (download + subsizes on 2 vCPU), 1 media slot | 360,000 × 1.5 s ≈ 150 h ≈ **6 days**; with "main image only" 120,000 × 1.5 s ≈ 50 h; with 2 media slots (VPS) halved |
| Shared-hosting destination, fields only | 1–3 items/s | **9–28 h** |
| 3 destinations | Lanes run in parallel; Hub global concurrency 8 ≥ 3 × 2 bulk slots + realtime | Same wall time if Hub and source keep up; source export ≈ 4,800 requests at ≤ 2 s ≈ 2.7 h of source time spread across the job |

### 12.3 Rows and storage (Hub)

| Table | Formula | Rows | Size estimate |
|---|---|---|---|
| `svmp_product_state` | parents + variations as separate rows [P] | 240,000 | 120k × 1.5 KB + 120k × 0.4 KB ≈ **230 MB** (canonical: 100–200 MB for 100k; D-30) |
| `svmp_map` | (parents + variations + images) × destinations, plus source rows | (120k + 120k + 360k) × 4 ≈ 2.4 M | ≈ 1.0 GB with indexes (data-model §17 ratio ≈ 0.44 KB/row) |
| `svmp_deliveries` (job) | parents × destinations (variations ride in the parent item; media is a stage of the same delivery) | 360,000 | ≈ 0.3 GB (0.8 KB/row with 9 indexes), purged 30 days after final |
| `svmp_attempts` | deliveries × (1 fields + 1 media + 5% retries) | ≈ 740,000 | ≈ 0.2 GB, 30 days |
| `svmp_events` (bulk snapshots) | Deterministic job events, payload not stored (state is in `svmp_product_state`) [P] | 120,000 | ≈ 60 MB |
| `svmp_job_samples` | 1/min per job | ≈ 600 for a 10 h job | negligible |
| **Total Hub growth for the job** | | | **≈ 1.8–2.5 GB**, of which ≈ 0.5 GB expires after 30 days |

### 12.4 Rows and storage (each destination)

| Item | Estimate |
|---|---|
| `wp_posts` | 240,000 product/variation rows + 360,000 attachments |
| `wp_postmeta` | ≈ 30–45 rows per product/variation [K] → 7–11 M rows (+ attachment meta) |
| Lookup tables | 240,000 `wc_product_meta_lookup` rows; attribute lookup rows for 120k variations × attributes |
| DB size | ≈ 2–4 GB |
| Uploads | 360,000 × (200 KB original + subsizes ≈ 4×) ≈ **300 GB+** — usually the binding constraint on managed hosting plans |
| Node inbox | 120,000 rows (30 days) ≈ 50 MB |

These numbers are shown in the dry-run screen as "estimated", with the destination's measured free disk where available (`disk_free_space` on the uploads dir [K]).

---

## 13. Risks and mitigations

| # | Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|---|
| RK-1 | Destination apply cost far above estimate (heavy plugins) → 100k takes days | High | High | AIMD; dry-run estimate from a 100-product sample batch; per-destination windows; honest UI ETA; field-only first, media later |
| RK-2 | Bulk job degrades storefront (PT-03) | Medium | High | Node admission control; time/memory budgets; load hints; presets; windows; CLI runner keeps work off FPM on the Hub |
| RK-3 | Realtime starved by bulk | Low | High | Weighted slots with reserved realtime slot; supersede rule; PT-05 test |
| RK-4 | Hub without a server runner | High (shared/managed) | High | Job start blocked above 1,000 items without runner heartbeat; banners; Site Health; stalled detection |
| RK-5 | Lost acks / crashes cause duplicates | Medium | High | Inbox dedupe, version gate, unique keys on map and job items, commit-then-advance |
| RK-6 | Counter drift shows wrong progress | Low | Medium | Same-transaction guarded updates; recount command; counters display-only |
| RK-7 | Hub DB growth beyond budget | Medium | Medium | High-water mark (no full materialisation); retention; D-30 budget; storage warning at 80% of budget |
| RK-8 | Media exhausts destination disk / source bandwidth | High at 100k | High | Dry-run disk estimate; images main/none options; sha256 dedupe; media phase pausable separately |
| RK-9 | Very large variable products exceed time budget | Medium | Medium | Single-item batches > 50 variations; chunked variation apply with checkpoint |
| RK-10 | AS table bloat from WooCommerce lookup regeneration actions on destinations | Medium | Medium | Measure AS rows per applied product (PERF-07); document AS cleanup settings |
| RK-11 | Request compression blocked by WAF | Medium | Low | Capability self-test; automatic fallback |
| RK-12 | AS semantic changes across versions (4.0 uniqueness with args) | Low | Medium | Per-lane groups work under both; contract test against AS 3.x and 4.x |
| RK-13 | Watchdog false positive marks a slow job stalled | Low | Low | Requires expired lease **and** no progress for 3 min; `stalled` is not final; re-queue is idempotent |
| RK-14 | Claim of "100k support" made prematurely | Medium | High (trust) | Exit criteria in the test plan; claim text tied to published R1 results (canonical §20) |
| RK-15 | Clock skew between Hub and worker host breaks lease logic | Low | Medium | Leases use DB time (`NOW()`/`UTC_TIMESTAMP()`), not PHP time [P] |
| RK-16 | Multiple Hub workers (cron + daemon) contend | Medium | Low | Leases per lane and job; cron safety net exits when the daemon heartbeat is fresh |

---

## 14. Issues found in other documents (for the spec owner)

| ID | Document | Issue | Proposed resolution |
|---|---|---|---|
| I-1 | `synchronization-engine.md` §12 | Priority numbers 5/10/20/30 differ from canonical §17.1/§18.3 (0 realtime, 5 bulk, 9 reconcile) | Use the canonical values; deletions and stock are realtime (0) |
| I-2 | `data-model.md` §4.3 | `svmp_deliveries` lacks `job_id`, `priority` (canonical §17.1) and an index ordered by priority; v1.2 tables (`svmp_relationships`, `svmp_product_state`, `svmp_jobs`, `svmp_job_targets`, `svmp_job_samples`, `svmp_lanes`, `svmp_export_cursors`) are not specified | Add columns and indexes per §8.1 (`lane_prio`, `UNIQUE job_item`, `job_status`) and the new tables |
| I-3 | `data-model.md` §4.3 vs canonical §6.4 / §18.2 | Claim lease `locked_until = NOW()+120 s` vs reaper "processing > 5 min" | Keep a 120 s claim lease renewed per batch; reaper threshold 5 min (canonical) applies to `processing` rows whose lease expired |
| I-4 | Canonical §17.3 / `api-specification.md` | Transfer phase says "the source exports snapshots" but no export endpoint is defined; Discover and Link endpoints are also unnamed | Add `POST /node/discover`, `POST /node/link-lookup`, `POST /node/export-batch` (Hub-driven pull, §5.1) |
| I-5 | `system-architecture.md` §7 | Notes that AS `unique` compares hook and group only; AS 4.0 (WC 11.0) includes args in uniqueness [V] | Keep per-lane groups (works on both); mention AS 4.0 change |
| I-6 | Canonical §2 vs §20 | Envelope "~50k products per store" vs the new 100k target | Keep §2 as the claimed envelope until PT-02…PT-06 pass; then update §2 with measured results |
| I-7 | Canonical PT-01 vs §18.1 | p50 ≤ 5 s is not reachable with a per-minute `wp action-scheduler run` alone (average wait ~30 s) | Specify the cron **loop** mode (`--max-runtime=55`, 1 s idle poll) as the required Hub runner form for PT-01 |
| I-8 | Canonical §17.3 | "Variations counted towards a 200-object cap" with batch 25 means parents with > 7 variations reduce the batch; parents with > 200 variations cannot fit | Single-item batch with chunked variation apply (§7.4) |
| I-9 | `test-strategy.md` §7 | Old provisional targets and 2 vCPU reference hardware differ from canonical §20 R1 and PT-01…PT-08 | Superseded by `performance-test-plan.md`; update the strategy to reference it |

---

## 15. Sources

Action Scheduler
- Background Processing at Scale — https://actionscheduler.org/perf/
- WP-CLI — https://actionscheduler.org/wp-cli/
- Action Scheduler High Volume — https://github.com/woocommerce/action-scheduler-high-volume
- Action Scheduler 3.4.0 (claim ORDER BY filter) — https://developer.woocommerce.com/2021/11/01/action-scheduler-3-4-0/
- `action_scheduler_claim_actions_order_by` — https://wp-kama.com/plugin/woocommerce/hook/action_scheduler_claim_actions_order_by
- `ActionScheduler_AsyncRequest_QueueRunner` (code mirror) — https://wp-kama.com/plugin/woocommerce/function/ActionScheduler_AsyncRequest_QueueRunner
- `ActionScheduler_QueueRunner` (code mirror) — https://wp-kama.com/plugin/woocommerce/function/ActionScheduler_QueueRunner
- `ActionScheduler_WPCLI_Scheduler_command::run` — https://wp-kama.com/plugin/woocommerce/function/ActionScheduler_WPCLI_Scheduler_command::run
- What's changing in Action Scheduler 4.0.0 (author archive with excerpt) — https://developer.woocommerce.com/author/jrgtrrs/
- WooCommerce 11.0 release — https://developer.woocommerce.com/2026/08/04/woocommerce-11-0/
- High Performance Background Processing with WooCommerce on Pantheon — https://pantheon.io/blog/high-performance-background-processing-woocommerce-pantheon

WP-Cron, PHP CLI
- Kinsta: disable WP-Cron — https://kinsta.com/knowledgebase/disable-wp-cron/
- RunCloud: disable wp-cron — https://runcloud.io/blog/disable-wp-cron
- PHP manual, CLI differences — https://www.php.net/manual/en/features.commandline.differences.php
- PHP bug #73849 — https://bugs.php.net/bug.php?id=73849

Heartbeat
- Delicious Brains: Taming the Heartbeat API — https://deliciousbrains.com/?p=175161
- Perfmatters: change Heartbeat frequency — https://perfmatters.io/docs/change-heartbeat-frequency-wordpress/

WooCommerce
- `woocommerce_rest_batch_items_limit` — https://wp-kama.com/plugin/woocommerce/hook/woocommerce_rest_batch_items_limit
- `WC_REST_Controller` — https://wp-kama.com/plugin/woocommerce/function/WC_REST_Controller
- Store API per_page in WC 10.6 — https://developer.woocommerce.com/2026/02/23/restricting-per_page-for-product-and-productreview-store-api-requests-in-woocommerce-10-6/
- Performance improvements in 3.6 (lookup tables) — https://developer.woocommerce.com/2019/04/01/performance-improvements-in-3-6/
- Product attributes lookup table optimization — https://developer.woocommerce.com/2024/06/20/an-optimization-for-the-product-attributes-lookup-table-is-coming/
- WooCommerce webhooks (REST docs v3) — https://developer.woocommerce.com/docs/apis/rest-api/v3/webhooks/
- `WC_Webhook::failed_delivery` — https://wp-kama.com/plugin/woocommerce/function/WC_Webhook::failed_delivery
- Large import throughput report — https://wordpress.org/support/?p=12515922
- Speeding up WooCommerce 7 (imports, vendor) — https://www.superspeedyplugins.com/2022/11/04/speeding-up-woocommerce-7/
- Defer term counting (vendor) — https://www.dev.superspeedyplugins.com/?p=1692792

WordPress core
- `wp_defer_term_counting()` — https://developer.wordpress.org/reference/functions/wp_defer_term_counting/
- Trac #5377 — https://core.trac.wordpress.org/ticket/5377
- `wp_cache_flush_runtime()` — https://developer.wordpress.org/reference/functions/wp_cache_flush_runtime/
- Caching improvements in WordPress 6.0 — https://make.wordpress.org/core/2022/04/29/caching-improvements-in-wordpress-6-0/
- `WP_Http_Encoding` — https://developer.wordpress.org/reference/classes/wp_http_encoding/

Databases
- Use The Index, Luke: No Offset — https://use-the-index-luke.com/no-offset
- jOOQ: Faster SQL paging with the seek method — https://blog.jooq.org/faster-sql-paging-with-jooq-using-the-seek-method/
- MariaDB: Big DELETEs — https://mariadb.com/docs/server/ha-and-performance/optimization-and-tuning/query-optimizations/big-deletes
- MySQL: InnoDB purge configuration — https://dev.mysql.com/doc/en/innodb-purge-configuration.html

Networking and browser
- TCP congestion control (AIMD, RFC 5681) — https://en.wikipedia.org/wiki/TCP_congestion_control
- AIMD — https://www.wikipedia.com/wiki/AIMD
- RFC 5681 — https://ipfyi.com/rfc/5681/
- MDN If-None-Match — https://developer.mozilla.org/docs/Web/HTTP/Headers/If-None-Match
- MDN Page Visibility API — https://developer.mozilla.org/en-US/docs/Web/API/Page_Visibility_API
