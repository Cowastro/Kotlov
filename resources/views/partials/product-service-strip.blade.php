@php $hasProductInstallers = ($installerPlacements ?? collect())->isNotEmpty(); @endphp
<div class="product-service-strip {{ $hasProductInstallers ? 'product-service-strip--with-installer' : '' }}" aria-label="Доставка, установка и гарантия">
    <section class="product-service-strip__item" aria-labelledby="product-service-delivery">
        <h2 id="product-service-delivery">Доставка</h2>
        <p>По всей Беларуси.<br>Минск — <strong>1–2 дня</strong>, регионы — <strong>2–5 дней</strong>.</p>
        <a class="product-service-strip__link" href="#delivery-info" data-open-product-tab="delivery-info">Способы и тарифы <span aria-hidden="true">→</span></a>
    </section>
    @if ($hasProductInstallers)
        <div class="product-service-strip__item product-service-strip__installer">
            @include('partials.product-installer-block', ['installerServiceStrip' => true])
        </div>
    @endif
    <section class="product-service-strip__item" aria-labelledby="product-service-warranty">
        <h2 id="product-service-warranty">Гарантия и возврат</h2>
        @if ($product->warranty)
            <p>Гарантия: <strong>{{ $product->warranty }}</strong>.</p>
        @endif
        <p>Возврат в течение <strong>14 дней</strong> с момента покупки.</p>
    </section>
</div>

@push('styles')
<style>
.product-service-strip { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); margin: 28px 0 36px; border: 1px solid #e9e9e7; border-radius: 16px; background: #f8f8f6; }
.product-service-strip--with-installer { grid-template-columns: 1fr 1.25fr 1fr; }
.product-service-strip__item { min-width: 0; padding: 22px 24px; }
.product-service-strip__item + .product-service-strip__item { border-left: 1px solid #e5e5e2; }
.product-service-strip__item h2 { margin: 0 0 10px; font-size: 17px; font-weight: 650; line-height: 1.3; color: #181818; }
.product-service-strip__item p { margin: 0 0 8px; color: #696e73; font-size: 14px; line-height: 1.6; }
.product-service-strip__item strong { color: #303030; font-weight: 600; }
.product-service-strip__link { display: inline-flex; gap: 8px; align-items: center; padding: 4px 0; color: #303030; font-size: 14px; text-decoration: underline; text-underline-offset: 3px; }
.product-service-strip__link:hover { color: #dc4646; }
.product-service-strip__installer .product-installer-block { padding: 0; margin: 0; border: 0; border-radius: 0; background: transparent; }
.product-service-strip__installer .product-installer-block__heading { display: flex; flex-direction: column-reverse; background: transparent; gap: 4px; margin: 0 0 10px; }
.product-service-strip__installer .product-installer-block__title { margin: 0; }
.product-service-strip__installer .product-installer-block__eyebrow { margin: 0; font-size: 12px; line-height: 1.3; }
.product-service-strip__installer .installer-choice-card { grid-template-columns: 36px minmax(0, 1fr) auto; gap: 10px; padding: 10px 0; border-top: 0; }
.product-service-strip__installer .installer-choice-card + .installer-choice-card { border-top: 1px solid #e5e5e2; }
.product-service-strip__installer .installer-choice-card__photo, .product-service-strip__installer .installer-choice-card__placeholder { width: 36px; height: 36px; border-radius: 9px; }
.product-service-strip__installer .installer-choice-card__name { font-size: 14px; }
.product-service-strip__installer .installer-choice-card__meta { margin: 2px 0 0; font-size: 12px; }
.product-service-strip__installer .installer-choice-card__actions { grid-column: auto; }
.product-service-strip__installer .installer-choice-button { min-height: 40px; width: auto; padding: 8px 12px; font-size: 13px; }
.product-service-strip__installer .installer-choice-note { margin: 4px 0 0; font-size: 12px; line-height: 1.45; }
@media (max-width: 991px) {
    .product-service-strip, .product-service-strip--with-installer { grid-template-columns: minmax(0, 1fr); margin: 24px 16px; }
    .product-service-strip__item { padding: 18px; }
    .product-service-strip__item + .product-service-strip__item { border-left: 0; border-top: 1px solid #e5e5e2; }
}
@media (max-width: 359px) {
    .product-service-strip__installer .installer-choice-card { grid-template-columns: 32px minmax(0, 1fr); }
    .product-service-strip__installer .installer-choice-card__actions { grid-column: 2; }
}
</style>
@endpush
