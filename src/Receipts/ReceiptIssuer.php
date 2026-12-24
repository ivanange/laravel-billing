<?php

declare(strict_types=1);

namespace Ivanange\Billing\Receipts;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\DeadlockException;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Contracts\Billable;
use Ivanange\Billing\Models\CoveragePeriod;
use Ivanange\Billing\Models\Payment;
use Throwable;

/**
 * Gives a confirmed payment its receipt. What it says is stored, so renaming
 * a plan or ending cover early does not rewrite a receipt the payer has.
 */
class ReceiptIssuer
{
    public function __construct(private readonly ReceiptNumberer $numbers) {}

    /**
     * Inside the transaction that confirms the payment, as its last step: the
     * series stays locked until that transaction ends.
     */
    public function issue(Payment $payment): void
    {
        // Free cover: no money was received.
        if ($payment->receipt_number !== null || $payment->amount <= 0) {
            return;
        }

        $confirmedAt = $payment->confirmed_at ?? $payment->created_at ?? now();
        $payment->forceFill([
            'receipt' => $this->contents($payment),
            'receipt_number' => $this->numbers->next($payment->getConnection(), (int) $confirmedAt->format('Y')),
            'receipt_issued_at' => CarbonImmutable::now(),
        ])->save();
    }

    /**
     * Whatever was deleted since is left out: a missing record never makes a
     * confirmation fail.
     *
     * @return array{seller: array<string, string|null>, payer: string|null, lines: list<array<string, mixed>>}
     */
    private function contents(Payment $payment): array
    {
        return [
            'seller' => [
                'name' => self::text(config('billing.receipts.seller.name')) ?? self::text(config('app.name')),
                'address' => self::text(config('billing.receipts.seller.address')),
                'tax_number' => self::text(config('billing.receipts.seller.tax_number')),
            ],
            'payer' => $this->name($payment, fn () => $payment->payer()->getResults()),
            'lines' => $this->lines($payment),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function lines(Payment $payment): array
    {
        $periods = $payment->coveragePeriods()->with('subscription.plan')->orderBy('starts_on')->orderBy('tally_coverage_periods.id')->get();

        if ($periods->isEmpty()) {
            $checkout = (array) data_get($payment->meta, 'checkout', []);
            $plan = isset($checkout['plan_id']) ? Billing::query('plan')->withTrashed()->find($checkout['plan_id']) : null;

            return [[
                'name' => null,
                'plan' => $plan?->name,
                'label' => self::text($checkout['price_label'] ?? null),
                'starts_on' => null,
                'ends_on' => null,
                'amount' => $payment->amount,
            ]];
        }

        return array_values($periods->map(fn (CoveragePeriod $period): array => [
            'name' => $this->name($payment, fn () => $period->billable()->getResults()),
            'plan' => $period->subscription?->plan?->name,
            'label' => self::text($period->label),
            'starts_on' => $period->starts_on->toDateString(),
            // What was paid for, even if the cover was ended early since.
            'ends_on' => ($period->original_ends_on ?? $period->ends_on)->toDateString(),
            'amount' => (int) $period->getRelationValue('pivot')->getAttribute('amount'),
        ])->all());
    }

    /**
     * The app may have removed the row, or even the model or its table. The
     * inner transaction keeps a failed query from ending the outer one on
     * PostgreSQL. After a deadlock the outer one is gone, so that is not hidden.
     */
    private function name(Payment $payment, Closure $find): ?string
    {
        try {
            return $payment->getConnection()->transaction(function () use ($find): ?string {
                $model = $find();

                return $model instanceof Billable ? self::text($model->billingName()) : null;
            });
        } catch (DeadlockException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
