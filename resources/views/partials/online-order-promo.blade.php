@php
    $afterHoursOnline = app(\App\Services\AfterHoursOnline::class)->active();
    // Only the product page itself: on listings @extends passes the last
    // loop variable $product to the layout, which must not hide the banner.
    $onlineDiscountExcludedProduct = request()->route()?->getActionName() === \App\Http\Controllers\ProductController::class.'@show'
        && isset($product)
        && $product instanceof \App\Models\Product
        && ! $product->qualifiesForOnlineOrderDiscount();
@endphp
@unless (! \App\Services\CartCouponService::onlineDiscountIsPublic() || auth()->user()?->isB2B() || $onlineDiscountExcludedProduct)
<aside class="online-order-promo{{ $afterHoursOnline ? ' online-order-promo--after-hours' : '' }}" aria-label="{{ $afterHoursOnline ? 'Скидка за самостоятельный заказ' : 'Специальные условия онлайн-оформления' }}">
    <div class="container online-order-promo__inner">
        <div class="online-order-promo__text">
            @if($afterHoursOnline)
            <strong class="online-order-promo__title-full">−3% за самостоятельный заказ онлайн</strong>
            <strong class="online-order-promo__title-compact">−3% за онлайн-заказ</strong>
            <span class="online-order-promo__details-full">Вы оформляете заказ без менеджера — мы экономим время на оформлении и снижаем вашу цену.</span>
            <small class="online-order-promo__details-full">ONLINE3 применяется в корзине автоматически к участвующим товарам. Заказ обработаем в рабочее время.</small>
            <small class="online-order-promo__details-compact">Скидка в корзине на участвующие товары</small>
            @else
            <strong>Специальные условия онлайн</strong>
            <span>Оформляйте через корзину в любое время — итоговая стоимость рассчитывается в корзине. Условия зависят от товара.</span>
            @endif
        </div>
        <a href="{{ route('cart') }}" class="online-order-promo__code" aria-label="Перейти в корзину и узнать итоговую стоимость">
            @if($afterHoursOnline)<span>Промокод</span><strong>ONLINE3</strong><small>В корзину →</small>@else<strong>Узнать стоимость</strong>@endif
        </a>
    </div>
</aside>
@endunless
