@php
    $cardName = trim(preg_replace('/\s+/u',' ',preg_replace('/\b(?:(?:циркуляционный|скважинный|поверхностный|дренажный|многоступенчатый|консольный|моноблочный)\s+насос|насос\s+(?:циркуляционный|скважинный|поверхностный|дренажный)|насос)\b/iu','',$candidate['name']))) ?: $candidate['name'];
    $speed = preg_match('/скорость\s*(\d+)/iu', $candidate['version'] ?? '', $speedMatch) ? 'Скорость '.$speedMatch[1] : null;
    $fit = $candidate['excess'] ? 'Большой запас' : ($candidate['uncertain'] ? 'Проверить точку' : ($candidate['boundary'] ? 'У границы кривой' : (($candidate['status']==='passes' || ($candidate['graph_status']??null)==='passes') ? ($candidate['catalogue_graph']??false ? 'По графику' : 'По паспорту') : ($candidate['status']==='insufficient' ? 'Не хватает H' : ($candidate['status']==='outside' ? 'Вне кривой' : 'Нет данных Q–H')))));
    $shortSpecs = [];
    if(isset($candidate['installation']['power_kw'])) $shortSpecs[] = $candidate['installation']['power_kw'].' кВт';
    if(isset($candidate['filter_values']['length'])) $shortSpecs[] = $candidate['filter_values']['length'].' мм';
    if(isset($candidate['filter_values']['dn'])) $shortSpecs[] = 'DN'.$candidate['filter_values']['dn'];
    if(isset($candidate['installation']['inlet'])) $shortSpecs[] = $candidate['installation']['inlet'];
    if(isset($candidate['installation']['voltage'])) $shortSpecs[] = ['220'=>'1~ 220 В','380'=>'3~ 380 В','three220'=>'3~ 220 В'][$candidate['installation']['voltage']] ?? $candidate['installation']['voltage'];
    if(!$shortSpecs) $shortSpecs = array_slice(array_values($candidate['summary']),0,2);
@endphp
<article class="duty-card" data-duty-card="{{ $candidate['id'] }}" data-product-id="{{ $candidate['product_id'] }}">
    <button type="button" class="duty-select" data-duty-select="{{ $candidate['id'] }}" aria-pressed="{{ ($selected['id']??'')===$candidate['id']?'true':'false' }}">
        <span class="duty-card-top">
            <img src="{{ $candidate['image'] }}" alt="" width="44" height="44" loading="lazy">
            <span class="duty-card-name"><strong title="{{ $candidate['name'] }}">{{ $cardName }}</strong><small>{{ $candidate['sku'] }}<span data-card-version>{{ $speed ? ' · '.$speed : '' }}</span></small></span>
            <span class="duty-offer"><strong>{{ $candidate['price']!==null?number_format($candidate['price'],2,',',' ').' BYN':'Цена по запросу' }}</strong><small class="{{ $candidate['available']?'is-available':'' }}" title="{{ $candidate['stock'] }}">{{ $candidate['stock'] }}</small></span>
        </span>
        <span class="duty-mini-specs">{{ implode(' · ',array_slice(array_unique($shortSpecs),0,3)) }}</span>
        <span class="duty-card-bottom">
            <span data-card-fit class="duty-fit {{ $candidate['excess']||$candidate['uncertain']||$candidate['boundary']||in_array($candidate['status'],['insufficient','outside'],true)?'is-warning':'' }} {{ $candidate['head']===null && $candidate['status']==='unknown'?'is-muted':'' }}" title="{{ $candidate['status_label'] }}. {{ $candidate['source']['note']??'' }}">{{ $fit }}</span>
            <span data-card-metrics>@if($candidate['head']!==null)H {{ number_format($candidate['head'],2,',',' ') }} м <span>·</span> запас <b>{{ $candidate['margin']>=0?'+':'' }}{{ number_format($candidate['margin'],2,',',' ') }} м</b>@endif</span>
        </span>
        @if($candidate['source']['synthetic']??false)<small class="duty-warning">ДЕМО · не для заказа</small>@endif
    </button>
    <a class="duty-product-link" href="{{ $candidate['url'] }}">Товар ↗</a>
</article>
