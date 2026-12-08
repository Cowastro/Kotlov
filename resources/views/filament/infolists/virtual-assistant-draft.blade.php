@php($p = $draft->payload)
<div class="crm-assistant-preview">
@if($draft->kind === 'invoice')
    <strong>Черновик счёта — на проверку</strong>
    <div class="crm-assistant-preview__table"><table>
        <thead><tr><th>Товар</th><th>Количество</th><th>Цена</th></tr></thead>
        <tbody>@foreach($p['lines'] as $line)
            <tr><td>{{ $line['name'] }} · {{ $line['sku'] }}</td><td>{{ $line['quantity'] }} {{ $line['unit'] ?? '' }}</td><td>{{ number_format($line['unit_price'], 2, ',', ' ') }} BYN</td></tr>
        @endforeach</tbody>
    </table></div>
    <p>Товары: {{ number_format($p['total'], 2, ',', ' ') }} BYN</p>
    <p>До выпуска проверьте: {{ implode('; ', $p['required_review']) }}.</p>
@else
    @if(($p['mode'] ?? null) === 'description_only')
        <strong>Внутренний запрос по описанию — на проверку</strong>
        <p>Артикул, поставщик, цена и наличие не подтверждены. Реквизиты покупателя и вложения не передаются.</p>
    @endif
    <p><strong>Кому:</strong> {{ $p['recipient'] ?: 'Не выбран — подтвердите поставщика и получателя' }}</p>
    <p><strong>Тема:</strong> {{ $p['subject'] }}</p>
    <div class="crm-assistant-preview__body" tabindex="0" role="region" aria-label="Текст черновика">{{ str_replace('•', "\n•", $p['body']) }}</div>
@endif
<p>Ничего не отправлено. Отправка и выпуск счёта выполняются отдельными действиями после проверки.</p>
</div>
