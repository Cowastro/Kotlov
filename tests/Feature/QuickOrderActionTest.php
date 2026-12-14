<?php

namespace Tests\Feature;

use App\Events\NewOrderCreated;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Orders\FinshopPortal;
use App\Services\Orders\QuickOrderService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class QuickOrderActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_evropochta_cannot_skip_branch_or_quote_when_packaging_is_missing(): void
    {
        Event::fake([NewOrderCreated::class]);
        Http::preventStrayRequests();
        config(['services.evropochta.token' => 'test-token', 'services.evropochta.checkout_enabled' => true]);
        $product = $this->product('NO-PACKAGING', 250.20);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $data = ['customer_name' => 'Тест', 'customer_phone' => '+375291112233',
            'delivery_type' => 'evropochta', 'payment_type' => 'evropochta_cod', 'status' => 'processing',
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 250.20]]];
        foreach ([[], ['evropochta_branch' => 40930010, 'evropochta_token' => 'stale-token']] as $extra) {
            try {
                app(QuickOrderService::class)->create($data + $extra, $manager);
                $this->fail('Missing shipping details must not create an order.');
            } catch (RuntimeException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }
        $this->assertDatabaseCount('orders', 0);
        Event::assertNotDispatched(NewOrderCreated::class);
        Http::assertNothingSent();
    }

    public function test_quick_order_form_requires_branch_and_tariff_for_evropochta(): void
    {
        Event::fake([NewOrderCreated::class]);
        config(['services.evropochta.checkout_enabled' => false]);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $product = $this->product('NO-BRANCH', 250.20);
        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListOrders::class)->callAction('quick_order', [
            'customer_name' => 'Тест', 'customer_phone' => '+375291112233',
            'delivery_type' => 'evropochta', 'payment_type' => 'evropochta_cod', 'status' => 'processing',
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 250.20]],
        ])->assertHasActionErrors(['evropochta_branch' => 'required', 'evropochta_token' => 'required']);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_admin_quick_order_rejects_an_incomplete_belarusian_phone(): void
    {
        Event::fake([NewOrderCreated::class]);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $product = $this->product('INCOMPLETE-PHONE', 100);
        $data = [
            'customer_name' => 'Тест', 'customer_phone' => '+375 (29) 111-22-3',
            'delivery_type' => 'pickup', 'payment_type' => 'cash', 'status' => 'processing',
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 100]],
        ];
        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListOrders::class)->callAction('quick_order', $data)
            ->assertHasActionErrors(['customer_phone' => 'regex']);

        try {
            app(QuickOrderService::class)->create($data, $manager);
            $this->fail('An incomplete phone must not create an order.');
        } catch (RuntimeException $exception) {
            $this->assertSame(\App\Rules\CheckoutPhone::MESSAGE, $exception->getMessage());
        }

        $this->assertDatabaseCount('orders', 0);
        Event::assertNotDispatched(NewOrderCreated::class);
    }

    private function product(string $sku, float $price): Product
    {
        $category = Category::query()->firstOrCreate(['slug' => 'quick-order-test'], ['name' => 'Быстрый заказ', 'is_active' => true]);

        return Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Котёл '.$sku,
            'slug' => 'quick-order-'.strtolower($sku),
            'sku' => $sku,
            'price' => $price,
            'is_active' => true,
        ]);
    }

    public function test_service_creates_order_in_work_with_items_delivery_and_manager(): void
    {
        Event::fake([NewOrderCreated::class]);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true, 'name' => 'Анна']);
        $boiler = $this->product('QO-1', 1500);
        $pump = $this->product('QO-2', 200);

        $order = app(QuickOrderService::class)->create([
            'customer_name' => ' Иван ',
            'customer_phone' => '+375291112233',
            'items' => [
                ['product_id' => $boiler->id, 'quantity' => 1, 'price' => 1450],
                ['product_id' => $pump->id, 'quantity' => 2, 'price' => 200],
            ],
            'delivery_type' => 'courier',
            'delivery_city' => 'Минск',
            'delivery_address' => 'ул. Ленина, 1',
            'delivery_price' => 30,
            'payment_type' => 'cash',
            'company_name' => 'Не нужна',
        ], $manager);

        $order->refresh();
        $this->assertSame('processing', $order->status);
        $this->assertSame('Иван', $order->customer_name);
        $this->assertSame(1850.0, (float) $order->subtotal);
        $this->assertSame(1880.0, (float) $order->total);
        $this->assertSame('Минск', $order->delivery_city);
        $this->assertNull($order->company_name);
        $this->assertSame($manager->id, $order->manager_id);
        $this->assertCount(2, $order->items);
        $this->assertSame(400.0, (float) $order->items->firstWhere('product_id', $pump->id)->total);
        $this->assertSame('QO-1', $order->items->firstWhere('product_id', $boiler->id)->product_sku);
        Event::assertDispatched(NewOrderCreated::class);
    }

    public function test_pickup_ignores_delivery_price_and_empty_items_are_rejected(): void
    {
        Event::fake([NewOrderCreated::class]);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $product = $this->product('QO-3', 100);

        $order = app(QuickOrderService::class)->create([
            'customer_name' => 'Пётр', 'customer_phone' => '+375290000001',
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'price' => 100]],
            'delivery_type' => 'pickup', 'delivery_price' => 50, 'delivery_address' => 'x',
            'payment_type' => 'invoice', 'company_name' => 'ООО Тепло', 'company_unp' => '123456789',
            'status' => 'confirmed',
        ], $manager);

        $this->assertSame(300.0, (float) $order->total);
        $this->assertNull($order->delivery_address);
        $this->assertSame('ООО Тепло', $order->company_name);
        $this->assertSame('confirmed', $order->status);

        $this->expectException(RuntimeException::class);
        app(QuickOrderService::class)->create([
            'customer_name' => 'Пётр', 'customer_phone' => '+375290000001', 'items' => [],
            'delivery_type' => 'pickup', 'payment_type' => 'cash',
        ], $manager);
    }

    public function test_quick_order_finds_exact_sku_and_recalculates_evropochta_when_quantity_changes(): void
    {
        Event::fake([NewOrderCreated::class]);
        Http::preventStrayRequests();
        config([
            'services.evropochta.token' => 'test-token',
            'services.evropochta.checkout_enabled' => true,
            'services.evropochta.checkout_origin' => 70130010,
        ]);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $meter = $this->product('PS-007.059', 128);
        $meter->update([
            'name' => 'Счётчик газа бытовой Элехант СГБ-1,8',
            'shipping_parcel' => ['weight' => 1, 'length' => 24, 'width' => 24, 'height' => 20],
        ]);
        $similar = $this->product('OTHER', 100);
        $similar->update(['name' => 'Аналог PS-007.059']);
        $supplier = Supplier::query()->create(['code' => 'quick-order-supplier', 'name' => 'Поставщик', 'is_active' => true]);
        SupplierProduct::query()->create([
            'supplier_id' => $supplier->id, 'product_id' => $meter->id, 'supplier_article' => 'METER',
            'match_confidence' => 'manual_price_list', 'in_stock' => true, 'stock_quantity' => 12,
            'last_stock_synced_at' => now(),
        ]);
        SupplierProduct::query()->create([
            'supplier_id' => $supplier->id, 'product_id' => $similar->id, 'supplier_article' => 'SIMILAR',
            'match_confidence' => 'manual_price_list', 'in_stock' => true,
            'stock_status' => SupplierProduct::STOCK_STATUS_ALWAYS_AVAILABLE,
        ]);

        $api = 'https://api-kassa.evropochta.by/api/external/';
        Http::fake([
            $api.'stores' => Http::response([
                ['id' => 70130010, 'type' => 1, 'ops_name' => 'Минск', 'city' => 'г. Минск'],
                ['id' => 40930011, 'type' => 1, 'ops_name' => 'Отделение №567', 'ops_number' => 567, 'city' => 'г. Солигорск'],
            ]),
            $api.'postal/payment/calculate' => Http::sequence()
                ->push(['sender_pays' => 6.34, 'receiver_pays' => 0])
                ->push(['sender_pays' => 8.60, 'receiver_pays' => 0]),
        ]);

        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = Livewire::test(ListOrders::class)->mountAction('quick_order');
        $instance = $page->instance();
        $schemaName = $instance->getMountedActionSchemaName();
        $row = array_key_first($page->get('mountedActions.0.data.items'));
        $product = $instance->getSchema($schemaName)->getComponent('items')
            ->getChildSchema($row)->getComponent('product_id');
        $this->assertSame([$meter->id], array_keys($product->getSearchResults(' ps-007.059 ')));
        $this->assertSame([$meter->id], array_keys($product->getSearchResults('элехант')));
        $this->assertSame([$meter->id], array_keys($product->getSearchResults('элех')));
        $this->assertSame([$meter->id], array_keys($product->getSearchResults("'kt[fyn")));
        $this->assertStringContainsString('В наличии: 12 шт.', $product->getSearchResults('Элехант')[$meter->id]);
        $unknownStockLabel = $product->getSearchResults('Аналог')[$similar->id];
        $this->assertStringContainsString('В наличии', $unknownStockLabel);
        $this->assertStringNotContainsString('В наличии:', $unknownStockLabel);

        $base = 'mountedActions.0.data';
        $page->set($base.'.customer_name', 'Тест')->set($base.'.customer_phone', '+375291112233')
            ->set($base.'.items.'.$row.'.product_id', (string) $meter->id);
        $selectedProduct = $page->instance()->getSchema($schemaName)->getComponent('items')
            ->getChildSchema($row)->getComponent('product_id');
        $this->assertStringContainsString('В наличии: 12 шт.', $selectedProduct->getOptionLabel());

        $page->set($base.'.delivery_type', 'evropochta')
            ->assertSet($base.'.payment_type', 'evropochta_cod')
            ->assertSet($base.'.evropochta_price', null)
            ->set($base.'.evropochta_branch', '40930011')
            ->assertSet($base.'.evropochta_price', 8)
            ->set($base.'.items.'.$row.'.quantity', 2)
            ->assertSet($base.'.evropochta_price', 10)
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $order = Order::query()->sole();
        $this->assertSame('10.00', $order->delivery_price);
        $this->assertSame('266.00', $order->total);
        $this->assertSame('evropochta_cod', $order->payment_type);
        $this->assertSame('Солигорск', $order->delivery_city);
        $this->assertSame(40930011, $order->evropochta_quote['store_id_finish']);
        $this->assertSame(2.75, $order->evropochta_quote['parcel']['weight']);
        $this->assertNull($order->evropochta_tracking_number);
        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/postal/create'));
    }

    public function test_manager_creates_quick_order_from_orders_list(): void
    {
        Event::fake([NewOrderCreated::class]);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $product = $this->product('QO-4', 990);

        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListOrders::class)
            ->assertActionVisible('quick_order')
            ->callAction('quick_order', [
                'customer_phone' => '+375297778899',
                'customer_name' => 'Ольга',
                'items' => [['product_id' => $product->id, 'quantity' => 2, 'price' => 990]],
                'delivery_type' => 'pickup',
                'payment_type' => 'card',
                'status' => 'processing',
            ])
            ->assertHasNoActionErrors();

        $order = Order::query()->where('customer_phone', '+375297778899')->firstOrFail();
        $this->assertSame(1980.0, (float) $order->total);
        $this->assertSame($manager->id, $order->manager_id);
        $this->assertSame(1, $order->items()->count());
    }

    public function test_quick_installment_order_checks_stock_before_offering_finshop_submission(): void
    {
        Event::fake([NewOrderCreated::class]);
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['*/auth/login' => Http::response(['sessionToken' => 'test-session'])]);
        app(FinshopPortal::class)->save('test-shop', 'test-password', true);

        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $product = $this->product('QO-FINSHOP', 990);
        $supplier = Supplier::query()->create(['code' => 'quick-finshop-supplier', 'name' => 'Поставщик', 'is_active' => true]);
        SupplierProduct::query()->create([
            'supplier_id' => $supplier->id, 'product_id' => $product->id, 'supplier_article' => 'QO-FINSHOP',
            'match_confidence' => 'manual_price_list', 'in_stock' => true, 'stock_quantity' => 12,
            'last_stock_synced_at' => now(), 'price_byn' => 800,
        ]);

        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $form = Livewire::test(ListOrders::class)->mountAction('quick_order');
        $row = array_key_first($form->get('mountedActions.0.data.items'));
        $form->set('mountedActions.0.data.payment_type', 'installment_6')
            ->assertSet('mountedActions.0.data.status', 'checking')
            ->set('mountedActions.0.data.customer_name', 'Тестовый Покупатель')
            ->set('mountedActions.0.data.customer_phone', '+375297778899')
            ->set("mountedActions.0.data.items.{$row}.product_id", (string) $product->id)
            ->callMountedAction()->assertHasNoActionErrors();

        $order = Order::query()->sole();
        $this->assertSame('installment_6', $order->payment_type);
        $this->assertSame('checking', $order->status);

        $finshopNext = 'data-order-next-action="createFinshopApplication"';
        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->assertDontSeeHtml($finshopNext)
            ->mountAction('confirmFulfillment')->callMountedAction()->assertHasNoActionErrors()
            ->assertSeeHtml($finshopNext);

        $this->assertTrue($order->fresh()->hasConfirmedFulfillmentForAllItems());
        $this->assertDatabaseCount('finshop_applications', 0);
        Http::assertSentCount(1);
    }
}
