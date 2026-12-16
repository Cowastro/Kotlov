<!doctype html><html lang="ru"><head><meta charset="utf-8"><style>
@page { margin:0; } body { margin:0; font-family:"DejaVu Sans"; } .label { position:relative; width:{{$w}}mm; height:{{$h}}mm; page-break-after:always; } .label:last-child {page-break-after:auto;} .textline {position:absolute;left:1.5mm;font-size:{{$size}}pt;line-height:1;white-space:nowrap;} .digits {position:absolute;bottom:1mm;width:100%;text-align:center;font-size:7pt;line-height:1;}
</style></head><body>@foreach($pages as $l)<div class="label">@php($b=$l['layout'])@if(isset($b['styles']))
@include('pdf.compact-label')
@else
@foreach($l['text'] as $j=>$text)<div class="textline" style="top:{{1.5+$j*$size*1.25*25.4/72}}mm;font-weight:{{$j===0?'bold':'normal'}}">{{ $text }}</div>@endforeach
@php($b=$l['layout'])
@foreach(str_split($b['bits']) as $i=>$bit)@if($bit==='1')
@php($guard=$i<3 || $i>=strlen($b['bits'])-3 || ($i>=($b['type']==='EAN13'?45:31) && $i<($b['type']==='EAN13'?50:36)))
<div style="position:absolute;left:{{($w-$b['width'])/2+($b['left']+$i)*$b['x']}}mm;top:{{$h-3.5-5*$b['x']-$b['height']}}mm;width:{{$b['x']}}mm;height:{{$b['height']+($guard?5*$b['x']:0)}}mm;background:#000"></div>
@endif @endforeach<div class="digits">{{ $b['code'] }}</div>
@endif
</div>@endforeach</body></html>
