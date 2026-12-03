<?php

namespace App\Console\Commands\Marketplace;

use App\Marketplace\States;
use App\Models\Marketplace\ReplenishmentRule;
use App\Services\Marketplace\ReplenishmentAutomation;
use Illuminate\Console\Command;
use Throwable;

/**
 * The scheduler entry point for guarded replenishment.
 *
 * One deterministic trigger per UTC day, so a scheduler that fires twice (or a
 * retry) cannot send a second request. Each rule's own limits, cooldown and
 * unique trigger key are the real guards; this command only fans out.
 */
class RunReplenishment extends Command
{
    protected $signature = 'marketplace:run-replenishment
        {--org= : Only this organization}
        {--dry-run : Record a preview instead of sending}';

    protected $description = 'Evaluate auto replenishment rules (guarded; sends only when every limit passes)';

    public function handle(ReplenishmentAutomation $automation): int
    {
        $query = ReplenishmentRule::query()->where('mode', States::RULE_AUTO);

        if ($orgId = (int) $this->option('org')) {
            $query->where('organization_id', $orgId);
        }

        $rules = $query->limit((int) config('marketplace.automation.max_per_run', 20))->get();

        $sent = 0;
        $blocked = 0;
        $failed = 0;

        // One tick per day: the trigger key makes duplicate runs no-ops.
        $trigger = 'daily:'.now()->utc()->toDateString();

        foreach ($rules as $rule) {
            try {
                $run = $automation->run($rule, $trigger, (bool) $this->option('dry-run'));

                match ($run->outcome) {
                    States::RUN_SENT => $sent++,
                    States::RUN_BLOCKED => $blocked++,
                    default => null,
                };
            } catch (Throwable $e) {
                // One broken rule must not stop the rest.
                $failed++;
                report($e);
                $this->warn("Rule {$rule->id} failed: {$e->getMessage()}");
            }
        }

        $this->info("Evaluated {$rules->count()} rule(s): {$sent} sent, {$blocked} blocked, {$failed} failed.");

        return self::SUCCESS;
    }
}
