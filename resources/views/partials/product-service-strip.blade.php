@php $hasProductInstallers = ($installerPlacements ?? collect())->isNotEmpty(); @endphp
<div class="product-service-strip {{ $hasProductInstallers ? 'product-service-strip--with-installer' : '' }}" aria-label="Доставка, установка и гарантия">
    <section class="product-service-strip__item" aria-labelledby="product-service-delivery">
        <div class="product-service-strip__heading">
            @include('partials.product-service-icon', ['serviceIcon' => 'delivery'])
            <h2 id="product-service-delivery">Доставка</h2>
        </div>
        <p>По всей Беларуси.<br>Минск — <strong>1–2 дня</strong>, регионы — <strong>2–5 дней</strong>.</p>
        <a class="product-service-strip__link" href="#delivery-info" data-open-product-tab="delivery-info">Способы и тарифы <span aria-hidden="true">→</span></a>
    </section>
    @if ($hasProductInstallers)
        <div class="product-service-strip__item product-service-strip__installer">
            @include('partials.product-installer-block', ['installerServiceStrip' => true])
        </div>
    @endif
    <section class="product-service-strip__item" aria-labelledby="product-service-warranty">
        <div class="product-service-strip__heading">
            @include('partials.product-service-icon', ['serviceIcon' => 'warranty'])
            <h2 id="product-service-warranty">Гарантия и возврат</h2>
        </div>
        @if ($product->warranty)
            <p>Гарантия: <strong>{{ $product->warranty }}</strong>.</p>
        @endif
        <p>Возврат в течение <strong>14 дней</strong> с момента покупки.</p>
    </section>
</div>

@push('styles')
<link rel="stylesheet" href="{{ asset('css/product-service-strip.css').'?v='.filemtime(public_path('css/product-service-strip.css')) }}">
@endpush
