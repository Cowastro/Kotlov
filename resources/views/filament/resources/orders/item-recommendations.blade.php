<div style="display: grid; gap: 1rem; min-width: 0; overflow-wrap: anywhere; font-size: 0.875rem; line-height: 1.5;">
    <p>
        <strong>{{ $preview['model'] }} · {{ $preview['sku'] }}</strong><br>
        Заказано: {{ $preview['quantity'] }} {{ $preview['unit'] ?? '' }}. Заказ и резерв не меняются.
    </p>

    @if ($preview['question'])
        <x-filament::section compact>
            <x-slot name="heading">Следующий вопрос</x-slot>
            {{ $preview['question'] }}
        </x-filament::section>
    @endif

    @foreach (['recommended' => 'Рекомендуемый источник', 'alternative' => 'Разумная альтернатива'] as $key => $label)
        @if ($row = $preview[$key])
            <x-filament::section compact>
                <x-slot name="heading">{{ $label }}</x-slot>
                <div style="display: grid; gap: 0.5rem; min-width: 0;">
                    <p>
                        <x-filament::link :href="$row['supplier_url']">{{ $row['supplier'] }}</x-filament::link>
                        · {{ $row['own'] ? 'Наш склад' : 'Поставщик' }} · {{ $row['evidence_type'] }}
                    </p>
                    <p>{{ $row['reason'] }}</p>
                    <p>
                        Количество: {{ $row['quantity'] }} {{ $preview['unit'] ?? '' }}.
                        Данные на {{ $row['stock_at'] ?? 'дату не указано' }}.
                    </p>
                    <p>
                        <x-filament::link :href="$row['source_url']">{{ $row['source'] }}</x-filament::link>
                        · Артикул источника: {{ $row['article'] }}
                    </p>
                    <p>
                        Закупка с НДС:
                        {{ $row['purchase_price'] !== null ? number_format($row['purchase_price'], 2, ',', ' ').' BYN' : 'сопоставимая цена не подтверждена' }}.
                        Дата цены: {{ $row['purchase_price'] !== null ? ($row['price_at'] ?? 'нет данных') : 'нет подтверждённой цены' }}.
                        Маржа: {{ $row['margin_percent'] !== null ? $row['margin_percent'].'%' : 'не рассчитана' }}.
                    </p>
                    <p>
                        Срок: {{ $row['expected_date'] ?? ($row['delivery_days'] !== null ? $row['delivery_days'].' дн. по источнику; согласовать по заказу' : 'не подтверждён') }}.
                    </p>
                </div>
            </x-filament::section>
        @endif
    @endforeach

    @if (! $preview['recommended'])
        <p>Среди существующих поставщиков нет подтверждённого варианта на всё количество.</p>
    @endif

    @if ($preview['offers'])
        <details>
            <summary>Все проверенные источники и ограничения</summary>
            <div style="display: grid; gap: 0.5rem; padding-block: 0.5rem;">
                @foreach ($preview['offers'] as $row)
                    <p>
                        <x-filament::link :href="$row['supplier_url']">{{ $row['supplier'] }}</x-filament::link>:
                        {{ $row['fresh'] ? 'данные свежие' : 'остаток устарел или не подтверждён' }};
                        количество {{ $row['quantity'] ?? 'не известно' }}, на {{ $row['stock_at'] ?? 'нет даты' }}.
                        {{ $row['warning'] }}
                        {{ ! $row['sufficient'] ? 'Не покрывает подтверждённо всю позицию.' : '' }}
                    </p>
                @endforeach
            </div>
        </details>
    @endif

    @if ($preview['excluded'])
        <details>
            <summary>Не предложены</summary>
            @foreach ($preview['excluded'] as $row)
                <p>{{ $row['model'] }}: {{ $row['reason'] }}</p>
            @endforeach
        </details>
    @endif

    @if ($preview['client_draft'])
        <x-filament::section compact>
            <x-slot name="heading">Клиентский черновик — не отправлен</x-slot>
            <p>{{ $preview['client_draft'] }}</p>
        </x-filament::section>
    @endif

    @if ($preview['external']['status'] !== 'not_requested')
        <x-filament::section compact>
            <x-slot name="heading">Из интернета — не проверен</x-slot>
            <div style="display: grid; gap: 0.5rem; min-width: 0;">
                @if ($preview['external']['status'] === 'unavailable')
                    <p>Поиск недоступен: нет настроенного сервиса или он не ответил. Результаты не придуманы.</p>
                @elseif ($preview['external']['status'] === 'not_found')
                    <p>По публичному запросу результатов не найдено.</p>
                @endif
                <p>Дата поиска: {{ $preview['external']['checked_at'] ?? 'нет' }}.</p>
                @foreach ($preview['external']['results'] as $row)
                    <p>
                        <x-filament::link :href="$row['url']" target="_blank" rel="noopener noreferrer">{{ $row['title'] }}</x-filament::link>.
                        {{ $row['confirmed'] }}
                    </p>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    @foreach ($preview['limitations'] ?? [] as $text)
        <p><small>{{ $text }}</small></p>
    @endforeach
</div>
