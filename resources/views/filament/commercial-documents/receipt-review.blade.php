<div style="overflow:auto">
<p>По данным на {{ $sync }} · Расхождений {{ collect($rows)->where('balance','!=',0)->count() }} · Без привязки {{ count($issues) }}</p>
@foreach($issues as $issue)<p style="color:#d97706">{{ $issue }}</p>@endforeach
<table style="width:100%;text-align:left;font-variant-numeric:tabular-nums">
<thead><tr>@foreach(['Товар 1С','Приходы','Получено','Счета','В счетах','Разница','Свободно сейчас'] as $title)<th style="padding:8px">{{ $title }}</th>@endforeach</tr></thead>
<tbody>
@foreach(collect($rows)->sortByDesc(fn($r)=>abs($r['balance'])) as $r)
<tr style="border-top:1px solid #8885">
<td style="padding:8px">{{ $r['name'] }}</td><td>{{ implode(', ',$r['from']??[]) }}</td><td>{{ ($r['in']??0)/1000 }}</td><td>{{ implode(', ',$r['to']??[]) }}</td><td>{{ ($r['out']??0)/1000 }}</td>
<td style="font-weight:600; color:{{ $r['balance'] ? '#d97706' : '#059669' }}">{{ $r['balance']>0 ? '+' : '' }}{{ $r['balance']/1000 }}</td><td>{{ $r['free'] }}</td>
</tr>
@endforeach
</tbody></table>
<p>Плюс — осталось распределить. Минус — не хватает по выбранным приходам. Прочерк — нет свежего остатка.</p></div>