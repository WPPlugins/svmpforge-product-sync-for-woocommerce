# Open Questions

- **Version:** 0.1
- **Date:** 2026-10-16

Questions are asked in priority groups. Recommendations are suggestions only.

## Group 1: scope, topology and sync correctness (asked 2026-10-16)

### A. Product and distribution

**Q1 (D-01). Who is this plugin for?**
- (a) Private use on stores you own.
- (b) Client projects you deploy and maintain.
- (c) A commercial product: licensing, an update server, support, and possibly WordPress.org.
- (d) Something else.

Please also say whether licensing, subscriptions or SaaS functionality are in scope.

**Q2 (D-02). Can we require the plugin to be installed and active on every connected store?** Recommended: yes. It allows a dedicated, narrowly scoped, authenticated sync channel, and the reference plugin also works this way.

### B. Inventory authority and correctness

**Q3 (D-03). Which authority model do you want?**
- (a) *Hub-and-spoke (recommended; matches the reference).* Every store sells and can be edited. Each change goes to the Primary, which applies it, records it and distributes it to the other Secondaries. The Primary is the system of record.
- (b) *Primary-only edits.* Secondaries sell, but manual stock edits are allowed only on the Primary. Edits on a Secondary are blocked or overwritten.
- (c) Something else, e.g. per-product authority.

**Q4 (D-04). How should changes be transferred?**
- (a) *Deltas (recommended).* "Order #123 on Store B reduced SKU X by 2" is applied as −2 everywhere, exactly once (idempotency key), followed by scheduled reconciliation.
- (b) *Absolute quantities.* "SKU X is now 8" is copied everywhere. This is simpler, but two near-simultaneous sales on different stores can overwrite each other and lose a decrement.
- (c) Hybrid: deltas for orders and refunds, absolute values for manual "set stock to N" edits. This is likely needed even under (a), because an admin edit is semantically a "set".

### C. Product matching

**Q5 (D-05). How should products and variations be matched across stores?**
- (a) SKU only, like the reference.
- (b) *SKU auto-match plus explicit manual mapping overrides (recommended).*
- (c) Explicit mapping only.

Are SKUs consistent and unique across all your stores today?

**Q6 (D-06). When a product exists on one store but not on another, what should happen?**
- (a) *Report it as unmatched and skip it (recommended for v1).*
- (b) Automatically create it on the other stores. This crosses into product sync.
- (c) Other.

**Q7 (D-07). Should v1 sync stock only?** The recommended answer is stock only, with optional fields (name, description, price, SKU) in a later phase and order sync explicitly excluded. Is order synchronization needed at all?

### D. Scale and environment

**Q8 (D-09). Expected workload.** Please give:
1. The number of stores at launch and at most.
2. Approximate products and variations per store.
3. Peak orders per hour.
4. The hosting type (shared, managed WP, VPS) and whether real server cron is available.
5. Whether any store sits behind Cloudflare, a WAF, or basic-auth staging protection.

**Q9 (D-10). Minimum supported WordPress, WooCommerce and PHP versions?** Is HPOS enabled on your stores?

## Group 2 (planned, after Group 1)

Conflict policy (D-11); offline store handling (D-12); refund, cancel and failed-payment semantics (D-13); roles and permissions (D-14); product create, delete and status sync (D-15); notifications. Followed by the shortlist of advanced capabilities for v1 (D-19).

## Group 3 (planned)

Design format and visual style (D-16, D-17); Multisite (D-18); configuration import/export and secret handling; reconciliation schedule; log retention.
