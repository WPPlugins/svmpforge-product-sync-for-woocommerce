# Deployment, Upgrades and Operations

- **Version:** 0.2 (draft, aligned with canonical spec v1.2)
- **Date:** 2026-10-16
- **Status:** Proposed. Distribution channel depends on D-01 (private, client projects or commercial / WordPress.org).
- **Binding source:** `docs/architecture/canonical-spec.md` v1.2. Related: `docs/compatibility/compatibility-matrix.md` (its section 10 records the CS-xx issues, all resolved in spec v1.2), `docs/operations/installation-and-configuration.md` (runner setup, presets, jobs).

Labels: **[V]** verified, **[K]** re-verify, **[P]** proposal.

## 1. Release process

### 1.1 Versioning [P]

Semantic versioning `MAJOR.MINOR.PATCH`:

| Change | Bump | Examples |
|---|---|---|
| Bug fix, no schema or protocol change | PATCH | 1.2.3 → 1.2.4 |
| New feature, additive DB migration, additive protocol fields, raised WordPress/WooCommerce minimum | MINOR | 1.2.4 → 1.3.0 |
| Breaking protocol change (new envelope `schema` that old peers cannot read), removal of a migration path, dropping a supported upgrade path | MAJOR | 1.3.0 → 2.0.0 |

Two separate version numbers travel with the plugin:
- **Event envelope `schema`** (integer, currently `1`, canonical spec §5.2). Bumped only when a peer running the previous schema cannot process the payload.
- **DB schema version** `svmp_db_version` (canonical spec §10). Bumped with every migration.

### 1.2 Changelog

- `CHANGELOG.md` in Keep a Changelog style (Added / Changed / Deprecated / Removed / Fixed / Security), one section per version, newest first.
- The `== Changelog ==` section of `readme.txt` carries a shortened copy.
- Each entry that needs action states it in bold: "**Upgrade the Hub first**", "**Run `wp svmp migrate`**", "**Raises minimum WooCommerce to 10.8**".
- Security fixes are listed without exploit details until the fix is widely deployed.

### 1.3 Plugin headers

Main plugin file `svmpforge-product-sync.php`:

```php
/**
 * Plugin Name:       Svmpforge Product Sync for WooCommerce
 * Description:       Synchronise products and stock across WooCommerce stores through a hub.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * WC requires at least: 10.8
 * WC tested up to:   11.2
 * Text Domain:       svmpforge-product-sync
 * Domain Path:       /languages
 * License:           GPL-2.0-or-later
 */
```

- `Requires Plugins` (WordPress 6.5+) takes WordPress.org slugs; WordPress blocks activation until WooCommerce is active and blocks WooCommerce deactivation while we are active [V].
- `WC requires at least` / `WC tested up to` are read by WooCommerce from the **main plugin file header** and checked by WooCommerce QIT validation tests [V-credible]. Mirror them in `readme.txt` for humans if desired; the plugin file is authoritative.
- Values above are the canonical spec §3 minimums; `WC tested up to` and `Tested up to` are set only after the test matrix passes (compatibility matrix §8–9).

`readme.txt` header:

```
=== Svmpforge Product Sync for WooCommerce ===
Contributors: svmpforge
Tags: woocommerce, product sync, stock sync, multi-store, inventory
Requires at least: 6.9
Tested up to: 7.0
Requires PHP: 8.1
WC requires at least: 10.8
WC tested up to: 11.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
```

### 1.4 Build

Release build in CI from a clean checkout of a signed tag:

1. `composer install --no-dev --optimize-autoloader --classmap-authoritative`, then prefix vendor namespaces (Strauss) or use the Jetpack Autoloader (canonical spec §1).
2. `npm ci && npm run build` (`@wordpress/scripts`); output in `build/` with `*.asset.php` dependency files.
3. Generate translation template: `wp i18n make-pot . languages/svmpforge-product-sync.pot` [K].
4. Run checks: PHPUnit, PHPCS (WordPress + WooCommerce standards), PHPStan, JS lint, Plugin Check (`wp plugin check`) [K], QIT validation where available.
5. Package with `wp dist-archive .` [K], honouring `.distignore`.

`.distignore` (excluded from the zip):

```
.git
.github
.gitignore
.distignore
.editorconfig
node_modules
tests
docs
bin
phpunit.xml*
phpcs.xml*
phpstan.neon*
.wp-env.json
composer.lock
package-lock.json
webpack.config.js
*.map
```

- Keep `src/` JS sources (unminified) in the zip, or publish them in a public repository, if the plugin goes to WordPress.org: its guidelines require human-readable source for compiled code [K]. Depends on D-01.
- Keep `composer.json` and `package.json` only if required by the distribution channel.
- The zip contains `uninstall.php`, `languages/`, `build/`, `vendor/` (production only), `includes/` (PHP), `readme.txt`, `CHANGELOG.md`, `LICENSE`.
- Publish a SHA-256 checksum next to each zip.

### 1.5 Release checklist

- [ ] All mandatory combinations T-01…T-12 pass (compatibility matrix §8); results recorded.
- [ ] Upgrade test from the previous two minor versions with non-empty queues.
- [ ] Mixed-version test (Hub N with node N-1) passes (T-06).
- [ ] Migrations tested on a copy of a large database (timing recorded).
- [ ] Headers, `Stable tag`, changelog, version constant and `svmp_db_version` target updated.
- [ ] Release notes state upgrade order and any required action.

## 2. Compatibility window between Hub and Nodes [P]

| Rule | Value |
|---|---|
| Upgrade order | **Hub first**, then nodes |
| Hub supports nodes on | the same MAJOR, and MINOR equal to the Hub's or one lower (**N-1 minor**) |
| Nodes support a Hub on | the same MAJOR, and MINOR equal to or one higher than the node's |
| Envelope `schema` | The Hub accepts `schema` S and S-1 from nodes and sends each node the highest schema that node declared it supports |
| Outside the window | Calls are rejected with **SVMP-E5003 schema version mismatch** (needs plugin update); the lane goes to `held` instead of failing every delivery |

How versions are known: pairing and every heartbeat carry `plugin_version`, `schema_min` and `schema_max` (proposed addition to the heartbeat payload). The Connected websites screen shows each site's version and flags any site outside the window.

Why Hub first: the Hub must understand both old and new nodes during a rolling upgrade. A node upgraded before the Hub might emit a schema the Hub does not know.

Major version upgrades (schema change without backward compatibility) require a short coordinated window: pause all, upgrade the Hub, upgrade all nodes, resume. The release notes say so in bold.

## 3. Upgrade procedure for a network

### 3.1 Minor and patch releases (rolling)

1. **Read the release notes** for required actions and minimum version changes.
2. **Back up** the Hub (section 5). Back up nodes as usual.
3. **Pause running jobs and then all lanes** on the Hub: Product Sync → Jobs → **Pause** for each active job (`wp svmp job pause --all` [P]), then Monitor → **Pause all** (or `wp svmp pause --all` [P]). Lanes become `paused`; nodes keep recording changes in their durable outbox and keep pushing to the Hub, where deliveries accumulate as `paused`. Paused jobs keep their checkpoints.
   - For patch releases without migrations, pausing is optional; running jobs then continue across the upgrade (the worker picks up new code on its next start).
4. **Stop or let the runner cycle**, then **upgrade the Hub** (Plugins screen, `wp plugin update svmpforge-product-sync`, or upload the zip).
   - Daemon mode: `sudo systemctl stop svmp-worker` before the upgrade and `start` after migrations; the worker finishes in-flight requests on `SIGTERM` and releases its leases.
   - Cron loop mode: nothing to do; each run lasts about 55 s, so the next minute runs the new code. During migrations the worker returns early (maintenance lock).
   - A worker that was killed mid-batch is harmless: its leases expire and the watchdog re-queues the work (≤ 1 batch repeated, no duplicates).
5. **Run migrations** if the release has any (section 4). On the Hub prefer `wp svmp migrate` [P] over waiting for the automatic run.
6. **Verify**: `wp svmp doctor`; Site Health has no Product Sync criticals; `svmp_db_version` matches.
7. **Resume all**, then resume the paused jobs. Lanes drain in order; realtime items go first. Check the Jobs view: no job should be `stalled` after 3 minutes (if one is, see troubleshooting §4.14).
8. **Upgrade one node as a canary**, verify for one sync cycle (create/update a test product, a test stock change), then upgrade the remaining nodes in batches. Each node's outbox retains events during its own upgrade.
9. Confirm on the Connected websites screen that all sites are inside the compatibility window.

### 3.2 WordPress / WooCommerce / PHP upgrades on the network

- Upgrade platform components on one node first and run a sync cycle before the rest.
- PHP or server restarts on the Hub during a job are safe: jobs go `stalled` while the runner is down and resume from checkpoints once it is back. Prefer doing them while jobs are paused.
- Do not upgrade WooCommerce beyond our `WC tested up to` on the Hub until our release confirms it.
- WooCommerce 11.0 bundles Action Scheduler 4.0 (failed actions purged after 3 months, daily cleanup) [V]. Nothing in our data depends on Action Scheduler history, but support staff should know older failed actions disappear from the Scheduled Actions screen.
- WooCommerce 11.6 will require PHP 8.1 [V]; our plugin already does.

### 3.3 Automatic updates

Disable automatic updates of this plugin on the Hub; enable them on nodes only if the network accepts the Hub-first rule being enforced by the compatibility window (an auto-updated node newer than the Hub is held with E5003 until the Hub catches up).

## 4. Database migrations [P]

- Tables are created/altered with `dbDelta`; version in `svmp_db_version` (canonical spec §10).
- **Expand/contract**: a release only *adds* columns, tables and indexes (expand). Removing or renaming happens at least one MINOR later (contract), after all code that reads the old shape is gone. This keeps the N-1 code able to run on the N schema, which makes rollback possible (section 6).
- **When migrations run:** on `plugins_loaded` (admin or CLI) when `svmp_db_version` is lower than the code's target, guarded by a lock option so only one process migrates. Long data migrations (backfills) run as Action Scheduler batches in group `svmp`, resumable, with progress in the admin.
- **During a migration** the Hub's dispatch and intake return HTTP 503 with `Retry-After` (temporary; nodes retry), so no event is lost.
- **Never on a web request with a short time limit** for large tables: if the estimated row count exceeds a threshold (e.g. 1 million rows), the plugin asks the admin to run `wp svmp migrate` instead.
- Each migration has a test on a fixture database and records its duration in the release notes.
- No automatic down-migrations. Rollback uses the expand/contract guarantee or a backup.

## 5. Backups

What to back up, per role:

| Data | Hub | Node | Why |
|---|---|---|---|
| Tables `svmp_sites`, `svmp_map`, `svmp_term_map`, `svmp_rules`, `svmp_relationships`, `svmp_conflicts`, `svmp_audit_log` | **Critical** | — | Registry, identity map, relationships, rules, history |
| Tables `svmp_events`, `svmp_deliveries`, `svmp_attempts`, `svmp_metrics_hourly`, `svmp_jobs`, `svmp_job_targets`, `svmp_job_samples`, `svmp_lanes` | Important | — | Queue, job and lane state; can be rebuilt partially (jobs restarted, lanes return to their preset) |
| Table `svmp_product_state` | Important | — | Canonical field state (≈ 1–2 KB per product, D-30). Self-heals from source snapshots if lost, at the cost of a full-snapshot request per product on its next change, or a reconcile job |
| Tables `svmp_outbox`, `svmp_inbox`, `svmp_local_map`, `svmp_export_cursors`, `svmp_node_log` | — | Important | Unsent changes; dedupe of applied events; scan checkpoints |
| Options `svmp_*` (role, `svmp_site_id`, encrypted secrets, fingerprint, settings, `svmp_db_version`) | Critical | Critical | Identity and credentials |
| Product, variation, attachment meta `_svmp_*` (`_svmp_gpid`, `_svmp_role`, `_svmp_source_site`, `_svmp_source_id`, `_svmp_version`, `_svmp_stock_seq`, `_svmp_modified_fields`, `_svmp_exclude`, `_svmp_hash`, `_svmp_sha256`) | If combined | **Critical** | Links copies to the network; enables Hub disaster recovery |
| Term meta `_svmp_gtid` | If combined | Critical | Term links |
| `SVMP_ENCRYPTION_KEY` value | **Stored separately** in a vault | Same | Without it stored secrets cannot be decrypted |

Rules:
- Normal full-database backups cover everything except the encryption key. Make sure "exclude custom tables" options in backup plugins do not skip `svmp_*`.
- Export rules separately as JSON after every change: Rules → Export (or `wp svmp rules export`) [P]. Small, and lets you rebuild a Hub without a database restore.
- **Restoring a node from an old backup** rolls back `_svmp_version` and the inbox. Afterwards: run reconciliation for that site; expect `skipped_stale` and re-deliveries; check stock (deltas applied after the backup point are lost on that node and must be corrected by a `stock.set` from reconciliation).
- **Restoring the Hub from an old backup**: pause all, restore, then run a reconcile job for every site before resuming. Jobs restored in a non-final state are shown `stalled` and can be restarted from their checkpoints; `svmp_product_state` self-heals via `field_hashes`. Events the old Hub accepted after the backup point are marked `sent` in node outboxes (canonical spec §6) and are not pushed again automatically. Proposed [P]: a "replay outbox since <time>" request from the Hub, which works while the `sent` rows are still retained on the nodes. Without it, reconciliation is mandatory. Run it in either case.

## 6. Rollback plan

1. **Pause all** on the Hub.
2. Reinstall the previous version's zip (`wp plugin install <previous.zip> --force`).
3. If the release only ran **expand** migrations (normal case), the previous version runs on the newer schema; leave `svmp_db_version` as is. The previous code must treat a higher `svmp_db_version` within the same MINOR line as compatible and **not** attempt to migrate down [P].
4. If a **contract** migration ran (stated in the release notes), restore the database backup taken in step 2 of the upgrade, then reconcile.
5. Roll back nodes only if they were upgraded and the Hub is now outside their window.
6. Resume; watch the Monitor and Failures for one hour.

## 7. Maintenance mode and pause-all

| Mode | Effect | Use for |
|---|---|---|
| **Pause all** (Hub) | All lanes `paused`; intake continues; nodes' outboxes drain into the Hub | Plugin upgrades, rule changes on a live network, investigations |
| **Pause a job** (Hub) | Job `paused` (reason admin); its bulk items wait; realtime unaffected | Upgrades, peak trading |
| **Pause a relationship** (Hub) | Deliveries along that pair `paused` | Re-configuring rules for one destination |
| **Quiet window** (per destination) | Bulk and reconcile paused inside the window, realtime continues | Daily peak hours |
| **Pause a site** (Hub) | Only that lane `paused` | Upgrading or migrating one node |
| **Node pause** (node) | Node stops pushing its outbox; changes keep accumulating locally; `apply` returns 503 + `Retry-After` | Node maintenance, bulk imports you want to review first |
| **WordPress maintenance mode** (`.maintenance` during updates) | REST returns 503 [K]; peers retry (E1001) | Automatic; short |

Pausing never drops events. Resume drains in per-product order. Taking a node offline for a long time (> 4 h) instead of pausing it may exhaust retries on the Hub side for that lane; deliveries then move to `needs_admin` and need a bulk retry. Use "Pause a site" on the Hub (deliveries are `paused`, not retried). Pauses longer than the 30-day inbox retention make queued stock deltas stale (E3401); they are then replaced by a stock reconcile instead of being replayed.

## 8. Disaster recovery

### 8.1 Node lost

Restore from backup (section 5) or rebuild the store. If rebuilt empty: disconnect it on the Hub, install the plugin, pair as a new site, and let initial sync create copies. The Hub keeps the GPIDs; products whose source was the lost node must be re-assigned to another source site (Product detail → Change source [P]) or they stay frozen.

### 8.2 Hub lost (no usable Hub backup)

The nodes hold enough to rebuild the identity map: `_svmp_gpid`, `_svmp_role`, `_svmp_source_site`, `_svmp_source_id`, `_svmp_version` on products/variations, `_svmp_gtid` on terms, and `svmp_site_id` in options. This procedure uses the re-adopt pairing mode and the full digest (canonical §9.1, §7; CS-09 resolved).

1. Nodes detect the Hub is unreachable; outboxes keep growing (durable). Nothing is lost locally.
2. Build a new Hub (same or new URL) and install the plugin in Hub role. Import the rules JSON if you have it.
3. On each node: **Reconnect to a new Hub** (`svmp_manage_connections`). This generates a connection code in **re-adopt** mode: the node keeps its `svmp_site_id`.
4. On the new Hub: enter URL + code; confirm "Re-adopt existing site `site_04k2m9qa`". A new secret is derived (old secrets are void).
5. Recreate the **relationships** (from the rules/relationships JSON export if you have it), keeping them in Draft. After all nodes are re-adopted, run **Rebuild identity map** on the Hub [P]: it pages through each node's full digest (`gpid, local_id, kind, role, source_site, source_id, version, hash, stock`) and rebuilds `svmp_map` and `svmp_term_map`.
6. The Hub reports inconsistencies (two sources for one GPID, versions where a copy is ahead of its source, GPIDs present on only one site) in Needs review.
7. Keep all lanes **paused**, then release node outboxes. The Hub ingests the events queued during the outage.
8. Run a reconcile job for every site (the canonical product state is rebuilt from full snapshots as products are touched); review stock mismatches (deltas generated during the outage are in the outboxes and are applied once; deltas lost in the old Hub's queue are recovered by reconciliation's `stock.set`).
9. Resume all.

Lost permanently: event history, attempts, conflict history, audit log and metrics of the old Hub.

### 8.3 Secrets compromised

Rotate keys for every site from the Hub (`wp svmp keys rotate --all` [P]); if the Hub itself was compromised, rebuild per 8.2 with a new `SVMP_ENCRYPTION_KEY` on every site.

## 9. Monitoring and maintenance tasks

| Frequency | Task | How |
|---|---|---|
| Continuous | Alerts: site offline, circuit open, `needs_admin` threshold, clone detected, Hub runner not running, job stalled | Notifications (installation guide §8); external uptime check on `GET /wp-json/svmp/v1/hub/health` [P] |
| Daily | Review Failures (`needs_admin`), Conflicts, Awaiting approval | Product Sync → Failures / Conflicts |
| Daily | Check the nightly reconciliation summary | Dashboard |
| Daily during jobs | Job progress, stalled jobs, lanes stuck at minimum capacity | Product Sync → Jobs, Monitor |
| Weekly | Latency p50/p95 and retry outcomes trends; most-failing websites | Dashboard (S01) |
| Weekly | Scheduled Actions: no `svmp` failures piling up; no past-due actions | WooCommerce → Status → Scheduled Actions |
| Monthly | Table sizes; confirm `svmp_cleanup` runs | Site Health → Info |
| Monthly | Verify backups include `svmp_*` tables; test-restore the Hub to staging (clone detection will engage, as intended) | Backup tool |
| Quarterly | Rotate shared secrets | `wp svmp keys rotate --all` |
| Quarterly | Review capabilities holders and audit log | Users; Product Sync → Audit log |
| Each WP/WC release | Check compatibility matrix and `WC tested up to` | Release notes |

## 10. Data retention jobs

Daily Action Scheduler action `svmp_cleanup` (canonical spec §10):

| Data | Kept for | Notes |
|---|---|---|
| Events and deliveries in a final state | 30 days | Non-final deliveries (`needs_admin`, `conflict`, `awaiting_approval`, `paused`, `held`) are never purged |
| Attempts | 30 days | |
| Node log | 14 days | |
| Audit log | 365 days | |
| Hourly metrics | 400 days | |
| Inbox | 30 days minimum, never configurable lower | Must exceed the maximum retry horizon (≈ 19 h at 15 attempts); older stock deltas are refused with E3401 |
| Job samples, finished jobs | not fixed by the spec [P: 30 days for samples, 400 days for job summaries] | Counters of finished jobs are kept for the job report |

- Cleanup deletes in small batches (e.g. 1 000 rows per query) to avoid long locks, and reschedules itself until done [P].
- Retention periods are configurable; the plugin refuses an inbox retention shorter than the configured retry horizon.
- Action Scheduler runs its own cleanup daily (completed and, since 4.0, failed actions) [V]; it does not touch our tables.

## 11. Uninstall and decommissioning

### 11.1 Deactivation

Unschedules `svmp` Action Scheduler actions, keeps all data and credentials. Stop the runner (`systemctl disable --now svmp-worker` or remove the cron line), otherwise `wp svmp` exits with "plugin inactive" every minute. A deactivated node is seen as offline by the Hub (deliveries `held`). Running jobs that involve it pause or retry and become `failed` after the job timeout (E5005, resumable). Reactivation resumes.

### 11.2 Disconnecting one website (safe disconnect)

From the Hub, Connected websites → site → **Disconnect** (`svmp_manage_connections`):
1. Choose what happens to copies on that site: **keep as standalone products** (default) or **move to Draft**.
2. The Hub stops routing to it, drains or cancels pending deliveries (admin choice), and asks the node to push its remaining outbox.
3. Products whose **source** is that site: choose a new source site or freeze them in the network.
4. Secrets are revoked on both sides (E2003 for any later call). The audit log records the action.
5. Optional on the node: **Remove sync metadata** deletes `_svmp_*` product/term/attachment meta in batches.

### 11.3 Uninstall (delete plugin)

`uninstall.php` behaviour [P]:
- Default: removes scheduled actions, capabilities and **credentials** (secrets, `svmp_site_id`), but **keeps** tables and `_svmp_*` meta so a reinstall can re-adopt products.
- If **Settings → Advanced → Delete all data on uninstall** (`svmp_delete_data_on_uninstall`) is enabled: also drops all `svmp_*` tables, deletes all `svmp_*` options and all `_svmp_*` post/term meta. On Multisite this runs per sub-site where the plugin was active.
- Product data itself (names, prices, stock, images) is **never** deleted by uninstall.

### 11.4 Decommissioning the whole network

1. Cancel or finish running jobs; pause all; wait until node outboxes are empty; stop the runners.
2. Export audit log and rules for your records.
3. Disconnect every node (11.2), choosing "keep as standalone products".
4. Uninstall on nodes with "Delete all data" if no future reconnection is planned.
5. Uninstall on the Hub; archive its database backup according to your retention policy; remove `SVMP_ENCRYPTION_KEY` from every `wp-config.php` and the vault.
