@extends('layouts.amerce')

@if($products->isEmpty())
    @section('robots', 'noindex, follow')
@endif

@push('styles')
<style>
    .clearance{--red:#e8462f;--ink:#17191d;--muted:#6d737a;--warm:#f5f3ef;--line:#e7e3dc;width:100%;overflow:hidden}
    .clearance__hero{padding:38px 0 48px;background:var(--warm)}
    .clearance__kicker{display:inline-flex;align-items:center;gap:10px;color:var(--red);font-size:13px;font-weight:700;letter-spacing:.08em;text-transform:uppercase}
    .clearance__kicker:before{content:"";width:28px;height:2px;background:currentColor}
    .clearance__hero h1{max-width:860px;font-size:clamp(32px,5vw,60px);line-height:1.02;letter-spacing:-.04em}
    .clearance__lead{max-width:720px;color:var(--muted);font-size:clamp(16px,1.3vw,19px);line-height:1.55}
    .clearance__facts{display:flex;flex-wrap:wrap;gap:10px;margin:22px 0 0;padding:0;list-style:none}
    .clearance__facts li{padding:8px 14px;border-radius:999px;background:#fff;border:1px solid var(--line);font-size:14px;color:var(--ink)}
    .clearance__section{padding:56px 0}
    .clearance__count{margin-bottom:24px;color:var(--muted);font-size:15px}
    .clearance__empty{max-width:640px;padding:32px;border-radius:18px;background:var(--warm);font-size:17px;line-height:1.55}
    .clearance__terms{padding:0 0 56px;color:var(--muted);font-size:14px;line-height:1.6}
    @media(max-width:767px){.clearance__hero{padding:24px 0 32px}.clearance__section{padding:32px 0}.clearance__facts li{font-size:13px}}
</style>
@endpush

@section('content')
<main id="wrapper" class="clearance">
    <section class="clearance__hero">
        <div class="container">
            <div class="breadcrumbs mb-32"><a href="/" class="text-caption-01 link">Главная</a><i class="icon icon-CaretRightThin"></i><a href="/akcii" class="text-caption-01 link">Акции</a><i class="icon icon-CaretRightThin"></i><p class="text-caption-01">Распродажа</p></div>
            <span class="clearance__kicker">Остатки и единичные экземпляры</span>
            <h1 class="mt-20 mb-20">Распродажа</h1>
            <p class="clearance__lead mb-0">Камины, печи и оборудование из остатков и единичных экземпляров по сниженной цене. Каждый экземпляр продаётся один раз: наличие и срок доставки менеджер подтверждает после заявки.</p>
            <ul class="clearance__facts">
                <li>Цены в BYN</li>
                <li>Количество ограничено</li>
                <li>Доставка по Беларуси</li>
            </ul>
        </div>
    </section>

    <section class="clearance__section" id="tovary">
        <div class="container">
            @if($products->isNotEmpty())
                <p class="clearance__count">@php($n = $products->count())
                    {{ $n }} {{ $n % 10 === 1 && $n % 100 !== 11 ? 'позиция' : ($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 10 || $n % 100 >= 20) ? 'позиции' : 'позиций') }} в распродаже</p>
                <div class="tf-grid-layout sm-col-2 lg-col-3 xl-col-4">
                    @foreach($products as $product)
                        @include('partials.product-card', ['product' => $product])
                    @endforeach
                </div>
            @else
                <div class="clearance__empty">
                    Сейчас позиций в распродаже нет. Посмотрите <a href="{{ route('promotions.index') }}" class="link">действующие акции</a> или оставьте заявку — подберём оборудование из наличия.
                </div>
            @endif
        </div>
    </section>

    <section class="clearance__terms">
        <div class="container">
            <p class="mb-8">Цена на сайте — итоговая цена распродажи в белорусских рублях. Зачёркнутая цена указывается только там, где у товара была прежняя розничная цена.</p>
            <p class="mb-0">Экземпляры из распродажи могут отличаться от серийных моделей комплектацией или исполнением — характеристики указаны в карточке. Перед оплатой менеджер подтвердит наличие, состояние и срок доставки.</p>
        </div>
    </section>
</main>
@endsection

@section('title', $title)
@section('description', $description)
@section('canonical', $canonical)
