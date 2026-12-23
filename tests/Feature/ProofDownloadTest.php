<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Tests\Fixtures\Models\PlainUuidPayment;
use Ivanange\Billing\Tests\Fixtures\Models\UuidPayment;
use Ivanange\Billing\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class ProofDownloadTest extends TestCase
{
    public function test_proof_is_only_served_to_users_allowed_to_view_billing(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('billing/proofs/receipt.jpg', 'image-bytes');
        $payment = $this->record(['proofPath' => 'billing/proofs/receipt.jpg']);
        $url = route('billing.payments.proof', $payment);

        $this->getJson($url)->assertUnauthorized();

        $this->actingAs($this->user())->get($url)->assertOk()->assertDownload('receipt.jpg');

        Gate::define('billing.view', fn () => false);
        $this->actingAs($this->user('Nosy'))->get($url)->assertForbidden();
    }

    public function test_missing_proof_is_not_found(): void
    {
        Storage::fake('local');
        $payment = $this->record();

        $this->actingAs($this->user())->get(route('billing.payments.proof', $payment))->assertNotFound();
    }

    /** On PostgreSQL, comparing an integer or uuid column with such a value is an error. */
    #[TestWith(['receipt'])]
    #[TestWith(['1x'])]
    #[TestWith(['-1'])]
    #[TestWith(['99999999999999999999'])]
    #[TestWith(['01a2a518-6ee3-7391-910a-b286124761f1'])]
    public function test_an_id_that_cannot_be_a_payment_key_is_not_found(string $id): void
    {
        $this->record();

        $this->actingAs($this->user())->get(route('billing.payments.proof', $id))->assertNotFound();
    }

    /** @param class-string<Payment> $class */
    #[TestWith([UuidPayment::class])]
    #[TestWith([PlainUuidPayment::class])]
    public function test_an_apps_payment_with_uuid_keys(string $class): void
    {
        Schema::create('uuid_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('proof_path');
            $table->timestamps();
        });
        config(['billing.models.payment' => $class]);
        Storage::fake('local');
        Storage::disk('local')->put('billing/proofs/receipt.jpg', 'image-bytes');
        $payment = (new $class)->forceFill(['id' => (string) Str::uuid7(), 'proof_path' => 'billing/proofs/receipt.jpg']);
        $payment->save();
        $this->actingAs($this->user());

        $this->get(route('billing.payments.proof', $payment))->assertOk()->assertDownload('receipt.jpg');

        foreach (['receipt', '12', substr((string) $payment->getKey(), 0, -1), (string) Str::uuid7()] as $id) {
            $this->get(route('billing.payments.proof', $id))->assertNotFound();
        }
    }
}
