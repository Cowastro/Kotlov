<?php

namespace Tests\Feature;

use App\Events\NewOrderCreated;
use App\Models\B2bClient;
use App\Models\Category;
use App\Models\City;
use App\Models\CityContactProfile;
use App\Models\Order;
use App\Models\PartnerBranch;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\AfterHoursOnline;
use App\Services\CartCouponService;
use App\Services\CityContactResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AfterHoursOnlineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['app.base_domain' => 'kotlov.by', 'services.sms_by.enabled' => false]);
        Setting::set(AfterHoursOnline::SETTING, '1');
        CartCouponService::setOnlineDiscount(false);
        $this->travelTo(Carbon::parse('2026-12-07 20:00', 'Europe/Minsk'));
        foreach (['minsk' => 'Минск', 'lida' => 'Лида', 'borisov' => 'Борисов'] as $slug => $name) {
            City::updateOrCreate(['slug' => $slug], ['name' => $name, 'name_in' => 'в '.$name,
                'name_title' => $name, 'is_active' => true, 'storefront_enabled' => true]);
        }
    }

    public static function scheduleBoundaries(): array
    {
        return [
            ['2026-12-07 08:59', true], ['2026-12-07 09:00', false],
            ['2026-12-07 17:59', false], ['2026-12-07 18:00', true],
            ['2026-12-11 16:59', false], ['2026-12-11 17:00', true],
            ['2026-12-12 12:00', true], ['2026-12-13 12:00', true],
        ];
    }

    #[DataProvider('scheduleBoundaries')]
    public function test_schedule_uses_minsk_time_and_does_not_change_other_cities(string $date, bool $closed): void
    {
        $this->travelTo(Carbon::parse($date, 'Europe/Minsk')->utc());
        $service = app(AfterHoursOnline::class);
        $this->assertSame($closed, $service->activeForCity('minsk'));
        $this->assertFalse($service->activeForCity('lida'));
        $this->assertFalse($service->activeForCity('borisov'));
    }

    public function test_offer_deadline_points_to_the_next_real_opening(): void
    {
        $service = app(AfterHoursOnline::class);

        $this->assertSame(
            'Скидка действует до завтра, 09:00',
            $service->discountDeadlineLabel(Carbon::parse('2026-12-08 20:00', 'Europe/Minsk')),
        );
        $this->assertSame(
            'Скидка действует до понедельника, 09:00',
            $service->discountDeadlineLabel(Carbon::parse('2026-12-11 17:00', 'Europe/Minsk')),
        );
        $this->assertSame(
            'Скидка действует до 09:00',
            $service->discountDeadlineLabel(Carbon::parse('2026-12-07 08:00', 'Europe/Minsk')),
        );
    }

    public function test_public_holiday_is_skipped_when_calculating_the_next_opening(): void
    {
        config(['shop.after_hours_online.closed_dates' => ['2026-12-08']]);

        $service = app(AfterHoursOnline::class);
        $this->assertSame(
            'Скидка действует до среды, 09:00',
            $service->discountDeadlineLabel(Carbon::parse('2026-12-07 20:00', 'Europe/Minsk')),
        );
        $this->assertTrue($service->outsideWorkingHours());
    }

    public function test_minsk_phones_and_quick_callback_are_hidden_and_return_during_working_hours(): void
    {
        $this->get('https://kotlov.by/')
            ->assertOk()->assertSeeText('−3% за самостоятельный заказ онлайн')
            ->assertSeeText('Скидка действует до завтра, 09:00')->assertDontSee('href="tel:+375293777092"', false)
            ->assertSeeText('Онлайн-заказ −3%')
            ->assertDontSee('id="quickCallback"', false);

        $this->travelTo(Carbon::parse('2026-12-08 10:00', 'Europe/Minsk'));
        $this->get('https://kotlov.by/')
            ->assertOk()->assertDontSeeText('−3% за самостоятельный заказ онлайн')
            ->assertSee('href="tel:+375293777092"', false)->assertSee('id="quickCallback"', false);
    }

    public function test_lida_and_borisov_keep_phones_and_do_not_get_minsk_offer(): void
    {
        $client = B2bClient::create(['user_id' => User::factory()->create()->id, 'company_name' => 'Тест',
            'status' => 'approved', 'partner_type' => 'wholesale', 'unp' => '193265863']);
        foreach (['lida', 'borisov'] as $slug) {
            $city = City::where('slug', $slug)->firstOrFail();
            CityContactProfile::updateOrCreate(['city_id' => $city->id], [
                'phones' => ['+375 (29) 111-22-33'], 'is_active' => true,
            ]);
            PartnerBranch::create(['b2b_client_id' => $client->id, 'city_id' => $city->id,
                'name' => 'Тест '.$slug, 'phones' => ['+375 (29) 111-22-33'], 'is_active' => true]);
            $this->withUnencryptedCookie('selected_city', 'minsk')->get('https://'.$slug.'.kotlov.by/')
                ->assertOk()->assertSee('href="tel:+375291112233"', false)
                ->assertDontSeeText('−3% за самостоятельный заказ онлайн');
            $this->assertFalse(app(CartCouponService::class)::onlineDiscountIsPublic());
        }
    }

    public function test_region_selected_on_main_domain_keeps_its_contacts_and_pricing(): void
    {
        $city = City::where('slug', 'borisov')->firstOrFail();
        CityContactProfile::create(['city_id' => $city->id, 'phones' => ['+375 (29) 444-55-66'], 'is_active' => true]);
        $this->withUnencryptedCookie('selected_city', 'borisov')->get('https://kotlov.by/contacts')
            ->assertOk()->assertSee('href="tel:+375294445566"', false)
            ->assertDontSeeText('−3% за самостоятельный заказ онлайн');
        $this->assertFalse(CartCouponService::onlineDiscountIsPublic());
    }

    public function test_branch_phone_endpoint_blocks_only_our_minsk_branch_outside_hours(): void
    {
        $client = B2bClient::create(['user_id' => User::factory()->create()->id, 'company_name' => 'Тест',
            'status' => 'approved', 'partner_type' => 'wholesale', 'unp' => '193265863']);
        foreach (['minsk', 'lida', 'borisov'] as $slug) {
            $branch = PartnerBranch::create(['b2b_client_id' => $client->id, 'city_id' => City::where('slug', $slug)->value('id'),
                'name' => 'Тест '.$slug, 'phones' => ['+375 (29) 111-22-33'], 'is_active' => true]);
            $response = $this->postJson(route('partner-branches.phone', $branch), []);
            if ($slug === 'minsk') {
                $response->assertForbidden();
                $branch->load('client:id,company_name,status');
                $this->assertSame([], $branch->phoneLinks());
            } else {
                $response->assertOk()->assertJsonPath('phones.0.href', '+375291112233');
            }
        }
    }

    public function test_product_seller_offers_cart_purchase_after_hours_and_restores_phone_at_opening(): void
    {
        $product = $this->product();
        $product->update(['slug' => 'after-hours-cart-item']);
        $client = B2bClient::create(['user_id' => User::factory()->create()->id, 'company_name' => 'Тест',
            'status' => 'approved', 'partner_type' => 'wholesale', 'unp' => '193265863']);
        PartnerBranch::create(['b2b_client_id' => $client->id, 'city_id' => City::where('slug', 'minsk')->value('id'),
            'name' => 'Тестовая точка Минск', 'phones' => ['+375 (29) 111-22-33'], 'is_active' => true]);
        $url = 'https://kotlov.by/'.$product->category->slug.'/'.$product->slug;
        $this->withUnencryptedCookie('selected_city', 'minsk')->get($url)->assertOk()
            ->assertSee('class="wtb__buy btn-add-to-cart"', false)
            ->assertSee('data-after-add-url="'.route('cart').'"', false)
            ->assertSee('Купить онлайн: Тест')->assertDontSee('Показать телефон Тестовая точка Минск');
        $this->postJson(route('cart.add'), ['product_id' => $product->id, 'quantity' => 2])->assertOk();
        $this->get(route('cart'))->assertOk()->assertSessionHas('cart.'.$product->id.'.quantity', 2);
        $this->assertSame(0, Order::count());
        Mail::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-12-08 10:00', 'Europe/Minsk'));
        $this->get($url)->assertOk()->assertDontSee('class="wtb__buy btn-add-to-cart"', false)
            ->assertSee('Показать телефон Тестовая точка Минск');

        $this->travelTo(Carbon::parse('2026-12-08 20:00', 'Europe/Minsk'));
        $product->update(['price' => 0]);
        $this->get($url)->assertOk()->assertDontSee('class="wtb__buy btn-add-to-cart"', false);
    }

    public function test_consultation_stays_available_with_an_after_hours_note_only_in_minsk(): void
    {
        $product = $this->product();
        $product->update(['slug' => 'consultation-hours-product']);
        $url = 'https://kotlov.by/'.$product->category->slug.'/'.$product->slug;
        foreach (['2026-12-08 08:59' => true, '2026-12-08 09:00' => false,
            '2026-12-08 17:59' => false, '2026-12-08 18:00' => true,
            '2026-12-12 12:00' => true] as $time => $closed) {
            // Supply UTC to demonstrate that the display follows Minsk, not the host timezone.
            $this->travelTo(Carbon::parse($time, 'Europe/Minsk')->utc());
            $response = $this->withUnencryptedCookie('selected_city', 'minsk')->get($url)->assertOk()
                ->assertSeeText('Заказать консультацию')->assertSee('btn-add-to-cart', false);
            if ($closed) {
                $response->assertSeeText('Менеджер ответит в рабочее время');
            } else {
                $response->assertDontSee('data-consultation-hours-note', false);
            }
        }
        $this->withUnencryptedCookie('selected_city', 'borisov')->get($url)->assertOk()
            ->assertSeeText('Заказать консультацию')->assertDontSee('data-consultation-hours-note', false);
        $this->assertSame(0, Order::count());
        Mail::assertNothingSent();
    }

    public function test_retail_cart_gets_three_percent_without_typing_a_code_at_night(): void
    {
        $product = $this->product();
        $this->postJson(route('cart.add'), ['product_id' => $product->id, 'quantity' => 1])
            ->assertOk()->assertJson(['discount' => 6, 'total' => 194])->assertSessionHas('cart_coupon', 'ONLINE3');
        $this->get(route('cart'))->assertSeeText('−3% за самостоятельный заказ с ONLINE3 уже учтены');
    }

    public function test_checkout_applies_offer_to_cart_created_before_work_ended(): void
    {
        Event::fake([NewOrderCreated::class]);
        $product = $this->product();
        $this->withSession(['cart' => $this->cart($product)])->post(route('checkout.store'), $this->checkoutData())
            ->assertRedirect();
        $order = Order::latest('id')->firstOrFail();
        $this->assertSame('ONLINE3', $order->coupon_code);
        $this->assertSame('6.00', $order->discount);
        $this->assertSame('194.00', $order->total);
    }

    public function test_offer_end_requires_review_instead_of_silently_raising_checkout_total(): void
    {
        $product = $this->product();
        $this->travelTo(Carbon::parse('2026-12-08 09:00', 'Europe/Minsk'));
        $this->withSession(['cart' => $this->cart($product), 'cart_coupon' => 'ONLINE3'])
            ->post(route('checkout.store'), $this->checkoutData())
            ->assertRedirect(route('cart'))->assertSessionHas('error');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_b2b_and_existing_exclusions_do_not_receive_auto_discount(): void
    {
        $service = app(CartCouponService::class);
        $this->assertNull($service->codeForRetailCart(null, [['price' => 200, 'quantity' => 1, 'pricing_type' => 'b2b']]));
        $this->assertNull($service->codeForRetailCart(null, [['price' => 200, 'quantity' => 1, 'category_slug' => 'teplovyie-nasosyi']]));
        $this->assertFalse($service->onlineOrderDiscountAppliesToPayment('installment_6'));
    }

    public function test_disabling_the_mode_restores_minsk_contacts_and_old_coupon_behavior(): void
    {
        Setting::set(AfterHoursOnline::SETTING, '0');
        $contact = app(CityContactResolver::class)->contactForCity(City::where('slug', 'minsk')->first());
        $this->assertFalse($contact['online_only']);
        $this->assertNotEmpty($contact['phone_links']);
        $this->assertFalse(CartCouponService::onlineDiscountIsPublic());
        $this->assertSame(6.0, app(CartCouponService::class)->quote('ONLINE3', 200)['discount']);
    }

    private function product(): Product
    {
        $category = Category::create(['name' => 'Тест', 'slug' => 'test-after-hours', 'parent_id' => 0]);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Тест', 'slug' => 'test-after-hours', 'sku' => 'TEST-AFTER-HOURS', 'price' => 200]);
        $supplier = Supplier::create(['code' => 'test-after-hours', 'name' => 'Тест']);
        SupplierProduct::create(['supplier_id' => $supplier->id, 'product_id' => $product->id,
            'supplier_article' => 'TEST-AFTER-HOURS', 'in_stock' => true, 'stock_quantity' => 5]);

        return $product;
    }

    private function cart(Product $product): array
    {
        return [$product->id => ['id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
            'price' => 200, 'quantity' => 1, 'pricing_type' => 'retail', 'category_slug' => $product->category->slug]];
    }

    private function checkoutData(): array
    {
        return ['order_token' => 'test-after-hours', 'customer_name' => 'Тест', 'customer_phone' => '+375290000000',
            'delivery_type' => 'pickup', 'payment_type' => 'cash'];
    }
}
