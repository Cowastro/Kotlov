<span>{{ $details }}</span><br>
@if (\App\Services\Integrations\OneCBridge\OneCSupplierOrderExport::sent($document))
    @if ($document->status === \App\Models\OneCSupplierOrder::QUEUED)
        Заказ поставщику в очереди 1С
    @else
        Заказ поставщику в 1С {{ $document->onec_order_number }} · {{ $document->onec_posted ? 'проведён' : 'ожидает проведения' }}
    @endif
@elseif ($canPrepare)
    <x-filament::link tag="button" type="button" color="info" icon="heroicon-o-document-plus"
        wire:click="mountAction('onecSupplierOrders', { supplierId: {{ $supplierId }} })">
        Заказ поставщику в 1С
    </x-filament::link>
@elseif ($active)
    Для документа 1С подтвердите заказ и исполнение всех позиций.
@endif
