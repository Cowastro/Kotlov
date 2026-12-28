<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeliveryPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivery_page_explains_special_terms_for_large_and_heavy_goods(): void
    {
        $this->get('/dostavka')
            ->assertOk()
            ->assertSeeInOrder(['id="delivery-methods"', 'id="order-procedure"', 'id="payment-methods"', 'id="returns"'], false)
            ->assertSee(route('evropochta.calculator'))
            ->assertSee('BYN<sup>*</sup>', false)
            ->assertSeeText('Для крупногабаритных товаров и товаров весом свыше 80 кг стоимость и условия доставки согласовываются с продавцом.');
    }

    public function test_delivery_page_shows_the_own_transport_weekly_routes(): void
    {
        $this->get('/dostavka')
            ->assertOk()
            ->assertSeeText('График доставки своим транспортом')
            ->assertSee('id="delivery-route-days"', false)
            ->assertSeeText('Понедельник, среда и пятница')
            ->assertSeeText('Минск и населённые пункты в пределах МКАД-2')
            ->assertSeeText('Вторник')
            ->assertSeeText('Молодечно')
            ->assertSeeText('Четверг')
            ->assertSeeText('Новополоцк')
            ->assertSeeText('Пятница')
            ->assertSeeText('Жодино')
            ->assertDontSeeText('Воложин')
            ->assertDontSeeText('Шарковщина')
            ->assertDontSeeText('Браслав')
            ->assertDontSeeText('Миоры')
            ->assertDontSeeText('Верхнедвинск')
            ->assertDontSeeText('Поставы')
            ->assertDontSeeText('Ружаны')
            ->assertDontSeeText('Клецк')
            ->assertDontSeeText('Ляховичи')
            ->assertDontSeeText('Ганцевичи')
            ->assertSeeText('Минск и населённые пункты в пределах МКАД-2: 10 BYN, от 400 BYN — бесплатно.')
            ->assertSeeText('Города по графику: менее 500 BYN — 30 BYN; от 500 до 999 BYN — 20 BYN; от 1 000 BYN — бесплатно.')
            ->assertDontSeeText('Международная доставка')
            ->assertDontSeeText('ТК КИТ');
    }

    public function test_public_pages_show_round_the_clock_orders_and_consultation_information(): void
    {
        $this->get('/contacts')
            ->assertOk()
            ->assertSeeTextInOrder(['Приём обращений:', 'Заказы онлайн:', 'круглосуточно, 24/7']);

        $this->get('/dostavka')
            ->assertOk()
            ->assertSeeText('Заказы онлайн 24/7')
            ->assertSeeText('Самовывоз: по предварительному согласованию с консультантом')
            ->assertDontSeeText('Пн–Пт: 9:00–18:00');
    }

    public function test_homepage_explains_marketplace_orders_without_universal_payment_promises(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSeeText('Как заказать на KOTLOV')
            ->assertSeeText('согласуйте с выбранным магазином до оплаты заказа')
            ->assertSeeText('Онлайн-заказы — круглосуточно, 24/7')
            ->assertSeeText('Поддержка KOTLOV')
            ->assertSeeInOrder(['home-webpay__actions"', 'Найти магазин', 'Правила заказа и оплаты', 'home-webpay__payment-logos"'], false)
            ->assertDontSeeText('Временно доступны два способа оплаты')
            ->assertSeeInOrder(['/dostavka#webpay', 'assets/images/payment/webpay-payment-systems.png', '/dostavka#erip', 'assets/images/payment/erip-logo-color.svg'], false)
            ->assertSee('/dostavka#order-procedure', false);
    }

    public function test_limited_checkout_keeps_online_instructions_separate_from_available_methods(): void
    {
        config(['shop.limited_payment_mode' => true]);
        $this->get('/dostavka')
            ->assertOk()
            ->assertSeeText('Как оформить заказ')
            ->assertSeeText('Когда и как будет доставлен заказ')
            ->assertSeeText('Наличными при получении')
            ->assertSeeText('Рассрочка 0% до 6 месяцев')
            ->assertSeeText('Доступны наличные при получении или заявка на рассрочку')
            ->assertDontSeeText('Банковской картой')
            ->assertDontSeeText('Безналичный расчёт')
            ->assertDontSeeText('Кредит')
            ->assertDontSeeText('Карта рассрочки «Халва»')
            ->assertSeeText('Сейчас онлайн-оплата при оформлении заказа отключена')
            ->assertSeeInOrder(['id="webpay"', 'id="webpay-title"', 'class="order-steps"', 'Сохраните карт-чек', 'id="erip"', 'id="erip-title"', 'Путь в меню банка', 'KOTLOV.BY', 'class="order-steps"', 'Подтвердите платёж'], false)
            ->assertSeeInOrder(['href="#webpay"', 'href="#erip"', 'id="webpay"', 'Оплатить через WEBPAY', 'id="erip"', 'Введите номер заказа'], false)
            ->assertSee('https://www.webpay.by/', false);
    }

    public function test_limited_regional_store_does_not_advertise_marketplace_payment_methods(): void
    {
        config(['shop.limited_payment_mode' => true]);
        foreach (['partials.home-webpay-info', 'partials.webpay-compliance'] as $view) {
            $this->view($view, ['currentCity' => (object) ['slug' => 'lida']])
                ->assertDontSee('webpay-payment-systems.png')
                ->assertDontSee('erip-logo-color.svg');
        }
    }

    public function test_delivery_page_keeps_online_payment_instructions_when_enabled(): void
    {
        config(['shop.limited_payment_mode' => false]);

        $this->get('/dostavka')
            ->assertOk()
            ->assertSeeInOrder(['id="payment-methods"', 'href="#webpay"', 'href="#erip"', 'id="webpay"', 'id="erip"'], false)
            ->assertSeeText('Карта «Халва»')
            ->assertSeeText(config('shop.terminal_number'));
    }

    public function test_public_checkout_information_uses_san_business_group_as_the_only_seller(): void
    {
        foreach (['/', '/dostavka', '/privacy'] as $path) {
            $this->get($path)
                ->assertOk()
                ->assertSeeText('ООО «СанБизнесГруп»')
                ->assertSeeText('191355768')
                ->assertDontSeeText('ООО «СБГ бай»')
                ->assertDontSeeText('193265863');
        }
    }
}
