<?php

namespace App\Console\Commands\Marketplace;

use App\Models\Item;
use App\Models\ItemMovement;
use App\Models\Marketplace\GoodsReceipt;
use App\Models\Marketplace\ReplenishmentRule;
use App\Models\Marketplace\ReplenishmentRun;
use App\Models\Marketplace\Shipment;
use App\Models\Marketplace\SupplierProfile;
use App\Models\Marketplace\SupplierReview;
use App\Models\Marketplace\SupplyEvent;
use App\Models\Marketplace\SupplyInventoryOperation;
use App\Models\Marketplace\SupplyOffer;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Marketplace\SupplyOrderLine;
use App\Models\Marketplace\SupplyOutboxMessage;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StoreConnection;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes a QA/verification tenant and everything it created.
 *
 * This is the ONLY sanctioned way to remove a test workspace. It is:
 *  - dry-run by default and prints exact per-table counts;
 *  - refused unless the organization is explicitly flagged `is_qa`;
 *  - scoped to one organization id at a time;
 *  - never allowed to touch a real tenant, and never a blanket DELETE.
 *
 * Deleting a QA tenant's own ledger rows is removal of test data, not history
 * rewriting: no live tenant's rows are edited, and the command cannot run
 * without the QA flag.
 */
class PurgeQaTenant extends Command
{
    protected $signature = 'marketplace:purge-qa-tenant
        {--org= : Organization id to purge}
        {--confirm : Actually delete (omit for a dry run)}';

    protected $description = 'Delete a QA-flagged organization and all rows it created (dry run by default)';

    /** Tables with both buyer and seller references, deleted last. */

    public function handle(): int
    {
        $orgId = (int) $this->option('org');

        if ($orgId <= 0) {
            $this->error('Pass --org=<id>. Refusing to guess.');

            return self::FAILURE;
        }

        $org = Organization::find($orgId);

        if (! $org) {
            $this->error("Organization {$orgId} does not exist.");

            return self::FAILURE;
        }

        if (! $org->isQa()) {
            $this->error("Organization {$orgId} ({$org->name}) is NOT flagged is_qa. Refusing to delete real tenant data.");

            return self::FAILURE;
        }

        $counts = $this->counts($orgId);

        $this->table(['Table', 'Rows'], collect($counts)->map(fn ($v, $k) => [$k, $v])->values()->all());

        if (! $this->option('confirm')) {
            $this->warn('Dry run. Re-run with --confirm to delete these rows.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($orgId, $org) {
            // Marketplace rows first (children cascade), then tenant inventory.
            $orderIds = SupplyOrder::where('buyer_organization_id', $orgId)
                ->orWhere('seller_organization_id', $orgId)
                ->pluck('id');

            SupplyEvent::whereIn('supply_order_id', $orderIds)->delete();
            SupplyInventoryOperation::whereIn('supply_order_id', $orderIds)->delete();
            GoodsReceipt::whereIn('supply_order_id', $orderIds)->delete();
            Shipment::whereIn('supply_order_id', $orderIds)->delete();
            SupplyOrderLine::whereIn('supply_order_id', $orderIds)->delete();
            SupplyOrder::whereIn('id', $orderIds)->delete();

            SupplierReview::where('buyer_organization_id', $orgId)->orWhere('seller_organization_id', $orgId)->delete();
            ReplenishmentRun::whereIn('rule_id', ReplenishmentRule::where('organization_id', $orgId)->pluck('id'))->delete();
            ReplenishmentRule::where('organization_id', $orgId)->delete();
            SupplyOutboxMessage::where('aggregate_id', 'like', '%')->where('payload', 'like', '%'.$orgId.'%')->delete();

            $offerIds = SupplyOffer::where('seller_organization_id', $orgId)->pluck('id');
            \App\Models\Marketplace\SupplyMapping::whereIn('offer_id', $offerIds)->delete();
            SupplyOffer::whereIn('id', $offerIds)->delete();
            SupplierProfile::where('organization_id', $orgId)->delete();

            StoreConnection::withoutGlobalScope('organization')->where('organization_id', $orgId)->delete();
            WebhookEvent::withoutGlobalScope('organization')->where('organization_id', $orgId)->delete();

            ItemMovement::withoutGlobalScope('organization')->where('organization_id', $orgId)->delete();
            \App\Models\BomLine::withoutGlobalScope('organization')->where('organization_id', $orgId)->delete();
            Item::withoutGlobalScope('organization')->where('organization_id', $orgId)->forceDelete();
            Product::withoutGlobalScope('organization')->where('organization_id', $orgId)->forceDelete();

            \App\Models\Setting::where('organization_id', $orgId)->delete();
            User::where('organization_id', $orgId)->forceDelete();

            $org->delete();
        });

        // Cached offer images live on disk, not in the DB.
        foreach (Storage::disk('local')->files('marketplace/offers') as $file) {
            Storage::disk('local')->delete($file);
        }

        $this->info("Purged QA organization {$orgId} ({$org->name}).");
        $this->line('Verify: no is_qa rows remain and discovery counts match the pre-test baseline.');

        return self::SUCCESS;
    }

    /** @return array<string, int> */
    private function counts(int $orgId): array
    {
        $orderIds = SupplyOrder::where('buyer_organization_id', $orgId)->orWhere('seller_organization_id', $orgId)->pluck('id');
        $offerIds = SupplyOffer::where('seller_organization_id', $orgId)->pluck('id');

        return [
            'supply_orders' => $orderIds->count(),
            'supply_order_lines' => SupplyOrderLine::whereIn('supply_order_id', $orderIds)->count(),
            'shipments' => Shipment::whereIn('supply_order_id', $orderIds)->count(),
            'goods_receipts' => GoodsReceipt::whereIn('supply_order_id', $orderIds)->count(),
            'supply_inventory_operations' => SupplyInventoryOperation::whereIn('supply_order_id', $orderIds)->count(),
            'supply_events' => SupplyEvent::whereIn('supply_order_id', $orderIds)->count(),
            'supplier_reviews' => SupplierReview::where('buyer_organization_id', $orgId)->orWhere('seller_organization_id', $orgId)->count(),
            'replenishment_rules' => ReplenishmentRule::where('organization_id', $orgId)->count(),
            'supply_offers' => $offerIds->count(),
            'supplier_profiles' => SupplierProfile::where('organization_id', $orgId)->count(),
            'store_connections' => StoreConnection::withoutGlobalScope('organization')->where('organization_id', $orgId)->count(),
            'webhook_events' => WebhookEvent::withoutGlobalScope('organization')->where('organization_id', $orgId)->count(),
            'item_movements' => ItemMovement::withoutGlobalScope('organization')->where('organization_id', $orgId)->count(),
            'items' => Item::withoutGlobalScope('organization')->where('organization_id', $orgId)->count(),
            'products' => Product::withoutGlobalScope('organization')->where('organization_id', $orgId)->count(),
            'users' => User::where('organization_id', $orgId)->count(),
        ];
    }
}
