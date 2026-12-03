# Hooks, Filters and WP-CLI

- **Version:** 0.2-draft
- **Date:** 2026-10-16
- **Status:** Proposed. Awaiting owner approval (Gate G5).
- **Binding source:** `docs/architecture/canonical-spec.md` **v1.2**. Change-detection hooks are from spec §5.4 and §5.3; admin touch-points from spec §14; jobs, workers and lanes from spec §17–§19. Issues raised against spec v1.0 are resolved in v1.2; see §5.
- **What changed in 0.2:** added `woocommerce_restock_refunded_item`, `woocommerce_before_delete_product_variation`, `product_brand` terms, `delete_term`, `woocommerce_attribute_deleted`, `woocommerce_product_duplicate_before_save`, CSV import/export guards for `_svmp_*`, the synchronous dirty marker and the 5-minute sweep; new public hooks for jobs, lanes, presets, priority weights, load hints, field applicability and relationship-mode checks; `wp svmp worker` and `wp svmp jobs …`; Action Scheduler actions for watchdog, jobs and lanes. Class name `ApplyContext` (StudlyCaps, spec §1). WC minimum 10.8 (spec §3).
- **Related:** `api-specification.md`, `security.md`, `data-model.md`.

**Labels:** **[V]** verified against an official source (URLs in §6), **[K]** working knowledge, re-verify signature and timing against the code reference in Phase 3, **[P]** our proposal.

> Nearly all WordPress/WooCommerce hook signatures below are **[K]**. Phase 3 must check each against `developer.wordpress.org/reference/hooks/` and the WooCommerce source for the minimum supported version (**WC 10.8**, spec §3), and record the result in this table.

---

## 1. WordPress and WooCommerce hooks the plugin listens to

Priority `10` unless stated. "Role": H = Hub, N = Node, B = both. Callbacks are methods on namespaced classes (`Svmpforge\ProductSync\…`), registered from one `Plugin::register_hooks()` per module so integrators can unhook them.

### 1.1 Bootstrap and lifecycle

| Hook | Type | Prio | Role | Purpose | Label |
|---|---|---|---|---|---|
| `register_activation_hook( __FILE__ )` | — | — | B | Refuse activation below PHP 8.1 with a clear notice (spec §3); create tables with `dbDelta` (spec §10); add capabilities incl. `svmp_view_audit` (spec §9.6); set `svmp_db_version`, `svmp_install_id`; do **not** schedule recurring actions here — set flag `svmp_needs_setup`. | [K] |
| `register_deactivation_hook` | — | — | B | Unschedule `svmp_*` actions (group `svmp` and lane groups `svmp-lane-*`). Keep tables, options, caps and secrets. | [K] |
| `uninstall.php` | — | — | B | Only if `svmp_remove_data_on_uninstall` / `SVMP_REMOVE_ALL_DATA`: drop tables, delete options and `_svmp_*` meta, remove caps (data-model §14). | [K] |
| `before_woocommerce_init` | action | 10 | B | Declare `custom_order_tables` and `cart_checkout_blocks` compatibility with `FeaturesUtil::declare_compatibility()` (spec §3). | [V] |
| `plugins_loaded` | action | 20 | B | Abort with a notice if WooCommerce is inactive or below 10.8; load role modules; check the **key check value** (spec §9.4: failure → "Re-pair required", E2009) and the **install fingerprint** (spec §9.5: mismatch → "Suspected copy", sync paused); schedule `svmp_migrate` if behind. | [K] |
| `init` | action | 10 | B | Register post meta `_svmp_*` with `show_in_rest => false`; schedule recurring actions if `svmp_needs_setup`. | [K] |
| `action_scheduler_init` | action | 10 | B | Ensure recurring actions exist (§4) with `as_has_scheduled_action()` guards. | [K] |
| `rest_api_init` | action | 10 | B | Register `svmp/v1` routes for enabled roles (api-specification.md §12). | [V] |
| `upgrader_process_complete` | action | 10 | B | Only sets a flag and schedules `svmp_migrate` (old code is still loaded in that request). | [K] |
| `shutdown` | action | 5 | N | Promote this request's `collecting` outbox rows to `ready` (build the changed-field payload and `field_hashes`, spec §5.3 rules 1 and 5), clear `_svmp_dirty`, enqueue `svmp_push_outbox`. Leftovers (fatal error, timeout) are promoted by `svmp_outbox_sweep` within 5 minutes. | [K] |

### 1.2 Change detection on Nodes (spec §5.4, §5.3)

All callbacks return immediately when `ApplyContext::is_active()` (spec §5.3 rule 4a), when the post is not `product`/`product_variation`, or when the product is a copy and the field is not one this site may send (rule 4b; two-way `incoming_fields` only, spec §15). Every product callback **synchronously** writes `_svmp_dirty` and a `collecting` outbox row, coalesced per GPID (spec §5.3 rule 5).

| Hook | Type | Prio | Args [K] | Use | Label |
|---|---|---|---|---|---|
| `woocommerce_new_product` | action | 20 | `( $product_id, $product )` | `product.created` | [K] |
| `woocommerce_update_product` | action | 20 | `( $product_id, $product )` | `product.updated`; per-field hash diff against `_svmp_hash` fills `changed_fields`; no row if nothing changed | [K] |
| `woocommerce_new_product_variation` | action | 20 | `( $variation_id, $variation )` | `variation.created` | [K] |
| `woocommerce_update_product_variation` | action | 20 | `( $variation_id, $variation )` | `variation.updated` | [K] |
| `woocommerce_before_delete_product` | action | 10 | `( $product_id )` | Capture GPID before data is gone → `product.deleted` | [K] |
| `woocommerce_before_delete_product_variation` | action | 10 | `( $variation_id )` | → `variation.deleted` (spec §5.4) | [K] |
| `wp_trash_post` / `untrashed_post` | action | 10 | `( $post_id, $previous_status )` | `product.trashed` / `product.restored` | [K] |
| `before_delete_post` | action | 10 | `( $post_id, $post )` | Fallback for deletions outside the WC data store, filtered by post type | [K] |
| `woocommerce_reduce_order_item_stock` | action | 10 | `( $item, $change, $order )`, `$change = ['product','from','to']` | Order sale → `stock.adjusted` (`delta = to − from`, `reason = order`); sets the **order-context flag** for that product for the rest of the request (spec §5.3 rule 3) | [K] |
| `woocommerce_restore_order_item_stock` | action | 10 | `( $item, $change, $order )` | Cancel / failed-order restore → positive `stock.adjusted` (`reason = cancel`); order-context flag. WC 11.0+ restores stock for Failed orders [V] — reproduced automatically. | [K] |
| `woocommerce_restock_refunded_item` | action | 10 | `( $product_id, $old_stock, $new_stock, $order, $product )` | Refund restock → `stock.adjusted` (`delta = new − old`, `reason = refund`); order-context flag (spec §5.3 rule 3) | [K] |
| `woocommerce_product_set_stock` / `woocommerce_variation_set_stock` | action | 20 | `( $product )` | **Fallback** (POS, ERP, admin order edits): ignored when the order-context flag is set; else emits `stock.adjusted` with `delta = new − _svmp_stock_baseline`; when the admin typed a quantity on the edit screen (flag set by `woocommerce_admin_process_product_object`) emits `stock.set`. Updates `_svmp_stock_baseline`. Only for *Manage stock* items. | [K] |
| `woocommerce_admin_process_product_object` | action | 10 | `( $product )` | Marks "admin edit-screen stock set" for this request so the set-stock listener emits `stock.set` (spec §5.3 rule 3) | [K] |
| `created_term`, `edited_term` | action | 10 | `( $term_id, $tt_id, $taxonomy )` | `term.updated` for `product_cat`, `product_tag`, **`product_brand`** and `pa_*` (spec §5.4) | [K] |
| `delete_term` | action | 10 | `( $term, $tt_id, $taxonomy, $deleted_term, $object_ids )` | `term.updated` (deleted) for the same taxonomies; the Hub removes the site's `svmp_term_map` row | [K] |
| `woocommerce_attribute_added` | action | 10 | `( $id, $data )` | Attribute taxonomy created (`ga_` identity, spec §4) | [K] |
| `woocommerce_attribute_updated` | action | 10 | `( $id, $data, $old_slug )` | Attribute taxonomy renamed/changed | [K] |
| `woocommerce_attribute_deleted` | action | 10 | `( $id, $name, $taxonomy )` | Attribute taxonomy deleted | [K] |
| `deleted_post` | action | 10 | `( $post_id, $post )` | Remove the `svmp_local_map` row | [K] |

### 1.3 Identity guards: duplicate, import, export (spec §4)

| Hook | Type | Prio | Args [K] | Use | Label |
|---|---|---|---|---|---|
| `woocommerce_product_duplicate_before_save` | action | 10 | `( $duplicate, $product )` | Strip every `_svmp_*` meta from the duplicate (and its variations, which WooCommerce duplicates through the same hook) before it is saved, so the duplicate becomes a new source product (spec §4) | [K] |
| `woocommerce_product_importer_parsed_data` | filter | 10 | `( $parsed_data, $importer )` | Remove `meta_data` entries whose key starts with `_svmp_` from every CSV row: `_svmp_*` columns are ignored (spec §4); a warning is logged once per import | [K] |
| `woocommerce_product_import_pre_insert_product_object` | filter | 10 | `( $object, $data )` | Defence in depth: drop any `_svmp_*` meta still on the object; tag the request actor `import` (spec §5.2) | [K] |
| `woocommerce_product_export_skip_meta_keys` | filter | 10 | `( $keys, $product )` | Add all `_svmp_*` keys so CSV exports never contain them [P] | [K] |

### 1.4 Admin integration (classic screens, spec §14)

| Hook | Type | Prio | Role | Purpose | Cap check | Label |
|---|---|---|---|---|---|---|
| `admin_menu` | action | 60 | B | "WooCommerce → Product Sync" with `wc_admin_register_page()` (spec §1); fallback `add_submenu_page( 'woocommerce', … )` | `svmp_view` | [V] / [K] priority |
| `admin_enqueue_scripts` | action | 10 | B | React bundle on our page only; `wp_set_script_translations()`; `{ root, nonce, role, caps }` | `svmp_view` | [K] |
| `woocommerce_product_data_tabs` / `woocommerce_product_data_panels` | filter / action | 10 | N | "Product Sync" tab: role, GPID, source site, version, modified fields, per-destination status, Drift badge, exclude controls; source-controlled fields rendered read-only on copies with a note (spec §14, §15 `protect_excluded_only`) | `svmp_view` | [K] |
| `woocommerce_process_product_meta` | action | 20 | N | Save exclude controls → `_svmp_exclude`; verifies `woocommerce_meta_nonce`, `svmp_manage_rules` and `edit_post` | `svmp_manage_rules` | [K] |
| `woocommerce_product_after_variable_attributes` | action | 10 | N | Per-variation status line | `svmp_view` | [K] |
| `add_meta_boxes` | action | 10 | N | Side meta box "Product Sync" | `svmp_view` | [K] |
| `manage_edit-product_columns` / `manage_product_posts_custom_column` | filter / action | 20 / 10 | N | "Product Sync" column; data prefetched once per page | `svmp_view` | [K] |
| `restrict_manage_posts` + `pre_get_posts` | action | 10 | N | Sync-status filter dropdown on the Products list (spec §14) | `svmp_view` | [K] |
| `post_row_actions` | filter | 10 | N | "Resync", "Sync details" | `svmp_operate` | [K] |
| `bulk_actions-edit-product` / `handle_bulk_actions-edit-product` | filter | 10 | N | "Resync now", "Don't sync", "Sync again" (spec §14); large selections create a Hub `resync` job instead of N requests | `svmp_operate` / `svmp_manage_rules` | [K] |
| `admin_notices` | action | 10 | B | Connection problems, clock skew, "Re-pair required" (E2009), "Suspected copy" (E2008), missing `SVMP_ENCRYPTION_KEY` (required on the Hub, spec §9.4), runner missing, Hub-also-store warning (spec §2) | per notice | [K] |
| `admin_bar_menu` | action | 100 | B | Connection-status item (spec §14) | `svmp_view` | [K] |
| `site_status_tests` / `debug_information` | filter | 10 | B | Encryption key, key check, sodium, HTTPS, server runner (required on Hub, spec §18.1), Action Scheduler past-due, fingerprint state | core | [V] |
| `woocommerce_debug_tools` | filter | 10 | B | "Reset Product Sync caches" | `manage_woocommerce` + `svmp_operate` | [V]/[K] |
| `admin_init` | action | 10 | B | `wp_add_privacy_policy_content()` (spec §9.6) | — | [V] |
| `map_meta_cap` | filter | 10 | B | Meta caps (security.md §4.3) | — | [K] |
| `wp_privacy_personal_data_exporters` / `…_erasers` | filter | 10 | B | Audit log exporter/eraser (spec §9.6) | — | [K] |

---

## 2. Public actions and filters (extensibility API)

### 2.1 Conventions [P]

- Prefix `svmp_`. Actions are past tense for "after" events, `svmp_before_*` for pre-events.
- Filters receive the value first and must return the same type; invalid returns are discarded (logged) and the unfiltered value is used.
- **Security-sensitive** hooks are marked. The plugin re-validates after them.
- **Narrow-only** filters (marked ⇣) may only restrict: remove fields, make ineligible, reject, lower limits. A widening return is ignored and logged.
- Public API: renames need `do_action_deprecated()` / `apply_filters_deprecated()` for ≥ 2 minor releases.

### 2.2 Filters — sync content and rules

| Filter | Role | Params | Return | Purpose / notes |
|---|---|---|---|---|
| `svmp_sync_eligible_fields` | B | `array $fields, string $product_type` | `string[]` | Field keys that may be synced (mapping doc). A field without an adapter is dropped with a warning. |
| `svmp_field_applicability` | B | `array $fields, string[] $product_types, ?string $site_id` | `array` | Fields shown in the rules UI and accepted by `admin/fields` for the selected types (spec §16 "Field applicability"), e.g. external URL only for `external`. ⇣ cannot add fields without an adapter. |
| `svmp_product_snapshot` | N | `array $fields, WC_Product $product, string $context` (`event`\|`export`\|`snapshot`) | `array` | Modify outgoing fields before hashing. **Security-sensitive:** no customer data. Applied identically to events and snapshots, so hashes stay comparable. |
| `svmp_supported_product_types` | N | `string[] $types` | `string[]` | Product types that are captured (default `simple`, `variable`, `grouped`, `external`; variations follow their parent). Others are excluded up front (spec §5.3 rule 6). |
| `svmp_should_sync_product` | N | `bool $sync, WC_Product $product, string $event_type` | `bool` | ⇣ Veto emission/export for a product. Stock deltas are also affected. |
| `svmp_product_type_adapters` | B | `array<string, class-string>` | `array` | Type → adapter (`read_fields()`, `apply_fields()`, `supports_fields()`). Unsupported types are excluded up front (spec §5.3 rule 6); E3103 only after a type change. |
| `svmp_meta_allow_list` | B | `string[] $meta_keys` | `string[]` | Allow-listed custom meta. `_svmp_*`, `_edit_*`, `_wp_*` and secret-looking keys always removed. **Security-sensitive.** |
| `svmp_apply_data` | N | `array $fields, array $directives, ?WC_Product $existing` | `array` | Last change to inbound values; re-sanitized per field type (security.md §5). |
| `svmp_effective_rules` | H | `array $effective, string $relationship_id, ?string $gpid` | `array` | ⇣ Resolved rules (spec §16 order product → relationship → site → network). Exclusions always win. |
| `svmp_rule_evaluation_result` | H | `array $result, array $event, string $dest_site_id` | `array` | ⇣ `{ eligible, fields, rule_id, create_status }`. |
| `svmp_relationship_allows_change` | H | `bool $allowed, array $event, array $relationship, string[] $fields` | `bool` | ⇣ Relationship-mode check at intake (spec §15): may turn an allowed two-way proposal into an E2010 rejection, never allow a one-way reverse edit or a field outside `incoming_fields`. |
| `svmp_conflict_policy` | H | `string $policy, string $gpid, string $field, string $relationship_id` | `string` | Per-product override of the relationship's policy. |
| `svmp_initial_link_match` | H | `?array $match, array $candidate, array $candidates` | `?array` | Custom matching beyond SKU/GTIN; only unique matches accepted, else review. |
| `svmp_capabilities_map` | B | `array<string, string[]>` | `array` | Default spec §9.6 table (six caps incl. `svmp_view_audit`). Administrators always keep all caps. |

### 2.3 Filters — media, transport, security

| Filter | Role | Params | Return | Purpose / notes |
|---|---|---|---|---|
| `svmp_media_allowed_mimes` | N | `array $mimes` | `array` | Default jpg/jpeg/png/gif/webp/avif (spec §6.5); intersected with `get_allowed_mime_types()`; SVG impossible. **Security-sensitive.** |
| `svmp_media_max_bytes` | N | `int $bytes` | `int` | Default 10 MB (spec §6.5); clamped to 10 MB maximum. |
| `svmp_media_allowed_hosts` | N | `string[] $hosts, string $source_site` | `string[]` | ⇣ The `source_media_hosts` the Hub sent; may only remove hosts. **Security-sensitive.** |
| `svmp_http_request_args` | H, N | `array $args, string $purpose` | `array` | Adjust timeouts. `reject_unsafe_urls`, `sslverify`, `redirection => 0` re-forced after the filter. |
| `svmp_request_compression` | H, N | `bool $enabled, string $site_id` | `bool` | ⇣ Per-site gzip request compression after negotiation (api-specification.md §1.2). |
| `svmp_retry_schedule` | H, N | `int[] $minutes, string $context` | `int[]` | Default `[1,2,4,8,16,32,64,128]` then 128 cap (spec §7); total horizon must stay below inbox retention. |
| `svmp_circuit_breaker` | H | `array {failures:5, window_s:600, probe_s:120}, string $site_id` | `array` | Spec §7 defaults. |
| `svmp_rate_limits` | H, N | `array $limits` | `array` | api-specification.md §9 values (20 req/s, burst 60 per site). |
| `svmp_admin_rest_permission` | B | `bool $allowed, string $cap, WP_REST_Request $request` | `bool` | ⇣ Can only deny. |
| `svmp_log_redact_keys`, `svmp_log_level` | B | | | Extra redaction keys (built-ins can't be removed); minimum level. |
| `svmp_cleanup_retention` | B | `array $days` | `array` | Spec §10 defaults; **inbox ≥ 30 days and "rule versions all kept" cannot be lowered**. |
| `svmp_notification_events`, `svmp_notification_payload` | H | | | Spec §13 event list; payload re-validated against the schema. |

### 2.4 Filters — jobs, workers, lanes, load (spec §17–§18)

| Filter | Role | Params | Return | Purpose / notes |
|---|---|---|---|---|
| `svmp_job_types` | H | `string[] $types` | `string[]` | ⇣ `initial_sync`, `resync`, `reconcile`, `apply_rules` (spec §17.1). |
| `svmp_job_page_sizes` | H, N | `array {discover:500, link:500, export_products:25, export_objects:200, variation_page:100}` | `array` | Spec §17.3 defaults. ⇣ may only lower (Node limits are enforced by the Node). |
| `svmp_job_timeout` | H | `int $seconds, string $job_type` | `int` | Default 21,600 (6 h) before E5005 (spec §21). |
| `svmp_job_pull_backlog_limit` | H | `int $items, string $site_id, array $lane` | `int` | Open items per destination before the Hub stops pulling export pages; default `2 × concurrency × batch_size` (spec §17.3). |
| `svmp_watchdog_thresholds` | H | `array {lease_s:120, stall_s:180, reaper_s:300}` | `array` | Worker lease, stall detection, delivery reaper (spec §18.2). The reaper threshold stays separate from leases. |
| `svmp_lane_presets` | H | `array $presets` | `array` | Spec §18.4 table (`shared` 10/1/30, `managed` 25/2/120, `vps` 50/4/300). Integrators may add presets; values clamped (concurrency ≤ 10, batch ≤ 100, rpm ≤ 1200). |
| `svmp_lane_priority_weights` | H | `array {realtime_reserved:1, bulk_max:'C-1', media_share:0.5}, string $site_id` | `array` | Slot rules (spec §18.3). The realtime reservation cannot be set below 1. |
| `svmp_lane_capacity_decision` | H | `array $decision {concurrency, batch_size, reason}, array $lane, array $signals` | `array` | ⇣ AIMD result (spec §18.4); may decrease more, never increase beyond the computed step. |
| `svmp_hub_concurrency` | H | `int $n` | `int` | Global outbound concurrency, default 8 (or the `svmp_hub_concurrency` option). |
| `svmp_parallel_requests` | H | `bool $parallel` | `bool` | Whether a lane sends its requests of one tick in parallel (WordPress' bundled Requests library, same URL checks as `wp_safe_remote_request()`). Default true; requests go one by one anyway when another plugin hooks `pre_http_request`. |
| `svmp_maintenance_windows` | H | `array $windows, string $site_id` | `array` | Quiet hours: bulk paused, realtime continues. |
| `svmp_load_hint` | N | `array {q, t, m, l?}` | `array` | Values put into `X-Svmp-Load` (spec §18.4); clamped. |
| `svmp_load_signal` | H | `string $signal ('ok'\|'decrease'), array $hint, array $lane` | `string` | ⇣ Hub's interpretation of a load hint (default: decrease when `m > 85` or `q` grows). |
| `svmp_apply_batch_budget` | N | `array {time_ms:20000, memory_pct:75}` | `array` | ⇣ Node self-protection for `/node/apply-batch` (spec §18.4). |
| `svmp_worker_runtime` | H, N | `array {max_runtime_s:300, memory_limit:'256M'}` | `array` | Defaults for `wp svmp worker` (spec §18.1). |

### 2.5 Actions

| Action | Role | Params | When |
|---|---|---|---|
| `svmp_event_recorded` | N | `array $envelope, int $outbox_id` | Outbox row became `ready`. |
| `svmp_event_received` | H | `array $envelope, string $result, ?string $svmp_code` | After intake commits (`accepted`\|`duplicate`\|`rejected`). |
| `svmp_proposed_change_received` | H | `string $event_id, string $relationship_id, string[] $fields` | Two-way change from a destination accepted as a proposal (spec §15). |
| `svmp_change_rejected_by_mode` | H | `string $event_id, string $relationship_id, string[] $fields` | E2010: one-way reverse edit or field not in `incoming_fields`; copy marked Drift. |
| `svmp_delivery_created` | H | `string $delivery_id, string $site_id, array $context` (`priority`, `job_id`) | Per destination row. |
| `svmp_delivery_status_changed` | H | `string $delivery_id, string $old, string $new, array $context` | Every transition (spec §6.1). Runs inside the batch transaction: do heavy work async. |
| `svmp_before_apply` / `svmp_after_apply` | N | `array $envelope, array $directives, ?WC_Product $existing` / `WC_Product $product, array $envelope, array $result` | Inside `ApplyContext`. Changes in `after` are not emitted. |
| `svmp_apply_batch_finished` | N | `string $batch_id, array $summary {processed, incomplete, elapsed_ms, peak_memory_pct}` | End of `/node/apply-batch`. |
| `svmp_media_applied` | N | `int $attachment_id, string $gmid, string $status` | Media phase item done. |
| `svmp_conflict_detected` / `svmp_conflict_resolved` | H | `string $conflict_id, string $gpid, string $field, string $outcome` (`source`, `copy` or `hold`) / `string $conflict_id, string $resolution` (`source`, `copy`, `custom` or `dismissed`) | Spec §8. A conflict decided by its policy fires both at once; a held one fires `…_resolved` when an admin decides. |
| `svmp_relationship_saved` | H | `string $relationship_id, array $before, array $after, int $user_id` | Create / mode change / fields change (audited). |
| `svmp_rules_saved` | H | `string $rule_id, int $version, string $scope, string $scope_id, int $user_id` | New rule version. |
| `svmp_job_created` | H | `string $job_id, string $type, array $job` | `POST admin/jobs`, nightly reconcile. |
| `svmp_job_state_changed` | H | `string $job_id, string $old, string $new, ?string $reason` | Every job state change (spec §17.2), incl. `stalled`. |
| `svmp_job_phase_changed` | H | `string $job_id, string $old, string $new` | Discover → Link → Transfer → Media → Catch-up → Verify. |
| `svmp_lane_capacity_changed` | H | `string $site_id, array $old, array $new, string $reason` | AIMD step or preset change. |
| `svmp_lane_state_changed` | H | `string $site_id, string $old, string $new, ?string $reason` | `open`/`held`/`paused` (incl. `auth` hold, spec §7). |
| `svmp_site_status_changed` | H | `string $site_id, string $old, string $new` | Watchdog, circuit, admin. |
| `svmp_identity_suspect` | B | `string $site_id, array $fingerprint_old, array $fingerprint_new` | Clone / staging detection (spec §9.5). |
| `svmp_repair_required` | B | `string $reason` (`key_check_failed`) | E2009 (spec §9.4). |
| `svmp_site_paired` / `svmp_site_disconnected` / `svmp_key_rotated` | B | `string $site_id, string $side` (`hub`\|`node`) / `string $site_id, string $initiator` / `string $site_id, string $new_key_id, string $initiator` | Pairing (incl. `re_adopt` mode; fires on both sides), disconnect, rotation. `$site_id` is always the store's ID. Never pass secrets. |
| `svmp_job_finished` | H | `string $job_id, string $state` (`completed` or `completed_with_errors`) | A job's deliveries are all final and verify ran. |
| `svmp_reconcile_mismatch` | H | `string $gpid, string $site_id, array $diff` (`drift_fields`, `copy_version`, `hub_version`) | Digest drift or a copy behind the Hub's version. |
| `svmp_reconcile_finished` | H | `string $site_id, array $report` (`checked`, `behind`, `missing`, `drift`, `stock_fixed`, `heal`, `queued`, `errors`) | After a reconciliation pass over a store (nightly or `wp svmp reconcile`). |
| `svmp_delivery_needs_admin` | H | `array $delivery, string $svmp_code` | A delivery became `needs_admin` (permanent error or retries exhausted). |
| `svmp_identity_state_changed` | H | `string $site_id, string $state` (`ok`\|`suspect`) | The Hub recorded a store's identity state change (spec §9.5). |
| `svmp_watchdog_ran` | H | `array $result {reaped, leases, probes}` | After each watchdog pass. |
| `svmp_notification_raised` | H | `array $notification` | An alert passed throttling (api-specification §11.2 payload), before channel delivery. |
| `svmp_audit_logged` | B | `array $entry` | After an audit row (Hub table or Node `category = 'audit'`) is written; already redacted. |
| `svmp_db_migrated` | B | `int $version, Role $role` | After tables were created or upgraded to schema `$version` (§13 of the data model). |
| `svmp_pairing_pending` | N | `string $pair_id` | The Node accepted `/node/pair` and stored the pending key; confirmation with `/hub/pair/complete` follows asynchronously (`svmp_pairing_confirm` Action Scheduler hook). |

### 2.6 Example

```php
// Never sync products in the "wholesale-only" category from this store.
add_filter( 'svmp_should_sync_product', function ( bool $sync, WC_Product $product, string $event_type ): bool {
    return has_term( 'wholesale-only', 'product_cat', $product->get_id() ) ? false : $sync;
}, 10, 3 );

// Shared hosting destination: never let the AIMD controller go above 1 request at a time.
add_filter( 'svmp_lane_capacity_decision', function ( array $decision, array $lane ): array {
    if ( 'site_7mq2xk4b' === $lane['site_id'] ) {
        $decision['concurrency'] = 1;
    }
    return $decision;
}, 10, 2 );
```

Per-destination price changes belong in the relationship's price rule (spec §16), not in `svmp_apply_data`, so the effective-rule UI can show them.

---

## 3. WP-CLI commands (`wp svmp …`)

Registered with `WP_CLI::add_command( 'svmp', … )` when `defined( 'WP_CLI' ) && WP_CLI` [K]. State-changing commands run as `--user=<admin>` or as the CLI system actor (audit `actor.type = cli`) [P]. Output supports `--format=table|csv|json|yaml|count` and `--fields=` [K]. Exit codes: 0 success, 1 error, 2 partial [P].

| Command | Role | Synopsis | Description |
|---|---|---|---|
| `wp svmp worker` | H, N | `[--max-runtime=<s>] [--memory-limit=<size>] [--lanes=<site_id,…>] [--jobs-only] [--realtime-only] [--once]` | **Long-running worker** (spec §18.1): loops over due lane, job and watchdog work with leases, exits cleanly at `--max-runtime` (default 300) or at 80 % of `--memory-limit` (default 256M) so systemd/supervisor restarts it. `--once` processes one round (for cron + `flock`). With `--once` or `--max-runtime` ≤ 60 the runner reports `cron_loop`, otherwise `daemon`. Equivalent to `wp action-scheduler run` for the plugin's groups, with lane priorities applied. `--lanes`, `--jobs-only` and `--realtime-only` arrive with lanes and jobs (Phases 7 and 9). |
| `wp svmp jobs` | H | `list [--state=active\|final\|all] [--type=]` · `get <job_id>` · `progress <job_id> [--watch]` · `create <type> --source=<site_id> --to=<site_id,…> [--filter=<json>] [--dry-run] [--no-media] [--yes]` · `pause <job_id>` · `resume <job_id>` · `cancel <job_id> [--yes]` · `restart <job_id> [--from-scratch]` · `items <job_id> --site=<site_id> [--bucket=failed_perm\|retrying\|skipped]` · `recount <job_id>` | Manage persistent jobs (spec §17). `progress --watch` reads the same counters as the UI every 5 s. `recount` repairs counters by keyset scan (data-model §4.15). `create initial_sync` asks for confirmation when the dry run reports overwrites. **Implemented [P]:** `start <type> --source= --to= [--filter=] [--no-link] [--dry-run] [--no-verify]` (named `start`, not `create`), `run <dry_run_job_id>`, `list`, `get`, `progress [--watch]`, `pause`, `resume`, `cancel [--yes]`, `restart [--from-scratch]`, `recount`. `items` and `--no-media` arrive with the admin UI. |
| `wp svmp lanes` | H | `list` · `get <site_id>` · `set <site_id> [--preset=shared\|managed\|vps] [--max-concurrency=] [--max-batch=] [--rpm=]` · `pause <site_id>` · `resume <site_id>` | Lane capacity and presets (spec §18.4). |
| `wp svmp relationships` | H | `list` · `get <rel_id>` · `create --source= --to= [--mode=one_way\|two_way]` · `set <rel_id> [--mode=] [--incoming-fields=] [--local-edit-policy=] [--conflict-policy=] [--status=]` · `preview <rel_id> [--status=] [--mode=] [--incoming-fields=] [--local-edit-policy=]` | Spec §15. `set` shows the preview counts and asks before a change that can overwrite destination data (mode change, new incoming fields, leaving `allow_and_keep` with locally kept values, activating onto existing copies); `--yes` answers for it. |
| `wp svmp conflicts` | H | `list [--status=open\|resolved\|dismissed] [--gpid=]` · `resolve <cfl_id> --choice=source\|copy\|custom [--value=<json>]` · `dismiss <cfl_id>` | Spec §8. Resolving sends the chosen value to the source as a `resolve` apply. |
| `wp svmp approve` | H | `<delivery_id>… \| --all [--site=] [--yes]` | Deletions held by the `ask` deletion policy (`awaiting_approval`). |
| `wp svmp copies` | H, N | Hub: `list [--site=] [--state=drift\|modified\|in_sync]` · `reset <gpid\|gvid> --site=<site_id>`. Store: `list` (local copies with recorded local edits and their policy) | Copies with local edits (sync-modes-and-field-rules §3). `reset` is "Reset to source": the copy forgets its local edits and receives every synced field again. Audited as `copy.reset`. [P] |
| `wp svmp status` | B | `[--format=]` | Role, site_id, versions, identity/key-check state, last heartbeat, queue depths, lanes, active jobs, runner. |
| `wp svmp sites` | H | `list` · `get` · `test` · `pause` · `enable` · `add <url> --code=<code> [--re-adopt]` · `disconnect <site_id> [--yes]` · `confirm-identity <site_id>` | Connected sites. `pause`/`enable` arrive with lanes (Phase 7). |
| `wp svmp role` | B | `<node\|hub\|hub_node>` | Set the site role; a Hub requires `SVMP_ENCRYPTION_KEY`. Creates any missing tables. |
| `wp svmp disconnect` | N | `[--yes]` | Store side: forget the Hub key at once (no grace); products stay. The Hub side is `wp svmp sites disconnect`. |
| `wp svmp retry` | H | `<delivery_id>…` · `--status= [--site=] [--code=] [--limit=] [--dry-run] [--yes]` | Retry deliveries (attempts reset; E3401 refused, spec §7). |
| `wp svmp replay` | H | `<event_id> [--site=…] [--dry-run]` | New deliveries for a processed event; version gate applies. Refused for stock deltas older than inbox retention. |
| `wp svmp resync` | H, N | Hub: `<gpid>… [--site=]`; large sets create a `resync` job. Node: `<local_id>… \| --all` | Full field set resend. |
| `wp svmp reconcile` | H | `[--site=] [--gpid=] [--report-only]` | Creates a `reconcile` job (spec §7). |
| `wp svmp pause` / `wp svmp resume` | H, N | Hub: `[--site=] [--all]`; Node: `[--receiving] [--sending]` | |
| `wp svmp queue` | H, N | `list` · `stats` · `drain [--site=] [--timeout=]` · `cancel <delivery_id>…` | Deliveries (Hub) or outbox/inbox (Node). `drain` sends until nothing is due (`--timeout`, default 120 s). `list` takes `--status`, `--site`, `--limit`. |
| `wp svmp events` | H | `list [--site=] [--gpid=] [--limit=] [--format=]` | Events received by the Hub, newest first (Phase 5 inspection). |
| `wp svmp state` | H | `get <gpid> [--fields]` | Canonical state of a product or variation: version, per-field versions and change times, `needs_snapshot` (Phase 5 inspection). |
| `wp svmp logs` | B | `[--level=] [--category=] [--site=] [--event=] [--job=] [--code=] [--since=] [--follow]` | Redacted like the UI; `--category=audit` needs a user with `svmp_view_audit`. |
| `wp svmp doctor` | B | `[--fix]` | Versions, sodium, `SVMP_ENCRYPTION_KEY`, key check, fingerprint, HTTPS, loopback, server runner, AS health, schema vs `svmp_db_version`, skew, orphaned `_svmp_gpid`, duplicate GPIDs, `svmp_local_map` vs meta. `--fix`: recreate tables, reschedule actions, prune nonces, rebuild `svmp_local_map` from meta. |
| `wp svmp rotate-key` | B | `[<site_id>] [--all] [--yes]` | Spec §9.1 step 6. On a Hub pass `<site_id>` or `--all`; on a store run it without arguments. Exit 2 when `--all` partly failed. |
| `wp svmp db` | B | `status` · `migrate [--dry-run] [--batch-size=]` | Schema status and migrations (data-model §13). |
| `wp svmp metrics` | H | `rebuild --from= --to=` | Recompute hourly buckets (data-model §12.3). |
| `wp svmp pair` | N | `code [--expected-hub=<url>] [--allow-re-adopt]` | Generate a pairing code (printed once). |
| `wp svmp encryption` | B | `status` · `rewrap --from-fallback` | Re-encrypt secrets after adding `SVMP_ENCRYPTION_KEY` (security.md §6.3). |

Examples:

```
# Hub server cron (every minute, no overlap):
* * * * * flock -n /tmp/svmp-worker.lock wp --path=/srv/hub svmp worker --once --max-runtime=55

# Or supervised long-running worker (systemd ExecStart):
wp --path=/srv/hub svmp worker --max-runtime=300 --memory-limit=256M

$ wp svmp jobs progress job_01JAB3Z… --format=table
+---------------+---------+---------+-----------+-------------+-------------+
| site          | state   | percent | succeeded | failed_perm | rate/min    |
+---------------+---------+---------+-----------+-------------+-------------+
| site_04k2m9qa | running | 44.0    | 44010     | 3           | 401         |
+---------------+---------+---------+-----------+-------------+-------------+
```

---

## 4. Action Scheduler actions (internal)

Not public API; listed for operators. Group `svmp` unless stated.

| Hook | Role | Args | Schedule |
|---|---|---|---|
| `svmp_push_outbox` | N | — | async, unique (spec §6.1) |
| `svmp_outbox_sweep` | N | — | recurring 5 min: promote leftover `collecting` rows, recover stuck `sending` (spec §5.3 rule 5) |
| `svmp_apply_media` | N | `{ delivery_id }` | async (realtime media fallback when the Hub's media phase cannot finish in-request) |
| `svmp_heartbeat` | N | — | recurring 60 s |
| `svmp_dispatch`, `svmp_dispatch_now` | H | — | recurring 1 min, plus async (unique) when intake creates deliveries. Each run ticks every lane with due work; one lane is driven by one process at a time through its lease in `svmp_lanes` (spec §6.3, §18.2), so per-lane Action Scheduler groups are not needed. `wp svmp worker` on the Hub also ticks lanes directly in every iteration. |
| (probes) | H | — | run by `svmp_watchdog`: a held lane (`auth`, `circuit_open`) and a site quiet for 3 min are probed every 2 min (`svmp_circuit_breaker.probe_s`) |
| `svmp_job_worker` | H | `{ job_id }` | async, unique per job; holds the job lease; runs Discover/Link/export pulls and Verify |
| `svmp_watchdog` | H | — | recurring 1 min, also run on Hub admin REST calls and heartbeat intake: stalled jobs (lease expired + 3 min no progress), re-queue workers, delivery reaper (> 5 min `processing` → `pending`), offline detection, one `svmp_job_samples` row per active job (spec §18.2, §19) |
| `svmp_snapshot_heal` | H | — | async when `svmp_product_state.needs_snapshot` rows exist (spec §5.3 rule 1) |
| `svmp_reconcile`, `svmp_reconcile_continue` | H | — | nightly 02:00 UTC: digest comparison per active store within a 20 s budget; `svmp_reconcile_continue` resumes from the stored cursor. Runs directly until the job entity exists (Phase 9), then creates a `reconcile` job |
| `svmp_bulk_action` | H, N | `{ op_id, cursor }` | async chunks (delivery bulk operations) |
| `svmp_send_notification` | H | `{ notification_id, channel_id, attempt }` | async; on failure retried after 1, 5 and 15 min |
| `svmp_daily_digest` | H | — | daily 07:00 UTC: `digest.daily` notification from the last 24 h of metrics |
| `svmp_cleanup`, `svmp_cleanup_continue` | B | — | daily (spec §10, data-model §11): batches of 500 by primary key, 20 s budget; `svmp_cleanup_continue` (single, 1 min later) picks up what a run left. Inbox retention is never below 30 days (`svmp_inbox_retention_days` can only raise it). Nonce sweep every 15 min (`svmp_purge_nonces`). |
| `svmp_metrics_sample` | H | — | hourly: `backlog_open_<class>` per destination and `copies_<state>` gauges (data-model §12.1) |
| `svmp_migrate`, `svmp_migrate_backfill` | B | `{ step, cursor }` | on demand |

Without a server runner on a Node, Action Scheduler's async runner and inbound Hub requests drive work (best effort, spec §18.1). The Hub requires a server runner (`wp svmp worker` or `wp action-scheduler run` from cron).

---

## 5. Issues found in canonical spec (resolved)

**Resolved in canonical spec v1.2 — see [`spec-review-resolutions.md`](spec-review-resolutions.md).** The original table is kept for traceability (prefix H- in the resolutions document).

| ID | Canonical § | Problem | Proposed fix | Status |
|---|---|---|---|---|
| H-1 | §5.4 | Lifecycle hooks list `woocommerce_before_delete_product` but not the variation equivalent; `variation.deleted` (§5.1) has no listed source hook other than generic `before_delete_post`. | Add `woocommerce_before_delete_product_variation` [K] and keep `before_delete_post` as a fallback (filtered by post type). | Resolved (§5.4; refund hook and fallback delta in §5.3 rule 3) |
| H-2 | §4 / §5.4 | WooCommerce "Duplicate" copies all post meta, so the duplicate would carry the same `_svmp_gpid`, `_svmp_role`, `_svmp_version` → two local products claim one GPID (identity corruption, `E3002` loops). | Hook `woocommerce_duplicate_product` (and `woocommerce_product_duplicate_before_save` [K]) to strip `_svmp_*` meta. Same for imports with `_svmp_*` columns: strip on CSV import unless an explicit "restore mapping" option is used. | Resolved (§4: stripped via `woocommerce_product_duplicate_before_save`; `_svmp_*` CSV columns ignored) |
| H-3 | §5.3 rule 3 / §5.4 | Order deltas listen to `woocommerce_reduce_order_item_stock`; the generic `woocommerce_product_set_stock` also fires for the same sale. Without explicit suppression, one sale emits both a delta and a `stock.set`. | Mark the product "in order context" for the rest of the request when an order-item stock hook fires; the `*_set_stock` listener ignores it (documented in §1.2). | Resolved (§5.3 rule 3) |
| H-4 | §5.3 rule 5 | Writing the outbox at `shutdown` is lost if PHP fatals or times out after the product was saved, so a change can be silently missed until nightly reconciliation. | Also write a lightweight "dirty" marker (`_svmp_dirty` meta or an outbox row in state `collecting`) synchronously in the change hook; `shutdown` upgrades it to a full snapshot; `svmp_cleanup`/a 5-min sweep emits snapshots for leftover dirty markers. | Resolved (§5.3 rule 5: both `_svmp_dirty` and a `collecting` row, plus a 5-minute sweep) |

---

## 6. Sources

- `register_rest_route()` and WP 5.5 `permission_callback` notice: https://make.wordpress.org/core/2020/07/22/rest-api-changes-in-wordpress-5-5/
- Site Health filters (`site_status_tests`, `debug_information`): https://make.wordpress.org/core/2019/04/25/site-health-check-in-5-2/
- `wp_add_privacy_policy_content()`: https://developer.wordpress.org/plugins/privacy/suggesting-text-for-the-site-privacy-policy/
- `woocommerce_debug_tools` entry shape (community reference; confirm in WC source): https://rudrastyh.com/woocommerce/create-status-tool.html
- WooCommerce 11.0 failed-order stock restore: https://developer.woocommerce.com/2026/07/17/failed-order-stock-update/
- WooCommerce Brands in core (9.6): https://developer.woocommerce.com/2025/01/17/enabling-brands-update-for-woocommerce-9-6
- `map_meta_cap` (mirror; confirm on developer.wordpress.org): https://wp-kama.com/hook/map_meta_cap
