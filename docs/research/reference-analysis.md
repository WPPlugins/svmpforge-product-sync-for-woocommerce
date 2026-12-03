# Reference Analysis: Stock Sync Pro (WP Trio)

- **Version:** 0.1 (draft)
- **Date:** 2026-10-16
- **Reference:** https://wptrio.com/products/stock-sync-pro/

## 0. Research method and access limits (please read first)

- **No page was opened directly.** This session's network policy refused connections to `wptrio.com` and `wordpress.org` (proxy CONNECT returned 403, and the fetch tool could not resolve the host). No product page, guide, screenshot or changelog was loaded in full.
- **What I used instead:** web-search results. These return short extracts and summaries of the indexed pages. They are second-hand: they can be incomplete, out of date, or mixed up with similarly named plugins. One search did surface an unrelated "Kitgenix Stock Sync for WooCommerce", which I excluded.
- **No screenshots were seen**, so this document has no UI findings.
- **No source code** was inspected, proprietary or otherwise. Nothing here describes internal implementation.
- **To raise confidence:** allow network access to `wptrio.com` and `wordpress.org`, or paste the page contents, then re-verify every row marked **S** below.

### Classification legend

| Code | Meaning |
|---|---|
| **S** | Verified from search extracts of the vendor's or WordPress.org's own pages. The text was attributed to the page, but I have not read the page directly. |
| **B** | Provided in this project brief. |
| **I** | Inferred but not confirmed. |
| **C** | Requires clarification, from the product owner or by reading the source directly. |

No finding is classified "Verified from an accessible source" in the strict sense, because no source was directly accessible.

### Sources referenced (via search)

| ID | URL |
|---|---|
| R1 | https://wptrio.com/products/stock-sync-pro/ |
| R2 | https://wptrio.com/guide/getting-started-with-woocommerce-stock-sync-pro/ |
| R3 | https://wptrio.com/guide/stock-sync-pro-documentation/ |
| R4 | https://wptrio.com/guide/hooks-that-stock-sync-monitors/ |
| R5 | https://wptrio.com/stock-sync-for-woocommerce-version-1-2-migration-guide/ |
| R6 | https://wordpress.org/plugins/stock-sync-for-woocommerce/ (free edition, plus its mirrors) |
| R7 | Third-party roundups (e.g. progressus.io, wisdmlabs.com, plugins.bloggingtips.com). Lowest confidence; possibly outdated. |

## 1. Publicly advertised features

| # | Finding | Src | Class |
|---|---|---|---|
| F1 | Syncs **stock quantities only**. The vendor sends users who need other fields (descriptions, images) to its separate "Product Sync Pro". | R1 | S |
| F2 | Supports **2–10 WooCommerce stores**: one Primary Inventory and 1–9 Secondary Inventories. | R1, R3 | S |
| F3 | Sync is "real-time" and detects changes "by purchase, refund, admin edit etc." | R1, R3 | S |
| F4 | Unlimited products in Pro. The free edition is capped at 100 products and 2 stores. | R1, R6 | S |
| F5 | Supports simple and variable products. | R1, R3 | S |
| F6 | Background processing "to avoid slowing the site down". A "process model" setting chooses background or foreground processing (free changelog 2.5.0). | R6 | S |
| F7 | Batch processing. | R1, R6 | S |
| F8 | **Push All** tool: pushes Primary stock quantities to all Secondaries. | R3, R6 | S |
| F9 | **Update All** / "Update Report" tool: fetches SKUs and stock quantities from Secondaries and compares them with the Primary to build a report. | R3 | S |
| F10 | Report of synced products. Pro adds **editing stock quantities from the report list**. | R1, R6 | S |
| F11 | Free changelog 2.7.0: a "stock mismatching" filter on the product report. | R6 | S |
| F12 | Logs show which site or order triggered a change, or whether an admin made it. "Complete logs" are available only on the Primary. | R1, R3 | S |
| F13 | Free changelog 2.11.0: sync duration in log entries, links from the report to product logs, an improved API check, and "better compatibility with third-party plugins". | R6 | S |
| F14 | Pro: email notifications "when anything goes wrong in the syncing process". Content, recipients and configuration are not described. | R1 | S (details C) |
| F15 | Free changelog 2.8.0: Push All and Update Report **resume from the last point** instead of restarting. Not confirmed for Pro. | R6 | S (Pro: C) |
| F16 | Free changelog 2.1.0: bulk sync. | R6 | S |
| F17 | Free changelog 2.5.0: HPOS compatibility declared. | R6 | S |
| F18 | A mention of Cloudflare/WAF IP whitelisting guidance in a recent version. | R6 (search summary) | C |

## 2. Supported product types

| Finding | Class |
|---|---|
| Simple and variable products (variations are handled the same way as products for stock events, per R4). | S |
| Grouped, external/affiliate, bundles, composites, subscriptions: no information found. | C |
| Products whose stock management is off at product level, or variations that inherit stock from the parent: no information found. | C |

## 3. Supported store configurations

| Finding | Class |
|---|---|
| Hub-and-spoke: exactly one Primary; Secondaries 1–9 in Pro. | S |
| The role is set on **each site** at *WooCommerce → Settings → Stock Sync → Role of This Site*. So the plugin is installed on every store. | S |
| Version 2 moved from "several Primary Inventories" (peer model in v1) to one Primary for performance. The v2 guide said 1–4 Secondaries at the time, which was later raised to 9. | S (R5) |
| The v2 upgrade required updating all sites at the same time. Pro updates were manual (zip) because of breaking changes. | S (R5) |
| WordPress Multisite (several stores in one network): no information found. | C |

## 4. Sync behavior

| Finding | Class |
|---|---|
| Products are matched **by SKU only**. Products without a matching SKU are skipped. To exclude a product, give it a unique SKU. | S (R2, R6) |
| Secondaries send their stock changes to the Primary, which keeps the other stores aligned. | S (R3, summarised) |
| **Whether a change travels as an absolute quantity or as a delta** (e.g. "−2"): not documented. | **C — critical** |
| Conflict handling for simultaneous sales on two stores: not documented. | C — critical |
| Loop prevention (A → B → A echo): not documented. | C |
| What happens to the event while a store is offline (queued? retried? dropped?): not documented. | C |
| Products present in one store and missing in another: only "skipped" is documented. | S / C |
| Explicit manual mapping (non-SKU): no evidence that it exists. | I (absent) |

## 5. Inventory update workflows and detection

| Finding | Class |
|---|---|
| Detection relies on the WooCommerce actions `woocommerce_product_set_stock` and `woocommerce_variation_set_stock`. | S (R4) |
| Changes written directly to `_stock` meta (e.g. `update_post_meta`) are **not detected** unless the code then fires the action. | S (R4) |
| WooCommerce core fires these actions for order stock reduction and restoration and for admin edits. | I (consistent with R4; to be verified against WooCommerce source during architecture) |
| Behavior for CSV imports, the WooCommerce REST API, and other plugins that bypass the hooks: partly unknown. | C |

## 6. Background processing

| Finding | Class |
|---|---|
| Background processing plus an optional foreground mode. | S |
| The queue technology (Action Scheduler, WP-Cron, custom), batch sizes, and retry policy are not documented. | C |
| Long-running tools can resume (free 2.8.0). | S |

## 7. Reporting and logging

See F9–F13. The report lists synced products with per-store quantities (implied by the mismatch filter), and the log carries the trigger source and duration. Retention, export, filtering and redaction are not documented (C).

## 8. Email notifications

Only "email notifications when anything goes wrong" (Pro). Events, recipients, throttling and templates are unknown (C).

## 9. Security and API requirements

| Finding | Class |
|---|---|
| Uses the WooCommerce REST API (consumer key and secret). | S |
| The setup guide asks for keys with **Read/Write** permission, tied to an **Administrator** user. | S (R2) |
| "Check credentials" creates and then deletes a test product to confirm read/write access. | S (R3 via search) |
| Credential storage (encrypted or plain options), transport requirements (HTTPS enforcement), and inbound request authentication between plugin instances: not documented. | C |

**Observation (our assessment, not the reference's claim):** Administrator-level Read/Write keys are a much broader privilege than stock sync needs. Our design should evaluate least-privilege alternatives (decision D-08).

## 10. Known limitations and exclusions

- Stock quantity only. No price, description, image or order sync. (S)
- SKU-dependent matching. Products without SKUs, or with duplicated SKUs, cannot be synced reliably. (S / I)
- Changes that bypass WooCommerce stock actions are missed. (S)
- Full logs live only on the Primary. (S)
- Pro updates sometimes require coordinated manual updates on all stores. (S, historical)

## 11. Advertised but not fully explained

Email notification content and configuration; the meaning of "real-time" (latency); batch sizes; behavior when a store is offline; conflict handling; the Cloudflare/WAF guidance; "better compatibility with third-party plugins"; licensing terms. A third-party source quotes $199/yr for 1 site and $249/yr for 5 sites; this is unverified and possibly outdated (R7, class C).

## 12. Implications for our product (our recommendations, not decisions)

1. **The plugin should run on every store**, as the reference does. That lets us expose a dedicated, narrowly scoped, authenticated endpoint for applying stock changes, instead of relying only on broad WooCommerce REST keys. This needs decision D-02.
2. **Delta-based propagation with an idempotency key per event**, plus periodic absolute reconciliation. Copying absolute quantities between stores can lose sales when two stores sell at nearly the same moment: each overwrites the other's decrement. My understanding is that the core WooCommerce REST v3 products endpoint sets `stock_quantity` as an absolute value and has no atomic increment operation. That should be verified in Phase 3, and it is a further reason for decision D-04.
3. Use the Primary as the single ordering point and system of record. Secondaries never apply each other's events directly. This prevents echo loops and keeps the reference's proven topology.
4. Offer explicit mapping alongside SKU matching, so stores with inconsistent SKUs are still supported (D-05).

## 13. Questions this research could not answer

These are tracked in `open-questions.md` and the decision register. The most consequential are D-03 (authority model), D-04 (delta vs absolute), D-05 (matching), D-06 (missing products) and D-09 (scale and hosting).
