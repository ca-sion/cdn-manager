@php
    use App\Filament\Resources\InvoiceResource;
@endphp
<div class="my-1 space-y-1">
    @foreach ($record->currentInvoices as $invoice)
        @php
            $color = $invoice->status?->getColor() ?? 'gray';
            $label = $invoice->status?->getLabel() ?? '—';
        @endphp
        <div class="flex items-center gap-1.5">
            <a href="{{ $invoice->link }}" target="_blank" title="Voir le PDF">
                <x-heroicon-o-document class="inline h-3.5 text-gray-500 hover:text-primary-600" />
            </a>
            <a href="{{ InvoiceResource::getUrl('edit', ['record' => $invoice->id]) }}" target="_blank" title="Éditer la facture {{ $invoice->number }}">
                <x-heroicon-o-pencil-square class="inline h-3.5 text-gray-500 hover:text-primary-600" />
            </a>
            <span class="text-xs font-mono text-gray-600 dark:text-gray-300">{{ $invoice->number }}</span>
            <span style="--c-50:var(--{{ $color }}-50);--c-400:var(--{{ $color }}-400);--c-600:var(--{{ $color }}-600);" class="inline-flex fi-badge items-center justify-center gap-x-1 rounded-md text-xs font-medium ring-1 ring-inset px-2 min-w-[theme(spacing.6)] py-0.5 fi-color-custom bg-custom-50 text-custom-600 ring-custom-600/10 dark:bg-custom-400/10 dark:text-custom-400 dark:ring-custom-400/30 fi-color-{{ $color }}">
                {{ $label }}
            </span>
            @if ($invoice->paid_on)
                <x-heroicon-o-check-circle class="inline h-4 text-success-600" title="Payée le {{ $invoice->paid_on }}" />
            @endif
        </div>
    @endforeach
</div>
