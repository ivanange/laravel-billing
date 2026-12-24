<div x-data="{ copied: false }" style="display:grid;gap:1rem">
    <div style="display:flex;gap:.75rem;flex-wrap:wrap">
        <x-filament::button tag="a" :href="$open" target="_blank" rel="noopener">{{ __('billing::billing.receipt.open') }}</x-filament::button>
        @if ($pdf)
            <x-filament::button tag="a" color="gray" :href="$pdf" target="_blank" rel="noopener">{{ __('billing::billing.receipt.download') }}</x-filament::button>
        @endif
        <x-filament::button color="gray" x-on:click="navigator.clipboard?.writeText($refs.link.value).then(() => copied = true)">
            <span x-show="! copied">{{ __('billing::billing.receipt.copy') }}</span>
            <span x-show="copied" x-cloak>{{ __('billing::billing.receipt.copied') }}</span>
        </x-filament::button>
    </div>
    <x-filament::input.wrapper>
        <x-filament::input type="text" readonly x-ref="link" :value="$payer" x-on:focus="$el.select()" :aria-label="__('billing::billing.receipt.copy')" />
    </x-filament::input.wrapper>
    <p style="font-size:.875rem;opacity:.7">{{ __('billing::billing.receipt.payer_help', ['date' => $until]) }}</p>
</div>
