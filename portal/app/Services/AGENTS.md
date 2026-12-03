# portal/app/Services — Domain logic

All inventory rules live here. Controllers, commands and jobs stay thin.
Every multi-step stock change runs inside `DB::transaction`, locks entities in ascending `id` order,
and appends to the ledger.

## InventoryEngine — the core state machine

`processOrderEvent(array $orderData, StoreConnection $store, WebhookEvent $event)` is called by
`Jobs\ProcessWebhookEvent`. Manual equivalents exist for the UI: `manualReserve`, `manualConfirm`,
`manualRelease`, `manualConfirmWithoutDeduction`.

Default status mapping (per-org overrides live in the `status_map` setting):

| WooCommerce status | Action | Effect |
|---|---|---|
| `pending`, `on-hold`, `processing`, `confirmed` | **RESERVE** | `quantity_reserved` up; order `reserved`, or `partial` when stock is short |
| `completed` | **CONFIRM** | `quantity_on_hand` and `quantity_reserved` down; direct confirm deducts without a prior reserve; clamped/`mismatch` when `allow_negative_stock` is false |
| `cancelled`, `failed`, `trash` | **RELEASE** | `quantity_reserved` down |
| `refunded`, `returned`, `returned-with-charge` | **RETURN** | `quantity_on_hand` up per refunded line; records `return_charge` |

Load-bearing invariants:

1. One transaction per event; the `Order` row is `lockForUpdate()`-ed first.
2. Entities are locked in **ascending id order** — `->orderBy('id')->lockForUpdate()` across both items
   and products — to avoid deadlocks between concurrent orders.
3. Idempotency: before reserving/confirming, `sp_item_movements` is consulted for existing movements for
   that `(order, entity)`, so replayed webhooks never double-reserve or double-deduct.
4. Every change appends a ledger row via the private `ledger()` helper; corrections reference the original
   through `reversal_of`. Ledger rows are never edited.
5. Product matching order is `woo_product_id` → exact name (lower/trim) → exact SKU, always `orderBy('id')`
   for determinism. Unmatched lines leave the order `unmapped` and it self-heals once the product exists.

## BomExpander

`expandForOrder(Order)` returns `rows` (per component: `quantity_per_unit`, `total_quantity`),
`unmapped` order-item ids and a `cycle_error` flag.

- Recurses sub-products with `MAX_DEPTH = 10` and branch-path cycle detection.
- Every order line also consumes the **sellable product's own finished-goods stock**.
- A top-level product's *direct item* lines are authoritative: the same item reachable through a
  sub-product is not added again (this is the combo over-reservation fix — keep it).
- `productCost()` returns per-unit material cost.

## Other services

| Service | Responsibility |
|---|---|
| `AssetValuation` | `total()`, `byCategory()`, `captureSnapshot()` — sum of on-hand × cost |
| `ComboStock` | **Read-only.** A *combo* is a product whose recipe contains another **product**. `sellable(Product)` = whole combos = `floor(min(sub_product_stock / qty_per_combo))`, recursing into nested combos with cycle/depth guards. Only `component_type = product` lines count — raw materials and packaging (`item` lines) never limit a combo. `isCombo()` distinguishes a true combo from an item-only recipe; `effectiveAvailable()` returns the combo figure for a combo and its stored balance otherwise. Never writes stock or the ledger — movement stays in `InventoryEngine` |
| `LowStockNotifier` | Creates/clears `StockWarning` rows and sends `LowStockAlert` mail **synchronously** (shared hosting has no worker). One email per threshold crossing; `warning_cooldown_hours` suppresses re-sends; `email_sent` stays false on failure so the next evaluation retries |
| `MovementAnalyticsService` | Ledger analytics, period buckets (hour/day/month), dashboard summary |
| `OrderRecomposer` | `recompose($order, $apply)` — recipe drift + component cache reconciliation; `$apply = false` is a dry run. Powers the Orders Recompute/Reprocess buttons |
| `ProductSyncProcessor` | `syncProduct($data, $store, $isDelete)` — creates/updates `Product` rows from catalog webhooks |
| `SettingService` | Org-scoped JSON settings in `sp_settings` (`get`/`set`/`all`). Known keys: `allow_negative_stock`, `warning_cooldown_hours`, `status_map` |
| `SetupService` | First-run wizard: test MySQL, rewrite `DB_*` in `.env`, create the organization + admin |

## Supply Network (B2B marketplace)

The marketplace is the only part of the app where a tenant reads another tenant's data,
so it deliberately does **not** use `BelongsToOrganization` for cross-party rows.

| Service | Responsibility |
|---|---|
| `Marketplace\MarketplacePartyContext` | Who is acting, on which side. Order reads use `(buyer_org = ? OR seller_org = ?)` and 404 nonparticipants. Discovery excludes self, drafts, expired offers, inactive orgs and `is_qa` tenants |
| `Marketplace\OfferAvailability` | Sellable quantity for a listing. Delegates to `ComboStock::effectiveAvailable()` for combos, own balance otherwise. `describe()` turns it into what a buyer may see (hidden / in-stock / range / exact) |
| `Marketplace\OfferImageService` | Downloads a seller image once and serves the portal-hosted copy. Refuses private hosts unless `marketplace.image.allow_private_hosts` (local VM only), caps size, rejects SVG, degrades to `degraded` on failure |
| `Marketplace\ReplenishmentPlanner` | Time-phased plan: `coverage_demand + safety_buffer − available − accepted_inbound`, with projected stockout and order-by date. Read-only |
| `Marketplace\SupplierMatcher` | Hard eligibility filters (currency, stock, MOQ/multiple/cap, budget, lead time) with machine-readable rejection reasons |
| `Marketplace\SupplierRanker` | Explainable 0–100 score (landed cost, reliability, arrival fit, Bayesian rating, quantity fit). Every component is persisted |
| `Marketplace\SupplyOrderService` | Document lifecycle: request → accept → reserve → ship. Counteroffers reserve nothing until the buyer approves |
| `Marketplace\GoodsReceiptService` | Buyer-side receipt only. Adds `purchase_in` to the buyer; never touches the seller |
| `Marketplace\MarketplaceInventoryService` | The only marketplace stock writer. Reuses `BomExpander::expandForQuantity()` and the lock/ledger primitives; records every operation under a DB-unique key so replays cannot double-count |
| `Marketplace\ReplenishmentAutomation` | Guarded auto-ordering. Sends only when every limit passes; a late arrival is a **warning**, not a block (otherwise an out-of-stock item could never be restocked). Never pays, accepts, or receives |
| `Marketplace\SupplierMetrics` | Measured on-time/fill rates and Bayesian rating from completed orders |

Inventory primitives live in `Services\Inventory`: `InventoryEntityLocker` (ascending-id
locking that **bypasses the tenant scope on purpose** — a buyer cancelling must release the
seller's reservation) and `InventoryLedgerWriter` (append-only, `ref_type` is
`supply_order` / `marketplace_receipt`, never `order`).

Deployment commands: `marketplace:run-replenishment` (scheduled, guarded),
`marketplace:backfill-images`, and `marketplace:purge-qa-tenant` (dry-run by default,
refuses any organization without `is_qa`).

## Tests

Behaviour is pinned by [../../../tests/AGENTS.md](../../tests/AGENTS.md) — run `php artisan test`
after touching any service. The most relevant files are `InventoryEngineTest`, `MultiLevelBomTest`,
`StockIntegrityTest`, `LedgerCleanupTest` and `LowStockMailTest`.
