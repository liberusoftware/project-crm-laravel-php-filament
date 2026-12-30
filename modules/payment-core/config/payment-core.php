<?php

declare(strict_types=1);

return [
    'default_provider' => env('LIBERU_PAYMENT_PROVIDER', 'stripe'),

    // The merchant account every payment is recorded against. Gateways are configured
    // once for the platform, not per store or team.
    'tenant' => env('PAYMENT_TENANT', 'platform'),

    'webhooks' => [
        // POST /{path}/{provider}, e.g. /payments/webhooks/stripe
        'enabled' => (bool) env('PAYMENT_WEBHOOKS_ENABLED', true),
        'path' => env('PAYMENT_WEBHOOKS_PATH', 'payments/webhooks'),
    ],

    /*
    | Environment overrides. A value set here wins over what an administrator saved
    | and is shown as fixed in the admin screen. Leave a value null to let the stored
    | configuration apply. Other gateways follow the same shape.
    */
    'gateways' => [
        'stripe' => [
            'enabled' => env('PAYMENT_STRIPE_ENABLED'),
            'mode' => env('PAYMENT_STRIPE_MODE'),
            'credentials' => [
                'test' => [
                    'secret_key' => env('PAYMENT_STRIPE_TEST_SECRET_KEY'),
                    'publishable_key' => env('PAYMENT_STRIPE_TEST_PUBLISHABLE_KEY'),
                    'webhook_secret' => env('PAYMENT_STRIPE_TEST_WEBHOOK_SECRET'),
                ],
                'live' => [
                    'secret_key' => env('PAYMENT_STRIPE_LIVE_SECRET_KEY'),
                    'publishable_key' => env('PAYMENT_STRIPE_LIVE_PUBLISHABLE_KEY'),
                    'webhook_secret' => env('PAYMENT_STRIPE_LIVE_WEBHOOK_SECRET'),
                ],
            ],
        ],
    ],
];
