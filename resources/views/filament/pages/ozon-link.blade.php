<x-filament-panels::page>
    @php
        $reasons = [
            'no_1c_item' => 'товар не привязан к 1С',
            'link_conflict' => 'спорная привязка к 1С',
            'stale' => 'данные 1С устарели',
            'limited' => 'ограничено лимитом',
        ];
    @endphp

    <style>
        .ozon-link { display: grid; gap: 18px; }
        .ozon-link-note { font-size: 13px; line-height: 1.5; color: rgb(148, 163, 184); }
        .ozon-link-bad { font-size: 13px; line-height: 1.5; color: rgb(220, 38, 38); }
        .ozon-link-card { border: 1px solid rgba(148, 163, 184, .22); border-radius: 12px; overflow-x: auto; }
        .ozon-link-card h3 { margin: 0; padding: 12px 14px; font-size: 15px; font-weight: 700; border-bottom: 1px solid rgba(148, 163, 184, .18); }
        .ozon-link-card table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .ozon-link-card th { text-align: left; padding: 8px 12px; font-size: 12px; color: rgb(148, 163, 184); border-bottom: 1px solid rgba(148, 163, 184, .18); }
        .ozon-link-card td { padding: 10px 12px; vertical-align: top; border-bottom: 1px solid rgba(148, 163, 184, .12); }
        .ozon-link-card a { text-decoration: underline; }
        .ozon-link-price { white-space: nowrap; font-variant-numeric: tabular-nums; }
        .ozon-link-good { font-weight: 700; color: rgb(22, 163, 74); }
        .ozon-link-loss { font-weight: 700; color: rgb(220, 38, 38); }
        .ozon-link-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 14px; border-bottom: 1px solid rgba(148, 163, 184, .18); }
        .ozon-link-bar input { flex: 1 1 220px; max-width: 340px; padding: 6px 10px; font-size: 13px; border: 1px solid rgba(148, 163, 184, .35); border-radius: 8px; background: transparent; }
        .ozon-link-bar button { padding: 5px 10px; font-size: 13px; border: 1px solid rgba(148, 163, 184, .35); border-radius: 8px; }
        .ozon-link-bar button[aria-pressed="true"] { border-color: rgb(217, 119, 6); color: rgb(217, 119, 6); font-weight: 700; }
        .ozon-link-row { cursor: pointer; }
        .ozon-link-row:hover { background: rgba(148, 163, 184, .08); }
        .ozon-link-toggle { display: inline-block; width: 22px; transition: transform .15s; }
        .ozon-link-toggle[aria-expanded="true"] { transform: rotate(90deg); }
        .ozon-link-details { display: grid; grid-template-columns: repeat(auto-fit, minmax(270px, 1fr)); gap: 18px; padding: 4px 0 8px 22px; }
        .ozon-link-details h4 { margin: 0 0 6px; font-weight: 700; }
        .ozon-link-details dl { display: grid; grid-template-columns: 1fr auto; gap: 4px 14px; margin: 0; }
        .ozon-link-details dd { margin: 0; text-align: right; font-variant-numeric: tabular-nums; }
        .ozon-link-empty { padding: 14px; font-size: 13px; color: rgb(148, 163, 184); }
    </style>

    <div class="ozon-link">
        <div>
            @if (! $configured)
                <div class="ozon-link-bad">Ключ Ozon не задан.</div>
            @elseif (! $state['at'])
                <div class="ozon-link-note">Данные ещё не загружались.</div>
            @else
                <div class="{{ $state['at']->lt(now()->subHour()) ? 'ozon-link-bad' : 'ozon-link-note' }}">Проверено {{ $state['at']->setTimezone('Europe/Minsk')->format('d.m.Y H:i') }}</div>
            @endif
            @foreach ($state['errors'] as $error)
                <div class="ozon-link-bad">{{ $error }}</div>
            @endforeach
            <div class="ozon-link-note">{{ $stockOn ? 'Остатки из 1С отправляются в Ozon каждые 10 минут.' : 'Остатки в Ozon не отправляются: отправка выключена.' }}</div>
        </div>

        <section class="ozon-link-card">
            <h3>Заказы</h3>
            @if ($postings->isEmpty())
                <div class="ozon-link-empty">{{ $state['errors'] === [] ? 'Заказов с Ozon пока нет.' : 'Загруженных заказов нет. Ozon ответил с ошибкой, она показана вверху страницы.' }}</div>
            @else
                <table>
                    <thead><tr><th>Номер</th><th>Статус</th><th>Товары</th><th>Заказан</th><th>Отгрузить до</th></tr></thead>
                    <tbody>
                        @foreach ($postings as $posting)
                            <tr>
                                <td>{{ $posting->posting_number }}</td>
                                <td>{{ $posting->statusLabel() }}</td>
                                <td>@foreach ($posting->products as $item)<div>{{ $item['name'] }} × {{ $item['quantity'] }}, {{ trim($item['price'].' '.$item['currency']) }}</div>@endforeach</td>
                                <td>{{ $posting->ordered_at?->setTimezone('Europe/Minsk')->format('d.m.Y H:i') ?? '—' }}</td>
                                <td>{{ $posting->ship_by?->setTimezone('Europe/Minsk')->format('d.m.Y H:i') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        <section class="ozon-link-card" x-data="{ search: '', only: 'all', open: {} }">
            <h3>Товары: {{ count($rows) }}</h3>
            <div class="ozon-link-bar">
                <input type="search" x-model="search" placeholder="Название, артикул или SKU" aria-label="Поиск товара">
                @foreach ($filters as $key => [$label, $count])
                    <button type="button" x-on:click="only = '{{ $key }}'" x-bind:aria-pressed="(only === '{{ $key }}').toString()">{{ $label }} · {{ $count }}</button>
                @endforeach
                <button type="button" x-on:click="open = {}" x-show="Object.values(open).some(Boolean)" x-cloak>Свернуть все</button>
            </div>
            <table>
                <thead><tr><th>Товар</th><th>Статус</th><th>Цена Ozon</th><th>Цена KOTLOV</th><th>Остаток Ozon</th><th>Маржа с 1 шт.<div class="ozon-link-note">BYN · % от цены Ozon</div></th><th></th></tr></thead>
                @foreach ($rows as $row)
                    @php
                        $listing = $row['listing'];
                        $margin = $row['margin'];
                        $id = \Illuminate\Support\Js::from($row['offer_id']);
                        $money = fn (?float $value): string => $value === null ? '—' : number_format($value, 2, '.', '');
                        $tone = fn (?float $value): string => $value === null ? '' : ($value > 0 ? 'ozon-link-good' : 'ozon-link-loss');
                    @endphp
                    <tbody wire:key="ozon-{{ $row['offer_id'] }}"
                        data-search="{{ mb_strtolower($row['product']?->name.' '.$listing?->name.' '.$row['offer_id'].' '.$listing?->sku) }}"
                        @if ($row['attention']) data-attention="1" @endif
                        @if ($row['losses']) data-loss="1" @endif
                        @if (! $listing?->present) data-empty="1" @endif
                        x-show="(only === 'all' || $el.dataset[only]) && $el.dataset.search.includes(search.trim().toLowerCase())">
                        <tr class="ozon-link-row" x-on:click="if (! $event.target.closest('a, button')) open[{{ $id }}] = ! open[{{ $id }}]">
                            <td>
                                <button type="button" class="ozon-link-toggle" aria-label="Подробнее" aria-expanded="false" x-bind:aria-expanded="(!! open[{{ $id }}]).toString()" x-on:click="open[{{ $id }}] = ! open[{{ $id }}]">▸</button>{{ $row['product']?->name ?? $listing?->name ?? $row['offer_id'] }}
                            </td>
                            <td>{{ $listing?->status ?? 'нет данных' }}@if ($row['attention'])<div class="ozon-link-bad">нужно внимание</div>@endif</td>
                            <td class="ozon-link-price">{{ $listing?->price ? $listing->price.' '.$listing->currency : '—' }}</td>
                            <td class="ozon-link-price">
                                @if ($row['product'] && (float) $row['product']->price > 0)
                                    <a href="{{ \App\Support\ProductCanonicalUrl::publicUrl($row['product']) ?? url('/') }}" target="_blank" rel="noopener">{{ $money((float) $row['product']->price) }} BYN</a>
                                @elseif ($row['product'])
                                    <span class="ozon-link-note">Цена уточняется</span>
                                @else
                                    <span class="ozon-link-note">Нет привязки</span>
                                @endif
                            </td>
                            <td>{{ $listing ? $listing->present : '—' }}</td>
                            <td>
                                @if ($margin && $row['cost'])
                                    @foreach (['Беларусь', 'Москва'] as $region)
                                        <div class="ozon-link-price">{{ $region }}: <span class="{{ $tone($margin['regions'][$region]['profit']) }}">{{ $money($margin['regions'][$region]['profit']) }} BYN @if ($margin['regions'][$region]['percent'] !== null)({{ $margin['regions'][$region]['percent'] }}%)@endif</span></div>
                                    @endforeach
                                    @if ($row['losses'])<div class="ozon-link-bad">убыток: {{ implode(', ', $row['losses']) }}</div>@endif
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                @if ($configured && $listing?->price && $listing->currency)
                                    <x-filament::button size="xs" color="gray" wire:click="mountAction('changePrice', {{ \Illuminate\Support\Js::from(['offer' => $row['offer_id']]) }})">Изменить цену</x-filament::button>
                                @endif
                            </td>
                        </tr>
                        <tr x-show="open[{{ $id }}]" x-cloak>
                            <td colspan="7">
                                <div class="ozon-link-details">
                                    <div>
                                        <h4>Карточка</h4>
                                        @if ($row['product'])
                                            <a href="{{ \App\Support\ProductCanonicalUrl::publicUrl($row['product']) ?? url('/') }}" target="_blank" rel="noopener">Открыть на kotlov.by</a>
                                        @else
                                            <span class="ozon-link-bad">Карточка на сайте не найдена</span>
                                        @endif
                                        @if ($listing?->sku)<div><a href="https://ozon.by/product/{{ $listing->sku }}/" target="_blank" rel="noopener">Открыть на Ozon</a></div>@endif
                                        <div class="ozon-link-note">{{ $row['offer_id'] }}@if ($listing?->sku) · SKU {{ $listing->sku }}@endif</div>
                                        @if ($listing?->status_note)<div class="ozon-link-note">{{ $listing->status_note }}</div>@endif
                                        @foreach ($listing?->problems ?? [] as $problem)<div class="ozon-link-bad">{{ $problem }}</div>@endforeach
                                    </div>
                                    <div>
                                        <h4>Цена и остаток</h4>
                                        <dl>
                                            <dt>Цена на сайте</dt><dd>{{ $row['product'] ? $money((float) $row['product']->price).' BYN' : '—' }}</dd>
                                            <dt>Свободно в 1С</dt><dd>{{ $row['free'] === null ? '—' : (int) floor($row['free'] + 0.0001) }}</dd>
                                            <dt>В заказах Ozon</dt><dd>{{ (int) $listing?->reserved }}</dd>
                                            <dt>Можно отдать Ozon</dt><dd>{{ $row['to_send']['stock'] }}</dd>
                                        </dl>
                                        <div class="ozon-link-note">{{ $reasons[$row['to_send']['reason']] ?? '' }}{{ $row['to_send']['reason'] === 'limited' ? ' '.$row['limit'].' шт.' : '' }}</div>
                                    </div>
                                    <div>
                                        <h4>Расходы с одной штуки, BYN</h4>
                                        <dl>
                                            <dt>Себестоимость 1С</dt>
                                            <dd>@if ($row['cost']){{ $money($row['cost']['cost']) }}@else<span class="ozon-link-bad">нет данных</span>@endif</dd>
                                            @if ($margin)
                                                <dt>Комиссия Ozon, {{ $margin['percent'] }}%</dt><dd>{{ $money($margin['commission']) }}</dd>
                                                <dt>Эквайринг, приёмка и выдача</dt><dd>{{ $money($margin['acquiring'] + $margin['handling']) }}</dd>
                                            @endif
                                        </dl>
                                        @if ($row['cost'])<div class="ozon-link-note">{{ $row['cost']['label'] }}, с НДС</div>@endif
                                        @if (! $margin)<div class="ozon-link-note">Комиссия ещё не загружена из Ozon.</div>@endif
                                    </div>
                                    @if ($margin)
                                        <div>
                                            <h4>Останется по регионам, BYN</h4>
                                            <dl>
                                                @foreach ($margin['regions'] as $region => $to)
                                                    <dt>{{ $region }} <span class="ozon-link-note">доставка {{ $money($to['delivery']) }}</span></dt>
                                                    <dd><span class="{{ $tone($to['profit']) }}">{{ $money($to['profit']) }}</span>@if ($to['percent'] !== null) · {{ $to['percent'] }}%@endif</dd>
                                                @endforeach
                                            </dl>
                                        </div>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    </tbody>
                @endforeach
            </table>
            <div class="ozon-link-empty">Маржа — это остаток после себестоимости, комиссии и доставки Ozon. Процент маржи = этот остаток / цена продажи Ozon × 100%. Наши налоги и упаковка не вычтены. При возврате доставка теряется дважды. Комиссия взята из API Ozon, в кабинете она бывает ниже. Тарифы доставки от {{ \Illuminate\Support\Carbon::parse($tariffsFrom)->format('d.m.Y') }}.</div>
        </section>
    </div>
</x-filament-panels::page>
