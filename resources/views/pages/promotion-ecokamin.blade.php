@extends('layouts.amerce')

@push('styles')
<style>
    .eco-promo{--red:#DC4646;--ink:#101010;--muted:#696E73;--warm:#f5f3ef;--line:#e7e3dc;width:100%;overflow:hidden}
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
    @media(max-width:991px){.eco-promo__series{grid-template-columns:1fr}}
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

    @if($fireboxProducts->isNotEmpty())
    <section class="eco-promo__section" id="topki">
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
                    @include('partials.product-card', ['product' => $product])
                @endforeach
            </div>
        </div>
    </section>
    @endif

    @if($fireplaceProducts->isNotEmpty())
    <section class="eco-promo__section eco-promo__section--alt" id="kaminy">
        <div class="container">
            <div class="eco-promo__head">
                <div><span class="eco-promo__kicker">Камины</span><h2>Мадрид и Мюнхен Гигант, Родос, Прага, Рио, Крит, Эклипс, Мюнхен, Три стекла</h2></div>
                <span class="eco-promo__badge">−30% / −25% / −20% / −15%</span>
            </div>
            <div class="tf-grid-layout sm-col-2 lg-col-3 xl-col-4">
                @foreach($fireplaceProducts as $product)
                    @include('partials.product-card', ['product' => $product])
                @endforeach
            </div>
        </div>
    </section>
    @endif

    @if($bavariaProducts->isNotEmpty())
    <section class="eco-promo__section" id="bavaria">
        <div class="container">
            <div class="eco-promo__head">
                <div><span class="eco-promo__kicker">Печи-камины</span><h2>Деревенька и все печи-камины Бавария</h2></div>
                <span class="eco-promo__badge">−25% / −15%</span>
            </div>
            <div class="tf-grid-layout sm-col-2 lg-col-3 xl-col-4">
                @foreach($bavariaProducts as $product)
                    @include('partials.product-card', ['product' => $product])
                @endforeach
            </div>
        </div>
    </section>
    @endif

    <section class="eco-promo__terms">
        <div class="container">
            <p class="mb-8">Акция производителя ЭкоКамин действует до {{ $endsAt->format('d.m.Y') }} включительно или до окончания товара. Скидка уже учтена в цене на сайте: зачёркнутая цена — обычная розничная.</p>
            <p class="mb-0">Подберём топку или камин под помещение и дымоход, рассчитаем облицовку и монтаж. Наличие и сроки поставки уточняйте у менеджера.</p>
        </div>
    </section>
</main>
@endsection

@section('title', $title)
@section('description', $description)
@section('canonical', $canonical)
