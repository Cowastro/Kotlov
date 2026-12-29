<x-filament-panels::page>
    @php
        $report = $this->report();
        $totals = $this->totals();
        $labels = \App\Services\Marketplaces\Ozon\OzonChimneyReport::gapLabels();
        $soft = \App\Services\Marketplaces\Ozon\OzonChimneyReport::SOFT_GAPS;
        $rows = $this->pageRows();
        $found = $this->rows()->count();
        $money = fn (?float $value): string => $value === null ? '—' : number_format($value, 2, ',', ' ');
        $number = fn (?float $value): string => $value === null ? '—' : rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',');
    @endphp

    <style>
        .ozon-report { display: grid; gap: 16px; }
        .ozon-report-bar { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
        .ozon-report-bar label { display: grid; gap: 4px; font-size: 12px; color: rgb(148, 163, 184); }
        .ozon-report-field { min-height: 38px; border: 1px solid rgba(148, 163, 184, .35); border-radius: 10px; background: transparent; color: rgb(24, 24, 27); padding: 6px 10px; font-size: 14px; max-width: 100%; }
        .dark .ozon-report-field { color: rgb(248, 250, 252); }
        .dark .ozon-report-field option { background: rgb(31, 31, 35); color: rgb(248, 250, 252); }
        .ozon-report-note { font-size: 13px; line-height: 1.5; color: rgb(148, 163, 184); max-width: 900px; }
        .ozon-report-totals { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); }
        .ozon-report-total { border: 1px solid rgba(148, 163, 184, .22); border-radius: 12px; padding: 12px 14px; font-size: 12px; color: rgb(148, 163, 184); }
        .ozon-report-total strong { display: block; font-size: 22px; color: var(--gray-950, inherit); font-variant-numeric: tabular-nums; }
        .dark .ozon-report-total strong { color: #fff; }
        .ozon-report-scroll { border: 1px solid rgba(148, 163, 184, .22); border-radius: 12px; overflow-x: auto; }
        .ozon-report-table { width: 100%; min-width: 1000px; border-collapse: collapse; font-size: 13px; }
        .ozon-report-table th { text-align: left; padding: 9px 10px; font-size: 11px; color: rgb(148, 163, 184); border-bottom: 1px solid rgba(148, 163, 184, .18); vertical-align: bottom; }
        .ozon-report-table td { padding: 9px 10px; border-bottom: 1px solid rgba(148, 163, 184, .12); vertical-align: top; }
        .ozon-report-table .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .ozon-report-table th.num { white-space: normal; }
        .ozon-report-table th:first-child { width: 24%; }
        .ozon-report-table small { display: block; font-size: 11px; color: rgb(148, 163, 184); }
        .ozon-report-table a { text-decoration: underline; text-underline-offset: 2px; }
        .ozon-report-minus { color: rgb(220, 38, 38); }
        .dark .ozon-report-minus { color: rgb(248, 113, 113); }
        .ozon-report-gaps { min-width: 190px; line-height: 1.5; }
        .ozon-report-soft { color: rgb(148, 163, 184); }
        .ozon-report-pages { display: flex; gap: 12px; align-items: center; font-size: 13px; }
    </style>

    <div class="ozon-report">
        <p class="ozon-report-note">
            Товары в наличии. Отчёт ничего не отправляет в Ozon. Комиссия 51&nbsp;%, эквайринг 1&nbsp;% и доставка из Беларуси в Москву взяты
            из калькулятора Ozon {{ config('ozon.fees_date') }}. Прибыль — до налогов, без возвратов, рекламы и упаковки.
            @if ($report['rate'] > 0)
                Курс: 100 RUB = {{ number_format($report['rate'] * 100, 4, ',', ' ') }} BYN.
            @else
                <strong class="ozon-report-minus">Курс рубля не получен, цены не посчитаны.</strong>
            @endif
            Данные на {{ $report['built_at'] }}.
        </p>

        <div class="ozon-report-totals">
            <div class="ozon-report-total"><strong>{{ $totals['rows'] }}</strong>товаров в наличии</div>
            <div class="ozon-report-total"><strong>{{ $totals['counted'] }}</strong>цена посчитана</div>
            <div class="ozon-report-total"><strong>{{ $totals['ready'] }}</strong>готовы к выгрузке</div>
            <div class="ozon-report-total"><strong>{{ $totals['loss_at_site_price'] }}</strong>в убыток по цене сайта</div>
            <div class="ozon-report-total"><strong>{{ $totals['times'] > 0 ? '×'.$number($totals['times']) : '—' }}</strong>цена Ozon к цене сайта (медиана)</div>
        </div>

        <div class="ozon-report-bar">
            <label>Наценка на закупку, %
                <input class="ozon-report-field" style="width: 130px" type="number" min="0" max="500" step="5" wire:model.live.debounce.600ms="markup">
            </label>
            <label>Показать
                <select class="ozon-report-field" wire:model.live="gap">
                    <option value="">Все товары</option>
                    <option value="ready">Готовы к выгрузке ({{ $totals['ready'] }})</option>
                    @foreach ($this->gapCounts() as $key => $count)
                        <option value="{{ $key }}">{{ \Illuminate\Support\Str::ucfirst($labels[$key]) }} ({{ $count }})</option>
                    @endforeach
                </select>
            </label>
            <label>Раздел
                <select class="ozon-report-field" wire:model.live="category">
                    <option value="">Все разделы</option>
                    @foreach ($this->categories() as $name)
                        <option value="{{ $name }}">{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <label>Сначала
                <select class="ozon-report-field" wire:model.live="sort">
                    @foreach ($this->sortOptions() as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>Название или артикул
                <input class="ozon-report-field" type="search" wire:model.live.debounce.500ms="search">
            </label>
            <x-filament::button wire:click="download" icon="heroicon-o-arrow-down-tray">Скачать Excel</x-filament::button>
            <x-filament::button wire:click="refreshReport" color="gray" icon="heroicon-o-arrow-path">Обновить данные</x-filament::button>
        </div>

        <div class="ozon-report-scroll">
            <table class="ozon-report-table">
                <thead>
                    <tr>
                        <th>Товар</th><th class="num">Закупка, BYN</th><th class="num">Цена сайта, BYN</th><th class="num">Цена Ozon</th>
                        <th class="num">Удержит Ozon, BYN</th><th class="num">Прибыль, BYN</th><th class="num">Прибыль по&nbsp;цене сайта, BYN</th>
                        <th class="num">Свободно в&nbsp;1С</th><th class="num">Вес и объём</th><th>Чего не хватает</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr wire:key="ozon-{{ $row['id'] }}">
                            <td>
                                <a href="{{ url('/admin/products/'.$row['id'].'/edit') }}" target="_blank" rel="noopener">{{ $row['name'] }}</a>
                                <small>{{ $row['sku'] ? $row['sku'].' · ' : '' }}{{ $row['type'] }}</small>
                            </td>
                            <td class="num">{{ $money($row['cost']) }}<small style="white-space: normal">{{ $row['cost_label'] }}</small></td>
                            <td class="num">{{ $money($row['site_price']) }}</td>
                            <td class="num">
                                @if ($row['ozon_price'] !== null)
                                    <strong>{{ $money($row['ozon_price']) }} BYN</strong>
                                    <small>{{ number_format($row['ozon_rub'], 0, ',', ' ') }} ₽{{ $row['times_site'] ? ' · ×'.$number($row['times_site']).' к сайту' : '' }}</small>
                                    <small>в ноль: {{ $money($row['break_even']) }} BYN</small>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="num">{{ $money($row['fees']) }}</td>
                            <td class="num">{{ $money($row['profit']) }}</td>
                            <td class="num {{ ($row['profit_at_site_price'] ?? 0) < 0 ? 'ozon-report-minus' : '' }}">{{ $money($row['profit_at_site_price']) }}</td>
                            <td class="num">{{ $number($row['onec_stock']) }}</td>
                            <td class="num">{{ $row['weight'] ? $number($row['weight']).' кг' : '—' }}<small>{{ $row['litres'] ? $number($row['litres']).' л' : '' }}<br>{{ $this->volumeNote($row['litres_source']) }}</small></td>
                            <td class="ozon-report-gaps">
                                @if ($row['ready'])
                                    <strong>Готов к выгрузке</strong><br>
                                @endif
                                @foreach ($row['gaps'] as $gap)
                                    <span class="{{ in_array($gap, $soft, true) ? 'ozon-report-soft' : '' }}">{{ $labels[$gap] }}</span>{{ $loop->last ? '' : ', ' }}
                                @endforeach
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="10">Под эти условия товаров нет.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="ozon-report-pages">
            <x-filament::button size="sm" color="gray" wire:click="$set('page', {{ $this->page - 1 }})" :disabled="$this->page <= 1">Назад</x-filament::button>
            <span>Страница {{ $this->page }} из {{ $this->pages() }}, товаров: {{ $found }}</span>
            <x-filament::button size="sm" color="gray" wire:click="$set('page', {{ $this->page + 1 }})" :disabled="$this->page >= $this->pages()">Вперёд</x-filament::button>
        </div>
    </div>
</x-filament-panels::page>
