@php
    $webpaySeller = config('legal.seller', []);
    $webpayPhones = $webpaySeller['phones'] ?? ['+375 (29) 377-70-92', '+375 (33) 377-70-93'];
    $webpayEmail = $webpaySeller['email'] ?? 'info@kotlov.by';
    $webpaySellerName = $webpaySeller['short_name'] ?? 'ООО «СанБизнесГруп»';
    $webpaySellerUnp = $webpaySeller['unp'] ?? '191355768';
    $limitedPaymentMode = config('shop.limited_payment_mode', true);
    $orderSteps = [
        ['shopping-bag', 'Добавьте товары', 'Выберите товары и количество, затем откройте корзину.'],
        ['clipboard-document-check', 'Проверьте корзину', 'Уточните количество и примените промокод, если он есть.'],
        ['user-circle', 'Оставьте контакты', 'Укажите имя и телефон. Добавьте e-mail для уведомлений.'],
        ['map-pin', 'Выберите, как получить', 'Укажите адрес доставки или выберите отделение Европочты. Для самовывоза согласуйте время.'],
        ['credit-card', 'Выберите оплату', $limitedPaymentMode
            ? 'Доступны наличные при получении или заявка на рассрочку. Для Европочты доступны наложенный платёж при получении и предоплата.'
            : 'Выберите подходящий для вашей доставки способ оплаты.'],
        ['chat-bubble-left-right', 'Дождитесь подтверждения', $limitedPaymentMode
            ? 'Менеджер уточнит наличие, сумму и дату получения, а при необходимости поможет с рассрочкой.'
            : 'Менеджер проверит наличие, состав и сумму. После подтверждения в личном кабинете станет доступна кнопка «Оплатить через WEBPAY».'],
    ];
    if (! $limitedPaymentMode) {
        $orderSteps[] = ['check-circle', 'Оплатите заказ', 'Завершите платёж на защищённой странице WEBPAY и сохраните электронный карт-чек.'];
    }
@endphp

<section id="order-procedure" class="delivery-section" aria-labelledby="delivery-order-title">
    <h2 id="delivery-order-title">Как оформить заказ</h2>
    @include('partials.delivery.steps', ['steps' => $orderSteps])
    <div class="delivery-page__note">
        <x-heroicon-o-information-circle aria-hidden="true"/>
        <p>Статус и подтверждённая сумма заказа видны в личном кабинете. Если указали e-mail, пришлём туда уведомления.</p>
    </div>
</section>

<section class="delivery-section" id="delivery-terms" aria-labelledby="delivery-terms-title">
    <h2 id="delivery-terms-title">{{ $limitedPaymentMode ? 'Когда и как будет доставлен заказ' : 'Когда и как будет доставлен оплаченный заказ' }}</h2>
    <p class="cl-text-2 mb-20">{{ $limitedPaymentMode ? 'Менеджер подтверждает наличие, стоимость и доступный срок получения. Согласованные дата, способ и интервал доставки сохраняются за заказом; изменения дополнительно подтверждаются по телефону или e-mail.' : 'До оплаты менеджер подтверждает наличие, стоимость и доступный срок получения. После оплаты согласованные дата, способ и интервал доставки сохраняются за заказом; изменения дополнительно подтверждаются по телефону или e-mail.' }}</p>
    <div class="delivery-terms-grid">
        <div><strong>Самовывоз</strong><span>После уведомления менеджера о готовности заказа, по предварительно согласованному времени.</span></div>
        <div><strong>Наш транспорт в пределах МКАД-2</strong><span>В согласованные с покупателем дату и интервал после подтверждения наличия{{ $limitedPaymentMode ? '' : ' и оплаты' }}.</span></div>
        <div><strong>Своим транспортом</strong><span>По Минску, в пределах МКАД-2 и городам по регулярному графику. Точную дату и время подтверждает менеджер.</span></div>
        <div><strong>По Беларуси</strong><span>Транспортной компанией. Дата отправки и ориентировочный срок перевозчика сообщаются до оплаты; данные отслеживания — после отправки, если их предоставляет перевозчик.</span></div>
        <div><strong>Европочта</strong><span>Менеджер подтверждает заказ и отправляет его в выбранное отделение. Оплатить заказ можно заранее либо при получении наложенным платежом.</span></div>
    </div>
    <p class="text-caption-01 cl-text-3 mt-16 mb-0">Для крупногабаритных товаров и товаров весом свыше 80 кг стоимость, способ и срок рассчитываются индивидуально и сообщаются покупателю до оплаты.</p>
</section>

@include('pages.delivery-payment-methods')

@if(! $limitedPaymentMode || ($currentCity->slug ?? 'minsk') === 'minsk')
    @if($limitedPaymentMode)
        <div class="delivery-page__note">
            <x-heroicon-o-information-circle aria-hidden="true"/>
            <div>
                <p>Сейчас онлайн-оплата при оформлении заказа отключена. Доступные способы уточните у продавца.</p>
                <nav class="payment-guide__links" aria-label="Инструкции по оплате">
                    <a class="delivery-text-link" href="#webpay">Как оплатить картой через WEBPAY</a>
                    <a class="delivery-text-link" href="#erip">Как оплатить через ЕРИП</a>
                </nav>
            </div>
        </div>
    @endif

    <section class="delivery-section payment-guide" id="webpay" aria-labelledby="webpay-title">
        <div class="payment-guide__header">
            <h2 id="webpay-title">Оплата картой через WEBPAY</h2>
            <a href="https://www.webpay.by/" target="_blank" rel="noopener noreferrer" aria-label="Официальный сайт WEBPAY">
                <img src="{{ asset('assets/images/payment/webpay-payment-systems.png') }}" alt="WEBPAY, Visa, Mastercard и БЕЛКАРТ" width="7944" height="550">
            </a>
        </div>
        @include('partials.delivery.steps', ['steps' => [
            ['shopping-bag', 'Откройте заказ', 'После подтверждения наличия и суммы менеджером откройте заказ в личном кабинете.'],
            ['credit-card', 'Оплатите картой', 'Если доступна кнопка «Оплатить через WEBPAY», нажмите её. Сверьте сумму на странице WEBPAY и введите данные карты.'],
            ['check-circle', 'Сохраните карт-чек', 'Подтвердите платёж в банке, если потребуется. Сохраните чек для сверки с выпиской и проверьте статус заказа.'],
        ]])
        <div class="delivery-payments payment-guide__info">
            <article class="delivery-payment">
                <span class="delivery-page__icon"><x-heroicon-o-lock-closed aria-hidden="true"/></span>
                <div>
                    <h3>Защита данных</h3>
                    <p>Для оплаты используются карты Visa, Mastercard, БЕЛКАРТ и МИР. Сервер WEBPAY принимает номер карты, имя владельца, срок действия и код безопасности по защищённому соединению TLS.</p>
                    <a class="delivery-text-link" href="https://www.webpay.by/" target="_blank" rel="noopener noreferrer">Сайт WEBPAY <x-heroicon-o-arrow-up-right aria-hidden="true"/></a>
                </div>
            </article>
            <article class="delivery-payment">
                <span class="delivery-page__icon"><x-heroicon-o-arrow-uturn-left aria-hidden="true"/></span>
                <div>
                    <h3>Возврат и помощь</h3>
                    <p>Деньги возвращаются на карту, с которой вы оплатили заказ. Если товар не доставили или услугу не оказали, свяжитесь с поддержкой.</p>
                    <div class="payment-guide__links">
                        @foreach($webpayPhones as $phone)
                            <a class="delivery-text-link" href="tel:+{{ \App\Services\Telephony\PhoneNumber::normalize($phone) }}">{{ $phone }}</a>
                        @endforeach
                        <a class="delivery-text-link" href="mailto:{{ $webpayEmail }}">{{ $webpayEmail }}</a>
                    </div>
                </div>
            </article>
        </div>
    </section>

    <section class="delivery-section payment-guide" id="erip" aria-labelledby="erip-title">
        <div class="payment-guide__header">
            <h2 id="erip-title">Оплата через ЕРИП</h2>
            <img class="payment-guide__erip" src="{{ asset('assets/images/payment/erip-logo-color.svg') }}" alt="Система «Расчёт» ЕРИП" width="1773" height="600">
        </div>
        <div class="payment-guide__route">
            <strong>Путь в меню банка</strong>
            <ol>
                @foreach(['Система «Расчёт» (ЕРИП)', 'Интернет-магазины/сервисы', 'A–Z Латинские домены', 'K', 'KOTLOV.BY'] as $item)
                    <li>@unless($loop->first)<x-heroicon-o-chevron-right aria-hidden="true"/>@endunless{{ $item }}</li>
                @endforeach
            </ol>
        </div>
        @include('partials.delivery.steps', ['steps' => [
            ['document-text', 'Получите номер', 'Уточните у продавца, выставлен ли счёт в ЕРИП. Попросите номер заказа для оплаты.'],
            ['device-phone-mobile', 'Введите номер заказа', 'В приложении банка или интернет-банкинге выберите KOTLOV.BY по пути выше. Введите номер и сумму, если она не заполнилась автоматически.'],
            ['check-circle', 'Подтвердите платёж', 'Сверьте получателя, номер заказа и сумму. Подтвердите оплату и сохраните чек.'],
        ]])
        <div class="delivery-page__note">
            <x-heroicon-o-building-library aria-hidden="true"/>
            <p>Также можно оплатить через инфокиоск, банкомат или в кассе банка. В кассе сообщите, что платите через систему «Расчёт» (ЕРИП).</p>
        </div>
    </section>
@endif

@unless($limitedPaymentMode)
<div class="br-line mb-40"></div>

<section class="tf-rte mb-40" id="receipt-sample">
    <span class="compliance-kicker">Подтверждение оплаты</span>
    <h4 class="mb-16">Образец документа, подтверждающего оплату</h4>
    <p class="cl-text-2 mb-24">При реализации потребителю товара (выполнении работы, оказании услуги), в том числе в Интернет-магазине, продавец (исполнитель) обязан выдать ему кассовый (товарный) чек либо иной документ, подтверждающий оплату товара (выполнения работы, оказания услуги) (п. 11 ст. 7 Закона о защите прав потребителей).</p>
    <div class="receipt-sample" aria-label="Образец документа об оплате">
        <span class="receipt-sample__badge">ОБРАЗЕЦ</span>
        <p class="receipt-sample__title">КАРТ-ЧЕК / ПОДТВЕРЖДЕНИЕ ОПЛАТЫ</p>
        <p>{{ $webpaySellerName }}<br>УНП {{ $webpaySellerUnp }}</p>
        <div class="receipt-sample__rule"></div>
        <p>Номер заказа: ORD-SAMPLE-0001<br>Дата и время: ДД.ММ.ГГГГ, ЧЧ:ММ</p>
        <div class="receipt-sample__line"><span>Товар (пример), 1 шт.</span><strong>100,00 BYN</strong></div>
        <div class="receipt-sample__rule"></div>
        <div class="receipt-sample__line receipt-sample__total"><span>ИТОГО</span><strong>100,00 BYN</strong></div>
        <p>Способ оплаты: банковская карта / WEBPAY<br>Статус операции: УСПЕШНО</p>
        <small>Реальный чек содержит реквизиты конкретной операции и направляется платёжной системой после оплаты.</small>
    </div>
</section>
@endunless

@once
@push('styles')
<style>
.compliance-kicker{display:block;margin-bottom:7px;color:#e43d30;font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase}.order-steps{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin:0!important;padding:0!important;counter-reset:step;list-style:none!important}.order-steps li{position:relative;min-height:116px;margin:0!important;padding:20px 20px 18px 68px!important;border:1px solid #e7e7e7;border-radius:14px;background:#fff;counter-increment:step;list-style:none!important}.order-steps li::marker{content:""}.order-steps li:before{position:absolute;top:18px;left:18px;display:grid;width:34px;height:34px;place-items:center;border-radius:50%;background:#111;color:#fff;font-weight:700;content:counter(step)}.order-steps strong,.order-steps span{display:block}.order-steps span{margin-top:5px;color:#666;font-size:14px;line-height:1.55}.delivery-terms-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.delivery-terms-grid>div{padding:20px;border:1px solid #e7e7e7;border-radius:12px;background:#fafafa}.delivery-terms-grid strong,.delivery-terms-grid span{display:block}.delivery-terms-grid span{margin-top:6px;color:#666;font-size:14px;line-height:1.55}.receipt-sample{position:relative;max-width:460px;margin:0 auto;padding:32px;border:1px dashed #9ca3af;border-radius:4px;background:#fff;box-shadow:0 12px 34px rgba(0,0,0,.08);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;color:#202020}.receipt-sample__badge{position:absolute;top:14px;right:14px;padding:4px 8px;border:1px solid #e43d30;border-radius:4px;color:#e43d30;font-size:10px;font-weight:700;letter-spacing:.08em}.receipt-sample__title{padding-right:80px;font-weight:800}.receipt-sample__rule{margin:16px 0;border-top:1px dashed #777}.receipt-sample__line{display:flex;justify-content:space-between;gap:20px}.receipt-sample__total{font-size:18px}.receipt-sample small{display:block;margin-top:18px;color:#696E73;line-height:1.45}
@media(max-width:767px){.order-steps,.delivery-terms-grid{grid-template-columns:1fr}.order-steps li{min-height:0}.receipt-sample{padding:24px 18px}}
</style>
@endpush
@endonce
