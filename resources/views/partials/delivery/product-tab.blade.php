{{-- Вкладка «Доставка и оплата» в карточке товара: тот же блок, что на /dostavka. --}}
<div class="delivery-block">
    <section class="delivery-section delivery-section--first" aria-labelledby="product-delivery-title">
        <h3 class="delivery-block__title" id="product-delivery-title">Способы доставки</h3>
        @include('partials.delivery.methods', ['parcelEstimate' => $parcelEstimate ?? null, 'routesAnchor' => 'product-delivery-route-days'])
    </section>

    @include('pages.delivery-payment-methods', ['paymentHeading' => 'h3', 'paymentSectionId' => 'product-payment-methods'])

    <div class="delivery-block__footer">
        <p><x-heroicon-o-calendar-days aria-hidden="true"/><span><strong>Рассрочка 0% до 6 месяцев:</strong> не для всех товаров и не суммируется с акциями и специальными ценами — участие товара и итоговую цену подтверждает менеджер до оформления.</span></p>
        <div class="delivery-block__links">
            <a class="delivery-text-link" href="{{ route('installment.info') }}">Как оформить рассрочку</a>
            <a class="delivery-text-link" href="{{ url('/dostavka') }}">Доставка, оплата и возврат подробно</a>
        </div>
    </div>
</div>
@once
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/dostavka.css') }}?v={{ filemtime(public_path('assets/css/dostavka.css')) }}">
    @endpush
@endonce
