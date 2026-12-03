=== Svmpforge Product Sync for WooCommerce ===
Contributors: svmpforge
Tags: woocommerce, multi-store, product sync, stock sync, inventory
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.16.19
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keeps products, stock and media in step across several WooCommerce stores through one WordPress Hub.

== Description ==

Syncs WooCommerce products, variations, categories, attributes, images and shared stock from one store to others through a Hub. Connecting websites, syncing products, monitoring and rules all run from the Product Sync menu. WP-CLI is optional.

This plugin is not affiliated with or endorsed by WooCommerce or Automattic.

* Pair stores with a Hub using a one-time connection code created on the store. Keys are encrypted and later requests are signed. No WordPress login or application password is shared.
* Create, update, trash and delete products on one site and send that change to the others. A published product stays published. A draft stays a draft.
* Shared stock in both directions: a sale on any store reduces stock everywhere, without double counting.
* Delivery keeps going when a store is slow: retries, a circuit breaker, and nightly reconciliation.
* Per-store rules for excluded fields, images, categories, prices and stock.
* Local edits on a copy stay on that copy until you reset them to the source.
* Initial sync of an existing catalogue, with SKU linking and a dry run that changes nothing.
* On each store: sync status in the Products list, and on the product edit screen a log of which site pushed a change and which site received it, with Retry when it failed.

= Requirements =

* WordPress 6.9 or newer and WooCommerce 10.8 or newer. HPOS is supported.
* HTTPS on every site.
* The encryption key is created automatically and stored by WordPress. Nothing has to be added to wp-config.php.

A system cron entry is optional. While a Product Sync screen is open, work also moves without cron. For a busy network, run this every minute on the Hub and on each store:

`* * * * * cd /path/to/wordpress && flock -n /tmp/svmp-worker.lock wp svmp worker --max-runtime=55`

== External services ==

This plugin does not send data to Svmpforge or any other service run by the plugin author.

When an administrator connects another of their own WordPress sites, product catalogue data (names, descriptions, prices, stock, categories, attributes and images) is sent to that site over its WordPress REST API. Connecting uses a one-time connection code created by an administrator on the store. The Hub pastes that code. The sites then exchange signing keys. Neither site receives a WordPress login, application password, or other administrative credential for the other. After pairing, traffic is signed HTTPS requests for product data only. No customer, order or payment data is sent.

Before two sites are connected, either site can read the other's public address `/wp-json/svmp/v1/info`. The answer is only the site name, its address, whether it is a Hub or a store, whether it is already connected, and the plugin version. It does not include products, customers, orders, or any secret.

Alerts are optional. An administrator can save an email address. Email is sent with WordPress mail on that site, not through a service run by the plugin author.

An administrator can also save a Slack, Microsoft Teams, or other HTTPS webhook URL under Product Sync. Alerts contain the sync message (which store, which product, and the error). Nothing is sent until that address is saved.

* Slack incoming webhooks: [https://slack.com/](https://slack.com/). Terms of service: [https://slack.com/terms-of-service](https://slack.com/terms-of-service). Privacy policy: [https://slack.com/trust/privacy/privacy-policy](https://slack.com/trust/privacy/privacy-policy).
* Microsoft Teams incoming webhooks: [https://www.microsoft.com/microsoft-teams](https://www.microsoft.com/microsoft-teams). Services agreement: [https://www.microsoft.com/servicesagreement](https://www.microsoft.com/servicesagreement). Privacy statement: [https://privacy.microsoft.com/privacystatement](https://privacy.microsoft.com/privacystatement).

A custom webhook URL is chosen by the administrator. That service's own terms and privacy policy apply. This plugin does not choose the service.

The admin screens include htm 3.1.1 by Jason Miller, under the Apache License 2.0. The unminified file and its license are in `assets/admin/vendor/`.

== Installation ==

1. Install and activate WooCommerce and this plugin on the Hub and on every store.
2. On the store, open Product Sync and create a one-time connection code. On the Hub, open Product Sync -> Connect website, enter the store's address and the code, then click Connect. Repeat for every store.
3. Product Sync -> Sync Products: choose the source and destination stores, check the dry run, and start the sync. Later changes sync when you save a product.
4. Optional: add the worker cron line from the description so sync does not wait for an open admin screen.
5. Check with Tools -> Site Health, or `wp svmp doctor`, `wp svmp lanes list` and `wp svmp queue stats`.

Everything above also works from WP-CLI (`wp svmp role`, `wp svmp pair code`, `wp svmp sites add`, `wp svmp relationships`, `wp svmp jobs`).

== Frequently Asked Questions ==

= How do two websites connect? =

An administrator on the store creates a one-time connection code in Product Sync. An administrator on the Hub pastes the store's address and that code. The code works once and expires in 15 minutes. The sites then exchange signing keys. Neither site logs into the other, and neither site can install plugins, manage users, or change WordPress settings on the other.

= Does this plugin remotely administer my site? =

No. Each administrator acts only on their own site. After pairing, the other site can send and receive product catalogue data over signed HTTPS requests. It cannot install, activate, or remove plugins or themes, manage users, or change WordPress settings.

= Does uninstalling delete my data? =

No. Uninstalling keeps the sync history and settings, so a reinstall picks up where you left off. To remove all Product Sync data first, use Settings > Reset Product Sync. Products, images and categories are never deleted.

== Changelog ==

= 0.16.19 =
* PHP time limits raised for a sync run are restored afterwards. Database tables are confirmed after creation. Media downloads stay on the address that was checked.

= 0.16.18 =
* PHP time limits are raised only inside apply, export and worker runs, not on health checks or other signed routes.

= 0.16.17 =
* Tightened checks on the product edit screen and on database queries.

= 0.16.16 =
* Connecting two websites uses a one-time connection code created on each site's own admin. WordPress application passwords are no longer created or sent to the other site.

= 0.16.15 =
* Code review fixes from Plugin Check: database table names are escaped, a few placeholder lists are built inline, and the remaining checks are documented in the code. No change in behaviour.

= 0.16.14 =
* An unused connection password is deleted after 15 minutes. The approval page only returns to the website named in the connection, and the admin screens can be translated.

= 0.16.13 =
* Removed a Help link that pointed at a missing beta guide. The plugin description no longer calls connecting one click.

= 0.16.12 =
* The approval step opens as the same full connection dialog, and the finished connection stays inside that dialog instead of spilling over the page behind it.

= 0.16.11 =
* The approval on the other website uses the same connection progress (Website, Check, Approve, Connect) instead of a separate screen.

= 0.16.10 =
* Connecting no longer shows "No route was found" after this website is chosen as the Hub. That message was the store connection check, which does not exist on a Hub.

= 0.16.9 =
* The approval on the other website is the same connection progress: Approve and go back. A password is still created only after that click.

= 0.16.8 =
* When both websites are new, choosing the main one opens in a popup and the progress bar pauses, so that choice is not mistaken for a step still running.

= 0.16.7 =
* Setup only offers Connect website. Choosing a Hub or store by hand is no longer shown.

= 0.16.6 =
* Connecting a website no longer puts the other site's address in the link, so a host firewall can show the confirmation page instead of a 403.
* Connecting shows a progress bar and the current step, so the first connection does not look stuck while the websites check each other and exchange keys.

= 0.16.5 =
* Connecting a site asks the administrator to confirm before a one-time password is created. The return keeps the administrator logged in, and the password is removed from the address as soon as the screen loads. The Hub encryption key is stored by WordPress. Outbound requests use the WordPress HTTP API. The readme describes what is sent to connected sites and to optional Slack, Teams, or webhook addresses.

= 0.16.4 =
* Saving, creating or deleting a product updates the other websites straight away. Published stays published and draft stays draft. The product screen lists who pushed the change and who received it, with a retry when it fails.

= 0.16.3 =
* Connecting no longer stops on “Sorry, you are not allowed to access this page.” The approval returns you to Product Sync.

= 0.16.2 =
* Connecting a website uses the approval you already gave. WordPress’s Authorize Application screen is no longer shown.

= 0.16.1 =
* The Hub encryption key is created automatically. Connecting a website no longer asks anyone to edit wp-config.php.

= 0.16.0 =
* Clean release. The zip contains only the plugin files that run: the main file, uninstall, readme, src and assets.

= 0.15.0 =
* The plugin folder is the installable plugin. A store or the Hub can still be reached when its saved REST address is missing: the call uses the website URL plus wp-json/.

= 0.14.0-beta.6 =
* Jobs list: the Resume, Retry failed, Start again and Cancel links under a job work again (a JavaScript error made them do nothing).
* Sync wizard: starting a sync that was already scheduled for the quiet hours now starts it at once instead of leaving it waiting until the next night.
* Overview: the Pending, Processing, Needs admin, Temporary and Conflicts tiles and the activity feed's "View log" open the matching view instead of an unfiltered screen.
* Sync wizard: stores that cannot take part say why (Paused, Key revoked, Offline).
* Rules editors: after clearing the last override of a scope, later changes could not be saved (the empty field map was stored as a list). Fixed on the Hub and in the editors.
* Relationships & rules: saving while an "Apply rules" job already runs reports that the rules are saved instead of an error.
* Settings loads even when one store's rules cannot be read; Performance's runner badge distinguishes a server worker, WP-Cron and the open console.
* Background work no longer stops when one store's connection key cannot be read (SVMP-E2009 for that store only).
* Phones: the network map stacks, and the queue and reconciliation screens no longer scroll sideways.

= 0.14.0-beta.5 =
* Products with a GTIN, UPC, EAN or ISBN no longer fail with "The GTIN is already used by another product here".
* A product in the store's trash with the same SKU no longer fails the whole batch; an error from another plugin while one product saves fails only that product, with the plugin's message.
* Products the store already had (also products it reported as its own, or kept from before a reset) are linked by SKU instead of failing with "The SKU belongs to a product linked to another global ID".
* A missing shipping class leaves the copy without one and shows a warning, instead of failing it.
* Firewall, CDN and host pages (403, 406, 500) are retried and named in the error; a blocked product is isolated so the others go on. Password-protected stores and stores without Product Sync active wait instead of failing.
* LiteSpeed Cache and other page caches no longer serve old answers to the Hub's checks.
* About 5 times faster images (thumbnails are made in the background), no CPU spin while the Hub waits for stores, per-product speed measurement, a second request at a time when batches are full, and longer PHP time on stores where the host allows it.
* Waiting items go as soon as a store that was down answers again; a waiting variable product no longer blocks the rest; the Jobs list shows no empty red error box; the Failures badge counts only what needs you.

= 0.14.0-beta.4 =
* Reset everything: on the Hub (Settings) or a store (Website Connections), type RESET to disconnect every website and delete all Product Sync data, history and logs; the Hub resets its stores too. Products, images and categories stay and are linked again by SKU after connecting again. CLI: `wp svmp reset`.

= 0.14.0-beta.3 =
* Images from a website behind a CDN or image optimizer (Hostinger's CDN, for example) are copied: a picture served with other bytes than the file is kept when it is a complete image. A web page instead of the image, or a cut-off download, still fails, and the error says which.
* Products whose images are still coming count as synced; images are counted on their own (copied, still to copy, could not be copied).
* The watchdog no longer marks a job "Stalled" every minute while its items only wait for their next try; a real stall is written to the history once.
* The job page shows each batch within about two seconds and says when the next try is; the rate shows from the first minute, and errors that were fixed by a later try leave the list.
* When a store is updated, the Hub retries what waits there at once instead of after its back-off.

= 0.14.0-beta.2 =
* The Product Sync column, notice and product-page status on stores work for everyone with Product Sync access, also where WooCommerce's product permissions are customized (they relied on the WooCommerce "edit products" permission before).

= 0.14.0-beta.1 =
* The whole admin console rebuilt to the final designs, every screen with live data: Overview, Jobs, a five-step sync wizard with a dry run, job pages, Queue, Failures, Reconciliation, Products with a per-product page and live field comparison, Websites, Health, Relationships & rules, Performance and Settings (with named exclusion rules).
* On each store: a Product Sync column, filter, row actions and bulk actions in the WooCommerce Products list, and an attention notice when products need you.
* On the product edit screen: source-controlled fields are read-only with a lock (variations too), a Product Sync tab (source, global ID, applied version, Sync this product, Copies), a live status box with Resync now, and unlink.
* "Product Sync: connected" in the toolbar of every store.
* Fixed: the sync wizard could start two dry runs at once and briefly show an error when the Hub's own shop joined.

= 0.13.0-beta.1 =
* Sync products in a few clicks: Product Sync -> Sync Products, pick the website to copy from and the website to copy to, confirm, and watch a live progress bar until it says All done. Products the destination already has with the same SKU are updated, not duplicated, and later changes keep flowing automatically.
* The Hub's own shop can now send and receive products (two-website networks): choosing "this website" adds it to the sync in a one-time step.
* Work keeps moving while the Product Sync screens are open, even on hosts without a real cron.
* Overview: refreshes every 10 seconds, shows the next step until the first sync, and no longer counts disconnected websites.

= 0.12.3-beta.1 =
* On a store the Product Sync menu is a single item (no duplicate Dashboard / Website Connections entries pointing at the same screen), and the one-tab bar inside the page is gone.

= 0.12.2-beta.1 =
* Honest connection status: a connected website that stops answering shows "Not responding" with a plain explanation and a one-click Reconnect (the old dead entry is retired automatically when the site reconnects under a new identity).
* A store now opens straight on Website Connections - one screen, one button; duplicate Connect buttons removed.

= 0.12.1-beta.1 =
* Product Sync is now a dedicated top-level admin menu with Dashboard and Website Connections under it.

= 0.12.0-beta.1 =
* The connection wizard: a new WooCommerce -> Website Connections menu where connecting is one flow — enter the other website's address, approve there with that site's own admin login, and watch live steps run to Connected. Roles and the Hub's wp-config.php key line are handled automatically; the store needs no setup at all.
* The one-time approval is revoked right after the connection; the permanent keys still come from the cryptographic pairing handshake. The code flow and WP-CLI remain as fallbacks.
* Manage connected websites in the same place: status, test, and disconnect with a typed confirmation.

= 0.11.0-beta.1 =
* Guided setup and connection, entirely in the browser: pick Store or Hub from the new setup screen (the Hub card generates the wp-config.php key line in the browser, with copy and re-check), create the one-time connection code on the store, paste it on the Hub under Websites -> Connect website, and watch both sides confirm within seconds. WP-CLI is no longer needed to set up.
* The store screen shows the connection with test, disconnect and moved/copied-site actions; pairing completes from the open screen even where background tasks or loopback requests are unreliable.

= 0.10.0-beta.1 =
* Admin console under WooCommerce -> Product Sync: Overview with KPIs, activity and per-store health; jobs started and controlled from the browser with dry runs and live progress; queue and failures with retry/approve/cancel; conflicts and copies with one-click resolution and reset; website cards with lane control; relationship and rules editing with impact previews.
* Store side: a Sync column on the Products list, a Product Sync box on the edit screen, and read-only source-controlled fields on copies under the default policy.

= 0.9.0-beta.1 =
* Initial sync of existing catalogues as background jobs, linking products a store already has by SKU or GTIN instead of duplicating them; dry runs with counts.
* Resync, apply-rules and reconcile jobs; pause, resume, cancel and restart from checkpoints; stall detection and recovery.
* Server-side progress (percent, rate, ETA) through WP-CLI and the admin REST API, with ETag caching; a verify pass at the end of each job.

= 0.8.0-beta.1 =
* Per-store rules: field exclusions, image and category modes, price rules with a currency guard, inventory models, product filters and create status, at network, store and relationship level, with versions.
* Local edits on copies are recorded and never sent back; three edit policies; reset to source.
* Two-way fields: a copy's change goes through the source to every store, with conflict detection and four conflict policies.
* Deletion sync: copies follow the source's trash, restore and delete (default: trash with the source, delete 30 days after a permanent delete).
* Impact preview and confirmation for relationship changes.

= 0.7.0-beta.1 =
* First test release. Product, variation, media and shared-stock sync from a source store to destination stores through the Hub; delivery lanes with batching, adaptive capacity, retries, circuit breaker and watchdog; nightly reconciliation; email and webhook alerts; WP-CLI and admin REST for sites, relationships, lanes, the queue and notifications.

= 0.1.0-dev =
* Foundation: roles, schema, capabilities, encrypted key storage, pairing (X25519 with a one-time code), HMAC request and response signing, replay protection, clone detection, SSRF-guarded HTTP client, heartbeat, redacting logger, Site Health tests and WP-CLI commands.
