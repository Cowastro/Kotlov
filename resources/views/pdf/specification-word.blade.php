<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>
@foreach([$title, $subtitle, 'Поставщик — '.$seller, 'Покупатель — '.$buyer, 'Счёт № '.$invoice.'. Валюта — BYN.'] as $line)
<w:p><w:pPr><w:keepNext/><w:spacing w:after="80"/></w:pPr><w:r><w:rPr>
@if($loop->first)<w:b/>@endif
<w:sz w:val="{{ $loop->first ? 30 : 21 }}"/></w:rPr><w:t>{{ $line }}</w:t></w:r></w:p>
@endforeach
<w:tbl><w:tblPr><w:tblW w:w="10000" w:type="dxa"/><w:tblBorders>
@foreach(['top','left','bottom','right','insideH','insideV'] as $edge)
<w:{{ $edge }} w:val="single" w:sz="4" w:color="97AABD"/>
@endforeach
</w:tblBorders><w:tblLayout w:type="fixed"/></w:tblPr><w:tblGrid>
@foreach($widths as $width)<w:gridCol w:w="{{ $width*100 }}"/>@endforeach
</w:tblGrid>
@foreach(array_merge([$head],$rows) as $index => $row)
<w:tr><w:trPr><w:cantSplit/>@if(!$index)<w:tblHeader/>@endif</w:trPr>
@foreach($row as $i => $value)
<w:tc><w:tcPr><w:tcW w:w="{{ $widths[$i]*100 }}" w:type="dxa"/>
@if(!$index)<w:shd w:fill="E4EDF4"/>@endif
</w:tcPr><w:p><w:pPr>
@if($index === count($rows))<w:keepNext/>@endif
<w:spacing w:before="45" w:after="45"/><w:jc w:val="{{ $i===1 ? 'left' : 'right' }}"/></w:pPr>
<w:r><w:rPr>@if(!$index)<w:b/>@endif<w:sz w:val="{{ $index ? 18 : 16 }}"/></w:rPr><w:t>{{ $value }}</w:t></w:r></w:p></w:tc>
@endforeach
</w:tr>
@endforeach
</w:tbl>
@foreach(array_filter([$summary,$note,$signatures]) as $i => $line)
<w:p><w:pPr>@if($i<2)<w:keepNext/>@endif<w:spacing w:before="{{ $i===2 ? 320 : 100 }}"/></w:pPr>
<w:r><w:rPr>@if(!$i)<w:b/>@endif<w:sz w:val="{{ $i===1 ? 18 : 22 }}"/></w:rPr><w:t xml:space="preserve">{{ $line }}</w:t></w:r></w:p>
@endforeach
<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="800" w:right="900" w:bottom="800" w:left="1000"/></w:sectPr>
</w:body></w:document>
