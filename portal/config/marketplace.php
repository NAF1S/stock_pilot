<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Marketplace feature flags
    |--------------------------------------------------------------------------
    | Each slice ships dark. Flip the flag only after that slice's own live
    | verification has passed. Gates are checked in the controller layer so the
    | UI cannot reach a half-verified surface.
    */
    'enabled_network' => env('SP_MARKETPLACE_NETWORK', true),
    'enabled_transactions' => env('SP_MARKETPLACE_TRANSACTIONS', true),
    'enabled_automation' => env('SP_MARKETPLACE_AUTOMATION', false),

    'image' => [
        // Local WordPress VMs live on private addresses; production must stay false.
        'allow_private_hosts' => env('SP_MARKETPLACE_ALLOW_PRIVATE_IMAGE_HOSTS', false),
        'max_bytes' => 5 * 1024 * 1024,
    ],

    'planning' => [
        'max_horizon_days' => 180,
        'default_cover_days' => 30,
        'default_review_days' => 7,
        'default_service_level' => 0.95,
        'max_options' => 25,
    ],

    'reviews' => [
        // Bayesian prior strength: (v/(v+m))*supplier + (m/(v+m))*market.
        'prior_weight' => 5,
    ],

    'ranking' => [
        'weights' => [
            'landed_cost' => 0.35,
            'reliability' => 0.25,
            'arrival_fit' => 0.20,
            'rating' => 0.10,
            'quantity_fit' => 0.10,
        ],
    ],

    'automation' => [
        'max_per_run' => 20,
        'default_min_hours_between_requests' => 24,
    ],
];
