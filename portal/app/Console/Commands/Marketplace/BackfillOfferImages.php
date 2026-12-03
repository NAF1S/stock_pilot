<?php

namespace App\Console\Commands\Marketplace;

use App\Marketplace\States;
use App\Models\Marketplace\SupplyOffer;
use App\Services\Marketplace\OfferImageService;
use Illuminate\Console\Command;

/**
 * Reports (and optionally fills) missing offer images.
 *
 * Read-only by default. `--apply` only writes derived image columns and cached
 * files — it never touches WooCommerce, inventory or the ledger.
 */
class BackfillOfferImages extends Command
{
    protected $signature = 'marketplace:backfill-images
        {--apply : Download and cache images (omit for a dry run)}
        {--limit=100 : Maximum offers to inspect}';

    protected $description = 'Report or fill cached supply-offer images (dry run by default)';

    public function handle(OfferImageService $images): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $offers = SupplyOffer::query()
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $missingUrl = $offers->whereNull('image_url')->count();
        $ready = $offers->where('image_state', States::IMAGE_READY)->count();
        $pending = $offers->where('image_state', '!=', States::IMAGE_READY)->whereNotNull('image_url')->count();

        $this->table(['Metric', 'Count'], [
            ['offers inspected', $offers->count()],
            ['cache ready', $ready],
            ['needs caching', $pending],
            ['no image URL at all', $missingUrl],
        ]);

        if (! $this->option('apply')) {
            $this->warn('Dry run. Re-run with --apply to download and cache the missing images.');

            return self::SUCCESS;
        }

        $ok = 0;
        $failed = 0;

        foreach ($offers as $offer) {
            if ($offer->image_state === States::IMAGE_READY || ! $offer->image_url) {
                continue;
            }

            $result = $images->refresh($offer);

            $result['state'] === States::IMAGE_READY ? $ok++ : $failed++;
        }

        $this->info("Cached {$ok} image(s); {$failed} failed and were marked degraded (placeholder shown).");

        return self::SUCCESS;
    }
}
