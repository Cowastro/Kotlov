<div style="overflow-x:auto">
    <p>Покупатель 1С: {{ $preview['buyer'] }} · Цены без НДС</p>
    <p>Продавец: {{ $preview['organization'] ?: 'Проверьте схему' }} · Договор: {{ $preview['contract'] ?: 'Не указан' }}</p>
    <p>Менеджер в 1С · {{ $preview['manager'] ?? 'Не определён' }}</p>
    <p>Получение · {{ $preview['body']['СпособДоставки'] }} {{ $preview['body']['АдресДоставки'] }} · Заказ «К обеспечению», без проведения</p>
    <table style="width:100%;border-collapse:collapse;font-size:12px">
        <thead><tr><th>Товар</th><th>Кол-во</th><th>Ед.</th><th>Цена без НДС</th><th>Без НДС</th><th>НДС</th><th>С НДС</th></tr></thead>
        <tbody>@foreach($preview['lines'] as $line)
            <tr>@foreach([$line['name'].' → '.$line['mapping'], $line['quantity'], $line['unit'], $line['net_unit_price'], $line['net_total'], $line['vat_amount'], $line['line_total']] as $value)<td style="padding:6px;border-bottom:1px solid #ccc">{{ $value }}</td>@endforeach</tr>
        @endforeach</tbody>
    </table>
    <p><strong>Без НДС {{ $preview['net_total'] }} + НДС {{ $preview['vat_total'] }} = {{ $preview['total'] }} BYN</strong></p>
</div>
