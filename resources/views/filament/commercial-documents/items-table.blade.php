@if(isset($report))
    @php $byn = fn ($cents) => number_format($cents / 100, 2, ',', ' '); @endphp
    <div style="padding:0 0 14px;line-height:1.7">
        @if($report['complete'])
            <b>Продажа без НДС {{ $byn($report['net']) }} BYN</b> · Себестоимость {{ $byn($report['cost']) }} BYN ·
            <strong>Расчётная маржа {{ $byn($report['net'] - $report['cost']) }} BYN
                ({{ number_format(100 * ($report['net'] - $report['cost']) / $report['net'], 2, ',', ' ') }}%)</strong>
        @else
            Для расчёта маржи подтверждено {{ $report['known'] }} из {{ count($items) }} позиций.
        @endif
        <div style="font-size:12px">Оценка по последним закупочным ценам 1С без НДС. Исходные суммы счёта сохранены.</div>
    </div>
@endif
<div style="overflow-x:auto;border:1px solid rgba(156,163,175,.28);border-radius:12px">
    <table style="width:100%;min-width:760px;border-collapse:collapse;font-size:13px">
        <thead style="background:rgba(156,163,175,.08);color:#9ca3af;text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.04em">
            <tr>
                <th style="padding:11px 14px;width:46%">Товар</th>
                @if(isset($report))
                    <th style="min-width:215px">Товар 1С</th>
                    <th style="min-width:115px">Себест. без НДС</th>
                    <th style="min-width:100px">Маржа BYN</th>
                @endif
                <th style="padding:11px 14px;width:18%">Артикул</th>
                <th style="padding:11px 14px;text-align:right;width:12%">Количество</th>
                <th style="padding:11px 14px;text-align:right;width:12%">{{ ($accounting ?? false) ? 'Цена без НДС' : 'Цена' }}</th>
                @if($accounting ?? false)<th style="text-align:right">Без НДС</th><th style="text-align:right">НДС</th>@endif
                <th style="padding:11px 14px;text-align:right;width:12%">Сумма</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $item)
                @php
                    $quantity = number_format((float) (($accounting ?? false) ? $item->accounting_quantity : $item->quantity), 3, ',', ' ');
                    $quantity = rtrim(rtrim($quantity, '0'), ',');
                @endphp
                <tr style="border-top:1px solid rgba(156,163,175,.2)">
                    <td style="padding:13px 14px;font-weight:650;line-height:1.35">{{ $item->name }}</td>
                    @if(isset($report))
                        @php $r = $report['rows'][$item->id]; @endphp
                        <td style="padding:8px 0">
                            @if($r['card'])
                                @if($r['card']->code && \App\Filament\Resources\OneCItems\OneCItemResource::canViewAny())
                                    <a style="text-decoration:underline" href="{{ \App\Filament\Resources\OneCItems\OneCItemResource::getUrl('index', ['search' => $r['card']->code]) }}">{{ $r['card']->code }}</a>
                                @else
                                    <b>{{ $r['card']->code }}</b>
                                @endif
                                · {{ $r['card']->description }}
                                @if($r['qty'] && $r['sale'])
                                    <div>{{ (float)$r['qty'] }} ед. · {{ $byn(round($r['sale'] * 100)) }} BYN без НДС</div>
                                @endif
                            @else
                                Нет связи с карточкой 1С
                            @endif
                        </td>
                        <td>{{ $r['cost'] === null ? '—' : $byn($r['cost']) }}
                            @if($r['cost'] !== null)<div style="font-size:11px">{{ $r['card']->cost_date?->format('d.m.Y') }}</div>@endif
                        </td>
                        <td><b>{{ $r['margin'] === null ? '—' : $byn($r['margin']) }}</b></td>
                    @endif
                    <td style="padding:13px 14px;font-family:ui-monospace,monospace;font-size:12px;color:#9ca3af">{{ $item->sku ?: '—' }}</td>
                    <td style="padding:13px 14px;text-align:right;white-space:nowrap">{{ $quantity }} {{ ($accounting ?? false) ? $item->accounting_unit : $item->unit }}</td>
                    <td style="padding:13px 14px;text-align:right;white-space:nowrap">{{ number_format((float) (($accounting ?? false) ? $item->net_unit_price : $item->unit_price), 2, ',', ' ') }} BYN</td>
                    @if($accounting ?? false)
                        <td style="padding:13px 14px;text-align:right;white-space:nowrap">{{ number_format((float)$item->net_total, 2, ',', ' ') }}</td>
                        <td style="padding:13px 14px;text-align:right;white-space:nowrap">{{ number_format((float)$item->vat_amount, 2, ',', ' ') }}</td>
                    @endif
                    <td style="padding:13px 14px;text-align:right;white-space:nowrap;font-weight:700">{{ number_format((float) $item->line_total, 2, ',', ' ') }} BYN</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
