@php
    use Carbon\CarbonImmutable;
    use Ivanange\Billing\Enums\PaymentStatus;
    use Ivanange\Billing\Support\Money;

    $receipt = $payment->receipt ?? [];
    $seller = $receipt['seller'] ?? [];
    $money = fn (int $amount): string => Money::format($amount, $payment->currency);
    $day = fn (?string $date): string => $date === null ? '' : CarbonImmutable::parse($date)->isoFormat('LL');
    $notice = match ($payment->status) {
        PaymentStatus::Refunded => __('billing::billing.receipt.refunded', ['date' => $payment->refunded_at?->isoFormat('LL')]),
        PaymentStatus::Void => __('billing::billing.receipt.void'),
        PaymentStatus::Refunding => $payment->status->label(),
        default => null,
    };
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('billing::billing.receipt.title') }} {{ $payment->receipt_number }}</title>
    <style>
        body { margin: 0; font: 14px/1.5 "DejaVu Sans", system-ui, sans-serif; color: #1f2937; background: #fff; }
        main { max-width: 44rem; margin: 0 auto; padding: 1.5rem 1rem; }
        h1 { font-size: 1.4rem; margin: 0; }
        p { margin: .15rem 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 1.25rem; }
        td, th { text-align: left; vertical-align: top; padding: .5rem .25rem; }
        .lines th, .lines td { border-bottom: 1px solid #e5e7eb; }
        .number { text-align: right; white-space: nowrap; }
        .muted { color: #6b7280; }
        .total td { font-weight: bold; font-size: 1.1rem; border-bottom: 0; }
        .address { white-space: pre-line; }
        .notice { border: 2px solid #b91c1c; color: #b91c1c; font-weight: bold; padding: .5rem .75rem; margin-top: 1rem; }
        .logo { max-height: 64px; max-width: 220px; }
        .button { display: inline-block; margin-top: 1.5rem; padding: .6rem 1rem; background: #059669; color: #fff; text-decoration: none; border-radius: .5rem; }
        @media print { .button { display: none; } }
    </style>
</head>
<body>
<main>
    <table style="margin-top:0">
        <tr>
            <td>
                @if ($logo)<img class="logo" src="{{ $logo }}" alt="">@endif
                <p><strong>{{ $seller['name'] ?? '' }}</strong></p>
                @if ($seller['address'] ?? null)<p class="address">{{ $seller['address'] }}</p>@endif
                @if ($seller['tax_number'] ?? null)<p>{{ __('billing::billing.receipt.tax_number', ['number' => $seller['tax_number']]) }}</p>@endif
            </td>
            <td class="number">
                <h1>{{ __('billing::billing.receipt.title') }}</h1>
                <p>{{ $payment->receipt_number }}</p>
                <p class="muted">{{ __('billing::billing.receipt.issued', ['date' => $payment->receipt_issued_at->isoFormat('LL')]) }}</p>
            </td>
        </tr>
    </table>

    @if ($notice)<p class="notice">{{ $notice }}</p>@endif

    <table>
        @if ($receipt['payer'] ?? null)
            <tr><td class="muted">{{ __('billing::billing.receipt.payer') }}</td><td>{{ $receipt['payer'] }}</td></tr>
        @endif
        <tr><td class="muted">{{ __('billing::billing.receipt.paid_on') }}</td><td>{{ $payment->paid_on->isoFormat('LL') }}</td></tr>
        <tr><td class="muted">{{ __('billing::billing.receipt.method') }}</td><td>{{ $payment->methodLabel() }}</td></tr>
        @if ($payment->reference)
            <tr><td class="muted">{{ __('billing::billing.receipt.reference') }}</td><td>{{ $payment->reference }}</td></tr>
        @endif
    </table>

    <table class="lines">
        <thead>
            <tr><th>{{ __('billing::billing.receipt.for') }}</th><th class="number">{{ __('billing::billing.receipt.amount') }}</th></tr>
        </thead>
        <tbody>
            @foreach ($receipt['lines'] ?? [] as $line)
                <tr>
                    <td>
                        {{ implode(' – ', array_filter([$line['plan'], $line['label']])) ?: __('billing::billing.receipt.payment') }}
                        @if ($line['name'])<br>{{ $line['name'] }}@endif
                        @if ($line['starts_on'])<br><span class="muted">{{ __('billing::billing.receipt.dates', ['start' => $day($line['starts_on']), 'end' => $day($line['ends_on'])]) }}</span>@endif
                    </td>
                    <td class="number">{{ $money($line['amount']) }}</td>
                </tr>
            @endforeach
            <tr class="total"><td>{{ __('billing::billing.receipt.total') }}</td><td class="number">{{ $payment->formattedAmount() }}</td></tr>
        </tbody>
    </table>

    @if ($pdfUrl)<a class="button" href="{{ $pdfUrl }}">{{ __('billing::billing.receipt.download') }}</a>@endif
</main>
</body>
</html>
