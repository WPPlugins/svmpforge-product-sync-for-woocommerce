# Decision Register

- **Version:** 0.4
- **Date:** 2026-10-16

**Status values:** Open (not yet asked) · Asked (waiting for the owner) · Decided · Superseded.

A "Recommendation" is a suggestion from the planning team. It is **not** a decision until the Status says Decided.

**2026-10-16, owner instruction "please start development":** every recommendation still marked Asked or Open is adopted as a **working decision** (status *Decided: working*). Each can be revised; a revision is recorded here and in the change log. D-01 (distribution model) and D-26 (product name) have no recommendation, so they stay open; the code uses the working name "Svmpforge Product Sync". D-09/D-31 adopt R1 from spec §20 as the test reference until the owner names the real hosting.

| ID | Decision | Impact if unresolved | Recommendation (suggestion only) | Status | Answer / date |
|---|---|---|---|---|---|
| D-01 | Distribution model: private, client projects, or commercial. Includes licensing/updates/SaaS. | Licensing module, update channel, i18n, support tooling, WordPress.org rules | Decide before PRD scope | Asked (Q1) | — |
| D-02 | Is the plugin installed on **every** connected store? | Decides whether we can use a dedicated sync endpoint, which affects security and correctness | Yes, as the reference does | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-03 | Inventory authority model (hub-and-spoke vs Primary-only edits vs other) | Core sync engine, conflict rules, UI permissions | Hub-and-spoke: all stores sell, the Primary orders events and is the record | Superseded | 2026-10-16 brief: any authorized website can be a product's source; replaced by D-21 |
| D-04 | Propagate stock **deltas** or **absolute quantities** (now part of the inventory model, D-24) | Correctness under concurrent sales, idempotency, reconciliation | Deltas + idempotency keys + scheduled absolute reconciliation | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-05 | Product/variation matching method | Mapping data model, onboarding, unmatched-product screens | SKU auto-match plus explicit per-store mapping overrides | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-06 | Behavior when a product exists in one store only | Unmatched report, auto-create scope | Report and skip; no auto-create in v1 | Superseded | 2026-10-16 brief: products are created on eligible destinations automatically |
| D-07 | Scope of v1: stock only, or also optional fields; order sync excluded | Roadmap size, architecture extensibility | Stock-only v1 with an extensible field-sync interface; fields in a later phase; no order sync | Superseded | 2026-10-16 brief: full product sync in scope; order sync is still not requested (D-27) |
| D-08 | API privilege model (Administrator Read/Write keys vs least privilege) | Threat model, setup UX | Dedicated user/capability with a scoped, signed sync channel | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-09 | Expected scale: store count, SKUs, order volume, hosting | Performance targets, batch defaults, queue choice | Collect figures before setting any NFR targets | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-10 | Supported WordPress / WooCommerce / PHP range | Compatibility matrix, APIs available, HPOS | Ask; propose "latest WP/WC minus 2 majors, PHP 8.1+" | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-11 | Simultaneous-change conflict policy | Data correctness | Depends on D-04 | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-12 | Offline store behavior (queue, retry window, alert threshold) | Retry/dead-letter design | Depends on D-09 | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-13 | Refund / cancellation / failed-payment stock semantics | Event mapping | Mirror WooCommerce's own stock actions on the originating store | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-14 | Who can configure / edit stock (roles, capabilities) | Permissions, audit | Open | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-15 | Product creation, deletion and status-change sync | Scope | Open | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-16 | Design format for mockups | Phase 2 deliverable | HTML/CSS clickable prototype using WP-admin styling | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-17 | Visual style and admin UX preferences | Design system | Open | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-18 | Multisite support | Architecture | Open | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-19 | Which advanced capabilities enter v1 (see brief §4.3) | Scope, effort | Will be proposed after D-01–D-09 | Decided: working | 2026-10-16: recommendation adopted on the start of development |

## Added 2026-10-16 (Enterprise Product Sync brief)

| ID | Decision | Impact if unresolved | Recommendation (suggestion only) | Status | Answer / date |
|---|---|---|---|---|---|
| D-20 | What is the "central coordination service"? (a) a dedicated WordPress site running the plugin in Hub mode; (b) a standalone hosted service; (c) a WordPress Hub first, behind the same REST contract so it can move to a separate service later | The whole backend: hosting, cost, scale ceiling | **Revised 2026-10-16: (c).** The owner asked for a WordPress/WooCommerce-native plugin. The Hub is a WordPress + WooCommerce install with a required server runner. Honest envelope: about 2–25 stores and about 50k products per store until load tests prove more (spec §2, §20). | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-21 | Product source model: one source website per product, with copies editable locally only where allowed (shown in the mockups) | Conflict engine, UI states | As shown in the mockups | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-22 | Platform: WooCommerce only, or other e-commerce platforms too? | Adapter layer, product model | WooCommerce only for v1 | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-23 | Default deletion policy | Data-loss risk | **Revised:** mirror Trash (copies are trashed and restored with the source, and permanently deleted only 30 days after the source is permanently deleted). This is reversible and matches the Rules mockup. | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-24 | Inventory model under multi-source sync (shared stock with +/− changes, source-authoritative, or independent) | Overselling risk | Shared stock with +/− changes plus reconciliation | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-25 | Default conflict policy and conflict window | Correctness, review workload | Source wins; hold for review when the source edit is older; 30-second window | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-26 | Product name / branding (mockups use the placeholder "Svmpforge Sync") | Design | Owner to choose | Asked | — |
| D-27 | Confirm that order synchronization stays out of scope | Scope | Out of scope | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-28 | Dark mode, and which tablet/phone layouts to prioritise | Design scope | **Revised:** no custom dark mode; follow the WordPress admin colour schemes (`--wp-admin-theme-color`). Responsive down to WordPress's 782 px breakpoint. | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-29 | Default `local_edit_policy` for one-way relationships | What happens to local edits on destinations | `protect_excluded_only`: source fields read-only, stray edits overwritten on the next source change and reported as Drift (spec §15) | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-30 | Hub storage budget for the canonical product state | Hub disk usage (about 100–200 MB per 100k products) | Accept, compressed; confirm in the load test | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-31 | Reference environment R1 and targets PT-01…PT-08 | What "supports 100k products" means | As in spec §20; the owner confirms the hosting they actually use | Decided: working | 2026-10-16: recommendation adopted on the start of development |
| D-16 | Design format for mockups | — | Interactive WP-admin-native canvas (15 artboards) | Proposed as done | Round 3 for review |
| D-32 | Per-field `local_edit_policy` overrides, beyond per relationship | UI and rule engine complexity | Per relationship only in v1; per-field later | Decided: working | 2026-10-16: recommendation adopted on the start of development |
