# Synchronization Engine: Workflows and Business Rules

- **Version:** 0.2-draft (aligned with canonical spec v1.2)
- **Date:** 2026-10-16
- **Status:** Proposed. Awaiting owner approval (gate G5).
- **Binding source:** [`canonical-spec.md`](canonical-spec.md) v1.2. Names, IDs, statuses, error codes, retry numbers and hooks come from there. The issues this document raised against spec v1.0 (section 17) are resolved in v1.1/v1.2; see [`spec-review-resolutions.md`](spec-review-resolutions.md).
- **Companion documents:** [`system-architecture.md`](system-architecture.md) (modules, interfaces, deployment, scalability), [`sync-modes-and-field-rules.md`](sync-modes-and-field-rules.md) (relationships, modes, local edit policies, field rules and their acceptance tests).

Labels: **[V]** verified against an official source (section 18), **[K]** working knowledge to re-verify in Phase 3, **[P]** our proposal. Decisions still open that change behaviour here: D-09 (performance targets), D-21 (source model), D-23 (deletion default), D-24 (inventory model), D-25 (conflict policy and window), D-13 (refund/cancel/failed-payment semantics), D-27 (no order sync), D-29 (default `local_edit_policy`).

---

## 1. Terms

| Term | Meaning |
|---|---|
| Source website | The one website whose product is the record for that GPID (D-21). Stored as `_svmp_role = source` on that site and as `role = source` in `svmp_map`. |
| Copy | The product on any other linked website (`_svmp_role = copy`). |
| Emitting site | The site that *emitted* an event: envelope field `emitting_site` (canonical §5.2). For product events it is the source website, except for two-way proposals; for a stock event it can be any store. |
| Event | An immutable fact emitted by a Node (canonical §5). ID `evt_` ULID, assigned at outbox insert. Product events carry **changed field values only** plus `field_hashes` (canonical §5.3 rule 1). |
| Relationship | Directed pair `source → destination` (`rel_…`, `svmp_relationships`) with `mode` (`one_way` default, `two_way`), `status`, `incoming_fields`, `local_edit_policy`, `conflict_policy`, rules. Routing = the set of active relationships (canonical §15). |
| Proposed change | A two-way edit of an `incoming_fields` field on a destination, held by the Hub until the source applies it and emits v+1 (canonical §15). |
| Drift | Copy status: a synced field was changed locally (one-way, or a field outside `incoming_fields`). Never pushed back; handled by `local_edit_policy`. |
| Canonical state | Hub-side merged field values per GPID with the source version of each field's last change (`svmp_product_state`, canonical §17.4). |
| Payload | What the Hub sends a destination: fields whose version is newer than that destination's applied version, filtered by its rules; the **full eligible set** for a destination with no applied version or for a reconcile. Excluded fields are omitted, never sent empty. |
| Job | Persistent unit of bulk work (`job_…`, `svmp_jobs`): `initial_sync`, `resync`, `reconcile`, `apply_rules` (canonical §17). |
| Priority class | realtime 0, bulk 5, reconcile 9 on every delivery (canonical §17.1, §18.3). |
| Delivery | One event to one destination site (`dlv_` ULID, Hub). |
| Attempt | One HTTP call for a delivery (`svmp_attempts`). |
| Lane | The ordered delivery stream of one destination site. |
| Applied version | `_svmp_version` on a copy: the highest product version applied (spec term: applied version). |
| Field group | A named set of sync-eligible fields (e.g. `pricing`, `inventory_settings`, `content`, `media`, `taxonomy`, `attributes`, `shipping`, `status`). The full list is in the product-mapping document; applicability per product type is in `sync-modes-and-field-rules.md` §5.1. [P] |
| Inventory model | `shared` (default), `source_authoritative`, `independent` (canonical §5.3 rule 3). |
| Deletion policy | What a copy does when its source is trashed or deleted: `draft` (default, D-23 recommendation), `trash`, `delete`, `ask`, `unlink` [P: names]. |
| `stock_seq` | Hub-assigned monotonic sequence number per **stock target** (the GPID/GVID that manages stock), assigned at intake (canonical §5.3 rule 3, §6.2). |

## 2. Event model recap

From canonical §5 (not repeated in full): event types, envelope, per-product per-source versions, stock deltas never coalesced, `ApplyContext::run()` loop flag.

**Changed in v1.2: incremental deltas plus Hub canonical state** (canonical §5.3 rule 1, §17.4):

| Hop | Carries |
|---|---|
| Node → Hub | `changed_fields` with their **values only**, plus `field_hashes` (sha256 per sync-eligible field of the source's *current* state) |
| Hub | Merges the delta into `svmp_product_state` (`fields_blob`, `field_versions`). If the merged state disagrees with `field_hashes`, or a field is missing, the Hub requests a full snapshot from the source (`GET /node/product/{id}/snapshot`) — **self-healing** |
| Hub → destination | Built at **dispatch**: fields with `field_versions[f] > applied_version(destination)`, filtered by the destination's resolved rules. A destination with no applied version, or a reconcile, receives the **full eligible field set** |
| Node | No-op suppression: compares each incoming value with `_svmp_hash` and skips unchanged fields (no DB write, no save hooks) |

Because the payload is always computed from canonical state for "everything since your applied version", a newer delivery fully supersedes an older pending one for the same GPID and destination; ordering and `skipped_stale` stay correct with deltas.

**Envelope fields used here** (canonical §5.2): `emitting_site`, `version`, `base_version`, `changed_fields`, `stock { target, delta, set, base_stock_seq, reason }`. `stock_seq` is assigned by the Hub and returned in the intake result. One addition remains a proposal of this document: `based_on_event` (`evt_` or null), set by the source on the v+1 it emits after a two-way proposal or a conflict resolution, to make conflict detection's "based on" check exact [P; not in canonical v1.2, to be decided in `api-specification.md`].

## 3. Lifecycles

### 3.1 Outbox row (Node) [P, states `collecting`/`ready` from canonical §5.3 rule 5]

```mermaid
stateDiagram-v2
  [*] --> collecting: change hook, same request (with _svmp_dirty), coalesced per GPID
  [*] --> ready: stock delta (never coalesced)
  collecting --> ready: shutdown, or 5-minute sweep after a fatal error
  ready --> sending: claim_batch (lease 300 s)
  sending --> sent: Hub accepted or duplicate
  sending --> ready: transport error (backoff) or lease expired (reaper)
  sending --> rejected: Hub rejected with permanent code (E2010 included: dropped, not retried)
  ready --> superseded: newer row of same entity merged into it in the same batch
  rejected --> ready: admin retry (never for E2010)
  sent --> [*]
  superseded --> [*]
```

### 3.2 Delivery (Hub) — canonical statuses

```mermaid
stateDiagram-v2
  [*] --> pending: intake, eligible
  [*] --> excluded: intake, exclusion rule
  [*] --> awaiting_approval: intake, deletion policy ask
  [*] --> conflict: intake, conflict policy manual or source older
  [*] --> held: intake, lane offline, circuit open, or lane held for auth
  [*] --> paused: intake, lane or relationship paused

  pending --> processing: lane dispatcher claims row
  pending --> held: lane goes offline or circuit opens
  pending --> paused: admin pauses lane or delivery
  pending --> skipped_stale: newer version for same GPID supersedes it (any priority class)
  pending --> excluded: re-check at dispatch, newer rule excludes
  pending --> cancelled: admin cancels (delivery or its job)

  processing --> succeeded: applied
  processing --> partial: fields applied, media item failed (non-final while the media error is temporary)
  processing --> skipped_stale: node reports equal or newer version
  processing --> excluded: node reports skipped_excluded
  processing --> retry_scheduled: temporary error, attempts left (E1007 and E1008 also shrink lane capacity)
  processing --> needs_admin: permanent error or attempts exhausted
  processing --> pending: reaper, stuck in processing more than 5 min

  retry_scheduled --> pending: retry time reached
  retry_scheduled --> held: circuit opens or site offline
  processing --> held: site-level auth or identity error (E2001-E2004, E2007-E2009), whole lane
  held --> pending: lane closes, site back online
  paused --> pending: admin resumes
  awaiting_approval --> pending: admin approves
  awaiting_approval --> cancelled: admin rejects
  conflict --> pending: resolved, this side wins
  conflict --> cancelled: resolved, this side loses
  needs_admin --> pending: manual retry, attempts reset
  needs_admin --> cancelled: admin cancels
  partial --> pending: media phase retried (automatic for temporary errors, or admin); fields never re-applied

  succeeded --> [*]
  skipped_stale --> [*]
  excluded --> [*]
  cancelled --> [*]
  partial --> [*]
```

Final states (eligible for 30-day retention, canonical §10): `succeeded`, `skipped_stale`, `excluded`, `cancelled`, and `partial` **once its media error is permanent** (E4102–E4105). A `partial` with a temporary media error (E4101) stays live and its media phase is retried; the fields phase is never re-applied (canonical §6.1). All other statuses are live and are never purged.

### 3.3 Inbox row (Node) [P]

| Status | Meaning | Response to a repeat of the same (`event_id`, `phase`) |
|---|---|---|
| `applying` | Claimed, work in progress (lease 300 s) | HTTP 503 + `Retry-After: 30` with **SVMP-E1006** (temporary, canonical §6.5) |
| `applied` | Done | 200 with the stored result |
| `skipped_stale` | Version gate | stored result |
| `skipped_excluded` | Local exclusion (`_svmp_exclude`) | stored result |
| `failed` | Permanent failure, with code | stored result (the Hub already has `needs_admin`); a **manual retry** sends `replay: true`, which deletes the `failed` row and re-runs |

A `failed` result for a **temporary** code is not stored as final: the row is deleted so the retry runs again.

For stock events the inbox insert and `wc_update_product_stock()` run in **one DB transaction** (canonical §5.3 rule 3), so a crash cannot leave a delta applied without its inbox row. A stock delta older than the inbox retention is refused with **SVMP-E3401** (section 9.4).

### 3.4 Job (Hub) — canonical §17.2

```mermaid
stateDiagram-v2
  [*] --> queued: admin or CLI creates job
  queued --> running: worker takes lease
  running --> paused: admin, backpressure, maintenance window or circuit (reason)
  paused --> running: resume (manual, or automatic when the reason clears)
  running --> retrying: only retries left
  retrying --> running: retry succeeded, more work
  running --> stalled: watchdog, lease expired and no progress 3 min
  retrying --> stalled: watchdog
  stalled --> running: worker re-queued and lease taken (resume from checkpoint)
  running --> completed: all final, none failed
  retrying --> completed_with_errors: final, some needs_admin or partial
  running --> completed_with_errors
  running --> failed: source unreachable > job timeout (E5005) or auth lost
  failed --> queued: restart (from checkpoints)
  queued --> cancelled: admin
  running --> cancelled: admin (in-flight items finish)
  paused --> cancelled: admin
  completed --> [*]
  completed_with_errors --> [*]
  cancelled --> [*]
```

`stalled` is not final: the UI shows "Stalled: awaiting recovery" with the reason (for example "background runner not running"). `failed` is resumable.

## 4. Sequence diagrams

Participants: `A` = source Node, `B`, `C` = destination Nodes, `H` = Hub, `Adm` = admin.

### 4.1 Product create and distribution

```mermaid
sequenceDiagram
  autonumber
  participant Adm as Admin on A
  participant A as Node A (source)
  participant H as Hub
  participant B as Node B
  participant C as Node C
  Adm->>A: Publish new product (SKU TS-100)
  A->>A: woocommerce_new_product, buffer hit
  A->>A: shutdown: _svmp_role=source, _svmp_version=1, outbox evt_1 product.created (all fields + field_hashes)
  A->>H: POST /hub/events [evt_1] (signed)
  H->>H: tx: insert event, assign gp_X, map (A, 501, source), svmp_product_state v1
  H->>H: relationships A→B, A→C active, rules: B eligible, C eligible
  H->>H: deliveries dlv_B, dlv_C = pending (priority 0)
  H-->>A: accepted evt_1, gpid gp_X
  A->>A: set _svmp_gpid = gp_X (inside ApplyContext)
  par lane B
    H->>B: POST /node/apply phase fields, full eligible set for B (no applied version), local_id null
    B->>B: inbox claim, SKU TS-100 not present, terms resolved
    B->>B: ApplyContext: create WC_Product_Simple, meta, save
    B-->>H: applied, local_id 77, applied_version 1
    H->>B: POST /node/apply phase media
    B-->>H: applied, 3 images
    H->>H: dlv_B succeeded, map (B, 77, copy)
  and lane C
    H->>C: POST /node/apply phase fields
    C->>C: SKU TS-100 exists, not linked
    C-->>H: failed SVMP-E3001 SKU exists unlinked
    H->>H: dlv_C needs_admin, notify
  end
```

### 4.2 Update with one destination offline, then recovery

```mermaid
sequenceDiagram
  autonumber
  participant A as Node A (source)
  participant H as Hub
  participant B as Node B
  participant C as Node C (offline)
  A->>H: evt_2 product.updated v2 (price)
  H->>H: deliveries dlv_B2, dlv_C2 pending
  H->>B: apply v2
  B-->>H: applied v2
  H->>C: apply v2
  C--xH: timeout (SVMP-E1002)
  H->>H: dlv_C2 retry_scheduled (1 min)
  Note over H,C: retries 2 to 5 fail within 10 min, circuit opens, lane C held
  A->>H: evt_3 product.updated v3 (description)
  H->>H: dlv_C3 created as held
  Note over H,C: heartbeats from C missing, site C marked offline
  loop every 2 min
    H->>C: probe = oldest held delivery
    C--xH: connection error
  end
  Note over C: C comes back
  C->>H: heartbeat
  H->>C: probe dlv_C2 apply v2
  C-->>H: applied v2
  H->>H: circuit closed, lane drains in order
  H->>H: dlv_C3 pending, same GPID: v3 supersedes nothing pending
  H->>C: apply v3
  C-->>H: applied v3
```

Note: had both v2 and v3 still been `pending`/`held` when the lane closed, the dispatcher would send v3 only and mark v2 `skipped_stale` (BR-033). This is correct with deltas because the payload for v3 is built at dispatch from canonical state as "every included field changed after C's applied version (v1)", so it contains the v2 price and the v3 description.

### 4.3 Permanent authentication failure, admin recovery and replay

```mermaid
sequenceDiagram
  autonumber
  participant H as Hub
  participant B as Node B
  participant AdmB as Admin on B
  participant AdmH as Admin on Hub
  H->>B: apply dlv_7 (signed with key k1)
  B-->>H: 401 SVMP-E2003 key revoked
  H->>H: site-level auth error: whole lane B held (reason auth), dlv_7 back to held, not dead-lettered (canonical §7)
  H-->>AdmH: notice + email: B rejects Hub credentials
  AdmB->>B: Generate connection code
  AdmH->>H: Reconnect B with code
  H->>B: POST /node/pair (code)
  B-->>H: new secret derived (k2), old secret grace 10 min
  H->>H: audit: reconnect by user
  H->>H: probe succeeds with k2: lane B drains automatically, held deliveries pending (same event_id and delivery_id)
  H->>B: apply dlv_7 (k2)
  B-->>H: applied
```

### 4.4 Simultaneous edit conflict

Precondition: relationship `A → B` is `two_way` with `regular_price` in `incoming_fields`, `conflict_policy = source_wins`, window 30 s (canonical §8, §15). One-way relationships cannot produce conflicts: reverse edits never become events (section 4.9).

```mermaid
sequenceDiagram
  autonumber
  participant A as Node A (source)
  participant H as Hub
  participant B as Node B (copy)
  Note over A,B: both at applied version 4
  B->>H: evt_b product.updated (two-way proposal), changed regular_price 19.00, base_version 4, t=10:00:05
  H->>H: relationship check OK, no conflict yet, proposed change, route to source A only
  A->>H: evt_a product.updated v5, changed regular_price 21.00, base_version 4, t=10:00:12
  H->>H: same GPID, same field, different sites, 7 s apart
  H->>H: evt_a not based on evt_b (based_on_event null)
  H->>H: policy source_wins, source edit is the LATER one: source wins
  H->>H: dlv for evt_b to A cancelled, conflict row recorded (auto-resolved)
  H->>B: apply v5 (21.00), overwrites copy edit
  B-->>H: applied v5
  Note over H: if source edit had been the OLDER one, both held as conflict for review (canonical §8)
```

### 4.5 Shared-stock sale on a copy (delta)

```mermaid
sequenceDiagram
  autonumber
  participant Cust as Customer
  participant B as Node B (copy)
  participant H as Hub
  participant A as Node A (source)
  participant C as Node C
  Cust->>B: Checkout 2 x TS-100, payment complete
  B->>B: WC reduces stock 10 to 8, woocommerce_reduce_order_item_stock
  B->>B: outbox evt_s stock.adjusted delta -2, actor order #B-1001
  B->>H: POST /hub/events [evt_s]
  H->>H: assign stock_seq 41 for target gp_X, route to A and C (not back to B), priority 0
  H-->>B: accepted, stock_seq 41
  H->>A: apply evt_s
  A->>A: one tx: inbox insert + wc_update_product_stock(p, 2, decrease), in ApplyContext
  A-->>H: applied, stock now 8
  H->>C: apply evt_s
  C--xH: 503
  H->>H: retry_scheduled 1 min
  H->>C: apply evt_s (attempt 2)
  C->>C: inbox new, decrease 2
  C-->>H: applied
  Note over A,C: A did not emit anything for its own decrease (ApplyContext), no loop
```

### 4.6 Deletion with each policy

```mermaid
sequenceDiagram
  autonumber
  participant A as Node A (source)
  participant H as Hub
  participant B as Node B (copy)
  participant Adm as Hub admin
  A->>H: product.trashed (or product.deleted) for gp_X
  H->>H: deletion policy for destination B
  alt draft (default)
    H->>B: apply delete-policy draft
    B->>B: store _svmp_pre_delete_status, set status draft
    B-->>H: applied
  else trash
    H->>B: apply delete-policy trash
    B->>B: wp_trash_post in ApplyContext
    B-->>H: applied
  else delete
    H->>B: apply delete-policy delete
    B->>B: $product→delete(true), variations and own media per media rule
    B-->>H: applied
    H->>H: map row for B removed
  else ask
    H->>H: delivery awaiting_approval, notify
    Adm->>H: approve (choose draft, trash or delete) or reject
    H->>B: apply chosen action
  else unlink
    H->>B: apply unlink
    B->>B: _svmp_role cleared, product becomes independent
    H->>H: map row for B marked unlinked
  end
  Note over A,B: product.restored on A reverses draft and trash (restores _svmp_pre_delete_status), not delete or unlink
```

### 4.7 New website joining: job-driven initial sync with catch-up and verification

```mermaid
sequenceDiagram
  autonumber
  participant AdmD as Admin on D
  participant D as Node D (new destination)
  participant H as Hub
  participant A as Node A (source)
  participant AdmH as Hub admin
  AdmD->>D: Install plugin, role node, generate code
  AdmH->>H: Add website D (URL + code)
  H->>D: POST /node/pair, POST /hub/pair/complete
  AdmH->>H: Create relationship A→D (draft): mode, local_edit_policy, rules
  AdmH->>H: Dry-run preview (counts, needs review, blocked), then activate
  AdmH->>H: Start job initial_sync (A → D)
  H->>H: svmp_jobs job_1 queued, svmp_job_targets row for D
  Note over H: worker takes lease (2 min, renewed per batch)
  rect rgb(240,240,240)
  Note over H,A: Phase 1 Discover
  loop keyset pages of 500 IDs
    H->>A: discover after cursor
    A-->>H: IDs, types (checkpoint in svmp_export_cursors)
    H->>H: discovered, eligible, skipped_by_reason counters
  end
  Note over H,D: Phase 2 Link (D already has products)
  loop pages of 500
    H->>D: GET /node/digest (unlinked, keyset)
    H->>H: SKU / GTIN match, ambiguous to Needs review, map rows for links
  end
  Note over H,D: Phase 3 Transfer fields (bulk, priority 5)
  loop batches of 25 products / 200 objects
    H->>A: GET /node/export (Hub-pulled, only while open items for D stay below 2 x concurrency x batch)
    A-->>H: snapshots (canonical state updated)
    H->>D: POST /node/apply-batch (full eligible set, excluded fields omitted)
    D-->>H: per-item results (+ incomplete if budget hit), X-Svmp-Load
    H->>H: counters flushed once per batch, AIMD step
  end
  Note over H,D: Phase 4 Transfer media (own slot share)
  end
  Note over A,D: Meanwhile A edits gp_7 → realtime v9 (priority 0) supersedes bulk item, which becomes skipped_stale
  Note over H,D: Phase 5 Catch-up: wait until no realtime or bulk items for the job scope are live
  Note over H,D: Phase 6 Verify
  loop keyset digest pages
    H->>A: GET /node/digest (scope)
    H->>D: GET /node/digest (scope)
    H->>H: missing or outdated → re-queued once, then reported
  end
  H->>H: job completed or completed_with_errors, targeted stock reconcile for linked GPIDs
```

Stock baseline: for created and linked copies the snapshot `stock_quantity` sets the copy's stock together with `_svmp_stock_seq` = the Hub's current `stock_seq` for that target (canonical §5.3 rule 3; section 9.5). Controls during any phase: pause, resume, cancel (in-flight items finish; created copies stay and are listed), restart from checkpoints, or "restart from scratch" (re-runs Discover; never duplicates products because identity is per GPID).

### 4.8 Reconciliation

```mermaid
sequenceDiagram
  autonumber
  participant H as Hub
  participant A as Node A (source)
  participant B as Node B
  H->>A: GET /node/digest?page=n (linked)
  A-->>H: gpid, version, hash, stock, stock_seq
  H->>B: GET /node/digest?page=n (linked)
  B-->>H: gpid, version, hash, stock, stock_seq
  H->>H: compare per GPID against expected copy state
  alt version on B lower than source and no live delivery
    H->>H: create reconcile delivery (priority 9, full eligible set) for B
  else same version, hash differs (drift by direct DB write or plugin)
    H->>H: reconcile delivery, full eligible set with force_same_version (excluded fields still omitted)
  else stock differs
    alt source_authoritative
      H->>H: reconcile stock.set from source value
    else shared
      H->>H: stock reconcile: stock.set (source value, base = latest stock_seq), rebased at B (canonical §7), drift above threshold also notifies (§13)
    end
  else GPID missing on B, map says linked
    H->>H: needs_admin SVMP-E3002 identity mismatch
  end
```

### 4.9 One-way: reverse edit on a destination is never sent back (E2010 → Drift)

Relationship `A → B` is `one_way`, `local_edit_policy = protect_excluded_only` (canonical §15, §21).

```mermaid
sequenceDiagram
  autonumber
  participant AdmB as Editor on B
  participant B as Node B (copy)
  participant H as Hub
  participant A as Node A (source)
  AdmB->>B: Change name via REST / import (edit screen is read-only)
  B->>B: not in ApplyContext, field is source-controlled
  alt normal path (rule cache current)
    B->>B: add name to _svmp_modified_fields, emit nothing (canonical §5.3 rule 4b)
    B->>H: next digest / heartbeat reports drift fields (names only) [P]
    H->>H: svmp_map: copy B marked Drift
  else backstop (stale rule cache, mode changed, older plugin)
    B->>H: POST /hub/events [evt_b product.updated changed name]
    H->>H: relationship A→B is one_way: reject SVMP-E2010
    H-->>B: rejected{E2010}
    B->>B: outbox row rejected (never retried), _svmp_modified_fields += name
    H->>H: event dropped and logged (not dead-lettered), copy B marked Drift
  end
  Note over A: A never receives B's value
  A->>H: later: product.updated v6 changed name
  H->>B: apply v6 (name included for B)
  B->>B: protect_excluded_only: overwrite with A's name, clear modified field, Drift cleared
  Note over B: allow_and_keep: name skipped for this product (Modified copy) - allow_until_next_change: overwritten as above
```

### 4.10 Two-way: proposed change → source applies → v+1 fan-out, no loop

Relationship `A → C` is `two_way`, `incoming_fields = [regular_price]`; `A → B` and `A → D` are one-way (example in `sync-modes-and-field-rules.md` §2.3).

```mermaid
sequenceDiagram
  autonumber
  participant C as Node C (copy, two-way)
  participant H as Hub
  participant A as Node A (source)
  participant B as Node B
  participant D as Node D
  Note over A,D: all at applied version 7
  C->>C: manager changes regular_price 49.00 → 45.00 (not in ApplyContext)
  C->>H: evt_c product.updated changed regular_price, base_version 7, emitting_site C
  H->>H: relationship A→C two_way and field in incoming_fields: OK
  H->>H: conflict detection (window 30 s): none → proposed change
  H->>A: POST /node/apply type resolve, regular_price 45.00 (priority 0, only to A)
  A->>A: ApplyContext: save, reemit → outbox v8 (emitting_site A, based_on_event evt_c [P])
  A-->>H: applied
  A->>H: evt_a8 product.updated v8 changed regular_price
  H->>H: merge into canonical state, route along A→B, A→C, A→D
  par
    H->>B: apply v8 (if B includes prices)
    B-->>H: applied v8
  and
    H->>C: apply v8
    C->>C: hash matches: no-op, no save hooks, applied version 8
    C-->>H: applied v8 (no-op)
  and
    H->>D: apply v8
    D-->>H: applied v8
  end
  Note over C,H: C emits nothing for v8 (ApplyContext), A's v8 is a source change, never a new proposal: no loop
```

If the field were not in `incoming_fields`, step 3 would reject with E2010 exactly as in 4.9.

### 4.11 Bulk job and realtime for the same product (priority interplay)

```mermaid
sequenceDiagram
  autonumber
  participant A as Node A (source)
  participant H as Hub
  participant D as Node D (initial sync running)
  Note over H: lane D: concurrency 3, bulk capped at 2 slots, 1 reserved for realtime while realtime waits
  H->>H: bulk item gp_7 (export v4, priority 5, job_1) pending in lane D
  A->>H: product.updated gp_7 v5 (price), realtime priority 0
  H->>H: lane D now has realtime gp_7 v5 and bulk gp_7 v4, same GPID
  H->>H: dispatch picks realtime first, bulk gp_7 v4 → skipped_stale (counter skipped)
  H->>D: apply v5 (D has no applied version: full eligible set at v5)
  D-->>H: applied v5 (copy created or updated)
  Note over H,D: had v4 already been processing, v5 would wait until v4 acks, then be sent as the delta since v4
  H->>H: job_1 percent = (succeeded + failed_perm + skipped) / eligible
```

### 4.12 Destination slow → AIMD decrease, then recovery

```mermaid
sequenceDiagram
  autonumber
  participant H as Hub (lane D, preset Managed, batch 25, concurrency 2)
  participant D as Node D
  H->>D: apply-batch 25 items (x2 parallel)
  D-->>H: 200, p95 apply 11.2 s, X-Svmp-Load q=40, t=11200, m=88
  H->>H: decrease signal (p95 > 10 s, m > 85): batch 12, concurrency 1
  H->>D: apply-batch 12 items
  D-->>H: 503 Retry-After 60 (or E1007 slow down)
  H->>H: halve again: batch 6 (min 5), concurrency 1, backoff_until now+60 s, items retry_scheduled
  Note over H: realtime still dispatched after backoff_until with its reserved slot
  H->>D: apply-batch 6 (after 60 s)
  D-->>H: 200, p95 2.1 s, m=61
  Note over H: after 5 consecutive healthy batches: batch +5, later concurrency +1, up to the preset maxima
  H->>D: apply-batch 11 items
  D-->>H: 200, incomplete true after 20 s budget (E1008 for the remainder)
  H->>H: remainder re-queued, counts as a decrease signal
```

### 4.13 Stalled worker and recovery (watchdog)

```mermaid
sequenceDiagram
  autonumber
  participant W as wp svmp worker (Hub)
  participant H as Hub DB / watchdog
  participant Adm as Hub admin UI
  W->>H: job_1 lease until 10:02, checkpoint batch 812
  Note over W: 10:01 worker killed (OOM, deploy, server reboot), cron broken
  Adm->>H: GET /admin/jobs?state=active (poll, also ticks the watchdog)
  H->>H: 10:05 watchdog: lease expired, no progress for 3 min, work remains
  H->>H: job_1 stalled (reason: background runner not running), E5004, processing deliveries > 5 min → pending
  H-->>Adm: "Stalled: awaiting recovery - background runner not running"
  Note over W: 10:20 runner restored (systemd restart / cron fixed)
  W->>H: watchdog tick: re-queue job_1 worker
  W->>H: take lease, resume from checkpoint batch 812 (at most 1 batch of rework)
  H->>H: job_1 running, inbox and version gate make re-sent items no-ops
  H-->>Adm: Running, "Updated 3 s ago from server"
```

Targets: detection ≤ 3 min, recovery ≤ 2 min after the runner returns (PT-07). Without any runner and without admin or heartbeat traffic the watchdog itself cannot run; that is why the Hub runner is required (canonical §18.1).

## 5. Duplicate prevention (layers)

| # | Layer | Protects against | Where |
|---|---|---|---|
| D1 | `event_id` assigned once at outbox insert; retries resend the same ID | Duplicate events from Node retries | Node outbox |
| D2 | Unique key on `svmp_events.event_id`; intake returns `duplicate` | Same event received twice by the Hub | Hub intake |
| D3 | One delivery per (`event_id`, `site_id`) — unique key | Duplicate deliveries on re-routing | Hub |
| D4 | Delivery claim with lease; reaper only re-queues after 5 min | Two runners sending the same delivery | Hub lane |
| D5 | Inbox unique (`event_id`, `phase`); stored result returned; in-progress duplicate → 503 E1006 | Same delivery applied twice | Node apply |
| D6 | Version gate: apply a product event only if `incoming.version > _svmp_version` | Old snapshot after newer; replay of old events | Node apply |
| D7 | Identity map + `_svmp_gpid` meta: an apply with `local_id = null` first looks up `_svmp_gpid` locally | Duplicate product creation after a lost ack | Node apply |
| D8 | SKU guard: create refuses if the SKU exists on an unlinked product → `SVMP-E3001` | Creating a second product with the same SKU | Node apply |
| D9 | Media de-dup by `_svmp_sha256` | Re-downloading the same image | Node media |
| D10 | Inbox retention (30 days minimum, not configurable lower) > max retry horizon (~4 h 15 m; ≈ 19 h at 15 attempts); older deltas refused with E3401 | Delta re-application after cleanup | Node cleanup |
| D11 | `apply-batch` results are per item and idempotent per item (each item has its own `event_id` and inbox row) | Re-sent batch after timeout or `incomplete: true` | Node apply-batch |
| D12 | Job restart, "restart from scratch" and verify re-queue address products by GPID, never by position | Duplicate products after a resumed or re-run initial sync | Hub jobs |
| D13 | Stock update + inbox insert in one DB transaction | Delta applied without a record, then applied again | Node apply |

## 6. Loop prevention (layers)

| # | Layer | Canonical ref |
|---|---|---|
| L1 | Every inbound write runs inside `ApplyContext::run()`. All listeners return early while it is active, including `shutdown` flush for entities touched inside it. | §5.3 rule 4a |
| L2 | Copies never emit product events for fields they do not control. In one-way mode a copy controls no synced field; in two-way mode exactly `incoming_fields`. Other local edits only update `_svmp_modified_fields` (Drift). Stock deltas are the only exception. | §5.3 rule 4b, §15 |
| L2a | Hub backstop: a copy-originated product event for a field the relationship does not allow is rejected with E2010 (dropped, logged, Drift). | §15, §21 |
| L3 | Hub never routes an event to its emitting site; it drops events where envelope `emitting_site` ≠ authenticated sender. Routing exists only along active relationships. | §5.3 rule 4c, §15 |
| L4 | Inbox dedupe on `event_id`. | §5.3 rule 4d |
| L5 | Hook side effects of other plugins during apply (e.g. a plugin that re-saves the product on `save_post`) happen inside the same request and therefore inside the flag. Writes queued by other plugins for *later* requests (their own AS jobs) are not inside the flag: the source-version rule (L2) still blocks them on copies; on a source they produce a legitimate new version. [P] | — |
| L6 | A two-way proposal is applied only by the source, which emits v+1 with itself as `emitting_site` (and `based_on_event` [P]); the Hub treats it as a normal source change, never as a new proposal, and the proposer's apply of v+1 is a hash-match no-op. | §15 |

## 7. Ordering and versioning

### 7.1 Rules

1. Versions are per GPID (product or variation) per source website, incremented by the source at outbox insert (canonical §5.3 rule 2).
2. A destination applies a product delivery only if `incoming.version > applied_version`. Equal or lower → `skipped_stale` (acknowledged, final).
3. Per lane, the dispatcher never sends version N+1 of a GPID while a delivery of the same GPID is `processing` on that lane (canonical §6.3). The ordering key is the **parent** GPID, so variation events wait behind their parent. This holds **across priority classes**.
4. If several product deliveries of the same GPID are waiting in one lane, in any class, only the highest version is sent (its payload is built from canonical state since the destination's applied version); older ones become `skipped_stale` without an HTTP call (canonical §18.3). A bulk item superseded by a realtime one counts as `skipped` in the job's progress.
5. A variation requires its parent at the destination. If not, the variation delivery waits behind the parent's delivery. `SVMP-E3301` is temporary while the parent's delivery is not final, permanent after that (canonical §7).
6. Stock events are not version-gated. They follow the `stock_seq` rules (7.3) and are applied exactly once (inbox + transaction).
7. Stock deltas for a target with no mapping at the destination wait behind that GPID's pending create delivery in the same lane; they are not routed to a destination that has neither a mapping nor a pending create (9.5).
8. A change of source website (transfer of ownership, admin action [P]) starts a new version line: the Hub sends an `ownership` directive and copies reset `_svmp_version` to 0 for that GPID.

### 7.2 Examples

| # | Arrival order at destination B | Applied version before | Result |
|---|---|---|---|
| E1 | v3, v4, v5 | 2 | all applied, final 5 |
| E2 | v5, v4 (v4 retried late) | 2 | v5 applied; v4 `skipped_stale` |
| E3 | v4 twice (lost ack) | 3 | first applied; second answered from inbox (same result) |
| E4 | v4, v5, v6 all pending in lane B when circuit closes | 3 | v6 sent with every included field changed in v4…v6; v4, v5 `skipped_stale` locally at Hub |
| E5 | delta −2 (evt_s), delta −1 (evt_t), evt_s again | stock 10 | 10 → 8 → 7; repeat of evt_s returns stored result; final 7 |
| E6 | v5 sent; while `processing`, v6 arrives at Hub | 4 | v6 waits; after v5 acks, v6 sent |
| E7 | Product event v7 carrying `stock_quantity` 30 under shared stock | stock 25 | Event applied, `stock_quantity` **ignored** (BR-021); stock stays 25 |
| E8 | Bulk export v4 (priority 5) pending; realtime v5 arrives | 0 (new copy) | v5 sent with the full eligible set; bulk v4 `skipped_stale` |
| E9 | Excluded field `description` changed in v5; destination applied v4 | 4 | v5 applied without `description`; destination's description untouched |

### 7.3 `stock_seq` rules (canonical §5.3 rule 3)

1. The Hub assigns a strictly increasing `stock_seq` per **stock target** (the GPID/GVID that manages stock; a parent-managed variation targets the parent) to every accepted `stock.adjusted` and `stock.set`, inside the intake transaction, and returns it in the intake result.
2. Each destination applies stock events for a target in `stock_seq` order (the lane orders by it).
3. **Delta:** applied once (inbox), inside one transaction with the inbox insert.
4. **Set** with `base_stock_seq = n` (the setter's last applied seq when the admin typed the value) is **rebased**: the destination applies `set + Σ deltas with seq > n that it has already applied` (its own local, not yet acknowledged deltas count as applied), then records `_svmp_stock_seq`.
5. After a set with base n, a late delta with seq ≤ n is `skipped_stale` (already reflected in the set value); a delta with seq > n is applied normally.
6. **Baseline:** snapshot `stock_quantity` is used only on create and initial link, together with `_svmp_stock_seq` = the Hub's current `stock_seq` for the target at dispatch. Deltas with seq ≤ that baseline are not routed to that destination.
7. A delta older than the destination's inbox retention is refused with **SVMP-E3401** (permanent): delivery `needs_admin`, a stock reconcile is triggered, manual replay is disabled.
8. One sale, one event: WooCommerce fires `*_set_stock` before the order-item hook, so the `*_set_stock` listener writes the delta at once and the order, cancel or refund hook that follows only labels it with its reason and order ID (canonical §5.3 rule 3, implementation note).

## 8. Coalescing and copy edits

### 8.1 Coalescing (canonical §5.3 rule 5)

- **Within a request:** the first listener hit writes `_svmp_dirty` and a `collecting` outbox row synchronously; later hits for the same GPID update it. At `shutdown` the row becomes `ready` with the union of `changed_fields`, their current values and `field_hashes`. WooCommerce often fires `woocommerce_update_product` more than once per admin save [K]; this collapses those. A fatal error leaves the `collecting` row, which the 5-minute sweep promotes (canonical §5.3 rule 5).
- **Across requests (pusher):** when `claim_batch` finds several unsent product rows for the same entity, it sends one row with the highest version, the union of `changed_fields` and the **latest value** of each field, and marks the others `superseded` [P].
- **At the Hub lane:** rule 7.1(4).
- **Never coalesced:** `stock.adjusted`, `stock.set` (a set may supersede *earlier* sets of the same target at the lane, rule BR-024), deletions, restores.

### 8.2 Two-way proposed changes (canonical §15)

Only for fields in the relationship's `incoming_fields` (default empty):

1. Copy B emits `product.updated` with only those fields in `changed_fields`, `emitting_site = B`, `base_version` = B's applied version.
2. The Hub checks the relationship (else E2010, 8.4), runs conflict detection (section 10) and records a **proposed change**.
3. The Hub routes it **only to the source** A as a `resolve`-type apply (priority 0).
4. A applies it inside `ApplyContext::run()` with `reemit = true`: after save, A increments its own version and writes a normal `product.updated` outbox row itself (listeners are suppressed inside `ApplyContext`), with `based_on_event = evt_b` [P].
5. The Hub distributes A's v+1 to every copy whose rules include the field, including B (B's apply is a hash-match no-op and raises its applied version).

The source remains the single serialization point for versions, so canonical §5.3 rule 2 holds. Sequence: section 4.10.

### 8.3 Delta computation and self-healing at the Hub (canonical §5.3 rule 1, §17.4)

```text
on_intake(product event e from source):
    st = product_state(e.gpid)                     // svmp_product_state
    merged = st.fields ⊕ e.changed_values          // field_versions[f] = e.version for f in changed_fields
    if hash_per_field(merged) != e.field_hashes or any eligible field missing:
        snap = GET source /node/product/{id}/snapshot          // self-healing
        st.replace(snap, version = e.version)
    else:
        st.save(merged, version = e.version)

payload_for(gpid, destination):                   // at dispatch, not at intake
    rules = resolve_rules(product, relationship(source → destination))   // §16 order
    av = applied_version(gpid, destination)       // 0 if none
    if av == 0 or delivery.kind == reconcile:
        fields = all eligible fields
    else:
        fields = { f : st.field_versions[f] > av }
    fields = fields ∩ rules.included − rules.set_on_create_only(unless creating)
    fields = fields − { f : re-included after its last change }        // no back-fill, rules guide §7.3 [P]
    return values(st, fields) after price rules, mapping, refs
```

An excluded field is never added to a payload, so a destination can never receive an "empty" value for it (canonical §16; rules guide §5.2).

### 8.4 One-way and local edit policies (canonical §15)

| `local_edit_policy` | Local edit of a synced field | Next source change of that field | Never |
|---|---|---|---|
| `protect_excluded_only` (default, D-29) | Edit screen read-only; edits via other channels kept, Drift | Overwritten; Drift cleared | Pushed back |
| `allow_and_keep` | Field becomes destination-owned for that product ("Modified copy") | Skipped for that product while in `_svmp_modified_fields` | Pushed back |
| `allow_until_next_change` | Kept ("Modified copy") | Overwritten; field leaves `_svmp_modified_fields` | Pushed back |

Applied by the Node when building the field set (section 13). A copy-originated event for a disallowed field is rejected at the Hub with E2010 (4.9). Full consequences and examples: `sync-modes-and-field-rules.md` §3.

## 9. Stock handling

### 9.1 Which local stock change produces which event

| Local trigger | WC mechanism | Event (shared model) | Event (source-authoritative) | Label |
|---|---|---|---|---|
| Order reduces stock (payment complete, processing, completed, on-hold) | `wc_maybe_reduce_stock_levels` → `woocommerce_reduce_order_item_stock` | `stock.adjusted` −qty | source only: `stock.set` with new value; copies: nothing (copy sales are overwritten — see BR-026) | [K] hook and statuses |
| Order restores stock (cancelled, pending; **failed from WC 11.0**) | `wc_maybe_increase_stock_levels` → `woocommerce_restore_order_item_stock` | `stock.adjusted` +qty | as above | failed: [V]; others [K] |
| Refund with "restock refunded items" | `wc_restock_refunded_items` → `woocommerce_restock_refunded_item` | `stock.adjusted` +qty | as above | [K]; in canonical §5.3 rule 3 (17.4 resolved) |
| Admin edits order line item quantity | WC adjusts stock via `wc_update_product_stock` | `stock.adjusted` (new − old) via fallback | as above | [K] |
| Admin sets stock on product edit screen, Quick Edit, REST API, CSV import | product object save with `stock_quantity` in changes | `stock.set` | `stock.set` (source only) | canonical §5.3 rule 3 |
| Other plugin calls `wc_update_product_stock()` outside an order (POS, ERP, admin order edit) | `woocommerce_product_set_stock` / `woocommerce_variation_set_stock` fallback; ignored while the product is flagged "in order context" | `stock.adjusted` = new value − `_svmp_stock_baseline` | `stock.set` | canonical §5.3 rule 3 |
| Checkout stock reservation (pending payment) | `wc_reserved_stock` table | none | none | [K] (NG-6) |
| Failed payment, stock never reduced | none | none | none | [V] for 11.0 restore behaviour |

### 9.2 Applying stock at a destination

| Event | shared | source_authoritative | independent |
|---|---|---|---|
| `stock.adjusted` | `wc_update_product_stock( $p, abs(delta), delta<0 ? 'decrease' : 'increase' )` once, in one transaction with the inbox insert | not routed (Hub) | not routed |
| `stock.set` | rebase rule 9.4 / 7.3, then `wc_update_product_stock( $p, $qty, 'set' )` | `set` (source only) | not routed |
| product-event `stock_quantity` | ignored except on **create/initial link** (9.5) | applied | omitted |
| product-event `manage_stock`, `backorders`, `low_stock_amount`, `stock_status` | applied per field rules | applied | per field rules |

### 9.3 Preconditions on the destination (all models)

1. If the destination product has `manage_stock = false`, a delta or set is **not applied** (WC's `update_product_stock` would write `_stock` regardless of the manage-stock flag [V: docs extract]); result `applied` with warning `stock_not_managed`. [P]
2. For variations, apply to the stock-managing entity (`$product->get_stock_managed_by_id()` [K]). The event's `stock.target` names it, so a parent-managed variation stock maps correctly.
3. Stock status for managed-stock products is derived by WooCommerce from quantity and backorders; we never write `stock_status` directly when `manage_stock = true` [K].

### 9.4 Interleaving `stock.set` and deltas (shared model)

A set and a delta do not commute, so the Hub orders them with `stock_seq` (canonical §5.3 rule 3; full rule list in section 7.3):

- **Meaning:** stock = value of the last set + all deltas sequenced after the set's base.
- A destination applying a set with `base_stock_seq = n` computes `target = set + Σ(deltas with seq > n already applied here, including its own unacknowledged local deltas)`, sets `target`, and stores `_svmp_stock_seq`.
- A later-arriving delta with seq ≤ n is `skipped_stale` (reason `before_set`); seq > n is applied.
- A delta older than the inbox retention is refused with **E3401** and triggers a stock reconcile.
- Residual race: a local order between the read and the set write. Reconciliation corrects it. Documented limitation.

### 9.5 New copy baseline (canonical §5.3 rule 3)

- On **create** or **initial link** (including job phases Link and Transfer fields), the copy's stock is initialised from the snapshot `stock_quantity` and `_svmp_stock_seq` = the Hub's current `stock_seq` for that target at the time the create delivery is **dispatched**. After that, product events never overwrite stock.
- Deltas with `stock_seq` ≤ that baseline are not routed to that destination; later ones are.
- 5 minutes after the create succeeds, the Hub runs a targeted stock reconcile for that GPID (see 4.8) [P]; an initial sync job runs one for all linked GPIDs in its Verify phase.

## 10. Conflict detection

```text
// Runs inside Hub intake, after GPID resolution and the relationship check, before routing. canonical §8, §15. [P] for details.
function check_relationship(e):                    // copy-originated product events only
    if e.type in {product.*, variation.*} and e.emitting_site != source_of(e.gpid):
        r = relationship(source_of(e.gpid) → e.emitting_site)
        if r == null or r.status != active or r.mode != two_way or not (e.changed_fields ⊆ r.incoming_fields):
            reject(e, E2010); mark_drift(e.gpid, e.emitting_site, e.changed_fields); return STOP   // dropped, logged
    return OK

function detect_conflict(e):                       // e: StoredEvent
    if e.type not in {product.updated, variation.updated, stock.set}: return NONE
    fields = (e.type == stock.set) ? {"stock_quantity"} : e.changed_fields
    // only incoming_fields of two-way relationships (and stock.set) can conflict; one-way cannot (§8)
    window = setting("svmp_conflict_window_s", 30)
    candidates = events where gpid == e.gpid
                  and emitting_site != e.emitting_site
                  and changed_fields ∩ fields != ∅
                  and abs(e.occurred_at - c.occurred_at) <= window
                  and c.status not in {superseded_by_resolution}
    for c in candidates ordered by occurred_at:
        if based_on(e, c) or based_on(c, e): continue
        return Conflict(gpid, fields ∩ c.changed_fields, earlier=min(c,e), later=max(c,e))
    return NONE

function based_on(later, earlier):
    if later.based_on_event == earlier.event_id: return true
    if later.type == stock.set: return later.base_stock_seq >= earlier.stock_seq
    // snapshot events: later was produced by a site that had already applied earlier's result
    return later.base_version != null and earlier.resulting_version != null
           and later.base_version >= earlier.resulting_version

function apply_policy(conflict):
    p = relationship(conflict).conflict_policy                        // source_wins|master_wins|latest_wins|manual
    switch p:
      source_wins:
          s = side from source website
          if s is conflict.later: winner = s                          // auto
          else: return HOLD_FOR_REVIEW                                // canonical: source older → review
      master_wins: winner = side from designated master site, or HOLD if neither is master
      latest_wins: winner = max_by(occurred_at, then hub_received_at)
      manual:      return HOLD_FOR_REVIEW
    record svmp_conflicts(status=auto_resolved, winner, loser_values)
    cancel undispatched deliveries of loser; route winner normally
    if winner is not the source: send winner values to source as resolve + reemit (8.2) // new source version v+1

on HOLD_FOR_REVIEW:
    record svmp_conflicts(status=open); create deliveries with status conflict
    notify holders of svmp_resolve_conflicts
on admin resolution(choice):
    winning values → source as reemit (8.2) → new version v+1 → normal distribution
    losing value kept in conflict history; conflict deliveries → cancelled
```

## 11. Retry, backoff and circuit breaker

```text
SCHEDULE_MIN = [1, 2, 4, 8, 16, 32, 64, 128]                 // canonical §7; total ≈ 255 min = 4 h 15 m
MAX_ATTEMPTS = clamp(setting("svmp_max_attempts", 8), 1, 15)
// For attempts beyond 8 (if configured up to 15) the delay stays at 128 min (canonical §7; 15 attempts ≈ 19 h).

function classify(result):                                    // TransportResult or ApplyResult
    if result.ok: return SUCCESS
    code = result.svmp_code or map_http(result.http_status, result.transport_error)
    // classify by svmp_code first, then HTTP status (canonical §7): HTTP 500 carrying E5002 is permanent
    TEMPORARY = {E1001, E1002, E1003, E1004, E1005, E1006, E1007, E1008, E4101, E5001, E5004}
                 ∪ {E3301 while the parent's delivery to this site is not final}
                 ∪ http {408, 429, 500, 502, 503, 504 without a permanent code}
    PERMANENT = {E2001 … E2009, E3001, E3002, E3003, E3101, E3102, E3103, E3104, E3105,
                 E3106 (event > 1 MB; product excluded at the source with a reason),
                 E3201, E3204, E3301 (parent final), E3401,
                 E4102, E4103, E4104, E4105, E5002, E5003, E5999}
                 ∪ http {400, 401, 403, 404 (route), 409, 413 after splitting, 422}
    // E2010 never reaches here for deliveries: it is an intake rejection (dropped, logged, Drift)
    // E5005 is a job-level outcome (job failed, resumable), not a delivery outcome
    return code in TEMPORARY ? TEMPORARY : PERMANENT          // unknown → PERMANENT (E5999)

function on_attempt_result(delivery, result):
    record svmp_attempts(delivery_id, attempt_no, http_status, code, duration_ms, redacted_message)
    switch classify(result):
      SUCCESS:
          delivery.status = result.status       // succeeded|partial|skipped_stale|excluded
          breaker.record_success(delivery.site_id)
          capacity.record_batch(delivery.site_id, healthy_or_slow(result))  // AIMD, 12.2
          job_counters.add(delivery.job_id, result.status)                  // same tx, flushed per batch
      TEMPORARY:
          breaker.record_temporary_failure(delivery.site_id)
          if code in {E1004, E1007, E1002} or http in {429, 503}: capacity.decrease(delivery.site_id, result.retry_after_s)
          if code == E1008: requeue_remainder(delivery); return          // not an attempt failure for processed items
          delivery.attempts += 1
          if delivery.attempts >= MAX_ATTEMPTS:
              delivery.status = needs_admin; delivery.last_code = code; notify
          else:
              base = SCHEDULE_MIN[min(delivery.attempts, 8) - 1] * 60
              delay = base * random_uniform(0.8, 1.2)                      // ±20 % jitter
              if code == E1004 and result.retry_after_s: delay = min(result.retry_after_s, 3600)
              delivery.next_attempt_at = now + delay
              delivery.status = breaker.is_open(site) ? held : retry_scheduled
      PERMANENT:
          delivery.status = needs_admin; delivery.last_code = code; notify
          if code in {E2001, E2002, E2003, E2004, E2007, E2008, E2009}:   // site-level (canonical §7)
              lane.hold(site, reason="auth"); delivery.status = held; return   // not dead-lettered; drains after admin fix (BR-043)
          if code == E3401: reconcile_stock(delivery.target); delivery.replay_disabled = true

// Circuit breaker per lane (canonical §7)
function record_temporary_failure(site):
    push now onto failures[site]; drop entries older than 10 min
    if count(failures[site]) >= 5 and state[site] == CLOSED:
        state[site] = OPEN; opened_at = now
        move site's pending and retry_scheduled deliveries → held
        schedule probe in 2 min
function record_success(site):
    failures[site] = []                                       // "consecutive" counter resets
    if state[site] in {OPEN, HALF_OPEN}: state[site] = CLOSED; held → pending; kick lane
function probe(site):                                         // every 2 min while OPEN
    state[site] = HALF_OPEN
    d = oldest held delivery for site (or a signed GET /node/digest?page=1&per_page=1 if none)
    send d; any response that is not TEMPORARY closes the circuit (even a permanent error proves reachability)
    else state[site] = OPEN; schedule next probe in 2 min
// Held deliveries do not consume attempts.
```

## 12. Lane dispatcher, priorities and backpressure

### 12.1 Dispatch loop

```text
// Action Scheduler action svmp_dispatch_lane, group svmp-lane-{site_id} (unique per group), or a wp svmp worker loop.
// canonical §6.3, §18.2–§18.4.
function dispatch(site_id):
    if maintenance_lock_set(): reschedule(+60 s); return
    lane = lanes.lease(site_id, 120 s) or return                // svmp_lanes lease; renewed every batch
    if lane.state in {PAUSED, OPEN_CIRCUIT, OFFLINE}: return     // probes handled by svmp_health_check
    deadline = now + time_budget(25 s)                           // PT-04: no request > 25 s
    while now < deadline and lane.renew():
        cap = capacity.capacity(site_id)                         // concurrency C, batch_size, slot caps (12.2, 12.3)
        if now < cap.backoff_until: break
        slots = pick_slots(site_id, cap)                         // 12.2: realtime first, bulk/media ≤ max(1, C-1)
        if slots empty: break
        if not capacity.take_tokens(site_id, len(slots)): break  // rpm bucket + global Hub concurrency (default 8)
        claimed = claim(slots, lease = 300 s)                    // UPDATE … WHERE status='pending'
        requests = [ build_request(slot) for slot in claimed ]   // single apply, or apply-batch for bulk slots
        results = transport.send_many(requests, timeout = 30 s)  // parallel
        for each item result: on_attempt_result(item, result)    // section 11
        capacity.record_batch(site_id, outcome(results, X-Svmp-Load headers))
        job_counters.flush()                                     // once per batch, never per row
    lanes.release(site_id)
    if live rows remain for site_id: kick(site_id)

function eligible(d, batch):
    if d.gpid in busy_gpids(site_id) or d.gpid in gpids(batch): return false      // 7.1(3), across classes
    newer = max version live for (site_id, d.gpid)
    if d.is_product and newer.version > d.version: mark d skipped_stale (superseded); return false   // 7.1(4)
    if d.requires_parent and parent_not_mapped_or_pending(d): return false        // 7.1(5)
    if d.is_stock and target_not_mapped(d):
        if create_pending(d.gpid, site_id): return false                          // 7.1(7)
        mark d excluded (reason not_linked); return false
    if d.is_stock and not next_in_stock_seq(d): return false                      // 7.3(2)
    if rules.reexclude(d): mark d excluded(rule_id); return false                 // BR-012
    if d.priority >= 5 and in_window(site_id): return false                       // quiet hours: bulk paused, realtime continues
    return true

function build_request(slot):
    payload = product_state.payload_for(gpid, applied_version, rules)             // 8.3: deltas, exclusions omitted
    phase = d.next_phase                                                          // fields, then media
    bulk slots: group up to cap.batch_size items (≤ 25 items, ≤ 2 MB) into POST /node/apply-batch
```

### 12.2 Priority classes and weighted slots (canonical §18.3)

| Class | `priority` | Contents | Slot rule with lane concurrency C |
|---|---|---|---|
| realtime | 0 | incremental changes, stock events, two-way proposals and resolutions, deletions | may use all C slots |
| bulk | 5 | job items (`initial_sync`, `resync`, `apply_rules`), media phase | at most `max(1, C-1)`; whenever realtime items wait, ≥ 1 slot is reserved for realtime |
| reconcile | 9 | verification, repair, reconcile deliveries | shares the bulk cap, picked after bulk |

Within a slot realtime is picked first; inside a class the order is (`priority`, ordering key, version / `stock_seq`, `created_at`). A bulk job can therefore never starve live updates (PT-05), and because ordering per GPID spans classes, a newer realtime version supersedes the pending bulk item (`skipped_stale`, section 4.11). This replaces the earlier proposal of priorities 5/10/20/30.

### 12.3 Adaptive capacity per destination (AIMD, canonical §18.4)

| Signal (per batch) | Action |
|---|---|
| 5 consecutive healthy batches: p95 apply time < 4 s, no 429 / 503 / timeout | **Increase:** `batch_size` +5 (up to `max_batch`, default 25 or the preset), then `concurrency` +1 (up to `max_concurrency`, default 3 or the preset) |
| 429, 503, timeout (E1002), p95 > 10 s, E1007, `X-Svmp-Load` `m > 85` or growing `q` | **Decrease:** halve `batch_size` (min 5) and `concurrency` (min 1); honour `Retry-After` via `backoff_until` (429 capped at 1 h) |
| `incomplete: true` from apply-batch (E1008) | Remainder re-queued; treated as a decrease signal |
| Maintenance / quiet window | Bulk and reconcile paused; realtime continues |

Node load hint header on every response: `X-Svmp-Load: q=<inbox queue depth>; t=<apply ms>; m=<memory %>` (optional `l=<loadavg>`). Node self-protection: apply-batch stops at 20 s or 75% of `memory_limit` and returns the processed subset. Presets (Shared 10/1/30, Managed 25/2/120, VPS 50/4/300 for batch/concurrency/rpm) set the starting point and maxima; see `../compatibility/compatibility-matrix.md` §5.1.

## 13. Apply (Node)

```text
// REST POST /svmp/v1/node/apply (and per item of /node/apply-batch). permission_callback = signer.verify (E2xxx). canonical §6.5.
function apply(req):                                  // req: delivery_id, phase, event, target_local_id?, refs, payload, directives
    if maintenance_lock_set(): return 503 Retry-After 60
    if req.event.schema > SUPPORTED_SCHEMA: return failed(E5003)          // needs plugin update
    validate req against JSON schema → failed(E3101 | E3102) on error

    claim = inbox.claim(req.event.event_id, req.phase, lease = 300 s)
    if claim == EXISTS_FINAL and not req.replay: return claim.stored_result
    if claim == EXISTS_APPLYING: return 503 Retry-After 30, E1006

    try:
      return ApplyContext.run(req.event.event_id, fn():
        p = resolve_local(req)    // by req.target_local_id; else svmp_local_map / _svmp_gpid; else null
        if p and p.meta(_svmp_exclude) excludes this site: return finish(skipped_excluded)

        switch req.event.type:
          stock.adjusted: return finish_in_tx(apply_stock_delta(p, req))   // 7.3, 9.2–9.4; stock + inbox in one tx; E3401 if too old
          stock.set:      return finish_in_tx(apply_stock_set(p, req))     // rebase on base_stock_seq
          product.trashed | product.deleted: return finish(apply_delete_policy(p, req.directives.policy))
          product.restored: return finish(restore(p))

        // product events (payload = Hub-built delta or full eligible set)
        if p == null:
            if req.event.type in {product.updated, variation.updated} and not req.directives.create_if_missing:
                return finish(failed(E3002))                               // map says linked but missing
            if sku_exists_unlinked(req.payload.sku, req.payload.type): return finish(failed(E3001))
        else if req.event.version <= p.meta(_svmp_version) and not req.directives.force_same_version:
            return finish(skipped_stale)

        if req.phase == media: return finish(media.apply_media(req.media, p, req.source_media_hosts))   // applied|partial|failed

        adapter = adapters.for(req.payload.type) or return finish(failed(E3103))   // only after a type change
        fields  = keys present in req.payload                 // Hub already omitted excluded fields: absent ≠ empty
                  minus p.meta(_svmp_modified_fields) when local_edit_policy == allow_and_keep
                  minus stock_quantity unless (model == source_authoritative or creating or initial link)
                  minus fields whose value hash equals _svmp_hash entry       // no-op suppression
        if fields empty: return finish(applied, no_op = true)                 // no save, no hooks (two-way echo, 4.10)
        clear _svmp_modified_fields for f in fields when local_edit_policy != allow_and_keep
        m = mapper.resolve_terms_and_attributes(req.payload, create_missing = rules.auto_create_terms)
        if m.missing_attribute: return finish(failed(E3201))
        if m.missing_term:      return finish(failed(E3204))
        check tax class / shipping class exist → E3104 / E3105

        p = (p == null) ? adapter.create(req.payload, fields, m) : adapter.update(p, req.payload, fields, m)  // setters only for present keys
        set meta _svmp_gpid, _svmp_role=copy, _svmp_source_site, _svmp_source_id,
                 _svmp_version = req.event.version, _svmp_hash = merge(hash, fields applied)
        if creating or initial link: set stock baseline + _svmp_stock_seq = req.stock_baseline_seq
        apply_filters('svmp_apply_product_before_save', p, req)
        p.save()                                         // WC CRUD; other plugins' hooks run inside ApplyContext
        if p.type == variable and batch: defer WC_Product_Variable::sync to end of batch (once per parent)
        return finish(applied, local_id = p.id, applied_version = req.event.version,
                      media_pending = req.media.changed, warnings = m.warnings)
      )
    catch DbException:  inbox.release(claim); return failed(E5001)        // temporary
    catch Throwable t:  log(redacted t); return finish(failed(E5002))

function finish(result): inbox.store(claim, result); return result

// /node/apply-batch: wp_defer_term_counting(true); for each item: apply(item); wp_cache_flush_runtime() [K];
// stop when elapsed > 20 s or memory > 75% of memory_limit → return processed results + incomplete: true (E1008);
// then one term recount, variable sync per touched parent, transients once per product; add X-Svmp-Load header.
```

## 14. Recovery and jobs

### 14.1 Recovery

| Situation | Mechanism | Guarantee |
|---|---|---|
| Hub unreachable from a Node | Outbox rows stay `pending`; pusher backs off with the canonical schedule but **never gives up** on the outbox (rows stay until accepted, canonical §6.1); safety-net push every minute after backoff | No event lost while the Node DB survives |
| PHP fatal / timeout during push | Outbox lease (300 s) expires → `svmp_reaper` sets `sending` → `pending` | Event re-sent with the same `event_id`; Hub dedupes (D2) |
| Hub crash mid-intake | Intake is one transaction per event; uncommitted → Node gets no ack → resends | No half-routed events |
| Hub crash / runner killed during dispatch | Delivery stays `processing`; **reaper: deliveries in `processing` > 5 min → `pending`** (brief requirement), attempt not counted if no response was recorded [P] | Node inbox makes the repeat safe (D5) |
| Node crash during apply | Inbox `applying` lease expires (300 s) → row released; Hub's next attempt re-runs | Partial CRUD writes are re-applied from the same payload (idempotent per field); stock write and inbox insert commit together (canonical §5.3 rule 3), so a delta is applied at most once |
| Hub canonical state wrong (bug, restore) | `field_hashes` mismatch on the next event → full snapshot from the source; reconcile requests send the full eligible set | Self-healing without admin action |
| Plugin update while queue is non-empty | `svmp_db_version` change → migration under `svmp_maintenance` lock; dispatch/push/apply return 503 or reschedule; AS actions keep their args; after migration the lock is cleared and lanes are kicked | No status rewritten by the migration; envelopes carry `schema` |
| Version skew (Hub newer than Node) | Node rejects unknown `schema` with `SVMP-E5003` → `needs_admin` "update plugin on site X"; after the update the admin (or an automatic replay on heartbeat reporting the new version [P]) retries | No partial apply of an unknown schema |
| Action Scheduler marks our action failed (its own 300 s failure period [K]) | Our state is in our tables, not in AS; recurring safety nets (`svmp_retry_sweeper`, `svmp_reaper`, `svmp_push_outbox` every minute) re-kick work | AS failures never lose deliveries |
| Restored Hub backup (older state) | Events re-sent by Nodes are new to the restored Hub and accepted; version gate on copies prevents regressions; run full reconcile | Convergence via reconcile |
| Restored Node backup | Node's `_svmp_version` lower than Hub map → reconcile sends the full eligible set; outbox rows from before backup may be re-sent (Hub dedupes) | Convergence; stock corrected by stock reconcile |
| Worker killed during a job | Lease expires (2 min); watchdog marks the job `stalled` after 3 min without progress (E5004), re-queues the worker; the new worker resumes from `svmp_job_targets.checkpoint` / `svmp_export_cursors` | ≤ 1 batch of rework per destination (PT-06), detected ≤ 3 min, recovered ≤ 2 min after the runner returns (PT-07) |
| Source unreachable during a job | Job items retry; after the job timeout (default 6 h) the job becomes `failed` with E5005 | Resumable from checkpoints; nothing duplicated |

### 14.2 Job-driven initial sync, resync and verification (canonical §17)

| Phase | What happens | Checkpoint | Interruption behaviour |
|---|---|---|---|
| 1 Discover | Source keyset scan of eligible IDs, 500 per page, ID-only reads, never OFFSET; Hub records `discovered`, `eligible`, `skipped_by_reason` | `svmp_export_cursors` per page | resume after the last checkpointed page |
| 2 Link | SKU/GTIN matching against the destination's unlinked products in pages of 500; ambiguous → Needs review | page cursor in `svmp_job_targets.checkpoint` | re-run of a page is idempotent (links keyed by GPID) |
| 3 Transfer fields | Hub pulls `GET /node/export` (25 products, ≤ 200 objects incl. variations) only while fewer than ~2 × concurrency × batch items are open per destination; bulk deliveries (priority 5); destinations apply via `/node/apply-batch` | export cursor + per-item delivery status | inbox + version gate make re-sent items no-ops |
| 4 Transfer media | Separate phase with its own slot share; fields never wait for images | per-item media status | `partial` items retried while temporary |
| 5 Catch-up | Source changes during the job flow as realtime events with higher versions; stale bulk items are `skipped_stale` | — | nothing lost, nothing applied twice |
| 6 Verify | Keyset digest comparison source vs destination for the job scope; missing or outdated items re-queued **once**, then reported | digest page cursor | — |

Controls: pause/resume at any phase; cancel stops new work, lets in-flight items finish and keeps created copies (listed); restart resumes from checkpoints; "restart from scratch" re-runs Discover but never duplicates products. Job counters are persisted in the same transaction as each delivery status change and flushed once per batch; progress and ETA come only from them (canonical §19). A job of more than 1,000 products needs a server runner on the Hub (background-processing doc §3.3).

## 15. Scenario table

Abbreviations: **SoT** = source of truth; **inbox** = D5; **vgate** = D6; **std retry** = canonical backoff (1…128 min, 8 attempts, then `needs_admin`); **AT** = acceptance test ID (catalogue to be written in the test plan). Notification "N" means admin notice + optional email to `svmp_view` holders [P].

### 15.1 Trigger and expected result

| ID | Scenario | Trigger | SoT | Expected result | Targets |
|---|---|---|---|---|---|
| SC-01 | Create | Product published on A | A | `product.created` v1; copies created (status per field rules, e.g. Draft if rule "keep as Draft"); media phase after fields | All routed, non-excluded sites |
| SC-02 | Update | Product saved on A, content fields | A | `product.updated` v+1 carrying changed fields + `field_hashes`; each destination receives the included fields changed since its applied version | All linked copies |
| SC-03 | Price change | Regular/sale price, sale dates on A | A | as SC-02; prices via `wc_format_decimal`; copies with local price edits allowed keep their value and show "Modified copy" | Copies whose field rules sync `pricing` |
| SC-04 | Stock decrease by order on source | Order on A reduces stock | each site (shared) | `stock.adjusted` −qty to all copies | All linked copies |
| SC-05 | Stock decrease by order on a copy | Order on B reduces stock | shared | `stock.adjusted` −qty to A and other copies, not to B | A + copies ≠ B |
| SC-06 | Refund with restock | Admin refunds with "restock" on B | shared | `stock.adjusted` +qty from `woocommerce_restock_refunded_item` [K]; no order data synced | All other linked sites |
| SC-07 | Order cancelled | Order on B → Cancelled after stock was reduced | shared | WC restores stock; `stock.adjusted` +qty | All other linked sites |
| SC-08 | Failed payment | Order → Failed | shared | If stock was never reduced: no event. If it had been reduced (e.g. on-hold → failed): WC ≥ 11.0 restores it [V] → `stock.adjusted` +qty; WC 10.5–10.x does not restore → no event. We mirror WC; we never infer stock from order status ourselves | As SC-07 when restored |
| SC-09 | Manual stock set | Admin sets stock 50 on A (or on B under shared) | the setter | `stock.set` 50 with `stock_seq`; rebase rule 9.4 at destinations; conflict check | All other linked sites |
| SC-10 | Backorders / stock status | `backorders` or `stock_status` (unmanaged) changed on A | A | included fields applied; managed-stock status not written directly (9.3) | Copies syncing `inventory_settings` |
| SC-11 | Manage stock disabled | On A `manage_stock` → false | A | delta sets `manage_stock=false` on copies (if rule syncs it); later deltas to a copy with manage stock off are skipped with warning `stock_not_managed` | Copies |
| SC-12 | Variation added | New variation on A | A | `variation.created` with GVID, parent GPID; applied after parent exists; attributes/terms mapped | Copies of parent |
| SC-13 | Variation removed | Variation deleted on A | A | `variation.deleted`; copy variation deleted (variations follow `delete`, not the product deletion policy) [P]; map row removed | Copies of parent |
| SC-14 | Attribute term missing | Snapshot uses `pa_color: teal` absent at B | A | Auto-create term (default on) via mapper and `svmp_term_map`; if disabled or creation fails → `SVMP-E3204` (or `E3201` for the attribute taxonomy) | B |
| SC-15 | Image change | Featured/gallery images changed on A | A | `media.updated` / `image`, `gallery` fields; media phase: allowed host, type, size, sha256 de-dup; failure → `partial` | Copies syncing `media` |
| SC-16 | Category change | Categories changed on A | A | Terms resolved by GTID; missing categories created with parent chain; `term.updated` keeps names/slugs in sync | Copies syncing `taxonomy` |
| SC-17 | Trash | A trashes product | A | `product.trashed`; deletion policy per destination (4.6) | Linked copies |
| SC-18 | Restore | A restores from trash | A | `product.restored`; copies restored to `_svmp_pre_delete_status` if policy was draft or trash | Linked copies |
| SC-19 | Permanent delete | A deletes permanently | A | `product.deleted`; policy applied; `delete` removes copy; map cleaned; GPID retired | Linked copies |
| SC-20 | Product excluded later | Rule or `_svmp_exclude` added for a linked product | Hub rules | Pending deliveries re-checked → `excluded`; existing copy stays as is (or Draft if rule "keep as Draft"), status "Excluded (rule)"; no further updates; stock deltas also stop [P] | Affected sites |
| SC-21 | Destination offline | C down | A | 4.2: retries, circuit opens, `held`, drain in order on recovery, superseded deliveries skipped | C only |
| SC-22 | Auth revoked | Key revoked or secret mismatch at B | — | 4.3: E2003, whole lane `held` (reason auth), re-pair, automatic drain | B |
| SC-23 | Duplicate delivery | Lost ack, reaper re-dispatch, admin double-click retry | — | Inbox returns stored result; no second write | Any |
| SC-24 | Out-of-order versions | v5 applied, v4 arrives | A | v4 `skipped_stale` | Any |
| SC-25 | Changes during initial sync | A edits a product while D is in initial sync | A | Catch-up: realtime events (priority 0) flow during the job; stale bulk items `skipped_stale` (4.11, 14.2) | D |
| SC-26 | Reconciliation mismatch | Nightly digest shows drift | A / shared | 4.8: reconcile delivery (priority 9, full eligible set) or stock reconcile (`stock.set` with latest `stock_seq`) | Drifted site |
| SC-27 | Plugin update mid-queue | Update while deliveries pending | — | Maintenance lock, migrate, resume; schema mismatch → E5003 needs_admin until both sides updated | All |
| SC-28 | Simultaneous edit | Source and a two-way copy edit the same `incoming_fields` field within 30 s | policy | 4.4 | Copies |
| SC-29 | Local edit on copy, field not owned by copy | Admin on B edits name | per policy | Never propagated; outcome by `local_edit_policy`: SC-34, SC-35, SC-36 | B |
| SC-30 | SKU collision on create | B has the SKU on an unlinked product | — | `SVMP-E3001` needs_admin; admin links or renames | B |
| SC-31 | New website joins | D paired, relationship A→D created | network | 4.7: dry run, `initial_sync` job (Discover, Link, Transfer, Catch-up, Verify), AIMD-throttled | D |
| SC-32 | Direct DB write on A | Import tool writes `_price` via SQL | A | Not detected (canonical §5.4); found by reconcile (digest hash differs from Hub canonical state → Hub requests a full snapshot, canonical §5.3 rule 1) | Copies |
| SC-33 | Source site offline | A down, B sells | shared | B's deltas reach C; A's delivery `held` and applied on recovery; edits of A's products impossible meanwhile | A |
| SC-34 | One-way local edit, `protect_excluded_only` | Editor on B changes a synced field via REST/import | A | Not sent; `_svmp_modified_fields`, Drift; overwritten at A's next change of that field (4.9) | B |
| SC-35 | One-way local edit, `allow_and_keep` | Editor on B changes the description | B for that field | Kept; "Modified copy"; A's later changes of that field skipped for that product | B |
| SC-36 | One-way local edit, `allow_until_next_change` | Editor on B changes the price | A | Kept until A changes the price, then overwritten | B |
| SC-37 | Stale-cache reverse edit | B emits a product event for a field the relationship does not allow | A | Rejected **E2010** at intake: dropped, logged, Drift; not retried, not counted as a failure | B |
| SC-38 | Two-way edit of an incoming field | C changes `regular_price` (in `incoming_fields`) | A (via proposal) | Proposed change → A applies, emits v+1 → all copies per rules; C's apply is a no-op; no loop (4.10) | All copies |
| SC-39 | Two-way edit outside `incoming_fields` | C changes `name` | A | As SC-34/SC-37 | C |
| SC-40 | Two-way concurrent edits | A and C change the incoming field within 30 s | policy | Conflict per relationship `conflict_policy` (4.4) | All copies |
| SC-41 | Excluded field preserved | B excludes `description`, categories, images; A changes and clears them | B for those fields | Payload omits them; B's values, lists and attachments untouched (rules guide §5.2) | B |
| SC-42 | Field re-included | B re-includes `description` | A | No back-fill; future changes flow; "Apply to existing copies" job after preview | B |
| SC-43 | Initial sync interrupted and resumed | Worker killed / Hub PHP restart / admin pause during Transfer fields | — | Resume from checkpoints, ≤ 1 batch rework, no duplicates (14.2) | D |
| SC-44 | Stalled worker | No runner for 20 min during a job | — | `stalled` within 3 min, "awaiting recovery" banner; resumes ≤ 2 min after runner returns (4.13) | Job |
| SC-45 | Destination slow | p95 > 10 s, 503, timeouts or `m > 85` on D during bulk | — | AIMD halves batch and concurrency; Retry-After honoured; grows back after 5 healthy batches (4.12) | D |
| SC-46 | Bulk + realtime concurrency | A edits products while an initial sync to D runs | A | Realtime picked first with a reserved slot; superseded bulk items `skipped_stale`; realtime p95 ≤ 2× PT-01 (4.11) | D |
| SC-47 | Site-level auth failure | D's key revoked / identity mismatch | — | Whole lane `held` (reason auth); no per-item dead-letters; drains after the fix | D |
| SC-48 | Oversized event | A product's event exceeds 1 MB after gzip | A | Product excluded at the source with reason E3106; shown with the reason | All |

### 15.2 Controls per scenario

| ID | Duplicate prevention | Conflict behaviour | Retry | Logging | Notification | Recovery | AT |
|---|---|---|---|---|---|---|---|
| SC-01 | D7 + D8 + inbox | n/a | std | event, deliveries, attempts | N on E3001 | admin link / retry | AT-SYNC-001 |
| SC-02 | inbox + vgate | if copy also edited a conflict-policy field: §10 | std | per field diff in attempt | — | reconcile | AT-SYNC-002 |
| SC-03 | inbox + vgate | as SC-02 | std | old/new price in attempt | — | reconcile | AT-SYNC-003 |
| SC-04 | inbox (delta once) | none (deltas commute) | std | order ref in actor | — | stock reconcile | AT-SYNC-004 |
| SC-05 | inbox; L3 no echo to B | none | std | order ref | — | stock reconcile | AT-SYNC-005 |
| SC-06 | inbox | none | std | refund ref | — | stock reconcile | AT-SYNC-006 |
| SC-07 | inbox; WC's own "already restored" flag | none | std | order ref | — | stock reconcile | AT-SYNC-007 |
| SC-08 | WC reduced-stock flags; inbox | none | std | order ref + WC version | — | stock reconcile | AT-SYNC-008 (run on WC 10.5 and ≥ 11.0) |
| SC-09 | inbox; set supersedes older sets in lane | two sets within window → §10 | std | before/after, seq | N if held | conflict review | AT-SYNC-009 |
| SC-10 | inbox + vgate | as SC-02 | std | — | — | reconcile | AT-SYNC-010 |
| SC-11 | inbox | — | std | warning `stock_not_managed` | — | — | AT-SYNC-011 |
| SC-12 | inbox + GVID lookup | — | std; E3301 if parent missing | — | N on E3301 | retry after parent | AT-SYNC-012 |
| SC-13 | inbox | — | std | — | — | — | AT-SYNC-013 |
| SC-14 | GTID map prevents duplicate terms | — | permanent if not auto-creatable | term created logged | N on E3204/E3201 | create term, retry | AT-SYNC-014 |
| SC-15 | sha256 de-dup | — | E4101 temporary; E4102–E4105 permanent → `partial` | per image result | N on partial (digest) | retry media | AT-SYNC-015 |
| SC-16 | GTID map | — | std | — | — | — | AT-SYNC-016 |
| SC-17 | inbox | — | std | policy used | N if `ask` | restore | AT-SYNC-017 |
| SC-18 | inbox | — | std | — | — | — | AT-SYNC-018 |
| SC-19 | inbox; GPID retired (never reused) | — | std | — | N if `ask` | none for `delete` (by design) | AT-SYNC-019 |
| SC-20 | re-check at dispatch | — | n/a | rule ID on delivery | — | remove exclusion → resync | AT-SYNC-020 |
| SC-21 | superseded deliveries skipped; inbox | — | std → held (no attempts used while held) | lane state changes | N when offline > 3 min | auto drain | AT-SYNC-021 |
| SC-22 | same IDs on replay | — | none (permanent) | E2003 | N immediately | re-pair + replay | AT-SYNC-022 |
| SC-23 | inbox | — | — | duplicate counted in metrics | — | — | AT-SYNC-023 |
| SC-24 | vgate | — | — | `skipped_stale` | — | — | AT-SYNC-024 |
| SC-25 | vgate + lane supersede | — | — | — | — | — | AT-SYNC-025 |
| SC-26 | reconcile delivery is a normal delivery (inbox) | — | std | report per run | N if mismatches > 0 | admin accepts value | AT-SYNC-026 |
| SC-27 | IDs reused after migration | — | 503 during lock = temporary | migration log | N on E5003 | update plugin, replay | AT-SYNC-027 |
| SC-28 | — | §10 | — | conflict history | N if held | resolve | AT-SYNC-028 |
| SC-29 | — | none (ownership) | — | `_svmp_modified_fields` | edit-screen warning | — | AT-SYNC-029 |
| SC-30 | D8 | — | none | E3001 | N | link via review | AT-SYNC-030 |
| SC-31 | ambiguous SKUs never auto-linked | — | std | plan + approval in audit | N on review items | re-run plan | AT-SYNC-031 |
| SC-32 | — | — | — | reconcile report | N | reconcile | AT-SYNC-032 |
| SC-33 | inbox | — | std → held | — | N | auto drain | AT-SYNC-033 |
| SC-34 | L2 (no event) | none (one-way) | — | Drift flag | — | next source change | TC-MODE-02, TC-MODE-03 |
| SC-35 | — | none | — | `_svmp_modified_fields` | — | Reset to source | TC-MODE-05, TC-MODE-06 |
| SC-36 | — | none | — | `_svmp_modified_fields` | — | next source change | TC-MODE-07 |
| SC-37 | L2a | none | none (dropped) | E2010 in log | — | — | TC-MODE-04 |
| SC-38 | inbox + vgate; hash no-op on proposer | §10 | std | proposal + v+1 linked | — | — | TC-MODE-08, TC-MODE-10 |
| SC-39 | L2 / L2a | none | none | E2010 | — | — | TC-MODE-09 |
| SC-40 | — | §10, relationship policy | — | conflict history | N if held | resolve | TC-MODE-11, TC-MODE-12 |
| SC-41 | — | — | — | payload keys per delivery | — | — | TC-FX-01…16 |
| SC-42 | — | — | — | rule change audited | overwrite warning | apply_rules job | TC-FX-19 |
| SC-43 | D11, D12, inbox, vgate | — | job retries | job checkpoints | — | restart from checkpoint | PT-06 |
| SC-44 | leases | — | — | watchdog log, E5004 | N (runner missing) | runner restored | PT-07 |
| SC-45 | — | — | E1007 / E1008 / 429 temporary | `svmp_lanes` history | — | automatic | PT-03 |
| SC-46 | supersede across classes | — | — | `skipped_stale` counted | — | — | PT-05 |
| SC-47 | same IDs after drain | — | none while held | E200x | N immediately | re-pair / fix key | AT-SYNC-022 |
| SC-48 | — | — | none | E3106 reason | — | shorten content | — |

## 16. Business rules

| ID | Rule | Ref |
|---|---|---|
| BR-001 | Every synced product has exactly one source website; all others hold copies. | D-21, canonical §4 |
| BR-002 | Only the Hub assigns GPID, GVID, GMID, GTID, `site_id`, `delivery_id`; only the origin Node assigns `event_id`. | canonical §4 |
| BR-003 | A GPID is never reused, even after permanent deletion. | [P] |
| BR-004 | Existing catalogues are linked only by exact SKU (after `trim`) within the same product type; ambiguous or duplicate matches go to "Needs review" and are never auto-linked. | canonical §4 |
| BR-005 | Products without a SKU are never auto-linked; they can be linked manually or created as new copies. | [P] |
| BR-006 | Order data is never synchronized. Only the stock effect of an order is propagated. | D-27, NG-1 |
| BR-007 | All writes on a destination use WooCommerce CRUD inside `ApplyContext::run()`. | canonical §5.3, §6.5 |
| BR-008 | Writes that bypass WooCommerce CRUD are not detected; nightly reconciliation is the only safety net. | canonical §5.4 |
| BR-010 | Rule resolution: product > relationship override > destination defaults > network defaults; at the **same level** an exclusion beats an inclusion. | canonical §16 |
| BR-011 | An excluded delivery is reported as "Excluded (rule name)" and never counted as a failure. | ui-concept §4 |
| BR-012 | Exclusion rules are re-evaluated at dispatch time; a delivery that a newer rule set excludes becomes `excluded`. | [P] |
| BR-013 | Excluding a product later does not delete or alter its existing copies, unless the rule says "keep as Draft". | [P] |
| BR-019 | An excluded field is omitted from the payload and is never written, cleared or reset on the destination; absent never means empty; list exclusions keep the whole list. | canonical §16 |
| BR-019a | Re-including a field never back-fills; existing copies change only through a previewed "Apply to existing copies" job. | canonical §16 |
| BR-014 | Each delivery records the `ruleset_version` it was routed with. | [P] |
| BR-015 | The Hub never routes an event back to its origin site. | canonical §5.3 rule 4c |
| BR-016 | The Hub rejects an event whose `emitting_site` differs from the authenticated sender. | canonical §5.3 rule 4c |
| BR-017 | Copies never emit product events for fields they do not control; local edits only update `_svmp_modified_fields` (Drift). | canonical §5.3 rule 4b |
| BR-018 | Two-way edits of `incoming_fields` go to the source only as proposed changes; the source applies them and emits v+1 to every copy. | canonical §15 |
| BR-018a | A copy-originated product event not allowed by the relationship is rejected with E2010: dropped, logged, copy marked Drift, never dead-lettered. | canonical §15, §21 |
| BR-018b | Routing exists only along active relationships; products created on a destination are its own and travel only along relationships whose source it is. | canonical §15 |
| BR-020 | Under `shared`, order-driven stock changes are propagated as signed deltas (`stock.adjusted`); manual edits as `stock.set`. | canonical §5.3 rule 3 |
| BR-021 | Under `shared`, product-event `stock_quantity` is ignored except on create or initial link, where it sets the baseline with `_svmp_stock_seq`. | canonical §5.3 rule 3 |
| BR-022 | A stock delta is applied at most once per destination (inbox). | canonical §5.3 rule 3 |
| BR-023 | Stock deltas are never coalesced. | canonical §5.3 rule 5 |
| BR-024 | A `stock.set` with `base_stock_seq = n` rebases on applied deltas with seq > n (7.3); a newer pending set for the same target in a lane supersedes older pending sets. | canonical §5.3 rule 3; supersede [P] |
| BR-025 | Stock is not written on a destination product with `manage_stock = false`. | [P] 9.3 |
| BR-026 | Under `source_authoritative`, copies' own sales do not propagate; the source's value overwrites copies. Admins are warned that copies can oversell. | canonical §5.3 rule 3 |
| BR-027 | Under `independent`, no stock field or stock event is synced. | canonical §5.3 rule 3 |
| BR-028 | Checkout stock reservations are not synced. | NG-6 |
| BR-029 | Failed payments affect stock only when WooCommerce itself restores previously reduced stock (WC ≥ 11.0); the plugin never infers stock from order status. | [V] |
| BR-030 | A product delivery is applied only if `incoming.version > applied_version`; otherwise `skipped_stale`. | canonical §5.3 rule 2 |
| BR-031 | Versions are per GPID per source website; variations have their own versions. | canonical §5.3 rule 2 |
| BR-032 | A lane never dispatches version N+1 of a GPID while a delivery of that GPID is `processing` on that lane. | canonical §6.3 |
| BR-033 | When several product deliveries of a GPID wait in one lane, in any priority class, only the newest is sent; older ones become `skipped_stale`. | canonical §18.3 |
| BR-034 | Variations are applied only after their parent exists at the destination. | [P] |
| BR-035 | Within one request, all hits for an entity produce one outbox row at `shutdown`. | canonical §5.3 rule 5 |
| BR-040 | Temporary errors retry with 1, 2, 4, 8, 16, 32, 64, 128 min, ±20 % jitter, 8 attempts (≈ 4 h 15 m), configurable 1–15. | canonical §7 |
| BR-041 | 429 honours `Retry-After`, capped at 1 h. | canonical §7 |
| BR-042 | Permanent errors go straight to `needs_admin` and are never auto-retried. | canonical §7 |
| BR-043 | A site-level auth or identity error (E2001, E2002, E2003, E2004, E2007, E2008, E2009) holds the whole lane (`held`, reason `auth`) without dead-lettering items; it drains automatically after the fix. E2006 and E2010 apply to single items. | canonical §7 |
| BR-044 | Manual retry resets the attempt count and reuses the same `event_id` and `delivery_id`. | canonical §7 |
| BR-045 | Five consecutive temporary failures within 10 min open the lane's circuit (`held`); a probe runs every 2 min; held deliveries consume no attempts. | canonical §7, [P] for last part |
| BR-046 | A stock delta older than the destination's inbox retention is refused with E3401; the delivery becomes `needs_admin`, a stock reconcile runs, manual replay is disabled. | canonical §5.3 rule 3, §7 |
| BR-047 | Deliveries in `processing` for more than 5 minutes are returned to `pending` by the watchdog/reaper. | canonical §6.4, §18.2 |
| BR-048 | Media failure never fails the field update; it makes the delivery `partial`, which stays live (media retried, fields never re-applied) while the media error is temporary. | canonical §6.1, §6.5 |
| BR-049 | Media is fetched only from the source's registered host and its admin-approved `source_media_hosts`, over HTTPS, without redirects, within type and size limits. | canonical §6.5, §9.6 |
| BR-050 | A source deletion applies the destination's deletion policy (`draft` default, `trash`, `delete`, `ask`, `unlink`). | D-23, [P] names |
| BR-051 | Restore on the source reverses `draft` and `trash` outcomes only. | [P] |
| BR-052 | Deleting a copy locally unlinks it (map row → `unlinked`) and never deletes the source or other copies. | [P] |
| BR-053 | Variation deletions always delete the corresponding copy variation (not subject to product deletion policy). | [P] |
| BR-060 | A conflict needs: same GPID, same field, different sites, within the window (30 s default), later not based on earlier. | canonical §8 |
| BR-061 | Default policy `source_wins`; if the source's edit is the older one, the conflict is held for review. | canonical §8 |
| BR-062 | Resolution creates a new source version (v+1) through the source; the losing value is kept in conflict history. | canonical §8, [P] mechanism |
| BR-070 | A new relationship starts as `draft`; a dry run is always shown before it becomes `active` and before an initial sync job starts. | canonical §15, [P] |
| BR-071 | Priority classes: realtime 0, bulk 5, reconcile 9; bulk and media use at most `max(1, C-1)` slots and ≥ 1 slot is reserved for waiting realtime items. | canonical §18.3 |
| BR-072 | Stock mismatches found by reconciliation are corrected by a stock reconcile (`stock.set` with the latest `stock_seq`); drift above the threshold also notifies. | canonical §7, §13 |
| BR-090 | Initial sync, resync, reconcile and rule application of many products run as persistent jobs with checkpoints; the browser never drives processing. | canonical §17, §18.1 |
| BR-091 | Job progress is computed only from persisted counters and samples; ETA is shown only when stable. | canonical §19 |
| BR-092 | A job with expired lease and no progress for 3 minutes is `stalled` and re-queued by the watchdog. | canonical §18.2 |
| BR-093 | Per-destination capacity follows AIMD (increase after 5 healthy batches, halve on 429/503/timeout/p95 > 10 s/load hints) within the preset maxima and token bucket. | canonical §18.4 |
| BR-094 | No scale claim is made until PT-02…PT-06 pass on R1 and results are published. | canonical §20 |
| BR-080 | Every admin action (retry, replay, pause, resolve, approve, rule change, connect, rotate) is written to the audit log. | canonical §9 |
| BR-081 | Secrets and signatures are never logged; logs are redacted. | canonical §9 |

## 17. Issues found in canonical spec

> **Resolved in canonical spec v1.2 — see [`spec-review-resolutions.md`](spec-review-resolutions.md).** Kept as the record of the v1.0 review (prefix SE- in the resolutions document). The Status column names the governing canonical section; where the "Proposed fix" text differs, the spec wins.

| # | Section | Problem | Proposed fix | Status |
|---|---|---|---|---|
| 17.1 | §5.2 | `source_site`/`source_id` mean the emitting site, which for copy deltas is not the product source. | Document as "origin"; consider `origin_site` in `schema: 2`. | Resolved: renamed `emitting_site` (§5.2) |
| 17.2 | §5.3(1) vs §5.3(3) | Snapshots carry "all sync-eligible fields"; if `stock_quantity` is among them and is applied under shared stock, every product edit overwrites deltas in flight. | Under `shared`, ignore snapshot `stock_quantity` except on create/link (BR-021). | Resolved: stock in snapshots only on create/link (§5.3 rule 3); v1.2 also moves to field deltas (§5.3 rule 1) |
| 17.3 | §5.3(3), §8 | `stock.set` from a copy has no version line (versions belong to the source), and sets do not commute with deltas: sites applying them in different orders diverge. | Hub-assigned per-GPID `stock_seq` returned in the intake response; set = value + later deltas (rebase, 9.4); `base_stock_seq` for conflict detection. | Resolved: Hub-assigned `stock_seq`, `base_stock_seq` rebase (§5.3 rule 3) |
| 17.4 | §5.4 | Refund restock (`wc_restock_refunded_items` → `woocommerce_restock_refunded_item`, [K]) is not listed. Without it, a restock on refund would only be seen by the `woocommerce_product_set_stock` fallback. | Add `woocommerce_restock_refunded_item` to the hook table (verify signature: product ID, old stock, new stock, order, product). | Resolved: refund restock hook added (§5.3 rule 3) |
| 17.5 | §5.4 | Fallback `woocommerce_product_set_stock` emits what? Under shared stock, a non-order programmatic change (admin order line edit, POS plugin) is semantically a delta; emitting `stock.set` would overwrite concurrent sales. | Capture the old value (e.g. `woocommerce_product_before_set_stock` [K] or a read before save) and emit `stock.adjusted` (after − before) for fallback changes; emit `stock.set` only for product-object saves whose changes include `stock_quantity`. | Resolved: fallback emits a delta from `_svmp_stock_baseline`; order-context flag (§5.3 rule 3) |
| 17.6 | §5.3(3), §6.4 | "Applied exactly once" requires the stock write and the inbox `applied` row to commit together. `wc_update_product_stock()` runs its own queries; a crash between the stock write and the inbox update would re-apply the delta on retry. | Wrap stock write + inbox status update in one DB transaction (`START TRANSACTION` … `COMMIT` around both; InnoDB) and verify in Phase 3 that `update_product_stock()` does not commit implicitly. Document the residual risk if it does. | Resolved: stock update + inbox insert in one transaction (§5.3 rule 3); implicit-commit check stays for Phase 3 |
| 17.7 | §10 | Inbox retention 30 days covers the auto-retry horizon but not manual replays of old `needs_admin` deliveries; a replayed delta whose first apply succeeded (ack lost) but whose inbox row was purged would be applied twice. | BR-046: block automatic replay of deltas older than inbox retention; offer stock reconcile instead. | Resolved: E3401, manual replay blocked, inbox ≥ 30 days (§5.3 rule 3, §7, §10) |
| 17.8 | §8 | "Later one is not based on the earlier one's version" needs data the envelope does not carry. | Add `base_version`, `based_on_event`, `base_stock_seq` to the envelope (`schema: 1` additive, optional fields). | Resolved: `base_version`, `base_stock_seq` in the envelope (§5.2); `based_on_event` still [P] (section 2) |
| 17.9 | §8 | "Resolution creates a new source version (v+1)": if the Hub creates it while the source emits its own v+1, two different v+1 snapshots exist. | Resolution is applied **by the source** (re-emit, 8.2); the Hub never mints versions. | Resolved: resolution applied by the source, which emits v+1 (§8, §15) |
| 17.10 | §5.3(5) | "Action Scheduler unique action per product" conflicts with a single `svmp_push_outbox` batch pusher and with AS uniqueness being hook + group, not args [V]. | Coalesce at claim time in the pusher (8.1); keep `svmp_push_outbox` unique per Node. | Resolved: coalescing per GPID in `collecting` rows; `svmp_push_outbox` unique per Node (§5.3 rule 5) |
| 17.11 | §6.4 | Deletion policies are referenced (status `awaiting_approval`, D-23) but not enumerated. | Add the policy enum `draft`, `trash`, `delete`, `ask`, `unlink` and the restore rule (BR-050, BR-051). | Partly resolved: `awaiting_approval` status in §6.1; the policy enum stays in this document [P] (D-23) |
| 17.12 | §7 vs ui-concept §5 | UI concept says "8 attempts over about 6 hours"; canonical says ≈ 4 h 15 m (1+2+…+128 = 255 min, correct). | Update `ui-concept.md` and the mockups to 4 h 15 m. | Resolved: "about 4 h 15 m" (§7) |
| 17.13 | §11 | Inbox-concurrency (duplicate while applying) and maintenance-lock responses need a code; 503 maps to E1001 only implicitly. | Document: concurrent duplicate and maintenance → HTTP 503 + `Retry-After`, code `SVMP-E1001`. | Resolved: E1006 for an in-progress duplicate (§6.5, §11) |

## 18. Sources

Official (via search extracts; direct page access is blocked in this environment):

- WooCommerce developer blog, "‘Failed’ status orders will now restore reduced stock in WooCommerce 11.0": https://developer.woocommerce.com/2026/07/17/failed-order-stock-update/ — basis for SC-08, BR-029.
- WooCommerce stock functions API docs (`wc_update_product_stock()` with `set`/`increase`/`decrease`; data store direct SQL; ignores manage-stock flag): https://docs.woocommerce.com/WC-apidocs/files/woocommerce-includes-wc-stock-functions.html
- Action Scheduler API (`as_enqueue_async_action` `$unique`; uniqueness by hook and group): https://actionscheduler.org/api/
- Action Scheduler performance guide (defaults 25 / 1 / 30 s): https://actionscheduler.org/perf/

Secondary (treated as [K], re-verify in Phase 3):

- `woocommerce_restock_refunded_item`: https://wp-kama.com/plugin/woocommerce/hook/woocommerce_restock_refunded_item
- `wc_restock_refunded_items()`: https://wp-kama.com/plugin/woocommerce/function/wc_restock_refunded_items
- `woocommerce_restore_order_stock`, `woocommerce_can_restore_order_stock`: https://wp-kama.com/hook/woocommerce_restore_order_stock
- `action_scheduler_failure_period`: https://wp-kama.com/plugin/woocommerce/hook/action_scheduler_failure_period

Not found in any search and kept as [K] from canonical §5.4: the exact signatures of `woocommerce_reduce_order_item_stock` and `woocommerce_restore_order_item_stock`.
