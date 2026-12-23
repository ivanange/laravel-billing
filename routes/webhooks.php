<?php

use Illuminate\Support\Facades\Route;
use Ivanange\Billing\Http\Controllers\WebhookController;

// Outside the web group: no session, no CSRF. The provider's signature is the authentication.
Route::middleware(config('billing.routes.webhook_middleware', ['throttle:billing-webhooks']))
    ->prefix(config('billing.routes.prefix', 'billing'))
    ->group(function (): void {
        Route::post('webhooks/{instance}', WebhookController::class)
            ->whereNumber('instance')
            ->name('billing.webhooks');
    });
