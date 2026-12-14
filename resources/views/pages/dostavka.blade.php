@extends('layouts.amerce')

@section('title', 'Доставка и оплата '.($cityIn ?? 'в Минске').' — котлы, печи, камины | KOTLOV')
@section('description', 'Способы доставки и оплаты KOTLOV: самовывоз в Минске, график поездок по Беларуси, доставка транспортной компанией и тариф Европочты до отделения.')

@section('content')

<main id="wrapper" class="delivery-page">
    <div class="container">
        <nav class="delivery-breadcrumbs" aria-label="Хлебные крошки">
            <a href="{{ url('/') }}">Главная</a>
            <x-heroicon-o-chevron-right aria-hidden="true"/>
            <span aria-current="page">Доставка, оплата и возврат</span>
        </nav>

        <section class="delivery-hero" aria-labelledby="delivery-title">
            <div class="delivery-hero__copy">
                <h1 id="delivery-title">Доставка и оплата</h1>
                <p>Получите заказ в Минске или любом регионе Беларуси. Выберите доставку до адреса, самовывоз со склада или Европочту до отделения.</p>
                <div class="delivery-hero__actions">
                    <a class="delivery-button delivery-button--primary" href="#delivery-methods">
                        Способы доставки <x-heroicon-o-arrow-down aria-hidden="true"/>
                    </a>
                    <a class="delivery-button" href="{{ route('evropochta.calculator') }}">
                        <x-heroicon-o-calculator aria-hidden="true"/> Калькулятор Европочты
                    </a>
                </div>
            </div>
            <img class="delivery-hero__image" src="{{ asset('assets/images/delivery/parcel-loading.webp') }}"
                width="1200" height="800" alt="" fetchpriority="high" decoding="async">
        </section>

        <nav class="delivery-jump-links" aria-label="Разделы страницы">
            <a href="#delivery-methods"><x-heroicon-o-truck aria-hidden="true"/> Доставка</a>
            <a href="#order-procedure"><x-heroicon-o-clipboard-document-list aria-hidden="true"/> Как оформить</a>
            <a href="#payment-methods"><x-heroicon-o-credit-card aria-hidden="true"/> Оплата</a>
            <a href="#returns"><x-heroicon-o-arrow-uturn-left aria-hidden="true"/> Возврат</a>
        </nav>

        <section class="delivery-section" id="delivery-methods" aria-labelledby="delivery-methods-title">
            <h2 id="delivery-methods-title">Способы доставки</h2>
            @include('partials.delivery.methods')
        </section>

        @include('partials.webpay-compliance')

        <section class="delivery-section" id="returns" aria-labelledby="delivery-returns-title">
            <h2 id="delivery-returns-title">Возврат товара</h2>
            <div class="delivery-return">
                <span class="delivery-page__icon"><x-heroicon-o-arrow-uturn-left aria-hidden="true"/></span>
                <div>
                    <p>
                        Потребитель вправе в течение <strong>14 дней</strong> с момента передачи
                        ему непродовольственного товара возвратить товар надлежащего качества или
                        обменять его на аналогичный товар другого размера, формы, габарита,
                        фасона, расцветки или комплектации с перерасчётом разницы в цене.
                    </p>
                    <p>
                        Требование об обмене или возврате товара подлежит удовлетворению, если
                        товар не был в употреблении, сохранены его потребительские свойства и
                        имеются доказательства приобретения товара у данного продавца.
                    </p>
                    <p>Для отдельных товаров надлежащего качества действуют исключения. Если обнаружили недостаток или получили другой товар, укажите это в заявке.</p>
                    <a class="tf-btn btn-white btn-stroke" href="{{ route('customer-returns.index') }}">Условия и заявка на возврат</a>
                </div>
            </div>
        </section>
    </div>
</main>
@endsection

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/dostavka.css') }}?v={{ filemtime(public_path('assets/css/dostavka.css')) }}">
@endpush
