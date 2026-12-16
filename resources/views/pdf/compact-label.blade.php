@foreach($l['text'] as $j=>$text)
@php($s = $b['styles'][$j])
<div style="position:absolute;left:1.3mm;top:{{$s[0]}}mm;font-size:{{$s[1]}}pt;font-weight:{{$s[2]}};line-height:1;white-space:nowrap">{{ $text }}</div>
@endforeach
<div style="position:absolute;left:1.3mm;top:9.75mm;width:37.4mm;border-top:0.14mm solid black"></div>
@foreach(str_split($b['bits']) as $i=>$bit)
@if($bit==='1')
<div style="position:absolute;left:{{(40-$b['width'])/2+($b['left']+$i)*$b['x']}}mm;top:28mm;width:{{$b['x']}}mm;height:{{$b['height']}}mm;background:#000"></div>
@endif
@endforeach
<div style="position:absolute;top:38.2mm;width:100%;text-align:center;font-size:7.6pt;line-height:1;font-weight:bold">{{$b['digits']}}</div>
