# Troubleshooting Guide

- **Version:** 0.2 (draft, aligned with canonical spec v1.2)
- **Date:** 2026-10-16
- **Status:** Proposed. Describes planned v1 behaviour; no code exists yet.
- **Binding source:** `docs/architecture/canonical-spec.md` v1.2 (error codes §11 and §21, statuses §6.1, retries §7, jobs §17, backpressure §18). Related: `docs/compatibility/compatibility-matrix.md`, `docs/operations/installation-and-configuration.md`.

Labels: **[V]** verified, **[K]** re-verify, **[P]** proposal. Tool names (`wp svmp …`, Site Health test IDs) are [P].

## 1. Where to look first

| Tool | Where | What it tells you |
|---|---|---|
| **Sync monitor** | WooCommerce → Product Sync → Monitor (Hub) | Per-destination lanes, delivery statuses (`pending`, `retry_scheduled`, `held`, `needs_admin` …), error codes per delivery, attempts with timing, and per lane the current capacity (batch size, concurrency, p95 apply time, backoff) |
| **Jobs** | WooCommerce → Product Sync → Jobs (Hub) | Job state, phase, counters per destination, rate, ETA, pause reason, stalled reason |
| **Runner status** | Product Sync → Overview; `wp svmp status` | Whether `wp svmp worker` is running on this site, mode, last seen |
| **Failures view** | WooCommerce → Product Sync → Failures (Hub) | Every `needs_admin` delivery grouped by error code, with bulk retry |
| **Product detail** | Product edit screen → "Product Sync" meta box, and the Product Sync product detail page | Status per website, version, last error for that product |
| **Site Health** | Tools → Site Health → Status / Info → "Product Sync" | Pass/fail tests and redacted debug info (section 2) |
| **`wp svmp doctor`** [P] | WP-CLI on any site | All Site Health tests plus live connectivity tests in both directions |
| **Logs** | Product Sync → Logs (node log `svmp_node_log`, Hub attempts `svmp_attempts`, audit log `svmp_audit_log`) | Request/response metadata (redacted), timing, error codes, admin actions |
| **Action Scheduler** | WooCommerce → Status → Scheduled Actions, search `svmp` or filter group `svmp` [K: UI path] | Whether `svmp_push_outbox`, `svmp_dispatch_lane`, heartbeat and `svmp_cleanup` are running, past-due, or failing |
| **WooCommerce logs** | WooCommerce → Status → Logs, source `svmpforge-product-sync` [P] | PHP exceptions caught during apply (E5002) |
| **PHP error log** | Host panel / `wp-content/debug.log` with `WP_DEBUG_LOG` | Fatals, memory exhaustion, time-limit errors |

Note: Action Scheduler 4.0 (bundled from WooCommerce 11.0) deletes **failed** actions after 3 months by default [V]. Old failures may be gone from the Scheduled Actions screen; our own tables (`svmp_attempts`, `svmp_node_log`) keep their own retention (canonical spec §10).

## 2. Diagnostic tools

### 2.1 Site Health tests [P]

| Test ID | Site | Passes when | Severity on failure |
|---|---|---|---|
| `svmp_background_processing` | Both | No `svmp` actions past due > 5 min (Hub) / > 15 min (node) | Critical (Hub), Recommended (node) |
| `svmp_runner` | Both | `wp svmp worker` checked in within the last 3 minutes | Critical (Hub), Recommended (node) |
| `svmp_jobs_stalled` | Hub | No job in state `stalled` | Critical |
| `svmp_loopback` | Both | WordPress loopback test succeeds (needed only without real cron) | Recommended |
| `svmp_hub_reachable` / `svmp_nodes_reachable` | Node / Hub | Last signed heartbeat round-trip OK | Critical |
| `svmp_encryption_key` | Both | `SVMP_ENCRYPTION_KEY` defined and the key check value decrypts (else E2009) | Critical (Hub), Recommended (node) |
| `svmp_sodium` | Both | Native `sodium` (or `sodium_compat` noted) | Critical if neither |
| `svmp_https` | Both | Site URL is HTTPS with a valid certificate | Critical |
| `svmp_clock` | Both | Skew with peer < 60 s (warn) / < 300 s (fail) | Critical at ≥ 300 s |
| `svmp_identity` | Both | Stored fingerprint matches current site (compatibility matrix §7) | Critical |
| `svmp_queue_backlog` | Hub | Oldest `pending` delivery < 15 min | Recommended |
| `svmp_schema` | Both | `svmp_db_version` matches the plugin's expected schema | Critical |
| `svmp_object_cache` | Both | Info only: cache type | Info |

Debug info (Site Health → Info → Product Sync) lists: role, `site_id`, plugin version, schema version, constant **presence** (never values), cron mode, last heartbeat, queue counts, table sizes. Copying it is safe: it is already redacted.

### 2.2 `wp svmp doctor` [P]

```bash
wp svmp doctor                 # all checks, human readable
wp svmp doctor --format=json   # for support bundles
wp svmp doctor --peer=site_04k2m9qa   # Hub: deep check against one node
```

Checks: everything in 2.1, plus a signed `ping` to the peer, response content type (JSON vs HTML challenge page), TLS details, measured latency, digest freshness (two digest calls with different nonces must not return identical cached bodies), `post_max_size`/`memory_limit`/`max_execution_time`, competing sync plugins.

### 2.3 Other commands [P]

| Command | Purpose |
|---|---|
| `wp svmp status` | Role, lanes, counts by status |
| `wp svmp queue list --status=needs_admin --site=<site_id>` | List deliveries |
| `wp svmp retry <delivery_id>…` / `--code=SVMP-E3204` | Manual retry (same `event_id` and `delivery_id`, attempts reset; canonical spec §7) |
| `wp svmp pause --all` / `wp svmp resume --all` | Pause/resume lanes |
| `wp svmp worker --max-runtime=55` | Run the worker once in the foreground (useful to see errors) |
| `wp svmp job list --state=active` / `job show <job_id>` | Inspect jobs |
| `wp svmp job pause/resume/cancel/restart <job_id>` | Control jobs |
| `wp svmp lane show <site_id>` | Lane capacity state (AIMD), backoff, depth per priority class |
| `wp svmp reconcile --site=<site_id> [--product=<gpid>]` | On-demand reconciliation |
| `wp svmp outbox list` / `wp svmp outbox push` (node) | Inspect and push the outbox now |
| `wp svmp keys rotate --site=<site_id>` | Rotate shared secret (10-minute grace) |
| `wp svmp identity confirm --moved` / `--copy` | Resolve clone detection |
| `wp svmp support-bundle` | Redacted export (section 5) |

## 3. Error code reference

Each table: **Symptom → Cause → Diagnosis → Fix**. Retry behaviour follows canonical spec §7 and §11.

### 3.1 E1xxx Transport / availability (temporary, auto-retried)

| Code | Symptom | Likely cause | Diagnosis | Fix |
|---|---|---|---|---|
| **SVMP-E1001** destination unavailable (5xx) | Lane shows `retry_scheduled`; attempts show 500/502/503/504 | Destination down, PHP fatal on destination, host overload, WAF returning 503 | Open the destination's PHP error log at the attempt time; `wp svmp doctor --peer`; check whether the response body is HTML (proxy/WAF) | Fix the fatal or host issue. Retries continue automatically; a 429, 502, 503, 504, 508 (*Resource Limit Is Reached* on shared hosting) or 520–524 (CDN) also halves the lane's batch and concurrency (AIMD, §4.15); after the last attempt the delivery moves to `needs_admin`. A page that a firewall, CDN or the host answered instead of Product Sync is E1001 too: see §4.3. |
| **SVMP-E1002** timeout | Attempts end at ~30 s or at PHP's time limit | Slow destination (large variable product, media), host time limit, DB lock | Attempt duration; destination slow log | Raise `max_execution_time` on the destination; run its queue via WP-CLI; reduce lane concurrency. Since 0.14.0-beta.5 a store asks for 120 s of PHP time for each signed request where the host allows it, finishes its work when the Hub stops waiting, and ends each batch well before the limit; the Hub waits 30 s for one product, 45 s for a batch and 60 s for images. |
| **SVMP-E1003** DNS/TLS/connection error | "cURL error 6/7/28/35/60" in attempt details | DNS wrong, firewall drops, expired/incomplete certificate, outbound HTTP blocked (`WP_HTTP_BLOCK_EXTERNAL`) | `wp svmp doctor --peer`; `curl -v https://peer/wp-json/svmp/v1/` from the server | Fix DNS/certificate; allow egress; add hosts to `WP_ACCESSIBLE_HOSTS`. |
| **SVMP-E1004** rate limited (429) | Deliveries spaced out; `Retry-After` noted | Node `apply` overloaded, Hub token bucket (20 req/s, burst 60), host or WAF rate limits | Check which side sent the 429 (our JSON body vs host HTML) | Lower lane concurrency; allow-list Hub/node IPs in WAF; nothing to do if it is our own back-pressure. |
| **SVMP-E1005** circuit open | Lane `held`; site card shows offline | 5 consecutive temporary failures in 10 min (canonical spec §7) | Look at the failures that opened it (usually E1001–E1003) | Fix the cause; the probe (every 2 min) closes the circuit automatically and the lane drains in order. "Probe now" button forces it. |
| **SVMP-E1006** duplicate request still in progress | Occasional 503 on one delivery, then success | The Hub re-sent a delivery (reaper, retry) while the Node was still applying the first request | Attempt details: two attempts close together, second with E1006 | Nothing: the next attempt returns the stored result. Frequent → destination applies are slow; see §4.15. |
| **SVMP-E1007** destination asked to slow down | Lane capacity drops (batch and concurrency halved); bulk progress slows; realtime continues | The Node's load hint (`X-Svmp-Load`: memory > 85%, growing queue, slow applies) or its own backpressure | `wp svmp lane show <site_id>`; Node's `X-Svmp-Load` values in attempt details | Usually nothing: capacity grows back after 5 healthy batches. If it never recovers, choose a smaller preset, add a quiet window, or give the destination more PHP workers/memory. |
| **SVMP-E1008** apply batch incomplete | Batches return fewer results than sent; remainder re-queued | The Node hit its time (20 s) or memory (75%) budget, typically large variable products or slow third-party save hooks | Attempt details show `incomplete: true` and the processed count | Usually self-correcting (AIMD shrinks batches). Persistent: reduce max batch, raise `memory_limit`, find slow `save_post` hooks with a profiler. The budget is never longer than PHP lets the request run on that store (a quarter of the limit, at least 5 s, is kept for the answer). Images that do not all fit in one request continue in the next one without using an attempt (0.14.0-beta.5). |

### 3.2 E2xxx Authentication / authorization (permanent; admin fix)

Site-level errors (**E2001, E2002, E2003, E2004, E2007, E2008, E2009**) **hold the whole lane** (`held`, reason `auth`): items are not dead-lettered one by one, and once the connection is fixed the lane drains automatically in order (canonical §7). E2006 and E2010 concern a single item.

| Code | Symptom | Likely cause | Diagnosis | Fix |
|---|---|---|---|---|
| **SVMP-E2001** bad signature | Every call to/from one site fails right after a change | Secret mismatch: site restored from an old backup, `SVMP_ENCRYPTION_KEY` changed or added on one side without re-encryption, WordPress salts rotated while using the derived key, a proxy modifying the body or path | Site Health `svmp_encryption_key`; did anyone rotate salts or restore a backup?; compare body hash in attempt details (both sides log the computed `sha256(body)`, redacted otherwise) | Restore the correct key, or rotate keys (`wp svmp keys rotate`), or re-pair. Set `SVMP_ENCRYPTION_KEY` to avoid salt-related breakage. Checks (health, connection test) that fail with "The answer was not signed" or "did not arrive as it was sent" while products sync: a cache, CDN or optimisation plugin served or changed the answer; see §4.18. |
| **SVMP-E2002** clock skew | Failures with "timestamp outside ±300 s" | Server clock drift | `date -u` on both servers; doctor reports the measured skew | Enable NTP/chrony on the server (host support on managed hosting). Then retry. |
| **SVMP-E2003** key revoked | Fails after key rotation | Rotation finished more than 10 minutes ago and the other side still uses the old key (it was offline during the grace period) | Audit log: key rotation entry and time | Rotate again while both sites are online, or re-pair. |
| **SVMP-E2004** unknown site | Hub rejects a node's events | Node disconnected on the Hub, Hub rebuilt, or node is a clone of a removed site | Hub registry: is the `site_id` present? | Re-pair the node (deployment doc §8 for the disaster-recovery "re-adopt" path). |
| **SVMP-E2005** replayed nonce | Occasional rejection of a retried request | A proxy or client retried the identical signed request; or object cache returned a stale nonce | Attempt details show the same nonce twice | Harmless: it is retried automatically with a new nonce (a temporary error since 0.14.0-beta.5; before, it could fail a delivery for good). If frequent, check for proxies that repeat POSTs. |
| **SVMP-E2006** permission denied | 401/403, often with an HTML body | WAF / bot protection / security plugin blocking `/wp-json/svmp/`; "REST API for logged-in users only" setting; basic auth; route capability check for admin calls | Response content type and body (Cloudflare challenge, Wordfence block page, ModSecurity 403); security plugin logs; Cloudflare Security → Events | Allow-list `/wp-json/svmp/` and `?rest_route=/svmp/`, and the peer's IP; Cloudflare skip rule / disable Bot Fight Mode; remove the exact ModSecurity rule for the route (see section 4.3). For admin UI 403s, check the user's `svmp_*` capabilities. A 401 page that is not Product Sync's (password protection by the host, a maintenance plugin) holds the store's lane with "asks for a password before Product Sync can answer" until it answers again (0.14.0-beta.5); see §4.19. |
| **SVMP-E2007** site disabled | Deliveries to/from a site rejected | Site sync switched off on the Hub, or disconnected | Connected websites screen | Re-enable sync for the site. |
| **SVMP-E2008** site identity mismatch or suspected clone | Sync stopped; critical notice "Identity check required"; lane held | Site cloned/restored to another URL or environment; Hub received the same `site_id` from two URLs | Site Health `svmp_identity`; compare stored vs current URL | Choose "This site moved" (Hub admin approves) or "This is a copy" (credentials removed). See compatibility matrix §7. |
| **SVMP-E2009** encryption key check failed: re-pair required | Site shows "Re-pair required"; lane held; signatures would fail | `SVMP_ENCRYPTION_KEY` changed or removed, WordPress salts rotated while using the derived key, database restored onto a server with a different key | Site Health `svmp_encryption_key`; compare the constant with your vault copy | Restore the original key (sync resumes), or re-pair the site (re-adopt keeps the `site_id` and product links). Set `SVMP_ENCRYPTION_KEY` so salt changes cannot cause this. |
| **SVMP-E2010** change not allowed by the relationship mode | A copy shows **Drift**; its local edit never reached other stores; nothing in Failures | A destination edited a source-controlled field (one-way relationship, or a field not in `incoming_fields`) and the event reached the Hub (stale rule cache, mode changed, older plugin) | Product detail → Sync status shows Drift and the field; Logs show E2010 for that event | By design the event is dropped, not retried. Decide: let the source value win (it will at the next source change, or use **Reset to source**), make the change on the source, add the field to `incoming_fields` of a two-way relationship, or exclude the field for that destination. See `sync-modes-and-field-rules.md` §3. |

### 3.3 E3xxx Data / validation (permanent, `needs_admin`)

| Code | Symptom | Likely cause | Diagnosis | Fix |
|---|---|---|---|---|
| **SVMP-E3001** SKU exists unlinked | Product not created on a destination | Destination already has a product with that SKU, not linked to the GPID | Destination: search the SKU; product detail shows "unlinked" | **Link** the existing product to the GPID (Product detail → Link to existing, [P]), or change one SKU, or exclude. Never fixed by creating a duplicate. |
| **SVMP-E3003** GTIN already in use | Apply fails on `global_unique_id` | Another product on the destination has the same GTIN/UPC/EAN/ISBN | Search the GTIN on the destination | Fix the duplicate GTIN on one side, or exclude the GTIN field for that destination. Before 0.14.0-beta.5 **every** product with a GTIN failed with E3003, even when no other product used it (the check read WooCommerce's answer the wrong way round): update the destination stores, then **Retry failed items**. |
| **SVMP-E3002** identity mismatch | Apply refused | Local product's `_svmp_gpid`/`_svmp_source_*` disagree with the Hub map (manual meta edits, partial restore, merged sites) | Compare the node meta with the Hub map entry | Re-link from the product detail page, or run reconciliation for the product; if a backup restore caused it, see deployment doc §6. Before 0.14.0-beta.5 the initial sync never linked a product that the store had reported to the Hub as its own (also products left from before a reset, and products WooCommerce re-saved by itself, for a sale price or after an order); they failed with "The SKU belongs to a product linked to another global ID". Such products are now linked by SKU unless the store is itself the source of a sync: update every site, then run **Sync products** again or **Retry failed items**. |
| **SVMP-E3101** invalid field | Apply fails on one field | Value rejected by destination validation (e.g. duplicate GTIN `_global_unique_id`, invalid price format, unknown status) | Error details name the field and value | Fix the value at the source, or make the field local on that site. |
| **SVMP-E3102** missing required field | Apply fails | Source snapshot incomplete (e.g. empty name, variation without attributes) | Event snapshot in delivery details | Complete the product at the source; it re-emits a new version. |
| **SVMP-E3103** unsupported product type | A linked product stopped syncing after its type changed | Unsupported types (bundles, subscriptions, composites …) are excluded up front and are **not** failures; E3103 appears only when a linked product's type changes to an unsupported one, or a destination lost an extension | Product detail shows the type change | Change the type back, or unlink/exclude the product. |
| **SVMP-E3106** event too large | Product shown as "Excluded — event too large" | The product's event exceeds 1 MB after gzip (very long description, huge meta value, hundreds of variations' data in one event) | Product detail shows the size | Shorten the content, remove the oversized meta from the allow-list, or exclude the field for destinations. |
| **SVMP-E3104** tax class missing | Apply fails | The source's tax class (e.g. "Reduced rate") does not exist on the destination | WooCommerce → Settings → Tax on the destination | Create the tax class with the same slug on the destination, then retry; or make tax class a local field. |
| **SVMP-E3105** shipping class missing | Apply fails (only with **Settings → Shipping classes → Fail the product**) | Shipping class slug absent on destination | WooCommerce → Settings → Shipping → Classes | Create it with the same slug, then retry. By default (0.14.0-beta.5) the copy is created without a shipping class and the delivery shows a warning instead. |
| **SVMP-E3201** attribute missing | Variable product fails | Global attribute (`pa_*`) not present on destination and could not be created (permissions or rule) | Products → Attributes on destination | Create the attribute with the same slug or allow attribute creation; retry. |
| **SVMP-E3204** term missing | Category/tag/attribute term not found | Term not yet synced (`term.updated` pending or failed) or term creation disabled for the site | Term map (`svmp_term_map`); pending `term.updated` deliveries | Retry after term deliveries succeed; or create the term manually and link it. |
| **SVMP-E3301** variation parent missing | Variation waits or fails | Parent product not yet created/linked on destination (temporary while the parent's delivery is not final) or the parent failed (then permanent) | Parent's delivery status | Fix the parent's error first; then retry variations (bulk retry by GPID). |
| **SVMP-E3401** stale stock delta | Stock delivery `needs_admin`; Retry button disabled; a stock reconcile appears | A stock change waited longer than the destination's inbox retention (30 days), e.g. a lane held for weeks | Delivery age vs retention | Do **not** replay it (it could double-count). Let the automatic stock reconcile set the correct quantity, then cancel the delivery. |

### 3.4 E4xxx Media (delivery becomes `partial`, not `failed`)

| Code | Symptom | Likely cause | Diagnosis | Fix |
|---|---|---|---|---|
| **SVMP-E4101** fetch failed (temporary) | Image missing; the product is synced and counted as such, only its images are retried (fields are not re-applied) | Source host slow, hotlink protection, CDN/WAF blocking server downloads (message: "sent a web page instead of the image"), a download cut off ("stopped before the whole image arrived") | Fetch the image URL with `curl` from the destination server | Allow the destination server in hotlink/WAF/bot-protection rules; retries are automatic. Before 0.14.0-beta.3 a CDN that re-compresses images (Hostinger CDN, image optimizers) failed every image with "does not match its checksum": update the plugin on the **destination** stores; such images are now accepted. |
| **SVMP-E4102** not found at source | Image missing | Image deleted or URL changed at source | Open URL | Re-save the source product to emit fresh media. |
| **SVMP-E4103** mime not allowed | Image skipped | Type outside jpg, jpeg, png, gif, webp, avif, or wrong extension/content | `wp_check_filetype_and_ext()` result in details | Convert the image at the source. |
| **SVMP-E4104** too large | Image skipped | Over 10 MB (default) | File size | Compress at source, or raise the max size setting. |
| **SVMP-E4105** host not allowed | Image skipped | URL host is not the source site's registered host (e.g. external CDN/offload domain), or resolves to a private IP | URL host vs registered site URL | Register the CDN host as an allowed media host for that site [P], or serve media from the site domain. |

### 3.5 E5xxx Internal

| Code | Symptom | Likely cause | Diagnosis | Fix |
|---|---|---|---|---|
| **SVMP-E5001** DB error (temporary) | Retries; deadlock/lock wait messages | Lock contention, DB restarts, disk full | DB error log; table sizes | Usually self-heals. If persistent: check disk space, run `svmp_cleanup`, reduce concurrency. |
| **SVMP-E5002** apply exception | `needs_admin` with a PHP exception message | A plugin hook on `save_post`/`woocommerce_update_product` threw an exception, memory/time exhausted, bug | WooCommerce log source `svmpforge-product-sync`; PHP error log | Identify the conflicting plugin (stack trace), raise limits, report a bug with a support bundle. The message starts with "The store could not save it:" and names the plugin's error. Since 0.14.0-beta.5 such an error fails that product only and the rest of its batch goes on; before, one product could fail its whole batch, for example a product in the store's **trash** that still held the same SKU, on sites with pretty permalinks. |
| **SVMP-E5003** schema version mismatch | Events rejected right after an upgrade | Hub and node versions outside the compatibility window | `wp svmp status` on both; versions on the Connected websites screen | Upgrade the older side (deployment doc §3). Deliveries resume after retry. |
| **SVMP-E5004** job lease lost or stalled (temporary) | Job shows **Stalled: awaiting recovery** with a reason | The worker running the job stopped (runner not running, killed by OOM or deploy, server restart) and its lease expired with no progress for 3 min | Jobs view reason; runner status; `journalctl -u svmp-worker` or cron output | Restore the runner (§4.14). The watchdog re-queues the job and it resumes from its checkpoint. |
| **SVMP-E5005** job source unreachable longer than the job timeout | Job state **Failed** | The source store has been unreachable from the Hub for more than 6 h (default) during a job | Source site card (offline, circuit open, auth) | Fix the source, then **Restart** the job: it resumes from its checkpoints; nothing is duplicated. |
| **SVMP-E5999** unknown | Unexpected error | Bug or unclassified failure | Support bundle | Report with support bundle. |

## 4. Common issues

### 4.1 Cron not running

- **Symptoms:** "Pending" for minutes or hours; heartbeats missing; Site Health `svmp_background_processing` critical; Scheduled Actions shows `svmp_*` past due.
- **Causes:** `DISABLE_WP_CRON` set without a replacement; host cron interval too long (e.g. Kinsta default 15 min [V-credible]); WP Engine Alternate Cron not enabled; cron job running as wrong user or path; low traffic without real cron.
- **Diagnosis:** `wp cron event list` [K]; `wp action-scheduler run --group=svmp` manually and watch it drain [K]; check the crontab and its output.
- **Fix:** set up `wp svmp worker` as in installation guide §4; remove `DISABLE_WP_CRON` until it works. On the Hub this also stalls jobs (§4.14).

### 4.2 Loopback requests blocked

- **Symptoms:** WordPress Site Health "loopback request failed" / "REST API error" (often cURL error 28); Action Scheduler async runner never runs.
- **Causes:** load balancer/DNS cannot route the site to itself, firewall, basic auth, Cloudflare (loopbacks come from the origin IP [V]), security plugin.
- **Fix:** use the WP-CLI runner (no loopback needed). Fix the loopback only if other features need it.

### 4.3 WAF or security plugin blocks

- **Symptoms:** E2006 or E1001 with HTML body; works for small products but fails for products with long HTML descriptions (ModSecurity false positives); fails only from one direction.
- **Diagnosis:** attempt details show response content type and the first 500 bytes (redacted); Cloudflare Security → Events; Wordfence Live Traffic/Firewall log; ModSecurity audit log rule ID.
- **Fix:** allow-list `/wp-json/svmp/` (and `?rest_route=/svmp/`) and the peer's IP; Cloudflare WAF skip rule, Bot Fight Mode off (cannot be scoped per path on the Free plan [V-credible]); ModSecurity: remove only the triggering rule ID for the `svmp/v1` routes [V: CRS docs]. Retry the deliveries after the fix.
- **How the Hub handles it (0.14.0-beta.5):** a page that is not Product Sync's answer (no signature, no `svmp_code`) says nothing about the products, so no attempt is used and the batch is sent again in halves until a product that a rule blocks goes alone; only that product then waits and retries (E1001), never failed for good on the first try. The error names what answered, for example *The store's server answered instead of Product Sync (HTTP 403, "403 Forbidden", server: LiteSpeed): a firewall, security plugin, CDN or the host blocked the request…*. Hosts with a server firewall (ModSecurity, Imunify360, as on many shared hosts): ask the host's support to allow `/wp-json/svmp/` for the other website's IP address.

### 4.4 Clock skew

E2002. Check `date -u`. Managed hosts: open a ticket. VPS: `timedatectl set-ntp true` [K]. WordPress timezone settings are irrelevant; signatures use UTC.

### 4.5 Revoked or mismatched keys

E2001/E2003 after rotation, restore or salt change. Order of attempts: (1) check `SVMP_ENCRYPTION_KEY` matches the vault copy; (2) rotate keys from the Hub while both sites are online; (3) re-pair. Re-pairing keeps product links because they are stored in node meta (`_svmp_gpid`) and the Hub map.

### 4.6 SKU conflicts

E3001 during initial sync or when a new source product's SKU already exists on a destination. Resolve in Product Sync → Needs review: link, rename, or exclude. Initial linking matches exact SKU (trimmed) within the same product type; ambiguous matches are never auto-linked (canonical spec §4).

### 4.7 Missing terms, attributes, tax and shipping classes

E3104/E3105/E3201/E3204/E3301. Tax and shipping classes are store settings and are **not** created by sync; create them with the same slugs on every store. Terms are synced via `term.updated`; if those failed, fix them first, then bulk-retry dependants (filter by GPID or code).

### 4.8 Media failures

Delivery `partial`: product fields are applied; one or more images failed (E41xx). Most common: offloaded media on a CDN domain (E4105), hotlink protection (E4101), large originals (E4104). Media de-duplicates by `_svmp_sha256`, so retrying does not create duplicate attachments.

Since 0.14.0-beta.5 a synced image is saved with its full-size file first; the store makes the smaller sizes (thumbnails, WooCommerce sizes) a moment later in the background (`svmp_image_sizes` in Tools → Scheduled Actions, about 20 s per run). Thumbnails that stay missing mean the store's background runner does not run (§4.1); `wp action-scheduler run --hooks=svmp_image_sizes` makes them at once, and `add_filter( 'svmp_defer_image_sizes', '__return_false' )` makes them during the sync as before.

### 4.9 Stuck in "processing"

- **Symptoms:** a delivery stays `processing` and later versions of the same product in that lane wait behind it.
- **Cause:** PHP died mid-dispatch (time limit, fatal, server restart).
- **Fix:** none needed normally: the watchdog returns `processing` deliveries older than 5 minutes to `pending` (canonical §18.2), and the Node inbox makes the repeat safe. If it stays stuck for longer, the watchdog itself is not running: check the runner (§4.14).

### 4.10 Queue backlog

- **Symptoms:** `svmp_queue_backlog` warning; latency climbs; Monitor shows thousands pending.
- **Causes:** bulk import or price update on the source; a lane held for hours, then draining; Hub cron too slow; lane concurrency too low; node slow (media).
- **Fix:** let it drain (lanes are independent; one slow site does not block others); use the daemon runner on the Hub; check the lane's AIMD state (§4.15) — a small batch means the destination is the bottleneck; run large catalogue changes as a `resync` job instead of thousands of realtime edits; schedule bulk imports off-peak or use a quiet window.

### 4.11 Duplicate products

**How duplicates are prevented** (by design):
1. Each copy is recorded in the Hub map (`svmp_map`: gpid ↔ site_id, local_id) and in node meta `_svmp_gpid`. Create is only issued when no map entry exists for that GPID and site.
2. The node inbox dedupes by `event_id`, so a retried create returns the earlier result instead of creating again.
3. Before creating, the node checks for a local product with the same `_svmp_gpid` (relinks) and the same SKU (refuses with E3001).
4. Initial linking never auto-links ambiguous SKUs.

**How duplicates still happen:** products without SKUs created in parallel on two stores before connection; a site restored from a backup older than the map (map points to IDs that no longer exist); manual duplication of a copy (the duplicated post copies `_svmp_*` meta [K: WooCommerce's duplicate feature may copy meta]; the plugin should strip `_svmp_*` on `woocommerce_product_duplicate` [P]).

**How to merge [P]:**
1. On the destination, decide which product to keep (usually the one with order history).
2. Product detail → **Link to existing product**: choose the kept product; the Hub updates `svmp_map` and the node writes `_svmp_*` meta to it.
3. The other product becomes unlinked; trash it or set it to Draft. Its order history stays in WooCommerce.
4. Run reconciliation for the GPID. Under shared stock, confirm the kept product's quantity (a `stock.set` from the source may be needed).

### 4.12 Stock drift

- **Symptoms:** reconciliation reports stock mismatches; customers see different quantities.
- **Causes:** writes that bypass WooCommerce CRUD (ERP bridges, SQL, some import modes) are not detected (canonical spec §5.4); inventory model set to independent for some products; stock management off on one store; WPML translations changing stock; a delivery cancelled by an admin; a stale delta refused with E3401 (a stock reconcile follows).
- **Diagnosis:** Product detail shows quantity per site and the last `stock.*` events; the nightly reconciliation report lists mismatches.
- **Fix:** choose the correct quantity and apply **Set stock everywhere** (emits `stock.set`, subject to the conflict policy); route ERP writes through CRUD/REST on one store; keep nightly reconciliation on.

### 4.13 Site wrongly shown offline

Offline requires 3 minutes without contact **and** two failed probes in a row (canonical §7; one failed probe before 0.14.0-beta.5). The Hub's own shop is never probed over the network and never shown offline (when the Hub runs, its shop is up). Stores shown offline can still be chosen in the sync wizard. Health checks ask with a new address each time, so a page cache cannot answer for the store (§4.18). A node with no runner and little traffic misses heartbeats but still answers probes; it is shown as "Background runner may be missing", not offline, and deliveries to it continue. If it is shown **offline**, the Hub really cannot reach it: check WAF, TLS and DNS (§3.1). Set up a runner on the node for low latency.

### 4.14 Stalled job recovery

- **Symptoms:** Jobs view shows **Stalled: awaiting recovery** (reason, for example "background runner not running"); counters and "Updated N s ago" stop moving; Site Health `svmp_jobs_stalled` critical. A job whose remaining items only wait for their retry time shows "Waiting to try again at …" instead, and is not stalled (0.14.0-beta.3; before, the watchdog wrote a "Stalled" line every minute for such a job).
- **Cause:** the job's worker lease expired and no progress was recorded for 3 minutes (E5004): runner stopped, cron line removed or failing, worker killed by memory limit or deploy, server restart, database restart.
- **Diagnosis:**
  1. Product Sync → Overview: runner status and last seen.
  2. Daemon: `systemctl status svmp-worker`, `journalctl -u svmp-worker --since "1 hour ago"`. Cron loop: run the cron command by hand and read its output; check the lock file is not held by a hung process (`fuser /tmp/svmp-worker.lock`).
  3. PHP error log for fatals or "Allowed memory size exhausted" at the stall time.
- **Fix:** restore the runner (installation guide §4). Recovery is automatic: within about 2 minutes of the runner returning the watchdog re-queues the job, a worker takes the lease and resumes from the last checkpoint with at most one batch repeated (repeats are no-ops thanks to the inbox and version gate). Do **not** cancel and re-create the job; if you prefer, **Restart** is equivalent and safe.
- If the job keeps stalling at the same point, it is usually one product exhausting memory: lower the max batch for that destination, raise `--memory-limit` / `memory_limit`, and check the job's error summary.

### 4.15 Slow destination and automatic throttling (AIMD)

- **What you see:** a bulk job's rate falls; the lane shows batch 5–10 and concurrency 1; attempts show 429, 503, timeouts, `incomplete: true` (E1008) or E1007; the destination's `X-Svmp-Load` reports high memory or a growing queue.
- **What it means:** the Hub is protecting that store's storefront (target: storefront response time degrades by at most 25%, PT-03). It halves batch size and concurrency on each overload signal (429, 502, 503, 504, 508, 520–524, timeouts, slow answers), honours `Retry-After`, and grows back after every 5 healthy requests: +5 items per batch, or +1 parallel request when batches recently filled the store's time budget (a larger batch would not be faster). Speed is judged per product and per image (p95 under 4 s), not per batch. A firewall page, a 500 or an authentication error does not shrink the lane (they say nothing about load). Live updates always keep a slot, so product edits and stock changes still arrive promptly while the bulk job slows down.
- **When to act:** only if the lane stays at the minimum for a long time or the job ETA is unacceptable: choose the right preset, add a quiet window and run bulk at night, raise PHP workers/memory on the destination, look for slow third-party save hooks, or turn media to "main image only" for the initial sync.
- **When not to act:** do not raise the preset on a struggling shared host; it will just trigger more 503s.

### 4.16 Copy shows "Drift" or "Modified copy"

- **Drift:** someone edited a synced field on the copy (one-way, or a field outside `incoming_fields`). The edit was not sent to other stores (E2010 if it reached the Hub). Under the default policy the source's next change of that field overwrites it.
- **Modified copy:** the relationship's policy is `allow_and_keep` or `allow_until_next_change` and the copy keeps a local value. **Reset to source** restores the source value.
- **A field I excluded changed on the copy:** it cannot have been changed by sync (excluded fields are never written); look at local edits, imports or other plugins (audit log, product revisions).
- **A field I re-included did not update:** by design re-including never back-fills; run **Apply to existing copies** after the preview.

### 4.17 Start over: Reset everything (0.14.0-beta.4)

- **When:** a test network should begin again from a clean slate, or connections and history got mixed up.
- **Where:** on the Hub, **Product Sync → Settings → Reset Product Sync → Reset everything…**; on a store, its **Website Connections** screen; on a site that is not set up but still holds old data, the first-run screen. Type `RESET` to confirm. CLI: `wp svmp reset --yes`.
- **What happens:** a Hub has every connected store reset itself first, then resets itself; a store asks its Hub to remove it, then resets itself. Each reset site loses all Product Sync connections, keys, jobs, queued changes, failures, history and logs, rules and settings, and the sync IDs on its products. **Products, images and categories stay** as normal WooCommerce products. The site opens on the first-run screen, which says it was reset.
- **A website did not answer:** the result says which. It is disconnected on this side; open it and choose **Reset everything** there too (a store), or **Websites → Disconnect** (the Hub).
- **After the reset:** connect the websites again and run **Sync products**: the products already on the stores are linked again by SKU, not duplicated. Products without a SKU on both sides cannot be matched and are created again.

### 4.18 Page caches and CDNs (LiteSpeed Cache)

- **Symptoms:** the connection test or the store's health check fails with "The answer was not signed" or "did not arrive as it was sent" (E2001), a store paused after a hiccup is never resumed, or the connection wizard sees a role from before a reset; products may still sync.
- **Cause:** a cache kept the answer of a `GET` request and served it again. LiteSpeed Cache's **Cache REST API** setting is on by default (LiteSpeed Cache comes with Hostinger); W3 Total Cache, WP Super Cache, Cloudflare APO or a host's edge cache can do the same. An optimisation plugin that minifies or rewrites output can change the body (signatures cover the exact bytes).
- **Since 0.14.0-beta.5:** Product Sync's answers tell caches not to keep them (`Cache-Control: no-store`, `X-LiteSpeed-Cache-Control: no-cache`, `DONOTCACHEPAGE`), and every signed `GET` carries a new `_svmp_nc` value, so a cached copy can never be served. Leading spaces or a byte-order mark that a plugin prints before the answer are ignored.
- **Fix:** update **every** site. If it persists, exclude `/wp-json/svmp/` (and `?rest_route=/svmp/`) from caching and optimisation: LiteSpeed Cache → Cache → Excludes → *Do Not Cache URIs*; Cloudflare: a Cache Rule *Bypass cache* for that path. Then purge the cache once.

### 4.19 Password-protected or maintenance-mode store

- **Symptoms:** the store's lane is held with "The store's website asks for a password before Product Sync can answer (HTTP 401 …)" or "Product Sync did not answer on the store (HTTP 404 …)".
- **Cause:** host-level password protection (Hostinger's *Password Protect Directories*, basic auth on a staging site), a "coming soon" or maintenance plugin that answers every request, or Product Sync deactivated on the store.
- **Fix:** allow `/wp-json/svmp/` through the protection, or remove it, or activate Product Sync again. The store's changes wait (they are not failed) and go out as soon as it answers; the probe checks every 2 minutes.

## 5. Support data export

`wp svmp support-bundle [--days=3] [--include-payloads]` [P], or Product Sync → Tools → **Download support bundle**. Requires `svmp_manage_connections`.

**Contents (zip of JSON/text):**
- Environment: PHP/WP/WC/Action Scheduler/plugin versions, PHP extensions, memory/time limits, cron mode, object cache type, active plugins (names and versions), multisite flag.
- Constants: **presence only** (`SVMP_ENCRYPTION_KEY: defined`), never values.
- Site Health / doctor results.
- Settings and rule set (current version).
- Site registry (Hub): `site_id`, URL, status, versions, last heartbeat.
- Queue summary: counts by status and lane; oldest pending.
- Last N attempts and node log entries with error codes and timings.
- Optional (`--include-payloads`): event snapshots for selected deliveries.

**Redaction (always applied):**

| Data | Treatment |
|---|---|
| `Authorization`, `X-Svmp-Signature`, cookies, shared secrets, connection codes, nonces | Removed (canonical spec §9) |
| `X-Svmp-Key-Id` | Kept (not secret) |
| User emails and names in the audit log | Replaced by user ID + role |
| IP addresses | Last octet (IPv4) / last 80 bits (IPv6) masked |
| Order references in event `actor.ref` | Kept as order number only; no customer data is ever stored in events |
| Product payloads | Excluded unless `--include-payloads`; prices and descriptions may be commercially sensitive |
| `wp-config.php`, database credentials, salts | Never collected |

From the admin screen the bundle is generated in memory and streamed as a download; it is never stored in a public directory such as `wp-content/uploads` [P]. The CLI writes it to the path given with `--output` (default: the current directory). Review it before sending.
