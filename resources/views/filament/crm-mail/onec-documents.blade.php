<div style="display: grid; gap: 1rem; min-width: 0; overflow-wrap: anywhere;">
    <p><strong>{{ match ($result['state']) { 'found' => 'Заказы клиента найдены в сохранённом срезе — связь с заявкой сверить', 'candidates' => 'Кандидаты по названию — связь не подтверждена', 'stale' => 'Данные устарели', 'source_denied' => 'В последнем чтении есть отказ доступа — полнота неизвестна', 'unavailable' => 'Сохранённые данные недоступны', default => 'Поиск неполный — отсутствие документа не установлено' } }}</strong></p>
    <p>{{ $result['warning'] }}</p>
    <p>Проверено в сохранённом источнике: {{ $result['source']['checked_at'] ?? 'дата неизвестна' }}. Полнота: не подтверждена. Поиск отдельных счетов: не подключён.</p>
    @foreach ($result['rows'] as $document)
        <x-filament::section compact>
            <x-slot name="heading">{{ $document['number'] }} · {{ $document['date'] }}</x-slot>
            <p>ID: {{ $document['key'] }} · {{ $document['match'] === 'name_candidate' ? 'Только кандидат по названию' : 'Совпадение по точному поисковому признаку' }}</p>
            <p>Статус документа: {{ $document['status'] ?? 'не передан' }} · Проведение: {{ $document['posted'] === null ? 'неизвестно' : ($document['posted'] ? 'проведён' : 'не проведён') }}.</p>
            <p>Менеджер: не передан в срезе. Резерв: не передан, нулевой резерв не предполагается.</p>
            <p>Источник: {{ $document['source'] }} · Время: {{ $document['checked_at'] ?? 'неизвестно' }} · {{ $document['fresh'] ? 'свежий срез (до 15 минут)' : 'актуальность не подтверждена' }}.</p>
            <p>Сверка: {{ match ($document['lines']['state']) { 'keys_quantities_match' => 'Ключи и количество совпадают', 'quantity_mismatch' => 'Количество или состав отличается', default => 'Не выполнена полностью' } }}. {{ $document['lines']['note'] }}</p>
            @foreach ($document['lines']['rows'] as $line)
                <p>{{ $line['sku'] }}: ожидается {{ $line['requested'] }}, в документе {{ $line['document_quantity'] ?? 'не найдено' }}.</p>
            @endforeach
        </x-filament::section>
    @endforeach
    @if ($result['truncated'])<p>Показана ограниченная выборка (до 50 документов). Сузьте точный запрос и диапазон.</p>@endif
    <p>{{ $result['next_step'] }}</p>
</div>
