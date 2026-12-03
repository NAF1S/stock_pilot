<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Nightly asset-value snapshot
Schedule::command('snapshots:capture')->dailyAt('00:05');

// Hourly low-stock warning sweep (catches threshold changes made in the portal)
Schedule::command('warnings:evaluate')->hourly();

// Keep the DB queue drained even if no worker is running.
Schedule::command('queue:work --once --stop-when-empty')->everyMinute()->withoutOverlapping();

// Guarded supply-network automation. It only does anything when a rule is in
// `auto` mode, not paused, and the installation-level flag is enabled; every
// run is recorded with its input snapshot and blocking reasons.
Schedule::command('marketplace:run-replenishment')->dailyAt('01:15')->withoutOverlapping();

// Refresh cached offer images (additive, read-only on inventory).
Schedule::command('marketplace:backfill-images --apply')->dailyAt('03:30')->withoutOverlapping();

// Deliver supply-network notifications queued in the same transaction as the
// business change. Sending after commit is what keeps a mail failure from
// rolling back an accepted order.
Schedule::command('marketplace:drain-outbox')->everyFiveMinutes()->withoutOverlapping();
