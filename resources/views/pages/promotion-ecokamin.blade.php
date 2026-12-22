@extends('layouts.amerce')

@push('styles')
<style>
    .eco-promo{--red:#DC4646;--ink:#101010;--muted:#696E73;--warm:#f5f3ef;--line:#e7e3dc;width:100%;overflow-x:clip}
    .eco-promo__hero{padding:38px 0 64px;background:var(--warm)}
    .eco-promo__kicker{display:inline-flex;align-items:center;gap:10px;color:var(--red);font-size:13px;font-weight:700;letter-spacing:.08em;text-transform:uppercase}
    .eco-promo__kicker:before{content:"";width:28px;height:2px;background:currentColor}
    .eco-promo__hero h1{max-width:860px;font-size:clamp(36px,5vw,68px);line-height:1;letter-spacing:-.05em}
    .eco-promo__lead{max-width:720px;color:var(--muted);font-size:clamp(17px,1.35vw,20px);line-height:1.55}
    .eco-promo__deadline{display:inline-flex;margin-top:22px;padding:10px 16px;border-radius:999px;background:var(--ink);color:#fff;font-weight:600}
    .eco-promo__banners{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:36px}
    .eco-promo__banners a{display:block;overflow:hidden;border-radius:18px;box-shadow:0 18px 44px rgba(17,19,22,.12)}
    .eco-promo__banners img{display:block;width:100%;height:auto;transition:transform .4s}
    .eco-promo__banners a:hover img{transform:scale(1.02)}
    .eco-promo__section{padding:72px 0}
    .eco-promo__section--alt{background:var(--warm)}
    .eco-promo__head{display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:16px;margin-bottom:32px}
    .eco-promo__head h2{margin:12px 0 0;font-size:clamp(28px,3vw,42px);letter-spacing:-.03em}
    .eco-promo__badge{padding:8px 14px;border-radius:999px;background:var(--red);color:#fff;font-weight:700}
    .eco-promo__terms{padding:56px 0;color:var(--muted);font-size:14px;line-height:1.6}
    .eco-promo__series{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,560px);gap:28px;align-items:center;margin-bottom:36px}
    .eco-promo__series img{display:block;width:100%;height:auto;border-radius:18px;box-shadow:0 18px 44px rgba(17,19,22,.12)}
    .eco-promo__series ul{margin:0;padding:0;list-style:none;color:var(--ink);font-size:17px;line-height:1.5}
    .eco-promo__series li{padding:10px 0;border-bottom:1px solid var(--line)}
    .eco-promo__series b{color:var(--red)}
    .eco-filter{position:relative;z-index:30;padding:14px 0 12px;background:rgba(255,255,255,.96);backdrop-filter:blur(8px);border-bottom:1px solid var(--line);box-shadow:0 10px 24px rgba(17,19,22,.06)}
    .eco-filter.is-fixed{position:fixed;top:0;left:0;right:0}
    .eco-filter__row{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px}
    .eco-filter__types,.eco-filter__series{display:flex;gap:8px;overflow-x:auto;scrollbar-width:none;-webkit-overflow-scrolling:touch}
    .eco-filter__types::-webkit-scrollbar,.eco-filter__series::-webkit-scrollbar{display:none}
    .eco-filter__series{margin-top:10px}
    .eco-filter button.eco-chip{flex:0 0 auto;display:inline-flex;align-items:center;gap:6px;padding:9px 16px;border:1px solid var(--line);border-radius:999px;background:#fff;color:var(--ink);font-size:15px;font-weight:600;line-height:1.2;white-space:nowrap;transition:background .2s,border-color .2s,color .2s}
    .eco-filter button.eco-chip span{color:var(--muted);font-weight:500;font-size:13px}
    .eco-filter button.eco-chip:hover{border-color:var(--ink)}
    .eco-filter button.eco-chip.is-active{background:var(--ink);border-color:var(--ink);color:#fff}
    .eco-filter button.eco-chip.is-active span{color:rgba(255,255,255,.7)}
    .eco-filter__series button.eco-chip{padding:6px 12px;font-size:14px;font-weight:500}
    .eco-filter__series button.eco-chip.is-active{background:var(--red);border-color:var(--red)}
    .eco-filter__tools{display:flex;align-items:center;gap:14px}
    .eco-filter__stock{display:inline-flex;align-items:center;gap:8px;margin:0;font-size:15px;font-weight:600;white-space:nowrap;cursor:pointer}
    .eco-filter__stock input{width:18px;height:18px;accent-color:var(--red)}
    .eco-filter__sort{height:40px;padding:0 34px 0 14px;border:1px solid var(--line);border-radius:999px;background-color:#fff;font-size:15px}
    .eco-filter__empty{margin:24px 0 0;font-size:17px;text-align:center}
    .eco-filter__empty button{color:var(--red);font-weight:600;text-decoration:underline;background:none;border:0;padding:0}
    .eco-promo__item[hidden],.eco-promo__section[hidden]{display:none!important}
    @media(max-width:991px){.eco-promo__series{grid-template-columns:1fr}}
    @media(max-width:767px){.eco-filter{padding:8px 0}.eco-filter__row{gap:8px}.eco-filter__tools{width:100%;justify-content:space-between}.eco-filter button.eco-chip{padding:7px 12px;font-size:14px}.eco-filter__series{margin-top:8px}.eco-filter__series button.eco-chip{padding:5px 10px;font-size:13px}.eco-filter__sort{height:34px;font-size:14px;width:auto}.eco-filter__stock{font-size:14px}}
    @media(max-width:767px){.eco-promo__banners{grid-template-columns:1fr}.eco-promo__section{padding:52px 0}}
</style>
@endpush

@section('content')
<main id="wrapper" class="eco-promo">
    <section class="eco-promo__hero">
        <div class="container">
            <div class="breadcrumbs mb-32"><a href="/" class="text-caption-01 link">Главная</a><i class="icon icon-CaretRightThin"></i><a href="/akcii" class="text-caption-01 link">Акции</a><i class="icon icon-CaretRightThin"></i><p class="text-caption-01">Акция ЭкоКамин</p></div>
            <span class="eco-promo__kicker">Акция производителя ЭкоКамин</span>
            <h1 class="mt-20 mb-20">Скидки до 30% на&nbsp;камины, топки и&nbsp;печи-камины ЭкоКамин</h1>
            <p class="eco-promo__lead mb-0">−25% на камины Мадрид Гигант, Мюнхен Гигант и Родос 800/900, на печь-камин Деревенька и на топки Вега и Дельта с белым шамотом из наличия; −30% на угловые левые камины Прага из наличия; −28% на угловые топки Дельта из наличия; −20% на остальные топки Дельта и Вега, камины Мадрид, Рио, Крит, Эклипс, Прага, Аляска; Альфа −25% с белым и −15% с чёрным шамотом; −15% на камины Мюнхен, Три стекла, Панорама и печи-камины Бавария; Primo 700 по акционной цене. Цены на сайте уже со скидкой.</p>
            <span class="eco-promo__deadline">Акция продлена до {{ $endsAt->format('d.m.Y') }} включительно</span>
            <div class="eco-promo__banners">
                <a href="#kaminy" aria-label="Скидка 25% на камины Мадрид Гигант, Мюнхен Гигант и Родос"><img loading="eager" width="1000" height="300" src="{{ asset('img/promotions/ecokamin-2026-12/gigant.webp') }}" alt="Акция ЭкоКамин: скидка 25% на камины Мадрид на дровнике Гигант, Мюнхен Гигант, Родос 800 и 900"></a>
                <a href="#topki" aria-label="Скидки до 28% на топки Вега и Дельта"><img loading="eager" width="1000" height="300" src="{{ asset('img/promotions/ecokamin-2026-12/topki.webp') }}" alt="Акция ЭкоКамин: топки Вега и Дельта −25% с белым шамотом из наличия, угловые Дельта −28%, остальные −20%"></a>
                <a href="#kaminy" aria-label="Скидка 30% на угловые левые камины Прага"><img loading="lazy" width="1000" height="300" src="{{ asset('img/promotions/ecokamin-2026-12/kaminy.webp') }}" alt="Акция ЭкоКамин: −30% на угловые левые камины Прага из наличия, −20% на Мадрид, Рио, Крит, Эклипс, Прага, Аляска, −15% на Мюнхен и Три стекла"></a>
                <a href="#bavaria" aria-label="Скидка 25% на Деревеньку и 15% на печи-камины Бавария"><img loading="lazy" width="1000" height="300" src="{{ asset('img/promotions/ecokamin-2026-12/bavaria.webp') }}" alt="Акция ЭкоКамин: −25% на печь-камин Деревенька, −15% на все печи-камины Бавария"></a>
            </div>
        </div>
    </section>

    @include('partials.ecokamin-gift-promo')

    @php
        $ecoGroups = ['topki' => ['Каминные топки', $fireboxProducts], 'kaminy' => ['Камины', $fireplaceProducts], 'bavaria' => ['Печи-камины', $bavariaProducts]];
        $ecoSeries = [];
        foreach ($ecoGroups as $ecoType => [$ecoLabel, $ecoList]) {
            foreach ($ecoList as $ecoProduct) {
                $ecoName = \App\Support\Promotions\EcokaminPromotion::filterSeriesOf($ecoProduct);
                $ecoSeries[$ecoName] ??= ['count' => 0, 'types' => []];
                $ecoSeries[$ecoName]['count']++;
                $ecoSeries[$ecoName]['types'][$ecoType] = true;
            }
        }
        $ecoSeriesOrder = array_values(\App\Support\Promotions\EcokaminPromotion::FILTER_SERIES);
        uksort($ecoSeries, fn ($a, $b) => (array_search($a, $ecoSeriesOrder, true) === false ? 99 : array_search($a, $ecoSeriesOrder, true)) <=> (array_search($b, $ecoSeriesOrder, true) === false ? 99 : array_search($b, $ecoSeriesOrder, true)));
        $ecoTotal = $fireboxProducts->count() + $fireplaceProducts->count() + $bavariaProducts->count();
        $ecoItem = function ($product, string $type): string {
            $inStock = $product->effectiveAvailabilityStatus() === \App\Models\Product::AVAILABILITY_IN_STOCK;
            return 'class="eco-promo__item" data-type="'.$type.'" data-series="'.e(\App\Support\Promotions\EcokaminPromotion::filterSeriesOf($product)).'" data-price="'.(float) $product->price.'" data-discount="'.(int) ($product->discount_percent ?? 0).'" data-stock="'.($inStock ? 1 : 0).'"';
        };
    @endphp
    <div data-eco-filter-spot></div>
    <div class="eco-filter" id="eco-filter" data-eco-filter>
        <div class="container">
            <div class="eco-filter__row">
                <div class="eco-filter__types" role="group" aria-label="Вид товара">
                    <button type="button" class="eco-chip is-active" data-filter-type="all" aria-pressed="true">Все <span>{{ $ecoTotal }}</span></button>
                    @foreach($ecoGroups as $ecoType => [$ecoLabel, $ecoList])
                        @if($ecoList->isNotEmpty())
                        <button type="button" class="eco-chip" data-filter-type="{{ $ecoType }}" aria-pressed="false">{{ $ecoLabel }} <span>{{ $ecoList->count() }}</span></button>
                        @endif
                    @endforeach
                </div>
                <div class="eco-filter__tools">
                    <label class="eco-filter__stock"><input type="checkbox" data-filter-stock> В наличии</label>
                    <select class="eco-filter__sort" data-filter-sort aria-label="Сортировка">
                        <option value="">По порядку</option>
                        <option value="price-asc">Сначала дешевле</option>
                        <option value="price-desc">Сначала дороже</option>
                        <option value="discount">Больше скидка</option>
                    </select>
                </div>
            </div>
            <div class="eco-filter__series" role="group" aria-label="Серия">
                @foreach($ecoSeries as $ecoName => $ecoInfo)
                    <button type="button" class="eco-chip" data-filter-series="{{ $ecoName }}" data-series-types="{{ implode(' ', array_keys($ecoInfo['types'])) }}" aria-pressed="false">{{ $ecoName }} <span>{{ $ecoInfo['count'] }}</span></button>
                @endforeach
            </div>
        </div>
    </div>
    <div class="container"><p class="eco-filter__empty" data-filter-empty hidden>Ничего не нашлось. <button type="button" data-filter-reset>Сбросить фильтры</button></p></div>

    @if($fireboxProducts->isNotEmpty())
    <section class="eco-promo__section" id="topki" data-eco-section="topki">
        <span id="delta"></span>
        <div class="container">
            <div class="eco-promo__head">
                <div><span class="eco-promo__kicker">Каминные топки</span><h2>Дельта, Вега, Альфа и Primo 700</h2></div>
                <span class="eco-promo__badge">до −28%</span>
            </div>
            <div class="eco-promo__series">
                <ul>
                    <li>Топки Вега и Дельта с белым шамотом без шибера из наличия — <b>−25%</b></li>
                    <li>Угловые топки Дельта 800/1000 из наличия — <b>−28%</b></li>
                    <li>Остальные топки Дельта и Вега — <b>−20%</b></li>
                    <li>Топки Альфа — <b>−25%</b> с белым шамотом, <b>−15%</b> с чёрным</li>
                    <li>Чугунная топка Primo 700 — акционная цена, решётка-гриль в подарок</li>
                </ul>
                <img loading="lazy" width="1280" height="720" src="{{ asset('img/promotions/ecokamin-2026-11/alfa.webp') }}" alt="Акция ЭкоКамин: скидка на все топки серии Альфа — 25% с белым шамотом, 15% с чёрным">
            </div>
            <div class="tf-grid-layout sm-col-2 lg-col-3 xl-col-4">
                @foreach($fireboxProducts as $product)
                    <div {!! $ecoItem($product, 'topki') !!}>@include('partials.product-card', ['product' => $product])</div>
                @endforeach
            </div>
        </div>
    </section>
    @endif

    @if($fireplaceProducts->isNotEmpty())
    <section class="eco-promo__section eco-promo__section--alt" id="kaminy" data-eco-section="kaminy">
        <div class="container">
            <div class="eco-promo__head">
                <div><span class="eco-promo__kicker">Камины</span><h2>Мадрид и Мюнхен Гигант, Родос, Прага, Рио, Крит, Эклипс, Мюнхен, Три стекла</h2></div>
                <span class="eco-promo__badge">−30% / −25% / −20% / −15%</span>
            </div>
            <div class="tf-grid-layout sm-col-2 lg-col-3 xl-col-4">
                @foreach($fireplaceProducts as $product)
                    <div {!! $ecoItem($product, 'kaminy') !!}>@include('partials.product-card', ['product' => $product])</div>
                @endforeach
            </div>
        </div>
    </section>
    @endif

    @if($bavariaProducts->isNotEmpty())
    <section class="eco-promo__section" id="bavaria" data-eco-section="bavaria">
        <div class="container">
            <div class="eco-promo__head">
                <div><span class="eco-promo__kicker">Печи-камины</span><h2>Деревенька и все печи-камины Бавария</h2></div>
                <span class="eco-promo__badge">−25% / −15%</span>
            </div>
            <div class="tf-grid-layout sm-col-2 lg-col-3 xl-col-4">
                @foreach($bavariaProducts as $product)
                    <div {!! $ecoItem($product, 'bavaria') !!}>@include('partials.product-card', ['product' => $product])</div>
                @endforeach
            </div>
        </div>
    </section>
    @endif

    <section class="eco-promo__terms" data-eco-filter-end>
        <div class="container">
            <p class="mb-8">Акция производителя ЭкоКамин действует до {{ $endsAt->format('d.m.Y') }} включительно или до окончания товара. Скидка уже учтена в цене на сайте: зачёркнутая цена — обычная розничная.</p>
            <p class="mb-0">Подберём топку или камин под помещение и дымоход, рассчитаем облицовку и монтаж. Наличие и сроки поставки уточняйте у менеджера.</p>
        </div>
    </section>
</main>
@endsection


@push('scripts')
<script>
(function () {
    var bar = document.querySelector('[data-eco-filter]');
    if (!bar) return;
    var items = Array.prototype.slice.call(document.querySelectorAll('.eco-promo__item'));
    items.forEach(function (el, i) { el.dataset.order = i; });
    var sections = document.querySelectorAll('[data-eco-section]');
    var typeBtns = bar.querySelectorAll('[data-filter-type]');
    var seriesBtns = bar.querySelectorAll('[data-filter-series]');
    var stock = bar.querySelector('[data-filter-stock]');
    var sort = bar.querySelector('[data-filter-sort]');
    var empty = document.querySelector('[data-filter-empty]');
    var state = { type: 'all', series: '' };
    // The site's body has overflow-x:hidden, which breaks position:sticky: pin the bar with JS instead.
    var spot = document.querySelector('[data-eco-filter-spot]');
    var stop = document.querySelector('[data-eco-filter-end]');
    function pin() {
        var start = spot.getBoundingClientRect().top;
        var end = stop.getBoundingClientRect().top - bar.offsetHeight;
        var fixed = start < 0 && end > 0;
        if (fixed !== bar.classList.contains('is-fixed')) {
            spot.style.height = fixed ? bar.offsetHeight + 'px' : '';
            bar.classList.toggle('is-fixed', fixed);
        }
    }
    window.addEventListener('scroll', pin, { passive: true });
    window.addEventListener('resize', pin);

    function press(btns, test) {
        btns.forEach(function (b) { var on = test(b); b.classList.toggle('is-active', on); b.setAttribute('aria-pressed', on ? 'true' : 'false'); });
    }
    function apply() {
        press(typeBtns, function (b) { return b.dataset.filterType === state.type; });
        seriesBtns.forEach(function (b) { b.hidden = state.type !== 'all' && b.dataset.seriesTypes.split(' ').indexOf(state.type) === -1; });
        press(seriesBtns, function (b) { return b.dataset.filterSeries === state.series; });
        var shown = 0;
        items.forEach(function (el) {
            var ok = (state.type === 'all' || el.dataset.type === state.type)
                && (!state.series || el.dataset.series === state.series)
                && (!stock.checked || el.dataset.stock === '1');
            el.hidden = !ok;
            if (ok) shown++;
        });
        sections.forEach(function (sec) { sec.hidden = !sec.querySelector('.eco-promo__item:not([hidden])'); });
        empty.hidden = shown > 0;
        var key = sort.value;
        sections.forEach(function (sec) {
            var grid = sec.querySelector('.tf-grid-layout');
            var list = Array.prototype.slice.call(grid.querySelectorAll(':scope > .eco-promo__item'));
            list.sort(function (a, b) {
                if (key === 'price-asc') return a.dataset.price - b.dataset.price;
                if (key === 'price-desc') return b.dataset.price - a.dataset.price;
                if (key === 'discount') return (b.dataset.discount - a.dataset.discount) || (a.dataset.price - b.dataset.price);
                return a.dataset.order - b.dataset.order;
            }).forEach(function (el) { grid.appendChild(el); });
        });
    }
    function barTop() { return spot.getBoundingClientRect().top + window.pageYOffset; }
    function toBar() {
        if (window.pageYOffset > barTop()) window.scrollTo({ top: barTop(), behavior: 'smooth' });
    }
    typeBtns.forEach(function (b) { b.addEventListener('click', function () {
        state.type = b.dataset.filterType;
        if (state.series && state.type !== 'all') {
            var sb = bar.querySelector('[data-filter-series="' + state.series + '"]');
            if (sb && sb.dataset.seriesTypes.split(' ').indexOf(state.type) === -1) state.series = '';
        }
        apply(); toBar();
        history.replaceState(null, '', state.type === 'all' ? location.pathname + location.search : '#' + state.type);
    }); });
    seriesBtns.forEach(function (b) { b.addEventListener('click', function () {
        state.series = state.series === b.dataset.filterSeries ? '' : b.dataset.filterSeries;
        apply(); toBar();
    }); });
    stock.addEventListener('change', apply);
    sort.addEventListener('change', apply);
    document.querySelector('[data-filter-reset]').addEventListener('click', function () {
        state = { type: 'all', series: '' }; stock.checked = false; sort.value = ''; apply();
        history.replaceState(null, '', location.pathname + location.search);
    });
    function fromHash(scroll) {
        var h = (location.hash || '').replace('#', '');
        if (h === 'delta') { state.type = 'topki'; state.series = 'Дельта'; }
        else if (['topki', 'kaminy', 'bavaria'].indexOf(h) !== -1 && bar.querySelector('[data-filter-type="' + h + '"]')) { state.type = h; state.series = ''; }
        else return;
        apply();
        if (scroll) window.scrollTo({ top: barTop(), behavior: 'smooth' });
    }
    window.addEventListener('hashchange', function () { fromHash(true); });
    fromHash(false);
    apply();
    pin();
    if (location.hash) window.addEventListener('load', function () { fromHash(true); });
})();
</script>
@endpush

@section('title', $title)
@section('description', $description)
@section('canonical', $canonical)
