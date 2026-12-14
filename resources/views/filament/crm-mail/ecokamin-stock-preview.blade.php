<div class="space-y-3" style="min-width:0;overflow-wrap:anywhere">
    @if (isset($result['error']))
        <p role="alert">{{ $result['error'] }}</p>
    @else
        <p>Дата ведомости: {{ $result['payload']['as_of_date'] }}. Наименование: колонка {{ $result['payload']['name_column'] }}.</p>
        <p>Строк: {{ count($result['payload']['items']) }}. К обновлению: {{ $result['plan']['eligible'] }}. Пропущено: {{ $result['plan']['skipped'] }}.</p>
        <p>{{ $result['partial'] ? 'Частичный режим' : 'Проверенный полный снимок' }}: отсутствующих обнулится {{ $result['plan']['will_zero'] }}. При полном снимке под обнуление попали бы {{ $result['plan']['would_zero_if_complete'] }} карточек. Повторных назначений: {{ $result['plan']['duplicate_targets'] }}.</p>
        <p>Пустое «Доступно»: {{ $result['payload']['blank_is_zero'] ? '0 — по подтверждённому правилу поставщика' : 'неизвестно — строка пропускается' }}. Спорные связи не обнуляются. H/I/J, цены и собственные склады не изменяются. Здесь ничего не записывается.</p>
        @if ($result['last_result'])
            <p>Последняя обработка: {{ $result['last_result']['state'] }}. {{ $result['last_result']['reason'] ?? '' }} Журнал: {{ $result['last_result']['batch_id'] ?? 'не применялось' }}.</p>
        @endif
        <p>Автоимпорт: {{ $result['automatic_allowed'] ? 'разрешён отдельным профилем' : 'выключен или профиль не подтверждён' }}.</p>
        <div style="max-height:24rem;overflow:auto">
            <table style="width:100%;font-size:.875rem;text-align:left">
                <thead><tr><th>Артикул</th><th>Доступно</th><th>Результат</th></tr></thead>
                <tbody>
                @foreach ($result['plan']['rows'] as $row)
                    <tr><td>{{ $row['article'] ?: 'Без артикула' }}</td><td>{{ $row['available'] ?? 'Не указано' }}</td><td>{{ match($row['reason']) { 'missing_article' => 'Нет артикула', 'unit_mismatch' => 'Не совпадает единица измерения', 'unknown_quantity' => 'Количество не подтверждено', 'duplicate_target' => 'Несколько строк на одну карточку', 'ambiguous' => 'Неоднозначная связь', 'unmatched' => 'Нет точной связи', default => 'Обновить карточку №'.$row['product_id'] } }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
