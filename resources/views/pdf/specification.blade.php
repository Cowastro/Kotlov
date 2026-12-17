<!doctype html>
<html lang="ru"><head><meta charset="UTF-8"><style>
@page { margin: 14mm 13mm; }
body { font: 9pt/1.3 "DejaVu Sans"; color:#162c40 }
h1 { font-size:15pt; margin:0 }
p { margin:4pt 0 }
table { margin:10pt 0; width:100%; table-layout:fixed; border-collapse:collapse; font-size:8pt }
th,td { border:0.5pt solid #97aabd; padding:3pt 2pt; text-align:right }
th { background:#e4edf4; font-size:7pt }
td:nth-child(2),th:nth-child(2) { text-align:left; overflow-wrap:break-word }
tr,.end { page-break-inside:avoid }
.end { font-size:8pt }
.total { font-size:10pt; font-weight:bold; text-align:right; background:#e4edf4; padding:6pt }
@if(count($rows) >= 10 && count($rows) <= 16)
th,td { padding:1pt 2pt; line-height:1.08 }
table { margin:6pt 0; font-size:7.6pt }
@endif
</style></head><body>
<h1>{{ $title }}</h1>
<p>{{ $subtitle }}</p>
<p>Поставщик — {{ $seller }}</p><p>Покупатель — {{ $buyer }}</p>
<p>Счёт № {{ $invoice }}. Валюта — BYN.</p>
<table><thead><tr>
@foreach($head as $i => $label)
<th style="width:{{ $widths[$i] }}%">{{ $label }}</th>
@endforeach
</tr></thead><tbody>
@foreach($rows as $row)
<tr>@foreach($row as $value)<td>{{ $value }}</td>@endforeach</tr>
@endforeach
</tbody></table>
<div class="end"><p class="total">{{ $summary }}</p>@if($note)<p style="font-size:10pt">{{ $note }}</p>@endif
<p style="margin-top:20pt;white-space:pre">{{ $signatures }}</p></div>
</body></html>
