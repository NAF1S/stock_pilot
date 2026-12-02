<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Webhook processing mode
    |--------------------------------------------------------------------------
    |
    | 'sync'  (default) — process order/product events immediately inside the
    |          webhook request. No queue worker needed; ideal for shared
    |          hosting. If processing fails the event is rolled back so the
    |          plugin retries cleanly.
    |
    | 'queue' — dispatch to the database queue and process with a worker
    |          (php artisan queue:work). Better for very high order volume.
    |
    */
    'webhook_mode' => env('SP_WEBHOOK_MODE', 'sync'),

    /*
    |--------------------------------------------------------------------------
    | Master admin
    |--------------------------------------------------------------------------
    |
    | The only email allowed to sign into /admin. Checked independently of the
    | sp_master_admins table, so a stray row there still cannot log in.
    |
    */
    'master_email' => env('SP_MASTER_EMAIL', 'jubayernafim@gmail.com'),

    /** How long a completed master 2FA stays valid before re-verification. */
    'master_2fa_lifetime_minutes' => (int) env('SP_MASTER_2FA_LIFETIME', 720),

];
