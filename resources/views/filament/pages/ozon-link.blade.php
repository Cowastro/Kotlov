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
        .ozon-link-index { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; font-weight: 700; white-space: nowrap; background: rgba(148, 163, 184, .16); }
        .ozon-link-index[data-color="super"], .ozon-link-index[data-color="green"] { color: rgb(22, 163, 74); background: rgba(22, 163, 74, .12); }
        .ozon-link-index[data-color="yellow"] { color: rgb(180, 83, 9); background: rgba(217, 119, 6, .14); }
        .ozon-link-index[data-color="red"] { color: rgb(220, 38, 38); background: rgba(220, 38, 38, .12); }
        .ozon-link-advice { margin-top: 4px; max-width: 220px; font-size: 12px; line-height: 1.4; }
        .ozon-link-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 14px; border-bottom: 1px solid rgba(148, 163, 184, .18); }
        .ozon-link-bar input { flex: 1 1 220px; max-width: 340px; padding: 6px 10px; font-size: 13px; border: 1px solid rgba(148, 163, 184, .35); border-radius: 8px; background: transparent; }
        .ozon-link-bar button { padding: 5px 10px; font-size: 13px; border: 1px solid rgba(148, 163, 184, .35); border-radius: 8px; }
        .ozon-link-bar button[aria-pressed="true"] { border-color: rgb(217, 119, 6); color: rgb(217, 119, 6); font-weight: 700; }
        .ozon-link-bar button:disabled { opacity: .4; cursor: default; }
        .ozon-link-pages { border-top: 1px solid rgba(148, 163, 184, .18); border-bottom: 0; }
        .ozon-link-pages .ozon-link-note { margin-right: auto; }
        .ozon-link-per { font-size: 13px; }
        .ozon-link-goods { scroll-margin-top: 80px; }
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
                    <thead><tr><th>Номер</th><th>Статус</th><th>Товары</th><th>Заказан</th><th>Отгрузить до</th><th>1С</th></tr></thead>
                    <tbody>
                        @foreach ($postings as $posting)
                            <tr>
                                <td>{{ $posting->posting_number }}</td>
                                <td>{{ $posting->statusLabel() }}</td>
                                <td>@foreach ($posting->products as $item)<div>{{ $item['name'] }} × {{ $item['quantity'] }}, {{ trim($item['price'].' '.$item['currency']) }}</div>@endforeach</td>
                                <td>{{ $posting->ordered_at?->setTimezone('Europe/Minsk')->format('d.m.Y H:i') ?? '—' }}</td>
                                <td>{{ $posting->ship_by?->setTimezone('Europe/Minsk')->format('d.m.Y H:i') ?? '—' }}</td>
                                <td>
                                    @if ($posting->onec_entered_at)
                                        <div>внесён {{ $posting->onec_entered_at->setTimezone('Europe/Minsk')->format('d.m.Y H:i') }}</div>
                                        <x-filament::button size="xs" color="gray" wire:click="mountAction('onecNotEntered', {{ \Illuminate\Support\Js::from(['posting' => $posting->id]) }})">Снять отметку</x-filament::button>
                                    @elseif (! in_array($posting->status, \App\Models\OzonPosting::CANCELLED, true))
                                        <div class="ozon-link-bad">не внесён</div>
                                        <x-filament::button size="xs" color="gray" wire:click="mountAction('onecEntered', {{ \Illuminate\Support\Js::from(['posting' => $posting->id]) }})">Внесён в 1С</x-filament::button>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        <section class="ozon-link-card ozon-link-goods" x-data="{
            search: '', only: 'all', open: {}, page: 1, per: 20, found: 0, shown: [],
            get pages() { return Math.max(1, Math.ceil(this.found / this.per)) },
            refresh() {
                const text = this.search.trim().toLowerCase().replaceAll('ё', 'е')
                const match = [...this.$root.querySelectorAll('tbody[data-offer]')].filter((row) => (this.only === 'all' || row.dataset[this.only]) && row.dataset.search.includes(text))
                this.found = match.length
                this.page = Math.min(this.page, this.pages)
                this.shown = match.slice((this.page - 1) * this.per, this.page * this.per).map((row) => row.dataset.offer)
            },
            go(page) { this.page = page; this.$nextTick(() => this.$root.scrollIntoView({ block: 'start' })) },
        }" x-effect="refresh()">
            <h3>Товары: {{ count($rows) }}</h3>
            <div class="ozon-link-bar">
                <input type="search" x-model="search" x-on:input="page = 1" placeholder="Название, артикул или SKU" aria-label="Поиск товара">
                @foreach ($filters as $key => [$label, $count])
                    <button type="button" x-on:click="only = '{{ $key }}'; page = 1" x-bind:aria-pressed="(only === '{{ $key }}').toString()">{{ $label }} · {{ $count }}</button>
                @endforeach
                <button type="button" x-on:click="open = {}" x-show="Object.values(open).some(Boolean)" x-cloak>Свернуть все</button>
            </div>
            <table>
                <thead><tr><th>Товар</th><th>Статус</th><th>Цена Ozon</th><th>Индекс цен</th><th>Цена KOTLOV</th><th>Остаток Ozon</th><th>Маржа с 1 шт.<div class="ozon-link-note">BYN · % от цены Ozon</div></th><th></th></tr></thead>
                @foreach ($rows as $row)
                    @php
                        $listing = $row['listing'];
                        $margin = $row['margin'];
                        $id = \Illuminate\Support\Js::from($row['offer_id']);
                        $money = fn (?float $value): string => $value === null ? '—' : number_format($value, 2, '.', '');
                        $tone = fn (?float $value): string => $value === null ? '' : ($value > 0 ? 'ozon-link-good' : 'ozon-link-loss');
                    @endphp
                    <tbody wire:key="ozon-{{ $row['offer_id'] }}" data-offer="{{ $row['offer_id'] }}"
                        data-search="{{ str_replace('ё', 'е', mb_strtolower($row['product']?->name.' '.$listing?->name.' '.$row['offer_id'].' '.$listing?->sku)) }}"
                        @if ($row['attention']) data-attention="1" @endif
                        @if ($row['losses']) data-loss="1" @endif
                        @if ($row['color'] === 'red') data-red="1" @endif
                        @if (($row['advice']['action'] ?? null) === 'lower') data-lower="1" @endif
                        @if ($row['no_barcode']) data-nobarcode="1" @endif
                        @if (! $listing?->present) data-empty="1" @endif
                        @if ($loop->index >= 20) x-cloak @endif
                        x-show="shown.includes($el.dataset.offer)">
                        <tr class="ozon-link-row" x-on:click="if (! $event.target.closest('a, button')) open[{{ $id }}] = ! open[{{ $id }}]">
                            <td>
                                <button type="button" class="ozon-link-toggle" aria-label="Подробнее" aria-expanded="false" x-bind:aria-expanded="(!! open[{{ $id }}]).toString()" x-on:click="open[{{ $id }}] = ! open[{{ $id }}]">▸</button>{{ $row['product']?->name ?? $listing?->name ?? $row['offer_id'] }}
                            </td>
                            <td>{{ $listing?->status ?? 'нет данных' }}@if ($row['attention'])<div class="ozon-link-bad">нужно внимание</div>@endif</td>
                            <td class="ozon-link-price">{{ $listing?->price ? $listing->price.' '.$listing->currency : '—' }}</td>
                            <td>
                                @if ($row['color'])
                                    <span class="ozon-link-index" data-color="{{ $row['color'] }}">{{ $indexLabels[$row['color']] }}</span>
                                    @if ($row['advice'])<div class="ozon-link-advice {{ $row['advice']['action'] === 'lower' ? 'ozon-link-good' : '' }}">{{ $row['advice']['text'] }}</div>@endif
                                @else
                                    —
                                @endif
                            </td>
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
                            <td colspan="8">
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
                                        <div>Штрихкод:
                                            @if ($listing?->barcodes === null)<span class="ozon-link-note">нет данных</span>
                                            @elseif ($row['no_barcode'])<span class="ozon-link-bad">нет</span>
                                            @else{{ implode(', ', $listing->barcodes) }}@endif
                                        </div>
                                        @if ($listing?->content_rating !== null)<div>Заполнение карточки: {{ $listing->content_rating }} из 100</div>@endif
                                        @if ($listing?->fees['volume_l'] ?? null)<div>Объём упаковки: {{ $listing->fees['volume_l'] }} л</div>@endif
                                        @if ($listing?->status_note)<div class="ozon-link-note">{{ $listing->status_note }}</div>@endif
                                        @foreach ($listing?->problems ?? [] as $problem)<div class="ozon-link-bad">{{ $problem }}</div>@endforeach
                                    </div>
                                    <div>
                                        <h4>Цена и остаток</h4>
                                        <dl>
                                            <dt>Цена на сайте</dt><dd>{{ $row['product'] ? $money((float) $row['product']->price).' BYN' : '—' }}</dd>
                                            <dt>Свободно в 1С</dt><dd>{{ $row['free'] === null ? '—' : (int) floor($row['free'] + 0.0001) }}</dd>
                                            <dt>Заказы Ozon не в 1С</dt><dd>{{ $row['to_send']['ozon_held'] }}</dd>
                                            <dt>Заказы сайта не в 1С</dt><dd>{{ $row['to_send']['site_held'] }}</dd>
                                            <dt>Можно отдать Ozon</dt><dd>{{ $row['to_send']['stock'] }}</dd>
                                        </dl>
                                        <div class="ozon-link-note">{{ $reasons[$row['to_send']['reason']] ?? '' }}{{ $row['to_send']['reason'] === 'limited' ? ' '.$row['limit'].' шт.' : '' }}</div>
                                    </div>
                                    <div>
                                        <h4>Цены конкурентов</h4>
                                        <dl>
                                            @foreach ($listing?->price_index['sources'] ?? [] as $source => $offer)
                                                <dt>{{ $indexSources[$source] }}@if ($offer['index']) <span class="ozon-link-note">индекс {{ $offer['index'] }}</span>@endif</dt><dd>{{ $money($offer['price']) }} {{ $offer['currency'] }}</dd>
                                            @endforeach
                                            <dt>Наш минимум <span class="ozon-link-note">{{ \App\Services\Marketplaces\Ozon\OzonMargin::MIN_MARKUP }}% от закупки</span></dt><dd>{{ $row['floor'] === null ? '—' : $row['floor'].' BYN' }}</dd>
                                        </dl>
                                        @if (! ($listing?->price_index['sources'] ?? []))<div class="ozon-link-note">Ozon не нашёл такой же товар у других.</div>@endif
                                        @if ($row['history']->isNotEmpty())
                                            <div class="ozon-link-note">История: индекс, наша цена / конкурент</div>
                                            @foreach ($row['history'] as $change)
                                                <div class="ozon-link-note">{{ $change->created_at->setTimezone('Europe/Minsk')->format('d.m.Y') }}: {{ mb_strtolower($indexLabels[$change->color] ?? $change->color) }}, {{ $change->price ?? '—' }} / {{ $change->rival_price ?? '—' }}</div>
                                            @endforeach
                                        @endif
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
            <div class="ozon-link-empty" x-show="found === 0" x-cloak>Ничего не найдено.</div>
            <div class="ozon-link-bar ozon-link-pages" x-show="found > 0" x-cloak>
                <span class="ozon-link-note" x-text="`Показано ${(page - 1) * per + 1}–${Math.min(page * per, found)} из ${found}`"></span>
                <button type="button" x-on:click="go(page - 1)" x-bind:disabled="page <= 1" x-show="pages > 1">Назад</button>
                <template x-for="number in pages" x-bind:key="number">
                    <button type="button" x-show="pages > 1" x-on:click="go(number)" x-bind:aria-pressed="(page === number).toString()" x-text="number"></button>
                </template>
                <button type="button" x-on:click="go(page + 1)" x-bind:disabled="page >= pages" x-show="pages > 1">Вперёд</button>
                <span class="ozon-link-per">На странице:</span>
                @foreach ([20 => '20', 50 => '50', 100000 => 'Все'] as $size => $label)
                    <button type="button" x-on:click="per = {{ $size }}; page = 1" x-bind:aria-pressed="(per === {{ $size }}).toString()">{{ $label }}</button>
                @endforeach
            </div>
            <div class="ozon-link-empty">Индекс цен считает Ozon по цене для России: от него зависит место в поиске только у покупателей из России, штрафов за «Невыгодный» нет. Подсказка сравнивает нас с самой низкой ценой конкурента и не опускается ниже прибыли {{ \App\Services\Marketplaces\Ozon\OzonMargin::MIN_MARKUP }}% от закупки при доставке в Москву. Цены сами не меняются.</div>
            <div class="ozon-link-empty">Маржа — это остаток после себестоимости, комиссии и доставки Ozon. Процент маржи = этот остаток / цена продажи Ozon × 100%. Наши налоги и упаковка не вычтены. При возврате доставка теряется дважды. Комиссия взята из API Ozon, в кабинете она бывает ниже. Тарифы доставки от {{ \Illuminate\Support\Carbon::parse($tariffsFrom)->format('d.m.Y') }}.</div>
        </section>
    </div>
</x-filament-panels::page>
