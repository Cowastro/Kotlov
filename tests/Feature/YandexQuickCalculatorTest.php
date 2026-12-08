<?php

namespace Tests\Feature;

use App\Filament\Resources\YandexShipments\Pages\ListYandexShipments;
use App\Filament\Resources\YandexShipments\YandexShipmentResource;
use App\Models\Order;
use App\Models\User;
use App\Models\YandexShipment;
use App\Services\Shipping\YandexDeliverySettings;
use App\Services\Shipping\YandexQuickCalculator;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class YandexQuickCalculatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Cache::flush();
        Mail::fake();
        Http::preventStrayRequests();
        app(YandexDeliverySettings::class)->save('calculator-fake-token');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Http::fake(['https://b2b.taxi.yandex.net/b2b/cargo/integration/v2/check-price' => Http::response(['price' => '12.360000', 'currency_rules' => ['code' => 'BYN']])]);
    }

    private function fields(): array
    {
        return ['pickup_point' => 'warehouse', 'destination' => 'Минск, ул. Селицкого, 39Б', 'tariff' => 'express', 'cargo_type' => 'van', 'cargo_loaders' => 0, 'weight' => 1, 'quantity' => 1, 'length' => 20, 'width' => 20, 'height' => 20];
    }

    private function input(): array
    {
        $data = $this->fields();
        $data['packages'] = [array_intersect_key($data, array_flip(['weight', 'quantity', 'length', 'width', 'height']))];

        return $data;
    }

    public function test_quick_calculation_needs_no_order_or_contacts_and_creates_nothing(): void
    {
        $actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $quote = app(YandexQuickCalculator::class)->calculate($this->input(), $actor);
        $this->assertSame('12.36', $quote['price']);
        $this->assertSame(0, Order::count());
        $this->assertSame(0, YandexShipment::count());
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['route_points'][0]['coordinates'] === [27.694916, 53.822086]
            && $r['items'][0]['size']['length'] === 0.2 && ! isset($r['route_points'][1]['contact'])
            && ! isset($r['items'][0]['cost_value']) && ! isset($r['auto_accept']));
        Mail::assertNothingQueued();
    }

    public function test_main_screen_calculates_and_clears_old_price_when_parameters_change(): void
    {
        $actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $page = Livewire::actingAs($actor)->test(ListYandexShipments::class)
            ->assertSet('screen', 'calculator')->assertSee('Узнайте цену без заказа')
            ->fillForm($this->fields(), 'calculatorForm')->call('calculate')
            ->assertSet('quickQuote.price', '12.36')->assertSee('Оформить из этого расчёта');
        $page->set('calculatorData.weight', 2)->assertSet('quickQuote', null)
            ->call('showScreen', 'history')->assertSee('доставка ещё не оформлена');
        Http::assertSentCount(1);
        $this->assertSame(0, YandexShipment::count());
    }

    public function test_prepare_from_calculator_reuses_route_and_creates_only_local_order_calculation(): void
    {
        $actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $order = Order::create(['number' => 'TEST-QUICK-CALC', 'manager_id' => $actor->id, 'status' => 'processing', 'payment_status' => 'paid', 'payment_type' => 'card', 'customer_name' => 'Test recipient', 'customer_phone' => '+375291234567', 'subtotal' => 100, 'total' => 100, 'delivery_type' => 'courier', 'delivery_address' => 'Original address']);
        $order->items()->create(['product_name' => 'Test goods', 'quantity' => 1, 'price' => 100, 'total' => 100]);
        $before = $order->fresh()->getAttributes();
        Livewire::actingAs($actor)->test(ListYandexShipments::class)
            ->fillForm($this->fields(), 'calculatorForm')->call('calculate')
            ->callAction('prepareOrder', data: ['order_id' => $order->id, 'recipient_name' => 'Test recipient', 'recipient_phone' => '+375291234567'])
            ->assertHasNoActionErrors()->assertRedirect(YandexShipmentResource::getUrl('view', ['record' => YandexShipment::sole()]));
        $s = YandexShipment::sole();
        $this->assertSame('quoted', $s->status);
        $this->assertNull($s->claim_id);
        $this->assertSame('Минск, ул. Селицкого, 39Б', $s->payload['route_points'][1]['address']['fullname']);
        $this->assertSame('100.00', $s->payload['items'][0]['cost_value']);
        $this->assertSame($before, $order->fresh()->getAttributes());
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/claims/'));
        Mail::assertNothingQueued();
    }

    public function test_expired_result_cannot_be_used_and_does_not_create_any_claim(): void
    {
        $actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $order = Order::create(['number' => 'TEST-EXPIRED-QUICK', 'manager_id' => $actor->id, 'status' => 'processing', 'payment_status' => 'paid', 'customer_name' => 'Test', 'customer_phone' => '+375291234567', 'subtotal' => 10, 'total' => 10]);
        $quote = app(YandexQuickCalculator::class)->calculate($this->input(), $actor);
        $this->travel(11)->minutes();
        try {
            app(YandexQuickCalculator::class)->prepare($order, $quote, [], $actor);
            $this->fail('Expired price must be recalculated');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('устарел', $error->validator->errors()->first());
        }
        $this->assertSame(0, YandexShipment::count());
        Http::assertSentCount(1);
    }

    public function test_revoked_manager_cannot_calculate_or_contact_the_provider(): void
    {
        $actor = User::factory()->create(['role' => 'manager', 'is_active' => false]);
        $this->expectException(HttpException::class);
        app(YandexQuickCalculator::class)->calculate($this->input(), $actor);
    }
}
