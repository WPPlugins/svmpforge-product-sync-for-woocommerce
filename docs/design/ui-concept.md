# UI/UX Concept: overview

- **Version:** 0.3 (for review)
- **Date:** 2026-10-16
- **Status:** Awaiting owner review. Nothing here is approved.
- **Full specification:** [`ui-specification.md`](ui-specification.md). It holds the information architecture, every screen (purpose, capabilities, layout, components, states, data, acceptance criteria), the design system, copy rules, i18n/RTL and the WCAG 2.2 AA checklist. This page is only the summary.
- **Source of truth:** [`../architecture/canonical-spec.md`](../architecture/canonical-spec.md) v1.2 (§6.1 statuses, §14 UI framework, §15–§19).

## 1. Current mockup round: Round 3

- **Mockups:** "Svmpforge Product Sync: WP-admin Mockups (Round 3)", source files in `docs/design/mockups/`.
- **Source:** `docs/design/mockups/*.dc.html` (15 artboards), the shared stylesheet `svmp-wp.css` and the board layout `canvas.json`. Every artboard is interactive and shows sample data.

| Row on the canvas | Artboards |
|---|---|
| Background jobs | `Main.dc.html` (Hub · Overview), `Jobs.dc.html` (Background job monitor), `JobDetail.dc.html` (Initial sync / job details; Tweaks: state) |
| Starting a sync, the live queue, failure recovery | `SetupWizard.dc.html`, `Monitor.dc.html` (Live queue), `Failures.dc.html` |
| Relationships, performance, store health | `Relationships.dc.html`, `Performance.dc.html`, `Health.dc.html` |
| Reconciliation, websites, product relationships | `Reconcile.dc.html`, `Websites.dc.html` (with connect wizard and disconnect), `ProductDetail.dc.html` (fields, variations, conflict) |
| Network rules and native WooCommerce screens | `Rules.dc.html` (Settings: network default rules), `Products.dc.html` (store Products list with a Product Sync column), `ProductEdit.dc.html` (Product Sync tab and meta box; Tweaks: mode) |

Screens the information architecture needs but Round 3 does not draw yet are specified in `ui-specification.md` and marked **Not yet mocked**: hub Products list, Conflicts list, Retries settings, Notifications, Roles & permissions, Global logs, Audit log, store-side notices / admin bar / Site Health, the node-local dashboard, node Connection, node Activity log and first-run role setup.

## 2. What changed from Round 1

| Area | Round 1 | Round 3 |
|---|---|---|
| Look | Generic "control room" SaaS: dark navy sidebar, custom cards | **WordPress-admin native:** WordPress admin chrome, a React page under **WooCommerce → Product Sync** registered with `wc_admin_register_page()`, the `@wordpress/components` look (Card, Button variants, Modal, ToggleControl, TabPanel), WordPress list tables (views, bulk actions + Apply, row actions, Screen Options, pagination), WordPress notices, WooCommerce order-status pill colours with glyphs |
| Type | IBM Plex Sans / Plex Mono | **System font stack**, 13px base; Consolas/Monaco for IDs and codes |
| Colour | Custom palette | WordPress admin colour scheme (`--wp-admin-theme-color`) and WordPress greys; status pills from WooCommerce |
| Stylesheet | `svmp-ds.css` (removed) | `svmp-wp.css` |
| Retries | "8 attempts over about 6 hours" | 8 attempts over **about 4 h 15 m** (1–128 min backoff, ±20% jitter; canonical §7) |
| Scope | Real-time deliveries only | v1.2 performance scope: persistent background jobs for 100k+ products, server-side progress, one-way / two-way relationships, per-destination rules, adaptive speed per store |
| New screens | — | Jobs, Job details (running / paused / stalled / completed with errors), Sync setup wizard, Relationships & per-store rules, Performance, Destination health, Reconciliation, and the native store screens (Products list column, filter, row and bulk actions; product edit tab, meta box, locked fields, variation status) |
| Navigation | Two-level sidebar | Eleven section tabs under the WooCommerce header: Overview, Jobs, Queue, Failures, Reconciliation, Products, Websites, Health, Relationships & rules, Performance, Settings |

Unchanged principles: status is never shown by colour alone (glyph + text), charts use one axis with a table alternative, and every change that overwrites store data shows its impact in counts first.

## 3. Open design decisions

| # | Decision | Proposal | Ref |
|---|---|---|---|
| D-28 | Dark mode, and which tablet/phone layouts to prioritise | **No custom dark mode.** Follow WordPress admin colour schemes only (admin bar, menu, theme colour); the content area stays light, as in WordPress core and WooCommerce. Responsive layouts follow the WordPress 782px breakpoint (ui-specification §4.6). The register's earlier proposal ("dark as a toggle in Round 2") would be replaced. | `decision-register.md` |
| — | "Store" or "website" in the UI | Use "store" in prose and rename the "Websites" tab to "Stores" | ui-specification §9.2, M13 |
| D-23 | Default deletion policy | Round 3 `Rules.dc.html` recommends "Move copies to Trash, restore with the source"; the register still proposes "Move copies to Draft". Pick one. | ui-specification M9 |
| D-26 | Product name and branding | Mockups use "Svmpforge Product Sync" / "Product Sync" | `decision-register.md` |
| — | Chart library | Phase 3: `@woocommerce/components` Chart vs a small library, against the rules in ui-specification §8.8 | canonical §14 |
| — | "Detached" copy status pill | Add `.st.det` (⊖) to `svmp-wp.css` | ui-specification §8.5 |
| — | Roles & permissions screen | Read-only in v1, or allow editing role assignments | ui-specification S20 |
| — | Disconnect option "Transfer primary products to another store" | Add to the API, or remove from the UI | ui-specification M12, A14 |

## 4. Next round (Round 4)

1. Fix the Round 3 deviations listed in ui-specification §12 (wording "changes" vs "jobs", retry horizon text, pill misuse, runner command, editable shared stock, contrast on striped rows).
2. Draw the "Not yet mocked" screens, starting with the node-local dashboard and Connection, the Conflicts list and the hub Products list.
3. Add ≤ 782px frames for Overview, Queue, Failures and Job details, and loading / empty / error variants for one list screen.
