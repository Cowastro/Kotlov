<div class="space-y-3">
    <p>{{ $ref->description }} · {{ $ref->code }} · Срез {{ $ref->synced_at->timezone('Europe/Minsk')->format('d.m.Y H:i') }} (Минск)</p>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr><th class="p-2 text-left">Товар 1С</th><th class="p-2">Количество, шт.</th><th class="p-2">Цена с НДС, BYN</th><th class="p-2">Сумма, BYN</th></tr></thead>
            <tbody>@foreach ($preview['lines'] as $line)
                <tr><td class="p-2">{{ $line['product_name'] }}</td><td class="p-2 text-center">{{ $line['quantity'] }}</td><td class="p-2 text-center">{{ number_format($line['price'], 2, ',', ' ') }}</td><td class="p-2 text-center">{{ number_format($line['total'], 2, ',', ' ') }}</td></tr>
            @endforeach</tbody>
        </table>
    </div>
    <p class="font-semibold">Итого товаров: {{ number_format($preview['total'], 2, ',', ' ') }} BYN. Тариф Европочты ещё не рассчитан.</p>
    <p>Комментарий 1С — источник данных клиента:</p>
    <p class="whitespace-pre-wrap break-words">{{ $preview['comment'] ?: 'Нет комментария. Заполните данные клиента ниже.' }}</p>
    @if (count($preview['phones']) > 1)
        <p>В комментарии несколько телефонов: {{ implode('; ', $preview['phones']) }}. Укажите нужный номер клиента ниже.</p>
    @endif
    <p>Наличие, резерв и оплата переносом не подтверждаются. Перед оформлением Европочты проверьте оплату, получателя, отделения и упаковку.</p>
</div>
