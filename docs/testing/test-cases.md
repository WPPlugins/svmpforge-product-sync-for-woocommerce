# Test Case Catalog

- **Version:** 0.2 (proposed)
- **Date:** 2026-10-16
- **Status:** Proposed. Reviewed with gate G5.
- **Binding source:** [`docs/architecture/canonical-spec.md`](../architecture/canonical-spec.md). References use **CS §n** (canonical spec section) and the business-rule IDs **BR-###** from [`docs/architecture/synchronization-engine.md`](../architecture/synchronization-engine.md) §16 (v0.1-draft). Issue IDs from sibling documents are cited as SE 17.x (synchronization engine), SA 14.x (system architecture), API I-x, HF H-x (hooks and filters). Checked against **canonical spec v1.2-draft** (Part B §15–§21). The plugin-structure §13 issues (ISS-01…ISS-05) are resolved in the spec, so the cases that depended on them are no longer marked [P]. [P] still marks behaviour that is our proposal beyond the spec. Field-rule and mode cases (TC-FX-*, TC-MODE-*) use the IDs reserved in [`sync-modes-and-field-rules.md`](../architecture/sync-modes-and-field-rules.md) §10 (SMF). At-volume performance, fault-injection, concurrency and recovery tests (PERF-*, FI-*, CONC-*, REC-*) live in [`performance-test-plan.md`](performance-test-plan.md) (PTP); cases here cite them where the functional case has an at-volume counterpart.
- **Strategy:** [`test-strategy.md`](test-strategy.md). **Level** column: U unit, I integration (WP + WC), C contract, N network E2E (Hub + 3 Nodes), S single-site E2E, F fault injection, P performance, X security, A accessibility, M manual. **Numbering:** the numeric series continues after TC-230 (TC-231…TC-245); new families use prefixed IDs (TC-MODE, TC-FX, TC-JOB, TC-PRIO, TC-AIMD, TC-PROG, TC-UI).
- **Severity:** Critical (data loss, duplicate, loop, security breach), High (wrong data or blocked sync without data loss), Medium (degraded or confusing), Low (cosmetic).

**Default network fixture (unless stated):** Hub **H**; Nodes **A**, **B**, **C** (and **D** where four sites are needed); all paired; Hub runs `wp svmp worker` (cron loop), Nodes have real cron runners; relationships `A → B`, `A → C` (and `A → D`) `one_way` with `local_edit_policy = protect_excluded_only`, plus the reverse one-way pairs so every Node can originate products; default rules (all fields from source, shared stock, deletion → Draft, conflict `source_wins`, window 30 s); Managed WordPress preset (batch 25, concurrency 2, 120 rpm).

## 1. Summary by area

| Area | IDs | Count |
|---|---|---|
| Pairing and keys | TC-001 – TC-012 | 12 |
| Request signing and transport security | TC-013 – TC-024 | 12 |
| Identity, linking and clone detection | TC-025 – TC-033 | 9 |
| Change detection and outbox | TC-034 – TC-047 | 14 |
| Hub intake | TC-048 – TC-053 | 6 |
| Dispatch, statuses, retries, circuit breaker, heartbeat | TC-054 – TC-072 | 19 |
| Apply: product types, terms, classes, media | TC-073 – TC-097 | 25 |
| Stock models | TC-098 – TC-107 | 10 |
| Deletion policies | TC-108 – TC-113 | 6 |
| Conflicts | TC-114 – TC-121 | 8 |
| Rules, exclusions, routing | TC-122 – TC-134 | 13 |
| Permissions per capability | TC-135 – TC-143 | 9 |
| Admin UI screens | TC-144 – TC-161 | 18 |
| WooCommerce product list/edit integration and tools | TC-162 – TC-170 | 9 |
| HPOS and WooCommerce features | TC-171 – TC-174 | 4 |
| Install, upgrade, migration | TC-175 – TC-183 | 9 |
| Reconciliation and retention | TC-184 – TC-188 | 5 |
| Loop prevention | TC-189 – TC-191 | 3 |
| Audit and logging | TC-192 – TC-193 | 2 |
| Scale and environment | TC-194 – TC-197 | 4 |
| Additional business-rule cases (§2.12a) | TC-198 – TC-204 | 7 |
| Canonical spec v1.1 additions (§2.21) | TC-205 – TC-230 | 26 |
| Canonical spec v1.2: state, workers, error codes, claim (§2.22) | TC-231 – TC-245 | 15 |
| Relationships and modes (§2.23) | TC-MODE-01 – TC-MODE-21 | 21 |
| Field exclusion preservation (§2.24) | TC-FX-01 – TC-FX-24 | 24 |
| Jobs: initial sync, resync, reconcile, apply rules (§2.25) | TC-JOB-01 – TC-JOB-27 | 27 |
| Priority classes and lanes (§2.26) | TC-PRIO-01 – TC-PRIO-08 | 8 |
| Adaptive capacity, backpressure, Node self-protection (§2.27) | TC-AIMD-01 – TC-AIMD-13 | 13 |
| Progress API and polling (§2.28) | TC-PROG-01 – TC-PROG-10 | 10 |
| New admin screens (§2.29) | TC-UI-01 – TC-UI-14 | 14 |
| **Total** | | **362** |

## 2. Test cases

### 2.1 Pairing and keys

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-001 | Pairing | Generate connection code | A unpaired; user with `svmp_manage_connections` | Open Connection screen on A; generate code; reload page | Code shown once; 128-bit, 15-min TTL, single use; A stores only hash(code) and an encrypted ephemeral X25519 key; code not shown again after reload | High | I, S | CS §9.1 |
| TC-002 | Pairing | Pair with valid code | TC-001 code | On H enter A's URL + code; confirm | H calls `POST /node/pair` with its X25519 public key + HMAC(code, transcript); A verifies and answers; both derive the secret with X25519 + HKDF bound to both site_ids; `POST /hub/pair/complete` confirms; A gets `site_` + 8 base32 ID; key IDs assigned; audit entries on both | Critical | N | CS §4, §9.1 |
| TC-003 | Pairing | Expired code rejected | Code older than 15 min (time-warp) | Pair with it | Rejected with clear message; no site row created | High | I | CS §9 |
| TC-004 | Pairing | Code is one-time | A paired with code X | Pair another Hub/site with X again | Rejected; audit records attempt | Critical | I | CS §9 |
| TC-005 | Pairing | Wrong code | A has a valid code | Enter a wrong code 5 times | All rejected; attempts audited with IP; valid code still works or is invalidated after N failures [P] | High | I | CS §9 |
| TC-006 | Pairing | Secret never exposed | Paired network | Inspect all admin REST responses, Site Health, debug info, logs, `wp svmp` output | Secret value absent everywhere; only key ID shown | Critical | X | CS §9, BR-081 |
| TC-007 | Keys | Rotate from Hub, grace period | Paired A | Rotate A's key on H; send requests signed with old key at +5 min and +11 min | +5 min accepted; +11 min rejected `SVMP-E2003`; new key works | Critical | I, C | CS §9 |
| TC-008 | Keys | Rotate from Node | Paired A | Rotate on A | Same as TC-007 from the Node side; H shows new key ID | High | N | CS §9 |
| TC-009 | Pairing | Disconnect site | A paired, pending deliveries to A, copies on A | Disconnect A from H with confirmation | Lane stops; A shows "Disconnected"; copies on A kept with `_svmp_role = detached` and UI status "Detached"; action audited on both sides | High | N | CS §4, §6.1, §9.6 |
| TC-010 | Keys | Encryption key constant | (a) Node without `SVMP_ENCRYPTION_KEY`; (b) site being set up as Hub without it | Pair (a); choose Hub role on (b) | (a) Secrets stored with salt-derived key; admin warning + Site Health item. (b) Hub setup does not continue until the constant is defined | High | I | CS §9.4 |
| TC-011 | Keys | Key or salts changed | Paired; then change `SVMP_ENCRYPTION_KEY` (or regenerate salts on a Node without it) | Trigger a sync | Key check value mismatch detected; site enters "Re-pair required" with `SVMP-E2009` (not a bad-signature error); no fatal; nothing logged in clear | High | I | CS §9.4, §11 |
| TC-012 | Pairing | HTTPS required | Node URL `http://` | Try to pair (a) on a production environment type, (b) with `SVMP_DEV_ALLOW_HTTP` on `local` | (a) Rejected with an HTTPS message; (b) allowed | High | I | CS §9.6 |

### 2.2 Request signing and transport security

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-013 | Signing | Valid signature accepted | Signing vectors fixture | Send signed `POST /hub/events` | 200; per-event results | Critical | C | CS §9 |
| TC-014 | Signing | Body tampered | Valid signed request | Change one byte of body | 401 `SVMP-E2001`; event not stored | Critical | C, X | CS §9, BR-043 |
| TC-015 | Signing | Path / method tampered | Valid signed request | Replay to another route or method | 401 `SVMP-E2001` | Critical | C, X | CS §9 |
| TC-016 | Signing | Clock skew beyond limit | Clock offset +301 s on A | A pushes outbox | `SVMP-E2002`; outbox rows stay; admin notice on A about clock | High | C, F | CS §9, §11 |
| TC-017 | Signing | Clock skew inside limit | Offset +299 s and −299 s | Push | Accepted | High | C | CS §9 |
| TC-018 | Signing | Nonce replay | Captured valid request | Replay within 300 s; replay after 301 s | Within: `SVMP-E2005` (nonce kept 900 s in `svmp_nonces`); after: `SVMP-E2002` | Critical | C, X | CS §9.2, §9.3 |
| TC-019 | Signing | Unknown site | Header `X-Svmp-Site` not registered | Send | `SVMP-E2004` | High | C | CS §11 |
| TC-020 | Signing | Revoked key ID | Key revoked on H | A sends with old key ID | `SVMP-E2003` | High | C | CS §11, BR-043 |
| TC-021 | Signing | Disabled site | A disabled on H | A sends events; H dispatches | Inbound rejected `SVMP-E2007`; H does not dispatch to A | High | N | CS §11, BR-043 |
| TC-022 | Signing | Canonical string incl. route and query | Signing vectors | Sign `GET /svmp/v1/node/digest?page=2` with pretty and with plain permalinks; alter to `page=3` | Same signature for both permalink styles (REST_ROUTE); altered query rejected `SVMP-E2001`; comparison uses `hash_equals` | High | U, C, X | CS §9.2 |
| TC-023 | Loops | emitting_site ≠ sender | A authenticated, envelope `emitting_site` = B | Send | Event rejected; logged; no deliveries | Critical | C | CS §5.3 rule 4c, BR-016 |
| TC-024 | Rate limit | Hub token bucket | A sends 100 requests in 1 s | Burst | First ~60 accepted, rest 429 with `Retry-After`; A's pusher waits and succeeds later; no event lost | High | F | CS §9, §7 |

### 2.3 Identity, linking and clone detection

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-025 | Identity | GPID assignment and write-back | New product on A | Save; let pusher run | H assigns `gp_` + ULID once and returns it in `accepted{gpid,gvids}`; A stores `_svmp_gpid` inside ApplyContext (no new event); `svmp_map` row created | Critical | N | CS §4, §6.1, BR-002 |
| TC-026 | Identity | GVID per variation | Variable product with 3 variations on A | Save | Each variation gets a distinct `gv_` ID; mapping per destination after apply | Critical | N | CS §4, BR-002 |
| TC-027 | Identity | Copy meta set | TC-025 delivered to B | Inspect B's product via CRUD | `_svmp_role=copy`, `_svmp_source_site`=A's site_id, `_svmp_source_id`, `_svmp_version`, `_svmp_hash` | High | I | CS §4, BR-001 |
| TC-028 | Linking | SKU match same type | Same SKU `TS-001` simple on A and B, not linked | `wp svmp link --by=sku` | Linked to one GPID; B becomes copy; no duplicate product created | High | N | CS §4, BR-004 |
| TC-029 | Linking | SKU match, different type | `TS-002` simple on A, variable on B | Link | Not linked; listed in "Needs review" | High | I | CS §4, BR-004 |
| TC-030 | Linking | Duplicate SKU on destination | Two products `TS-003` on B | Link | Not linked; "Needs review" with both candidates | High | I | CS §4, BR-004 |
| TC-031 | Linking | Trim, exact case | `" TS-004 "` on A, `TS-004` on B, `ts-004` on C | Link | A↔B linked; C not linked (case differs) and listed for review | Medium | U, I | CS §4, BR-004 |
| TC-032 | Clone | Suspected copy of a Node | Copy A's DB and files to `a-staging.test` | Start staging; let cron run | Staging detects fingerprint mismatch (install ID + home_url hash), pauses sync, shows "Suspected copy" notice; H rejects its requests with `SVMP-E2008`; live A unaffected; admin can re-pair or confirm the move | Critical | N | CS §9.5 |
| TC-033 | Identity | Source vs copy distinguishable | Product synced A → B | View on H (S05), A list, B list | "★ Source" tag on A's product; "Copy" on B's; source site named | High | S, N | CS §4, ui-concept §2, BR-001 |

### 2.4 Change detection and outbox

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-034 | Detection | Create simple product | A | Create and publish | `_svmp_dirty` and an outbox row in state `collecting` written synchronously; at `shutdown` it becomes `ready` with `product.created`, version 1, full snapshot, actor `user` | Critical | I | CS §5.1, §5.2, §5.3 rule 5 |
| TC-035 | Detection | Update price | TC-034 | Change regular price | `product.updated`, version 2, `changed_fields` includes `regular_price` | Critical | I | CS §5.3 rule 2, BR-031 |
| TC-036 | Detection | Coalescing in one request | A | Save product; programmatically save 5× in same request | One outbox row at `shutdown` with final snapshot | High | I | CS §5.3 rule 5, BR-035 |
| TC-037 | Detection | Coalescing across rapid requests | A | 20 saves in 10 s via REST | ≤ a few rows; versions strictly increasing; last snapshot equals final state | High | I | CS §5.3 rule 5, BR-035, BR-033 |
| TC-038 | Detection | Stock deltas never coalesced | Shared stock; A | 3 orders for the same product within 1 s | 3 `stock.adjusted` rows with correct signed deltas | Critical | I | CS §5.3 rule 3, 5, BR-020, BR-023 |
| TC-039 | Detection | Direct SQL change not detected | A | Update `_price` via SQL | No event; nightly reconciliation reports drift (TC-185) | Medium | I | CS §5.4, BR-008 |
| TC-040 | Outbox | Durable when Hub down | H stopped | Edit 50 products on A; start H after 1 h | All rows `pending` during outage; all accepted after; zero lost | Critical | F | CS §6.1 |
| TC-041 | Outbox | Batch limits and 413 split | 75 pending rows, some large | Run pusher; make H return 413 for batches > 300 KB | Requests carry ≤ 20 events and ≤ 1 MB; on 413 the batch is split in half and resent; all accepted | Medium | I, C | CS §6.1 |
| TC-042 | Outbox | Per-event results | Batch with one duplicate and one invalid event | Push | Duplicate → `sent`; invalid → rejected with code, visible in A's log; others accepted | High | C | CS §6.1 |
| TC-043 | Loops | No events inside ApplyContext | B applying a delivery | Apply | Zero outbox rows created on B | Critical | I | CS §5.3 rule 4a, BR-007 |
| TC-044 | Detection | Local edit of non-owned field on copy | B copy | Edit name on B | `_svmp_modified_fields` contains `name`; no event; status "Modified copy" | High | I | CS §5.3 rule 4b, BR-017 |
| TC-045 | Detection | Sale on copy (shared stock) | B copy | Order on B | `stock.adjusted` emitted by B | Critical | N | CS §5.3 rule 4b, BR-020 |
| TC-046 | Detection | Envelope schema | Any event | Validate against schema 1 | Required fields present (`emitting_site`, `version`, `base_version`, `schema`…); ID formats correct; `occurred_at` UTC; `actor` holds internal IDs only (no customer data) | High | C | CS §5.2 |
| TC-047 | Detection | Actor types | A | Change via admin, order, REST, WP-CLI, CSV import | Actor `user`, `order` (with ref), `rest`, `cli`, `import` | Medium | I | CS §5.2 |

### 2.5 Hub intake

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-048 | Intake | Transactional intake | Fault: exception injected in rule evaluation | Send event | Rollback: no event row, no deliveries; response temporary error; A retries; later success creates exactly one event | Critical | I | CS §6.2 |
| TC-049 | Intake | Duplicate event | Event accepted | Resend same `event_id` | `duplicate`; no new deliveries | Critical | C | CS §6.2 |
| TC-050 | Intake | Deliveries per destination, never origin | Event from A | Inspect `svmp_deliveries` | Rows for B and C only (D if present); none for A | Critical | I | CS §5.3 rule 4c, BR-015 |
| TC-051 | Intake | Excluded destination | Rule excludes C | Event from A | C delivery `excluded` with rule ID | High | I | CS §6.2, BR-010, BR-014 |
| TC-052 | Intake | Unsupported schema / type | Envelope `schema: 2` or unknown type | Send | Rejected with `SVMP-E5003` / `SVMP-E3101`; A shows "update plugin" guidance | High | C | CS §11 |
| TC-053 | Scale | Add a new website without N² config | Network H, A, B, C | Pair D only with H; create relationship `A → D` and start the initial sync job from the setup wizard after the dry run; edit product on A | D's lane stays paused until the plan is approved (BR-070); the `initial_sync` job runs (TC-JOB-01); D then receives realtime changes under its rules; no configuration change on A, B, C | Critical | N | CS §2, §15, §17, BR-070 |

### 2.6 Dispatch, statuses, retries, circuit breaker, heartbeat

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-054 | Dispatch | Happy path statuses | Event for B | Observe delivery | `pending` → `processing` → `succeeded`; one attempt recorded with HTTP code and duration | Critical | N | CS §6.1, §6.7 |
| TC-055 | Status | Partial on media failure | Source image returns 404 | Deliver | Fields applied; delivery `partial`, `SVMP-E4102`; product status shows the failed image | High | N | CS §6.5, BR-048 |
| TC-056 | Retry | 503 backoff with jitter | B returns 503 (toxiproxy/mock) | Deliver; time-warp | `retry_scheduled`; delays ≈ 1, 2, 4 … min ± 20 % | Critical | F | CS §7, BR-040 |
| TC-057 | Retry | Timeout classified temporary | B delays 60 s | Deliver | `SVMP-E1002`; retry scheduled | High | F | CS §7, §11 |
| TC-058 | Retry | Retries exhausted | B always 503 | Time-warp through 8 attempts | `needs_admin` after attempt 8; cumulative ≈ 4 h 15 m (± jitter) | Critical | F | CS §7, BR-040 |
| TC-059 | Retry | Permanent error, no retry | B returns 422; then B returns HTTP 500 with `SVMP-E5002` | Deliver | Both `needs_admin` immediately (classification by `svmp_code` first); attempts = 1 | High | C | CS §7, BR-042 |
| TC-060 | Retry | SKU conflict actionable | B has unlinked product with same SKU | Deliver create | `SVMP-E3001`; S04 shows "Link existing product or change SKU" action | High | N | CS §11 |
| TC-061 | Retry | Retry-After honoured and capped | B returns 429 `Retry-After: 90`, then `7200` | Deliver | Next attempts ≥ 90 s later; second capped at 1 h | Medium | F | CS §7, BR-041 |
| TC-062 | Retry | Manual retry keeps IDs | Delivery in `needs_admin` | Retry from S04 | Attempt count reset; same `event_id` and `delivery_id`; audit entry | Critical | N | CS §7, BR-044 |
| TC-063 | Duplicates | Lost acknowledgement | B applies but response dropped (toxiproxy reset after body) | Retry | B inbox returns previous result; only one product on B; delivery `succeeded` | Critical | F | CS §6.5, §5.3 rule 4d, BR-022 |
| TC-064 | Breaker | Circuit opens per lane | B fails 5× temporary within 10 min | Continue producing events | B lane `held`; A→C deliveries continue normally | Critical | F | CS §7, BR-045 |
| TC-065 | Breaker | Probe and drain | TC-064; B recovers | Wait | Signed `GET /node/health` probe every 2 min; on success lane closes; held deliveries drain in order | Critical | F | CS §7, BR-045 |
| TC-066 | Ordering | Per-GPID ordering in lane | B slow; versions 1–5 of one product | Dispatch | v(N+1) never sent while v(N) `processing`; final state = v5 | Critical | F | CS §6.3, BR-032 |
| TC-067 | Dispatch | Lane concurrency | `svmp_lane_concurrency` = 3; 30 deliveries for B | Dispatch | Max 3 concurrent requests to B | Medium | I | CS §6.3 |
| TC-068 | Status | Pause and resume site | Pending deliveries for C | Pause C; produce events; resume | New and pending deliveries `paused`; after resume drained in order | High | N | CS §6.1 |
| TC-069 | Status | Cancel delivery | Delivery `retry_scheduled` | Cancel with confirmation | `cancelled`; no further attempts; audit | Medium | N | CS §6.1 |
| TC-070 | Ordering | Stale version skipped | B has v4 applied | Deliver v3 (out of order) | `skipped_stale`; B unchanged | Critical | F | CS §5.3 rule 2, BR-030 |
| TC-071 | Heartbeat | Offline vs missing runner | (a) C stopped; (b) C's runner stopped but REST reachable | Wait 3+ min | (a) No contact and failed probe → C `offline`; outage banner; others unaffected. (b) Shown as "Background runner may be missing"; lane not held (only the circuit breaker holds lanes) | High | F | CS §7 |
| TC-072 | Heartbeat | Hub without real cron | H with WP-Cron only | Open Site Health on H | "Critical" Site Health item: real cron required on the Hub | High | I | CS §2 |

### 2.7 Apply: product types, terms, classes, media

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-073 | Apply | Simple product created on all | Default rules | Create simple product on A with all v1 fields | Appears on B, C (and D) with identical v1 field values | Critical | N | CS §6.5 |
| TC-074 | Apply | Variable product with variations | — | Create variable with 2 attributes, 10 variations on A | Copies with same attributes and 10 variations; each variation mapped by GVID; prices/stock per variation | Critical | N | CS §4, §6.5 |
| TC-075 | Variations | Variation added | TC-074 | Add variation on A | `variation.created` applied; copies have 11 variations | High | N | CS §5.1 |
| TC-076 | Variations | Variation deleted | TC-074 | Delete variation on A | Removed on copies; no orphan meta | High | N | CS §5.1, BR-053 |
| TC-077 | Variations | Variation before parent | Force `variation.created` to arrive before parent's `product.created` is final | Dispatch | Ordering key = parent GPID keeps it behind the parent; if it still reaches the Node, `SVMP-E3301` is temporary while the parent delivery is not final; no `needs_admin` | High | F | CS §6.3, §7, §11, BR-034 |
| TC-078 | Apply | Grouped product | Children synced first | Create grouped on A | Copy's children resolved to local IDs via GPID | Medium | N | CS §6.5 |
| TC-079 | Apply | External product | — | Create external with URL and button text | Copied with URL and button text | Medium | N | CS §6.5 |
| TC-080 | Apply | Unsupported product type | (a) New subscription/bundle product on A; (b) linked simple product changed to an unsupported type | Save | (a) Deliveries `excluded` up front with reason "unsupported type", not failed; (b) `needs_admin` `SVMP-E3103` | Medium | I | CS §5.3 rule 6, §11 |
| TC-081 | Terms | Categories with hierarchy | Category tree 3 levels on A only | Create product in leaf category | Tree created on B/C, mapped via `gt_` IDs; product in leaf | High | N | CS §4 |
| TC-082 | Terms | Tags | — | Add tags on A | Tags present on copies | Medium | N | CS §5.1 |
| TC-083 | Terms | Missing global attribute | `pa_material` exists on A only | Sync variable product | Per rule setting: created and mapped, or `SVMP-E3201` `needs_admin` | High | N | CS §11 |
| TC-084 | Terms | Term renamed | Synced category | Rename on A | `term.updated`; renamed on copies by GTID (not slug) | Medium | N | CS §5.1 |
| TC-085 | Classes | Tax class missing | Tax class "Reduced" missing on C | Sync product with it | C delivery `needs_admin` `SVMP-E3104`; B succeeds | High | N | CS §11 |
| TC-086 | Classes | Shipping class missing | Shipping class missing on C | Sync | `SVMP-E3105` on C | High | N | CS §11 |
| TC-087 | Media | Download and dedupe | Two products share one image | Sync both | One attachment on B with `_svmp_sha256`; both products use it | Medium | N | CS §6.5, BR-049 |
| TC-088 | Media | MIME not allowed | Image is SVG or a renamed PHP file | Sync | Rejected `SVMP-E4103`; delivery `partial`; no file left in uploads | Critical | X | CS §6.5, BR-048, BR-049 |
| TC-089 | Media | Size limit | 12 MB image | Sync | `SVMP-E4104`; `partial` | Medium | N | CS §6.5, BR-048, BR-049 |
| TC-090 | Media | Host not allowed | Image URLs on (a) the source's admin-approved CDN host, (b) an unapproved host | Sync | (a) Downloaded; (b) `SVMP-E4105`, no request made; allowed hosts come from `source_media_hosts` sent by H | High | X | CS §6.5, BR-049 |
| TC-091 | Media | SSRF to private ranges and redirects | URL resolves to 127.0.0.1, 10.0.0.5, 169.254.169.254; allowed host answers 302 to a private IP; DNS rebinding host | Sync | All blocked; redirects not followed; download pinned to the first resolved public IP | Critical | X | CS §6.5, §9.6, BR-049 |
| TC-092 | Media | HTTPS required | Image `http://` from registered host (non-local) | Sync | Rejected; `partial` with message | High | X | CS §6.5, BR-049 |
| TC-093 | Media | Gallery order and featured image | 5 gallery images | Reorder on A | Copies have same featured image and gallery order | Medium | N | CS §5.1 |
| TC-094 | Apply | Description sanitised | Description with `<script>` and `onerror=` | Sync | Stored on copies via `wp_kses_post`; script removed | Critical | X | CS §9 |
| TC-095 | Apply | Price formatting | B uses 3 decimals, A 2 | Sync price 10.5 | Stored with `wc_format_decimal`; displayed correctly per B settings | Medium | I | CS §9 |
| TC-096 | Apply | WC CRUD only, no user switch | Hook spy on B | Apply update | `woocommerce_update_product` fires; `wc_product_meta_lookup` updated; no direct postmeta writes in query log; `get_current_user_id()` unchanged during apply (no `wp_set_current_user`) | High | I, X | CS §6.5, §6.6, BR-007 |
| TC-097 | Duplicates | Inbox dedupe | Delivery applied on B | Send the same `event_id` again | Previous result returned; no second write | Critical | C | CS §6.5, BR-022 |

### 2.8 Stock models

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-098 | Stock | Order delta applied once | Shared; stock 10 everywhere | Order qty 2 on B | A, C = 8 exactly once; B = 8 | Critical | N | CS §5.3 rule 3, BR-020, BR-022 |
| TC-099 | Stock | Restore delta | TC-098 | Cancel/refund with restock on B | `stock.adjusted` +2; all back to 10 | Critical | N | CS §5.3 rule 3, BR-020 |
| TC-100 | Stock | Concurrent orders | Shared; stock 100 | 50 orders of qty 1 spread across A, B, C within 60 s | All sites end at 50; no lost decrement | Critical | F | CS §5.3 rule 3, BR-022 |
| TC-101 | Stock | Admin-typed quantity | Shared; stock 40 | Admin types 35 on the edit screen of A | `stock.set` 35 with Hub-assigned `stock_seq`; copies end at 35 (rebased on later deltas, see TC-212) | High | N | CS §5.3 rule 3, BR-020, BR-024 |
| TC-102 | Stock | Manual set on copy (shared) | Shared | Set stock on B and A within 30 s | Conflict policy applies (TC-114 rules); single final value; history kept | High | N | CS §8, BR-024 |
| TC-103 | Stock | Source-authoritative | Model = source_authoritative | Order on B; set on A | B's sale not propagated; A's set overwrites copies | High | N | CS §5.3 rule 3, BR-026 |
| TC-104 | Stock | Independent | Model = independent | Orders and edits | No stock events; other fields still sync | Medium | N | CS §5.3 rule 3, BR-027 |
| TC-105 | Stock | Mismatch reconciled | Shared; SQL change on C | Nightly reconciliation | Digest reports stock/`stock_seq` mismatch; stock reconcile sends `stock.set` with the latest `stock_seq`; C converges | High | N | CS §7, BR-072 |
| TC-106 | Stock | Variation-level stock | Variable with stock per variation | Order a variation on B | Only that variation decremented on A, C | Critical | N | CS §5.3 rule 3 |
| TC-107 | Stock | Stock status / backorders without managed stock | `manage_stock` off | Change stock status to "out of stock" on A | Status synced; no quantity events | Medium | N | CS §5.1, BR-025 |

### 2.9 Deletion policies

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-108 | Deletion | Default: copies to Draft | Default policy | Permanently delete source on A | `product.deleted`; copies set to Draft; map kept | Critical | N | CS §5.1, D-23, BR-050 |
| TC-109 | Deletion | Trash | — | Trash on A | `product.trashed`; copies handled per policy (Draft by default) | High | N | CS §5.1, BR-050 |
| TC-110 | Deletion | Restore | TC-109 | Untrash on A | `product.restored`; copies restored to previous status | High | N | CS §5.1, BR-051 |
| TC-111 | Deletion | Policy "ask" | Policy ask | Delete on A; approve for B, reject for C | Deliveries `awaiting_approval`; B applied; C `cancelled`; audit | High | N | CS §6.1, BR-050 |
| TC-112 | Deletion | Policy "delete" [P] | Policy delete | Delete on A | Copies deleted; map row kept as tombstone; re-creation on A gets a new GPID | Critical | N | CS §5.1 [P], BR-050, BR-003 |
| TC-113 | Deletion | Copy deleted locally | — | Delete copy on B | Nothing propagated; H sets B's map row to `unlinked`; source and other copies untouched (BR-052) | Medium | N | CS §5.3 rule 4b [P], BR-052 |

### 2.10 Conflicts

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-114 | Conflict | Detected inside window | Field `price` owned by "conflict policy" | Edit price on A and B within 10 s, neither based on the other's version | One conflict record for GPID + `price` | Critical | N | CS §8, BR-060 |
| TC-115 | Conflict | Outside window | Same | Edits 45 s apart | No conflict; later edit applies | High | N | CS §8, BR-060 |
| TC-116 | Conflict | source_wins, source newer | source_wins | B edits, then A edits within window | A's value applied everywhere; B's value in history | High | N | CS §8, BR-061 |
| TC-117 | Conflict | source_wins, source older | source_wins | A edits, then B edits within window | Held for review (`conflict`); no value distributed until resolved | High | N | CS §8, BR-061 |
| TC-118 | Conflict | master_wins | master = C | A and B edit | C's value (or C's current) wins per policy | Medium | N | CS §8 |
| TC-119 | Conflict | latest_wins tiebreak | latest_wins; identical `occurred_at` | A and B edit | Winner by Hub receive time | Medium | U | CS §8 |
| TC-120 | Conflict | Manual resolution through the source | manual | Resolve on S14/S05 picking B's value | Hub sends a `resolve` apply to the source; source saves and emits v+1; all copies converge; losing value kept in `svmp_conflicts` (180 days) | Critical | N | CS §8, BR-062 |
| TC-121 | Conflict | Resolution needs capability | User without `svmp_resolve_conflicts` | Call resolve endpoint | 403 `SVMP-E2006` | High | I | CS §9 |

### 2.11 Rules, exclusions, routing

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-122 | Rules | Field toggle off | Price sync off | Change price on A | Copies keep their prices; other fields sync | High | N | ui-concept §4 |
| TC-123 | Exclusion | Field for one destination | Rule: never sync prices to C | Change price on A | B updated; C keeps price; delivery to C still `succeeded` for other fields | High | N | ui-concept §4, BR-010 |
| TC-124 | Exclusion | Product exclude all | Meta box "Exclude from sync: all" on A's product | Edit product | Deliveries `excluded` for all destinations, labelled with reason | High | N | CS §4 `_svmp_exclude`, BR-010, BR-011 |
| TC-125 | Exclusion | Product exclude selected sites | Exclude C only | Edit | B synced; C `excluded` | High | N | CS §4, BR-010 |
| TC-126 | Exclusion | Condition: category | Rule IF category = Clearance THEN don't sync TO C | Create product in Clearance | C `excluded` (rule name); B synced | High | N | ui-concept §4, BR-010, BR-011 |
| TC-127 | Exclusion | Conditions: SKU pattern, price, stock status, custom field | One rule per condition type | Create matching and non-matching products | Only matching ones excluded | Medium | U, I | ui-concept §4 |
| TC-128 | Exclusion | "Keep as Draft" action | Rule THEN keep as Draft TO B | Create published product on A | Created on B as Draft | Medium | N | ui-concept §4, BR-013 |
| TC-129 | Rules | Exclusion overrides sync rule | Field rule says sync; exclusion says don't | Edit | Exclusion wins | High | U | ui-concept §4, BR-010 |
| TC-130 | Exclusion | Excluded is not a failure | Mix of excluded and failed deliveries | Open S01, S03, S04 | Excluded shown as "Excluded (rule name)"; not counted in failure KPIs or S04 | High | S | ui-concept §4, BR-011 |
| TC-131 | Routing | Routing follows relationships only | No relationship with C as source (C receive-only); D has only `A → D` | Edit on C; edit on B | No delivery rows created for pairs without an active relationship (C's edit goes nowhere; B's edit not delivered to D) | High | N | CS §15 (routing), BR-010 |
| TC-132 | Rules | Versioning, audit, impact preview | — | Change a rule; check preview count; save | New rule-set version; audit with before/after; preview count equals products actually affected | Medium | I | CS §9, §10, BR-014, BR-080 |
| TC-133 | Rules | Rule change: pending re-evaluated, history kept | Rule excluding C added while deliveries to C are `pending` and older copies exist on C | Save rule; let dispatcher run | Pending deliveries to C become `excluded` at dispatch (BR-012); existing copies on C unchanged unless the rule says keep as Draft (BR-013); succeeded deliveries keep their `ruleset_version` (BR-014) | Medium | N | [P], BR-012, BR-013 |
| TC-134 | Rules | Local edit allowed on copy | Relationship `A → B` with `local_edit_policy = allow_and_keep` | Edit description on B; then edit description on A | B keeps its value, status "Modified copy"; A's later changes to that field skipped for B (detailed in TC-MODE-05…07) | High | N | CS §4 `_svmp_modified_fields`, §15, BR-017, BR-018 |

### 2.12 Permissions per capability

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-135 | Caps | `svmp_view` only | User with only `svmp_view` | Open screens; call retry, rules, pair, resolve endpoints | Screens readable; every write 403 `SVMP-E2006`; write buttons hidden | Critical | I, S | CS §9 |
| TC-136 | Caps | `svmp_operate` | + operate | Retry, resync, pause, unlink | Allowed; rules/connections/conflicts/audit denied | High | I | CS §9.6 |
| TC-137 | Caps | `svmp_manage_rules` | + manage_rules | Edit rules and exclusions | Allowed; audited | High | I | CS §9 |
| TC-138 | Caps | `svmp_manage_connections` | + manage_connections | Pair, rotate, disconnect | Allowed; others without it denied | Critical | I | CS §9 |
| TC-139 | Caps | `svmp_resolve_conflicts` | + resolve_conflicts | Resolve conflict | Allowed | High | I | CS §9 |
| TC-140 | Caps | Default holders | Fresh install | Inspect roles | Administrator: all 6 (`svmp_view`, `svmp_operate`, `svmp_resolve_conflicts`, `svmp_manage_rules`, `svmp_manage_connections`, `svmp_view_audit`); shop_manager: view, operate, resolve_conflicts; editor/author: none | High | I | CS §9.6 |
| TC-141 | Caps | Every route protected | Route registry | Automated audit of all `svmp/v1` routes | Each has a non-`__return_true` `permission_callback`; anonymous calls to admin routes 401 | Critical | X | CS §9 |
| TC-142 | Caps | Capabilities filterable | Filter `svmp_capabilities_map` adds `svmp_view` to editor | Log in as editor | Editor sees dashboards | Low | I | CS §9.6 |
| TC-143 | Caps | CSRF on admin REST | Logged-in admin | Call write endpoint with cookie but no/invalid `wp_rest` nonce | Rejected (`rest_cookie_invalid_nonce`); no change | Critical | X | CS §9 |

### 2.12a Additional business-rule cases (added after the synchronization engine draft)

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-198 | Linking | Products without SKU never auto-linked | Same name, no SKU, on A and B | `wp svmp link --by=sku` | Not linked; offered for manual link or creation as new copy | High | I | CS §4, BR-005 |
| TC-199 | Scope | Orders and reservations never synced | Order placed on B; checkout in progress on C | Inspect Hub events and other sites | Only stock effects (`stock.adjusted`) travel; no order data, customer data or reservation reaches H or other sites | Critical | N, X | D-27, BR-006, BR-028 |
| TC-200 | Dispatch | Stuck `processing` reaper | Delivery `processing`, worker killed | Wait > 5 min | Returns to `pending`; re-sent with the same event ID; inbox prevents double apply | High | F | CS §6.4, BR-047 |
| TC-201 | Identity | Duplicate and CSV import do not copy sync meta | Synced source product on A | Products → Duplicate; import a CSV that contains `_svmp_*` columns | Duplicate has no `_svmp_*` meta (stripped on `woocommerce_product_duplicate_before_save`) and gets a new GPID; imported `_svmp_*` columns ignored | High | I | CS §4, BR-003 |
| TC-202 | Conflicts | Copy edit of conflict-policy field | Field `price` set to "conflict policy"; copy on B | Edit price on B | Change goes to the source only; source re-emits it as a new version (`based_on_event` set); all copies converge | High | N | CS §8, BR-018, SE 17.9 |
| TC-203 | Stock | Snapshot stock only on create/link | Shared; deltas in flight | Edit product name on A while orders happen on B | Snapshot `stock_quantity` not applied on copies (only on create and initial link); no lost deltas | Critical | N | CS §5.3 rule 3, BR-021 |
| TC-204 | Stock | Failed-payment restore (WC ≥ 11.0) | WC 11.x; order reduced stock then fails | Mark order failed on B | Only WooCommerce's own restore produces a positive delta; plugin never infers stock from order status | High | N | BR-029, D-13 |

### 2.13 Admin UI screens

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-144 | S01 | Dashboard KPIs correct | Seeded deliveries in known states | Open S01 for 24 h | KPI values equal DB counts; date range and site filter change values | High | S | ui-concept §4 |
| TC-145 | S01 | Chart table alternative | — | "View as table" | Table with same data; chart has legend and tooltips | Medium | S, A | CS §14 |
| TC-146 | S03 | Filter and search | 10k deliveries | Filter by status, site, type; search SKU, `event_id`, GPID | Correct results; URL state shareable; response time recorded (no fixed target; list endpoints are covered by PERF-09 query plans) | High | S, P | ui-concept §4 |
| TC-147 | S03 | Bulk retry with confirmation | 20 `needs_admin` | Select all; Retry | Confirmation dialog with count; all retried; toast summary; audit | High | S | ui-concept §4 |
| TC-148 | S04 | Failure detail complete | One failure per category | Open each | Shows source, destination, operation, time, category, message, HTTP code, attempts, retry history, last successful sync, redacted diagnostics, recommended action | Critical | S | ui-concept §4 |
| TC-149 | S04 | Diagnostics redacted | Failure with full request captured | View and copy diagnostics | `Authorization`, `X-Svmp-Signature`, `X-Svmp-Response-Signature`, cookies, secrets replaced by `[redacted]` | Critical | X | CS §9.6, BR-081 |
| TC-150 | S05/S06 | Product relationship and comparison | Product with 3 copies, 1 modified | Open product detail; "show only differences" | Diagram shows source → copies with statuses; diff shows modified fields only | High | S | ui-concept §4 |
| TC-151 | S07/S16 | Connection wizard and tests | Unpaired node | Run 4-step wizard incl. dry-run preview; test connection; toggle sync | Wizard completes; dry-run shows counts without changes; test shows latency, TLS, signature, clock | High | N | ui-concept §4 |
| TC-152 | S15 | Rules save bar | Edit rules | Navigate away with unsaved changes | Warning; save bar shows count; save creates new version | Medium | S | ui-concept §4 |
| TC-153 | UI | Status not colour-only | All status badges | Grayscale screenshot review | Every status has glyph + text | High | A | ui-concept §2 |
| TC-154 | UI | Keyboard-only flow | — | Pair, filter, retry, resolve conflict, edit rule by keyboard only | All reachable; visible focus; dialogs trap and return focus; Escape closes | High | A | WCAG 2.2 AA |
| TC-155 | UI | Automated a11y scan | All screens and main states | axe with `wcag2a`, `wcag2aa`, `wcag21aa`, `wcag22aa` | Zero serious/critical violations | High | A | WCAG 2.2 AA |
| TC-156 | UI | Live feed | Activity on network | Watch feed; pause | `aria-live="polite"`; pause stops updates; screen reader not flooded | Medium | A | ui-concept §2 |
| TC-157 | UI | i18n and RTL | Test locale with pseudo-translation; RTL language | Open screens | No untranslated strings; layout correct RTL; plurals right | Medium | S | CS §14 |
| TC-158 | UI | Error and empty states | REST 500 injected; empty network | Open screens | Error state with retry and code; empty states with next step; never blank | Medium | S | ui-concept §6 |
| TC-159 | Notices | Connection notice | H unreachable from A | Open A's admin as admin, then as editor | Admin sees dismissible notice; editor (no `svmp_view`) does not | Medium | S | CS §14 |
| TC-160 | UI | Large tables | 1M delivery rows on H | Page through S03; sort by time | Server-side keyset pagination; no full scan or filesort (PERF-09); response time reported | High | P | CS §14, PTP PERF-09 |
| TC-161 | S11 | Site logs in and out | Activity both ways on B | Open B's activity log | Incoming (applied, skipped, failed) and outgoing (sent, rejected) entries with event IDs and filters | High | S | ui-concept §3 |

### 2.14 WooCommerce product list/edit integration and tools

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-162 | WC list | "Product Sync" column and status filter | Mixed statuses | Open Products list on A; use the sync-status filter dropdown | Column shows Source/Copy/Detached and status with text; filter narrows the list; no per-row queries (one prefetch per page) | Medium | S | CS §14 |
| TC-163 | WC list | Row actions | — | "Resync" and "Sync details" on a row | Resync enqueues a new event; Sync details opens the product detail; nonce + capability checked | Medium | S | CS §14 |
| TC-164 | WC list | Bulk actions | 50 products selected | Bulk "Resync now", "Don't sync", "Sync again" | Applied to all 50 via a background job; admin notice with result counts; capability checked | Medium | S | CS §14 |
| TC-165 | WC edit | Meta box | — | Open product edit; change exclude controls; save | Status per website shown; exclusions saved via CRUD; nonce checked | High | S | CS §14 |
| TC-166 | WC edit | "Product Sync" data tab | — | Open tab | Shows GPID, role, source, version, modified fields, last sync | Low | S | CS §14 |
| TC-167 | WC edit | Variation status line | Variable copy | Expand variations | Each shows its sync status and GVID | Low | S | CS §14 |
| TC-168 | Tools | Reset Product Sync caches | — | WooCommerce → Status → Tools → run | Caches cleared; no data lost; success message | Low | I | CS §14 |
| TC-169 | Site Health | Tests and debug info | Various misconfigurations | Open Site Health | Tests for cron, key constant, HTTPS, Hub reachable, heartbeat age, AS backlog; debug info redacted | Medium | I | CS §14 |
| TC-170 | CLI | WP-CLI commands | — | `wp svmp status`, `deliveries list --status=needs_admin`, `deliveries retry`, `reconcile --site=` | Correct output; exit codes; same capability semantics as UI where applicable | Medium | I | CS §14 |

### 2.15 HPOS and WooCommerce features

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-171 | HPOS | HPOS enabled | HPOS authoritative | Check Features screen; place orders | No incompatibility warning; order deltas captured | Critical | I, N | CS §3 |
| TC-172 | HPOS | Legacy posts storage | HPOS off | Place orders | Deltas captured identically | High | I | CS §3 |
| TC-173 | HPOS | Compatibility (sync) mode | HPOS with sync on | Place orders | Single delta per order item (no double capture) | Critical | I | CS §3 |
| TC-174 | WC | Blocks checkout | Cart/Checkout blocks | Order via block checkout | No compat warning; delta captured | High | N | CS §3 |

### 2.16 Install, upgrade, migration

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-175 | Install | Fresh install | Clean site | Activate; choose role | Correct tables per role; `svmp_db_version` set; caps added; no PHP notices | High | I | CS §10 |
| TC-176 | Upgrade | Migration runs once | Previous version with data | Upgrade; trigger concurrent requests | Migration runs once under lock; data intact; version updated | Critical | I | CS §10 |
| TC-177 | Upgrade | Interrupted migration | Kill PHP during batched migration | Reload | Migration resumes; admin notice during progress; no data loss | High | I | [P] |
| TC-178 | Upgrade | Mixed versions | H on schema S; B on S-1; C two versions older | Deliver to B and C; send events from B and C | B fully supported; C receives `SVMP-E5003` and its lane is held with "update plugin on C"; documented order Hub first, then Nodes, with "Pause all" | High | C, N | CS §12, §11 |
| TC-179 | Lifecycle | Deactivate / reactivate | Pending outbox on A | Deactivate; edit products; reactivate | AS actions removed on deactivation; data kept; after reactivation pending rows pushed (edits while inactive are not detected; reconciliation flags them) | High | I | [P] |
| TC-180 | Lifecycle | Uninstall | Data delete off, then on | Uninstall | Off: data kept, actions removed. On: tables, options, caps, `_svmp_*` meta removed | High | I | [P] |
| TC-181 | Multisite | Network activation blocked | Multisite | Network activate | Blocked with message; per-site activation works | Medium | I | CS §3 |
| TC-182 | Requirements | WooCommerce missing | Plugin active, WC folder removed | Load admin | Admin notice; plugin inert; no fatal | High | I | CS §3 |
| TC-183 | Requirements | WooCommerce or PHP too old | WC below 10.8; PHP 8.0 | Activate | Refused with a notice naming the required version | Medium | I | CS §3 |

### 2.17 Reconciliation and retention

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-184 | Reconcile | Digest paging | 10k products on B | Run nightly reconciliation | All pages fetched; each page bounded; no timeout | High | P | CS §7 |
| TC-185 | Reconcile | Drift creates reconcile deliveries | SQL edits on B for 100 products | Run | 100 `reconcile` deliveries; after them hashes match | High | N | CS §7, BR-072 |
| TC-186 | Reconcile | On demand | — | Reconcile one product; one site | Only that scope checked | Medium | N | CS §7, BR-071 |
| TC-187 | Retention | Cleanup | Records older than retention | Run `svmp_cleanup` | Final events/deliveries/attempts > 30 d removed; sent outbox rows > 7 d; node log > 14 d; conflicts kept 180 d; audit 365 d; metrics 400 d; nonces 900 s; rule-set versions never removed; inbox setting cannot go below 30 d | Medium | I | CS §10 |
| TC-188 | Retention | Retry horizon vs inbox; stale delta | Max attempts 15; a `stock.adjusted` delivery older than 30 days | Compute horizon; deliver and try manual replay | Horizon ≈ 19 h < 30 d inbox; old delta refused with `SVMP-E3401` → `needs_admin`, stock reconcile triggered, manual replay disabled | Critical | U, F | CS §5.3 rule 3, §7, §10, BR-046 |

### 2.18 Loop prevention

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-189 | Loops | Ping-pong soak | H + A, B, C, D | Random edits for 1 h on sources; count events | Events = source edits + copy-originated stock deltas only; no event caused by an apply; quiet network → zero events | Critical | N, F | CS §5.3 rule 4, BR-007, BR-015, BR-017 |
| TC-190 | Loops | Never routed back to origin | — | Edit on A | No delivery to A, ever | Critical | I | CS §5.3 rule 4c, BR-015 |
| TC-191 | Loops | Combined Hub + Node site | H also a Node (warned) | Edit on H's store and on A | No loop; H's own store treated as a normal Node lane | High | N | CS §2 |

### 2.19 Audit and logging

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-192 | Audit | Every admin action audited | — | Change rule, pause, retry, resolve, connect, disconnect, rotate key | Each has user, IP, time, before/after | High | I | CS §9, BR-080 |
| TC-193 | Logging | No secrets in logs | Debug log level | Run the whole E2E suite; grep logs and DB for secret and signature values | Zero matches | Critical | X | CS §9, BR-081 |

### 2.20 Scale and environment

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-194 | Scale | Bulk edit 1,000 products | 1k profile | Bulk edit price on A | All delivered to B, C; no request > 25 s and worker ≤ 256 MB (PT-04); realtime edits during the bulk edit keep PT-05 latency | High | P | CS §20 PT-04, PT-05 |
| TC-195 | Scale | CSV import 10,000 products | 10k CSV | WooCommerce importer on A | Actor `import`; outbox growth bounded; throughput measured and reported (no fixed target; at-volume behaviour in CONC-08) | High | P | CS §5.2 |
| TC-196 | Env | Multisite sub-site as Node | Multisite, plugin on sub-site 2 | Pair and sync | Works; tables use sub-site prefix | Medium | N | CS §3 |
| TC-197 | Env | Hub-and-node warning | Set role Hub + Node | Open dashboard | Warning shown about small-network use (CS §2) | Low | S | CS §2 |

### 2.21 Canonical spec v1.1 additions

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-205 | Signing | Response signature | Valid request from H to B | Tamper with B's response body or status in toxiproxy | H rejects the response (`X-Svmp-Response-Signature` mismatch); delivery not marked succeeded; retried | Critical | C, X | CS §9.2 |
| TC-206 | Signing | No caching of signed responses | CDN/page cache in front of B | Call `GET /node/digest?page=1` twice with different nonces | Every signed response has `Cache-Control: no-store, private`; second call not served from cache (response signature binds the request nonce) | High | X | CS §9.2 |
| TC-207 | Pairing | Code alone cannot yield the secret | Attacker knows the code and records pairing traffic; tries to pair with own X25519 key | Run pairing; replay with altered public key | Transcript HMAC fails for altered keys; recorded traffic + code do not allow computing the secret (X25519 + HKDF) | Critical | X | CS §9.1 |
| TC-208 | Pairing | Re-adopt mode | Hub rebuilt from scratch; A keeps `svmp_site_id` and copies | Re-pair A in re-adopt mode | A keeps its `site_id`; existing `_svmp_source_site` references stay valid; no duplicates after reconciliation | High | N | CS §9.1 |
| TC-209 | Apply | In-progress duplicate | B still applying `evt_X` | H (or reaper) sends `evt_X` again | B answers 503 with `SVMP-E1006` (temporary); later retry returns the stored result | High | C, F | CS §6.5, §11 |
| TC-210 | Apply | Two-phase apply | Product with 5 images | Deliver | `phase: "fields"` applied first; then `phase: "media"`; media failure (permanent) → `partial`; fields stay applied | High | N | CS §6.5 |
| TC-211 | Status | `partial` with temporary media error | One image returns E4101 | Deliver; recover image host | Delivery `partial` and **not final** while the media error is temporary; media retried, fields never re-applied; delivery ends `succeeded`; not purged by retention while retrying | Medium | F | CS §6.1, §7 |
| TC-212 | Stock | `stock.set` rebase on `stock_seq` | Shared; set with `base_stock_seq = n` arrives after deltas n+1, n+2 applied on C | Deliver | C applies set + Σ deltas with seq > n already applied; all sites converge | Critical | U, N | CS §5.3 rule 3, BR-024 |
| TC-213 | Stock | One sale, one event | Order on A reduces stock | Inspect outbox | Only `stock.adjusted` from the order-item hook; the `*_set_stock` fallback is suppressed by order context | Critical | I | CS §5.3 rule 3 |
| TC-214 | Stock | Fallback delta from POS/ERP | Plugin calling `wc_update_product_stock()` outside orders | Change stock 20 → 17 | `stock.adjusted` delta −3 (new value − `_svmp_stock_baseline`), reason `pos`/`unknown`; baseline updated to 17 inside ApplyContext | High | I | CS §4, §5.3 rule 3 |
| TC-215 | Stock | Exactly-once transaction | Fault: kill PHP after the stock write, before commit | Deliver delta; retry | Transaction rolled back (no stock change, no inbox row); retry applies the delta once | Critical | F | CS §5.3 rule 3 |
| TC-216 | Stock | Refund restock | Refund with "restock items" on B | Process refund | `stock.adjusted` positive delta via `woocommerce_restock_refunded_item`, reason `refund` | High | N | CS §5.3 rule 3 |
| TC-217 | Detection | Fatal error after save | Fault: PHP fatal after `$product->save()` on A, before `shutdown` | Wait 5 min | `collecting` row promoted by the sweep; event delivered; nothing lost | Critical | F | CS §5.3 rule 5 |
| TC-218 | Terms | Brands and term deletion | `product_brand` term on A; then delete a tag | Sync | Brand created and mapped on copies; tag deletion propagated via `delete_term` | Medium | N | CS §5.4 |
| TC-219 | Terms | Attribute taxonomy deleted | Global attribute used by a product | Delete attribute on A | Attribute-deleted event handled per rules; copies not left with broken attributes; `ga_` map updated | Medium | N | CS §4, §5.4 |
| TC-220 | Apply | GTIN already used | Destination has another product with same GTIN | Deliver | `SVMP-E3003` → `needs_admin` with link to the clashing product | Medium | N | CS §11 |
| TC-221 | Apply | Downloadable files | Downloadable product with file on source host and one external URL | Sync with setting off, then on | Off: files not synced; on: only source-host file accepted | High | X | CS §9.6 |
| TC-222 | Caps | `svmp_view_audit` | User with `svmp_view` only, then + `svmp_view_audit` | Open audit log and export | Denied without the capability (IPs hidden); allowed with it; export audited | High | I | CS §9.6 |
| TC-223 | Notifications | Site offline alert | Email recipients and a webhook configured | Stop C for 16 min; restart | One "site offline" message per channel after 15 min (throttled to 1 per type/site/hour); "site recovered" after restart; webhook signed; each delivery in the audit log (`notification`) | High | N | CS §13 |
| TC-224 | Notifications | Other alert types | Same | Trigger needs-admin increase, key revocation, identity mismatch, new conflict, drift above threshold; wait for daily digest | One message per event type within throttle; digest sent once a day | Medium | N | CS §13 |
| TC-225 | Privacy | Policy text, exporter and eraser | Audit entries for user U | Tools → Export/Erase Personal Data for U | Policy text present; audit rows of U exported/erased; no customer data in any svmp table | Medium | I | CS §9.6 |
| TC-226 | WC edit | Source-controlled fields read-only on copies | Copy on B; price owned by source | Open edit screen on B | Price field rendered read-only with a note naming the source site; locally editable fields stay editable | Medium | S | CS §14 |
| TC-227 | Admin | Admin bar status item | H unreachable from A | Load any admin page on A | Admin bar item shows connection problem for users with `svmp_view`; hidden for others | Low | S | CS §14 |
| TC-228 | Linking | Variations linked within parent | Variable products linked by SKU; variation SKUs overlap with another product's | Link | Variations matched only inside the linked parent | High | I | CS §4 |
| TC-229 | Dispatch | Lane-level authentication error | B's key revoked while 50 deliveries are queued | Dispatch | E2003 holds the whole lane (`held`, reason `auth`); **no** delivery is dead-lettered one by one; `needs_admin` count unchanged; after re-keying, the lane drains in order automatically. Contrast: E2006 and E2010 affect a single item only | High | F | CS §7, BR-043 |
| TC-230 | Outbox | Oversized single event | Variable product whose event exceeds 1 MB after gzip | Save on A | `SVMP-E3106`: the product is excluded with a reason and a product link shown on A; other events unaffected; never retried as 413 | Medium | I | CS §6.1, §11 |

### 2.22 Canonical spec v1.2: canonical state, workers, error codes, claim

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-231 | Events | Incremental field delta | Synced product on A | Change only `regular_price` on A | Event carries the value of `regular_price` only, plus `field_hashes` for every sync-eligible field; Hub merges it into `svmp_product_state` and sets `field_versions.regular_price` to the new version | Critical | C, I | CS §5.3 rule 1, §17.4 |
| TC-232 | Delivery | Payload per destination applied version | B applied v5; C newly linked (no applied version); A emits v7 changing `name` (v6 changed `description`) | Dispatch | B receives `description` and `name` (changed after v5), filtered by B's rules; C receives the full eligible field set filtered by C's rules; neither receives excluded keys | Critical | I, N | CS §5.3 rule 1, §16 |
| TC-233 | Events | Self-healing canonical state | Corrupt one field in the Hub state for product P | Change another field of P on A | Hub detects `field_hashes` mismatch, requests `GET /node/product/{id}/snapshot` from A, repairs state, then dispatches; destinations converge | High | N | CS §5.3 rule 1 |
| TC-234 | Apply | No-op suppression | B already holds A's current values | Deliver an apply whose values equal B's `_svmp_hash`-tracked values | No DB write and no `woocommerce_update_product` for unchanged fields; result `applied` with zero changed fields; no outbox row on B | High | I | CS §5.3 rule 1, §18.5 |
| TC-235 | State | Canonical state size (D-30) | D-10k (and D-100k in PERF-04b) synced | Measure `svmp_product_state` data + index size | Size per product recorded and compared with 1–2 KB compressed per product (CS §17.4); report flags > D-30 budget | Medium | P | CS §17.4, D-30, PTP PERF-04b |
| TC-236 | Worker | `wp svmp worker` limits | Hub with pending lane work | Run `wp svmp worker --max-runtime=55 --memory-limit=256M`; then a run with a forced memory climb | Exits cleanly before 55 s, and before 80 % of the memory limit in the second run; leases released; results recorded; exit code 0 | High | I | CS §18.1, BPP §3.4 |
| TC-237 | Worker | Overlap and several workers | Cron loop with `flock`, plus a daemon worker on the same Hub | Run both for 30 min with deliveries flowing | `flock` prevents a second cron copy; daemon and cron share work through leases; no delivery sent twice within a valid lease (at volume: CONC-06) | Critical | F | CS §18.2, PTP CONC-06 |
| TC-238 | Worker | Graceful stop [P] | Daemon worker mid-batch | Send `SIGTERM` | In-flight requests finish (≤ 25 s), results recorded, leases released, process exits; nothing re-sent except items without a recorded result | Medium | F | BPP §3.4 |
| TC-239 | Worker | Hub without a server runner | Hub with WP-Cron only (`DISABLE_WP_CRON` false, no system cron) | Open Site Health and the Overview; try to start a job of 5,000 items | Site Health "critical: server runner required on the Hub"; banner on every Hub screen; job start blocked above the threshold with an explanation [P, BPP RK-4] | High | I, S | CS §18.1 |
| TC-240 | Worker | Node without cron | B without system cron | Deliver realtime changes; open B's dashboard and the Hub's Destination health | Applies still happen (inbound Hub requests); B and the Hub show "Background runner may be missing"; latency reported as best effort; lane not held | High | N | CS §7, §18.1 |
| TC-241 | Worker | Browser never drives processing | Job and realtime traffic running; no admin page open for 30 min | Count processed items; then open the Jobs screen and keep it open for 5 min | Progress continues with no browser open; admin page loads and polling execute no lane or job work (only the watchdog check of CS §18.2); counts identical with and without an open tab | Critical | N | CS §18.1, §19 |
| TC-242 | Errors | New v1.2 codes classified | FakeNode scripted responses | Return E1007, E1008, E2010; force E5004 (lease lost) and E5005 (source unreachable > job timeout) | E1007 temporary, lane capacity decreased; E1008 temporary, unprocessed remainder re-queued; E2010 permanent but not dead-lettered (dropped, logged, Drift); E5004 temporary, worker re-queued; E5005 job `failed`, resumable | High | U, C | CS §11, §21 |
| TC-243 | Delivery | Job and priority columns | Realtime edit, an initial sync job and a reconcile | Inspect `svmp_deliveries` | Realtime rows `priority = 0`, `job_id` null; job rows `priority = 5` with `job_id`; reconcile rows `priority = 9` | Medium | I | CS §17.1, §18.3 |
| TC-244 | Apply | Batch apply efficiency | apply-batch of 25 products sharing categories, 5 variable parents | Apply with a hook spy and query log | Term counting deferred with one recount at batch end; `WC_Product_Variable::sync` once per parent; runtime cache flushed between items; no direct postmeta writes | High | I | CS §18.5 |
| TC-245 | Release | "Supports 100k" claim gated | Release candidate build | Search readme, docs, UI strings and marketing copy; check the G14 record | The claim appears only if PTP §10 exit criteria are recorded as passed; otherwise only measured, environment-qualified wording is present | High | M | CS §20, PTP §10 |

### 2.23 Relationships and modes (TC-MODE-*)

IDs and scenarios as reserved in SMF §10.2, with full expected results. Fixture: `A → B` and `A → C` as stated in each row; "Drift" is the copy status for a local edit to a source-controlled field.

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-MODE-01 | One-way | Synced fields read-only on destination | `A → B` one-way, `protect_excluded_only`; B excludes `menu_order` | Open B's product edit screen | Source-controlled fields read-only with "Controlled by A"; excluded `menu_order` editable | High | S | CS §15, D-29 |
| TC-MODE-02 | One-way | Reverse edit via another channel | as 01 | Change `name` on B via `wc/v3` REST | No product event leaves B; `_svmp_modified_fields` contains `name`; copy shows Drift; A and C unchanged | Critical | N | CS §15, §5.3 rule 4b |
| TC-MODE-03 | One-way | Drift cleared by next source change | as 02 | Change `name` on A | B overwritten with A's name; Drift cleared; `name` removed from `_svmp_modified_fields` | High | N | CS §15 |
| TC-MODE-04 | One-way | Reverse edit reaches the Hub (stale rule cache) | as 01; B's cached rules still say two-way with `name` incoming | Edit `name` on B | Event rejected at the Hub with **SVMP-E2010**; not retried; not counted in Failed / `needs_admin`; logged; copy marked Drift; A unchanged | Critical | N, F | CS §15, §21 |
| TC-MODE-05 | One-way | `allow_and_keep` | `A → B`, `allow_and_keep` | Edit description on B; change description on A twice | B keeps its text; both A changes skipped for that field on B; status "Modified copy"; other fields still sync | High | N | CS §15 |
| TC-MODE-06 | One-way | Reset to source | as 05 | "Reset to source" on B | Field removed from `_svmp_modified_fields`; a reconcile delivery restores A's description; audit entry | Medium | N | SMF §3.3 |
| TC-MODE-07 | One-way | `allow_until_next_change` | `A → B`, `allow_until_next_change` | Edit price on B; then change price on A | B keeps its value until A's change, then takes A's value | High | N | CS §15 |
| TC-MODE-08 | Two-way | Allowed field round trip, no loop | `A → C` two-way, `incoming_fields = [regular_price]` | Change regular price on C | Proposed change → `resolve` apply on A → A emits v+1 → B and C receive v+1; C's apply is a no-op (no save hooks); total events = 2 (C's proposal, A's v+1); no further events within 10 min | Critical | N | CS §15, §5.3 rule 4 |
| TC-MODE-09 | Two-way | Disallowed field | as 08 | Change `name` on C | Not sent, or rejected with E2010 if it reaches the Hub; A unchanged; copy on C Drift | Critical | N | CS §15, §21 |
| TC-MODE-10 | Two-way | Source offline | as 08; A offline | Change price on C | Proposal `held` in A's lane; B unchanged; after A returns: A applies, v+1 fans out; nothing lost | High | N, F | CS §15, §7 |
| TC-MODE-11 | Two-way | Conflict, source wins (source newer) | as 08; policy `source_wins` | Change price on C at t, on A at t + 5 s | Conflict detected; A's value wins; C's value stored in `svmp_conflicts`; all stores end with A's value | Critical | N | CS §8, §15 |
| TC-MODE-12 | Two-way | Conflict, source older | as 08 | Change price on A at t, on C at t + 5 s | Held for review (`conflict`); no value distributed until resolved; resolution goes to A as `resolve`, then v+1 | High | N | CS §8 |
| TC-MODE-13 | Direction | Product created on destination (one-way) | `A → B` only | Create a product on B | B is its source; nothing sent to A or C | High | N | CS §15 |
| TC-MODE-14 | Direction | Opposite one-way pairs | `A → B` and `B → A` | Create a product on A and one on B | Each appears on the other as a copy; each product has exactly one source | High | N | CS §15 |
| TC-MODE-15 | Stock | Shared stock independent of mode | Shared stock; `A → B` one-way | Sell 2 on B | `stock.adjusted −2` reaches A and C | Critical | N | CS §15, §5.3 rule 3 |
| TC-MODE-16 | Routing | No relationship, no delivery | No `A → C` relationship | Change a product on A | No delivery row for C | High | I | CS §15 |
| TC-MODE-17 | Status | Relationship paused | `A → B` paused | Change a product on A; resume | Deliveries `paused`, then drained in order; nothing lost | High | N | CS §15, §6.1 |
| TC-MODE-18 | Change | One-way → two-way with a field | `A → B` one-way | Switch to two-way with `name` incoming; save | Confirmation shows counts of affected copies before save; audit with before/after | Medium | S | CS §15 (overwrite warnings) |
| TC-MODE-19 | Change | Policy change with locally kept values | `allow_and_keep` with 40 modified copies | Switch to `protect_excluded_only` | Confirmation names "40 copies with locally kept values"; nothing overwritten until the source changes those fields | High | S, N | CS §15, SMF §7.1 |
| TC-MODE-20 | Direction | Product created on destination (two-way) | `A ↔ C` two-way for `regular_price` | Create a product on C | C is its source; it is routed only along relationships whose source is C; the two-way setting on `A → C` does not make A its source | High | N | CS §15 |
| TC-MODE-21 | Isolation | E2010 never holds the lane | `A → B` one-way; 200 deliveries queued to B | Make B emit 20 reverse edits that reach the Hub | 20 × E2010 logged; B's lane stays open; the 200 deliveries drain normally | High | F | CS §7, §21 |

### 2.24 Field exclusion preservation (TC-FX-*)

IDs as reserved in SMF §10.1 (per-field-type table in SMF §5.2). "Unchanged" means: same value, same `post_modified`, and no save hook fired for that field on the destination. Every case also asserts that the payload sent to the excluding destination has no key for the excluded field.

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-FX-01 | Scalar | Name excluded | B excludes `name`; B's copy has a local name | Change name and price on A | B: price updated, name unchanged | Critical | N | CS §16 |
| TC-FX-02 | Rich text | Description cleared on source | B excludes `description` | Clear the description on A | B's description unchanged (not emptied) | Critical | N | CS §16 |
| TC-FX-03 | Price | Regular price excluded | B excludes `regular_price`; price rule ×1.2 on B | Change regular price on A | B's regular price unchanged; price rule not evaluated | Critical | N | CS §16 |
| TC-FX-04 | Price/date | Sale group excluded | B excludes sale price group | Schedule a sale on A | B: sale price and both sale dates unchanged | High | N | CS §16 |
| TC-FX-05 | Enum | Status excluded | B excludes `status` | Set A's product to Draft | B's copy stays Published | High | N | CS §16 |
| TC-FX-06 | Reference | Tax class excluded | B excludes `tax_class`; class "reduced" missing on B | Set A's tax class to "reduced" | B unchanged; no E3104 | High | N | CS §16 |
| TC-FX-07 | Term list | Categories excluded | B excludes categories; B's copy has X, Y | Change A's categories; then remove all categories on A | B keeps X, Y both times; default category not assigned | Critical | N | CS §16 (lists) |
| TC-FX-08 | Reference list | Upsells excluded | B excludes upsells | Change A's upsells | B's upsells unchanged; on included lists unresolved refs are dropped with a warning, never cleared | High | N | CS §16 (lists) |
| TC-FX-09 | Media | Images none | B images = none | Replace A's featured image and gallery | No download on B; B's images unchanged; delivery `succeeded` (not `partial`) | High | N | CS §16 |
| TC-FX-10 | Attributes | Attributes excluded | B excludes attributes (simple product) | Change A's attributes | B's attributes unchanged | High | N | CS §16 |
| TC-FX-11 | Variations | Variation price excluded | Variable product; B excludes variation `regular_price` | Change the price of 2 of 6 variations on A | All 6 variations on B keep their local prices; other variation fields update | Critical | N | CS §16 (variations) |
| TC-FX-12 | Variations | Variation structure off | B excludes attributes | Add and delete a variation on A | No variation created or deleted on B; linked variations still receive included field updates | High | N | SMF §5.2 |
| TC-FX-13 | Meta | Allow-listed meta for one destination | `_k` allow-listed for C only | Change `_k` on A; delete `_k` on A | C updated, then deleted via `meta_deleted`; B's `_k` unchanged throughout | Medium | N | SMF §5.2 |
| TC-FX-14 | Stock | Independent inventory | B inventory `independent` | Sell 2 on A; set stock 50 on A | B's stock unchanged; no stock deliveries to B | Critical | N | CS §16, §5.3 rule 3 |
| TC-FX-15 | Create-only | Slug set on create only | B `slug` on create only | Create a product on A; change the slug on A | B created with A's slug; later slug change not applied | Medium | N | SMF §5.2 |
| TC-FX-16 | Lifecycle | Status excluded vs deletion policy | B excludes `status`; deletion policy `draft` | Trash the product on A | B's copy becomes Draft through the deletion policy; status rule not involved | Medium | N | SMF §5.2 |
| TC-FX-17 | Full snapshot | New destination with exclusions | D new (no applied version), excludes `description` | Initial sync | Full eligible set sent, without `description`; D's pre-existing linked products keep their descriptions | Critical | N | CS §5.3 rule 1, §16 |
| TC-FX-18 | Self-healing | Full snapshot path keeps exclusions | Corrupt Hub state so `field_hashes` mismatch | Next change on A | Hub requests a full snapshot; payload to B still omits excluded fields | Critical | N | CS §5.3 rule 1 |
| TC-FX-19 | Re-include | Re-including does not back-fill | B excluded `description` while A changed it | Re-include `description` for B; change only `name` on A | B receives `name` only (no back-fill); "Apply to existing copies" requires a dry-run preview and runs as an `apply_rules` job (TC-JOB-21) | Critical | N | CS §16 |
| TC-FX-20 | Timing | Exclusion added while pending | Exclude `description` for B while a delivery to B is `pending` | Let the lane drain | Delivered payload has no `description` (rules re-checked at dispatch) | High | N | SMF §4.3 |
| TC-FX-21 | Precedence | Product-level lock beats destination exclusion | B excludes `description`; product P has "sync description" | Change the description of P and of Q on A | P updated on B ("Locked by product setting"); Q unchanged | High | U, N | CS §16 (resolution order) |
| TC-FX-22 | Applicability | Fields shown per product type | Rules screen with only External selected | Open the field list | Stock, shipping, variation and grouped fields not shown | Medium | S | CS §16 (applicability) |
| TC-FX-23 | Link phase | Exclusions hold when linking existing products | B already has 500 products matching A's SKUs, with local names; B excludes `name` | Initial sync with Link phase | Linked copies keep their names; included fields updated; no excluded key in any batch | Critical | N | CS §16, §17.3 |
| TC-FX-24 | Verify/reconcile | Repairs never write excluded fields | B excludes price; prices on B differ from A; descriptions on B modified by SQL | Run the Verify phase and a reconcile | Price differences ignored (not drift); descriptions repaired; prices unchanged | Critical | N | CS §7, §16, §17.3 |

### 2.25 Jobs (TC-JOB-*)

Fixture: D-10k on A unless stated; target B (and C where stated); worker in cron-loop mode. At-volume counterparts are cited in the Ref column.

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-JOB-01 | Create | Initial sync job from the wizard | `A → B` relationship | Complete the setup wizard; review dry run; start | One `svmp_jobs` row (`initial_sync`, `queued` → `running`, `priority_class = bulk`) and one `svmp_job_targets` row per destination; dry run showed discovered, eligible and skip reasons that match the job's Discover counts | Critical | N | CS §17.1 |
| TC-JOB-02 | Create | Runner check before start | Hub runner heartbeat stale | Start a job | Blocked above the threshold with "server runner required" and setup link [P]; below it, allowed with a warning | High | S | CS §18.1, BPP RK-4 |
| TC-JOB-03 | Controls | Pause and resume at each phase | Job running | Pause during Discover, Link, Transfer, Media, Verify; resume each | State `paused` (reason `admin`) within one batch; no new requests while paused; resume continues from the checkpoint; nothing lost or repeated beyond the in-flight batch | High | N | CS §17.3 controls |
| TC-JOB-04 | Controls | Cancel | Job in Transfer at 30 % | Cancel with confirmation | New work stops; in-flight items finish; state `cancelled`; created copies stay and are listed in the job report; audit entry | High | N | CS §17.3 controls |
| TC-JOB-05 | Recovery | Restart from checkpoint after crash | Job at 40 % | SIGKILL the worker; restart it after 6 min | Resumes from the checkpoint; rework ≤ 1 batch per destination; final counts correct | Critical | F | CS §17.3, PT-06, REC-01 |
| TC-JOB-06 | Recovery | Restart from scratch | Completed job | "Restart from scratch" | Discover re-runs; 0 new products on B; items `skipped_stale` or no-op `succeeded` | Critical | N | CS §17.3, REC-05 |
| TC-JOB-07 | Browser | Browser closed | Job started from the UI | Close the browser after 1 min; reopen after 20 min | Job progressed while closed; dashboard shows server counts and "Updated N s ago from server"; text states jobs continue after the browser is closed | Critical | N | CS §18.1, §19 |
| TC-JOB-08 | Watchdog | Stalled detection and recovery | Job running | Stop all Hub runners at T0; restart at T0 + 10 min | State `stalled` with reason "background runner not running" by T0 + 3 min; UI "Stalled: awaiting recovery"; first progress ≤ 2 min after restart; state back to `running` | Critical | F | CS §17.2, §18.2, PT-07, REC-02 |
| TC-JOB-09 | Watchdog | Watchdog without its recurring action | AS recurring watchdog action deleted; lease expired | Load any Hub admin REST route; receive a Node heartbeat | Watchdog runs from the admin call / heartbeat intake; job marked `stalled`; `processing` deliveries older than 5 min returned to `pending` | High | I | CS §18.2 |
| TC-JOB-10 | Catch-up | Changes during the job | Job at 50 % | Edit 200 products on A (already sent and not yet sent) | Realtime deliveries apply the newer versions; superseded bulk items `skipped_stale`; final values on B equal A; nothing applied twice (at volume: CONC-08) | Critical | N | CS §17.3 phase 5, §18.3 |
| TC-JOB-11 | Verify | Verification phase | Job completed Transfer; 30 products on B altered by SQL, 5 copies deleted | Let Verify run | Digest finds the 35 items; re-queued once automatically; remaining differences reported; job `completed` or `completed_with_errors` accordingly (at volume: REC-08) | High | N | CS §17.3 phase 6 |
| TC-JOB-12 | Counters | Counts accuracy vs DB | Job with mixed outcomes; FI-05/FI-06 style crashes | Compare `svmp_job_targets` counters with `wp svmp jobs recount` and with the delivery table | Counters equal the recount exactly; progress requests issue no `COUNT(*)` over deliveries (query log) | Critical | I, F | CS §17.1, REC-07 |
| TC-JOB-13 | Progress | Percent formula | 10,000 discovered, 1,000 skipped by filter, 2 destinations | Run to 50 % | `percent = (succeeded + failed_perm) / (9,000 × 2)`; skipped items shown separately with reasons, not in the denominator | High | U, I | CS §19 |
| TC-JOB-14 | Progress | ETA rules | New job | Observe the ETA from start; inject a rate oscillation (CV > 0.5) mid-job | "Calculating…" until ≥ 5 samples and ≥ 1 % done; ETA shown only while rate CV < 0.5; never a simulated value | High | U, S | CS §19 |
| TC-JOB-15 | Failure | Source unreachable beyond job timeout | Test config `SVMP_JOB_TIMEOUT=900` | Take A down during Transfer for 20 min | Job `failed` with E5005; "Resume" continues from the checkpoint with ≤ 1 batch rework (FI-12, REC-06) | High | F | CS §17.2, §21 |
| TC-JOB-16 | Failure | Lease lost | Two workers | SIGSTOP worker 1 past its lease; SIGCONT | Worker 2 takes over; worker 1's late writes rejected; E5004 logged; counters not double-counted (REC-03) | Critical | F | CS §18.2, §21 |
| TC-JOB-17 | Discover | Keyset discovery and cursor checkpoint | 10,000 products with ID gaps | Run Discover; kill the worker after page 7; restart | Pages of 500 using `ID > :cursor` (no OFFSET in the query log); `svmp_export_cursors` resumes at page 8; every eligible ID discovered exactly once | High | I, F | CS §17.3 phase 1 |
| TC-JOB-18 | Link | Link phase | D-link-shaped data on B (overlapping, duplicate and type-mismatched SKUs) | Initial sync with linking | Exact SKU/GTIN matches linked; duplicates and type mismatches go to "Needs review"; never auto-linked; 0 duplicate products created (PERF-13 at volume) | Critical | N | CS §4, §17.3 phase 2 |
| TC-JOB-19 | Media | Media as a separate phase | Images enabled | Run the job; pause media only | All fields complete before media; pausing media does not stop fields or realtime; media uses its lower slot share | High | N | CS §17.3 phase 4, §18.3 |
| TC-JOB-20 | Outcome | Completed with errors | 20 poison products (fault hook) | Run the job | Exactly 20 items `needs_admin` with codes and links; state `completed_with_errors`; others `succeeded` | High | F | CS §17.2, FI-14 |
| TC-JOB-21 | Rules job | "Apply to existing copies" | Re-included field (TC-FX-19) | Run preview; start the `apply_rules` job | Preview count equals the items updated; only the re-included field is sent; audit records who started it | High | N | CS §16, §17.1 |
| TC-JOB-22 | States | Automatic pause reasons | Job running | Trigger backpressure, a maintenance window on B, an open circuit, and Hub storage above budget | `paused` with reasons `backpressure`, `maintenance_window`, `circuit_open`, `hub_storage`; each resumes automatically when the condition clears; UI shows the reason and time | High | N, F | CS §17.2, §18.4 |
| TC-JOB-23 | Samples | Per-minute samples | Job running 15 min | Inspect `svmp_job_samples` | One sample per minute per job (timestamp, succeeded, failed, processing); retention per data-model | Medium | I | CS §19 |
| TC-JOB-24 | Apply | Incomplete batch | B's adapter slowed so 25 items exceed the 20 s budget | Dispatch a batch | Response lists the processed subset with `incomplete: true` (E1008); remainder re-queued; no request > 25 s; no item applied twice | High | F | CS §18.4, §21 |
| TC-JOB-25 | Apply | Very large variable product [P] | Parent with 300 variations | Transfer | Sent as a single-item batch with chunked variation apply and checkpoint; completes within budgets | Medium | F | BPP §14 I-8, FI-14 |
| TC-JOB-26 | Permissions | Job capabilities | Users with `svmp_view` only and with `svmp_operate` | Create, pause, cancel, view a job | `svmp_view`: read only, write routes 403 `SVMP-E2006`; `svmp_operate`: allowed; all actions audited | High | I | CS §9.6 |
| TC-JOB-27 | Fairness | Two jobs to one destination | A and C each start a job to B | Run concurrently | B never exceeds its admission limit; rates within ±20 % of each other [P]; realtime to B still meets PT-05 shape (CONC-01) | Medium | N, P | CS §18.3 |

### 2.26 Priority classes and lanes (TC-PRIO-*)

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-PRIO-01 | Slots | Realtime not starved during bulk | B lane concurrency C = 3; bulk job queued 5,000 items to B | Make 1 edit/s on A for 10 min | Bulk never uses more than 2 slots; whenever realtime items wait, ≥ 1 slot is reserved for them; realtime latency stays within 2 × PT-01 shape on the dev network (CONC-02 at volume) | Critical | I, N | CS §18.3, PT-05 |
| TC-PRIO-02 | Slots | Concurrency 1 | B forced to C = 1 (shared preset) | Bulk job plus realtime edits | Within the single slot realtime is picked first at every batch boundary; bulk proceeds only when no realtime item waits | High | I | CS §18.3 |
| TC-PRIO-03 | Supersede | Newer realtime supersedes pending bulk | Bulk item for product P pending to B | Edit P on A | Realtime version delivered; bulk item for P `skipped_stale`; P applied once with the newest version | Critical | I, N | CS §18.3, §6.3 |
| TC-PRIO-04 | Classes | Reconcile lowest | Realtime, bulk and reconcile items waiting | Dispatch | Pick order realtime (0) → bulk (5) → reconcile (9) within free slots | Medium | U | CS §18.3 |
| TC-PRIO-05 | Media | Media share lower than fields | Job in Transfer with media enabled | Observe slot use | Media and bulk fields combined never exceed `max(1, C-1)`; realtime keeps its reserved slot | High | I | CS §18.3, §18.5 |
| TC-PRIO-06 | Stock | Stock deltas during bulk | Shared stock; job running | 50 orders across A, B, C in 5 min | Deltas travel as realtime; final stock on every store equals the ledger; 0 double-applied (CONC-03 at volume) | Critical | N | CS §5.3 rule 3, §18.3 |
| TC-PRIO-07 | Windows | Maintenance window | Window on B starts mid-job | Observe | Bulk to B stops within one batch; realtime to B continues; bulk resumes at window end (REC-09) | High | N | CS §18.4 |
| TC-PRIO-08 | Ordering | Per-GPID ordering across classes | Bulk v3 of P processing to B; realtime v4 of P arrives | Dispatch | v4 not sent while v3 is `processing`; v4 applied after; final state v4 | Critical | I | CS §6.3, §18.3 |

### 2.27 Adaptive capacity, backpressure and Node self-protection (TC-AIMD-*)

Fixture: FakeNode (integration) or the fault mu-plugin on B (network); lane starts at batch 25, concurrency 2 (Managed preset).

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-AIMD-01 | Decrease | 429 with Retry-After | B returns 429 `Retry-After: 120` | Dispatch | Batch and concurrency halved (25 → 12 or 13 per rounding rule, 2 → 1); no request to B before 120 s; `backoff_until` set; Retry-After capped at 1 h | Critical | I, F | CS §7, §18.4, FI-13 |
| TC-AIMD-02 | Decrease | 503 storm | B returns 503 for 100 % of batches for 5 min, then recovers | Dispatch | Halved on the first 503 down to the minimum (batch 5, concurrency 1); recovery to ≥ 80 % of the prior rate within 10 min after the storm (FI-02) | Critical | F | CS §18.4 |
| TC-AIMD-03 | Decrease | Timeout | Toxiproxy 35 s latency on 20 % of applies | Dispatch | Each timeout halves capacity; E1002 retried; inbox returns stored results for applied-but-unacked items | High | F | CS §18.4, FI-03 |
| TC-AIMD-04 | Decrease | Slow p95 | B's apply time raised so p95 > 10 s | Dispatch 5 batches | Capacity halved; `latency_p95_ms` recorded in `svmp_lanes` | High | I | CS §18.4 |
| TC-AIMD-05 | Decrease | Load hints | B sends `X-Svmp-Load: q=40; t=900; m=88`, then a growing `q` | Dispatch | `m > 85` → decrease and E1007 logged; a growing `q` over consecutive responses → decrease; recorded hint shown on Destination health | High | U, I | CS §18.4 |
| TC-AIMD-06 | Increase | Additive increase | Healthy B (p95 < 4 s, no errors) | Dispatch 30 batches | After every 5 consecutive healthy batches: +5 batch until `max_batch`, then +1 concurrency until `max_concurrency` | High | U, I | CS §18.4 |
| TC-AIMD-07 | Bounds | Never outside limits | Custom preset max batch 30, max concurrency 2 | Long healthy run; long failing run | Batch stays in 5..30 and concurrency in 1..2 | High | U | CS §18.4 |
| TC-AIMD-08 | Limits | Token bucket | `rpm_limit = 30` | Dispatch with unlimited work for 10 min | ≤ 30 requests/min to B in every minute window | High | I | CS §18.4 |
| TC-AIMD-09 | Limits | Hub global concurrency | 6 destinations with work | Dispatch | Never more than 8 outbound requests in flight from the Hub | High | I | CS §18.4 |
| TC-AIMD-10 | Presets | Presets applied | — | Select Shared, Managed, VPS, Custom for B | Batch/concurrency/rpm become 10/1/30, 25/2/120, 50/4/300, or the custom values; change audited; AIMD starts from the preset | Medium | I, S | CS §18.4 |
| TC-AIMD-11 | Node | Time and memory budgets | B adapter slowed; then a memory-heavy item | Send apply-batch | Stops at 20 s or at 75 % of `memory_limit`; returns processed subset and `incomplete: true` (E1008); never a PHP timeout or fatal; peak ≤ 75 % `memory_limit` (PERF-08) | Critical | I, F | CS §18.4, PT-04 |
| TC-AIMD-12 | Retry | 503 without Retry-After | B returns 503 with no header | Dispatch | Normal backoff schedule with jitter (CS §7) plus capacity decrease; deliveries `retry_scheduled`, not lost | High | I | CS §7, §18.4 |
| TC-AIMD-13 | Contract | Load-hint header format | — | Responses with `q;t;m`, with `l`, with garbage, without the header | Parsed when valid; `l` optional; malformed or missing header ignored (no decrease, warning logged once); never trusted beyond the defined keys | Medium | U, C | CS §18.4 |

### 2.28 Progress API and polling (TC-PROG-*)

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-PROG-01 | ETag | 304 when unchanged | Paused job | `GET admin/jobs/{id}/progress` twice with `If-None-Match` | First 200 with `ETag`; second 304 with no body | High | C, I | CS §19 |
| TC-PROG-02 | ETag | 200 when changed | Running job | Poll with the previous ETag after a counter flush | 200 with a new ETag and the new counters | High | C, I | CS §19 |
| TC-PROG-03 | Transport | One request for all active jobs | 3 active jobs | Open the Jobs monitor | One `GET admin/jobs?state=active` per interval returns all three; no per-job requests from the monitor | High | S | CS §19 |
| TC-PROG-04 | Polling | Visibility and intervals | Jobs monitor open | Running job visible; job finishes (idle); switch the tab hidden for 10 min | 5 s while visible and running; 30 s when idle; 0 requests while hidden; immediate refresh on return (PERF-10) | High | S | CS §19, PT-08 |
| TC-PROG-05 | Transport | Heartbeat not used | Any Hub screen open 10 min | Inspect requests | No progress data via WordPress Heartbeat (`admin-ajax.php` heartbeat ticks carry no svmp payload) | Medium | S | CS §19 |
| TC-PROG-06 | Performance | Progress request cost | 3 active jobs, 1M delivery rows | Poll 1,000 times | Server time p95 ≤ 150 ms (PERF-10 on R1); no `COUNT(*)` over deliveries | High | P | CS §19, PT-08 |
| TC-PROG-07 | UI | Freshness and persistence text | Running job | Observe the dashboard | "Updated N s ago from server" ticks from the response's `updated_at`; text states jobs continue after the browser is closed | Medium | S | CS §19 |
| TC-PROG-08 | Accuracy | No simulated progress | Job paused by backpressure | Watch the bar for 2 min | Bar and counts do not move while the server counters do not move; no client-side interpolation | High | S | CS §19 |
| TC-PROG-09 | Security | Progress needs `svmp_view` | User without `svmp_view`; valid ETag from another user | Request progress with `If-None-Match` | 401/403 before any 304 is computed; responses `Cache-Control: private` | High | I, X | CS §9.6 |
| TC-PROG-10 | Load | Many tabs | 20 tabs from 3 users | 30 min | Each tab ≤ 1 request / 5 s; progress p95 unchanged; Hub CPU increase bounded (CONC-09) | Medium | P | CS §19, PT-08 |

### 2.29 New admin screens (TC-UI-*)

Mockup references are the Round 3 artboards in `docs/design/mockups/`.

| ID | Area | Title | Prerequisites | Steps | Expected result | Sev | Level | Ref |
|---|---|---|---|---|---|---|---|---|
| TC-UI-01 | Setup wizard | Full flow | Paired A, B, C | Choose source A, destinations B and C, mode, rules (inherited defaults), preset; review dry run; start | Each step validates; dry run shows counts, skip reasons, time estimate from a sample batch, Hub storage and destination disk estimates; start creates the job (TC-JOB-01) and lands on Job details | High | S, N | `SetupWizard`, CS §17 |
| TC-UI-02 | Setup wizard | Blocking conditions | Hub runner missing; destination without relationship | Walk the wizard | Runner problem shown with fix instructions before start; missing relationship created inside the wizard with overwrite warning | Medium | S | `SetupWizard`, CS §18.1 |
| TC-UI-03 | Jobs monitor | List and actions | Jobs in all nine states | Open the Jobs monitor; filter; act | Each state has glyph + label + last change time; actions shown per capability (pause, resume, cancel, restart); history paginated | High | S | `Jobs`, CS §19 |
| TC-UI-04 | Job details | Initial sync dashboard | Running job to B and C | Open Job details | Phase stepper; per-destination counters (discovered, eligible, skipped by reason, pending, processing, succeeded, failed temp/perm, retrying, cancelled, media pending/done); rate chart with "View as table"; ETA or "Calculating…"; errors link to Failures | High | S | `JobDetail`, CS §17.1, §19 |
| TC-UI-05 | Job details | Every job state | Seeded jobs in each state (mockup Tweaks: state) | Open each | Queued, Running, Paused (with reason), Retrying, Completed, Completed with errors, Failed, Cancelled, "Stalled: awaiting recovery" each rendered as designed with reason text | High | S | `JobDetail`, CS §17.2 |
| TC-UI-06 | Performance | Controls | `svmp_manage_connections` (or the capability chosen in Phase 3) | Change preset, caps, windows for B | Live AIMD values shown per destination; change requires confirmation; audited; invalid values rejected | Medium | S | `Performance`, CS §18.4 |
| TC-UI-07 | Relationships | Create and edit a relationship | `svmp_manage_rules` | Create `A → B`, choose mode, `incoming_fields` (empty by default for two-way), `local_edit_policy` | Saved with audit; two-way cannot be saved with an implicit field list; field list filtered by applicability | High | S | `Relationships`, CS §15 |
| TC-UI-08 | Relationships | Provenance and overwrite warnings | Network default, B override, product lock | Open B's rules; switch a field from excluded to synced | Values labelled *Inherited (global)*, *Overridden for this destination*, *Locked by product setting*; confirmation shows counts of copies that would be overwritten; "Apply to existing copies" offered as a separate job | Critical | S | `Relationships`, CS §15, §16 |
| TC-UI-09 | Health | Destination health | B degraded (high p95, open circuit), C healthy, D runner missing | Open Destination health | Per destination: lane state, circuit, concurrency/batch, p95, error rate, `backoff_until`, last load hint, runner status, last contact; statuses with glyph + text | High | S | `Health`, CS §7, §18.4 |
| TC-UI-10 | Reconciliation | Run and repair | Drift seeded on B | Choose scope (product, site, job); run; review; repair | Findings list differences per field, excluding excluded fields; repair starts a `reconcile` job; results visible in Jobs | High | S, N | `Reconcile`, CS §7 |
| TC-UI-11 | Store screens | Products list and edit per mode | Copies in one-way (Drift present) and two-way relationships | Open B's Products list and edit screen (mockup Tweaks: mode) | Column shows Source/Copy/Detached and statuses incl. Drift; edit screen read-only for source-controlled fields per mode; `incoming_fields` editable in two-way | High | S | `Products`, `ProductEdit`, CS §14, §15 |
| TC-UI-12 | A11y | New screens accessible | All seven new screens, all main states | axe + keyboard pass + screen reader on Setup wizard and Job details | Zero serious/critical; progress updates announced politely and at most once per interval; wizard steps reachable by keyboard; chart table alternative | High | A | WCAG 2.2 AA |
| TC-UI-13 | Copy | Wording rules | New screens | Review copy | No simulated or optimistic wording; no "supports 100k" text; error codes shown with message and action; "Failed" only as umbrella count | Medium | M | CS §6.1, §19, §20 |
| TC-UI-14 | Errors | Error and empty states | Progress endpoint returns 500; no jobs yet | Open Jobs monitor and Job details | Error state with retry and code; last known values marked stale with their time; empty state links to the setup wizard | Medium | S | ui-concept §6 |

## 3. Owner acceptance criteria → test cases

AC-01…AC-15 are the original brief's criteria. AC-16…AC-21 come from the owner's high-performance requirements (CS Part B). Where an at-volume test exists, the PTP ID is listed; a criterion that depends on a PT target is accepted only when that PT passes on R1 (CS §20).

| # | Owner acceptance criterion | Covered by |
|---|---|---|
| AC-01 | A product created on website A syncs to B, C and D | TC-073, TC-074, TC-078, TC-079, TC-053 |
| AC-02 | Any authorised website can originate a product | TC-034, TC-045, TC-073 (run with A, B, C as origin), TC-131, TC-MODE-13, TC-MODE-14, TC-MODE-20 |
| AC-03 | Source identity is traceable | TC-025, TC-026, TC-027, TC-046, TC-166, TC-201 |
| AC-04 | Primary (source) and synced copies are distinguishable | TC-033, TC-162, TC-150, TC-UI-11 |
| AC-05 | Every job has a status and history | TC-054, TC-062, TC-148, TC-161, TC-192, TC-UI-03, TC-UI-05 |
| AC-06 | Failures are actionable | TC-060, TC-085, TC-086, TC-148, TC-151, TC-178, TC-011, TC-220, TC-229, TC-JOB-20 |
| AC-07 | Admins can filter, inspect and retry | TC-146, TC-147, TC-148, TC-062, TC-170 |
| AC-08 | Each website logs incoming and outgoing activity | TC-161, TC-042 |
| AC-09 | Temporary failures do not lose events | TC-040, TC-048, TC-056, TC-064, TC-065, TC-071, TC-024, TC-200, TC-209, TC-217, TC-AIMD-12; PTP FI-01…FI-15 |
| AC-10 | Retries do not duplicate | TC-049, TC-063, TC-097, TC-098, TC-100, TC-188, TC-200, TC-201, TC-209, TC-212, TC-213, TC-215, TC-JOB-06, TC-AIMD-03; PTP invariant audit (§6.5) |
| AC-11 | No synchronisation loops | TC-023, TC-025, TC-043, TC-044, TC-189, TC-190, TC-191, TC-MODE-08; PTP PERF-15 |
| AC-12 | Conflicts follow the configured rules | TC-114 – TC-121, TC-102, TC-202, TC-MODE-11, TC-MODE-12; PTP CONC-04 |
| AC-13 | Adding websites needs no N² configuration | TC-053, TC-002, TC-MODE-16 |
| AC-14 | The exact failing destination is identifiable | TC-064, TC-085, TC-148, TC-144, TC-071, TC-223, TC-UI-09 |
| AC-15 | Usable at scale | TC-146, TC-160, TC-184, TC-194, TC-195, TC-PROG-06; targets PT-01…PT-08 (CS §20) via PTP |
| **AC-16** | **Initial sync of 100,000+ products completes reliably** | TC-JOB-01, TC-JOB-05, TC-JOB-10, TC-JOB-11, TC-JOB-17, TC-JOB-18, TC-JOB-24, TC-JOB-25; PTP PERF-03, PERF-04 (PERF-04b for variable), PERF-13, PERF-14, FI-01…FI-15, REC-01, REC-04 (PT-02, PT-06). The "supports 100k" wording additionally needs TC-245 and PTP §10 |
| **AC-17** | **Jobs run in the background independent of the browser** | TC-JOB-07, TC-JOB-08, TC-JOB-09, TC-241, TC-236, TC-237, TC-239, TC-240; PTP REC-02, FI-11 (PT-07) |
| **AC-18** | **Progress is accurate and server-side** | TC-JOB-12, TC-JOB-13, TC-JOB-14, TC-JOB-23, TC-PROG-01…TC-PROG-10, TC-UI-04; PTP PERF-10, REC-07, CONC-09 (PT-08) |
| **AC-19** | **Rules can be set per destination website, and excluded fields are never overwritten** | TC-FX-01…TC-FX-24, TC-232, TC-UI-07, TC-UI-08, TC-122 – TC-129; PTP CONC-07, invariant "excluded fields untouched" |
| **AC-20** | **One-way and two-way modes behave as configured** | TC-MODE-01…TC-MODE-21, TC-242; PTP CONC-04, CONC-05, PERF-15 |
| **AC-21** | **No website is overloaded, and live updates are not delayed by bulk work** | TC-PRIO-01…TC-PRIO-08, TC-AIMD-01…TC-AIMD-13, TC-JOB-22, TC-JOB-27, TC-244; PTP PERF-07, PERF-08, PERF-11, CONC-02, CONC-03 (PT-03, PT-04, PT-05) |

## 4. Coverage of statuses

### 4.1 Delivery and copy statuses

| Status | Test cases |
|---|---|
| `pending`, `processing`, `succeeded` | TC-054 |
| `partial` | TC-055, TC-088, TC-089, TC-210, TC-211 |
| `retry_scheduled` | TC-056, TC-057, TC-061, TC-AIMD-12 |
| `held` (circuit, offline, paused, identity suspect, auth) | TC-064, TC-071, TC-032, TC-178, TC-229, TC-MODE-10 |
| `needs_admin` | TC-058, TC-059, TC-060, TC-080, TC-085, TC-JOB-20 |
| `conflict` | TC-117, TC-120, TC-MODE-12 |
| `awaiting_approval` | TC-111 |
| `excluded` | TC-051, TC-080, TC-124 – TC-126 |
| `paused` | TC-068, TC-MODE-17 |
| `cancelled` | TC-069, TC-111, TC-009, TC-JOB-04 |
| `skipped_stale` | TC-070, TC-PRIO-03, TC-JOB-06, TC-JOB-10 |
| No delivery (no relationship) | TC-131, TC-MODE-16 |
| Copy statuses (In sync, Modified copy, Partially synced, Pending, Processing, Retrying, Needs admin, Conflict, Excluded, Paused, Detached) | TC-044, TC-150, TC-162, TC-165, TC-009, TC-210 (each status asserted in the seeded fixture) |
| Copy status Drift (CS §15, §21) | TC-MODE-02, TC-MODE-03, TC-MODE-04, TC-MODE-09, TC-UI-11 |
| UI umbrella "Failed" = `retry_scheduled` + `needs_admin` (CS §6.1) | TC-144, TC-130, TC-MODE-04 (E2010 not counted) |

### 4.2 Job states (CS §17.2)

| State | Test cases |
|---|---|
| `queued`, `running` | TC-JOB-01, TC-JOB-08 |
| `paused` (admin) | TC-JOB-03 |
| `paused` (backpressure, maintenance window, circuit breaker, Hub storage) | TC-JOB-22, TC-PRIO-07 |
| `retrying` | TC-JOB-20 (tail phase), TC-JOB-22 |
| `completed` | TC-JOB-01, TC-JOB-11 |
| `completed_with_errors` | TC-JOB-11, TC-JOB-20 |
| `failed` (E5005) and resume | TC-JOB-15 |
| `cancelled` | TC-JOB-04 |
| `stalled` and recovery | TC-JOB-08, TC-JOB-09, TC-JOB-16 |
| UI rendering of every state | TC-UI-03, TC-UI-05 |
