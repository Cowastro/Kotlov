@php
    $afterHoursService = app(\App\Services\AfterHoursOnline::class);
    $afterHoursOnline = $afterHoursService->active();
    $onlineDiscountDeadline = $afterHoursOnline ? $afterHoursService->discountDeadlineLabel() : null;
    // Only the product page itself (see online-order-promo).
    $onlineDiscountExcludedProduct = request()->route()?->getActionName() === \App\Http\Controllers\ProductController::class.'@show'
        && isset($product)
        && $product instanceof \App\Models\Product
        && ! $product->qualifiesForOnlineOrderDiscount();
@endphp
@unless (! \App\Services\CartCouponService::onlineDiscountIsPublic() || auth()->user()?->isB2B() || $onlineDiscountExcludedProduct)
<aside class="online-order-reminder" data-online-order-reminder hidden aria-live="polite">
    <button type="button" class="online-order-reminder__close" data-online-order-reminder-close aria-label="Закрыть">×</button>
    @if($afterHoursOnline)
    <span class="online-order-reminder__eyebrow">Менеджеры офлайн · заказы 24/7</span>
    <strong class="online-order-reminder__full">Оформите сами — сэкономьте 3%</strong>
    <strong class="online-order-reminder__compact">−3% за онлайн-заказ</strong>
    <p class="online-order-reminder__full">ONLINE3 применится автоматически к участвующим товарам. {{ $onlineDiscountDeadline }}. Заказ обработаем в ближайшее рабочее время.</p>
    <p class="online-order-reminder__compact">−3% автоматически в корзине.<br>{{ $onlineDiscountDeadline }}.</p>
    @else
    <span class="online-order-reminder__eyebrow">Удобно онлайн</span>
    <strong>Итоговая стоимость — в корзине</strong>
    <p class="online-order-reminder__full">Оформите заказ самостоятельно — все доступные условия будут учтены автоматически. Заказы принимаются 24/7.</p>
    <p class="online-order-reminder__compact">Оформляйте онлайн в любое время.</p>
    @endif
    <a href="{{ session('cart', []) ? route('cart') : '/catalog' }}" class="tf-btn animate-btn" data-analytics-event="online_discount_reminder_click">
        {{ session('cart', []) ? 'Завершить оформление' : 'Выбрать товар' }}
    </a>
</aside>

@once
    @push('scripts')
        <script>
            (function () {
                var reminder = document.querySelector('[data-online-order-reminder]');
                if (!reminder || /\/(cart|checkout)(\/|$)/.test(window.location.pathname)) return;

                var storageKey = 'kotlov-online-order-reminder-seen';
                var day = 24 * 60 * 60 * 1000;
                var lastSeen = Number(localStorage.getItem(storageKey) || 0);
                if (Date.now() - lastSeen < day) return;

                var showTimer = window.setTimeout(function () {
                    reminder.hidden = false;
                    requestAnimationFrame(function () { reminder.classList.add('is-visible'); });
                    localStorage.setItem(storageKey, String(Date.now()));
                }, 40000);

                reminder.querySelector('[data-online-order-reminder-close]').addEventListener('click', function () {
                    clearTimeout(showTimer);
                    reminder.classList.remove('is-visible');
                    window.setTimeout(function () { reminder.hidden = true; }, 250);
                });
            })();
        </script>
    @endpush
@endonce
@endunless
