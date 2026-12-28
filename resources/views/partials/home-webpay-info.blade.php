@php
    $homeSeller = config('legal.seller', []);
    $homeSellerEmail = $homeSeller['email'] ?? 'info@kotlov.by';
@endphp

<section class="home-webpay flat-spacing" id="payment-and-hours" aria-labelledby="home-webpay-title">
    <div class="container">
        <div class="home-webpay__shell">
            <div class="home-webpay__main">
                <h2 id="home-webpay-title">Как заказать на KOTLOV</h2>
                <ol class="home-webpay__steps">
                    <li><x-heroicon-o-shopping-bag/>Выберите оборудование и магазин в вашем городе.</li>
                    <li><x-heroicon-o-chat-bubble-left-right/>Дождитесь подтверждения наличия, цены и срока получения.</li>
                    <li><x-heroicon-o-truck/>Доставку, самовывоз и рассрочку согласуйте с выбранным магазином до оплаты заказа.</li>
                </ol>
                <div class="home-webpay__actions">
                    @isset($primaryBranch)
                        <a href="#city-branch" class="tf-btn btn-fill">Контакты магазина</a>
                    @else
                        <a href="{{ url('/contacts') }}" class="tf-btn btn-fill">Найти магазин</a>
                    @endisset
                    <a href="{{ url('/dostavka#order-procedure') }}" class="tf-btn btn-white btn-stroke">Правила заказа и оплаты</a>
                </div>
            </div>
            <div class="home-webpay__details">
                <h3>Поддержка KOTLOV</h3>
                <p>Поможем подобрать оборудование и найти магазин.</p>
                <div class="home-webpay__contacts">
                    @unless($cityContact['online_only'] ?? false)
                        @foreach(($homeSeller['phones'] ?? ['+375 (29) 377-70-92', '+375 (33) 377-70-93']) as $phone)
                            <a href="tel:+{{ \App\Services\Telephony\PhoneNumber::normalize($phone) }}"><x-heroicon-o-phone/>{{ $phone }}</a>
                        @endforeach
                    @endunless
                    <a href="mailto:{{ $homeSellerEmail }}"><x-heroicon-o-envelope/>{{ $homeSellerEmail }}</a>
                </div>
                <strong>Онлайн-заказы — круглосуточно, 24/7</strong>
                <p>Магазин ответит в рабочее время.</p>
                <a class="home-webpay__requisites" href="{{ url('/rekvizity') }}">Информация о компании KOTLOV</a>
            </div>
            @if(($currentCity->slug ?? 'minsk') === 'minsk')
                <div class="home-webpay__payment-logos">
                    <h3>Как оплатить заказ</h3>
                    <a href="{{ url('/dostavka#webpay') }}" aria-label="Как оплатить картой через WEBPAY">
                        <img src="{{ asset('assets/images/payment/webpay-payment-systems.png') }}" alt="WEBPAY, Visa, Mastercard и БЕЛКАРТ" width="7944" height="550">
                    </a>
                    <a href="{{ url('/dostavka#erip') }}" aria-label="Как оплатить через ЕРИП">
                        <img src="{{ asset('assets/images/payment/erip-logo-color.svg') }}" alt="Система «Расчёт» ЕРИП" width="1773" height="600">
                    </a>
                </div>
            @endif
        </div>
    </div>
</section>

@once
@push('styles')
<style>
.home-webpay {padding-top:20px}
.home-webpay__shell {display:grid;grid-template-columns:minmax(0,1.8fr) minmax(330px,1fr);gap:28px 5%;align-items:center;padding:clamp(20px,3vw,42px);border:1px solid #e8e8e8;border-radius:20px}
.home-webpay h2 {margin:0;font-size:clamp(27px,3vw,40px);line-height:1.15;letter-spacing:-.03em}
.home-webpay h3 {margin:0;font-size:21px;line-height:1.25;letter-spacing:-.02em}
.home-webpay__steps {margin:24px 0 28px;padding:0;list-style:none;display:grid;gap:14px}
.home-webpay__steps li,.home-webpay__contacts a {display:flex;align-items:flex-start;gap:12px;line-height:1.5}
.home-webpay__steps li {color:#454545;font-size:16px;text-wrap:pretty}
.home-webpay svg {width:21px;height:21px;margin-top:2px;color:var(--primary,#dc4646);flex:none}
.home-webpay__actions {display:flex;flex-wrap:wrap;gap:12px}
.home-webpay__actions .tf-btn {justify-content:center;min-height:48px;padding:12px 22px;margin:0;font-size:15px;line-height:1.35;white-space:normal;text-align:center}
.home-webpay__details {padding:24px 28px;border-radius:14px;background:#f7f7f7}
.home-webpay__details p {margin:5px 0 0;font-size:15px;line-height:1.45;color:#555}
.home-webpay__contacts {display:grid;gap:7px;margin:16px 0;padding-bottom:16px;border-bottom:1px solid #ddd}
.home-webpay__contacts a {width:fit-content;font-weight:600;overflow-wrap:anywhere}
.home-webpay__contacts svg {width:18px;height:18px}
.home-webpay__details strong,.home-webpay__requisites {font-size:14px;line-height:1.45}
.home-webpay__requisites {display:inline-block;margin-top:10px;text-decoration:underline;text-underline-offset:3px}
.home-webpay__payment-logos {grid-column:1/-1;display:grid;grid-template-columns:1fr minmax(0,680px) 140px;gap:24px;align-items:center;border-top:1px solid #e8e8e8;padding-top:24px}
.home-webpay__payment-logos h3 {white-space:nowrap;font-size:18px}
.home-webpay__payment-logos a {display:grid;place-items:center;min-height:48px}
.home-webpay__payment-logos a:last-child {border-left:1px solid #ddd;padding-left:24px}
.home-webpay__payment-logos img {width:100%;height:auto}
.home-webpay__payment-logos a:hover {opacity:.8}
@media(max-width:991px){
    .home-webpay__shell {grid-template-columns:minmax(0,1fr);gap:22px}
    .home-webpay__payment-logos {grid-template-columns:minmax(0,1fr) 110px;gap:14px}
    .home-webpay__payment-logos h3 {grid-column:1/-1}
}
@media(max-width:575px){
    .home-webpay__shell {padding:18px}
    .home-webpay__steps li {font-size:15px}
    .home-webpay__details {padding:18px}
    .home-webpay__actions .tf-btn {width:100%}
    .home-webpay__payment-logos {grid-template-columns:1fr;gap:4px;padding-top:18px;text-align:center}
    .home-webpay__payment-logos a:last-child {border:0;padding:0;width:98px;margin:auto}
}
</style>
@endpush
@endonce
