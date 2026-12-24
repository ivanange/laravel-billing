@extends('billing::pay.layout')

@section('title', __('billing::billing.pay.result_title'))

@section('content')
    @php($status = $payment->status)
    <div class="card">
        <h1 class="status-{{ $status->value }}">
            @switch($status)
                @case(\Ivanange\Billing\Enums\PaymentStatus::Confirmed) {{ __('billing::billing.pay.result.confirmed') }} @break
                @case(\Ivanange\Billing\Enums\PaymentStatus::Failed) {{ __('billing::billing.pay.result.failed') }} @break
                @case(\Ivanange\Billing\Enums\PaymentStatus::AmountToCheck) {{ __('billing::billing.pay.result.amount_to_check') }} @break
                @case(\Ivanange\Billing\Enums\PaymentStatus::Pending) {{ __('billing::billing.pay.result.pending') }} @break
                @default {{ $status->label() }}
            @endswitch
        </h1>
        @unless ($status === \Ivanange\Billing\Enums\PaymentStatus::AmountToCheck)
            <p class="amount">{{ $payment->formattedAmount() }}</p>
        @endunless
        <p class="muted">{{ __('billing::billing.pay.reference', ['reference' => $payment->reference]) }}</p>
        @if (! $checked)
            <p class="muted">{{ __('billing::billing.pay.result.unchecked') }}</p>
        @endif
        @if ($status === \Ivanange\Billing\Enums\PaymentStatus::Pending)
            <p class="muted">{{ __('billing::billing.pay.result.pending_help') }}</p>
        @endif
        @if ($receiptUrl)
            <p><a href="{{ $receiptUrl }}">{{ __('billing::billing.receipt.open') }}</a></p>
        @endif
    </div>
@endsection
