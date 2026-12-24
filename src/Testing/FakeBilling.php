<?php

declare(strict_types=1);

namespace Ivanange\Billing\Testing;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Data\PaymentIntent;
use Ivanange\Billing\Data\StartedCharge;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Exceptions\GatewayError;
use Ivanange\Billing\Gateways\GatewayActivation;
use Ivanange\Billing\Gateways\ProviderRegistry;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use LogicException;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;

/**
 * What Billing::fake() returns. The outcome chosen applies to every charge
 * that is not paid yet, when the package next asks about it or receives a
 * webhook. The customer is sent straight back to the package's result page.
 */
final class FakeBilling
{
    /** @var array<string, array{external_id: string, amount: int, currency: string, paid: bool, refunded: int}> */
    private array $charges = [];

    private ChargeStatus $outcome = ChargeStatus::Succeeded;

    private ?string $message = null;

    private ?int $reportedAmount = null;

    private ?string $reportedCurrency = null;

    private bool $refusesRefunds = false;

    private function __construct(private readonly GatewayInstance $gateway) {}

    /** Use Billing::fake(). */
    public static function install(): self
    {
        app(ProviderRegistry::class)->register(FakeOnlineProvider::class);

        $gateway = Billing::query('gateway_instance')->create([
            'name' => 'Fake gateway',
            'provider' => FakeOnlineProvider::key(),
            'credentials' => ['webhook_secret' => 'fake_webhook_secret'],
            'settings' => [],
            'enabled_methods' => [FakeOnlineProvider::CARD],
        ]);
        app(GatewayActivation::class)->activate($gateway);

        return app()->instance(self::class, new self($gateway));
    }

    /** The gateway customers pay through. It takes any currency. */
    public function gateway(): GatewayInstance
    {
        return $this->gateway;
    }

    /** What to post as "choice" to a pay link. */
    public function choice(): string
    {
        return $this->gateway->getKey().':'.FakeOnlineProvider::CARD;
    }

    public function succeeds(): self
    {
        return $this->decide(ChargeStatus::Succeeded);
    }

    public function declines(string $message = 'Card declined.'): self
    {
        return $this->decide(ChargeStatus::Failed, $message);
    }

    /** The customer has not finished, or the provider does not know yet. */
    public function staysPending(): self
    {
        return $this->decide(ChargeStatus::Pending);
    }

    /** The customer pays, but the provider reports this amount (minor units). */
    public function reports(int $amount, ?string $currency = null): self
    {
        $this->decide(ChargeStatus::Succeeded);
        $this->reportedAmount = $amount;
        $this->reportedCurrency = $currency;

        return $this;
    }

    /** The provider refuses every refund, until failsRefund(false). */
    public function failsRefund(bool $fails = true): self
    {
        $this->refusesRefunds = $fails;

        return $this;
    }

    /** A signed webhook with the outcome chosen now. Pass it to send(), later or twice if you like. */
    public function webhook(Payment $payment): Request
    {
        return FakeOnlineProvider::webhook($this->gateway, $this->result((string) $payment->reference));
    }

    /** Deliver a webhook through the application's real route. */
    public function send(Request $webhook): Response
    {
        return app(Kernel::class)->handle(clone $webhook);
    }

    /** @param  int  $amount  minor units */
    public function assertCharged(int $amount, string $currency): self
    {
        Assert::assertContains([$amount, strtoupper($currency)], $this->paid(), "No customer was charged {$amount} {$currency}. ".$this->summary());

        return $this;
    }

    public function assertNothingCharged(): self
    {
        Assert::assertSame([], $this->paid(), 'A customer was charged. '.$this->summary());

        return $this;
    }

    /** @param  int|null  $amount  minor units; null = the whole payment */
    public function assertRefunded(Payment $payment, ?int $amount = null): self
    {
        $charge = $this->charges[(string) $payment->reference] ?? null;
        Assert::assertNotNull($charge, 'This payment was not started through the fake gateway.');
        Assert::assertGreaterThan(0, $charge['refunded'], 'This payment was not refunded.');
        Assert::assertSame($amount ?? $charge['amount'], $charge['refunded'], 'Another amount was refunded.');

        return $this;
    }

    /** @internal Called by the provider. */
    public function start(PaymentIntent $intent): StartedCharge
    {
        $this->charges[$intent->reference] ??= [
            'external_id' => 'fake_'.(count($this->charges) + 1),
            'amount' => $intent->amount,
            'currency' => strtoupper($intent->currency),
            'paid' => false,
            'refunded' => 0,
        ];

        return new StartedCharge($intent->returnUrl, $intent->reference, $this->charges[$intent->reference]['external_id']);
    }

    /** @internal Called by the provider. */
    public function result(string $reference): ChargeResult
    {
        $charge = $this->charges[$reference] ?? throw new LogicException("The fake gateway has no charge [{$reference}].");

        if (! $charge['paid'] && $this->outcome === ChargeStatus::Succeeded) {
            $charge['paid'] = true;
            $charge['amount'] = $this->reportedAmount ?? $charge['amount'];
            $charge['currency'] = strtoupper($this->reportedCurrency ?? $charge['currency']);
            $this->charges[$reference] = $charge;
        }

        return new ChargeResult(
            status: $charge['paid'] ? ChargeStatus::Succeeded : $this->outcome,
            reference: $reference,
            amount: $charge['amount'],
            currency: $charge['currency'],
            externalId: $charge['external_id'],
            message: $charge['paid'] ? null : $this->message,
        );
    }

    /** @internal Called by the provider. */
    public function refund(Payment $payment, ?int $amount): ChargeResult
    {
        $reference = (string) $payment->reference;
        $charge = $this->charges[$reference] ?? throw new LogicException("The fake gateway has no charge [{$reference}].");
        $left = $charge['paid'] ? $charge['amount'] - $charge['refunded'] : 0;
        $amount ??= $left;

        if ($this->refusesRefunds || $amount <= 0 || $amount > $left) {
            throw GatewayError::from('The provider refused the refund.');
        }

        $this->charges[$reference]['refunded'] += $amount;

        return new ChargeResult(ChargeStatus::Succeeded, $reference, $amount, $charge['currency'], $charge['external_id']);
    }

    private function decide(ChargeStatus $outcome, ?string $message = null): self
    {
        $this->outcome = $outcome;
        $this->message = $message;
        $this->reportedAmount = null;
        $this->reportedCurrency = null;

        return $this;
    }

    /** @return list<array{int, string}> */
    private function paid(): array
    {
        return array_values(array_map(
            fn (array $charge): array => [$charge['amount'], $charge['currency']],
            array_filter($this->charges, fn (array $charge): bool => $charge['paid']),
        ));
    }

    private function summary(): string
    {
        $paid = array_map(fn (array $charge): string => implode(' ', $charge), $this->paid());

        return sprintf('Charged: %s. Checkouts started: %d.', $paid === [] ? 'nothing' : implode(', ', $paid), count($this->charges));
    }
}
