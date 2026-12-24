<?php

use Ivanange\Billing\Gateways\Providers\OfflineProvider;
use Ivanange\Billing\Receipts\DompdfReceiptRenderer;

return [

    /*
    | Payment providers the app can create gateway instances of. Each class
    | implements Ivanange\Billing\Contracts\PaymentProvider. Online
    | providers need omnipay/common (and, for Paystack,
    | paystackhq/omnipay-paystack) installed.
    */
    'providers' => [
        OfflineProvider::class,
        // Ivanange\Billing\Gateways\Providers\PaystackProvider::class,
        // Ivanange\Billing\Gateways\Providers\NotchPayProvider::class,
        // Ivanange\Billing\Gateways\Providers\HubtelProvider::class,
        // Ivanange\Billing\Gateways\Providers\StripeTerminalProvider::class, // in person, test mode only
    ],

    /*
     * Use your own model classes. Each must extend the package's model.
     * Null keeps the package's own.
     */
    'models' => [
        'subscription' => null,
        'payment' => null,
        'plan' => null,
        'plan_price' => null,
        'coverage_period' => null,
        'payment_allocation' => null,
        'gateway_instance' => null,
        'calendar' => null,
        'calendar_period' => null,
    ],

    /*
     | The type of your own keys: int, uuid or ulid. Set these BEFORE the first
     | migration; changing them later changes no table.
     */
    'keys' => [
        /* Your users: the columns naming who recorded, confirmed, voided or refunded a payment. */
        'user' => 'int',
        /* Everyone who is billed or pays: one type for all. Null follows Laravel's own default. */
        'billable' => null,
    ],

    'gateways' => [
        /*
        | Several instances of one provider can exist (e.g. two Paystack
        | accounts); with this on, activating one deactivates the others of
        | the same provider. "Active" only decides what is offered for NEW
        | payments: existing payments always keep their own instance.
        */
        'one_active_per_provider' => true,
    ],

    'confirmation' => [
        /*
        | Maker-checker: when true, a recorded offline payment stays
        | "recorded" until a DIFFERENT user with the billing.confirm ability
        | confirms it. When false it is confirmed as soon as it is recorded.
        */
        'second_person' => false,
    ],

    'reminders' => [
        /* billing:check-coverage fires CoverageExpiring this many days before cover ends. */
        'days_before' => 3,
    ],

    'proofs' => [
        /* Keep this disk private: proofs are served through a permission-checked route. */
        'disk' => env('BILLING_PROOF_DISK', 'local'),
        'directory' => 'billing/proofs',
    ],

    'routes' => [
        'prefix' => 'billing',
        /* Admin routes (proof downloads). */
        'middleware' => ['web', 'auth'],
        /* Public pay-link pages: the links are signed, so no login is needed. */
        'pay_middleware' => ['web'],
        /* Provider webhooks: no session, no CSRF; rate-limited per IP. */
        'webhook_middleware' => ['throttle:billing-webhooks'],
        /*
         * Turn a group off to register your own routes for it. Keep the same
         * route names: a checkout is refused when a route it needs is missing.
         */
        'register' => ['admin' => true, 'pay' => true, 'webhooks' => true],
    ],

    'online' => [
        /* Seconds before a call to a payment provider gives up. */
        'http_timeout' => 30,
        /* billing:reconcile-payments re-checks pending payments older than this. */
        'verify_after_minutes' => 15,
        /* ...and fails those still unpaid after this long. */
        'abandon_after_minutes' => 24 * 60,
    ],

    'pay_links' => [
        /* Default lifetime of a self-service pay link. */
        'expires_after_days' => 7,
        /* Requests per minute per IP for the pay and return pages. */
        'rate_limit' => 30,
        /* Checkouts started per hour from one pay link, from any IP. A payer retrying needs a few. */
        'checkouts_per_link_per_hour' => 20,
    ],

    'webhooks' => [
        /* Requests per minute per IP. */
        'rate_limit' => 120,
    ],

    /*
    | A receipt is issued for every confirmed payment above zero. Ask your
    | accountant about the number format before the first real one.
    */
    'receipts' => [
        /* {seq} is required ({seq:6} = six digits). With {year}, numbers restart each year. */
        'number_format' => 'RCT-{year}-{seq:6}',
        /* What is printed on it, copied when the receipt is issued. The name defaults to the app's. */
        'seller' => [
            'name' => null,
            'address' => null,
            'tax_number' => null,
            /* Full path of a PNG, JPEG, GIF or WebP file, at most 1 MB. */
            'logo' => null,
        ],
        /* How long the payer's link works, counted from the day the receipt was issued. */
        'link_days' => 30,
        /* Email the payer a link when a payment is confirmed. */
        'notify_payer' => false,
        /* Makes the PDF. The default needs dompdf/dompdf; without it, or with null, receipts are pages only. */
        'renderer' => DompdfReceiptRenderer::class,
    ],

    /*
    | Run the package migrations automatically. Set false and publish them
    | (tag billing-migrations) to customise.
    */
    'run_migrations' => true,

    /*
    | Default answer for the billing.* Gate abilities (view, record, confirm,
    | void, manage) when the app doesn't define them itself: true = any
    | signed-in user. Define the abilities in your AuthServiceProvider /
    | AppServiceProvider to tie them to your own roles.
    */
    'authorize_by_default' => true,

    /*
    | billing.refund sends money back through a provider, so it is denied
    | unless your app defines the ability (recommended) or you set this.
    */
    'authorize_refunds_by_default' => false,

];
