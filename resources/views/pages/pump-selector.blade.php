@extends('layouts.amerce')
@section('title', 'Подбор насосов по рабочей точке Q–H | KOTLOV')
@section('robots', 'noindex, follow')
@push('styles')<link rel="stylesheet" href="{{ asset('css/pump-selector.css').'?v='.filemtime(public_path('css/pump-selector.css')) }}">@endpush
@section('content')
<main class="duty" data-duty-selector>
    <nav class="duty-nav"><a href="{{ url('/vodosnabzhenie') }}">← Каталог насосов</a><a href="{{ route('pump-calculator') }}">Расчёт отопления</a>@auth<a href="{{ route('selections.index') }}">Мои подборы</a>@endauth</nav>
    <header class="duty-heading"><div><span class="duty-eyebrow">KOTLOV · инженерный подбор</span><h1>Насос под вашу рабочую точку</h1><p>Задайте расход и напор. Сравните проверенные кривые, а затем сверьте монтаж.</p></div><span class="duty-water">Вода · 50 / 60 Гц</span></header>
    @if($errors->any())<div role="alert" class="duty-alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    <div class="duty-layout">
    <form method="get" action="{{ route('pump-selector') }}" class="duty-panel duty-input">
        <h2>Параметры системы</h2><input type="hidden" name="run" value="1">
        <input type="hidden" data-duty-selected @if($input['selected']) name="selected" @endif value="{{ $input['selected'] }}">
        <label>Тип насоса<select name="tip">@foreach(\App\Support\Catalog\PumpCatalog::SELECTOR_TYPES as $key=>$type)<option value="{{ $key }}" @selected($input['tip']===$key)>{{ $type[0] }}</option>@endforeach</select></label>
        <div class="duty-modes"><label><input type="radio" name="mode" value="direct" @checked($input['mode']==='direct')> Знаю Q/H</label><label><input type="radio" name="mode" value="calculate" @checked($input['mode']==='calculate')> Рассчитать</label></div>
        <div class="duty-method" data-duty-method @if($input['mode']!=='calculate') hidden @endif>
            @if($input['tip']==='circulation')<a href="{{ route('pump-calculator') }}">Рассчитать расход и напор для отопления →</a>@else<strong>Сначала определите потребность системы</strong><p>Q — проектный или измеренный расход. H — перепад высот, требуемое давление и потери в трубах с учётом давления на входе. Нужен гидравлический расчёт контура: одних площади и мощности недостаточно.</p><p>Введите рассчитанные Q и H ниже. Для промышленного контура формулы отопления не используются.</p>@endif
        </div>
        <div class="duty-pair duty-quantities"><label>Расход Q<span class="duty-inline-unit"><input name="q" type="number" step="any" min="0.000001" required value="{{ old('q',$input['q']) }}" placeholder="18"><select name="qunit" aria-label="Единицы расхода"><option value="m3h" @selected($input['qunit']==='m3h')>м³/ч</option><option value="lmin" @selected($input['qunit']==='lmin')>л/мин</option></select></span></label><label>Напор H<span class="duty-inline-unit"><input name="h" type="number" step="any" min="0.000001" required value="{{ old('h',$input['h']) }}" placeholder="62"><select name="hunit" aria-label="Единицы напора"><option value="m" @selected($input['hunit']==='m')>м</option><option value="bar" @selected($input['hunit']==='bar')>бар</option></select></span></label></div>
        <p class="duty-hint">1 бар ≈ 10,197 м воды · ρ = 1000 кг/м³. Для другой жидкости нужен отдельный расчёт.</p>
        <details class="duty-filter-panel" data-duty-filter-panel open><summary>Фильтры и исполнение</summary><div class="duty-filter-grid">
            @foreach(\App\Services\PumpSelectorFilters::fields($input['tip']) as $field=>$label)
            <label>{{ $label }}<select name="{{ $field }}"><option value="">Любое</option>@foreach($facets[$field] as $value=>$name)<option value="{{ $value }}" @selected((string)$input[$field]===(string)$value)>{{ $name }}</option>@endforeach @if(!empty($input[$field]) && !array_key_exists($input[$field],$facets[$field]))<option value="{{ $input[$field] }}" selected>{{ $input[$field] }} · нет данных</option>@endif</select></label>
            @endforeach
            @foreach(\App\Services\PumpSelectorFilters::numericFields($input['tip']) as $field=>[$label])
            <label>{{ $label }}<input name="{{ $field }}" type="number" min="0.000001" step="any" value="{{ $input[$field] }}" placeholder="Без ограничения"></label>
            @endforeach
            <label>Питание<select name="voltage"><option value="">Любое</option>@foreach(['220'=>'1~ 220 В','380'=>'3~ 380 В','three220'=>'3~ 220 В'] as $value=>$label)<option value="{{ $value }}" @selected($input['voltage']===$value)>{{ $label }}</option>@endforeach</select></label>
            <label>Бренд<select name="brand"><option value="">Все бренды</option>@foreach($brands as $brand)<option @selected($input['brand']===$brand)>{{ $brand }}</option>@endforeach @if($input['brand'] && !in_array($input['brand'],$brands,true))<option selected>{{ $input['brand'] }}</option>@endif</select></label>
            <label>Частота<select name="hz">@foreach([50,60] as $hz)<option @selected((int)$input['hz']===$hz) value="{{ $hz }}">{{ $hz }} Гц</option>@endforeach</select></label>
            <label>Мощность от, кВт<input name="power_min" type="number" step="any" min="0" value="{{ $input['power_min'] }}"></label><label>До, кВт<input name="power_max" type="number" step="any" min="0" value="{{ $input['power_max'] }}"></label>
            <label>Запас не более, м<input name="reserve_max" type="number" min="0" step="any" value="{{ $input['reserve_max'] }}" placeholder="Без ограничения"></label>
            <label>Наличие<select name="availability"><option value="">Любое</option><option value="stock" @selected($input['availability']==='stock')>Подтверждено в наличии</option></select></label>
            <label>Сортировка<select name="sort"><option value="duty" @selected($input['sort']==='duty')>По рабочей точке</option><option value="price" @selected($input['sort']==='price')>По цене</option><option value="stock" @selected($input['sort']==='stock')>Сначала в наличии</option></select></label>
        </div></details>
        <input type="hidden" name="hydraulic" value="{{ $input['hydraulic']==='verified'?'verified':'passes' }}"><label class="duty-brand-toggle"><input type="checkbox" name="hydraulic" value="all" data-duty-show-all @checked($input['hydraulic']==='all')> Показать все</label>
        @if(in_array('IMP PUMPS',$brands,true))<input type="hidden" name="include_imp" value="0"><label class="duty-brand-toggle"><input type="checkbox" name="include_imp" value="1" @checked($input['include_imp'])> Показывать IMP PUMPS</label>@endif
        <details @if(collect(['orientation','inlet','outlet'])->contains(fn($key)=>!empty($input[$key]))) open @endif><summary>Дополнительные присоединения</summary>
            @if(in_array($input['tip'],['circulation','monoblock','multistage'],true))<label>Ориентация<select name="orientation"><option value="">Любая</option><option value="horizontal" @selected($input['orientation']==='horizontal')>Горизонтальная</option><option value="vertical" @selected($input['orientation']==='vertical')>Вертикальная</option></select></label>@endif
            <div class="duty-pair"><label>Вход по паспорту<input name="inlet" value="{{ $input['inlet'] }}" placeholder="Например DN50"></label><label>Выход по паспорту<input name="outlet" value="{{ $input['outlet'] }}" placeholder="Например DN32"></label></div>
            <p class="duty-hint">При заданном фильтре неизвестные параметры исключаются. Это ещё не подтверждение монтажной совместимости.</p>
        </details>
        <button class="duty-primary" type="submit">Подобрать насос</button><a class="duty-reset" href="{{ route('pump-selector',['tip'=>$input['tip']]) }}">Сбросить параметры</a>
    </form>
    <section class="duty-panel duty-chart" aria-label="График выбранного насоса"><span class="duty-eyebrow">Характеристика Q–H</span><h2 data-duty-name>{{ $selected['name'] ?? 'Выберите насос из результатов' }}</h2><p data-duty-variant class="duty-hint"></p><div data-duty-speeds class="duty-speeds" role="group" aria-label="Скорости выбранного насоса"></div><div data-duty-plot></div><p data-duty-result class="duty-result" aria-live="polite"></p><details class="duty-mount"><summary>Монтаж сверить · точность расчёта</summary><p>Линейная интерполяция только между точками источника, без продолжения кривой. Максимумы Q и H не являются одной рабочей точкой.</p><p>Сверьте оси и размеры фланцев, крепёж, двигатель и питание, давление, жидкость и температуру по паспорту. Неизвестные параметры не подтверждены.</p></details></section>
    <aside class="duty-panel duty-docs"><h2>Документы артикула</h2><div data-duty-docs></div></aside>
    <section class="duty-results" id="duty-results"><div class="duty-results-title"><div><h2>{{ $input['hydraulic']==='all'?'Все насосы':'Подходят по напору' }} <span>{{ $total }}</span></h2><p>Нажмите на карточку, чтобы переключить график и документы.</p></div>@if($q!==null && $h!==null)<strong>{{ round($q,3) }} м³/ч <span>→</span> {{ round($h,3) }} м</strong>@endif</div>
        @if($input['tip']==='circulation')<p class="duty-hint"><a href="{{ route('pump-calculator') }}">Расчёт циркуляции и сохранение подбора</a></p>@endif
        <div class="duty-sort-tabs" aria-label="Сортировка результатов">@foreach(['duty'=>'По рабочей точке','price'=>'Цена','stock'=>'Сначала в наличии'] as $key=>$label)<a href="{{ request()->fullUrlWithQuery(['sort'=>$key,'selected'=>null,'page'=>null]) }}#duty-results" @if($input['sort']===$key) aria-current="true" @endif>{{ $label }}</a>@endforeach</div>
        <div class="duty-cards">@forelse($candidates as $candidate)@include('partials.pump-duty-card')@empty<div class="duty-panel">@if(($q===null || $h===null) && $input['hydraulic']!=='all')<h3>Введите расход и напор</h3><p>Задайте Q и H, чтобы увидеть насосы с достаточным напором по кривой.</p>@elseif($input['hydraulic']!=='all')<h3>Насосов с достаточным напором не найдено</h3><p>Уточните параметры или включите «Показать все», чтобы увидеть остальные модели.</p>@else<h3>По этим условиям насосов нет</h3><p>Проверьте параметры. Неизвестные технические характеристики не проходят заданный фильтр.</p>@endif</div>@endforelse</div>
        @if($pagination->hasPages())<nav class="duty-pagination" aria-label="Страницы результатов">@if($pagination->onFirstPage())<span>← Назад</span>@else<a href="{{ $pagination->previousPageUrl() }}">← Назад</a>@endif <span>{{ $pagination->firstItem() }}–{{ $pagination->lastItem() }} из {{ $pagination->total() }} · страница {{ $pagination->currentPage() }} / {{ $pagination->lastPage() }}</span> @if($pagination->hasMorePages())<a href="{{ $pagination->nextPageUrl() }}">Далее →</a>@else<span>Далее →</span>@endif</nav>@endif
        <p class="duty-hint">Подбор предварительный. Уточните рабочий диапазон и монтаж по паспорту. Цены показаны розничные; закупочные и партнёрские условия в открытом подборе не раскрываются.</p>
    </section>
    </div>
    <script type="application/json" id="duty-data">{!! json_encode(['candidates'=>$candidates,'selected'=>$selected['id']??null,'q'=>$q,'h'=>$h], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) !!}</script>
</main>
@endsection
@push('scripts')<script src="{{ asset('js/pump-selector.js').'?v='.filemtime(public_path('js/pump-selector.js')) }}" defer></script>@endpush
