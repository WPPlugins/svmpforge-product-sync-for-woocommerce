# Installation and Configuration Guide

- **Version:** 0.2 (draft, aligned with canonical spec v1.2)
- **Date:** 2026-10-16
- **Status:** Proposed. Describes the planned v1 behaviour; no code exists yet.
- **Binding source:** `docs/architecture/canonical-spec.md` v1.2. Requirements: `docs/compatibility/compatibility-matrix.md`. Rules concepts: `docs/architecture/sync-modes-and-field-rules.md`. Worker detail: `docs/architecture/background-processing-and-performance.md`.

Labels: **[V]** verified (sources in the compatibility matrix), **[K]** re-verify, **[P]** proposal. Commands, option names and screens marked [P] are planned names and may change before release. Names taken from the canonical spec (tables, capabilities, constants, REST routes, error codes) are fixed.

## 1. Requirements checklist

Complete this list for **every** website (Hub and each Node) before installing.

| # | Check | Hub | Node | How to check |
|---|---|---|---|---|
| 1 | PHP 8.1 or newer (8.3+ recommended) | Required | Required | Tools → Site Health → Info → Server |
| 2 | PHP `sodium` extension (or WordPress `sodium_compat`) | Required | Required | Site Health → Info → Server; `php -m \| grep sodium` |
| 3 | WordPress 6.9 or newer | Required | Required | Dashboard → Updates |
| 4 | WooCommerce 10.8 or newer, active | Required | Required | Plugins |
| 5 | MySQL 8.0+ / MariaDB 10.6+, InnoDB | Required | Required | Site Health → Info → Database |
| 6 | HTTPS with a valid certificate | Required | Required | Browser; Site Health "HTTPS status" |
| 7 | Server-side runner `wp svmp worker` (cron loop every minute, or systemd daemon) | **Required** | Recommended | See [section 4](#4-runner-and-worker-setup) |
| 8 | WP-CLI available | **Required** | Optional (needed for the Node runner) | `wp --info` |
| 9 | `memory_limit` ≥ 256 MB (Hub ≥ 512 MB) | Required | Required | Site Health → Info → Server |
| 10 | `/wp-json/svmp/v1/*` reachable from the other side, not blocked by WAF / bot protection / basic auth | Required | Required | After install: `wp svmp doctor` [P] |
| 11 | Outbound HTTPS to the Hub (from nodes) and to every node (from the Hub) allowed | Required | Required | `wp svmp doctor` [P] |
| 12 | Server clock synchronised (NTP), within ±300 s | Required | Required | `date -u` on both servers |
| 13 | A backup of the site and database exists | Required | Required | Your backup tool |
| 14 | `SVMP_ENCRYPTION_KEY` defined in `wp-config.php` | **Required** [P] | Strongly recommended | [Section 3.1](#31-svmp_encryption_key) |
| 15 | Same base currency on all sites, if prices will be synced | — | Check | WooCommerce → Settings → General |

## 2. Installing the plugin

The same plugin is installed on every website; the role is chosen during setup (canonical spec §1).

### 2.1 Choose the Hub first

| Option | When to use | Notes |
|---|---|---|
| **Dedicated Hub** (a WordPress + WooCommerce install with no storefront) | **Recommended** for every network, mandatory in practice above ~5 nodes [P] | Isolates queue load from shoppers; can live on a small VPS or managed plan with real cron. WooCommerce must be active (canonical spec §2). Block the storefront (e.g. keep the store in "coming soon" mode or restrict front-end access), but keep `/wp-json/svmp/` public. |
| **Combined Hub + Node** (one of the stores) | Small networks (2–3 stores) with low order volume | Allowed and warned in the UI (canonical spec §2). Queue processing competes with checkout. The store also needs real cron. |

Hub hosting checklist: a server-side runner (`wp svmp worker`, section 4); PHP CLI and WP-CLI available; ≥ 512 MB memory; a stable egress IP (so nodes can allow-list it); backups of the database **including** `svmp_*` tables.

### 2.2 Install

1. Upload the plugin zip: Plugins → Add New → Upload Plugin, or `wp plugin install svmpforge-product-sync.zip --activate`.
2. WordPress refuses activation if WooCommerce is not active, because of the `Requires Plugins: woocommerce` header (WordPress 6.5+) [V].
3. On activation the plugin creates its tables with `dbDelta` and sets `svmp_db_version` (canonical spec §10), and adds its capabilities to administrator and shop_manager (canonical spec §9).
4. On Multisite, activate **per sub-site**. Network activation is refused (canonical spec §3).
5. Open **WooCommerce → Product Sync**. The setup screen asks for the role:
   - **Hub** (dedicated coordinator),
   - **Node** (store),
   - **Hub and Node** (combined; shows a warning).
6. Install on the Hub first, then on each node.

## 3. `wp-config.php` constants

Add constants **above** the line `/* That's all, stop editing! */`.

### 3.1 `SVMP_ENCRYPTION_KEY`

Encrypts the per-site shared secrets at rest with libsodium `sodium_crypto_secretbox` (canonical spec §9). Without it, the key is derived from `AUTH_KEY` + `SECURE_AUTH_SALT` and admins see a warning. Rotating WordPress salts (some security plugins do this with one click) then makes every stored secret undecryptable and every request fails with bad signatures. Define the constant on every site.

Format [P]: 32 random bytes, base64-encoded (44 characters).

Generate it on the server (never in a browser or online generator):

```bash
# With PHP CLI
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'

# With WP-CLI (uses libsodium's key generator)
wp eval 'echo base64_encode( sodium_crypto_secretbox_keygen() ), PHP_EOL;'

# With OpenSSL
openssl rand -base64 32
```

```php
define( 'SVMP_ENCRYPTION_KEY', 'paste-the-44-character-value-here' );
```

Rules:
- Use a **different** key on every site. The key never leaves the server and is never entered in the plugin UI.
- Store a copy in your password manager or secrets vault. Restoring a database backup without the matching key means the site must be re-paired.
- If you add the constant **after** pairing, the plugin re-encrypts stored secrets with the new key on the next admin load (it can still read them with the derived key) [P].
- To change the key later, use `wp svmp keys reencrypt --old-key=<value>` [P], or re-pair.

### 3.2 `SVMP_ALLOW_PRIVATE_HOSTS`

By default, outbound requests use `wp_safe_remote_get` and media fetches are blocked for private, loopback and link-local addresses (canonical spec §9). For a **lab or LAN** network only:

```php
define( 'SVMP_ALLOW_PRIVATE_HOSTS', true );
```

Never set this on production sites reachable from the internet. HTTPS remains required except for `localhost` with the development flag (canonical spec §6).

If your site uses `WP_HTTP_BLOCK_EXTERNAL`, add the Hub and node hosts to `WP_ACCESSIBLE_HOSTS` [K]:

```php
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_ACCESSIBLE_HOSTS', 'hub.example.com,store-a.example.com,store-b.example.com' );
```

### 3.3 `DISABLE_WP_CRON`

Set this **only after** a real cron job is in place (section 4). `DISABLE_WP_CRON` stops WP-Cron from running on page loads; `wp-cron.php` still runs when called directly [V].

```php
define( 'DISABLE_WP_CRON', true );
```

### 3.4 `WP_ENVIRONMENT_TYPE`

Set `staging` on staging copies and `production` on live sites. The plugin uses it as an extra clone-detection signal (compatibility matrix §7) [V for the function; P for our use].

```php
define( 'WP_ENVIRONMENT_TYPE', 'production' );
```

### 3.5 Memory

```php
define( 'WP_MEMORY_LIMIT', '256M' );      // Nodes
define( 'WP_MAX_MEMORY_LIMIT', '512M' );  // Admin and CLI
```

## 4. Runner and worker setup

Background work is queued in the plugin's own tables and triggered through Action Scheduler (groups `svmp`, `svmp-lane-*`) on both Hub and Nodes. Throughput comes from the plugin's worker command, **`wp svmp worker`**, which drains lanes, advances jobs, runs the watchdog and also executes due `svmp*` Action Scheduler actions, so one runner per site is enough (canonical §18.1). **The browser never drives processing**: closing the admin page does not stop anything.

| Site | Requirement | Why |
|---|---|---|
| Hub | **Required.** Cron loop mode or daemon mode | Without it, dispatch, jobs and the watchdog depend on traffic. A plain per-minute `wp action-scheduler run` cannot meet the realtime target PT-01. An `initial_sync` job of more than 1,000 products will not start without a runner check-in in the last 10 minutes. |
| Node | Recommended | Low latency for outbox pushes and heartbeats. Without it: best effort, and the Hub shows "Background runner may be missing". Deliveries **to** the Node still work (the Hub drives them). |

### 4.1 Option A: cron loop mode (shared hosting with cron, managed hosting)

Each run loops for about 55 seconds, then exits; the next minute starts the next run. `flock -n` prevents overlap.

```cron
# /etc/cron.d/svmp  (runs as the web user, every minute)
* * * * * www-data cd /var/www/hub && flock -n /tmp/svmp-worker.lock \
  wp svmp worker --max-runtime=55 --memory-limit=256M --quiet >/dev/null 2>&1
* * * * * www-data cd /var/www/hub && wp cron event run --due-now --quiet >/dev/null 2>&1
```

- The second line keeps other WordPress cron events (core and other plugins) running once `DISABLE_WP_CRON` is set.
- In a host control panel (cPanel and similar) use the same command with the full path to `wp` and the site directory; use a lock file path the account can write.
- Command flags are [P]; final names are fixed with the WP-CLI reference.

### 4.2 Option B: daemon mode under systemd (VPS / dedicated)

```ini
# /etc/systemd/system/svmp-worker.service
[Unit]
Description=Svmpforge Product Sync worker (hub.example.com)
After=network-online.target mysql.service

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/hub
ExecStart=/usr/local/bin/wp svmp worker --max-runtime=300 --memory-limit=256M
Restart=always
RestartSec=2
KillSignal=SIGTERM
TimeoutStopSec=40
# Optional: Nice=5 so storefront PHP-FPM workers win under load (combined Hub+Node only)

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now svmp-worker
journalctl -u svmp-worker -f          # watch it
```

- The worker exits after `--max-runtime` or at 80% of `--memory-limit`, and systemd restarts it; this also loads new plugin code after an upgrade.
- On `SIGTERM` it finishes in-flight requests (each ≤ 25 s), records results and releases its leases [P].
- Add a **safety net** cron line that does nothing while the daemon is healthy: `*/5 * * * * www-data cd /var/www/hub && flock -n /tmp/svmp-worker.lock wp svmp worker --max-runtime=55 --if-no-runner --quiet` [P flag name].
- Several workers may run (for example on two app servers): leases make this safe; `flock` only stops pile-ups on one host.

### 4.3 Option C: Nodes without WP-CLI

Nodes may call `wp-cron.php` from a system cron (still a web request, so `max_execution_time` and WAF rules apply):

```cron
* * * * * curl -fsS --max-time 55 "https://store-a.example.com/wp-cron.php?doing_wp_cron" >/dev/null 2>&1
```

This is **not** accepted for the Hub.

### 4.4 Managed hosts

| Host | What to do | Label |
|---|---|---|
| WP Engine | Enable **Alternate Cron** (User Portal → Utilities, or ask support); it checks due events every minute and sets `DISABLE_WP_CRON`. For the Hub, add the `wp svmp worker --max-runtime=55` command as a scheduled WP-CLI job if the plan allows it, otherwise host the Hub elsewhere. Not compatible with custom basic-auth protection. | [V-credible] / [P] |
| Kinsta | Server cron runs `wp-cron.php` every **15 minutes** by default; ask support for a 1-minute WP-CLI cron. A 15-minute cron is **not supported for the Hub**. | [V-credible] |
| SiteGround, others | Add the cron loop line in the host panel (Option A) or via SSH. No official SiteGround source was found for its exact behaviour. | [K] |

### 4.5 Verify the runner

- Product Sync → Overview shows **Runner: running (mode, host, last seen N s ago)**; the Hub stores the runner heartbeat `svmp_runner_seen` [P].
- `wp svmp status` prints the runner state and lane depths.
- Site Health "Product Sync: background runner" is critical on the Hub when no runner checked in for 3 minutes.
- WooCommerce → Status → Scheduled Actions (group `svmp`): nothing past due by more than a minute or two [K: UI path].

## 5. Connecting a website (wizard, relationships and initial sync job)

Required capability: `svmp_manage_connections` on both sides (canonical spec §9). The wizard lives on the Hub in **WooCommerce → Product Sync → Connected websites → Connect a website** (screen S07 / wizard S16, `docs/design/ui-concept.md`).

**Before you start:** the node has the plugin installed with role **Node** and passes `wp svmp doctor` locally.

### Step 1: Website and connection code

1. On the **node**, open WooCommerce → Product Sync → Connection, and click **Generate connection code**.
   - The code is 128-bit random, valid for **15 minutes**, and shown **once** (canonical spec §9).
   - Copy it now. If you leave the page, generate a new one.
2. On the **Hub**, in the wizard, enter the node's **site URL** (`https://store-a.example.com`) and paste the code. Optionally give it a display name.

### Step 2: Verify

The Hub calls the node's `POST /svmp/v1/node/pair` (canonical spec §9). The wizard shows each check with pass/fail:

| Check | On failure |
|---|---|
| HTTPS and certificate | Fix TLS (E1003) |
| REST route reachable, JSON response (not an HTML challenge page) | WAF/cache/basic auth: see troubleshooting (E2006, E1001) |
| Code valid and unexpired | Generate a new code |
| Plugin versions and event `schema` compatible | Upgrade the older side (E5003; see deployment doc) |
| Clock skew within ±300 s | Fix NTP (E2002) |
| WooCommerce version, currency, weight/dimension units, tax setting | Warnings only; review field ownership if they differ |
| Node can reach the Hub (signed `heartbeat` callback) | Allow egress / IP allow-list (E1003) |

On success both sides derive and store a 256-bit secret, which is never shown again (canonical spec §9). The Hub assigns the `site_id` (e.g. `site_04k2m9qa`) and records the node fingerprint (compatibility matrix §7).

### Step 3: Relationships (who sends what to whom)

Pairing connects the site; **relationships** decide traffic (canonical §15). A relationship is a directed pair `source → destination`; nothing flows along a pair without one. The wizard proposes relationships for the new site; you can also manage them later under **Product Sync → Relationships** (capability `svmp_manage_rules`).

| Setting | Values | Default | Notes |
|---|---|---|---|
| Source → destination | any paired site → any other | — | For "this store receives the main catalogue", create `main → new`. If the new store should also send its own products, add `new → main` as a second relationship. |
| Mode | `one_way` · `two_way` | `one_way` | Two-way lets the destination send back changes for the fields in **incoming fields** only (empty by default). |
| Incoming fields (two-way) | list of fields | none | Each one is a conflict surface; choose explicitly. |
| Local edit policy | Protect (synced fields read-only) · Allow and keep · Allow until next change | Protect (`protect_excluded_only`, D-29) | What happens when staff edit a synced field on the destination. Edits are never sent back in one-way mode. |
| Conflict policy | Source wins · Master wins · Latest wins · Manual | Source wins | Used only for incoming fields and stock sets. |
| Status | Draft · Active · Paused | Draft | Only **Active** relationships route. Paused queues deliveries without loss. |

Details, the "who can send to whom" tables and worked examples are in `docs/architecture/sync-modes-and-field-rules.md` §2–§3.

### Step 4: Rules for this destination and dry-run preview

Set the destination's rules (section 6.2): product types and filters, field exclusions, inventory model, price rules, images, categories/tags, attributes and variations. Then the Hub runs a **dry run** without writing anything:

- **Will link** — exact SKU (after `trim`) or GTIN match inside the same product type (canonical §4, §17.3 Link phase).
- **Needs review** — ambiguous or duplicate matches. Never auto-linked.
- **Will create** — products this site will receive.
- **Excluded** — matched an exclusion rule or an unsupported type (with the reason).
- **Blocked** — would fail validation now: missing tax class (E3104), missing shipping class (E3105), missing attributes (E3201). Fix these first.
- **Overwrite warning** — counts of existing destination values that the first sync will replace (linked products with differing included fields).

Export the preview as CSV. "Needs review" items are not synced until resolved.

### Step 5: Start the initial sync job

Set the relationship to **Active**, then **Start initial sync** (or `wp svmp job start --type=initial_sync --source=<site_id> --destination=<site_id>` [P]). The job is persistent and runs on the Hub runner (section 4); it continues when you close the browser.

- Phases: Discover → Link → Transfer fields → Transfer media → Catch-up → Verify (canonical §17.3). Fields never wait for images.
- Changes made on the source during the job flow as normal realtime updates and take priority; stale bulk items are skipped (`skipped_stale`), so nothing is lost or applied twice.
- Stock: for created and linked products the source's quantity sets the copy's baseline once; after that only sales deltas and stock sets travel (shared model).
- Schedule large jobs (> 10,000 products) for quiet hours, or set a quiet window for the destination (section 6.6): bulk pauses inside the window, realtime continues.
- A job with more than 1,000 products will not start if the Hub has no server runner.

### Managing jobs: start, pause, resume, cancel, restart

**Product Sync → Jobs** (Hub; `svmp_operate`) lists every job with state, phase, per-destination counters, rate and ETA. Progress comes from server counters, refreshed every 5 s while the tab is visible ("Updated N s ago from server").

| Action | UI | WP-CLI [P] | Effect |
|---|---|---|---|
| Start | Start initial sync / Resync / Reconcile / Apply to existing copies | `wp svmp job start --type=… [--filter=…]` | Creates a `queued` job; a dry-run preview is shown first |
| Pause | Pause | `wp svmp job pause <job_id>` | Workers stop taking new items; in-flight items finish; state `paused` (reason "admin") |
| Resume | Resume | `wp svmp job resume <job_id>` | Continues from the checkpoints |
| Cancel | Cancel (confirmation) | `wp svmp job cancel <job_id>` | Stops new work; in-flight items finish; copies already created stay and are listed in the job report |
| Restart | Restart | `wp svmp job restart <job_id>` | Resumes a `failed` or `cancelled` job from its checkpoints |
| Restart from scratch | Restart from scratch | `wp svmp job restart <job_id> --from-scratch` | Re-runs Discover; never duplicates products (identity is per GPID) |
| Inspect | Job detail | `wp svmp job list --state=active`, `wp svmp job show <job_id>` | Counters per destination, skip reasons, errors |

States: Queued · Running · Paused (with reason: admin, backpressure, maintenance window, circuit open) · Retrying · Completed · Completed with errors · Failed · Cancelled · Stalled (awaiting recovery). An ETA appears only after at least 5 minutes of samples and 1% progress, and only while the rate is stable; otherwise "Calculating…". Stalled jobs are handled in the troubleshooting guide §4.14.

When the job finishes, its Verify phase has already compared source and destination digests; open the job report for anything re-queued or still missing.

## 6. Configuring sync behaviour

All in **WooCommerce → Product Sync → Rules & exclusions** (screen S15). Capability `svmp_manage_rules`. Rules are versioned on the Hub (`svmp_rules`); every save is audited (canonical spec §9).

### 6.1 Rule levels and resolution order

Rules can be set at four levels; the most specific wins (canonical §16):

1. **Product** (product edit screen, bulk action) — label "Locked by product setting"
2. **Relationship override** (this source → this destination) — "Overridden for this destination"
3. **Destination defaults** (everything this store receives) — "Overridden for this destination"
4. **Network defaults** — "Inherited (global)"

At the same level an exclusion beats an inclusion. Per destination you can set: product types; filters (category, tag, brand, products/IDs, SKU pattern, status, stock status, price range, allow-listed meta); **field exclusions**; field mapping (meta keys, terms, tax and shipping classes); inventory model; price rules (sync or not, multiplier, rounding, currency guard); images (main, gallery, none); categories and tags (sync, map, none); attributes and variations (all, or only existing terms).

**Excluded means untouched:** an excluded field is omitted from what the destination receives; the destination never writes, clears or resets it (lists such as gallery, categories and upsells stay exactly as they are; each variation keeps its own value). The Rules screen only shows fields that apply to the selected product types. Field-by-field semantics: `sync-modes-and-field-rules.md` §5.

**Overwrite warnings:** saving a change that could overwrite destination data (re-including a field, changing mode, adding an incoming field, changing the local edit policy, inventory model or price rule) shows a confirmation with counts first. **Re-including a field never back-fills existing copies**: only later source changes flow. To align existing copies, run **Apply to existing copies** (a previewed `apply_rules` job).

Recommendations: exclude prices when base currencies differ (or use a price rule with the currency guard); keep SEO meta local; manage stock with the inventory model (§6.3), not field exclusions.

### 6.2 Exclusions

Rule builder: **IF** condition **THEN** don't sync / don't sync fields / keep as Draft **TO** websites.

Conditions include category, tag, product type, SKU pattern, stock status, product status. Per-product exclusion is also available on the product screen and as a bulk action ("Exclude from sync"), stored in `_svmp_exclude` (`all` or a list of `site_id`s) (canonical spec §4).

Recommended starter exclusions:
1. Product types not supported in v1 (bundle, composite, subscription, booking …) → don't sync (avoids E3103 failures).
2. Draft and private products → don't sync until published.
3. On WPML/Polylang sites: non-default-language products → don't sync (compatibility matrix §3.3).

Every rule shows an impact preview (number of products and destinations) before saving.

### 6.3 Inventory model

| Model | Behaviour | Use when |
|---|---|---|
| **Shared stock** (default) | Sales and refunds travel as +/− changes (`stock.adjusted`) and apply exactly once everywhere; manual edits travel as `stock.set` (canonical spec §5.3 rule 3) | All stores sell from the same physical stock |
| **Source-authoritative** | Only `stock.set`; copies are overwritten | One store (or an ERP on it) is the stock master |
| **Independent** | Stock not synced | Each store has its own warehouse |

The model can differ per destination (for example a marketplace store with its own warehouse set to Independent). Changing the model on a live network: pause the relationship, change, run a reconcile job for that destination, resume. The UI shows an overwrite warning with counts.

### 6.4 Deletion policy

| Policy | Effect on copies when a source product is deleted/trashed |
|---|---|
| **Move copies to Draft** (proposed default, D-23) | Hidden from shoppers, reversible |
| Trash copies | Recoverable for the WordPress trash period |
| Delete copies | Cannot be undone on destinations; order history keeps the product name |
| Ask | Delivery waits as `awaiting_approval` in the monitor |
| Do nothing | Copy stays and becomes unlinked |

### 6.5 Conflict policy

Set per relationship: `source_wins` (default), `master_wins`, `latest_wins`, `manual`; conflict window default 30 s (canonical spec §8). Conflicts can only happen on two-way **incoming fields** and on stock sets; one-way relationships cannot conflict. Under `source_wins`, if the source's edit is the older one, the conflict is held for review. Users with `svmp_resolve_conflicts` resolve them in the Conflicts view; the chosen value is applied by the source, which sends a new version to every copy.

### 6.6 Performance presets and operational settings

**Per destination: Connected websites → site → Performance** (`svmp_manage_connections`). Pick the preset that matches **that destination's** hosting; the Hub starts there and adapts automatically (canonical §18.4).

| Preset | Batch | Concurrency | Requests/min | Use for |
|---|---|---|---|---|
| Shared hosting | 10 | 1 | 30 | Shared plans, 30 s limits |
| Managed WordPress | 25 | 2 | 120 | WP Engine, Kinsta and similar |
| VPS / dedicated | 50 | 4 | 300 | Own server |
| Custom | set | set | set | Measured needs |

**How the automatic adjustment (AIMD) behaves:** after 5 healthy batches in a row (95th-percentile apply time under 4 s, no 429/503/timeouts) the Hub adds 5 items to the batch, then one parallel request, up to the preset maximum. On a 429, 503, timeout, an apply time over 10 s, or a destination reporting memory above 85% / a growing queue (`X-Svmp-Load` header), it **halves** batch size and concurrency at once and waits for any `Retry-After`. Live (realtime) updates always keep at least one slot, so a bulk job slows down before live updates do. This is expected behaviour, not an error; troubleshooting §4.15 explains how to read it.

Other per-destination settings:

| Setting | Default | Notes |
|---|---|---|
| Quiet / maintenance window | none | Bulk and reconcile paused inside the window; realtime continues |
| Max batch / max concurrency | preset | Upper bounds for AIMD |
| Requests per minute (`rpm_limit`) | preset (120) | Token bucket per destination |

**Network-wide** (Product Sync → Settings → Advanced; spec defaults):

| Setting | Default (canonical spec) |
|---|---|
| Global Hub outbound concurrency | 8 requests |
| Node apply-batch budget | 20 s, 75% of `memory_limit` (set on each Node) |
| Retry attempts | 8 (1–15), backoff 1…128 min, about 4 h 15 m |
| Circuit breaker | 5 failures / 10 min, probe every 2 min |
| Heartbeat | 60 s; offline after 3 min without contact **and** a failed probe |
| Job source timeout | 6 h (then the job is `failed`, resumable) |
| Watchdog | every minute; stalled after 3 min without progress |
| Reconciliation | Nightly; time configurable |
| Media max size | 10 MB |
| Retention | canonical spec §10 (inbox never below 30 days) |

## 7. Roles and capabilities

From canonical spec §9 (added on activation, filterable):

| Capability | Grants | Default holders |
|---|---|---|
| `svmp_view` | Dashboards and logs | administrator, shop_manager |
| `svmp_operate` | Retry, resync, pause, unlink; start/pause/resume/cancel jobs | administrator, shop_manager |
| `svmp_resolve_conflicts` | Conflict resolution | administrator, shop_manager |
| `svmp_manage_rules` | Rules, exclusions and relationships | administrator |
| `svmp_manage_connections` | Pairing, keys, disconnect, performance presets | administrator |
| `svmp_view_audit` | Audit log (contains IP addresses) | administrator |

- Grant to custom roles with a role editor plugin or WP-CLI: `wp cap add editor svmp_view` [K].
- Capabilities are checked on the site where the action is performed. Hub-level actions (rules, retries for all lanes) need the capability **on the Hub**.
- Recommended: give agency/support staff `svmp_view` + `svmp_operate` only; keep `svmp_manage_connections` to one or two administrators.
- Every action by these capabilities is recorded in the audit log (user, IP, before/after).

## 8. Notifications

Defined in canonical spec §13. Email via `wp_mail` to configured recipients (Product Sync → Settings → Notifications), plus optional signed outbound webhooks (Slack, Teams, generic). Events:

| Event | Notes |
|---|---|
| Site offline for more than 15 minutes; site recovered | Offline = no contact and a failed probe (canonical §7) |
| Needs-admin count increased | |
| Key revoked, or identity mismatch (E2003, E2008) | Lane held (reason auth) |
| Conflict created | |
| Reconciliation found drift above the threshold | |
| Daily digest | |
| Hub runner not running; job stalled [P] | Proposed addition; shown in the UI and Site Health in any case |

Throttled to one message per event type per site per hour; every notification is recorded in the audit log (category `notification`). Emails never include secrets, signatures or customer data.

## 9. Recommended settings by network size [P]

Starting points only; the documented envelope is about 2–25 stores and about 50k products per store until the performance targets PT-02…PT-06 are demonstrated (canonical §2, §20). Not yet tested.

| Setting | Small (2–3 stores, < 2 000 products) | Medium (4–10 stores, < 20 000 products) | Large (11–25 stores or > 20 000 products) |
|---|---|---|---|
| Hub | Combined allowed; dedicated preferred | Dedicated | Dedicated, VPS or high-tier managed plan |
| Runner | `wp svmp worker` cron loop on all sites | Cron loop or daemon on Hub; cron loop on nodes | Daemon (systemd) on Hub; cron loop or daemon on nodes |
| Destination presets | Match each store's hosting | Match each store's hosting | Match; consider quiet windows for bulk |
| Hub memory / PHP workers | 256 MB / 2 | 512 MB / 4 | 1 GB / 8+ |
| Object cache on Hub | Optional | Recommended (Redis) | Required |
| Global Hub concurrency | 8 (default) | 8 | 8–16, only after measuring Hub CPU (< 75%, PT-03) |
| Reconciliation | Nightly | Nightly, staggered per site | Nightly, staggered; full digest weekly |
| Retention | Defaults | Defaults | Events/attempts 14 days; metrics default |
| Initial sync jobs | Any time | Off-peak or with a quiet window | Off-peak, one destination at a time per source |

Above 25 stores or very high order volume, a WordPress Hub may not be the right coordinator (D-20). Treat as untested.

## 10. Post-install checklist

- [ ] `wp svmp doctor` passes on the Hub and every node.
- [ ] Runner shows "running" on the Hub (and on nodes with a runner).
- [ ] Every intended relationship exists and is Active; previews reviewed.
- [ ] Each destination has the right performance preset.
- [ ] Site Health shows no Product Sync critical issues.
- [ ] Heartbeats green for every site on the Connected websites screen.
- [ ] Test change: edit a test product's price on its source; it appears on destinations within the expected latency.
- [ ] Test sale: place a test order on a node; stock decreases on all sites exactly once.
- [ ] `SVMP_ENCRYPTION_KEY` stored in your vault for every site.
- [ ] Backups include the `svmp_*` tables (deployment doc §5).
- [ ] Notification recipients set.
