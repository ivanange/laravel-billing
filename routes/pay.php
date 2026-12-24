<?php

use Illuminate\Support\Facades\Route;
use Ivanange\Billing\Http\Controllers\PayLinkController;
use Ivanange\Billing\Http\Controllers\PaymentReturnController;
use Ivanange\Billing\Http\Controllers\ReceiptController;

Route::middleware(config('billing.routes.pay_middleware', ['web']))
    ->prefix(config('billing.routes.prefix', 'billing'))
    ->group(function (): void {
        Route::get('pay', [PayLinkController::class, 'show'])
            ->middleware(['signed', 'throttle:billing-pay'])
            ->name('billing.pay.show');
        // Posted to the same signed URL, so the signature also covers the POST.
        Route::post('pay', [PayLinkController::class, 'start'])
            ->middleware(['signed', 'throttle:billing-pay'])
            ->name('billing.pay.start');
        Route::get('pay/return/{reference}', PaymentReturnController::class)
            ->middleware('throttle:billing-pay')
            ->where('reference', '[A-Za-z0-9\-]{1,64}')
            ->name('billing.pay.return');
        Route::get('receipts/{payment}', [ReceiptController::class, 'show'])
            ->middleware(['signed', 'throttle:billing-pay'])
            ->where('payment', '[0-9]{1,18}')
            ->name('billing.receipts.show');
        Route::get('receipts/{payment}/pdf', [ReceiptController::class, 'pdf'])
            ->middleware(['signed', 'throttle:billing-pay'])
            ->where('payment', '[0-9]{1,18}')
            ->name('billing.receipts.pdf');
    });
