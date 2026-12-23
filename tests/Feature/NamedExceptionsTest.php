<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Closure;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Exceptions\GatewayNotOffered;
use Ivanange\Billing\Exceptions\InvalidPaymentTransition;
use Ivanange\Billing\Exceptions\OverlappingCoverage;
use Ivanange\Billing\Exceptions\RefundNotSupported;
use Ivanange\Billing\Services\PaymentConfirmer;
use Ivanange\Billing\Services\PaymentRefunder;
use Ivanange\Billing\Services\PaymentVoider;
use Ivanange\Billing\Tests\TestCase;

class NamedExceptionsTest extends TestCase
{
    /** @param class-string<BillingException> $class */
    private function assertRefused(string $class, string $message, Closure $do): void
    {
        try {
            $do();
        } catch (BillingException $e) {
            $this->assertSame($class, $e::class);
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }

        $this->fail("{$class} was not thrown.");
    }

    public function test_each_error_has_its_class_and_keeps_its_message(): void
    {
        $member = $this->member();
        $plan = $this->plan();
        $gateway = $this->gateway();
        $draft = ['billables' => [$member], 'plan' => $plan, 'gateway' => $gateway];
        $payment = $this->record($draft + ['startsOn' => now()->toImmutable()]);

        $this->assertRefused(OverlappingCoverage::class, 'already has cover', fn () => $this->record($draft + ['startsOn' => now()->toImmutable()]));
        $this->assertRefused(GatewayNotOffered::class, 'not enabled', fn () => $this->record(['method' => 'nope'] + $draft));
        $this->assertRefused(RefundNotSupported::class, 'cannot refund', fn () => app(PaymentRefunder::class)->refund($payment, null));

        $staff = $this->user();
        app(PaymentVoider::class)->void($payment, 'mistake', $staff);
        $this->assertRefused(InvalidPaymentTransition::class, 'already void', fn () => app(PaymentVoider::class)->void($payment, 'again', $staff));
        $this->assertRefused(InvalidPaymentTransition::class, 'not waiting', fn () => app(PaymentConfirmer::class)->confirm($payment, $staff));
    }

    public function test_a_group_total_too_large_to_store_is_refused(): void
    {
        $this->assertRefused(BillingException::class, 'too large', fn () => $this->record([
            'billables' => [$this->member('Ama'), $this->member('Kofi')], 'amountPerBillable' => PHP_INT_MAX,
        ]));
    }
}
