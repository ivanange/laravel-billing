<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Ivanange\Billing\Data\CheckoutRequest;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Gateways\Providers\HubtelProvider;
use Ivanange\Billing\Gateways\Providers\PaystackProvider;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\OnlineCheckout;
use Ivanange\Billing\Services\PayLinks;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Ivanange\Billing\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class RouteSwitchesTest extends TestCase
{
    use OnlineHelpers;

    protected function withoutWebhooks($app): void
    {
        $app['config']->set('billing.routes.register.webhooks', false);
    }

    protected function withoutPay($app): void
    {
        $app['config']->set('billing.routes.register.pay', false);
    }

    protected function withoutAdmin($app): void
    {
        $app['config']->set('billing.routes.register.admin', false);
    }

    /** A config file published before the switches existed. */
    protected function withoutSwitches($app): void
    {
        $app['config']->set('billing.routes', ['prefix' => 'billing']);
    }

    private function start(GatewayInstance $gateway, string $method): void
    {
        $price = $this->monthlyPrice();
        app(OnlineCheckout::class)->start(new CheckoutRequest($this->member(), $price->plan, $price, $gateway, $method, 'ama@example.test'));
    }

    private function assertRefusedBeforePayment(string $route, GatewayInstance $gateway, string $method): void
    {
        Http::fake();

        try {
            $this->start($gateway, $method);
            $this->fail('The checkout started without its route.');
        } catch (BillingException $e) {
            $this->assertStringContainsString($route, $e->getMessage());
        }

        $this->assertSame(0, Payment::query()->count());
        Http::assertNothingSent();
    }

    #[DefineEnvironment('withoutSwitches')]
    public function test_every_group_is_on_by_default(): void
    {
        foreach (['billing.payments.proof', 'billing.pay.show', 'billing.pay.start', 'billing.pay.return', 'billing.webhooks'] as $name) {
            $this->assertTrue(Route::has($name), $name);
        }
    }

    #[DefineEnvironment('withoutWebhooks')]
    public function test_without_webhooks_the_url_is_404_and_pay_links_still_work(): void
    {
        $gateway = $this->paystack();
        $price = $this->monthlyPrice();

        $this->postJson("/billing/webhooks/{$gateway->id}", [])->assertNotFound();
        $this->get(app(PayLinks::class)->make($this->member(), $price->plan, $price))->assertOk();
        $this->startCheckout(gateway: $gateway, price: $price);
        $this->assertSame(1, Payment::query()->count());
    }

    #[DefineEnvironment('withoutWebhooks')]
    public function test_hubtel_needs_the_webhook_route(): void
    {
        $this->assertRefusedBeforePayment('billing.webhooks', $this->hubtel(), HubtelProvider::CHECKOUT);
    }

    #[DefineEnvironment('withoutPay')]
    public function test_a_checkout_without_a_return_page_creates_no_payment(): void
    {
        $this->assertRefusedBeforePayment('billing.pay.return', $this->paystack(), PaystackProvider::MOBILE_MONEY);
    }

    #[DefineEnvironment('withoutPay')]
    public function test_a_pay_link_without_its_page_is_refused(): void
    {
        $price = $this->monthlyPrice();

        $this->expectException(BillingException::class);
        $this->expectExceptionMessage('billing.pay.show');
        app(PayLinks::class)->make($this->member(), $price->plan, $price);
    }

    #[DefineEnvironment('withoutPay')]
    public function test_an_apps_own_return_page_is_used(): void
    {
        Route::get('thanks/{reference}', fn () => 'ok')->name('billing.pay.return');
        Route::getRoutes()->refreshNameLookups();

        $payment = $this->startCheckout();

        Http::assertSent(fn ($request): bool => str_ends_with((string) $request['callback_url'], '/thanks/'.$payment->reference));
    }

    #[DefineEnvironment('withoutAdmin')]
    public function test_without_admin_only_the_proof_route_goes(): void
    {
        $this->assertFalse(Route::has('billing.payments.proof'));
        $this->assertTrue(Route::has('billing.pay.show'));
        $this->assertTrue(Route::has('billing.webhooks'));
    }
}
