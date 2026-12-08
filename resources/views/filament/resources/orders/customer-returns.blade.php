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
            @if ($returnRequest->receipt_path)
                <p>Продавец по акту: {{ $returnRequest->receipt_seller['short_name'] ?? 'не указан' }} · УНП {{ $returnRequest->receipt_seller['unp'] ?? '—' }}.</p>
                <p>Акт ВТ-{{ $returnRequest->id }} сохранён {{ $returnRequest->receipt_created_at?->format('d.m.Y H:i') }}.
                    Согласовано к возврату {{ number_format((float) $returnRequest->receipt_refund_amount, 2, ',', ' ') }} BYN.</p>
                <a class="text-primary-500 underline" href="{{ route('admin.orders.returns.receipt', [$getRecord(), $returnRequest]) }}">Скачать акт приёма товара (PDF)</a>
            @elseif ($returnRequest->status === 'received')
                <p>Перед отметкой о выплате оформите акт приёма товара.</p>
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
