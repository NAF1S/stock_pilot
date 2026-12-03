<?php

namespace App\Console\Commands\Marketplace;

use App\Services\Marketplace\MarketplaceOutboxDispatcher;
use Illuminate\Console\Command;

/**
 * Delivers queued supply-network notifications.
 *
 * Runs from the scheduler so shared hosting needs no queue worker. Each message
 * is delivered once; retries back off and give up after five attempts.
 */
class DrainSupplyOutbox extends Command
{
    protected $signature = 'marketplace:drain-outbox {--limit=50}';

    protected $description = 'Send pending supply-network notifications (request, acceptance, updates)';

    public function handle(MarketplaceOutboxDispatcher $dispatcher): int
    {
        $result = $dispatcher->drain((int) $this->option('limit'));

        $this->info("Outbox: {$result['sent']} sent, {$result['failed']} failed, {$result['skipped']} skipped.");

        return self::SUCCESS;
    }
}
