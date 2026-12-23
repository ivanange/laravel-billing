<?php

declare(strict_types=1);

namespace Ivanange\Billing\Http;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Support\ModelKey;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Proof of payment files live on a private disk and are only served here,
 * behind the billing.view ability.
 */
class ProofController
{
    public function __invoke(string $payment): StreamedResponse
    {
        // Route binding would use the package's model, not the app's.
        $class = Billing::model('payment');
        $model = new $class;
        // An app may put another column in its URLs; only a key is checked here.
        abort_if($model->getRouteKeyName() === $model->getKeyName() && ModelKey::parse($model, $payment) === null, 404);
        $payment = $model->resolveRouteBinding($payment);
        abort_unless($payment instanceof Payment, 404);

        Gate::authorize('billing.view', $payment);

        $disk = Storage::disk((string) config('billing.proofs.disk', 'local'));
        abort_unless($payment->proof_path !== null && $disk->exists($payment->proof_path), 404);

        return $disk->download($payment->proof_path);
    }
}
