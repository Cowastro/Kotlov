<div class="space-y-3">
    @foreach ($getRecord()->customerReturns()->latest('id')->get() as $returnRequest)
        <div class="space-y-1 text-sm">
            <p class="font-semibold">{{ $returnRequest->label() }} · {{ $returnRequest->created_at->format('d.m.Y H:i') }}</p>
            <p>{{ collect($returnRequest->items)->map(fn ($item) => $item['name'].' × '.$item['quantity'])->implode(', ') }}</p>
            <p>{{ $returnRequest->reason }}</p>
            @if ($returnRequest->branch_label)
                <p>Отделение сдачи · {{ $returnRequest->branch_label }}</p>
            @endif
            @if ($returnRequest->tracking_number)
                <p>Трек возврата · {{ $returnRequest->tracking_number }}. Пересылка за счёт {{ $returnRequest->shop_pays_shipping ? 'магазина' : 'покупателя' }}.</p>
                @if ($returnRequest->status === 'ready')
                    <a class="text-primary-500 underline" href="{{ route('admin.orders.returns.label', [$getRecord(), $returnRequest]) }}">Открыть этикетку возврата</a>
                @endif
            @endif
            @if ($returnRequest->refund_amount)
                <p>Возвращено {{ number_format((float) $returnRequest->refund_amount, 2, ',', ' ') }} BYN · {{ $returnRequest->closed_at->format('d.m.Y H:i') }} · документ {{ $returnRequest->refund_reference }}</p>
            @endif
            @if ($returnRequest->resolution)
                <p>{{ $returnRequest->resolution }}</p>
            @endif
        </div>
    @endforeach
</div>
