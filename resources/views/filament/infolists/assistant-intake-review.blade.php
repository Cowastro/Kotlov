<div class="space-y-3" style="min-width:0;max-width:100%;overflow-wrap:anywhere">
    <p class="font-semibold">Разбор нового письма №{{ $review['message_id'] }} · {{ $review['checked_at'] }}</p>
    <p>{{ $review['question'] }}</p>
    @foreach($review['existing_orders'] as $order)
        <p><a class="underline" href="{{ url($order['url']) }}">Заказ {{ $order['number'] }}</a> — {{ $order['note'] }}</p>
    @endforeach
    <details>
        <summary>На чём основан вывод</summary>
        @foreach($review['evidence'] as $fact)
            <p class="font-medium">{{ $fact['source'] }}</p>
            <p style="white-space:pre-wrap">{{ $fact['text'] }}</p>
        @endforeach
    </details>
    <p>Проверка 1С: {{ $review['onec']['state'] }}. Сохранённый срез неполный: отсутствие строки не доказывает отсутствие заказа или счёта.</p>
    @foreach(($review['onec']['rows'] ?? []) as $document)
        <p>Документ 1С {{ $document['number'] }} от {{ $document['date'] }} · источник {{ $document['source'] }} · {{ $document['checked_at'] }}. Сверьте строки и количество.</p>
    @endforeach
    @if($review['recommended'])
        <p class="font-semibold">Рекомендуемый источник — {{ $review['recommended']['supplier'] }}</p>
        <p>По свежим данным поставщика; фактическая отгрузка и резерв не подтверждены.</p>
    @endif
    @foreach($review['offers'] as $offer)
        <p><a class="underline" href="{{ url($offer['url']) }}">{{ $offer['supplier'] }}</a> · {{ $offer['article'] }} ·
            {{ $offer['quantity'] === null ? 'Количество не подтверждено' : $offer['quantity'].' шт.' }} ·
            {{ $offer['fresh'] ? 'Свежие данные' : 'Устаревшие данные' }} · {{ $offer['source'] }} · {{ $offer['at'] }}
        </p>
    @endforeach
    @if($review['external']['status'] !== 'not_requested')
        <p class="font-semibold">Из интернета — не проверен</p>
        <p>{{ match($review['external']['status']) { 'unavailable' => 'Публичный поиск недоступен.', 'not_found' => 'Подходящие страницы не найдены.', default => 'Наличие, цена и оптовые условия не подтверждены.' } }}</p>
        @foreach($review['external']['results'] as $row)
            <p><a class="underline" rel="noopener noreferrer" target="_blank" href="{{ $row['url'] }}">{{ $row['title'] }}</a> · {{ $row['confirmed'] }} · {{ $review['external']['checked_at'] }}</p>
        @endforeach
    @endif
    <p>Только внутренний черновик. Менеджер проверяет модель, наличие, срок и текст. Заказ, счёт, резерв и отправка не создаются.</p>
</div>
