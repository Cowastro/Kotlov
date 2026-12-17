@php
    $money = static fn ($value) => $value === null ? '—' : number_format((float) $value, 2, ',', ' ');
    $quantity = static fn ($value) => rtrim(rtrim(number_format((float) $value, 3, ',', ' '), '0'), ',');
    $percent = static fn ($profit, $sale) => $sale > 0 ? number_format($profit * 100 / $sale, 2, ',', ' ').'%' : '—';
    $profit = $report['net'] - $report['cost'];
    $canBrowse = \App\Filament\Resources\OneCItems\OneCItemResource::canViewAny();
@endphp
<style>
    .invoice-finance {font-variant-numeric:tabular-nums;--edge:rgba(128,128,140,.23);--pos:#047857;--neg:#b91c1c}
    .dark .invoice-finance {--pos:#6ee7b7;--neg:#fda4af}
    .invoice-finance .metrics {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,205px),1fr));gap:10px}
    .invoice-finance .metrics>div {padding:13px 16px;border:1px solid var(--edge);border-radius:11px;background:rgba(128,128,140,.06)}
    .invoice-finance .metrics strong {display:block;font-size:21px;line-height:1.55}
    .invoice-finance .positive {color:var(--pos);background:rgba(16,185,129,.08)!important}
    .invoice-finance .negative {color:var(--neg);background:rgba(244,63,94,.08)!important}
    .invoice-finance small {display:block;font-size:12px;opacity:.78;line-height:1.6}
    .invoice-finance table {width:100%;border-collapse:collapse;font-size:13px;line-height:1.45}
    .invoice-finance :is(td,th) {text-align:right;padding:12px;white-space:nowrap;vertical-align:middle}
    .invoice-finance :is(td,th):first-child {text-align:left;white-space:normal;min-width:245px;overflow-wrap:anywhere}
    .invoice-finance td {border-top:1px solid var(--edge)}
    .invoice-finance th {background:rgba(128,128,140,.09);font-size:12px}
    .invoice-finance tr:hover td {background:rgba(128,128,140,.06)}
    .invoice-finance a {text-decoration:underline;text-underline-offset:3px}
</style>
<div class="invoice-finance">
    <div class="metrics">
        <div><small>Закупка без НДС</small><strong>{{ $report['complete'] ? $money($report['cost']/100) : '—' }}</strong></div>
        <div><small>Продажа без НДС</small><strong>{{ $report['complete'] ? $money($report['net']/100) : '—' }}</strong></div>
        <div class="{{ $report['complete'] ? ($profit >= 0 ? 'positive' : 'negative') : '' }}">
            <small>Расчётная маржа</small><strong>{{ $report['complete'] ? $money($profit/100).' BYN' : '—' }}</strong>
        </div>
        <div class="{{ $report['complete'] ? ($profit >= 0 ? 'positive' : 'negative') : '' }}">
            <small>Маржа от продажи</small><strong>{{ $report['complete'] ? $percent($profit, $report['net']) : '—' }}</strong>
        </div>
    </div>
    <small style="margin:10px 0">Суммы в BYN. Маржа рассчитана без НДС по последним закупочным ценам 1С.
        @unless($report['complete']) Подтверждено {{ $report['known'] }} из {{ count($items) }} позиций. Общая маржа пока недоступна. @endunless
    </small>
    <div style="overflow-x:auto;border:1px solid var(--edge);border-radius:11px">
        <table>
            <thead><tr>
                <th>Товар и номенклатура 1С</th><th>Кол-во</th>
                <th>Закупка<small>за ед. без НДС</small></th><th>Продажа<small>за ед. без НДС</small></th>
                <th>Себестоимость<small>без НДС</small></th><th>Продажа<small>без НДС</small></th>
                <th>Маржа<small>BYN и %</small></th><th>НДС</th><th>По счёту<small>с НДС</small></th>
            </tr></thead>
            <tbody>
            @foreach($items as $item)
                @php
                    $r = $report['rows'][$item->id];
                    $card = $r['card'];
                    $qty = $accounting ? $item->accounting_quantity : $item->quantity;
                    $unit = $accounting ? $item->accounting_unit : $item->unit;
                    $different = $r['qty'] !== null && (float)$r['qty'] !== (float)$qty;
                    $margin = $r['margin'];
                @endphp
                <tr>
                    <td>
                        <strong>{{ $item->name }}</strong>
                        <small>
                            @if($item->sku){{ $item->sku }} · @endif
                            @if($card?->code && $canBrowse)
                                <a href="{{ \App\Filament\Resources\OneCItems\OneCItemResource::getUrl('index', ['search' => $card->code]) }}">1С {{ $card->code }}</a>
                            @else
                                {{ $card?->code ?: 'Нет связи с 1С' }}
                            @endif
                        </small>
                        @if($card && trim($card->description) !== trim($item->name))
                            <small>{{ $card->description }}</small>
                        @endif
                    </td>
                    <td>{{ $quantity($qty) }} {{ $unit }}
                        @if($different)<small>1С · {{ $quantity($r['qty']) }} ед.</small>@endif
                    </td>
                    <td>{{ $margin === null ? '—' : $money($card->cost_net) }}
                        @if($margin !== null)<small>{{ $card->cost_date?->format('d.m.Y') }}</small>@endif
                    </td>
                    <td>{{ $money($r['unit_price']) }}
                        @if($r['unit_price'] === null)<small>{{ $money($item->unit_price) }} с НДС</small>@endif
                    </td>
                    <td>{{ $margin === null ? '—' : $money($r['cost']/100) }}</td>
                    <td>{{ $money($r['sale']) }}</td>
                    <td class="{{ $margin === null ? '' : ($margin >= 0 ? 'positive' : 'negative') }}">
                        @if($margin !== null)
                            <strong>{{ $money($margin/100) }}</strong>
                            <small>{{ $percent($margin, round($r['sale'] * 100)) }}</small>
                        @else — @endif
                    </td>
                    <td>{{ $money($r['vat']) }}</td>
                    <td><strong>{{ $money($item->line_total) }}</strong>
                        @if($r['gross'] !== null && $money($r['gross']) !== $money($item->line_total))
                            <small>1С · {{ $money($r['gross']) }}</small>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
