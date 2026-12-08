@php($p = $draft->payload)
<div class="space-y-3">
@if($draft->kind === 'invoice')
    <strong>Черновик счёта — на проверку</strong>
    <table class="w-full text-left">
        <thead><tr><th>Товар</th><th>Количество</th><th>Цена</th></tr></thead>
        <tbody>@foreach($p['lines'] as $line)
            <tr><td>{{ $line['name'] }} · {{ $line['sku'] }}</td><td>{{ $line['quantity'] }} {{ $line['unit'] ?? '' }}</td><td>{{ number_format($line['unit_price'], 2, ',', ' ') }} BYN</td></tr>
        @endforeach</tbody>
    </table>
    <p>Товары: {{ number_format($p['total'], 2, ',', ' ') }} BYN</p>
    <p>До выпуска проверьте: {{ implode('; ', $p['required_review']) }}.</p>
@else
    <p><strong>Кому:</strong> {{ $p['recipient'] }}</p>
    <p><strong>Тема:</strong> {{ $p['subject'] }}</p>
    <p class="whitespace-pre-wrap">{{ $p['body'] }}</p>
@endif
<p>Ничего не отправлено. Отправка и выпуск счёта выполняются отдельными действиями после проверки.</p>
</div>
