{{--
    Способы доставки — один блок для /dostavka и вкладки «Доставка и оплата» в карточке товара.
    $parcelEstimate: null — ссылка на общий калькулятор Европочты;
                     ['url' => …] — расчёт тарифа для этого товара прямо в блоке;
                     ['message' => …] — почему Европочта для товара недоступна.
--}}
@php
    $delivery = config('shop.delivery_methods', []);
    $money = fn ($amount) => number_format($amount, $amount == (int) $amount ? 0 : 2, ',', ' ').' BYN';
    $parcelEstimate = $parcelEstimate ?? null;
    $routesAnchor = $routesAnchor ?? 'delivery-route-days';
@endphp
<div class="delivery-methods">
    <article class="delivery-method">
        <span class="delivery-page__icon"><x-heroicon-o-home-modern aria-hidden="true"/></span>
        <h3>Минск и МКАД‑2</h3>
        <p class="delivery-method__rate">{{ $money($delivery['courier']['price'] ?? 10) }}<sup>*</sup></p>
        <p>Доставим нашим транспортом до адреса. От {{ $money($delivery['courier']['free_from'] ?? 400) }} — бесплатно.</p>
    </article>
    <article class="delivery-method">
        <span class="delivery-page__icon"><x-heroicon-o-calendar-days aria-hidden="true"/></span>
        <h3>Города по графику</h3>
        <p class="delivery-method__rate">До {{ $money($delivery['own_transport']['price'] ?? 30) }}<sup>*</sup></p>
        <p>Свой транспорт по регулярным маршрутам. От {{ $money($delivery['own_transport']['free_from'] ?? 1000) }} — бесплатно.</p>
        <a class="delivery-text-link" href="#{{ $routesAnchor }}" data-delivery-routes-link>Посмотреть график <x-heroicon-o-arrow-down aria-hidden="true"/></a>
    </article>
    <article class="delivery-method">
        <span class="delivery-page__icon"><x-heroicon-o-truck aria-hidden="true"/></span>
        <h3>Транспортная компания</h3>
        <p class="delivery-method__rate">{{ $money($delivery['transport']['price'] ?? 60) }}<sup>*</sup></p>
        <p>По всей Беларуси. От {{ $money($delivery['transport']['free_from'] ?? 1000) }} — бесплатно. Срок согласует менеджер.</p>
    </article>
    <article class="delivery-method">
        <span class="delivery-page__icon"><x-heroicon-o-building-storefront aria-hidden="true"/></span>
        <h3>Самовывоз в Минске</h3>
        <p class="delivery-method__rate">Бесплатно</p>
        <p>{{ $delivery['pickup']['address'] ?? 'г. Минск, ул. Селицкого, д. 23/10' }}</p>
        <p>Самовывоз: {{ $delivery['pickup']['work_time'] ?? 'по предварительному согласованию с консультантом' }}.</p>
    </article>
    <article class="delivery-method delivery-method--parcel">
        <span class="delivery-page__icon"><x-heroicon-o-cube aria-hidden="true"/></span>
        <div>
            <h3>Европочта до отделения</h3>
            @if (isset($parcelEstimate['url']))
                <p>Этот товар можно отправить Европочтой. Выберите своё отделение — покажем тариф доставки одной штуки. Оплата при получении или предоплата на расчётный счёт.</p>
                <p class="delivery-parcel-origin"><x-heroicon-o-lock-closed aria-hidden="true"/> Отправляем из: {{ config('services.evropochta.checkout_origin_label') }}</p>
                <details class="delivery-parcel-estimate" data-product-delivery="{{ $parcelEstimate['url'] }}">
                    <summary class="delivery-button delivery-button--primary"><x-heroicon-o-calculator aria-hidden="true"/> Рассчитать Европочту до отделения</summary>
                    <div class="mt-3" data-product-picker hidden>
                        @include('partials.evropochta-branch-picker', ['branches' => [], 'branchId' => ''])
                    </div>
                    <p class="mt-2 fw-medium" data-product-rate role="status"></p>
                    <button type="button" class="delivery-text-link" data-product-retry hidden>Повторить расчёт</button>
                </details>
            @elseif (isset($parcelEstimate['message']))
                <p>{{ $parcelEstimate['message'] }} Подберём другой способ: доставку нашим транспортом или транспортной компанией.</p>
            @else
                <p>Для одного или нескольких товаров с подтверждёнными весом и размерами, если они помещаются в одну коробку. В оформлении доступны стандартные посылки до {{ \App\Services\Shipping\EvropochtaCheckout::MAX_CHECKOUT_WEIGHT }} кг в регионы.</p>
                <p>Выберите отделение и проверьте тариф. Доступны наложенный платёж при получении и предоплата на расчётный счёт.</p>
            @endif
        </div>
        @unless (isset($parcelEstimate['url']))
            <a class="delivery-button {{ isset($parcelEstimate['message']) ? '' : 'delivery-button--primary' }}" href="{{ route('evropochta.calculator') }}">
                <x-heroicon-o-calculator aria-hidden="true"/> Калькулятор Европочты
            </a>
        @endunless
    </article>
</div>

<div class="delivery-routes">
    @include('partials.own-transport-schedule', ['collapsible' => true, 'routesAnchor' => $routesAnchor])
</div>

<div class="delivery-page__note">
    <x-heroicon-o-information-circle aria-hidden="true"/>
    <div>
        <p><strong>*</strong> Для крупногабаритных товаров и товаров весом свыше 80 кг стоимость и условия доставки согласовываются с продавцом.</p>
        <p>Доставка камней для бани — платная при любой сумме заказа.</p>
    </div>
</div>

@if (isset($parcelEstimate['url']))
    @once
        @push('scripts')
            <script src="{{ asset('assets/js/product-delivery-estimate.js') }}?v={{ filemtime(public_path('assets/js/product-delivery-estimate.js')) }}"></script>
        @endpush
    @endonce
@endif
