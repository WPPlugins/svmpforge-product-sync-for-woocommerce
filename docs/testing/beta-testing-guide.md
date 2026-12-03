# Beta testing guide (0.14.0-beta.5)

This guide walks through testing the first beta on your own sites. It takes about an hour.

> **Use test or staging sites only.** The beta changes products on the destination stores. Everything can be done in the browser (WP-CLI is optional). Keep a database backup of every site you use.

## 1. What you need

| Item | Requirement |
|---|---|
| Sites | At least **three** WordPress sites: one **Hub** (it holds no shop data you care about) and two **stores** (A = source, B = destination). A fourth store (C) lets you test fan-out. Do not make one site both Hub and store for this test. |
| Versions | WordPress 6.9+, WooCommerce 10.8+, PHP 8.1+ with the `sodium` extension. |
| Access | A file manager or FTP on the Hub (one line goes into wp-config.php). WP-CLI is optional since 0.11.0-beta.1 — setup and pairing run in the browser; the CLI remains handy for the worker and inspection. |
| Network | Each store must reach the Hub over HTTPS, and the Hub must reach each store. |
| Cron | A system cron line on every site keeps sync running without visitors (recommended); WordPress's own cron and the admin screens cover light testing. |

**Local testing over plain HTTP** (for example Local, DDEV or Docker on `http://*.test`): add these to `wp-config.php` on every site. They work only when `WP_ENVIRONMENT_TYPE` is `local`, so they cannot weaken a live site by mistake.

```php
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'SVMP_DEV_ALLOW_HTTP', true );       // allow http:// between your test sites
define( 'SVMP_ALLOW_PRIVATE_HOSTS', true );  // allow 127.0.0.1 / 192.168.x.x addresses
```

If your sites use ports other than 80, 443 or 8080, also copy `wp-content/plugins/svmpforge-product-sync/dev/local-http-mu-plugin.php` into `wp-content/mu-plugins/` and put your ports in it (WordPress blocks other ports by default). It also lets WordPress call local addresses, so **never** use it on a public site.

## 2. Install

1. Download `svmpforge-product-sync-0.14.0-beta.5.zip` from the GitHub release.
2. On **every** site: *Plugins → Add New → Upload Plugin*, upload the zip and activate it. WooCommerce must be active.
3. That's it — roles, keys and the pairing are handled by the connection flow in the next section.
   (Tools → Site Health shows the plugin's checks at any time; `wp svmp doctor` if you have WP-CLI.)

## 3. Connect the websites

On the site you want as the **main website (the Hub)**, open the **Product Sync** menu (on the Hub it has a Website Connections entry; a fresh site opens straight on connecting):

1. Click **Connect website**, enter a store's address (for example `https://store-a.example.com`)
   and click **Check website**.
2. If both sites are brand new, answer one question — *Which website is the main one?* → **This
   website** — and click **Continue**.
3. Click **Approve on …** — you are taken to the store's own login. Sign in with the **store's**
   admin account and click **Yes, I approve of this connection**. (Each site's password is only
   ever typed on that site itself.)
4. Back on the Hub, watch the steps finish: *1. Website → 2. Check → 3. Approve → 4. Connect* →
   **… is connected**. The store configures itself — nothing to do there.

Repeat for stores B and C. The same wizard also works from a store (enter the Hub's address).

Where the approval flow is unavailable (plain-http production sites, hardened installs), the
wizard offers **Connect with a code** — the 0.11 code flow — and WP-CLI still works too
(`wp svmp pair code` on the store, `wp svmp sites add <store-url> --code=…` on the Hub).

The **Websites** screen (*Website Connections* in the menu) now shows every store as **Online**,
with Test, Logs, Settings and Disconnect. Note the `site_id` values (`wp svmp sites list` shows them
too).


## 4. Sync products

On the Hub: **Product Sync → Sync Products** opens the five-step wizard:

1. **Stores** — the source store (whose products are the originals) and the destination stores.
2. **Direction & mode** — one-way, or two-way with the fields a destination may send back, and
   what happens to local edits.
3. **Products** — types, exclusion conditions, product IDs to leave out, drafts; the counts are
   live from the source.
4. **Fields** — which fields each destination receives.
5. **Review & start** — a dry run on the Hub shows, per destination, what would be created, linked
   by SKU and updated (and asks you to confirm overwriting existing products). Nothing is written
   to any store until you click **Start background job**.

**View progress** opens the job page with a live progress bar until **Completed**. Keep the page
open on hosts without a real cron — it keeps the work moving. Choosing *this website* adds the Hub's
own shop to the network the first time (a few seconds). Your choices are saved as a draft, so you
can leave the wizard and come back.

After the first sync, later changes on the source website are sent automatically.

## 4a. Say what goes where (advanced)

The Hub sends a store's products only along an **active relationship**. To send store A's products to B (and C):

```bash
wp svmp relationships create --source=<site_id_A> --to=<site_id_B>
wp svmp relationships set <rel_id> --status=active
wp svmp relationships list
```

## 5. Run the worker

Add this to system cron on the **Hub and every store**:

```
* * * * * cd /path/to/wordpress && flock -n /tmp/svmp-worker.lock wp svmp worker --max-runtime=55
```

While testing interactively you can instead run `wp svmp worker --once` on store A (sends its changes), then on the Hub (delivers them).

## 6. Test cases

> **Existing products:** a product syncs on its own once it is created or saved after the relationship is active. To copy a catalogue that already exists, run an initial sync job (test cases 23–28).

Tick each row as you go. "Run the worker" means waiting a minute with cron, or running `wp svmp worker --once` on A, then on the Hub.

| # | Do this | Expect |
|---|---|---|
| 1 | On A, create a simple product with SKU, price, a category, a featured image and managed stock 10. Publish it. Run the worker. | On B a **draft** copy appears with the same name, SKU, price and category, the image downloaded into B's media library, and stock 10. |
| 2 | On A, change the regular price and the description. Run the worker. | B shows the new price and description. Other fields on B are untouched. |
| 3 | On B, edit the copy's short description (a field A did not change). Then change the price on A again and run the worker. | B gets the new price and **keeps** its own short description. |
| 4 | Place an order on A for 2 of the product (or reduce stock in the admin). Run the worker. | B's stock goes 10 → 8. |
| 5 | Place an order on B for 1. Run the worker on B, then the Hub. | A's stock goes to 7, and B stays at 7 (shared stock, no double count). |
| 6 | On A, create a variable product with two variations (for example size S and M, each with its own price and stock). Run the worker twice. | B gets the parent and both variations with their prices, attributes and stock. |
| 7 | Change 30 products on A at once (bulk edit the price). Run the worker. | All 30 arrive on B. `wp svmp lanes list` on the Hub shows the lane; `wp svmp queue stats` ends with nothing pending. |
| 8 | Take B offline (stop it, or block it with a maintenance plugin). Change a price and sell one item on A. Run the Hub worker a few times. | The Hub keeps the changes waiting (`wp svmp queue list --site=<B>` shows `retry_scheduled`). A and C (if used) carry on normally. |
| 9 | Bring B back. Wait a few minutes (or run `wp svmp retry --status=retry_scheduled --site=<B> --yes`, then the worker). | B catches up: latest price, correct stock, no duplicate stock changes. |
| 10 | On B, change a copy's stock directly in the database or with a plugin that bypasses WooCommerce hooks. On the Hub run `wp svmp reconcile --site=<B>`, then the worker. | The report shows `stock_fixed 1`, and B's stock matches A again. |
| 11 | On the Hub, add an email alert channel through the REST API (see §8), then take B offline for more than 15 minutes. | One "offline" email, then one "back online" email when B returns. |
| 12 | On the Hub, run `wp svmp sites disconnect <B> --yes`. Change a product on A. | Nothing more is sent to B. Reconnecting B (new code, `wp svmp sites add … --re-adopt` with `wp svmp pair code --allow-re-adopt` on B) resumes sync. |

### Rules, local edits, two-way and deletions (new in 0.8.0-beta.1)

`<rel>` is the relationship ID from `wp svmp relationships list`, `<B>` is store B's site ID, and `<gpid>` is a product's global ID (`wp svmp copies list`, or `_svmp_gpid` in the product's custom fields).

| # | Do this | Expect |
|---|---|---|
| 13 | On the Hub: `wp svmp rules set --site=<B> --definition='{"exclude":["description"]}'`. Edit the description on B's copy, then change the description and price on A. Run the worker. | B gets the new price and keeps **its own** description. |
| 14 | On the Hub: `wp svmp rules set --relationship=<rel> --definition='{"fields":{"regular_price":{"price_rule":{"multiplier":"1.10","rounding":"0.99","currency_guard":false}}}}'`. Change the price on A to 20.00. Run the worker. | B's price is 22.99. Reset with `wp svmp rules set --relationship=<rel> --definition='{}'`. |
| 15 | On B, rename a copy (the name is synced and controlled by A). Run the worker on B. On the Hub run `wp svmp reconcile --site=<B>` and `wp svmp copies list`. | Nothing is sent from B. The copy shows `drift` with `name`. When A next changes the name, B takes A's name and the drift clears. |
| 16 | `wp svmp relationships set <rel> --local-edit-policy=allow_and_keep`. On B, change a copy's description, then change it twice on A. | B keeps its text (`modified`). `wp svmp copies reset <gpid> --site=<B>` then the worker restores A's text. |
| 17 | `wp svmp relationships set <rel> --mode=two_way --incoming-fields=regular_price` (confirm with `y`). On B, change a copy's regular price. Run the worker on B, the Hub, A, then the Hub. | A gets B's price. A sends the new version to every store, B takes it as a no-op, and nothing else follows. |
| 18 | With 17's setup, change the **same** price on A and, within 30 s, on B (before B received A's change). Run the workers. | `wp svmp conflicts list` shows the conflict. With `source_wins`, A's later edit wins, or B's later edit is `open` for review: `wp svmp conflicts resolve <cfl_id> --choice=copy` sends B's value to A. |
| 19 | On B, change a field that is **not** incoming (for example the name) while in two-way mode. | Not sent to A; the copy shows Drift. |
| 20 | Move a product to the Trash on A. Run the worker. Then restore it. | B's copy goes to the Trash, then comes back with its status. |
| 21 | Delete a product permanently on A (after trashing it). | B's copy goes to the Trash and is deleted 30 days later (`wp action-scheduler list --hook=svmp_purge_copy` on B). |
| 22 | `wp svmp rules set --site=<B> --definition='{"deletion_policy":"ask"}'`. Trash a product on A and run the worker. | The delivery waits (`wp svmp queue list --status=awaiting_approval`). `wp svmp approve <delivery_id>` and the worker trash it on B. |

Put the relationship back to one-way when done: `wp svmp relationships set <rel> --mode=one_way --yes`.

### Initial sync jobs (new in 0.9.0-beta.1)

`<A>` and `<B>` are site IDs from `wp svmp sites list`. The worker must run on the Hub (cron, §5): jobs only move when it does.

| # | Do this | Expect |
|---|---|---|
| 23 | Create 20 products on A **before** creating the relationship A → B (or on a store with an existing catalogue). On B, create one product with the same SKU as one of A's. Then create and activate the relationship. | Nothing is copied yet: existing products only sync with a job. |
| 24 | On the Hub: `wp svmp jobs start initial_sync --source=<A> --to=<B> --dry-run`, run the worker, then `wp svmp jobs get <job_id>`. | `dry run: would create 19, link 1, …`. Nothing changed on B. |
| 25 | `wp svmp jobs run <dry_run_job_id>`, then `wp svmp jobs progress <new_job_id> --watch`. | Percent climbs to 100 %; state `completed`. B has 20 products: 19 new drafts and B's own product **linked** (same post, now updated from A; not duplicated). `wp svmp jobs get` shows `linked 1` and a `verify` line with `behind 0, missing 0`. |
| 26 | Start another initial sync (or a `resync`) for a larger catalogue and run `wp svmp jobs pause <job_id>` mid-way, then `resume`. | While paused, the counts stop moving; after resume the job finishes. Nothing is sent twice. |
| 27 | During a job, stop the worker (comment out the cron line) for 5 minutes, then bring it back. | Nothing is lost. When the worker is back, the job may first show `stalled` (no progress for 3 minutes) and then continues from its last checkpoint: no product is sent twice and the job completes. |
| 28 | Include a field again in B's rules (for example remove `description` from `exclude`), then `wp svmp jobs start apply_rules --source=<A> --to=<B>`. | Existing copies on B get the field; no new products are created. |

### 6a. The admin console (new in 0.10.0-beta.1)

Open **Product Sync** (its own menu in the admin sidebar) on the Hub (any user with the view capability; administrators have everything).

| # | Do this | Expect |
|---|---|---|
| 29 | Open the console after running a few earlier test cases. | The Overview shows your stores online, the day's activity, a live feed, and KPIs that match `wp svmp queue stats`. |
| 30 | Jobs → **New sync job**: pick a source and destination, keep "Dry run first", start it. Wait for the worker. | You land on the job's page; it completes with "What this job would do" counts and writes nothing. **Run this job** starts the real one; progress climbs to 100 % while the page updates itself every 5 s. |
| 31 | Stop store B (as in case 8), change a product on A, open **Websites** and the **Overview**. | B's card turns offline with its backlog; the Overview shows the red outage notice naming B and the held count. Bring B back: both recover on their own. |
| 32 | Make a delivery fail permanently (for example delete B's copy, then change that product on A) and open **Failures**. | The delivery sits under "Needs admin" with its `SVMP-E` code; **Retry** re-queues it. |
| 33 | Relationships & rules → open your relationship → change the local edit policy → **Preview & save**. | A confirmation summarises the impact before anything is saved; the change is audited and the editor reloads with the new value. |
| 34 | In the same editor, put `{"exclude":["description"]}` into the rules, **Validate**, then **Preview & save**. | "Saved as version n"; the effective table below now shows description → No, decided by relationship. Reset with `{}`. |
| 35 | On B, edit a copy's description (test 16), then on the Hub open **Products → Copies with local edits**. | The copy is listed with its fields; **Reset to source** queues the repair and the row clears after the worker runs. |
| 36 | Cause a conflict (test 18) and open **Products → Conflicts**. | Both values are shown side by side; **Keep source**, **Keep store** or **Dismiss** resolves it. |
| 37 | On store B, open its **Products list** and a copy's edit screen. | The list shows the Sync column; on the copy, source-controlled fields are read-only with a notice naming the source (default policy), and the Product Sync box shows role, version and policy. |

### Guided setup & pairing (new in 0.11.0-beta.1)

All on fresh sites (or after disconnecting), without WP-CLI:

| # | Do this | Expect |
|---|---|---|
| 38 | On an unconfigured site open Product Sync. | A setup screen with a **Store** and a **Hub** card; no CLI steps required. |
| 39 | On the Hub card (no key in wp-config.php yet) copy the generated `define` line into `wp-config.php`, click *check again*, then *Make this site the Hub*. | The key is detected, the role is set, and the console switches to the Hub navigation (Websites, Relationships…). Without the key the Hub button does not appear and checking again explains the line was not found. |
| 40 | On the store: *Create connection code*; on the Hub: Websites → *Connect website*, paste address + code. | The Hub shows *“…accepted the code… waiting to confirm”*, then *“Connected”* within a few seconds, while the store page flips to *“Connected!”* on its own — no `wp svmp worker` needed. The store appears as **active** under Websites. |
| 41 | Type a wrong or expired code on the Hub's Connect website form. | A clear error (the store refused the code / no valid code), nothing is created, and a fresh code works afterwards. |
| 42 | On a connected store open the Product Sync screen. | Connection facts (Hub, paired time, key), a working *Test connection* button (latency in ms), and *Disconnect* with a confirmation. |

### The connection wizard (new in 0.12.0-beta.1)

| # | Do this | Expect |
|---|---|---|
| 43 | On a fresh Hub open Product Sync → Website Connections → *Connect website*, enter a fresh store's address, pick *This website* as the main one. | The wizard prepares the Hub by itself (role; the wp-config.php key line is written automatically when the file is writable), then shows *Approve on …*. |
| 44 | Click *Approve on …*, sign in on the store, approve. | You come straight back; the steps *Create the secure connection* → *Connected* finish within seconds; the store appears as **Active** in Website Connections; the store's own console shows *Connected* without any setup there. |
| 45 | Run the wizard with a wrong address, an address without the plugin, and a site that is already connected. | Each stops at the right step with a plain-language message (check the address / install the plugin there / already connected) and nothing half-connects. |
| 46 | Approve on the store with a non-administrator account. | The wizard fails with *“…did not give enough access. Log in there as an administrator…”*; approving again as an admin works. |
| 47 | After connecting, check the store's Users → Profile → Application Passwords for the approving account. | The *Product Sync (…)* entry is gone — the one-time approval is revoked right after the connection; the permanent sync keys come from the pairing handshake instead. |

### Sync products (new in 0.13.0-beta.1)

| # | Do this | Expect |
|---|---|---|
| 48 | Product Sync → Sync Products on a two-website network. | The wizard opens on *Stores* (since 0.14.0-beta.1 the five-step wizard replaces the one-form flow). |
| 49 | Choose this website as the source and go through to *Review & start*, then *Start background job*. | The Hub's own shop joins (one-time), the dry run lists what will happen, and the job page climbs to 100 % / *Completed*; the products exist on the other website. |
| 50 | Run the wizard again for the same pair while the first sync runs. | *This sync is already running* with a link to it, instead of a second job. |
| 51 | Close the tab mid-sync, come back later. | Progress continued (with cron) or continues as soon as the page is open again (without cron). |
| 52 | Overview before and after the first sync. | Before: a "Next step: sync your products" card; after: products and copies counted, activity filled in, refreshed every 10 s. |

### The rebuilt console and the store screens (new in 0.14.0-beta.1)

| # | Do this | Expect |
|---|---|---|
| 53 | Open every tab of the Hub console: Overview, Jobs, Queue, Failures, Reconciliation, Products, Websites, Health, Relationships & rules, Performance, Settings. | Each screen looks like its design mockup and shows your real stores, products and jobs; nothing shows sample data. |
| 54 | Products → open a product → *Field comparison*. | Each store's value is read live; differences are explained (modified here, mapped, price rule, behind…). |
| 55 | Settings → add an exclusion (for example *SKU matches OUT-\**) and save. | The line under it counts the matching products; matching products stop syncing and show as *Excluded* with the rule's name. |
| 56 | On a store: *Products* (WooCommerce). | A **Product Sync** column shows *Received · in sync* / *Primary · sent to N stores* and a detail line; the toolbar shows *● Product Sync: connected*. The *All sync statuses* filter narrows the list. |
| 57 | Select products → *Product Sync: Don't sync* → Apply; then *Sync again*. | A notice confirms; received copies are skipped (they follow their source). |
| 58 | Make a delivery to the store fail (for example stop the store briefly with a pending change), then open its Products list. | The yellow notice *N products on this store need attention* appears with *View in Product Sync*; the product's chip says *update retrying* / *update failed*. |
| 59 | Edit a received product. | The notice *This product is received from …* names the fields you can edit and links to the source; source-controlled fields are read-only with a lock, also inside each variation. The *Product Sync* tab shows source, global ID and applied version; the sidebar box shows the live status. |
| 60 | On that product: *Resync now*. | *Queued…*, then the box turns *In sync* by itself within a minute. |
| 61 | On a product created on the store: *Product Sync* tab → *Only to selected stores*, untick one store, Update. | After saving, the choice is kept; that store stops receiving the product (its existing copy is kept). Switching back to *To all eligible stores* restores it. |
| 62 | On a received product: *Stop updates and keep this product (unlink)*. | You must type the product name; afterwards the product is *Unlinked* and source changes no longer reach it. |

### Images, progress and retries (new in 0.14.0-beta.3)

| # | Do this | Expect |
|---|---|---|
| 63 | Sync products with images from a website behind a CDN or an image optimizer (Hostinger's CDN, LiteSpeed image optimization, Smush…). | The images arrive on the other website. No *"does not match its checksum"* errors. |
| 64 | Watch the job page while it runs. | *Synced* climbs batch by batch within about two seconds of each batch; products count as synced as soon as their data is on the store, and *Images: N of M copied* follows in the Media phase and the Overall progress card. |
| 65 | Make images fail on purpose (for example block the receiving server in the source's firewall or bot protection) and run a sync. | Products still count as synced; the error says *"The source website sent a web page instead of the image…"*; the page shows *Waiting to try again at …*; the job history gets no *Stalled* line while it only waits. When the retries are used up, the job ends *Completed with errors* naming the number of images that could not be copied. |

### Reset everything (new in 0.14.0-beta.4)

| # | Do this | Expect |
|---|---|---|
| 66 | On the Hub: *Product Sync → Settings*, scroll to **Reset Product Sync**, click **Reset everything…**. | The dialog names every connected website it will reset and says products stay; **Reset everything** stays disabled until you type `RESET`. |
| 67 | Type `RESET` and confirm. | The result lists each website as *disconnected and reset*; **Start again** opens *Set up Product Sync* with the note *Product Sync was reset…*. Every connected store also shows *Set up Product Sync* with *…was reset by your Hub*. Jobs, queue, failures and logs are empty everywhere; all products are still there. |
| 68 | Connect the websites again and run **Sync products**. | The products already on the stores are linked by SKU (*N linked by SKU*), not created twice. |
| 69 | On a store: *Website Connections* → **Reset everything…** → `RESET`. | The store is reset and the Hub no longer lists it (it says the Hub removed it); the Hub's other stores keep syncing. |

### Shared hosting and speed (new in 0.14.0-beta.5)

Update **every** site first. These cases come from real syncs between two shared-hosting sites (LiteSpeed web server and LiteSpeed Cache).

| # | Do this | Expect |
|---|---|---|
| 70 | Sync products that have a GTIN, UPC, EAN or ISBN (*Inventory → GTIN, UPC, EAN or ISBN*). | They arrive with the number. No *"The GTIN is already used by another product here"* (E3003) unless another product on the store really has it. |
| 71 | On the store, move a product with SKU `X` to the trash; then sync a source product with SKU `X`. | The product is created on the store; the trashed one stays in the trash. The other products of the same sync are not affected. |
| 72 | On the store, edit and save a product that has the same SKU as a source product (so the store reports it as its own); then run **Sync products**. | The store's product is linked by SKU (*N linked by SKU*), not failed with *"The SKU belongs to a product linked to another global ID"* (E3002), and the source's data replaces its fields. |
| 73 | Give a source product a shipping class the store does not have, and sync it. | The copy is created without a shipping class; the delivery shows a warning, not a failure. |
| 74 | With LiteSpeed Cache active on the store (*Cache REST API* on, the default): on the Hub, **Websites → Test connection** several times; pause and resume the store. | Every test passes; the store resumes. No *"The answer was not signed"* errors. |
| 75 | Sync about 10 products with 3 large photos each. | The sync finishes much faster than in 0.14.0-beta.4. The smaller image sizes appear on the store within a minute or two (*Media → Library*, or the shop page's thumbnails). |
| 76 | Password-protect the store for a few minutes (the host's directory password protection, or a basic-auth plugin), change a source product, then remove the protection. | The change is not failed: it waits with *"The store's website asks for a password before Product Sync can answer…"*, and it arrives by itself within about 2 minutes after the protection is removed. |
| 77 | Leave a job page open in a browser tab for a long time (or overnight). | No empty red error box; the page keeps working and stops asking the server while the tab is hidden. The red number on **Failures** counts only items that need you. |

## 7. Useful commands

| Command | Where | What it shows |
|---|---|---|
| `wp svmp status` | any | Role, site ID, schema version, runner state |
| `wp svmp doctor` | any | Configuration problems |
| `wp svmp sites list` | Hub | Connected stores and their status |
| `wp svmp lanes list` | Hub | Per-store capacity, backlog, back-off and circuit state |
| `wp svmp queue stats` / `wp svmp queue list --status=needs_admin` | Hub | What is waiting or failed |
| `wp svmp retry <delivery_id>` / `wp svmp retry --status=needs_admin --yes` | Hub | Send failed changes again |
| `wp svmp events` / `wp svmp state <gpid>` | Hub | Recent events and the Hub's copy of one product |
| `wp svmp reconcile --site=<id> --report-only` | Hub | Compare a store with the Hub without changing anything |
| `wp svmp queue stats` | store | The store's outbox (changes waiting to be sent) |
| `wp svmp rules get [--site=<id>\|--relationship=<rel>]` / `wp svmp rules effective <rel>` | Hub | Rules in force and what each field does |
| `wp svmp relationships preview <rel> --mode=two_way …` | Hub | What a change would do, with counts |
| `wp svmp copies list` | Hub, store | Copies with drift or kept local edits |
| `wp svmp conflicts list --status=open` | Hub | Two-way conflicts waiting for a decision |
| `wp svmp jobs list` / `wp svmp jobs get <job_id>` / `wp svmp jobs progress <job_id> --watch` | Hub | Jobs, their counts per store and progress |

Logs: *WooCommerce → Status → Logs* is not used. The plugin writes to its own table; `wp db query "SELECT logged_at, level, message, code FROM wp_svmp_node_log ORDER BY id DESC LIMIT 30"` shows the latest entries (adjust the table prefix).

## 8. Alerts (optional)

Alert channels are set through the Hub's REST API (the admin screen comes later). As an administrator, from the browser console on any Hub admin page:

```js
wp.apiFetch( { path: '/svmp/v1/admin/notification-channels', method: 'POST', data: {
  type: 'email', name: 'Ops', min_severity: 'info',
  config: { recipients: [ 'you@example.com' ] }
} } ).then( console.log );
```

## 9. Reporting a problem

Please open a GitHub issue with:

- the test case number and what you saw;
- `wp svmp status` from the Hub and the stores involved;
- `wp svmp queue list --status=needs_admin --format=json` from the Hub, if anything failed;
- the last 30 log rows (§7).

**Never paste** `wp-config.php`, connection codes or anything starting with `SVMP-`, or keys.

## 10. Known limitations of this beta

- Pairing still runs over WP-CLI; the console covers monitoring, jobs, failures, relationships, rules, conflicts and copies. Reconciliation, performance, settings, notifications and logs screens come later.
- Initial sync is tested at small catalogue sizes so far; large-catalogue measurements come next.
- Unclear SKU matches are listed in `wp svmp jobs get` but there is no review screen to resolve them yet.
- Synced fields are not read-only on the copy's edit screen yet; edits there are recorded as drift and handled by the edit policy.
- Two-way fields are limited to simple values (prices, dates, SKU, descriptions and the like); categories, images, attributes and stock status cannot come back. Prices cannot come back under a price rule.
- Conflicts are detected for two-way fields only, not for `stock.set`.
- Product status is synced only when a rule opts in; new copies start as drafts.
