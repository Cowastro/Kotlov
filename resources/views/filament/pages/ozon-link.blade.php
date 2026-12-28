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
        .ozon-link-good { font-weight: 700; color: rgb(22, 163, 74); }
        .ozon-link-loss { font-weight: 700; color: rgb(220, 38, 38); }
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
            <h3>Товары</h3>
            <table>
                <thead><tr><th>Товар</th><th>Статус в Ozon</th><th>Цена Ozon</th><th>Цена на сайте</th><th>Остаток Ozon</th><th>Свободно в 1С</th><th>Можно отдать Ozon</th></tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php($listing = $row['listing'])
                        <tr>
                            <td>
                                @if ($row['product'])
                                    <a href="{{ \App\Support\ProductCanonicalUrl::publicUrl($row['product']) ?? url('/') }}" target="_blank" rel="noopener">{{ $row['product']->name }}</a>
                                @else
                                    <span class="ozon-link-bad">Карточка на сайте не найдена</span>
                                @endif
                                <div class="ozon-link-note">{{ $row['offer_id'] }}@if ($listing?->sku) · <a href="https://ozon.by/product/{{ $listing->sku }}/" target="_blank" rel="noopener">SKU {{ $listing->sku }}</a>@endif</div>
                            </td>
                            <td>
                                {{ $listing?->status ?? 'нет данных' }}
                                @if ($listing?->status_note)<div class="ozon-link-note">{{ $listing->status_note }}</div>@endif
                                @foreach ($listing?->problems ?? [] as $problem)<div class="ozon-link-bad">{{ $problem }}</div>@endforeach
                            </td>
                            <td>
                                {{ $listing?->price ? $listing->price.' '.$listing->currency : '—' }}
                                @if ($configured && $listing?->price && $listing->currency)
                                    <div style="margin-top: 6px"><x-filament::button size="xs" color="gray" wire:click="mountAction('changePrice', {{ \Illuminate\Support\Js::from(['offer' => $row['offer_id']]) }})">Изменить цену</x-filament::button></div>
                                @endif
                            </td>
                            <td>{{ $row['product'] ? number_format((float) $row['product']->price, 2, '.', '').' BYN' : '—' }}</td>
                            <td>{{ $listing ? $listing->present : '—' }}@if ($listing?->reserved)<div class="ozon-link-note">в заказах {{ $listing->reserved }}</div>@endif</td>
                            <td>{{ $row['free'] === null ? '—' : (int) floor($row['free'] + 0.0001) }}</td>
                            <td>{{ $row['to_send']['stock'] }}<div class="ozon-link-note">{{ $reasons[$row['to_send']['reason']] ?? '' }}{{ $row['to_send']['reason'] === 'limited' ? ' '.$row['limit'].' шт.' : '' }}</div></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>

        <section class="ozon-link-card">
            <h3>Маржа с одной штуки, BYN</h3>
            <table>
                <thead><tr><th>Товар</th><th>Цена Ozon</th><th>Себестоимость 1С</th><th>Комиссия Ozon</th><th>Эквайринг, приёмка и выдача</th>@foreach ($regions as $region)<th>{{ $region }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php($margin = $row['margin'])
                        <tr>
                            <td>{{ $row['product']?->name ?? $row['offer_id'] }}</td>
                            <td>{{ $row['listing']?->price ?? '—' }}</td>
                            <td>
                                @if ($row['cost'])
                                    {{ number_format($row['cost']['cost'], 2, '.', '') }}<div class="ozon-link-note">{{ $row['cost']['label'] }}, с НДС</div>
                                @else
                                    <span class="ozon-link-bad">нет данных</span>
                                @endif
                            </td>
                            @if ($margin)
                                <td>{{ number_format($margin['commission'], 2, '.', '') }}<div class="ozon-link-note">{{ $margin['percent'] }}%</div></td>
                                <td>{{ number_format($margin['acquiring'] + $margin['handling'], 2, '.', '') }}</td>
                                @foreach ($regions as $region)
                                    @php($to = $margin['regions'][$region])
                                    <td>
                                        @if ($to['profit'] === null)
                                            —
                                        @else
                                            <span class="{{ $to['profit'] > 0 ? 'ozon-link-good' : 'ozon-link-loss' }}">{{ number_format($to['profit'], 2, '.', '') }}</span> · {{ $to['percent'] }}%
                                        @endif
                                        <div class="ozon-link-note">доставка {{ number_format($to['delivery'], 2, '.', '') }}</div>
                                    </td>
                                @endforeach
                            @else
                                <td colspan="{{ count($regions) + 2 }}"><span class="ozon-link-note">Комиссия ещё не загружена из Ozon.</span></td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="ozon-link-empty">Осталось после себестоимости, комиссии и доставки Ozon. Наши налоги и упаковка не вычтены. При возврате доставка теряется дважды. Тарифы доставки от {{ \Illuminate\Support\Carbon::parse($tariffsFrom)->format('d.m.Y') }}.</div>
        </section>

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
    </div>
</x-filament-panels::page>
