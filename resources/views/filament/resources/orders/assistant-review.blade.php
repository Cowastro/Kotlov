@php
    $review = app(\App\Services\Orders\OrderAssistantReview::class)->read($getRecord(), auth()->user());
@endphp
@if ($review)
<x-filament::section compact>
    <x-slot name="heading">Внутренний разбор заказа</x-slot>
    <x-slot name="description">Сводка на {{ \Carbon\Carbon::parse($review['prepared_at'])->timezone('Europe/Minsk')->format('d.m.Y H:i') }} по Минску. Это не подтверждение наличия, резерв или отправленное письмо.</x-slot>
    <div style="display:grid;gap:1rem;min-width:0;overflow-wrap:anywhere">
        <p>Исполнитель первого этапа: <strong>Виртуальный ассистент</strong>.
            {{ $review['active'] ? 'На проверке менеджера.' : 'Остановлен: '.$review['stop_reason'] }}
            Человек может забрать заказ штатным действием «Назначить менеджера».</p>
        <p>{{ $review['onec_check'] }}</p>
        @foreach (($review['onec_candidates'] ?? []) as $candidate)
            <p>Кандидат в сохранённом срезе 1С: {{ $candidate['number'] ?: $candidate['id'] }} · {{ $candidate['date'] }}.
                Время сохранения: {{ $candidate['observed_at'] ?: 'неизвестно' }}. Требуется штатная ручная сверка и привязка.</p>
        @endforeach
        @foreach (collect($review['rows'])->groupBy('supplier_name') as $supplier => $rows)
        <x-filament::section compact>
            <x-slot name="heading">{{ $supplier }}</x-slot>
            <div style="display:grid;gap:1rem;min-width:0">
            @foreach ($rows as $row)
                <details @if ($row['state'] !== 'covered_by_source') open @endif>
                    <summary><strong>{{ $row['sku'] }}</strong> · {{ $row['requested_quantity'] }} {{ $row['unit'] ?: '?' }}
                        · {{ $row['state'] === 'covered_by_source' ? 'Покрывается по источнику' : 'Требует решения' }}</summary>
                    <p><strong>{{ $row['sku'] }} · {{ $row['name'] }}</strong></p>
                    <p>Нужно: {{ $row['requested_quantity'] }} {{ $row['unit'] ?: 'единица не подтверждена' }}
                        Артикул поставщика: {{ $row['supplier_article'] ?: 'не подтверждён' }}.</p>
                    <p>Свободно в источнике: {{ $row['free_quantity'] === null ? 'неизвестно' : $row['free_quantity'] }}.
                        @if ($row['source_reserved'] !== null) Общий резерв источника: {{ $row['source_reserved'] }}. @endif
                        Резерв именно этого заказа: {{ $row['reserved_for_order'] === null ? 'не подтверждён' : $row['reserved_for_order'] }}.
                        {{ $row['state'] === 'covered_by_source' ? 'Покрывается по источнику — требует проверки.' : match ($row['reason']) {
                            'absent_in_file' => 'Нет строки в применённом файле — требуется уточнение.',
                            'source_stale' => 'Источник устарел.',
                            'exact_link_required' => 'Нужна проверка точной связи артикула с карточкой.',
                            'unit_requires_review' => 'Требуется сверка единиц.',
                            'duplicate_article', 'ambiguous_supplier' => 'Неоднозначная связь — требуется сверка.',
                            'quantity_unknown' => 'Количество в источнике не указано.',
                            'source_hash_mismatch' => 'Файл не совпадает с архивом загрузки.',
                            null => 'Свободного количества недостаточно.',
                            default => 'Нужен подтверждённый источник.'
                        } }}
                        @if ($row['missing_quantity'] !== null && $row['missing_quantity'] > 0) Недостаток: {{ $row['missing_quantity'] }}. @endif
                    </p>
                    <p>Источник: {{ $row['source'] }}. Дата: {{ $row['source_date'] ?: 'не подтверждена' }}.
                        Прочитано источником: {{ $row['observed_at'] ? \Carbon\Carbon::parse($row['observed_at'])->timezone('Europe/Minsk')->format('d.m.Y H:i').' Минск' : 'неизвестно' }}.</p>
                    @if ($row['historical_quantity'] !== null)
                        <p>Старое значение CRM: {{ $row['historical_quantity'] }} — справочно, не используется как свободный остаток.</p>
                    @endif
                    <p>Следующее действие / внутренний черновик: {{ $row['internal_draft'] }}</p>
                </details>
            @endforeach
            </div>
        </x-filament::section>
        @endforeach
        <p>{{ $review['next_step'] }}</p>
    </div>
</x-filament::section>
@endif
