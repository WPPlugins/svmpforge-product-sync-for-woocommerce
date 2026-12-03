# UI/UX Specification: Product Sync admin

- **Version:** 1.0-draft
- **Date:** 2026-10-16
- **Status:** Proposed, awaiting owner review. Nothing here is approved.
- **Source of truth:** [`../architecture/canonical-spec.md`](../architecture/canonical-spec.md) v1.2. Where this document and the canonical spec disagree, the canonical spec wins and this document must be corrected.
- **Mockups:** Round 3, 15 artboards in `docs/design/mockups/*.dc.html` with the shared stylesheet `svmp-wp.css` and the board layout `canvas.json`.
- **Overview and open decisions:** [`ui-concept.md`](ui-concept.md)

This document specifies every admin screen of the plugin: what it is for, who may use it, how it is laid out, which WordPress / WooCommerce components build it, every state it can be in, and how to test that it is done. It is a specification for building, not plugin source code.

## Contents

1. [Design principles](#1-design-principles)
2. [Information architecture and navigation](#2-information-architecture-and-navigation)
3. [Screen inventory](#3-screen-inventory)
4. [Cross-screen behaviour](#4-cross-screen-behaviour) (states, permissions, polling, responsive, URLs)
5. [Hub screens](#5-hub-screens)
6. [Store-side native touchpoints](#6-store-side-native-touchpoints)
7. [Node-local (store) screens](#7-node-local-store-screens)
8. [Design system](#8-design-system)
9. [Copy and tone](#9-copy-and-tone)
10. [Internationalisation and RTL](#10-internationalisation-and-rtl)
11. [WCAG 2.2 AA checklist](#11-wcag-22-aa-checklist)
12. [Known deviations in the Round 3 mockups](#12-known-deviations-in-the-round-3-mockups)
13. [Gaps in api-specification.md found while writing this](#13-gaps-in-api-specificationmd-found-while-writing-this)

---

## 1. Design principles

| # | Principle | What it means in practice |
|---|---|---|
| P1 | **Native to WordPress and WooCommerce** | The plugin looks like part of WooCommerce, not like a separate SaaS product inside it. It uses the WordPress admin chrome, the WooCommerce admin header (`wc_admin_register_page()`), `@wordpress/components`, WordPress list-table conventions, WordPress notices, the admin colour scheme (`--wp-admin-theme-color`), the system font stack and WooCommerce order-status pill colours. No custom sidebar, no custom font, no custom dark theme. |
| P2 | **Enterprise clarity** | Dense but calm. Every number links to the list behind it. Every list can be filtered, searched, sorted, paged and exported. Counts are exact, from the server, and labelled with what they count and over what period. |
| P3 | **Never colour-only status** | Every status is shown as a pill with a **glyph and a text label**. Charts have legends, tooltips and a table alternative. A screen printed in greyscale must still be fully understandable. |
| P4 | **Server truth for progress** | Progress, counts, ETAs and states come only from persisted server counters (canonical §17.1, §19). The browser never simulates progress, never interpolates, and never drives processing (§18.1). Every live view shows "Updated N s ago from the server" and says that work continues after the browser is closed. |
| P5 | **Safe by default** | Nothing that changes stores happens without a preview of its impact in counts. Overwrites are listed per destination: what will be overwritten and what will be kept. Irreversible actions need the name typed to confirm. Excluded never means cleared (§16). |
| P6 | **Explain, then offer the fix** | Every error says what happened, why, and what to do, with a button that goes straight to the fix (for example "Reconnect website"). Temporary failures say "No action needed yet" and when the next retry is. |
| P7 | **One vocabulary** | The same thing has the same name on every screen (see the glossary in §9.2). "Job" means a background job (§17), never a single delivery. "Failed" is only the umbrella count `retry_scheduled` + `needs_admin` (§6.1). |
| P8 | **Least privilege is visible** | Users see only the actions their capability allows (§9.6). A read-only user sees a clear note instead of disabled controls with no explanation. |

---

## 2. Information architecture and navigation

### 2.1 Where the plugin lives

| Surface | Location | Technology |
|---|---|---|
| Hub console | **WooCommerce → Product Sync**, registered with `wc_admin_register_page()` [V] so it gets the WooCommerce admin header and breadcrumbs | React (`@wordpress/scripts`, `@wordpress/components`, `@wordpress/data`, `@wordpress/api-fetch`, `@wordpress/i18n`), `@woocommerce/components` only where stable (canonical §14) |
| Store (Node) console | The same menu item on every store. On a Node-only site it shows the node-local navigation (§2.4) | Same React bundle, different route set |
| Native touchpoints | Products list, product edit screen, admin notices, admin bar, WooCommerce → Status → Tools, Site Health, WP-CLI | Classic PHP with WordPress hooks (canonical §14) |

The menu item is registered only for users with `svmp_view`. Its submenu label is "Product Sync". When there are items that need a human (needs-admin deliveries plus open conflicts), the submenu label shows the WordPress `awaiting-mod` count bubble with that number (cached for 60 s). The bubble never shows the temporary-retry count.

### 2.2 Hub navigation (section tabs)

The WooCommerce header shows the breadcrumb `WooCommerce / Product Sync / <section> [/ <item>]` and, on the right, a role pill ("Role: **Hub** · <network name>") and a Help link. Under the header, a horizontal section navigation holds eleven tabs, in this order:

| # | Tab | Route (`admin.php?page=wc-admin&path=…`) | Count badge | Screen |
|---|---|---|---|---|
| 1 | Overview | `/product-sync` | — | S01 |
| 2 | Jobs | `/product-sync/jobs` | Active jobs (grey) | S21, S22, S23 |
| 3 | Queue | `/product-sync/queue` | — | S03 |
| 4 | Failures | `/product-sync/failures` | Failed umbrella count (red when needs-admin > 0, otherwise amber) | S04 |
| 5 | Reconciliation | `/product-sync/reconciliation` | — | S27 |
| 6 | Products | `/product-sync/products` | Open conflicts + link-review items (amber) | S02, S05/S06, S14 |
| 7 | Websites | `/product-sync/websites` | — | S07, S16 |
| 8 | Health | `/product-sync/health` | — | S26, S12, S36 |
| 9 | Relationships & rules | `/product-sync/relationships` | — | S24 |
| 10 | Performance | `/product-sync/performance` | — | S25 |
| 11 | Settings | `/product-sync/settings` | — | S15, S13, S19, S20 |

Rules for the section navigation:

- Tabs are **links**, not ARIA tabs: each is an `<a>` with `aria-current="page"` on the active one, inside `<nav aria-label="Product Sync sections">`. In-page tab sets (for example on product details) are real `TabPanel`s.
- Count badges have an accessible name that includes the meaning, for example "Failures, 71 open".
- The active tab is marked by a 3px bottom bar in `--wp-admin-theme-color` **and** a heavier font weight (not colour only).
- At ≤ 782px the tab row scrolls horizontally inside its own box, the active tab is scrolled into view on load, and a fade on the scrollable edge shows that there is more.

### 2.3 Secondary navigation inside sections

Inside a section, sub-pages use WordPress `subsubsub` views (text links with counts, separated by `|`). They are part of the URL.

```
Overview
Jobs ─────────────── All · Queued · Running · Paused · Stalled · Completed with errors · Completed · Failed · Cancelled
  ├─ Job details (S22)        /product-sync/jobs/{job_id}
  └─ New sync wizard (S23)    /product-sync/jobs/new[?draft={id}]
Queue ────────────── All · Pending · Processing · Succeeded (24 h) · Failed · Conflicts · Paused & excluded
Failures ─────────── All · Temporary · Needs admin · Partial
Reconciliation ───── All issues · Missing · Outdated · Changed outside sync · Stock mismatch · Unlinked lookalikes
Products ─────────── All products (S02) · Needs review · Conflicts (S14)
  └─ Product sync details (S05/S06)   /product-sync/products/{gpid}
Websites ─────────── Cards · List   (+ Connect website modal S16, Disconnect modal)
Health ───────────── Destinations (S26) · Logs (S12) · Audit log (S36, svmp_view_audit only)
Relationships & rules
  └─ Relationship editor       /product-sync/relationships/{rel_id}
Performance
Settings ─────────── Rules & exclusions (S15) · Retries (S13) · Notifications (S19) · Roles & permissions (S20) · Advanced
```

The header also holds a **notifications** button (bell icon with unread count, `aria-label="Notifications, 3 unread"`) that opens the notifications panel (S19).

### 2.4 Node-local navigation (on a store)

A site in the Node role shows its own, shorter navigation under the same menu item. The role pill reads "Role: **Store** · connected to <hub host>" (or "Not connected").

| # | Tab | Route | Screen |
|---|---|---|---|
| 1 | This store | `/product-sync` | S30 |
| 2 | Products | `/product-sync/products` (views: Primary on this store · Received · Modified · Sync problems · Not synced) | S30 (list) |
| 3 | Activity log | `/product-sync/log` | S11 |
| 4 | Connection | `/product-sync/connection` | S31 |
| 5 | Settings | `/product-sync/settings` (local logging, local notifications, retention) | S30 |

A site that is both Hub and Node shows the Hub navigation plus a twelfth tab "This store" (S30) and a persistent warning notice about the larger attack surface (canonical §2).

Before a role is chosen, the menu item opens the first-run setup (S35) and nothing else.

### 2.5 Store-side native touchpoints (classic PHP)

| Touchpoint | Hook family [K, verify in Phase 3] | Screen |
|---|---|---|
| Products list: "Product Sync" column, sync-status filter, row actions (Resync, Sync details), bulk actions (Resync now, Don't sync, Sync again) | `manage_edit-product_columns`, `manage_product_posts_custom_column`, `restrict_manage_posts`, `pre_get_posts` / `request`, `post_row_actions`, `bulk_actions-edit-product`, `handle_bulk_actions-edit-product` | S28 |
| Product edit: "Product Sync" product data tab, side meta box, read-only source-controlled fields on copies, per-variation status line | `woocommerce_product_data_tabs`, `woocommerce_product_data_panels`, `add_meta_boxes`, `woocommerce_product_after_variable_attributes` | S29 |
| Admin notices (dismissible, capability-gated) | `admin_notices` | S32 |
| Admin bar connection-status item | `admin_bar_menu` | S32 |
| WooCommerce → Status → Tools entries | `woocommerce_debug_tools` | S32 |
| Site Health tests and debug info | `site_status_tests`, `debug_information` | S32 |

---

### 2.6 Implementation notes (first build) [P]

Decisions made while building the first console (Track U1):

- **No build step.** The app is plain JavaScript on WordPress's bundled React (`wp-element`), `wp-api-fetch` and `wp-i18n`, enqueued directly (`assets/admin/*.js`). This keeps the plugin's zip, CI and tests toolchain-free; a JSX build can be introduced later without changing the REST surface.
- **A classic submenu page, not `wc_admin_register_page()`.** Routing inside the wc-admin SPA differs across the supported WooCommerce versions, so the console registers `WooCommerce → Product Sync` as a classic page with hash routes (`admin.php?page=svmp-product-sync#/jobs/…`) and renders its own header and section navigation. The §2.2 tab set applies; tabs not yet built (Reconciliation, Health, Performance, Settings) are hidden rather than stubbed.
- **Charts**: the Overview ships the KPI row, the stacked hourly activity bars with their "View as table" twin, the live feed and the per-site 24-hour health strips. The latency, volume, failing-destinations and retry-outcome charts wait for the chart-library decision.
- **Confirmation tiers** use native `confirm()` dialogs in this build; the §4.7 modals replace them with the component pass.
- The menu bubble counts needs-admin plus awaiting-approval deliveries plus open conflicts, cached for 60 s (§2.1).
- A browser smoke test (`dev/e2e/admin-smoke.js`, Playwright on the E2E sites) drives login, every built screen and the store screen, and fails on any console error.

**The Round-3 rebuild [P] (0.14.0-beta.1).** Every console screen now follows its Round-3 artboard, with live data: Overview (Main), Jobs, the five-step sync wizard (SetupWizard) and job details, Queue (Monitor) and Failures, Reconciliation, Products and the product page (ProductDetail), Websites with connect and disconnect, Health, Relationships & rules, Performance, Settings, and on stores the WooCommerce Products list and product edit screen (S28, S29). The screens are written as tagged-template markup (vendored `htm`, still no build step) using the artboards' own class names, styled by `assets/admin/svmp-wp.css`; dialogs use the mockups' `.modal` markup with focus handling instead of native `confirm()`. The console is a dedicated top-level **Product Sync** menu (the user's request, instead of the artboards' WooCommerce submenu); on a Hub it carries Dashboard, Sync Products (the wizard) and Website Connections. `dev/e2e/admin-smoke.js` opens every Hub screen (or, with `node`, the store's console, Products list and product edit screen) and fails on any console error; `pairing-smoke.js` and `sync-smoke.js` drive connecting two fresh sites and the wizard through the browser (`SVMP_E2E_UI_PAIR=1 dev/e2e/two-sites.sh`).

---

## 3. Screen inventory

Screen IDs keep the Round 1 numbering (S01–S20, which `api-specification.md` already references) and add S21+ for the v1.2 screens. Capability abbreviations follow canonical §9.6: **view** `svmp_view`, **operate** `svmp_operate`, **resolve** `svmp_resolve_conflicts`, **rules** `svmp_manage_rules`, **connections** `svmp_manage_connections`, **audit** `svmp_view_audit`.

| ID | Name | Artboard | Status | Purpose | Primary users / capabilities | Entry points |
|---|---|---|---|---|---|---|
| S01 | Overview | `Main.dc.html` | Mocked | Network health at a glance: KPIs, activity, latency, volume, failing sites, site health | Store managers, admins · view | Menu item; header breadcrumb; outage notice |
| S21 | Jobs | `Jobs.dc.html` | Mocked | List and control background jobs (initial sync, resync, apply rules, reconcile) | Admins, operators · view; actions operate | Tab; Overview; "View in Jobs" links |
| S22 | Job details | `JobDetail.dc.html` | Mocked (states: running, paused, stalled, completed with errors) | Server-side progress of one job: phases, counters, per-destination progress, throughput, workers, skips, errors, history | Admins, operators · view; actions operate | Jobs row; success notice after starting a job |
| S23 | Sync setup wizard | `SetupWizard.dc.html` | Mocked | Five-step creation of an initial sync job with dry run | Admins · operate + rules | "New sync" on Jobs; "Add relationship" |
| S03 | Queue | `Monitor.dc.html` | Mocked | One row per change per destination; per-destination lanes; bulk actions; pause all | Operators · view; actions operate | Tab; Overview KPIs; "View log" links |
| S04 | Failures | `Failures.dc.html` | Mocked | Temporary vs needs-admin failures, categories, detail with recommended fix, retry | Operators, admins · view; retry operate | Tab with count; Overview; notices |
| S27 | Reconciliation | `Reconcile.dc.html` | Mocked | Results of digest comparison and repairs | Admins · view; run/repair operate | Tab; Jobs (reconcile job) |
| S02 | Products (hub list) | — | **Not yet mocked** | Search every product in the network with copy status | All · view | Tab "Products" |
| S05/S06 | Product sync details | `ProductDetail.dc.html` | Mocked | One product: source → copies, copy detail, timeline, field comparison, variations, conflict | All · view; resync operate; exclude rules; conflict resolve | Queue / Failures / Products rows; store "Sync details" row action; "View on hub" |
| S14 | Conflicts list | — (one conflict is drawn inside `ProductDetail.dc.html`) | **Not yet mocked** | All open and resolved conflicts | Resolvers · view; resolve resolve | Products → Conflicts view; Overview KPI; Queue "Resolve" |
| S07 | Websites | `Websites.dc.html` | Mocked | Connected stores as cards or list, network map, connection test, enable/pause, disconnect | Admins · view; test/pause operate; connect/disconnect connections | Tab; notices; failure fixes |
| S16 | Connect website wizard (modal) | `Websites.dc.html` (modal) | Mocked | Pair a new store with URL + one-time code, checks, permissions, first-sync preview | Admins · connections | "Connect website"; "Reconnect" |
| S26 | Health | `Health.dc.html` | Mocked | Per-destination response time, errors, capacity, load hints, backlog by priority, circuit | Operators · view; test operate | Tab; Job details notes |
| S24 | Relationships & per-store rules | `Relationships.dc.html` | Mocked | Who may send what to whom; one-way / two-way; per-destination field, product, stock/price/media rules; impact preview | Admins · view; edit rules | Tab; wizard |
| S25 | Performance | `Performance.dc.html` | Mocked | Runner status, priorities, per-store presets and limits, adaptive control, safety budgets | Admins · view; edit rules | Tab; stalled-job notice "Check runner" |
| S15 | Settings: network rules & exclusions | `Rules.dc.html` | Mocked | Network defaults: product types, fields & ownership, exclusions, mapping, routing, deletion, stock & conflicts | Admins · view; edit rules | Tab "Settings"; failure fixes (mapping) |
| S13 | Settings: Retries | — | **Not yet mocked** | Retry attempts, backoff horizon, circuit-breaker and conflict-window settings | Admins · rules | Settings → Retries |
| S19 | Notifications (panel + channels) | — | **Not yet mocked** | In-app notification panel; email/Slack/Teams/webhook channels | All (panel) · view; channels connections | Header bell; Settings → Notifications |
| S20 | Settings: Roles & permissions | — | **Not yet mocked** | Show which roles hold which Product Sync capabilities | Administrators · `manage_options` | Settings → Roles & permissions |
| S12 | Global logs | — | **Not yet mocked** | Searchable, exportable logs across the network | Operators · view | Health → Logs; "Log" row actions |
| S36 | Audit log | — | **Not yet mocked** | Who changed what, with before/after values and IP | Administrators · audit | Health → Audit log |
| S28 | Store: Products list touchpoints | `Products.dc.html` | Mocked | Sync column, filter, row and bulk actions on the native Products list | Store managers · view; actions operate / rules | Products menu |
| S29 | Store: Product edit touchpoints | `ProductEdit.dc.html` | Mocked (modes: copy, primary) | Product Sync data tab, meta box, locked fields, variation status | Store managers · view; actions operate / rules | Edit product |
| S32 | Store: notices, admin bar, Tools, Site Health, WP-CLI | — | **Not yet mocked** | System-level signals outside the React app | Admins | Everywhere in wp-admin |
| S30 | Node-local dashboard ("This store") | — | **Not yet mocked** | The store's own view: connection, outbox, inbox, products sent and received, local problems | Store managers · view | Menu item on a Node |
| S31 | Node: Connection | — | **Not yet mocked** | Generate a one-time code, test, pause receiving, rotate key, disconnect | Store admins · connections | Node tab; Hub failure fix text |
| S11 | Node: Activity log | — | **Not yet mocked** | Local log (14 days) and local audit entries (365 days) | Store managers · view (audit rows: audit) | Node tab |
| S35 | First-run role setup | — | **Not yet mocked** | Choose Hub, Store, or both; check prerequisites | Administrators · `manage_options` | First visit after activation |

---

## 4. Cross-screen behaviour

These rules apply to every screen unless the screen section says otherwise.

### 4.1 Page anatomy (React screens)

```
┌ WordPress admin bar ───────────────────────────────────────────────┐
│ WP menu │ WooCommerce header: breadcrumb ……… role pill · bell · Help │
│         │ Section navigation (11 tabs)                               │
│         │ ┌ .wrap (max 1600px, padding 20px) ───────────────────────┐│
│         │ │ Persistent notices (outage, paused, stalled…)           ││
│         │ │ Page head: H2 title [+ page-title-action] · description  ││
│         │ │            · "Updated N s ago from the server"  … actions││
│         │ │ Summary row (SummaryList)                               ││
│         │ │ Cards / list table / split view                         ││
│         │ └─────────────────────────────────────────────────────────┘│
└────────────────────────────────────────────────────────────────────┘
```

- The page title is an `h2.wp-heading-inline` because the WooCommerce header owns the `h1`. Card titles are `h2` inside their card region; sub-sections inside cards are `h3`. Heading levels never skip.
- `page-title-action` buttons sit next to the title ("New sync", "Connect website", "Add relationship"), as in WordPress core.
- Page-level actions sit on the right of the page head. The primary action, if any, is the right-most `Button variant="primary"`. There is at most one primary button per view (modals and wizards included).

### 4.2 Standard states

Every data view implements all seven states. Screen sections list only the screen-specific content.

| State | Rule | Components |
|---|---|---|
| **Loading (first load)** | Show the layout immediately with placeholders of the final size: `SummaryListPlaceholder` (or grey blocks) for KPI rows, 5 placeholder rows in tables (`TableCard` `isLoading` style or `.svmp-skeleton` rows), grey bars for charts. Never show "0" or an empty state while loading. After 10 s with no answer, add "Still loading…" text. | `@woocommerce/components` `SummaryListPlaceholder`, `TableCard isLoading`; `@wordpress/components` `Placeholder`, `Spinner` |
| **Loading (refresh / poll)** | Keep the current data on screen. Do not flash placeholders. Update "Updated N s ago". | — |
| **Mutation in progress** | The triggering button shows `isBusy` and is disabled; its label stays. Other controls stay usable unless they act on the same item. | `Button isBusy` |
| **Empty** | One sentence saying why it is empty, plus the next useful action. Distinguish "nothing exists yet" from "nothing matches your filter" (offer "Show all"). | Plain text block or `Placeholder` with an action |
| **Error (load)** | Inline `Notice status="error"` at the top of the affected region (not the whole page) with the message pattern (§9.3), the `SVMP-E####` / `rest_*` code and a "Try again" button. Keep stale data visible when there is any, marked "Showing data from 14:02. Couldn't reach the server, retrying." | `Notice` |
| **Success** | Transient confirmations ("42 changes queued again") use a snackbar (`@wordpress/notices` store, type `snackbar`), announced politely. Results that need follow-up (job created) use an inline success `Notice` with a link. | `SnackbarList`, `Notice status="success"` |
| **Disabled** | A disabled control always has visible text or a tooltip saying why ("Retry is not available for stale stock changes (SVMP-E3401)."). Use `aria-disabled` + focusable for buttons that explain themselves, so keyboard and screen-reader users can reach the reason. | `Button __experimentalIsFocusable` / `accessibleWhenDisabled`, `Tooltip` |
| **Permission-restricted** | See §4.3. | `Notice status="info"` |

### 4.3 Permissions

- **No `svmp_view`:** the menu item is not registered. A direct URL shows the standard WordPress "Sorry, you are not allowed to access this page."
- **View only:** mutation controls (row actions, bulk-action options, primary buttons, toggles, Save bars) are **not rendered**. A single info notice at the top of the page says: "You can view Product Sync. To retry, pause or resync, you need the **Operate Product Sync** permission. Ask an administrator." The notice is dismissible per user per screen.
- **Partial permission** (for example operate but not rules): only the allowed actions are rendered. Links to screens the user cannot edit open them read-only.
- **Server 403** (`rest_forbidden`, `SVMP-E2006`, for example after a role change in another tab): error notice "You no longer have permission to do this. Reload the page to see what you can do." The UI never relies on hiding controls for security; every route has a `permission_callback` (canonical §9.6).
- Human names for capabilities, used in all UI copy:

| Capability | UI name |
|---|---|
| `svmp_view` | View Product Sync |
| `svmp_operate` | Operate Product Sync |
| `svmp_resolve_conflicts` | Resolve sync conflicts |
| `svmp_manage_rules` | Manage sync rules |
| `svmp_manage_connections` | Manage store connections |
| `svmp_view_audit` | View the Product Sync audit log |

### 4.4 Polling and freshness (canonical §19)

| Data | Endpoint | Visible tab, work running | Visible tab, idle | Hidden tab |
|---|---|---|---|---|
| Active jobs (all of them, one request) | `GET admin/jobs?state=active` | 5 s | 30 s | Paused |
| One job's progress and samples | `GET admin/jobs/{id}/progress` | 5 s | 30 s | Paused |
| Activity feed | `GET admin/dashboard/feed?since=` | 5 s | 30 s | Paused |
| Queue list, lanes, health | `GET admin/deliveries`, `GET admin/lanes` | 15 s | 60 s | Paused |
| KPIs, charts | `GET admin/dashboard/metrics` | 60 s | 60 s | Paused |

- Every poll sends `If-None-Match`; a `304` costs nothing and only refreshes "Updated N s ago".
- Hidden tabs (Page Visibility API) stop polling; on becoming visible, poll once immediately.
- WordPress Heartbeat is never used for this (canonical §19).
- Each live region shows **"Updated N s ago from the server"** with a small pulse dot. The age text is computed client-side from the server's response time, ticks every second, and turns into a warning ("Last update 2 min ago. Retrying…") after 3 missed polls.
- Exponential backoff on poll errors: 5 → 10 → 20 → 60 s, reset on success.
- Polling never moves the user's focus, scroll position, selection or open row. A list table that has a row selected or a row-action menu open defers re-sorting until the user is done; new rows are announced as "3 new items. Show" instead of being inserted under the cursor.
- The pulse animation is disabled under `prefers-reduced-motion: reduce`.
- Wherever progress is shown: "Jobs keep running on the hub after you close this page."

### 4.5 URLs and state

- All filters, views, search, sort, page and selected detail item live in the URL query (for example `…&path=/product-sync/queue&status=needs_admin&site=site_04k2m9qa&paged=2`). Back and Forward work. A URL can be shared with a colleague.
- Saved filters (`admin/saved-filters`) are offered on the Queue, Failures and Logs screens: personal, or shared for users with rules.
- Screen Options (columns shown, items per page 10–100, default 25) are stored per user, as in WordPress core.

**Implemented [P] (0.14.0-beta.6) — hash deep links.** The first build routes with the URL hash (§2.6). Links between screens carry their target state in the path and every screen reads it on load: `#/queue/<tab>` (`pending`, `processing`, `succeeded`, `failed`, `conflicts`, `paused`), `#/queue/dest/<site_id>`, `#/queue/product/<gpid>` (the activity feed's *View log*), `#/failures/<kind>` (`temporary`, `needs-admin`, `partial`), `#/failures/<delivery_id>`, `#/failures/dest/<site_id>`, `#/products/<view>` (`conflicts`, `modified`, `attention`), `#/products/<gpid>/<tab>`, `#/relationships/<relationship_id>`, `#/settings/<site_id>` and `#/jobs/<job_id>`. Picking a failure or a relationship rewrites the hash (`replaceState`), so the page can be reloaded or shared. Screen Options and the Overview range are kept per user with `S.pref`.

### 4.6 Responsive behaviour

The WordPress admin breakpoint is **782px** (the admin menu folds, touch targets grow). Secondary breakpoints follow the mockup CSS: 1180px (two-column `g-main` grid collapses to one column) and 600px (modals become full-screen, as `@wordpress/components` `Modal` does).

| Element | > 1180px | 783–1180px | ≤ 782px |
|---|---|---|---|
| Summary row | Auto-fill, min 170px per item | Same, wraps | 2 per row; values stay 24px |
| Two-column grids (`g-main`, `g-2`, `g-3`) | Side by side | `g-main` stacks; `g-2`/`g-3` wrap by min width | One column |
| List tables | All columns | Low-priority columns hidden by default (Screen Options can re-enable) | WordPress core pattern: only the check column and primary column stay; other columns move into the row body behind a "Show more details" toggle button (`toggle-row`) |
| Split view (Failures list + detail) | Side by side | Side by side if ≥ 1000px, else stacked | List first; selecting a row moves focus to the detail, which has a "Back to list" link |
| Section navigation | One row | One row, may wrap to two | Single row, horizontal scroll |
| Modals | 540px (720px for wizards) | Same | Full screen |
| Charts | Full | Full | Keep axis labels ≥ 11px; thin x-axis ticks; the "View as table" toggle stays visible |
| Touch targets | WordPress defaults | Same | ≥ 40px tall for buttons and selects (WordPress core does this at 782px) |

Wide tables scroll horizontally inside their own box (`.tbl-wrap`), never the page. The page itself never scrolls horizontally at 320px width.

### 4.7 Confirmation tiers

| Tier | When | Pattern |
|---|---|---|
| 0 | Reversible, affects one item (pause one change, resync one copy) | No dialog. Snackbar with "Undo" where an inverse action exists. |
| 1 | Reversible, affects many items or the whole network (retry all eligible, pause all synchronization, cancel a job, run reconciliation, save rules) | `Modal` with a title that is a question, a plain-language consequence, **counts per destination**, optional reason (saved in the audit log or job history), "Cancel" (tertiary) and a specific verb button ("Pause synchronization"). Destructive verbs use `isDestructive`. |
| 2 | Overwrites existing destination data (enabling a field, switching mode, two-way field, applying rules to existing copies, linking existing products) | Tier 1 plus an **overwrite-impact preview** (§8.7) and an explicit acknowledgement checkbox that names the count ("I understand that 1,240 products on Granite Peak Supply will be updated"). The confirm button stays disabled until it is ticked. |
| 3 | Irreversible or data loss (disconnect a store, choose "Mirror the source exactly, including permanent deletion", unlink a copy in bulk, restart a job from scratch, rotate a key without grace) | Tier 2 plus **type the name to confirm** (store name, or the word shown). Comparison is exact after trimming, case-sensitive for names; the server re-checks (`confirm_name`, `422 svmp_confirm_mismatch`). |

Bulk actions that use a filter send `expected_count`. If the server answers `409 svmp_bulk_count_changed`, the dialog stays open and shows "The number of matching items changed from 128 to 131. Review and confirm again."

---

## 5. Hub screens

Each screen section uses the same headings. "Data" lists REST endpoints by their names in `api-specification.md`; endpoints marked **(gap)** are needed but not yet defined there (see §13).

### S01 Overview

**Artboard:** `Main.dc.html` (Tweaks: `outage`, `liveFeed`) · **Related spec:** canonical §6.1, §7, §13, §19; api §7.1

**Purpose.** Answer "is the network healthy, and where do I need to look?" in one screen.

**Roles / capabilities.** view. No mutations on this screen except "Download CSV" (view) and the live-feed pause (local only).

**Layout.**
1. Persistent outage notice (only when sites are offline or blocked).
2. Page head: "Overview" + description "6 websites in the network · times in the site time zone (UTC)"; right side: date-range picker, website filter, "Download CSV".
3. Summary row with 10 KPIs, each a link to the filtered list behind it.
4. Grid (2:1): "Synchronization activity" stacked bar chart | "Activity" live feed.
5. Grid (1:1): "Sync latency" line chart (p50, p95) | "Volume by website" paired bars.
6. Grid (1:1:1): "Most frequently failing" | "Errors by category" | "Retry outcomes".
7. "Website health" table with 24 hourly health bars per site.

**Components.**

| Element | Component |
|---|---|
| Date range | `@woocommerce/components` `DateRangeFilterPicker` if it works outside Analytics (Phase 3 check); otherwise `Dropdown` + `MenuGroup` + `MenuItemsChoice` (as mocked: 24 h, 7 d, 14 d, 30 d, "Compare to: previous period") |
| Website filter | `SelectControl` (or `@woocommerce/components` `SelectControl` with search when > 10 sites) |
| KPI row | `@woocommerce/components` `SummaryList` + `SummaryNumber` (with `delta`, `href`) |
| Cards | `Card`, `CardHeader`, `CardBody`, `CardFooter` |
| Charts | Chart component chosen in Phase 3 (canonical §14), with the rules in §8.8 |
| "View as table" | `Button variant="secondary" size="small"` with `aria-pressed` |
| Feed | Custom list; "Pause"/"Resume" `Button variant="tertiary"` |
| Health table | Classic list-table markup (`widefat striped`) |
| Status | `StatusPill` (§8.5) |

**KPIs (in this order).**

| KPI | Value | Sub-line | Link |
|---|---|---|---|
| Connected websites | count | "4 online · 1 offline · 1 paused" | Websites |
| Primary products (Source tag) | count | delta in period | Products, filter source |
| Synced copies (Copy tag) | count | "23,440 in sync (98.1%)" | Products |
| Sync success rate | % over period | delta in points · deliveries counted | — |
| Pending | count | "142 held for Alpine Outlet" | Queue, Pending |
| Processing | count | "Running now" | Queue, Processing |
| Failed (umbrella, red when > 0) | `retry_scheduled` + `needs_admin` | "42 retrying · 29 need an admin" | Failures |
| Retry scheduled | count | "Next in 3 min 40 s" | Failures, Temporary |
| Conflicts | open count | "Waiting for review" | Products → Conflicts |
| Needs admin | count | "Permanent errors · retries stopped" | Failures, Needs admin |

**Charts.**
- *Synchronization activity:* stacked bars per hour (24 h) or per day; series Succeeded (green), Succeeded after retry (amber), Failed (red). These are outcomes, so status colours are correct here. Tooltip: period, the three counts, success rate. "View as table" swaps the chart for a table with the same numbers (Period, Succeeded, After retry, Failed, Success rate).
- *Sync latency:* one y-axis in seconds; p50 (series blue) and p95 (series orange); hover crosshair with both values. Help text under the chart about the runner (WP-Cron vs server cron).
- *Volume by website:* two thin bars per site, Sent (source) and Received (copies), total on the right.
- *Most frequently failing / Errors by category:* horizontal bars with the count as text; red for failures by destination, series violet for categories.
- *Retry outcomes:* one 100% stacked bar plus a legend table with percentages.

**Activity feed.** Newest first, 10 visible, scrolls to 50. Each item: product or site name (bold), plain-language text, time (site time zone, `HH:mm:ss`), status pill, route ("Trailhead Gear → Alpine Outlet"), "View log" link. New items get a 1.6 s background flash (none under reduced motion). "Pause" stops applying new items locally and shows a "Paused" pill; polling continues so the count of waiting items can be shown ("12 new events. Resume").

**Website health table.** Columns: Website (name + host), Status, Last heartbeat, Pending, Failed, Success, Last 24 hours (24 bars, one per hour: green healthy, amber degraded, red failing, grey short bar paused). Each bar strip has an `aria-label` summary ("Authentication failures for 5 hours"); the hourly detail is available as a tooltip and in the website's Health detail.

**Actions & confirmations.** None that change data. "Download CSV" exports the activity series of the current range and filter.

**States.**
- Loading: summary placeholders, grey chart frames, 8 feed placeholders, 6 table placeholder rows.
- Empty (new network, no deliveries yet): KPIs show 0 with real values; charts show "No synchronization activity in this period yet. Changes appear here as soon as a connected store saves a product." and a "Connect website" link if fewer than 2 sites.
- Error: per-card error notices; the rest of the page still renders.
- Outage notice (`notice-error`, `role="status"`): names each affected site with what happened and what is held, for example "**Alpine Outlet** has not responded for 18 minutes (HTTP 503). 142 changes are held and will be delivered automatically when it is back." Buttons: "View websites", "View failures".
- Permission-restricted: n/a (view-only screen).

**Responsive.** KPI row 2-up at ≤ 782px; charts full width; feed below the activity chart; health table collapses to Website + Status with details toggle.

**Accessibility.** Each chart has `role="img"` with a summary `aria-label` and the table alternative; each bar has an accessible label in table mode. The feed is a list with `aria-live="polite"` that announces at most one summary per 30 s ("3 new sync events"), not every item; "Pause" stops announcements.

**Data.** `GET admin/dashboard/metrics` (`range`, `site_id`, `granularity`), `GET admin/dashboard/feed?since=`, `GET admin/sites` (health table), hourly per-site health buckets **(gap: `by_site` needs a 24-bucket health array)**.

**Polling.** Feed 5 s / 30 s; metrics 60 s; health table 60 s; all paused when hidden.

**Acceptance criteria.**
- [ ] Every KPI value equals the server value for the selected range and site, and each KPI except success rate links to a list that shows exactly that many items.
- [ ] "Failed" = `retry_scheduled` + `needs_admin` and its sub-line shows both parts.
- [ ] Changing the date range or site updates all cards and the URL; reloading restores them.
- [ ] Every chart has a working "View as table" (or an equivalent table) with the same numbers.
- [ ] With an offline site, the outage notice names it, its downtime, the HTTP status or `SVMP-E` code and the held count.
- [ ] The feed announces at most one summary per 30 s to screen readers and never moves focus.
- [ ] Greyscale screenshot: every status is still identifiable by glyph and text.

---

### S21 Jobs

**Artboard:** `Jobs.dc.html` · **Related spec:** canonical §17.1–§17.3, §18.1–§18.3, §19

**Purpose.** See and control all background jobs. Make clear that jobs run on the hub, not in the browser.

**Roles / capabilities.** view; Pause / Resume / Cancel / Run now / Retry failed: operate; "New sync": operate (+ rules to create or change relationships, see S23).

**Layout.**
1. Page head: "Background jobs" + `page-title-action` "New sync"; description "Initial syncs, resyncs and reconciliations run on the hub's background workers, not in your browser." + "Updated 3 s ago from the server".
2. Summary row: Background runner (status pill + runner type + last heartbeat), Active jobs ("2 running · 1 paused"), Queued items (by priority: realtime / bulk / reconcile), Realtime latency now (p95 over 5 min, "not slowed by bulk jobs"), Throughput (items per minute, all jobs).
3. Views (`subsubsub`): All · Queued · Running · Paused · Stalled · Completed with errors · Completed · Failed · Cancelled, with counts.
4. `tablenav`: Bulk actions (Pause, Resume, Cancel) + Apply; job type filter (All job types, Initial sync, Resync, Apply rules to existing copies, Reconciliation) + Filter; item count and pagination.
5. List table.
6. Help text about counters and the watchdog.

**Table columns.**

| Column | Content | Sortable |
|---|---|---|
| ☐ | Check column | — |
| Job (primary) | Name (link to S22), type and `job_…` ID (mono); row actions: View · Pause/Resume/Run now/Retry now/Retry failed/View report/Duplicate job (state-dependent) · Cancel (red) | Name |
| Source → destinations | "Northwind Main → Pinecrest Outdoor, Granite Peak Supply" | — |
| State | Job state pill (§8.5.3) + reason line ("Auto-paused: key revoked (E2003)", "Destination offline 18 min; resumes automatically") | State |
| Progress | "70,088 of 200,000 items" + percent (bold) + progress bar coloured by state | Percent |
| Rate | "690/min" or "–" | — |
| Started | Site-time date | Started (default desc) |
| Last progress | Relative ("3 s ago") under 1 h, then time | Last progress |

**Row action by state.**

| State | Middle action | Cancel shown |
|---|---|---|
| queued | Run now | yes |
| running | Pause | yes |
| paused | Resume | yes |
| retrying | Pause | yes |
| stalled | Retry now (asks the watchdog to re-queue) | yes |
| completed_with_errors | Retry failed | no |
| completed | View report | no |
| failed | Resume (from checkpoint) | yes |
| cancelled | Duplicate job | no |

**Actions & confirmations.** Pause (tier 1, optional reason saved in job history), Resume (tier 0), Cancel (tier 1, destructive styling, consequence text from S22), Run now (tier 0; if outside quiet hours rules, explain "Runs now at bulk priority; live changes keep priority"), bulk actions (tier 1 with counts per job state; invalid ones are skipped and reported: "2 jobs paused. 1 job was already completed and was skipped.").

**States.**
- Empty view: "No jobs in this state." + "Start an initial sync from **New sync**. Day-to-day product changes don't need a job: they sync automatically."
- Runner not running: summary item pill "Not running since 11:47" (red), plus a page error notice "The hub's background runner has not run for 6 minutes. Jobs are stalled and resume automatically when it runs again. **Check runner**" (links to S25).
- Loading, error, permission: §4.2 / §4.3 (view-only users see no checkboxes, bulk actions or row actions except View).

**Responsive.** At ≤ 782px: Job (primary) + State visible; Progress moves into the row details; summary 2-up.

**Accessibility.** Progress bars: `role="progressbar"` with `aria-valuenow`, `aria-valuemin="0"`, `aria-valuemax="100"` and `aria-valuetext="35.0%, 70,088 of 200,000 items"`. State changes of a visible job ("Running" → "Completed with errors") are announced once via a polite live region.

**Data.** `GET admin/jobs` list with `state`, `type`, pagination **(gap: only `?state=active` and `{id}` exist)**; `POST admin/jobs/{id}/pause|resume|cancel|run` **(gap)**; `GET admin/system` (runner status).

**Polling.** `GET admin/jobs?state=active` 5 s while any job runs, 30 s otherwise; the full list refreshes every 30 s.

**Acceptance criteria.**
- [ ] Percent equals `(succeeded + failed_perm) / eligible_items` from the server; the browser never changes it between polls.
- [ ] Each state shows its pill, its reason (if any) and its last change time.
- [ ] A stalled job is shown as "Stalled, awaiting recovery" with the reason within one poll of the server marking it (PT-07).
- [ ] Closing the browser and reopening shows the job further along; nothing on the page suggests the browser was needed.
- [ ] Row actions match the table above for every state; Cancel is never offered on a final state.
- [ ] View-only users see the list and can open details, but see no mutation controls.

---

### S22 Job details

**Artboard:** `JobDetail.dc.html` (Tweaks: `state` = running · paused · stalled · completed_with_errors) · **Related spec:** canonical §17, §18.2–§18.4, §19, §20 (PT-07)

**Purpose.** Show exactly where a long job is, why it is going at this speed, and what needs attention, from saved server counters.

**Roles / capabilities.** view; Pause / Resume / Cancel / Try to recover now: operate.

**Layout.**
1. Info notice (always): "This job runs in the background on the hub. You can leave this page, close the browser or log out…"
2. State notice (one of): Stalled (`notice-error`: cause, lease expiry, "Check runner", primary "Try to recover now"), Paused (`notice-warning`: who, when, reason, "Realtime updates for already linked products keep flowing"), Completed with errors (`notice-warning`: totals, "Open failed items").
3. Page head: job name + state pill; "Job `job_…` · started by Dana Reyes, Oct 16 09:02 · priority: bulk (never delays realtime updates) · Updated 3 s ago from the server". Actions: Pause (secondary) or Resume (primary), "Cancel job" (tertiary destructive).
4. Phases card: 6 phase tiles (Discover, Link existing, Fields, Media, Catch-up, Verify), each with number, name, phase pill and a note ("108,412 found in 4 min"). Top border colour mirrors the pill, but the pill text carries the meaning.
5. Summary row: Products discovered, Eligible (× stores = items), Synced, Processing, Pending, Waiting for retry, Needs admin, Skipped, Rate (items/min, last 5 min), Estimated time left.
6. Overall progress card: one stacked bar (Synced green, Needs admin red, Processing blue, Pending light grey) + legend + big percent.
7. One card per destination: name, sub ("Existing store · two-way · linking + updating"), state pill, "50,500 of 100,000 products", percent, bar, key-values (Rate, Avg per item, Batch · parallel with preset, Retrying / failed, Media phase, Checkpoint), and a warning note when the lane slowed down.
8. Grid: Throughput (last 60 min, items per minute by store, annotated events such as "11:20 · Granite Peak slowed down (HTTP 503 ×3)") | Background workers (Runner, Type, Last worker heartbeat, Job lease, Realtime share, Queue by priority).
9. Grid: Skipped products (reasons with counts, grey bars, "These are not errors") | Recent errors and retries (latest 5, link "all 301" to Failures filtered by this job).
10. Job history (server-saved, visible to everyone with access): coloured dot + text + time.

**ETA rule.** Show the ETA only after ≥ 5 samples, ≥ 1% done and rate coefficient of variation < 0.5; otherwise "Calculating…". Paused → "Paused"; done → "Done". Never show an ETA with seconds precision; round to "4 h 20 min". Label: "Shown once the rate is stable".

**Actions & confirmations.**

| Action | Tier | Dialog content |
|---|---|---|
| Pause | 1 | "Pause this job?" · "Bulk processing stops after the current batches. Realtime updates for linked products continue. You can resume at any time from the saved checkpoint." · Reason (saved in the job history) · "Keep running" / "Pause job" |
| Cancel | 1 (destructive) | "Cancel this job?" · "No new items are started. Items in progress finish. The 70,000 products already created or updated on the stores stay there. You can start a new job later, and it will not create duplicates." · Reason · "Keep running" / "Cancel job" |
| Resume | 0 | — |
| Try to recover now | 0 | Calls the watchdog; result shown as snackbar ("Recovery requested. The job resumes when a worker picks it up.") |
| Restart from scratch (in a "More actions" `DropdownMenu`) | 3 | Type "restart" to confirm; explains that Discover re-runs and no duplicates are created (§17.3) |

**States.** All four mocked states plus queued ("Waiting for a worker. Usually starts within a minute."), failed (`notice-error` with E5005 text and "Resume"), cancelled (read-only, history shows who and why). Loading, error, permission per §4.

**Responsive.** Phase tiles wrap (min 150px); destination cards stack; key-value grids become 2 columns at ≤ 782px.

**Accessibility.** Overall bar is `role="img"` with a full text summary ("Progress 35.0%: 70,000 synced, 88 need an admin, 129,624 pending"); per-destination bars are `role="progressbar"`. The phase list is an ordered list (`<ol>`). History is an ordered list with `<time datetime>` elements.

**Data.** `GET admin/jobs/{id}/progress` (counters, derived values, samples, lanes) with ETag; `GET admin/jobs/{id}` **(conflict: api §7.2 defines this path for bulk-action jobs with a different shape; see §13)**; `GET admin/failures?job_id=` **(gap: `job_id` filter)**; job actions **(gap)**.

**Polling.** 5 s while running/retrying/stalled, 30 s when paused or queued, stops on final states (one last fetch).

**Acceptance criteria.**
- [ ] Every number on the page comes from the progress endpoint; with the network tab throttled, numbers only change when a response arrives.
- [ ] ETA follows the rule above exactly; "Calculating…" appears for a new job.
- [ ] The stalled notice names the cause from the server (`pause_reason` / watchdog reason) and the lease expiry time.
- [ ] After Pause → Resume, the history shows both entries with user and reason, and "Resumed from checkpoint (…)".
- [ ] Skipped products are never counted as failures and are not in the percent denominator.
- [ ] "Cancel job" consequence text states the count of items already created or updated.

---

### S23 Sync setup wizard

**Artboard:** `SetupWizard.dc.html` · **Related spec:** canonical §15, §16, §17.3, §18.4

**Purpose.** Create an initial sync job safely: choose stores, direction, products and fields, see a dry run with counts, then start a background job.

**Roles / capabilities.** operate to start a job on existing relationships. rules to create a relationship or change modes or field rules in steps 2 and 4; without rules, steps 2 and 4 are read-only and show "Set by the relationship. Ask an administrator to change it."

**Layout.** Focused page (no section navigation; header right shows "Exit setup"), max width 1100px. Intro: "Nothing is written to any store until you start the job on the last step. Your choices are saved as a draft, so you can leave and continue later." Stepper with 5 steps (current and done steps marked by bar **and** weight; done steps are links). Footer: Back (tertiary) · "Draft saved 4 s ago" · Continue / "Start background job" (primary).

**Steps and fields.**

| Step | Fields | Validation |
|---|---|---|
| 1. Stores | Source store: radio cards (name, product count, status pill). Destination stores: checkbox cards; offline stores disabled with "Offline · can be added later". | Exactly one source; ≥ 1 destination; source ≠ destination; destinations must be online or the user confirms "Queue for when it is back" (Phase 4 decision) |
| 2. Direction & mode | Per destination: One-way / Two-way radio cards with plain explanations. One-way: "Local edits on <store>" select (`protect_excluded_only` default, `allow_and_keep`, `allow_until_next_change`). Two-way: "Fields <store> may send back" checkboxes (default **none** ticked except Stock, which is always deltas) and help "Other fields stay one-way. Conflicts: source wins; changes within 30 s go to review." | Two-way requires ≥ 1 incoming field (stock alone counts) |
| 3. Products | Types (Simple, Variable, Grouped, External; unsupported types shown as text with counts, "not supported, skipped"); "Exclude if" condition builder; "Exclude product IDs" (comma list and ranges); "Skip drafts and private products". Live count tag "108,412 found → 100,000 eligible" and a skip breakdown notice. | IDs: integers and `a-b` ranges, ≤ 500 entries; condition limits as S15 |
| 4. Fields | Per-destination tabs (`TabPanel`); table: Field, Applies to, Sync to <store> (checkbox: "Sync" / "Excluded: keep store value"), Rule comes from ("Inherited: network default" / "Overridden for this store"). Only applicable fields with an adapter are listed (§16). | — |
| 5. Review & start | Dry-run table per destination: Mode, Will create, Will link by SKU, Will update, Need review, Speed profile. Overwrite warning listing overwritten vs kept fields + "Download the list (CSV)". Acknowledgement checkbox. "When": Start now / next quiet hours. Estimated duration (read-only, "A rough guide only, not a promise"). Info notice about background running. | Start disabled until the acknowledgement is ticked whenever "Will update" > 0 |

**Actions & confirmations.** Starting is tier 2 (the review step *is* the preview). After start: inline success notice "Job created: Initial sync #24. It is queued on the hub and will start within a minute. **View progress**. You can leave this page." Exit setup keeps the draft; drafts older than 30 days are deleted.

**States.** Counting in step 3 shows `Spinner` + "Counting on Northwind Main…" (an ID-only scan; never blocks the form). Dry run in step 5 shows a skeleton table until results arrive; if it takes > 15 s, "This can take a minute on large stores. You can leave and come back; the draft is saved." Errors per field use `aria-invalid` + inline message + an error summary at the top of the step listing links to each field.

**Responsive.** Stepper labels shorten to numbers + current label at ≤ 782px; radio cards stack.

**Accessibility.** Stepper is an ordered list with `aria-current="step"`. Each step change moves focus to the step heading. Radio cards are real radios inside a `fieldset` + `legend`. Drafts satisfy WCAG 3.3.7 (no re-entry).

**Data.** Sites: `GET admin/sites`; counts: `POST admin/sites/{id}/preview` (exists; needs filter input) and `POST admin/rules/preview`; relationships **(gap: `POST admin/relationships`)**; draft **(gap: `PUT admin/jobs/drafts/{id}`)**; start: `POST admin/jobs` **(gap; referenced in background-processing-and-performance.md)**.

**Polling.** None; counts refresh on change (debounced 500 ms).

**Acceptance criteria.**
- [ ] No request that writes to a store is sent before "Start background job".
- [ ] Two-way defaults to no incoming fields other than stock.
- [ ] Excluded fields are labelled "Excluded: keep store value", never "Off".
- [ ] The review step shows per-destination create / link / update / review counts and lists overwritten vs kept fields when update > 0.
- [ ] Start is disabled until the acknowledgement is ticked when existing products will be updated.
- [ ] Leaving and returning via the draft URL restores every choice.

---

### S03 Queue

**Artboard:** `Monitor.dc.html` · **Related spec:** canonical §6, §6.1, §7, §18.3; api §7.2

**Purpose.** Inspect and act on individual changes per destination. Show that each destination has its own queue, so one slow store never blocks the others.

**Roles / capabilities.** view; row and bulk actions, pause all: operate; "Resolve": resolve; "Approve" deletions: operate.

**Layout.**
1. Screen Options link (top right) → panel with column toggles (Type, Source ID / Local ID, Attempts, Last activity, Next retry, Error) and items per page.
2. Global-paused notice (`notice-warning`) with "Resume synchronization" when paused.
3. Page head: "Sync queue" + "One row per change per destination website. Updated N s ago"; actions "Export CSV" (secondary), "Pause all synchronization" (destructive secondary).
4. "Queues by destination" card: one tile per destination (name, lane state pill, queue depth bar, "41 queued · 3 running", success rate). Header note "Up to 3 parallel requests per website".
5. Views: All · Pending · Processing · Succeeded (24 h) · Failed · Conflicts · Paused & excluded, plus search box ("Product, SKU, ID or event ID").
6. `tablenav`: Bulk actions (Retry now, Resynchronize, Pause, Resume, Cancel, Reconcile with destinations, Export selected) + Apply (disabled with no selection); filters: source, destination, event type, product type + Filter; pagination with page input.
7. Selection notice: "2 changes selected. Choose a bulk action above and click Apply. Clear selection". When all rows on the page are selected, offer "Select all 386 matching changes" (sends a filter + `expected_count`).
8. List table.

**Table columns.**

| Column | Content | Default | Sortable |
|---|---|---|---|
| ☐ | Check | on | — |
| Product (primary) | Thumbnail, name (link S05), SKU · event ID (mono); row actions: View · state action (Retry now / Resync / Diagnose / Resolve / Resume / View rule / Approve) · Pause · Log · Cancel (red) | on | yes |
| Type | "Variable (6)" | on | — |
| Change | Event type `code` + changed-fields summary ("regular_price, sale_price", "stock −2 · order #TG-20931", "Deletion policy: ask for approval") | on | — |
| Source → Destination | Source tag → destination tag | on | — |
| Source ID / Local ID | `#10233 / #4471` or "creating…" | on | — |
| Status | Delivery pill (§8.5.1) | on | yes |
| Attempts | "3 of 8" | on | yes |
| Last activity | time · duration | on | yes (default desc) |
| Next retry | "in 3 min 40 s", "When online", "Held until resolved", "Not retried" | on | yes |
| Error | `SVMP-E1001 · HTTP 503` or plain reason; red only for failures, with the code as text | on | — |

**Lane state labels.** Flowing (ok) · Held: offline (fail) · Blocked: key revoked (dead) · Paused (paus) · Slowed down (pend).

**Actions & confirmations.**
- Single row actions: tier 0 except Cancel (tier 1, "Cancel this change to Alpine Outlet? It will not be sent. The source product is unchanged.").
- Retry is unavailable for E3401 (stale stock delta); the row shows "Replay not allowed: a stock check was started instead" (canonical §5.3, §7).
- Bulk: tier 1 with counts per destination and per current status; transitions not allowed from a status are skipped and reported (`409 svmp_invalid_transition` per item).
- "Pause all synchronization": tier 1 destructive modal: "Pause synchronization for all websites?" · consequence · "410 changes are queued or running. Requests already in progress finish first." · Reason (saved in the audit log) · "Cancel" / "Pause synchronization".

**States.**
- Empty filter: "No changes found. Try a different search or **show all changes**."
- Empty queue: "The queue is empty. Every change has been delivered."
- Loading, error, permission per §4. View-only users see no checkboxes, bulk actions, row actions other than View/Log, or Pause all.

**Responsive.** Lane tiles auto-fill (min 230px). Table collapses to Product + Status.

**Accessibility.** Checkbox labels include product and destination ("Select Merino Trail Hoodie to Coastline Supply"). Sortable headers use `aria-sort`. Row actions appear on hover **and** on `focus-within`, and are always visible at ≤ 782px. The lane depth bar has an `aria-label` ("Alpine Outlet: 142 queued").

**Data.** `GET admin/deliveries` (all filters), `GET admin/deliveries/{id}`, `POST admin/deliveries/{id}/retry|cancel|pause|resume`, `POST admin/deliveries/bulk` (+ `GET admin/jobs/{job_id}` for its progress), `GET admin/lanes`, `POST admin/queue/pause-all|resume-all`, `admin/saved-filters`, CSV export **(gap: `GET admin/deliveries/export`)**.

**Polling.** List 15 s / 60 s, lanes 15 s; new rows announced, not inserted under the user (§4.4).

**Acceptance criteria.**
- [ ] One row per delivery (change × destination); the same event to 4 stores shows 4 rows.
- [ ] Every canonical delivery status (§6.1) renders with its pill; "Failed" view = `retry_scheduled` + `needs_admin`.
- [ ] Bulk "Select all matching" sends a filter with `expected_count` and handles `409 svmp_bulk_count_changed`.
- [ ] Pause all requires the modal and records the reason; the global notice appears until resumed.
- [ ] Column choices and items per page persist per user.
- [ ] A held lane for one store does not change the other lanes' "Flowing" state.

---

### S04 Failures

**Artboard:** `Failures.dc.html` · **Related spec:** canonical §6.1, §7, §11, §21; api §7.3

**Purpose.** Separate what fixes itself from what needs a person, group by root cause, and lead to the fix.

**Roles / capabilities.** view; Retry now / Retry all eligible / Retry after fixing / Cancel: operate. Fix buttons open screens that need connections (Reconnect) or rules (mapping).

**Layout.**
1. Snackbar / success notice after actions.
2. Page head: "Failures" + "71 open failures on 5 websites. Temporary failures retry on their own. Permanent ones wait for you to fix the cause."; actions "Export CSV", primary "Retry all eligible (42)".
3. Summary: Retrying automatically ("Up to 8 attempts over about 4 h 15 m, with exponential backoff"), Needs admin ("Permanent errors are never retried blindly"), Partially applied ("Product saved, some images missing"), Recovered today ("94% recovered without manual action").
4. Views: All · Temporary · Needs admin · Partial. Filters: category (with counts), origin (All · Live changes only · Job: <name>), destination.
5. Split view: failure list (left) | failure detail (right, `aside` `aria-label="Failure details"`).

**List columns.** Product (thumb, name, operation · time), Destination (tag), Category (pill coloured by kind + short code `E2003 · 401`), Attempts ("1 of 8"), Next retry ("in 3 min 40 s" / "Waiting for admin"). Footer: "Showing 10 of 71. Failures with the same root cause can be retried together from the bulk actions."

**Categories (9, mapped from codes per api §7.3).** Destination unavailable · Authentication failure · Image transfer · SKU conflict · Network timeout · Tax/shipping class missing · Attribute term missing · Rate limited · Internal error. Each category label in the UI is plain language; the code is shown next to it.

**Detail panel.**
- Header: thumbnail, name, SKU · event ID, kind pill (Temporary / Needs admin / Partial).
- **Recommended action** notice (info for temporary: "No action needed yet…"; warning for needs-admin), following the what / why / what-to-do pattern (§9.3).
- Key-values: Source website (tag + product #), Destination (tag + local ID or "not created yet"), Failed operation (`code`), Failed at (full date and time), Category, Error (plain text), Code (`SVMP-E2003 · HTTP 401 key_revoked`), Attempts ("1 of 8 · not retried (permanent error)"), Last successful sync.
- Attempt history: ordered list (dot, "Attempt 3 failed", detail, time), including the scheduled next attempt ("wait 8 min ± 20%").
- Diagnostics: monospace block of the redacted request/response. "Keys and signatures are always redacted." A "Copy diagnostics" button copies it for support.
- Footer: temporary → primary "Retry now"; needs-admin → primary fix button (Reconnect website / Link existing product / Open attribute mapping / Open tax class mapping) + secondary "Retry after fixing"; always "View product sync"; right-aligned tertiary destructive "Cancel this change".

**Actions & confirmations.** "Retry all eligible": tier 1 modal "Retry 42 eligible changes now?" · "Only temporary failures are included. The 29 changes that need an admin stay as they are until you fix their cause." · per-destination counts with a note for stores that are still offline ("29 changes. Still offline, so they will be held again.") · info "Retries reuse the original event ID. A website that already applied a change ignores the repeat, so no duplicate products are created." · "Cancel" / "Retry 42 changes". Result snackbar: "42 changes were queued again. The 29 for Alpine Outlet stay held until the website is back online."

**States.** Empty view: "No failures in this view. Everything of this kind has been resolved." Zero failures overall: success-styled empty state "No open failures. 214 recovered today without manual action." Detail with no selection (narrow screens): list only.

**Responsive.** Split view rules in §4.6; on narrow screens the detail opens below with focus moved to its heading.

**Accessibility.** The selected row has `aria-current="true"`; the detail `aside` is labelled; selecting a row does not move focus on wide screens (the panel is announced via `aria-live="polite"` on its heading only).

**Data.** `GET admin/failures/summary`, `GET admin/failures` (`kind`, `category`, `site_id`, `job_id` **(gap)**), `GET admin/deliveries/{id}` (attempts, `recommended_action`, redacted diagnostics), retry and bulk via §7.2.

**Polling.** 15 s / 60 s; the open detail refreshes with it but keeps scroll position.

**Acceptance criteria.**
- [ ] Temporary + Needs admin + Partial counts add up to the umbrella count shown on Overview and on the tab badge.
- [ ] Permanent errors never offer "Retry now" as the primary action; they offer the fix first.
- [ ] Every needs-admin failure has a recommended action with a working link to the fixing screen.
- [ ] "Retry all eligible" excludes needs-admin items and states how many are excluded.
- [ ] Diagnostics never contain keys, signatures or secrets (security.md redaction rules).
- [ ] The retry horizon wording is "about 4 h 15 m" for 8 attempts and follows the configured attempts (S13).

---

### S27 Reconciliation

**Artboard:** `Reconcile.dc.html` · **Related spec:** canonical §7 (reconciliation), §17.3 (Verify), §18.3 (reconcile priority)

**Purpose.** Show where stores differ from what they should have, and repair it at the lowest priority.

**Roles / capabilities.** view; Run reconciliation now, repairs, Ignore: operate.

**Layout.**
1. Page head: "Reconciliation" + description (method in plain words, last full run "today 02:00–02:37 (nightly job)", "Runs at the lowest priority"); right: scope select (All stores / one store) + primary "Run reconciliation now".
2. Success notice after queueing ("Reconciliation job queued at lowest priority. It runs in the background. **View in Jobs**.").
3. Summary: Copies checked, Match, Missing on store, Outdated, Changed outside sync, Stock mismatch, Unlinked lookalikes.
4. "By store" table: Store, Expected, Found & current, Missing, Outdated, Drift, Stock, Checked (time, or "Skipped: key revoked", "01:59 (before outage)").
5. Views: All issues · Missing · Outdated · Changed outside sync · Stock mismatch · Unlinked lookalikes.
6. `tablenav`: Bulk actions (Repair: send latest version · Repair stock: set to network value · Link to existing product · Accept store value (mark Modified) · Ignore) + Apply.
7. Issues table: ☐, Product (name, SKU; row actions: suggested fix · Compare fields · Ignore), Store, Issue (pill), Expected, Actual, Suggested fix.
8. Help: "Repairs are queued as background jobs at reconcile priority. Checks never change products."

**Actions & confirmations.**
- Run now: tier 1 modal: "Run reconciliation for all stores?" · "The hub reads checksums from each store in pages of 500 products (about 48 requests per store). It runs at the lowest priority and pauses during each store's quiet hours. Nothing is changed until you choose repairs." · optional "Repair outdated and missing copies automatically" · "Queue reconciliation".
- Repair (send latest / set stock): tier 1 with counts per store.
- Accept store value: tier 2 (it changes field ownership for those products: "The field stops syncing for these 22 products on Northwind EU and they are marked Modified copy").
- Link to existing product: tier 2 (preview the pairs; keeps the destination's ID, URL and reviews).

**States.** Never run: "Reconciliation has not run yet. The first nightly run is at 02:00, or run it now." All match: "All 23,906 copies match. Last checked today 02:37." Store skipped: row text says why and links to the fix.

**Responsive / accessibility.** Standard list-table collapse. Expected/Actual are text, not colour; differences are described ("Version 11", "Name changed by a CSV import on the store").

**Data.** **(gap)** `GET admin/reconciliation/summary`, `GET admin/reconciliation/issues`, `POST admin/reconciliation/run`, `POST admin/reconciliation/repair`; existing `POST admin/products/{gpid}/reconcile`, `GET admin/link-review`, `POST admin/link-review/{item_id}/link`.

**Polling.** 60 s; 5 s while a reconcile job is active (via the active-jobs endpoint).

**Acceptance criteria.**
- [ ] Running a check never changes any product (verified by an empty store write log).
- [ ] Every issue type has a suggested fix; unavailable fixes say why ("Reconnect store first").
- [ ] Stock repairs send `stock.set` with the latest `stock_seq` (§7) and are shown as such in the timeline.
- [ ] Repairs appear in Jobs at reconcile priority.

---

### S02 Products (hub list) — Not yet mocked

**Related spec:** canonical §4, §6.1; api §7.5

**Purpose.** Find any product in the network and see its copy status at a glance; entry to S05.

**Roles / capabilities.** view; bulk Resync: operate; bulk Exclude: rules.

**Layout.** Page head "Products" + search. Views: All products · Needs review (link review, canonical §4) · Conflicts (S14). Filters: source store, has copy on store, copy status, product type. List table.

**Table columns.** ☐ · Product (thumb, name, SKU, Global ID; row actions: Sync details · Resync all copies · Exclude…) · Type · Source store (Source tag) · Copies ("4 of 5", plus a compact strip of one mini-pill per destination, each with glyph and an `aria-label`) · Worst status (copy status pill, §8.5.2) · Source version · Last change.

**Needs review view.** Rows from `admin/link-review`: SKU, candidates per store, reason ("Duplicate SKU", "Type mismatch"); actions "Link to…" (tier 2 preview), "Ignore".

**States.** Empty network: "No products yet. Products appear here after the first sync." Loading, error, permission per §4.

**Data.** `GET admin/products`, `GET admin/link-review`, `POST admin/link-review/{item_id}/link|ignore`, `POST admin/products/{gpid}/resync`, `POST admin/products/{gpid}/exclusions`.

**Acceptance criteria.**
- [ ] Search matches SKU, name, Global ID and event ID (api §1.4).
- [ ] The copy strip is never colour-only (each mini-pill has a glyph and an accessible name).
- [ ] Ambiguous SKU matches are only in "Needs review" and are never linked without an explicit action.

---

### S05/S06 Product sync details

**Artboard:** `ProductDetail.dc.html` · **Related spec:** canonical §4, §5.3, §6.1, §8, §15, §16; api §7.4, §7.5

**Purpose.** For one product: where it is, the state of every copy, how it got there, how its fields differ, its variations, and its conflicts.

**Roles / capabilities.** view; Resync all copies / Resync this copy / Overwrite with source / Keep local changes: operate; Exclude from this store: rules; conflict Apply: resolve.

**Layout.**
1. Product header card: image, tags (Primary product · type and variation count · status), name (`h2`), "SKU · Source <store>, product ID (edit on <store> ↗) · Global ID · Source version". Actions: "View log" (tertiary), "Compare with all copies" (secondary), "Resync all copies" (primary).
2. Summary: Destinations ("4 eligible · 1 excluded"), In sync, Modified copy, Retrying, Needs admin (each with the store names).
3. In-page `TabPanel`: Relationship · Field comparison (count of differences) · Variations (count) · Conflicts (count).

**Tab: Relationship.** Diagram: source card (store, host, product ID, version + time, price, stock, images) → lines → one button per destination (name, copy pill, meta line, local ID). Line style (solid / dashed / dotted) is a secondary cue; the pill carries the meaning. Legend lists the states. Selecting a destination (`aria-pressed`) fills the "Copy details" card (local ID, source product, last successful sync, applied version, rule set, note) with actions by state: retrying/needs admin → "Open failure"; modified → "Overwrite with source" (tier 2: lists the fields that will be overwritten) and "Keep local changes"; always "Resync this copy" and "Exclude from this store". Next to it, "Distribution timeline": every event for this product, oldest first, coloured dot + plain sentence + time.

**Tab: Field comparison.** Table: Field (name + key in mono), Controlled by (tag), source column, one column per destination. Cells that differ from the source get a pale yellow background **and** a pill with the reason (Modified, Local only, Pending, Failed). "Show differences only" checkbox. Description values are `wp_kses_post` previews only.

**Tab: Variations.** "Each variation is matched by its global ID, falling back to SKU." Table: Variation (attribute values), SKU, Regular price, Stock (source), then one column per destination with a pill holding the local ID or the state ("Queued").

**Tab: Conflicts.** For each open conflict: pill "Conflict", context line (product, variation), heading ("Regular price was changed on 2 stores within 6 seconds"), the field rule in words and why it is waiting. Option cards (radio): "Keep the source value" (value, store, user, time, "Matches the field rule" pill), "Use the <store> value", "Enter another value" (input with the field's own validation). Result notice describes the outcome in words ("€129.00 on every store. The Northwind EU change is undone and kept in the conflict history."). Footer: "Apply the same choice to the 3 other price conflicts from Northwind EU" checkbox, "Skip", primary "Apply".

**Actions & confirmations.** Resync all copies: tier 1 (counts per store; excluded stores listed as not affected). Overwrite with source: tier 2. Exclude from this store: tier 2 ("The copy stays on <store> but no longer receives updates. It is not deleted."). Conflict Apply: no extra modal (the cards are the preview); a stale conflict (`409 svmp_conflict_changed`) shows "Another admin resolved this conflict, or a newer change arrived. **Reload**".

**States.** Product not found / deleted: "This product is no longer in the network. It was deleted on <store> on <date>." Copy excluded: card says which rule ("Rule: Wholesale gets B2B categories only") with a link to it. Comparison fetch failure for one store (live snapshot unavailable): that column shows "Couldn't read Alpine Outlet (offline). Showing the last applied version 2." Loading per §4 (comparison can take a few seconds: per-column spinners).

**Responsive.** Diagram becomes a vertical list (source card, then destination buttons) at ≤ 1000px. Comparison table scrolls horizontally with the Field column sticky.

**Accessibility.** Destination buttons expose state via text and `aria-pressed`; the diagram lines are decorative (`aria-hidden`). The comparison table has `scope` on headers; differing cells include the reason in text. Conflict options are a radio group with a legend naming the field.

**Data.** `GET admin/products/{gpid}`, `GET admin/products/{gpid}/comparison?site_id=&only_differences=`, `GET admin/products/{gpid}/timeline`, `POST admin/products/{gpid}/resync`, `POST admin/products/{gpid}/reconcile`, `POST admin/products/{gpid}/exclusions`, `GET admin/conflicts?gpid=`, `GET admin/conflicts/{id}`, `POST admin/conflicts/{id}/resolve` (with `base_state_hash`).

**Polling.** Header, copies and timeline 15 s; comparison on demand only.

**Acceptance criteria.**
- [ ] Every copy status from canonical §6.1 can be shown, with pill and note.
- [ ] Field comparison never shows unsanitised HTML.
- [ ] Resolving a conflict sends the value to the source; the timeline then shows source version v+1 reaching every copy (§8).
- [ ] "Use the <store> value" and "Enter another value" explain that the result becomes the new source value.
- [ ] Excluded copies say which rule excluded them and are never shown as failures.

---

### S14 Conflicts list — Not yet mocked

**Related spec:** canonical §8, §15 (two-way); api §7.4

**Purpose.** Work through all conflicts in one place, oldest first.

**Roles / capabilities.** view; resolve.

**Layout.** Products → Conflicts view. Views: Open · Resolved (180 days) · All. Filters: store, field. Table: Product (link to the Conflicts tab of S05, opened on that conflict) · Field · Values (each candidate: store tag + value, source first) · Policy ("Source wins; ask if older") · Detected (time) · Held changes (count) · State pill (Conflict / Resolved). Row actions: Review · Keep source value (quick resolve, tier 1) · Skip.

**Bulk.** "Keep the source value" for selected conflicts of the same field (tier 1, counts per store). Mixed fields cannot be bulk-resolved; the dialog says so.

**States.** Empty open view: "No conflicts are waiting. Conflicts only happen on two-way fields and stock set changes." Resolved rows show who resolved, the chosen value and the losing values.

**Data.** `GET admin/conflicts`, `GET admin/conflicts/{id}`, `POST admin/conflicts/{id}/resolve`.

**Acceptance criteria.**
- [ ] Only fields in a two-way relationship's `incoming_fields` and `stock.set` ever appear (§8).
- [ ] Bulk resolve uses one `base_state_hash` per conflict and reports any that changed.
- [ ] Resolved conflicts keep the losing values visible for 180 days.

---

### S07 Websites and S16 Connect website wizard

**Artboard:** `Websites.dc.html` · **Related spec:** canonical §2, §7 (heartbeat), §9.1, §9.4, §9.5, §12; api §7.6

**Purpose.** See every connected store, test it, pause or enable it, connect new stores and disconnect safely.

**Roles / capabilities.** view; Test connection, Sync toggle (pause/enable): operate; Connect / Reconnect / Disconnect / Rotate key / Settings changes: connections.

**Layout.**
1. Page head: "Websites" + `page-title-action` "Connect website"; description "Each store connects once, to this hub. Adding a store never changes the other connections."; right: views Cards · List.
2. Network map card: hub tile in the centre (name, "This site · Hub role", versions, "Server cron: on ✓"), stores on both sides with status pills; connector lines solid for healthy, dashed for problems (secondary cue). Legend. Header text: "6 connections instead of 15 store-to-store links."
3. Cards view (grid, min 320px): one card per store + a dashed "Connect another store" card.
4. List view: table with Website (row actions: Test · Logs · Settings · Disconnect), Site ID, Status, Plugin, Environment, Heartbeat, Primary, Synced, Pending, Failed, Success, Last sync.

**Store card.** Header: name, `host · site_id` (mono), status pill. Body: Primary, Synced copies, Success, Pending, Failed (red text only when > 10, the number stays readable), Heartbeat; 24-hour health strip; tags (Plugin version, WC · PHP, direction "Sends + receives" / "Receives only", "Plugin update available" pill when older than the hub's supported minor, §12); "Last successful sync"; problem notice (`notice-error`, what/why/what-to-do); connection test results when run (Reachable over HTTPS + ms, Signature, Clock difference, WooCommerce version · HPOS, Background runner) each with a pill. Footer: "Test connection" (secondary small), "Reconnect" (primary, only when keys are revoked or re-pair is required), "Logs", "Settings", spacer, Sync `ToggleControl` (`aria-label="Sync enabled for <store>"`), icon button "Disconnect <store>".

**Site states.** See §8.5.4.

**S16 Connect website wizard (Modal, 720px, 4 steps).**

| Step | Content | Validation / behaviour |
|---|---|---|
| 1. Store & code | Instructions for the store side ("install and activate Svmpforge Product Sync, open WooCommerce → Product Sync → Connection, choose *Join a network as a store*, and copy the one-time code"). Fields: Store URL (`type=url`), One-time connection code (mono). Help texts on HTTPS and on the code (15 minutes, single use, exchanged for a signing key that is never shown again, no WooCommerce REST API keys needed). | URL must be HTTPS (unless the dev constants allow HTTP), valid per `wp_http_validate_url`; code accepts paste with or without dashes, case-insensitive, trimmed (WCAG 3.3.8: paste allowed, no transcription test). Wrong or expired code → one message: "The connection code is not valid or has expired. Create a new code on the store and try again." Rate limit hit → "Too many attempts. Try again in N minutes." |
| 2. Check | Checklist with pills: Reachable over HTTPS, Product Sync plugin version (compatible), WordPress / WooCommerce / PHP, HPOS compatibility, Code exchanged for signing key, Signed test request both ways, Clock difference, Background runner. Warnings (for example WP-Cron only) as `notice-warning`. | Each check shows a spinner while running; a failed check stops the wizard with its own what/why/what-to-do and a "Check again" button. Version too old → E5003 text with "Update the plugin on the store first". |
| 3. Permissions | Send products / Receive products / (local edits handled by relationships, see §12) · Rule set select · Stock for linked products select. | — |
| 4. Preview | "First sync preview (nothing has been changed yet)": Will be created, Linked by SKU, Excluded by rules, Need review (duplicate or ambiguous SKUs). Info notice about background batches. | Primary "Start first sync" creates the store **and** an initial-sync job (S22). A secondary "Connect without syncing" finishes without a job. |

Reconnect uses the same wizard with step 1 pre-filled (URL read-only) and keeps the `site_id` (re-adopt, §9.1).

**Disconnect modal (tier 3).** Title "Disconnect <store>?"; "The store stops sending and receiving changes. Choose what happens to its products:" radios: Keep received products as normal products (recommended) · Set received products to Draft on that store · Transfer its primary products to another store as the new source (with a store select). Error notice with consequences and counts ("Its 87 pending changes are cancelled and recorded in the audit log. Copies of its products on other stores remain, but will no longer be updated."). "Type the store name to confirm" field. "Disconnect store" (primary destructive) stays disabled until the typed name matches.

**Other actions.** Sync toggle off = pause the store's lane (tier 1: "Pause sync for Summit Wholesale? Changes for it are queued and delivered in order when you turn sync back on."). Rotate key: tier 1 (explains the 10-minute grace period).

**States.** No stores yet: network map hidden; a `Placeholder` "Connect your first store" with the 3-step explanation and the primary button. Suspected copy (§9.5): card in `dead` state "Suspected copy of <store> (address changed to staging.example)" with actions "Re-pair" and "Confirm the move". Re-pair required (E2009): card with "Re-pair" primary.

**Responsive.** Network map becomes a vertical list (hub tile first) at ≤ 782px. Cards one per row.

**Accessibility.** The network map has a text alternative (a visually hidden list "Northwind Main: online …"). Test results are in a `role="status"` region. The toggle has a visible label "Sync" and an accessible name including the store.

**Data.** `GET admin/sites`, `GET admin/sites/{id}`, `POST admin/sites` (connect), `POST admin/sites/{id}/preview`, `PATCH admin/sites/{id}`, `POST admin/sites/{id}/test`, `POST admin/sites/{id}/pause|enable`, `POST admin/sites/{id}/disconnect` (`copies`, `confirm_name`; **gap: the "transfer primary products" option is not in the API**), `POST admin/sites/{id}/rotate-key`.

**Polling.** 30 s / 60 s; test results are on demand.

**Acceptance criteria.**
- [ ] The connection code is never displayed back after submission and never logged.
- [ ] A revoked key shows "Reconnect" on the card and links from failures to it; after reconnecting, held changes drain without manual retry (§7).
- [ ] "Disconnect store" is disabled until the exact store name is typed; the server re-checks it.
- [ ] Offline means "no contact for 3 minutes **and** a failed probe"; missing heartbeats with successful probes show "Background runner may be missing" instead (§7).
- [ ] Wizard step 4 makes no writes; numbers match `POST admin/sites/{id}/preview`.

---

### S26 Health

**Artboard:** `Health.dc.html` · **Related spec:** canonical §7, §18.3, §18.4

**Purpose.** For each destination: how it responds, how much the hub is sending and why, what is waiting, and what to do.

**Roles / capabilities.** view; Run connection test: operate; Change limits → S25 (rules).

**Layout.** Page head "Destination health" + "Updated 4 s ago from the server"; time window select (Last 15 minutes, Last hour, Last 24 hours). Views (secondary): Destinations · Logs (S12) · Audit log (S36). Table (one row per store, selectable): Store (name, runner type), Connection (pill + contact line), Response time p50 / p95, Errors (% with reason, red text only as an extra cue), Capacity now ("10 · 1 of 25 · 3" + small bar), Store load ("memory 88% · queue 41"), Backlog live / bulk / reconcile, Last success, Latency sparkline (15 bars). Detail card for the selected store: "<store>: details — Why the hub is sending at this speed": Circuit, Batch · parallel (limits), Latest speed change, Load hints from the store (`q=41; t=1,900 ms; m=88%`), Background runner on the store, Clock difference; "What to do" notice; actions "Run connection test", "Change limits", "View failures".

**States.** Healthy store: success notice "Nothing. The store is healthy." Circuit open: error notice with probe interval and held count. All per §4.

**Accessibility.** Sparklines have `aria-label` ("Granite Peak Supply latency trend, rising in the last 6 minutes"); the numbers they summarise are in the p50/p95 column. The selected row uses `aria-current`.

**Data.** `GET admin/lanes` (state, circuit, concurrency) **(gap: capacity now/max, batch size, latency p50/p95, error rate, load hints, backlog by priority, runner type, clock skew — extend `admin/lanes` or add `GET admin/health`)**; `POST admin/sites/{id}/test`.

**Polling.** 15 s / 60 s.

**Acceptance criteria.**
- [ ] "Capacity now" equals the lane's current AIMD values and changes only when the server's values change (§18.4).
- [ ] Every non-healthy store has a "What to do" text with at least one action.
- [ ] Backlog shows the three priority classes separately (§18.3).

---

### S24 Relationships & per-store rules

**Artboard:** `Relationships.dc.html` · **Related spec:** canonical §15, §16, §8

**Purpose.** Decide which store may send which changes to which store, one-way or two-way, and override network rules for one destination.

**Roles / capabilities.** view; edit and save: rules; Pause relationship: operate.

**Layout.**
1. Page head: "Relationships & per-store rules" + `page-title-action` "Add relationship" (opens S23 steps 1–4 without a job); description explaining that network defaults live in Settings → Rules and that anything here overrides them for one destination only.
2. Matrix card "Who can send updates to whom": rows send, columns receive; cells "→ one-way", "⇄ two-way" (link, opens that relationship), muted reverse cells describing two-way incoming fields ("⇄ stock, short description"), blank = no relationship, "–" on the diagonal. Help example under it.
3. Relationship editor card: title "Northwind Main ⇄ Granite Peak Supply", `rel_…` ID, status; mode pill (One-way / Two-way) and "Pause relationship". In-page `TabPanel`: Direction & mode · Fields · Products · Stock, prices & media · Impact preview. Footer: "Status: Active · last changed by Dana Reyes, Oct 16 08:55", Discard, "Preview impact" (secondary), "Save relationship" (primary).

**Tabs and fields.**

| Tab | Fields | Notes |
|---|---|---|
| Direction & mode | Mode radio cards (One-way / Two-way with plain explanations); summary table (Direction · Allowed updates, incl. "New products created on <store> stay on <store>…"); One-way: Local edits select; Two-way: "Fields <store> may send back" checkboxes, "Conflict rule for these fields" select (Source wins; if the source change is older, ask (default) · Always ask · Latest change wins (not recommended)) with help on why latest-wins is never default | Default `local_edit_policy` = `protect_excluded_only` (D-29) |
| Fields | Notice "Excluded fields are never overwritten or cleared…"; table: Field, Applies to, On <store> (Sync / Exclude (keep store value) / Map…), Controlled by, Rule source tag (Inherited (global) · Overridden for this destination · Locked by product setting, §16) | Only applicable fields with adapters |
| Products | Product types (with "Overridden for this store" tag), Exclude-if chips (inherited ones labelled), Only-include-if chips, "+ Add condition"; live match count ("Matches 96,310 of 100,000 eligible products") and what happens to products that stop matching | Same builder as S15 |
| Stock, prices & media | Inventory (shared / source-authoritative / independent), Prices (with price rule), Images (main + gallery / main only / none), Categories, tags and attributes (map rules) | Each select shows "Overrides the network default (…)" help when different |
| Impact preview | Warning notice with counts of products whose values would change and which fields stay as they are | Computed on the server |

**Actions & confirmations.** Save: tier 2 when the change overwrites destination data (mode change, field from excluded to synced, two-way field added; §15 "Overwrite warnings"): modal "Save changes to this relationship?" · "New product changes follow the new rules immediately. Existing copies are only updated when you also start the background job below." · checkbox "Also start 'Apply rules to existing copies' (1,240 products, bulk priority)" · Cancel / Save. Saves that only exclude fields are tier 1. Unsaved changes trigger the standard "Leave site? Changes you made may not be saved." prompt.

**States.** No relationships: matrix empty state "No relationships yet. Stores only exchange products along relationships. **Add relationship**". Draft relationship (`status = draft`): pill "Draft" and "Activate" button.

**Responsive.** The matrix scrolls horizontally with the first column sticky; at ≤ 782px it is replaced by a list "From Northwind Main: → Northwind EU (one-way), ⇄ Granite Peak Supply (two-way)…".

**Accessibility.** Matrix is a real table with row and column headers; arrows are accompanied by words ("one-way"). Tabs are `TabPanel` with arrow-key navigation.

**Data.** **(gap)** `GET admin/relationships`, `GET/PATCH admin/relationships/{id}`, `POST admin/relationships`, `POST admin/relationships/{id}/preview`, `POST admin/relationships/{id}/pause|resume`; `POST admin/rules/preview`; apply-rules job via `POST admin/jobs` (type `apply_rules`).

**Acceptance criteria.**
- [ ] Two-way requires an explicit choice of incoming fields; the default list is empty except stock deltas (§15).
- [ ] Every field row shows its rule source label.
- [ ] Saving never back-fills existing copies unless the apply-rules job is explicitly started (§16).
- [ ] Changing mode or re-including a field shows counts before saving.

---

### S25 Performance

**Artboard:** `Performance.dc.html` · **Related spec:** canonical §18.1–§18.5, §20

**Purpose.** Make sure the hub has a real background runner, keep live changes ahead of bulk work, and protect every store from overload.

**Roles / capabilities.** view; edit and save: rules.

**Layout.**
1. "Background runner on this hub" card with health pill: Runner, Last run, WP-Cron, Action Scheduler (batch, time limit), Watchdog (interval, stalled jobs recovered today); a copyable code block with the recommended systemd unit (`wp svmp worker --max-runtime=300 --memory-limit=256M`) and the **cron loop mode** fallback (`* * * * * flock -n /tmp/svmp.lock wp svmp worker --max-runtime=55`); help about shared hosting without server cron.
2. "Priorities": Reserved for live changes, Media, Reconciliation selects with help ("With 3 slots, bulk jobs use at most 2…").
3. "Per-store limits": Adaptive speed control `ToggleControl` in the header; table: Store (name, host), Preset select, Batch size (max · **now**), Parallel requests (max · **now**), Requests / min, Quiet hours (bulk paused), Status pill; preset reference tiles (Shared hosting 10 · 1 · 30; Managed WordPress 25 · 2 · 120; VPS / dedicated 50 · 4 · 300). Choosing "Custom" reveals number inputs.
4. Grid: "Adaptive speed control" explanation list | "Safety budgets on each store": Time per request, Memory per request, Hub outbound requests (total), Incoming events per store.
5. Footer row: "Reset to defaults" (tertiary, tier 1), "Save settings" (primary).

**Validation.** Batch size 5–`max_batch` (≤ 100), parallel 1–10, RPM 1–1,000, quiet hours as two times in the store's time zone (start ≠ end; wraps midnight allowed), time budget 5–55 s, memory stop 50–90%. Inline errors with `aria-invalid`.

**States.** Runner warnings: plain per-minute `wp action-scheduler run` detected → `notice-warning` "This runner works, but cannot meet the realtime latency target. Use `wp svmp worker --max-runtime=55` in the cron entry." (canonical §18.1); no runner for > 3 min → `notice-error` with the impact on jobs. Adaptive off → status column shows "Fixed limits (adaptive off)".

**Data.** `GET admin/system` (runner), settings keys for priorities, presets, budgets **(gap: not in `admin/settings` schema)**, `GET admin/lanes` for "now" values.

**Acceptance criteria.**
- [ ] "Now" values come from the lanes, never from the form.
- [ ] Saving a limit below the current "now" value takes effect on the next batch and is shown in Health.
- [ ] The runner card distinguishes systemd worker, cron loop mode, plain Action Scheduler cron (warning) and WP-Cron only (error on a hub).

---

### S15 Settings: network rules & exclusions

**Artboard:** `Rules.dc.html` · **Related spec:** canonical §5.3, §8, §15, §16; api §7.7

**Purpose.** Set the network defaults that every relationship inherits: product types, fields and ownership, exclusions, mapping, routing, deletion, stock and conflicts. Every save creates a new, versioned rule set.

**Roles / capabilities.** view; edit: rules.

**Layout.**
1. Settings sub-navigation (Rules & exclusions · Retries · Notifications · Roles & permissions · Advanced).
2. Page head: "Settings: network default rules & exclusions" + description (overrides live in Relationships; saves apply to new changes only; use "Apply rules to existing copies" for existing products); right: scope select (Network defaults / Overrides: <store>) and "Version history".
3. In-page jump links (`subsubsub` anchors): Product types · Fields · Exclusions · Mapping · Routing · Stock, deletion & conflicts.
4. Cards, in that order.
5. Sticky "Unsaved changes" bar at the bottom ("Saving creates rule set version 15"; Discard · Preview impact · Save rules).

**Cards.**

| Card | Content |
|---|---|
| Product types | Toggle cards per type with slug and note. Unsupported types (Subscriptions, Product Bundles, Composite Products, Bookings) are shown disabled with "Not supported in v1" so users know why. |
| Fields & ownership | "19 of 25 WooCommerce product fields are synchronized". Table: Field (name + keys), Sync toggle, Controlled by select (Source store / Master store / Conflict rule; disabled when off), Local edits on copies pill (Overwritten by source · Locked · Allowed · marked Modified · Not synced), Notes. Turning a field on shows the overwrite warning with counts. |
| Exclusions | Header button "Add exclusion" opens the builder: **If** condition (Product category, Product tag, Brand, Product type, SKU matches pattern, Specific products, Status, Catalog visibility, Stock status, Shipping class, Custom field (allow-listed)) + operator + values (`FormTokenField` with search) + "+ And"; **Then** (Don't sync the product / Don't sync these fields… / Sync, but keep as Draft) **to** stores; live preview "matches 311 products (1,204 copies). 86 existing copies will stop receiving updates. They are not deleted."; Cancel · Preview affected products · Add exclusion. Rule list: toggle, name, scope tag, "If … → …" sentence, product count. Info notice about per-product exclusion on the edit screen. |
| Mapping | Table: Data (categories, tags, brands, global attributes, custom attributes, tax classes, shipping classes), Match by, If missing on the destination (select), Custom mappings (link with count). Tax classes are never created automatically (text explains why). |
| Routing | Matrix of checkboxes (rows send, columns receive); receive-only stores labelled; each checkbox `aria-label="Send from <A> to <B>"`. |
| When a source product is deleted | Radio cards: Do nothing · Move copies to Trash when the source is trashed; restore when restored (Recommended pill) · Ask for approval · Mirror the source exactly, including permanent deletion (shows an error notice; saving with it is tier 3). |
| Stock & conflicts | Stock model, Conflict rule (default), Conflict window, Prices between stores with different currencies (no automatic conversion). |

**Validation (api §7.7).** ≤ 500 exclusion rules, ≤ 20 conditions per rule, ≤ 3 nesting levels; SKU patterns are globs (`*`, `?`), ≤ 64 characters, no regular expressions; meta keys must be in the allow-list; rule names 1–80 characters, unique. `POST admin/rules/validate` errors are mapped to fields by `path`.

**Actions & confirmations.** Save: tier 1 normally; tier 2 when the preview shows overwrites; tier 3 for the "mirror permanent deletion" policy. `409 svmp_rules_stale_base`: "Someone else saved rule set version 15 while you were editing. **Review their changes**" (opens a diff). Version history: list of versions with author, comment, active flag, "Restore" (creates a new version; tier 1).

**States.** Loading: card skeletons. Read-only users: no toggles, values as text, no save bar.

**Accessibility.** The sticky save bar must not cover the focused element (WCAG 2.4.11): add bottom padding equal to its height and scroll focused fields into view above it. Toggles are `ToggleControl` with visible labels or `aria-label`s naming the field.

**Data.** `GET admin/rules`, `GET admin/rules/versions`, `GET admin/rules/versions/{version}`, `POST admin/rules/validate`, `POST admin/rules/preview`, `POST admin/rules`, `POST admin/rules/versions/{version}/restore`.

**Acceptance criteria.**
- [ ] Every save creates a new version and records author and comment; restore creates another new version.
- [ ] Enabling a field shows the number of products and stores whose values would be overwritten before saving.
- [ ] Excluded products are labelled "Excluded (<rule name>)" everywhere, never "Failed".
- [ ] Unsupported product types cannot be enabled and say why.

**Implemented [P] (0.14.0-beta.4) — Reset Product Sync.** Below the network settings (not on a store's scope) a **Reset Product Sync** card says what a reset does here ("Disconnects all N connected websites and resets them too, then deletes all Product Sync data… Products, images and categories stay.") with a destructive **Reset everything…** button. Its dialog lists the websites by name, what is deleted and that products stay (linked again by SKU later), and keeps **Reset everything** disabled until `RESET` is typed. While it runs: "Resetting the connected websites first, then this one…". The result dialog lists each website as *disconnected and reset* or *did not answer — reset it on that website too*; **Start again** reloads onto S35. The same card (`S.ResetCard`, `GET/POST admin/reset`, api-specification §7.18) is on a store's Website Connections screen (S31: "Disconnects this website from its Hub (url)…") and, when old data is left on a site that is not set up, on S35. Only for users with `manage_options` and `svmp_manage_connections`.

---

### S13 Settings: Retries — Not yet mocked

**Related spec:** canonical §7, §8, §10 (inbox retention); api §7.11

**Purpose.** Adjust retry and circuit behaviour within safe limits, and understand the resulting horizon.

**Roles / capabilities.** view; edit: rules.

**Layout.** Card "Automatic retries": Attempts (`RangeControl` or number, 1–15, default 8) with a live, plain readout "8 attempts over about 4 h 15 m (1, 2, 4, 8, 16, 32, 64, 128 minutes, ±20%)"; 15 shows "about 19 h". A fixed line: "Always shorter than the 30-day inbox retention, so a retry can never apply a change twice." Card "When a store keeps failing": circuit breaker explanation (5 failures in 10 minutes, probe every 2 minutes) as read-only text in v1. Card "Conflicts": conflict window (5–600 s, default 30 s). Card "Reconciliation schedule": off / nightly / weekly + hour. Card "Operational retry tools": links to Failures views ("Retry all eligible", "Needs admin by category").

**Data.** `GET/PATCH admin/settings` (`retry.max_attempts`, `conflict.window_s`, `reconcile.schedule`, `reconcile.hour`).

**Acceptance criteria.**
- [ ] The horizon readout is computed from the canonical backoff table, including the 128-minute cap after attempt 8.
- [ ] Values outside the allowed ranges cannot be saved; the error names the range.
- [ ] Changing attempts does not change retries already scheduled (stated in help text).

---

### S19 Notifications — Not yet mocked

**Related spec:** canonical §13; api §7.10, §11

**Purpose.** Tell the right people when something needs attention, inside and outside WordPress, without noise.

**Roles / capabilities.** Panel: view (each user sees the network notifications). Channels: connections.

**Notification panel.** Header bell opens a `Popover` / `Dropdown` panel (360px; full screen at ≤ 782px): list of notifications newest first (severity pill: Critical (dead), Warning (pend), Info (proc); title; one-line body; time; link), "Mark all as read", "Notification settings". Unread items are marked by a dot **and** bold title **and** "Unread" in the accessible name.

**Settings → Notifications.** Channel list table: Name, Type (Email, Slack, Teams, Webhook), Events (count), Minimum severity, Throttle, Enabled toggle; row actions Edit · Send test · Delete (tier 1). "Add channel" opens a `Modal` with: type, name, recipients (emails, comma-separated, validated) or URL (HTTPS, write-only: once saved it is shown masked "https://hooks.slack.com/…/****"), signing secret (webhook; write-only, "Replace secret"), events checkboxes (site offline > 15 min, site recovered, needs-admin count increased, key revoked or identity mismatch, conflict created, reconciliation drift above a threshold (with threshold field), daily digest (with time)), minimum severity. Note: "Each event type is sent at most once per hour per store." Test result shown inline (`role="status"`).

**States.** No channels: "Notifications are only shown inside WordPress. Add an email or chat channel to be told when you're away." Test failure: what/why/what-to-do with the HTTP status.

**Data.** `GET admin/notifications`, `POST admin/notifications/{id}/read`, `POST admin/notifications/read-all`, `GET/POST admin/notification-channels`, `PUT/DELETE admin/notification-channels/{id}`, `POST admin/notification-channels/{id}/test`.

**Polling.** Unread count is included in the active-jobs / feed responses (no extra polling) **(gap: add `unread_notifications` to a polled payload)**.

**Acceptance criteria.**
- [ ] Secrets are never returned to the browser after saving.
- [ ] Every delivery of a notification is visible in the audit log (category `notification`).
- [ ] Throttling is explained in the UI and matches §13.

---

### S20 Settings: Roles & permissions — Not yet mocked

**Related spec:** canonical §9.6

**Purpose.** Show which WordPress roles hold which Product Sync capabilities, so an administrator can check least privilege.

**Roles / capabilities.** `manage_options` (administrators).

**Layout.** Explanation paragraph. Matrix table: rows = the six capabilities (UI name + slug + what it grants), columns = roles present on the site (Administrator, Shop manager, others); cells = "Yes"/"No" text with ✓ / – glyph. Read-only in v1: a notice says "Capabilities are added on activation and can be changed with a role editor plugin or the `svmp_capabilities_map` filter." A "Check a user" search (user picker) lists that user's effective Product Sync capabilities.

**Open decision.** Whether v1 offers editing here (needs `promote_users` and an audit entry) — see `ui-concept.md`.

**Data.** **(gap)** `GET admin/capabilities` (map per role, filtered), `GET admin/capabilities/user/{id}`.

**Acceptance criteria.**
- [ ] The matrix reflects the effective capabilities after `svmp_capabilities_map` filtering.
- [ ] `svmp_view_audit` is shown as granting access to IP addresses (personal data).

---

### S12 Global logs — Not yet mocked

**Related spec:** canonical §9.6 (audit), §10 (retention); api §7.8

**Purpose.** Find any log line across the network for support and diagnosis, and export it safely.

**Roles / capabilities.** view; export: view (audit-logged).

**Layout.** Health → Logs. Filters: search (≤ 100 chars), level (Error, Warning, Info, Debug), store, event ID, delivery ID, Global ID, `SVMP-E` code, request ID, date range; saved filters. Table: Time (site time zone, with `<time datetime>`), Level pill (Error = fail, Warning = pend, Info = proc, Debug = paus), Store, Message, IDs (event, delivery, request; mono, copy buttons), "Details" toggle that expands the redacted context JSON. Export CSV (current filters; > 100,000 rows → "Narrow the date range to export. The limit is 100,000 rows.").

**States.** Debug logging on: warning notice "Debug logging is on until 14:30 tomorrow. It turns itself off after 24 hours." Empty filter result per §4.2.

**Data.** `GET admin/logs`, `GET admin/logs/export`.

**Acceptance criteria.**
- [ ] Context is always redacted; no secrets or customer personal data appear.
- [ ] Exported cells starting with `=`, `+`, `-`, `@`, tab or CR are prefixed (CSV-injection protection).
- [ ] Each export creates an audit entry.

---

### S36 Audit log — Not yet mocked

**Related spec:** canonical §9.6, §10; api §7.9

**Purpose.** Answer "who changed what, when, from where" for rules, connections, pauses, retries, resolutions, settings and exports.

**Roles / capabilities.** `svmp_view_audit` (canonical §9.6). Note: api §7.9 currently requires connections instead; the canonical spec wins (§13).

**Layout.** Health → Audit log. Filters: user, action (enum list in plain words: "Rules saved", "Store connected", …), object, date range. Table: Time, User, IP (or truncated / hidden per `audit.ip_mode`), Action, Object (link), Change ("Before → After" summary; "Details" opens a side-by-side JSON diff). Export CSV (audit-logged). Read-only; there is no edit or delete.

**Acceptance criteria.**
- [ ] Only users with `svmp_view_audit` can open it; the tab is not rendered otherwise.
- [ ] Before/after values are shown for every rules, settings and connection change.
- [ ] IP display follows `audit.ip_mode`.

---

## 6. Store-side native touchpoints

These are rendered by PHP on every store (Node role), using WordPress core markup and classes so they look exactly like the rest of the Products screens.

### S28 Products list touchpoints

**Artboard:** `Products.dc.html` · **Related spec:** canonical §6.1 (copy statuses), §14, §16

**Purpose.** Let store staff see and act on sync status without leaving the WooCommerce Products list.

**Roles / capabilities.** Column and filter: view. Row action "Resync" and bulk "Resync now": operate. Bulk "Don't sync" / "Sync again": rules. Users without view see the normal Products list with nothing added.

**Additions (and nothing else changes).**

| Addition | Detail |
|---|---|
| Admin notice | `notice-warning is-dismissible`: "**Product Sync:** 2 products on this store need attention. **View in Product Sync**. Products received from other stores are marked "Received" and can only be edited where the network rules allow it." Dismissal stored per user until the count changes. |
| Column "Product Sync" (after Categories) | Role + status pill + detail line. Examples: "Received · in sync" / "From Northwind Main · 2 min ago"; "Primary · sent to 4 stores" / "All copies in sync"; "Primary · 1 store retrying" / "Alpine Outlet offline · stock −2 held"; "Primary · 1 image failed"; "Received · modified here" / "short description edited locally"; "Needs admin" / "Attribute term "XXL" missing (E3204)"; "Received · update pending"; "Not synced" / "Product setting: Don't sync this product". |
| Filter dropdown (after stock status) | All sync statuses · Primary on this store · Received from other stores · Modified copies · Sync problems · Not synced (excluded) |
| Row actions | Resync · Sync details (opens S05 on the hub, or S30 product detail on a Node-only site) |
| Bulk actions (after a separator option) | Product Sync: Resync now · Product Sync: Don't sync · Product Sync: Sync again |
| Bulk result notice | `notice-success`: "3 products queued for resync. Copies will be updated in the background." / "3 products will no longer sync. Existing copies on other stores are kept, but stop receiving updates." / "3 products will sync again." |

**Performance rule.** The column reads only local meta and `svmp_local_map` for the rows on the page (one batched query); it never calls the hub during page render. Status older than 5 minutes shows its age.

**Accessibility.** The column header is a real `th`; the pill text is the accessible content; the detail line is plain text. Row actions follow core (visible on focus).

**Acceptance criteria.**
- [ ] Rendering the Products list with 100 rows adds at most 2 queries.
- [ ] The sync filter combines with core filters and pagination.
- [ ] "Don't sync" sets `_svmp_exclude` and writes a local audit entry; existing copies are not deleted.
- [ ] Without `svmp_view`, no column, filter, actions or notice appear.

**Implementation notes [P] (0.14.0-beta.1).**
- The column (before the date) renders this store's own state at once; the browser then asks the Hub through the store (`admin/store/products`, api-specification §7.5 and §6.6) and replaces pill and detail line with the network's view. The Hub is never called during page render, and a Hub that does not answer only leaves the network details out.
- "Don't sync" / "Sync again" write the product's own rules (`_svmp_product_rules.excluded`, sync-modes-and-field-rules §4.4) on products this store created; received copies are skipped and counted in the result notice ("follow their source"). Bulk actions and "Resync" need the operate capability; WordPress bulk menus cannot hold a disabled separator, so the three actions carry the "Product Sync:" prefix.
- The attention notice links "View in Product Sync" to the Hub's Products view "Needs attention" and is hidden for a day when dismissed. "Sync problems" filters the list to the same products.
- A variation's own failure shows on its product's edit screen (variation header), not as a separate list row.
- The toolbar shows "● Product Sync: connected" (S32), from the last heartbeat; "Hub not reachable" in red when it failed.

### S29 Product edit touchpoints

**Artboard:** `ProductEdit.dc.html` (Tweaks: `mode` = copy · primary) · **Related spec:** canonical §4, §5.3, §14, §15, §16

**Purpose.** On the product edit screen, show the product's sync role and status, protect source-controlled fields on copies, and allow per-product exclusion.

**Roles / capabilities.** Panel and meta box: view. Resync now: operate. "Sync this product" choices: rules. Unlink a copy: operate (recorded in the audit log).

**Additions.**

| Addition | Copy (received product) | Primary (product created on this store) |
|---|---|---|
| Notice under the title | `notice-info`: "**This product is received from Northwind Main.** Fields marked with a lock are controlled by the source store, and changes to them here would be overwritten. On this store you can edit: description, short description, categories and tags. **Edit on Northwind Main ↗**" (the editable list comes from the relationship's rules) | — |
| Source-controlled fields | Text inputs `readonly`, selects/checkboxes `disabled`, label suffixed "(locked)" plus help "Controlled by Northwind Main (source)." The lock is text + icon, never colour only. The server ignores submitted values for these fields regardless of the browser (§15 `local_edit_policy`). | Editable |
| Stock quantity | Editable under shared stock (an admin edit becomes `stock.set`, §5.3) with help "Shared stock across the network. Each sale or refund on any store is sent to the others as a + / − change."; read-only only under the source-authoritative model on a copy | Editable, same help |
| Product data tab "Product Sync" | Sync role (Received copy tag), Source (store, product ID, open ↗), Global product ID, Applied version and time, Locally modified fields, Updates: "Keep receiving updates" / "Stop updates and keep this product as a normal product (unlink)" with capability note | Sync role (Primary product tag), Global product ID, "Sync this product": To all eligible stores / Only to selected stores (store checkboxes) / Don't sync this product; Copies list (store + pill) |
| Variations | Each variation shows a status line under its attributes ("#8813 Charcoal, S · NW-HD-2041-CH-S · €89.00 · stock 14" + pill) | Same, with "2 of 4 stores pending" |
| Side meta box "Product Sync" | Status pill, "Received from **Northwind Main**", "Last update 2 minutes ago · version 3", buttons "Resync now", "View on hub ↗" | Status pill ("2 of 4 stores pending"), "**Primary** on this store · sent to 4 stores", problem summary line, same buttons |
| Help under the meta box | "Saving this product sends the change to the network in the background. Saving is never slowed down by other stores." | Same |

**Actions & confirmations.** Unlink: tier 3 (type the product name) because later source changes will no longer arrive. "Don't sync this product" on a primary with existing copies: tier 1 ("Existing copies on 4 stores are kept but stop receiving updates.").

**Accessibility.** Read-only fields remain focusable and readable by screen readers (`readonly`, not hidden); disabled selects get `aria-describedby` pointing at the lock help. The Product Sync tab follows WooCommerce's tab markup.

**Acceptance criteria.**
- [ ] On a copy, an edit to a locked field submitted by any means (form tampering, Quick Edit, REST) is not saved by the edit screen path and, if it slips through another channel, is reported as Drift (§15).
- [ ] Saving the product does not wait for any network request.
- [ ] The per-variation status line appears for every variation, including ones loaded by AJAX.
- [ ] Per-product exclusion choices map to `_svmp_exclude` and are shown on the hub as "Locked by product setting".

**Implementation notes [P] (0.14.0-beta.1).**
- The notice's editable list is worked out on the store from what the source has sent minus excluded and incoming fields, by product type (a variable product's prices live on its variations); more than six names read "every field without a lock". Under the allow policies nothing is locked and the notice says what happens to edits instead.
- Locks are a lock icon after the field's label (and on the categories, tags, brands and image boxes) with the tooltip "Controlled by …"; the SKU gets the help line. Each variation locks the fields its own source controls; when attributes are locked, the variation set is too (attribute selects, Remove, Generate variations, Add manually).
- The quantity help follows how stock is kept with each store (`stock` in api-specification §6.6): shared, taken from the source, independent, or mixed.
- Each variation's sync pill sits in the variation header (`woocommerce_variation_header`), so it is visible without expanding the variation, including variations loaded by AJAX.
- "Sync this product" is saved with the product (`woocommerce_admin_process_product_object`) and needs the operate capability, like the list's bulk actions. The store list comes from the Hub and is remembered on the store, so it shows even when the Hub is slow. Choosing "Don't sync this product" while copies exist asks for confirmation (tier 1).
- Unlink asks for the product name (tier 3, a typed name in the browser's prompt) and then asks the Hub to stop sending updates; the store changes nothing when the Hub does not confirm.
- "Resync now" follows the copies for a minute (polling with `fresh=1`), so the pill turns "In sync" by itself.

### S32 Notices, admin bar, Tools, Site Health, WP-CLI — Not yet mocked

| Touchpoint | Specification |
|---|---|
| Admin notices | Shown only to users with `svmp_view`, only on the dashboard, Products screens and Product Sync screens (not on every admin page), dismissible per user. Kinds: suspected copy (§9.5, error, not dismissible until resolved), re-pair required (E2009, error), encryption key missing on hub (error) or node (warning), plugin too old for the hub (E5003, error), background runner missing (warning), hub+node on one site (warning, once). Each uses the what / why / what-to-do pattern with one action link. |
| Admin bar item | "Product Sync" + status glyph and text: "Connected", "2 problems", "Paused", "Offline from hub". Dropdown: status line, "Open Product Sync", "Pause receiving" (operate). Rendered from cached local state (no remote call). Hidden on the front end unless the user enables it in Screen Options of the Product Sync page. |
| WooCommerce → Status → Tools | "Product Sync: run reconciliation for this store", "Product Sync: clear local caches", "Product Sync: re-send pending outbox". Each with the standard description and button. |
| Site Health | Tests: background runner present, encryption key constant set, HTTPS, clock skew with hub < 60 s, outbox backlog age < 15 min, inbox retention ≥ 30 days. Debug info section "Product Sync" with role, versions, site ID, hub host, runner type, last heartbeat (never keys). |
| WP-CLI | `wp svmp …` output follows the same vocabulary and status names as the UI. |

---

## 7. Node-local (store) screens

These run in the same React bundle on a site in the Node role. They use the same components and states as the hub screens.

### S30 Node-local dashboard ("This store") — Not yet mocked

**Related spec:** canonical §2, §5.3 (outbox), §6 (inbox), §9.6, §10

**Purpose.** Let a store's own staff see whether their store is connected and syncing, without access to the hub.

**Roles / capabilities.** view; Resync / Pause receiving: operate; Connection actions: connections.

**Layout.**
1. Connection notice if not connected / suspected copy / re-pair required (with the fix button).
2. Page head: "This store" + "Connected to hub.northwind.example · Updated 4 s ago".
3. Summary: Connection (pill + last heartbeat), Background runner (Server cron / WP-Cron only / missing), Outbox (changes waiting to send + oldest age), Inbox (changes applied in the last 24 h), Primary products on this store, Received products, Sync problems (link).
4. Card "Recent activity on this store" (sent / received / failed, last 20, from the local log).
5. Card "Products with problems" (local view of S28 Sync problems).
6. Products tab: the same list as the Products screen filter, inside the React app, with a local detail drawer per product (role, source, version, last apply result, modified fields; "Resync now", "View on hub ↗" only if the user also has hub access).

**States.** Not connected: `Placeholder` "This store is not connected to a hub yet. **Open Connection**." Hub unreachable: warning "Changes are saved in the outbox and will be sent when the hub is reachable. Nothing is lost." with outbox count and age.

**Data.** `GET admin/dashboard/metrics` (Node local), `GET admin/dashboard/feed`, `GET admin/connection`, `GET admin/local-products/{local_id}/status`, `POST admin/local-products/{local_id}/resync`, `PUT admin/local-products/{local_id}/exclude`, local product list **(gap: `GET admin/local-products` list)**.

**Polling.** 30 s / 60 s; paused when hidden.

**Acceptance criteria.**
- [ ] Works when the hub is offline (all data is local).
- [ ] Outbox age is visible and turns into a warning after 15 minutes.
- [ ] No hub-only data or actions appear.

### S31 Node: Connection — Not yet mocked

**Related spec:** canonical §9.1, §9.4, §9.5; api §7.6 (Node rows)

**Purpose.** Join a network, check the connection, rotate keys, pause receiving or disconnect, from the store side.

**Roles / capabilities.** view; Test, Pause receiving: operate; Generate code, Rotate key, Disconnect: connections.

**Layout.**
- Not connected: card "Join a network as a store": optional "Expected hub address" field; primary "Create connection code". Result panel shows the code once, large and monospace, grouped (`XXXX-XXXX-…`), with "Copy code" button, expiry countdown ("Valid for 14:52, single use") and "Revoke code". Text: "Enter this code on the hub under Websites → Connect website. It is shown only once." Generating a new code revokes the old one (stated).
- Connected: key-values (Hub, Site ID, Key ID, Connected since, Last heartbeat, Clock difference, Plugin compatibility); actions "Test connection", "Pause receiving" (toggle; tier 1), "Rotate key" (tier 1, 10-minute grace explained), "Disconnect" (tier 3, type the hub host).
- Suspected copy: error card with "Re-pair" and "Confirm the move" (explains both).

**Accessibility.** The code is selectable text plus a Copy button with a `role="status"` confirmation "Code copied". The countdown is not a live region (announce only at 1 minute left).

**Data.** `GET admin/connection`, `POST admin/connection/code`, `DELETE admin/connection/code`, `POST admin/connection/test`, `POST admin/connection/pause-receiving|resume-receiving`, `POST admin/connection/rotate-key`, `POST admin/connection/disconnect`.

**Acceptance criteria.**
- [ ] The code is shown once and cannot be retrieved again after leaving the page.
- [ ] Responses with the code are sent with `Cache-Control: no-store`.
- [ ] Disconnect states what happens to received products before confirming.

### S11 Node: Activity log — Not yet mocked

Same layout and rules as S12, scoped to this store's `svmp_node_log`. Rows with `category = 'audit'` (kept 365 days) are only shown to users with `svmp_view_audit` and are marked "Audit". Other rows are kept 14 days; the page says so. Data: `GET admin/logs`, `GET admin/logs/export` (Node role), `GET admin/audit` for audit rows.

### S35 First-run role setup — Not yet mocked

**Purpose.** After activation, choose what this site is: **Hub**, **Store**, or **Hub and store** (small networks; warning about attack surface and shared resources, canonical §2).

**Roles / capabilities.** `manage_options`.

**Layout.** Focused page, 3 steps: (1) Role radio cards with plain explanations and a recommendation ("Recommended: a dedicated WordPress + WooCommerce site with no storefront as the hub"). (2) Checks: PHP ≥ 8.1, WooCommerce ≥ 10.8, HTTPS, `SVMP_ENCRYPTION_KEY` (required on a hub: blocks Continue with copyable `define()` instructions; recommended on a store: warning), background runner (required on a hub: blocks Continue until detected, with "Check again"), object cache (info). (3) Next step: hub → "Connect your first store" (S07); store → "Create a connection code" (S31). The role can only be changed later through this wizard ("Change site role" in Settings → Advanced, tier 3).

**Data.** **(gap)** `POST admin/setup/role`, `GET admin/system`.

**Acceptance criteria.**
- [ ] A hub cannot be completed without the encryption key constant and a detected runner.
- [ ] The checks report the measured values, not only pass/fail.

**Implemented [P] (0.14.0-beta.4) — after a reset.** A site that was reset opens here with an info notice: "Product Sync was reset 5 min ago by Alex. Your products are still here. Connect your websites again to start syncing." (or "…reset by your Hub (url)…" when its Hub reset the network). The Reset card (S15 note) appears at the bottom when the site still holds old Product Sync data.

**Implemented [P] (0.12.0-beta.1) — the connection wizard and Website Connections.** The role cards moved behind an "Advanced" fold; the primary flow on every role is **Connect website**: a URL field, an automatic check (plugin present, roles, a "which website is the main one?" question only when both sites are fresh), an approval hop to the other site's own login (`authorize-application.php`, the WordPress application-password flow — credentials are typed only on the site they belong to), then a live step rail (Find → Prepare → Approve → Create the secure connection) to Connected. Preparation is automatic: `admin/setup/key` writes the Hub's wp-config.php line when the file is writable, roles are set by the wizard or by the pairing itself. A separate **WooCommerce → Website Connections** submenu opens the same app on `#/connections`: the connected-websites list (status, Test, type-the-name Disconnect) and the wizard. The store's code panel and the Hub's code form remain as the "connect with a code" fallback (`#/connections/code`, `#/websites/connect`). The returned approval is captured in memory, scrubbed from the address bar with `history.replaceState`, used for one `finish` call and revoked server-side.

**Implemented [P] (0.11.0-beta.1) — guided setup and pairing.** The first build is a single screen rather than a three-step wizard: two role cards (Store primary, Hub), gated on `svmp_manage_connections` (viewers see a read-only note). The Hub card embeds the key step inline — the suggested `define( 'SVMP_ENCRYPTION_KEY', … )` line is generated **in the browser** (never transmitted or stored), with Copy and *check again* (`GET admin/setup` reports `dedicated_key`); *Make this site the Hub* appears once the key is found. Choosing a role calls `POST admin/setup/role` and reloads into the role's navigation. The store connect flow (S31's job) lives on the "This store" screen: *Create connection code* shows the one-time code and the store's address with Copy buttons and the Hub-side steps, then polls `GET admin/connection` (which also completes a pending confirmation inline) until it flips to *Connected!* — so pairing finishes while the admin watches, with no WP-CLI and no cron dependency. The Hub side gains Websites → *Connect website* (address + code + re-adopt checkbox) which waits inline until the new site turns active. `hub_node` and the runner/object-cache checks wait for a later pass; checks shown today: key, https, Action Scheduler presence, versions.

---

## 8. Design system

The mockup stylesheet `docs/design/mockups/svmp-wp.css` is the reference for every value below. In the build, values come from `@wordpress/components` and WordPress admin CSS wherever possible; the plugin adds only the tokens marked "plugin".

### 8.1 Colour tokens

**Admin colour scheme.** All interactive colour comes from the WordPress admin colour scheme variables, so the plugin follows the user's chosen scheme:

| Token | Default (Fresh scheme) | Use |
|---|---|---|
| `--wp-admin-theme-color` | `#2271b1` | Primary buttons, links, focus ring, active tab bar, selected card border, toggles on |
| `--wp-admin-theme-color-darker-10` | `#135e96` | Hover / pressed |
| `--wp-admin-theme-color-darker-20` | `#0a4b78` | Active, strong borders |

**Greys (WordPress admin palette).**

| Token | Value | Use |
|---|---|---|
| `--wp-gray-900` | `#1d2327` | Body text, admin bar |
| `--wp-gray-800` | `#2c3338` | Table header text, submenu background |
| `--wp-gray-700` | `#3c434a` | Secondary text in tags, legends |
| `--wp-gray-600` | `#50575e` | Descriptions, key labels |
| `--wp-gray-500` | `#646970` | Muted text (minimum for text on `#f6f7f7`, see §11) |
| `--wp-gray-300` | `#a7aaad` | Separators, disabled glyphs, neutral chart bars |
| `--wp-gray-200` | `#c3c4c7` | Table and postbox borders |
| `--wp-gray-100` | `#dcdcde` | Card inner borders, progress track borders |
| `--wp-gray-50` | `#f6f7f7` | Striped rows, code blocks, secondary button background |
| `--wp-bg` | `#f0f0f1` | Admin page background, progress tracks |
| `--card-border` | `rgba(0,0,0,.1)` | `Card` outline (as `@wordpress/components`) |

**Semantic (WordPress notice colours).** `--wp-red #d63638` (error border, failure series), `--wp-red-dark #b32d2e` (error text, delete links), `--wp-yellow #dba617` (warning border, retry series), `--wp-green #00a32a` (success border, success series), `--wp-green-dark #008a20`, `--wp-blue-info #72aee6` (info border). Destructive buttons use `#cc1818` (`@wordpress/components` `isDestructive`).

**Plugin tokens.** `--svmp-diff-bg #fcf9e8` (differing cell), `--svmp-selected-bg #f0f6fc` (selected row/card), `.tag.src` (`#f0f6fc` / `#0a4b78` / `#c5d9ed`), `.tag.cpy` (`#edfaef` / `#005c12` / `#b8e6bf`), `.sample` badge (mockups only, never shipped).

### 8.2 Dark mode

There is no custom dark mode (proposed resolution of D-28, see `ui-concept.md`). The plugin follows WordPress admin colour schemes only: the admin bar, menu and `--wp-admin-theme-color` change; the content area stays light, as in WordPress core and WooCommerce. Status pills and chart colours are fixed and do not change with the scheme. Every screen is tested with the nine core schemes (Default, Light, Modern, Blue, Coffee, Ectoplasm, Midnight, Ocean, Sunrise); where a scheme's theme colour gives less than 3:1 against white (focus ring, toggle), the plugin adds a 1px `#1e1e1e` inner outline to keep the indicator visible.

### 8.3 Typography

| Role | Spec |
|---|---|
| Font family | System stack: `-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif` (WordPress admin). No web fonts. |
| Monospace | `Consolas, Monaco, monospace`, 12px: IDs (`gp_…`, `evt_…`, `site_…`, `job_…`), SKUs, codes, diagnostics, keys of fields |
| Base | 13px / 1.4em, colour `--wp-gray-900` |
| Page title | 23px / 400 / 1.3 (`.wp-heading-inline`) |
| WooCommerce header title | 14px / 600 |
| Card title | 14px / 600 |
| Modal title | 16px / 600 |
| Summary value | 24px / 400, `font-variant-numeric: tabular-nums` |
| Field label | 11px / 500 / uppercase / 0.02em letter-spacing (as `@wordpress/components` labels) |
| Help / small | 12px, `#757575` on white, `--wp-gray-500` on grey backgrounds |
| Numbers in tables | `tabular-nums`, right-aligned in numeric columns |

Text never goes below 11px. Uppercase is used only for field labels and never for sentences.

### 8.4 Spacing and layout

4px base grid. Values from `svmp-wp.css`:

| Element | Value |
|---|---|
| Page wrap | padding 20px 20px 60px; max-width 1600px; vertical gap 16px (12px 10px 40px at ≤ 782px) |
| Grid gap | 16px |
| Card header | padding 12px 24px; min-height 56px (16px side padding at ≤ 782px) |
| Card body / footer | 16px 24px / 12px 24px |
| Summary item | 16px 20px; min width 170px |
| Table cell | 8px 10px |
| Button heights | 36px default, 30px small (`size="small"` / compact); list-table controls 30px; ≥ 40px at ≤ 782px |
| Modal | 540px (720px wizards); header min-height 60px; body padding 20px 24px |
| Border radius | 2px (components), 3px (classic buttons, inputs), 4px (status pills) |

### 8.5 Status pill catalogue

Pills follow the WooCommerce `.order-status` pattern (rounded 4px, 2em line height, 12px text) and **always** contain a glyph and a text label. The glyph is decorative for assistive technology: implement it as `<span aria-hidden="true">` (or CSS `content: "\2713" / ""` with empty alt text) so screen readers read only the label.

**Base variants (match `svmp-wp.css`).**

| Class | Background | Text | Glyph | Code point | Meaning family |
|---|---|---|---|---|---|
| `.st.ok` | `#c6e1c6` | `#2c4700` | ✓ | U+2713 | Success, in sync, healthy |
| `.st.fail` | `#eba3a3` | `#570000` | ✕ | U+2715 | Failure, offline, missing |
| `.st.dead` | `#570000` | `#ffffff` | ⊘ | U+2298 | Needs admin, blocked, permanent |
| `.st.pend` | `#f8dda7` | `#573b00` | ◷ | U+25F7 | Waiting, pending, retry scheduled, held, slowed |
| `.st.proc` | `#c8d7e1` | `#003d66` | ↻ | U+21BB | Processing, running, info |
| `.st.conf` | `#dcd3f5` | `#3c2a7a` | ⇄ | U+21C4 | Conflict (reserved, never for anything else) |
| `.st.paus` | `#e5e5e5` | `#454545` | ‖ | U+2016 | Paused, cancelled, waiting phase |
| `.st.excl` | `#f0f0f1` + 1px dashed `#a7aaad` | `#50575e` | ∅ | U+2205 | Excluded, skipped, not synced |
| `.st.mod` | `#fbe5d6` | `#7a3300` | ✎ | U+270E | Modified copy, drift, changed outside sync |
| `.st.part` | `#f8dda7` | `#573b00` | ◑ | U+25D1 | Partial, completed with errors |
| `.st.det` *(proposed, not in svmp-wp.css yet)* | `#f0f0f1` + 1px solid `#a7aaad` | `#50575e` | ⊖ | U+2296 | Detached |

**8.5.1 Delivery statuses (canonical §6.1).**

| Status | Pill | Label |
|---|---|---|
| `pending` | pend | Pending (· "Queued (position 14)" in the next-retry column) |
| `processing` | proc | Processing |
| `succeeded` | ok | Succeeded (· "Succeeded (retry 2)" when attempts > 1) |
| `partial` | part | Partially applied |
| `retry_scheduled` | pend | Retry scheduled |
| `held` | pend | Held: <reason> (website offline · circuit open · paused · identity check) |
| `needs_admin` | dead | Needs admin |
| `conflict` | conf | Conflict |
| `awaiting_approval` | pend | Awaiting approval |
| `excluded` | excl | Excluded |
| `paused` | paus | Paused |
| `cancelled` | paus | Cancelled |
| `skipped_stale` | excl | Skipped: newer version already applied |

Umbrella "Failed" (counts and KPIs only): `fail` pill, label "Failed", value = `retry_scheduled` + `needs_admin`.

**8.5.2 Copy statuses (canonical §6.1).**

| Status | Pill | Label |
|---|---|---|
| In sync | ok | In sync |
| Modified copy | mod | Modified copy |
| Partially synced | part | Partially synced |
| Pending | pend | Pending |
| Processing | proc | Processing |
| Retrying | pend | Retrying 3 of 8 |
| Needs admin | dead | Needs admin |
| Conflict | conf | Conflict |
| Excluded | excl | Excluded (· rule name in the detail line) |
| Paused | paus | Paused |
| Detached | det | Detached |
| Drift (one-way reverse edit rejected, §15) | mod | Drift |

Store-side role prefixes (S28): "Primary ·", "Received ·", "Not synced".

**8.5.3 Job states (canonical §17.2) and phases (§17.3).**

| State | Pill | Label |
|---|---|---|
| `queued` | pend | Queued |
| `running` | proc | Running (· "Running at reduced speed" for a slowed destination) |
| `paused` | paus | Paused (reason on the next line) |
| `retrying` | pend | Retrying |
| `completed` | ok | Completed |
| `completed_with_errors` | part | Completed with errors |
| `failed` | fail | Failed |
| `cancelled` | paus | Cancelled |
| `stalled` | fail | Stalled, awaiting recovery |

Phase pills: Done (ok) · Running / Continuous / Running in parallel (proc) · Waiting (paus) · Paused (paus) · Stalled (fail).

**8.5.4 Site (store) states.**

| State | Pill | Label |
|---|---|---|
| Online | ok | Online |
| Healthy (health view) | ok | Healthy |
| Slowed down | pend | Slowed down |
| Background runner may be missing | pend | Runner may be missing |
| Plugin update available | pend | Plugin update available |
| Connecting | proc | Connecting |
| Offline | fail | Offline 18 min |
| Key revoked / blocked | dead | Key revoked · Blocked: key revoked |
| Re-pair required (E2009) | dead | Re-pair required |
| Suspected copy (§9.5) | dead | Suspected copy |
| Paused by admin | paus | Paused |
| Disconnected | excl | Disconnected |

Lane labels: Flowing (ok), Held: offline (fail), Blocked: key revoked (dead), Paused (paus), Slowed down (pend).

**8.5.5 Reconciliation issues.** Match (ok) · Missing on store (fail) · Outdated (pend) · Changed outside sync (mod) · Stock mismatch (mod) · Unlinked lookalike (excl).

**8.5.6 Other.** Failure kind: Temporary (pend), Needs admin (dead), Partial (part). Notification severity: Critical (dead), Warning (pend), Info (proc). Log level: Error (fail), Warning (pend), Info (proc), Debug (paus).

**Tags (not statuses).** `.tag` neutral (store names, types, scopes), `.tag.src` "Source" / "Primary product", `.tag.cpy` "Copy" / "Received copy". Tags are rectangular with a border so they are not confused with pills.

### 8.6 Components catalogue and usage rules

| Need | Use | Rules |
|---|---|---|
| Page header & breadcrumbs | WooCommerce admin header via `wc_admin_register_page()` (`title` array for breadcrumbs) | Never draw a custom header |
| Section navigation | Plain links (`<nav>` + `aria-current="page"`) styled like the WooCommerce tab bar | Not `TabPanel` (these are pages) |
| In-page tabs | `TabPanel` | ≤ 6 tabs; counts in the label text |
| Containers | `Card`, `CardHeader`, `CardBody`, `CardFooter`, `CardDivider` | One `h2` per card header |
| KPIs | `@woocommerce/components` `SummaryList`, `SummaryNumber` | Each links to its list; label states unit and period |
| Buttons | `Button` variants `primary` (one per view), `secondary`, `tertiary`, `link`; `isDestructive`; `size="small"` in cards and tables; `isBusy` during requests | Labels are verbs + object ("Retry 42 changes"), never "OK" / "Yes" |
| Page title actions | Classic `.page-title-action` | For "New sync", "Connect website", "Add relationship" |
| List tables | Classic list-table markup (`wp-list-table widefat striped`) rendered by React, with `subsubsub` views, `tablenav` (bulk select + Apply, filters + Filter, `tablenav-pages`), check column, row actions, Screen Options | Use for every operational list (Jobs, Queue, Failures, Reconciliation, Products, Websites list, Logs). `@woocommerce/components` `TableCard` is allowed for read-only summary tables (Reconciliation "By store", Health) |
| Status | `StatusPill` (plugin component, §8.5) | Never use colour text alone for status |
| Notices | `Notice` (`status` error / warning / success / info; `isDismissible` only for informational) | §8.9 |
| Transient feedback | `SnackbarList` via `@wordpress/notices` | ≤ 1 line, optional "Undo" |
| Modals | `Modal` (`title`, `onRequestClose`, `size` medium/large); footer buttons right-aligned: tertiary Cancel, then primary | §8.7 |
| Toggles | `ToggleControl` (label visible or `aria-label` naming the subject) | Toggle = immediate on/off of one thing; for settings that need Save, the save bar appears |
| Selects | `SelectControl`; `@woocommerce/components` `SelectControl` / `ComboboxControl` with search for long lists | — |
| Multi-value input | `FormTokenField` (categories, tags, IDs) | Token remove buttons labelled "Remove Clearance" |
| Radios | `RadioControl`, or radio cards (a `fieldset` of labels containing a real `input type=radio`) for choices that need explanation | Selected card: theme-colour border **and** background **and** checked radio |
| Checkboxes | `CheckboxControl` | — |
| Text / URL / number | `TextControl` (`type`), `__experimentalNumberControl` only if stable in WP 6.9 | Help text via `help` prop (`aria-describedby`) |
| Steppers | `@woocommerce/components` `Stepper` (if stable) or an ordered list | `aria-current="step"` |
| Progress | Single value: `ProgressBar` (if stable in WP 6.9) or `role="progressbar"`; stacked: `role="img"` + text | Never animated indeterminate when the server knows the value |
| Loading | `Spinner`, `Placeholder`, `SummaryListPlaceholder`, `TableCard isLoading` | §4.2 |
| Menus | `DropdownMenu` / `Dropdown` + `MenuGroup` + `MenuItem` / `MenuItemsChoice` | Date range, "More actions" |
| Tooltips | `Tooltip` | Never the only place for essential information |
| Timeline / history | Ordered list with dot + text + `<time>`; `@woocommerce/components` `Timeline` if stable | — |
| Code / diagnostics | `<pre>` in `.code` style with a "Copy" button | Redacted content only |
| Native PHP screens | WordPress core markup: `notice`, `postbox`, `form-field`, `wc-tabs`, list-table column/row-action/bulk hooks | Never load the React bundle on Products list or edit screens just for these |

### 8.7 Modals and confirmation patterns

- **Structure:** title as a question naming the object and count ("Retry 42 eligible changes now?"); first paragraph = consequence in plain words; then the counts block (`dl` per destination); then notices for warnings; then inputs (reason, acknowledgement, typed confirmation); footer: tertiary "Cancel" (or "Keep running"), primary specific verb.
- **Focus:** on open, focus moves to the first input if there is one, otherwise to the dialog title; Escape and the close button cancel; focus returns to the trigger on close (built into `Modal`).
- **Destructive:** primary button uses `isDestructive` and the same verb as the title ("Disconnect store").
- **Type to confirm (tier 3):** label "Type the store name to confirm", placeholder shows the exact name, the button stays disabled (with `aria-describedby` explaining why) until it matches; paste is allowed.
- **Overwrite-impact preview (tier 2):** always contains (1) per destination: how many products will be **created**, **linked**, **updated (overwritten)**, **need review**; (2) the list of fields that will be **overwritten** and the fields that will be **kept as they are** (excluded, mapped, local edits kept); (3) "Download the list (CSV)"; (4) whether the change applies to new changes only or also starts a background "Apply rules to existing copies" job, with its size and priority; (5) the acknowledgement checkbox naming the count. Counts come from the server (`admin/rules/preview`, relationship preview, site preview).
- **Reason fields:** optional, ≤ 500 characters, labelled with where the reason is saved ("saved in the audit log" / "saved in the job history").

### 8.8 Data visualisation rules

- **Library:** chosen in Phase 3 (canonical §14: `@woocommerce/components` Chart vs a small library).
- **One axis.** Never dual axes. Two series with different units go in two charts.
- **Table fallback.** Every chart has a "View as table" toggle or an adjacent table with the same numbers, and a `role="img"` summary label.
- **Reserved status colours.** Green `#00a32a`, amber `#dba617`, red `#d63638` and greys `#a7aaad` / `#c3c4c7` mean outcomes (succeeded, retried/slowed, failed, paused/skipped). They are only used in charts whose series *are* outcomes.
- **Series palette (non-outcome series), in order:** 1 `#2271b1` blue, 2 `#eb6834` orange, 3 `#6250d6` violet, 4 `#1baf7a` teal (only with ≥ 4 series, never next to an outcome green), then neutral `#a7aaad` for "Other". The series palette is fixed and does **not** follow `--wp-admin-theme-color`. To be validated for colour-vision deficiency in Phase 3.
- **Contrast of marks.** Bars and segments need 3:1 against their background or a 1px separator; amber `#dba617` and grey `#a7aaad` do not reach 3:1 on white, so stacked segments are separated by 2px white gaps and the table alternative is the conforming version (WCAG 1.4.11).
- **Legends** always visible (not only on hover), in series order, with swatch + text.
- **Tooltips** show the period and every series value with labels; they are reachable by keyboard (focusable bars or a focusable chart with arrow-key navigation) or, at minimum, the table alternative contains the same data.
- **Axes:** y starts at 0 for bars; time axes in the site time zone with the zone stated in the description; ≥ 11px labels; thin ticks automatically.
- **Sparklines and health strips** are summaries: they always have an `aria-label` and the underlying numbers elsewhere on the page.
- **No pie charts.** Use 100% stacked bars with a value table (Retry outcomes).
- **Progress is not a chart:** progress bars show server counters only (P4).

### 8.9 Notices usage

| Kind | Use for | Examples |
|---|---|---|
| `notice-error` | Something is broken and data is not flowing; needs action | Outage, key revoked, stalled job, disconnect consequences, permanent deletion warning |
| `notice-warning` | Works, but with a risk or degradation; or an overwrite | Paused globally, WP-Cron only, store slowed down, overwrite warnings, completed with errors |
| `notice-success` | A result the user should see and maybe follow | Job created (with "View progress"), bulk result on PHP screens |
| `notice-info` | Explanation that prevents a mistake | "This job runs in the background", "Retries reuse the original event ID", "Excluded fields are never cleared" |

Rules: one notice per problem (group per site, not per item); every error/warning notice has an action when there is one; persistent state notices use `role="status"` and are not dismissible while the state lasts; informational notices are dismissible per user; PHP notices are capability-gated and limited to relevant screens (S32).

---

## 9. Copy and tone

### 9.1 Voice

- **Plain language.** Short sentences, active voice, present tense. Say what happens to products and stores, not what the system does internally ("142 changes are held and will be delivered automatically when it is back", not "lane circuit open").
- **No jargon in the UI.** Internal names (delivery, lane, GPID, AIMD, dead-letter, outbox, envelope, lease) do not appear in labels. They may appear in diagnostics, IDs and the Help tab. Codes (`SVMP-E2003`) are always shown next to the plain message for support.
- **Calm and honest.** No exclamation marks, no blame, no promises the server cannot keep ("A rough guide only, not a promise").
- **Reassure about safety where it is true:** "Nothing is lost", "No duplicate products are created", "Nothing is changed until you start the job".
- **Sentence case** for titles, buttons, tabs and labels ("Retry all eligible", not "Retry All Eligible"). Product, store and plugin names keep their capitals.
- **Numbers:** digits with locale grouping ("23,906"), units spelled or abbreviated consistently ("3 min 40 s", "4 h 15 m", "items/min"); relative times under 1 hour ("3 s ago"), absolute site-time after that ("Oct 15 02:41").

### 9.2 Glossary (UI words)

| Concept (spec) | UI word | Never say |
|---|---|---|
| Hub | hub | coordinator, server, master |
| Node | store (prose); "website" is the current tab label pending decision (`ui-concept.md`) | node |
| Delivery (one event to one destination) | change ("1 change to Alpine Outlet") | job, task, delivery |
| Event | change | event (except in diagnostics and the event-type column, where codes such as `product.updated` are shown) |
| Job (§17) | job ("background job") | sync run, batch |
| Lane | queue for <store> | lane |
| `needs_admin` | Needs admin | dead-letter, DLQ |
| `retry_scheduled` | Retry scheduled / Retrying | failed (except in the umbrella count) |
| Source product | primary product; its store is the **source store** | master product |
| Copy | copy (hub); **received** (store-side prefix) | slave, replica, clone |
| GPID | Global ID | GPID |
| Relationship | relationship | route, link |
| Rule set version | rules (version 15) | ruleset |
| Excluded field | "Excluded: keep store value" | off, disabled, cleared |
| Circuit open | "paused automatically: store not responding" | circuit, breaker |
| AIMD decrease | "slowed down automatically" | backpressure, throttled |
| Reconcile | reconciliation / check | digest |
| Drift | Drift / "changed outside sync" | — |

### 9.3 Error message pattern

Every error has three parts, then the code:

1. **What happened** — one sentence, in terms of products and stores.
2. **Why** — the cause, if known, in plain words.
3. **What to do** — the next step, with a button or link that goes there. If no action is needed, say so and say when it will be retried.

Then: `Code: SVMP-E2003 · HTTP 401` (mono, secondary).

Examples:

> **Coastline Supply rejected the request.** Its connection key was revoked on that website at 09:12. Reconnect Coastline Supply: on that website open WooCommerce → Product Sync → Connection and create a new connection code, then enter it here under Websites → Reconnect. Its 19 blocked changes can then be replayed in one step. **[Reconnect website]**  
> `SVMP-E2003 · HTTP 401 key_revoked`

> **Alpine Outlet did not respond.** It returned 503 Service Unavailable three times in a row (maintenance mode). No action needed yet. The change is held and retried automatically in 3 min 40 s. If Alpine Outlet stays down for more than an hour, check its hosting or maintenance mode.  
> `SVMP-E1001 · HTTP 503`

Validation errors: "Enter a store URL that starts with https://." (field-level, imperative, no code). Server validation errors map to fields by `path`.

### 9.4 Empty states

One sentence saying what this list holds and why it is empty, plus the most useful next action. Never "No data". Examples are given in each screen section.

---

## 10. Internationalisation and RTL

- **All strings** go through `@wordpress/i18n` (`__`, `_x` with context for ambiguous words such as "Sync" (verb vs noun), `_n` for every count, `sprintf` with numbered placeholders). Never concatenate sentence fragments; never build plurals by adding "s". Text domain `svmpforge-product-sync`; JavaScript translations loaded with `wp_set_script_translations()`.
- **Translator comments** on every placeholder (`/* translators: 1: store name, 2: number of changes */`).
- **Allow 40% text expansion** (German, French): buttons and pills may wrap to a second line in tables; never truncate status labels; truncate only names, with the full name in a `title` and accessible name.
- **Numbers, dates and durations:** numbers via `Intl.NumberFormat` with the user locale; dates and times via `@wordpress/date` (`dateI18n`) in the **site time zone**, with the zone stated where times matter ("times in the site time zone (UTC)"); durations via one helper with translatable unit strings ("%d h %d min"). Prices use the destination store's currency formatting as reported by that store (the hub never converts currency).
- **User content** (product names, store names, descriptions) is wrapped in `<bdi>` so mixed-direction names do not reorder surrounding text.
- **RTL:** use CSS logical properties (`margin-inline-start`, `padding-inline`, `inset-inline-end`) everywhere; WordPress loads `-rtl.css` for classic screens (generate it with `rtlcss` in the build). Direction-carrying glyphs are mirrored or swapped in RTL: "→" in "Source → Destination" becomes "←" (render arrows from a helper, not inside translatable strings), stepper order runs right to left, progress bars fill from the right, the split view puts the list on the right. Symmetric glyphs (✓ ✕ ⊘ ⇄ ‖ ∅) are unchanged; ◑ and ↻ may stay (they are not directional in meaning). Chart time axes follow the chart library's RTL behaviour, aligned with WooCommerce Analytics (to verify in Phase 3).
- **Monospace IDs and codes** stay LTR inside RTL text (`dir="ltr"` on `code`).

---

## 11. WCAG 2.2 AA checklist

Each item must pass on every React screen and PHP touchpoint before release. Testing: keyboard only, NVDA + Firefox, VoiceOver + Safari, 200% and 400% zoom, `prefers-reduced-motion`, Windows high-contrast mode, and axe-core in CI (UI test cases `TC-UI-*` and `TC-PROG-*` in `docs/testing/test-cases.md`; accessibility cases to be added there).

| SC | Requirement in this product |
|---|---|
| 1.1.1 Non-text content | Charts, sparklines, health strips, network map: `role="img"` + text summary + data table. Decorative glyphs and lines `aria-hidden`. Thumbnails with initials are decorative (`aria-hidden`), the product name is the label. |
| 1.3.1 Info and relationships | Real `table`/`th scope`, `fieldset`/`legend` for radio cards, `dl` for key-values, `ol` for steppers, timelines and history; headings in order (h1 in WC header, h2 page and cards, h3 inside). |
| 1.3.2 Meaningful sequence | DOM order = visual order in split views and grids. |
| 1.3.5 Identify input purpose | `autocomplete="url"` on store URL; `autocomplete="off"` on the one-time code. |
| 1.4.1 Use of colour | Every status has glyph + text; differing cells have a reason pill; selected cards have border + background + checked control; links in text are underlined (as in `svmp-wp.css`). |
| 1.4.3 Contrast (text) | ≥ 4.5:1. All pill pairs in §8.5 pass. Help text `#757575` passes on white (4.6:1) but **not** on striped `#f6f7f7` rows: use `--wp-gray-500 #646970` there. |
| 1.4.4 / 1.4.10 Resize and reflow | Usable at 400% / 320px CSS width without page-level horizontal scrolling (tables scroll in their own box). |
| 1.4.11 Non-text contrast | Focus rings, input borders (`#8c8f94`/`#949494`), toggles, progress bars and chart marks ≥ 3:1, or separated and backed by text (§8.8). |
| 1.4.12 Text spacing | No clipping when line height 1.5, letter spacing 0.12em are applied (pills and buttons may grow). |
| 1.4.13 Content on hover or focus | Tooltips are dismissible (Escape), hoverable and persistent; chart tooltips do not cover the hovered bar. |
| 2.1.1 Keyboard | Everything operable by keyboard: row actions (visible on `focus-within`), chart table toggle, conflict cards, destination buttons, date range menu, Screen Options. |
| 2.1.2 No keyboard trap | Modals trap focus by design but close with Escape; the notifications popover closes with Escape. |
| 2.2.1 Timing adjustable | The connection code expiry (15 min) is announced and a new code can be created; no other time limits. |
| 2.2.2 Pause, stop, hide | The live feed has Pause; the pulse dot stops under reduced motion and after 5 s of no change; auto-updating lists do not move content under the user. |
| 2.3.3 Animation from interactions | Row flash and pulse disabled under `prefers-reduced-motion`. |
| 2.4.1 Bypass blocks | WordPress "Skip to main content" works; section nav is a landmark. |
| 2.4.2 Page titled | `document.title` = "<Section> ‹ Product Sync ‹ <Site> — WordPress" per route. |
| 2.4.3 Focus order | Opening a detail on narrow screens moves focus to its heading; closing returns to the row. |
| 2.4.4 Link purpose | No bare "View" links without context: row actions include visually hidden product name ("View <span class=screen-reader-text>Merino Trail Hoodie</span>"). |
| 2.4.6 Headings and labels | Descriptive; every control has a visible label or an `aria-label` naming its subject. |
| 2.4.7 Focus visible | 2px theme-colour outline with 1px offset (as `svmp-wp.css`) plus the dark inner outline for low-contrast schemes (§8.2). |
| 2.4.11 Focus not obscured (min) | Sticky save bar and snackbars never cover the focused element (scroll padding). |
| 2.5.3 Label in name | Accessible names start with the visible label ("Retry now" → "Retry now, Carbon Trekking Poles to Alpine Outlet"). |
| 2.5.7 Dragging movements | No drag-only interactions (no drag-to-reorder in v1). |
| 2.5.8 Target size (min) | ≥ 24×24px targets or enough spacing; row-action links have 24px line boxes with separators; icon buttons are 36px (30px small). |
| 3.1.1 / 3.1.2 Language | Page `lang` from WordPress; user content in other languages may carry `lang` when known (store locale). |
| 3.2.1 / 3.2.2 On focus / input | Changing a select never navigates or saves by itself, except list filters, which apply only on "Filter" (as WordPress). |
| 3.2.3 / 3.2.4 Consistent navigation and identification | Same section nav and the same names for the same actions on every screen (glossary §9.2). |
| 3.2.6 Consistent help | "Help" link in the same place (WooCommerce header right) on every screen. |
| 3.3.1 / 3.3.3 Error identification and suggestion | Inline field errors (`aria-invalid`, `aria-describedby`) with a fix; error summary at the top of wizard steps. |
| 3.3.4 Error prevention (legal, financial, data) | Tier 1–3 confirmations (§4.7) with previews and typed confirmation for irreversible actions. |
| 3.3.7 Redundant entry | Wizard drafts; reconnect pre-fills the URL. |
| 3.3.8 Accessible authentication (min) | The connection code can be pasted; no cognitive tests. |
| 4.1.2 Name, role, value | `aria-pressed` on toggle buttons, `aria-checked` on switches, `aria-selected` on tabs, `aria-current` on nav, selected rows and steps, `aria-expanded` on Screen Options and menus. |
| 4.1.3 Status messages | Snackbars, test results, "Code copied", job state changes and bulk results use polite live regions; the feed announces at most one summary per 30 s; progress values are not live regions. |

---

## 12. Known deviations in the Round 3 mockups

The mockups are illustrative. Where they differ from the canonical spec or this document, the build follows the spec. These items should be corrected in the next mockup round.

| # | Artboard | Deviation | Correct behaviour |
|---|---|---|---|
| M1 | `Failures.dc.html` | Summary says "Up to 8 attempts over about 4 hours" | "about 4 h 15 m" (canonical §7) |
| M2 | `Monitor.dc.html`, `Failures.dc.html`, `Main.dc.html` | Deliveries are called "jobs" ("Search jobs", "No jobs found", "410 jobs are queued", "Retry 42 jobs", "Sync success rate … jobs", "Cancel job" in the failure detail) | "changes"; "job" is reserved for §17 jobs (glossary §9.2) |
| M3 | `JobDetail.dc.html` | Counter labelled "Failed" with the `dead` pill | "Needs admin" (failed_perm); "Failed" is only the umbrella |
| M4 | `Reconcile.dc.html` | "Stock mismatch" uses the `conf` (conflict) pill | `mod`; `conf` is reserved for conflicts |
| M5 | `Performance.dc.html` | Backup cron shows a plain `wp action-scheduler run` | cron loop mode `wp svmp worker --max-runtime=55` (canonical §18.1 as revised); plain per-minute Action Scheduler runs are a warning state |
| M6 | `ProductEdit.dc.html` | Quantity is read-only in both modes | Editable under shared stock (becomes `stock.set`, §5.3); read-only only on a copy under the source-authoritative model |
| M7 | `Websites.dc.html` | Wizard step 3 has "Allow local edits on received products" | Local edit behaviour belongs to relationships (`local_edit_policy`, §15, S24); step 3 should link there or set the relationship default |
| M8 | `Rules.dc.html` | Missing categories option "Fail with SVMP-E3204" | E3204 is "Attribute term missing"; categories need their own code or reuse must be agreed in the canonical spec |
| M9 | `Rules.dc.html` | Recommended deletion policy is "Move copies to Trash … restore them" | D-23 still proposes "Move copies to Draft"; owner decision needed (`ui-concept.md`) |
| M10 | all | Muted text `#757575` on striped table rows (`#f6f7f7`) is below 4.5:1 | `#646970` on grey backgrounds |
| M11 | `Main.dc.html` | "Received (copies)" series uses teal `#1baf7a`, close to the outcome green | Series order of §8.8; teal only as fourth series |
| M12 | `Websites.dc.html` | Disconnect offers "Transfer its primary products to another store" | Not in `POST admin/sites/{id}/disconnect` (`copies` is only `keep` or `draft`); add to the API or remove (§13) |
| M13 | `Main.dc.html` and others | Tab label "Websites" while most prose says "store" | Wording decision open (`ui-concept.md`) |
| M14 | `Monitor.dc.html` | Held stock delta row shows "Retry now" as its action | Held items show the reason and "Retry now" only when the hold is not a site-level hold; site-level holds drain automatically (§7) |

---

## 13. Gaps in api-specification.md found while writing this

These endpoints or fields are needed by the screens above and are not (yet) defined in `api-specification.md`. They should be added there, or the screens adjusted, before Phase 4.

| # | Needed | Used by | Note |
|---|---|---|---|
| A1 | `GET admin/jobs` list (filters `state`, `type`, pagination), `POST admin/jobs`, `POST admin/jobs/{id}/{action}` for pause, resume, cancel, run, recover and restart | S21, S22, S23 | Canonical §19 and system-architecture.md name `GET admin/jobs?state=active` and `GET admin/jobs/{id}/progress`; background-processing doc names `POST admin/jobs` |
| A2 | Shape conflict for `GET admin/jobs/{job_id}` | S22, S03 | api §7.2 uses it for bulk-action jobs (`processed`, `succeeded`, `skipped`); §17 jobs need counters per target. Use one `svmp_jobs` model for both, or rename the bulk one |
| A3 | Wizard drafts (`PUT/GET admin/jobs/drafts/{id}`) | S23 | — |
| A4 | `GET/POST/PATCH admin/relationships`, `POST admin/relationships/{id}/preview`, pause/resume | S24, S23 | Canonical §15 |
| A5 | Lane health fields (capacity now/max, batch, p50/p95, error rate, load hints, backlog per priority, runner type, skew) | S26, S25, S22 | Extend `GET admin/lanes` or add `GET admin/health` |
| A6 | Performance settings keys (presets, priorities, quiet hours, budgets, adaptive on/off, hub outbound limit) | S25 | Not in the `admin/settings` schema (api §7.11) |
| A7 | Reconciliation: `GET admin/reconciliation/summary`, `GET admin/reconciliation/issues`, `POST admin/reconciliation/run`, `POST admin/reconciliation/repair` | S27 | — |
| A8 | `job_id` filter on `GET admin/deliveries` / `admin/failures` | S04, S22 | Deliveries gain `job_id` (canonical §17.1) |
| A9 | `GET admin/deliveries/export` (CSV) | S03, S04 | Same rules as logs export |
| A10 | Per-site 24-hour health buckets in `admin/dashboard/metrics` `by_site` | S01, S07 | — |
| A11 | `GET admin/local-products` list on Nodes | S30 | Only single-product routes exist |
| A12 | `GET admin/capabilities` (+ per user) | S20 | Read-only |
| A13 | `POST admin/setup/role` | S35 | — |
| A14 | Disconnect "transfer primary products" option | S07 | Or remove from the UI |
| A15 | Audit log capability: api §7.9 requires `svmp_manage_connections`, canonical §9.6 defines `svmp_view_audit` | S36, S11 | Canonical wins; align api §7.9 |
| A16 | Unread notification count in a polled payload | S19 | Avoid a separate poll |
