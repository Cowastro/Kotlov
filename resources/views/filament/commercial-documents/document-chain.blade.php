@php
    use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
    use App\Services\CommercialDocuments\InvoiceAccounting;
    $accounting = app(InvoiceAccounting::class);
@endphp
<nav aria-label="Связанные документы" style="display:grid;gap:.5rem">
    @foreach($invoices as $invoice)
        @php
            $contracts = $invoice->availableContracts()
                ->whereIn('status', ['generated', 'sent', 'signed'])
                ->where(fn ($query) => $query->where('commercial_document_id', $invoice->id)
                    ->orWhereIn('id', $invoice->specifications()->select('commercial_contract_id')->getQuery()))
                ->get();
            $paid = data_get($invoice->onec_invoice_state, 'order_state.ПроцентОплаты');
        @endphp
        <div style="display:flex;align-items:center;flex-wrap:wrap;gap:.5rem .85rem;padding:.75rem 1rem;border:1px solid rgba(148,163,184,.3);border-radius:.75rem;font-size:.875rem">
            @if($quote && CommercialDocumentResource::canView($quote))
                <a style="text-decoration:underline" href="{{ CommercialDocumentResource::getUrl('view', ['record' => $quote]) }}">{{ $quote->number }}</a>
                <span aria-hidden="true">→</span>
            @endif
            <a style="text-decoration:underline;font-weight:600" href="{{ CommercialDocumentResource::getUrl('view', ['record' => $invoice]) }}">{{ $invoice->number }}</a>
            @foreach($contracts as $contract)
                @if($contract->generated_pdf_path)
                    <a href="{{ route('admin.commercial-contracts.pdf', $contract) }}" target="_blank" rel="noopener" style="text-decoration:underline">{{ $contract->number }} · PDF</a>
                @else
                    <span>{{ $contract->number }}</span>
                @endif
            @endforeach
            @if($invoice->onec_invoice_guid)
                <span style="overflow-wrap:anywhere">Заказ 1С · {{ $accounting->linkedOrderLabel($invoice) }}</span>
                <span>{{ $accounting->shipmentSummary($invoice) }}</span>
                <span>Оплата в 1С · {{ is_numeric($paid) ? $paid.'%' : 'нет данных' }}</span>
            @else
                <span>Заказ 1С · {{ $accounting->exportStatus($invoice) }}</span>
            @endif
            @if($invoice->status === 'paid')
                <span>Оплачен в CRM</span>
            @endif
            @if($getRecord()->type === 'quote' && ! $invoice->onec_invoice_guid && ! $accounting->hasExport($invoice))
                <x-filament::button tag="a" size="sm" color="gray"
                    :href="CommercialDocumentResource::getUrl('view', ['record' => $invoice])">
                    Открыть счёт для работы с 1С
                </x-filament::button>
            @endif
        </div>
    @endforeach
</nav>
