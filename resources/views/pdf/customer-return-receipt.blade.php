<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><style>
@page { margin: 34px 38px; } body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; line-height: 1.45; color: #202020; }
h1 { font-size: 17px; margin: 20px 0 4px; } h2 { font-size: 12px; margin: 18px 0 7px; }
p { margin: 5px 0; } .muted { color: #666; } table { width: 100%; border-collapse: collapse; }
th, td { padding: 8px; border: 1px solid #bbb; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
th { background: #f3f3f3; } .amount { padding: 12px; border: 1px solid #333; font-size: 13px; margin: 15px 0; }
.pre { white-space: pre-wrap; overflow-wrap: anywhere; } .sign { margin-top: 30px; } tr { page-break-inside: avoid; }
</style></head><body>
<strong>KOTLOV.BY</strong>
<p>{{ $seller['name'] }} · УНП {{ $seller['unp'] }}</p><p>{{ $seller['address'] }}</p>
<h1>Акт приёма возвращённого товара</h1>
<p><strong>№ ВТ-{{ $return->id }} · Заказ {{ $order->number }}</strong></p>
<p>Заявка на возврат от {{ $return->created_at->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i') }}. Покупатель: {{ $order->customer_name }}.</p>
<p>Товар принят: {{ $receivedAt?->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i') ?? 'Дата не указана в прежней записи' }} · {{ $receivedBy ?? 'Сотрудник не указан в прежней записи' }}.</p>
<p><strong>Трек доставки покупателю (Европочта):</strong> {{ $order->evropochta_tracking_number ?: 'Не указан в заказе' }}.</p>
<p><strong>Трек возврата в магазин (Европочта):</strong> {{ $return->tracking_number ?: 'Не указан в заявке' }}.</p>
<h2>Принятые товары</h2>
<table><thead><tr><th>Товар</th><th style="width: 70px">Количество</th></tr></thead><tbody>
@foreach ($return->items as $item)<tr><td>{{ $item['name'] }}</td><td>{{ $item['quantity'] }} шт.</td></tr>@endforeach
</tbody></table>
<h2>Основание обращения покупателя</h2><p class="pre">{{ $return->reason }}</p>
<h2>Результат осмотра</h2><p class="pre">{{ $notes }}</p>
<div class="amount">Согласованная сумма к возврату: <strong>{{ number_format($amount, 2, ',', ' ') }} BYN</strong></div>
<p>Сумма относится к перечисленным выше товарам и согласованным расходам по возврату. Основание и состав суммы проверены сотрудником при оформлении акта.</p>
<p>Акт фиксирует приём товара магазином и согласованную сумму. Он не подтверждает перечисление денег покупателю. Выплата подтверждается отдельным платёжным документом.</p>
<p>Способ и реквизиты выплаты бухгалтерия сверяет с исходной оплатой и согласованием с покупателем.</p>
<h2>Оформление</h2>
<p>Акт составил: {{ $createdBy }} · {{ $createdAt->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i') }} (Минск).</p>
<p class="muted">Внутренняя запись CRM. Подпись покупателя в электронной форме не получена. При бумажном оформлении подписи проставляются лично.</p>
<p class="sign">Товар принял: _______________________ / _______________________</p>
<p class="sign">Товар передал (при личной передаче): _______________________ / _______________________</p>
</body></html>
