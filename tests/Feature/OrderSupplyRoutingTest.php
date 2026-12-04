<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Category;
use App\Models\CrmContactPoint;
use App\Models\CrmCounterparty;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Orders\OrderItemFulfillmentManager;
use App\Services\Orders\OrderItemSupplyContextResolver;
use App\Services\Orders\SupplierOrderRequestBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class OrderSupplyRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_item_captures_own_onec_stock_and_order_margin_without_extra_records(): void
    {
        $fixture = $this->fixture();
        $beforeItems = OrderItem::query()->count();
        $beforeLinks = IntegrationProduct::query()->count() + SupplierProduct::query()->count();

        $context = app(OrderItemSupplyContextResolver::class)->resolve($fixture['item']);

        $this->assertSame('own_stock', $context['status']);
        $this->assertSame('Наш склад / 1С', $context['route_label']);
        $this->assertSame('ООО «СанБизнесГруп»', $context['supplier_name']);
        $this->assertSame('+375 29 100-20-30 · orders@sanbusiness.test', $context['supplier_contact']);
        $this->assertSame(96.0, $context['wholesale_price']);
        $this->assertSame(48.0, $context['margin_total']);
        $this->assertSame(20.0, $context['margin_percent']);
        $this->assertSame(2, $context['candidate_count']);
        $this->assertTrue($context['is_explicit']);
        $this->assertTrue($context['is_snapshot']);
        $this->assertFalse($context['is_current_recommendation']);
        $this->assertSame('exclusive', $context['price_tax_mode']);
        $this->assertSame(20.0, $context['vat_rate']);
        $this->assertSame(7.0, $context['stock_quantity']);
        $this->assertSame($beforeItems, OrderItem::query()->count());
        $this->assertSame($beforeLinks, IntegrationProduct::query()->count() + SupplierProduct::query()->count());

        $summary = $fixture['order']->fresh()->managementSummary();
        $this->assertSame(240.0, $summary['sale_total']);
        $this->assertSame(192.0, $summary['purchase_total']);
        $this->assertSame(48.0, $summary['margin_total']);
        $this->assertSame(20.0, $summary['margin_percent']);
        $this->assertSame(0, $summary['missing_price_count']);
        $this->assertSame(0, $summary['low_margin_count']);
        $this->assertSame('warning', $summary['severity']);
        $this->assertSame('Проверить', $summary['attention_label']);
        $this->assertTrue($summary['problems']->pluck('label')->contains('Не назначен менеджер'));
    }

    public function test_admin_order_pages_show_supplier_contact_wholesale_margin_and_route(): void
    {
        $fixture = $this->fixture();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->actingAs($admin)
            ->get(OrderResource::getUrl('index', panel: 'admin'))
            ->assertOk()
            ->assertSeeText('Поставка')
            ->assertSeeText('ООО «СанБизнесГруп»')
            ->assertSeeText('Экономика')
            ->assertSeeText('Заказ 240.00 BYN')
            ->assertSeeText('Товары 240.00 BYN · Вход ≈ 192.00 BYN · Маржа ≈ 48.00 BYN / 20.0%')
            ->assertSee('class="order-control-indicator"', false)
            ->assertSeeText('Проблем: ')
            ->assertSeeText('Оплата при получении')
            ->assertDontSeeText('Ожидает оплаты')
            ->assertSeeText('+375 29 100-20-30')
            ->assertSeeText('orders@sanbusiness.test')
            ->assertDontSeeText('Маршрут рассчитан по текущим связям')
            ->assertSee('tel:+375291002030', false)
            ->assertSee('mailto:orders@sanbusiness.test', false)
            ->assertSeeText('В наличии · остаток 7 шт.')
            ->assertSeeText('На сайте ↗')
            ->assertSee(ProductResource::getUrl('edit', ['record' => $fixture['product']], panel: 'admin'), false)
            ->assertSee(url('/'.$fixture['product']->category->slug.'/'.$fixture['product']->slug), false);

        $this->actingAs($admin)
            ->get(OrderResource::getUrl('view', ['record' => $fixture['order']], panel: 'admin'))
            ->assertOk()
            ->assertSeeText('Контакты поставщика')
            ->assertSeeText('+375 29 100-20-30')
            ->assertSeeText('orders@sanbusiness.test')
            ->assertSee('tel:+375291002030', false)
            ->assertSee('mailto:orders@sanbusiness.test', false)
            ->assertSeeText('Оптовая / закупочная')
            ->assertSeeText('96.00 BYN')
            ->assertSeeText('Расчётная маржа')
            ->assertSeeText('48.00 BYN / 20.0%')
            ->assertSeeText('Наш склад / 1С');
    }

    public function test_unknown_purchase_price_is_reported_instead_of_being_treated_as_zero_cost(): void
    {
        $category = Category::query()->create([
            'name' => 'Категория без поставщика',
            'slug' => 'order-without-supplier',
            'parent_id' => 0,
        ]);
        $product = Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Товар без входной цены',
            'slug' => 'order-product-without-cost',
            'sku' => 'NO-COST-1',
            'price' => 150,
        ]);
        $order = Order::query()->create([
            'number' => 'ORD-NO-COST-1',
            'status' => 'new',
            'customer_name' => 'Покупатель',
            'customer_phone' => '+375291110001',
            'delivery_type' => 'pickup',
            'payment_type' => 'cash',
            'payment_status' => 'pending',
            'subtotal' => 150,
            'total' => 150,
        ]);
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_sku' => $product->sku,
            'price' => 150,
            'quantity' => 1,
            'total' => 150,
        ]);

        $summary = $order->fresh()->managementSummary();

        $this->assertSame(0.0, $summary['purchase_total']);
        $this->assertSame(0.0, $summary['margin_total']);
        $this->assertNull($summary['margin_percent']);
        $this->assertSame(1, $summary['missing_price_count']);
        $this->assertSame('critical', $summary['severity']);
        $this->assertTrue($summary['problems']->pluck('label')->contains('Нет входной цены: 1'));
        $this->assertTrue($summary['problems']->pluck('label')->contains('Не определён поставщик: 1'));
    }

    public function test_low_margin_remains_in_economics_without_a_manager_warning(): void
    {
        $fixture = $this->fixture(100);

        $summary = $fixture['order']->fresh()->managementSummary();

        $this->assertSame(0.0, $summary['margin_total']);
        $this->assertSame(0.0, $summary['margin_percent']);
        $this->assertSame(1, $summary['low_margin_count']);
        $this->assertFalse($summary['problems']->pluck('label')->contains('Маржа ниже 10%: 1'));
    }

    public function test_confirmed_external_availability_replaces_old_stock_warning_but_keeps_real_errors(): void
    {
        $fixture = $this->fixture();
        $order = $fixture['order'];
        $order->update(['status' => 'confirmed', 'manager_id' => User::factory()->create()->id]);
        $item = $fixture['item'];
        $item->update(['supply_is_available' => false, 'fulfillment_route' => 'supplier_purchase',
            'fulfillment_availability_status' => 'available', 'fulfillment_confirmed_at' => now()]);
        $this->assertSame(0, $order->fresh()->managementSummary()['problem_count']);
        $order->update(['payment_status' => 'failed']);
        $this->assertSame(['payment_failed'], $order->fresh()->managementSummary()['problems']->pluck('code')->all());
        $order->update(['payment_status' => 'pending']);
        foreach ([['own_stock', 'available'], ['supplier_purchase', 'unavailable']] as [$route, $availability]) {
            $item->update(['fulfillment_route' => $route, 'fulfillment_availability_status' => $availability]);
            $this->assertTrue($order->fresh()->managementSummary()['problems']->contains('code', 'no_stock'));
        }
        $item->update(['fulfillment_route' => 'supplier_purchase', 'fulfillment_availability_status' => 'available', 'fulfillment_confirmed_at' => null]);
        $this->assertTrue($order->fresh()->managementSummary()['problems']->contains('code', 'no_stock'));
    }

    public function test_confirmed_own_stock_uses_onec_gross_cost_instead_of_missing_snapshot_cost(): void
    {
        $fixture = $this->fixture();
        $order = $fixture['order'];
        $order->update(['status' => 'processing', 'manager_id' => User::factory()->create()->id]);
        $item = $fixture['item'];
        $item->update(['supply_purchase_price' => null, 'fulfillment_route' => 'own_stock',
            'fulfillment_availability_status' => 'available', 'fulfillment_confirmed_at' => now()]);
        $accounting = \App\Models\OneCItem::create(['ref_key' => 'route-onec-1', 'code' => 'УТ-00004265',
            'description' => 'Сигнализатор', 'cost_net' => 37, 'cost_gross' => 44.40]);
        $summary = $order->fresh()->managementSummary();
        $this->assertSame(0, $summary['problem_count']);
        $this->assertSame(0, $summary['missing_price_count']);
        $this->assertSame(88.8, $summary['purchase_total']);
        $this->assertSame(151.2, $summary['margin_total']);
        $table = \App\Filament\Resources\Orders\Tables\OrdersTable::class;
        $label = new \ReflectionMethod($table, 'economicSummary');
        $details = new \ReflectionMethod($table, 'economicDetails');
        $displayOrder = $order->fresh();
        $snapshot = new \App\Models\OrderEconomicSnapshot(['missing_purchase_price_count' => 1]);
        $displayOrder->setRelation('placedEconomicSnapshot', $snapshot);
        $this->assertSame('Маржа 63.0%', $label->invoke(null, $displayOrder));
        $this->assertStringContainsString('88.80 BYN', $details->invoke(null, $displayOrder));
        $this->assertSame(1, $snapshot->missing_purchase_price_count);

        $this->assertNull($item->fresh()->supply_purchase_price);
        $this->assertFalse($item->fresh()->supplyContext()['has_purchase_price']);

        // The warehouse cost cannot fill in the cost of a new external purchase.
        $item->update(['fulfillment_route' => 'supplier_purchase']);
        $this->assertSame(1, $order->fresh()->managementSummary()['missing_price_count']);
        $item->update(['fulfillment_route' => 'own_stock']);
        $accounting->update(['cost_gross' => null]);
        $this->assertSame(1, $order->fresh()->managementSummary()['missing_price_count']);
        $accounting->update(['cost_gross' => 44.40]);
        $link = IntegrationProduct::where('external_id', 'route-onec-1')->sole();
        $link->replicate()->fill(['external_id' => 'another-onec-link'])->save();
        $this->assertSame(1, $order->fresh()->managementSummary()['missing_price_count']);
    }

    public function test_order_snapshot_does_not_change_when_supplier_offer_or_contact_changes(): void
    {
        $fixture = $this->fixture();

        IntegrationProduct::query()->where('external_id', 'route-onec-1')->firstOrFail()->update([
            'price' => 110,
            'stock_quantity' => 0,
        ]);
        Supplier::query()->where('code', 'sanbusinessgroup')->firstOrFail()->update([
            'name' => 'Новое имя поставщика',
            'contact' => '+375 00 000-00-00',
        ]);

        $context = app(OrderItemSupplyContextResolver::class)->resolve($fixture['item']->fresh());

        $this->assertSame('ООО «СанБизнесГруп»', $context['supplier_name']);
        $this->assertSame('+375 29 100-20-30 · orders@sanbusiness.test', $context['supplier_contact']);
        $this->assertSame(96.0, $context['wholesale_price']);
        $this->assertSame(7.0, $context['stock_quantity']);
        $this->assertTrue($context['is_available']);
        $this->assertTrue($context['is_snapshot']);
    }

    public function test_manager_can_refresh_current_availability_without_changing_order_snapshot(): void
    {
        $fixture = $this->fixture();
        $manager = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        IntegrationProduct::query()->where('external_id', 'route-onec-1')->firstOrFail()->update([
            'stock_quantity' => 0,
            'stock_confirmed_at' => now(),
        ]);

        Livewire::actingAs($manager)
            ->test(ViewOrder::class, ['record' => $fixture['order']->id])
            ->assertInfolistActionExists('items.0.supply_stock_summary', 'refreshCurrentAvailability')
            ->callInfolistAction('items.0.supply_stock_summary', 'refreshCurrentAvailability')
            ->assertNotified('Актуальное наличие проверено');

        $item = $fixture['item']->fresh();
        $check = $item->current_availability;

        $this->assertFalse($check['is_available']);
        $this->assertSame(0.0, (float) $check['stock_quantity']);
        $this->assertSame('Сейчас нет в наличии · 1С', $check['stock_label']);
        $this->assertSame(7.0, (float) $item->supply_stock_quantity);
        $this->assertTrue($item->supply_is_available);
        $this->assertFalse($item->current_availability['is_available']);
        $this->assertSame($manager->id, $item->current_availability_checked_by);
        $this->assertNotNull($item->current_availability_checked_at);

        $this->actingAs($manager)
            ->get(OrderResource::getUrl('view', ['record' => $fixture['order']], panel: 'admin'))
            ->assertOk()
            ->assertSeeText('Свободно: 0 шт. · 1С, склад Основной')
            ->assertSee('При оформлении заказа:')
            ->assertSee('Уточнить актуальное наличие по последнему обновлению базы');
    }

    public function test_current_order_recommendation_uses_imported_price_snapshot_not_later_source_rules(): void
    {
        $fixture = $this->fixture();
        $offer = IntegrationProduct::query()->where('external_id', 'route-onec-1')->firstOrFail();
        $offer->update([
            'price_currency' => 'BYN',
            'price_currency_rate' => 1,
            'price_tax_mode' => 'exclusive',
            'price_vat_rate' => 20,
            'price_byn' => 96,
        ]);

        $source = $offer->source;
        $settings = $source->settings;
        $settings['price_tax_mode'] = 'inclusive';
        $settings['vat_rate'] = 0;
        $source->update([
            'price_currency' => 'EUR',
            'price_currency_rate' => 4,
            'settings' => $settings,
        ]);

        $item = $fixture['item']->fresh();
        $item->forceFill(['supply_captured_at' => null])->saveQuietly();
        $context = app(OrderItemSupplyContextResolver::class)->resolve($item->fresh());

        $this->assertSame(96.0, $context['wholesale_price']);
        $this->assertSame('exclusive', $context['price_tax_mode']);
        $this->assertSame(20.0, $context['vat_rate']);
        $this->assertTrue($context['has_purchase_price']);
    }

    public function test_orders_can_be_filtered_by_snapshot_problem(): void
    {
        $fixture = $this->fixture(100);
        $healthy = $this->fixture(80, 'HEALTHY');
        $healthy['order']->update([
            'manager_id' => User::factory()->create(['role' => 'admin'])->id,
            'assigned_to' => '@manager',
        ]);

        $this->assertTrue(Order::query()
            ->withOperationalProblem('low_margin')
            ->whereKey($fixture['order']->id)
            ->exists());
        $this->assertFalse(Order::query()
            ->withOperationalProblem('low_margin')
            ->whereKey($healthy['order']->id)
            ->exists());
        $this->assertTrue(Order::query()
            ->withOperationalProblem('needs_attention')
            ->whereKey($fixture['order']->id)
            ->exists());
    }

    public function test_manager_can_confirm_and_audit_item_fulfillment_without_changing_recommendation_snapshot(): void
    {
        $fixture = $this->fixture();
        $manager = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $supplier = Supplier::query()->where('code', 'legacy-route-supplier-1')->firstOrFail();

        app(OrderItemFulfillmentManager::class)->confirm(
            $fixture['item'],
            'direct_supplier',
            $supplier,
            $manager,
            'Поставщик доставляет клиенту напрямую.',
        );

        $item = $fixture['item']->fresh();

        $this->assertSame('direct_supplier', $item->fulfillment_route);
        $this->assertSame($supplier->id, $item->fulfillment_supplier_id);
        $this->assertSame('Внешний поставщик', $item->fulfillment_supplier_name);
        $this->assertSame('Передать поставщику напрямую', $item->fulfillmentRouteLabel());
        $this->assertNull($item->fulfillment_purchase_price);
        $this->assertSame('own_stock', $item->supply_status);
        $this->assertSame('ООО «СанБизнесГруп»', $item->supply_supplier_name);
        $this->assertDatabaseHas('order_item_fulfillment_histories', [
            'order_item_id' => $item->id,
            'user_id' => $manager->id,
            'route' => 'direct_supplier',
            'supplier_id' => $supplier->id,
        ]);

        $this->actingAs($manager)
            ->get(OrderResource::getUrl('view', ['record' => $fixture['order']], panel: 'admin'))
            ->assertOk()
            ->assertDontSeeText('Подтвердить исполнение')
            ->assertSeeText('Итог исполнения')
            ->assertSeeText('Передать поставщику напрямую')
            ->assertSeeText('История решений по исполнению')
            ->assertSeeText('Поставщик доставляет клиенту напрямую.');
    }

    public function test_order_view_actions_expose_a_normalized_mobile_layout(): void
    {
        $fixture = $this->fixture();
        $manager = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $component = Livewire::actingAs($manager)
            ->test(ViewOrder::class, ['record' => $fixture['order']->id]);

        $this->assertSame(
            'order-view-page',
            $component->instance()->getExtraBodyAttributes()['class'] ?? null,
        );

        foreach ([
            'advanceWorkflow' => 'order-view-action--primary',
            'findAnalog' => 'order-view-action--primary',
            'correctOrder' => 'order-view-action--edit',
            'confirmFulfillment' => 'order-view-action--primary',
            'confirmSettlement' => 'order-view-action--primary',
            'closeAsIrrelevant' => 'order-view-action--danger',
            'edit' => 'order-view-action--edit',
        ] as $actionName => $cssClass) {
            $component->assertActionExists(
                $actionName,
                fn ($action): bool => str_contains(
                    (string) ($action->getExtraAttributes()['class'] ?? ''),
                    $cssClass,
                ),
            );
        }

        $styles = file_get_contents(resource_path('views/filament/admin/layout-fixes.blade.php'));
        $this->assertStringContainsString(
            '.order-view-page .fi-header-actions-ctn > .fi-ac',
            $styles,
        );
        $this->assertStringContainsString(
            'grid-template-columns: repeat(2, minmax(0, 1fr))',
            $styles,
        );
    }

    public function test_own_stock_is_prefilled_and_evropochta_label_is_the_next_step(): void
    {
        $fixture = $this->fixture();
        $order = $fixture['order'];
        $order->forceFill(['status' => 'processing', 'delivery_type' => 'evropochta'])->save();
        $manager = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $supplier = Supplier::query()->where('code', 'sanbusinessgroup')->firstOrFail();
        config(['services.evropochta.token' => 'fake-token']);

        $page = Livewire::actingAs($manager)->test(ViewOrder::class, ['record' => $order->id])
            ->assertActionVisible('confirmItemFulfillment')
            ->assertActionHidden('advanceWorkflow')
            ->mountAction('confirmItemFulfillment');
        $instance = $page->instance();
        $schema = $instance->getSchema($instance->getMountedActionSchemaName());
        $this->assertSame($fixture['item']->id, (int) $schema->getComponent('order_item_id')->getState());
        $this->assertSame('own_stock', $schema->getComponent('fulfillment_route')->getState());
        $this->assertSame('available', $schema->getComponent('availability_status')->getState());
        $this->assertNull($schema->getComponent('supplier_id'));
        $this->assertNull($schema->getComponent('purchase_price')->getState(), 'There is no 1C receipt cost for this item.');
        $page->callMountedAction()->assertHasNoActionErrors();
        $item = $fixture['item']->fresh();
        $this->assertSame($supplier->id, $item->fulfillment_supplier_id);
        $this->assertNull($item->fulfillment_purchase_price, 'The supplier snapshot cannot replace a missing 1C cost.');
        $this->assertSame('processing', $order->fresh()->status);
        $page->assertSeeHtml('data-order-next-action="prepareEvropochtaShipment"')
            ->assertActionHidden('advanceWorkflow');

        $order->forceFill(['evropochta_tracking_number' => 'BY080027046773'])->save();
        Livewire::actingAs($manager)->test(ViewOrder::class, ['record' => $order->id])
            ->assertActionHidden('advanceWorkflow')
            ->assertActionVisible('prepareOrderDelivery')
            ->assertSeeInOrder(['Следующий шаг', 'Трек-номер Европочты', 'BY080027046773'])
            ->assertActionVisible('printEvropochtaLabel_thermal')
            ->assertActionVisible('printEvropochtaLabel_address');
    }

    public function test_first_fulfillment_confirmation_starts_availability_check_and_does_not_confirm_the_order(): void
    {
        $fixture = $this->fixture();
        $manager = User::factory()->create([
            'name' => 'Наталья',
            'role' => 'admin',
            'is_active' => true,
        ]);
        $supplier = Supplier::query()->where('code', 'legacy-route-supplier-1')->firstOrFail();

        Supplier::query()->create(['code' => 'unrelated-supplier', 'name' => 'Не связан с позицией', 'is_active' => true]);
        $page = Livewire::actingAs($manager)
            ->test(ViewOrder::class, ['record' => $fixture['order']->id])
            ->assertActionEnabled('confirmItemFulfillment')
            ->mountAction('confirmItemFulfillment')
            ->set('mountedActions.0.data.fulfillment_route', 'supplier_purchase');
        $instance = $page->instance();
        $schema = $instance->getSchema($instance->getMountedActionSchemaName());
        $this->assertSame([$supplier->id => $supplier->name], $schema->getComponent('supplier_id')->getOptions());
        $this->assertSame($supplier->id, (int) $schema->getComponent('supplier_id')->getState());
        $this->assertEquals(70, $schema->getComponent('purchase_price')->getState());

        $page->setActionData([
                'order_item_id' => $fixture['item']->id,
                'fulfillment_route' => 'supplier_purchase',
                'supplier_id' => $supplier->id,
                'purchase_price' => 96,
                'availability_status' => 'available',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionDisabled('confirmItemFulfillment');

        $order = $fixture['order']->fresh();
        $this->assertSame('checking', $order->status);
        $this->assertSame($manager->id, $order->manager_id);
        $this->assertSame('Проверка наличия', $order->status_label);
        $this->assertSame('К подтверждению наличия', $order->workflowDestination());
        $this->assertDatabaseHas('order_status_history', [
            'order_id' => $order->id,
            'user_id' => $manager->id,
            'status_from' => 'new',
            'status_to' => 'checking',
        ]);
    }

    public function test_manager_explicitly_confirms_order_only_after_all_items_are_confirmed(): void
    {
        $fixture = $this->fixture();
        $manager = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $supplier = Supplier::query()->where('code', 'legacy-route-supplier-1')->firstOrFail();

        $fixture['order']->transitionTo('checking', 'Начата проверка наличия.');

        Livewire::actingAs($manager)
            ->test(ViewOrder::class, ['record' => $fixture['order']->id])
            ->assertActionHidden('advanceWorkflow')
            ->callAction('confirmItemFulfillment', [
                'order_item_id' => $fixture['item']->id,
                'fulfillment_route' => 'supplier_purchase',
                'supplier_id' => $supplier->id,
                'purchase_price' => 96,
                'availability_status' => 'available',
            ])
            ->assertHasNoActionErrors()
            ->assertActionEnabled('advanceWorkflow')
            ->assertActionHasLabel('advanceWorkflow', 'Подтвердить заказ клиенту')
            ->callAction('advanceWorkflow')
            ->assertHasNoActionErrors();

        $order = $fixture['order']->fresh();
        $this->assertSame('confirmed', $order->status);
        $this->assertSame('Принят в обработку', $order->status_label);
        $this->assertDatabaseHas('order_status_history', [
            'order_id' => $order->id,
            'status_from' => 'checking',
            'status_to' => 'confirmed',
        ]);
    }

    public function test_retail_payment_on_receipt_is_not_shown_as_overdue_payment(): void
    {
        $order = new Order([
            'payment_type' => 'cash',
            'payment_status' => 'pending',
        ]);

        $this->assertTrue($order->isRetailCustomer());
        $this->assertTrue($order->isPaymentOnReceipt());
        $this->assertSame('Оплата при получении', $order->paymentStatusLabel());
        $this->assertSame('info', $order->paymentStatusColor());

        $order->payment_type = 'online_card';

        $this->assertFalse($order->isPaymentOnReceipt());
        $this->assertSame('Ожидает оплаты', $order->paymentStatusLabel());
        $this->assertSame('warning', $order->paymentStatusColor());
    }

    public function test_supplier_is_required_for_external_fulfillment_routes(): void
    {
        $fixture = $this->fixture();

        $this->expectException(ValidationException::class);

        app(OrderItemFulfillmentManager::class)->confirm(
            $fixture['item'],
            'supplier_purchase',
            null,
            null,
        );
    }

    public function test_confirmed_external_items_are_split_into_idempotent_supplier_request_drafts(): void
    {
        $fixture = $this->fixture();
        $manager = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        CrmMailbox::query()->create([
            'name' => 'Заказы KOTLOV',
            'email' => 'order@kotlov.by',
            'username' => 'order@kotlov.by',
            'is_enabled' => true,
        ]);
        $ownSupplier = Supplier::query()->where('code', 'sanbusinessgroup')->firstOrFail();
        $externalSupplier = Supplier::query()->where('code', 'legacy-route-supplier-1')->firstOrFail();

        app(OrderItemFulfillmentManager::class)->confirm(
            $fixture['item'],
            'supplier_purchase',
            $ownSupplier,
            $manager,
            'Забрать на наш склад.',
        );

        $secondItem = OrderItem::query()->create([
            'order_id' => $fixture['order']->id,
            'product_id' => $fixture['item']->product_id,
            'product_name' => 'Вторая позиция смешанного заказа',
            'product_sku' => 'ROUTE-SECOND',
            'price' => 100,
            'quantity' => 1,
            'total' => 100,
        ]);
        app(OrderItemFulfillmentManager::class)->confirm(
            $secondItem,
            'direct_supplier',
            $externalSupplier,
            $manager,
            'Прямая доставка.',
            70,
        );

        $firstBuild = app(SupplierOrderRequestBuilder::class)->buildDrafts($fixture['order']->fresh(), $manager);
        $secondBuild = app(SupplierOrderRequestBuilder::class)->buildDrafts($fixture['order']->fresh(), $manager);

        $this->assertCount(2, $firstBuild);
        $this->assertCount(2, $secondBuild);
        $this->assertDatabaseCount('supplier_order_requests', 2);
        $this->assertDatabaseCount('supplier_order_request_items', 2);
        $this->assertSame(2, CrmMailThread::query()->where('status', 'draft')->count());
        $this->assertSame(2, CrmMailMessage::query()->where('direction', 'draft')->count());
        $this->assertDatabaseHas('supplier_order_requests', [
            'order_id' => $fixture['order']->id,
            'supplier_id' => $ownSupplier->id,
            'route' => 'supplier_purchase',
            'status' => 'draft',
            'purchase_total' => 192,
        ]);
        $this->assertDatabaseHas('supplier_order_requests', [
            'order_id' => $fixture['order']->id,
            'supplier_id' => $externalSupplier->id,
            'route' => 'direct_supplier',
            'status' => 'draft',
            'purchase_total' => 70,
        ]);

        $this->actingAs($manager)
            ->get(OrderResource::getUrl('view', ['record' => $fixture['order']], panel: 'admin'))
            ->assertOk()
            ->assertSeeText('Заявки поставщикам')
            ->assertSeeText('Черновик');
    }

    /** @return array{order: Order, item: OrderItem, product: Product} */
    private function fixture(float $onecPrice = 80, string $suffix = '1'): array
    {
        $category = Category::query()->create([
            'name' => 'Тестовая категория поставки',
            'slug' => 'order-supply-routing-'.strtolower($suffix),
            'parent_id' => 0,
        ]);
        $product = Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Товар для маршрутизации',
            'slug' => 'order-supply-routing-product-'.strtolower($suffix),
            'sku' => 'ROUTE-'.$suffix,
            'price' => 120,
        ]);
        $ownSupplier = Supplier::query()->where('code', 'sanbusinessgroup')->firstOrFail();
        $ownSupplier->update([
            'name' => 'ООО «СанБизнесГруп»',
            'contact' => '+375 29 100-20-30',
        ]);
        $counterparty = CrmCounterparty::query()->create([
            'name' => 'ООО «СанБизнесГруп»',
            'classification' => 'supplier',
        ]);
        $ownSupplier->update(['crm_counterparty_id' => $counterparty->id]);
        CrmContactPoint::query()->create([
            'counterparty_id' => $counterparty->id,
            'type' => 'phone',
            'value' => '+375 29 100-20-30',
            'is_primary' => true,
        ]);
        CrmContactPoint::query()->create([
            'counterparty_id' => $counterparty->id,
            'type' => 'email',
            'value' => 'orders@sanbusiness.test',
            'is_primary' => true,
        ]);
        $source = IntegrationSource::query()->where('code', 'onec')->firstOrFail();
        $source->update([
            'supplier_id' => $ownSupplier->id,
            'name' => '1С',
            'driver' => 'commerceml',
            'is_active' => true,
            'settings' => ['price_tax_mode' => 'exclusive', 'vat_rate' => 20],
        ]);
        IntegrationProduct::query()->create([
            'integration_source_id' => $source->id,
            'product_id' => $product->id,
            'external_id' => 'route-onec-'.$suffix,
            'name' => $product->name,
            'price' => $onecPrice,
            'stock_quantity' => 7,
            'stock_confirmed_at' => now(),
            'match_status' => 'matched',
        ]);
        $legacySupplier = Supplier::query()->create([
            'code' => 'legacy-route-supplier-'.strtolower($suffix),
            'name' => 'Внешний поставщик',
            'contact' => 'sales@example.test',
        ]);
        SupplierProduct::query()->create([
            'supplier_id' => $legacySupplier->id,
            'product_id' => $product->id,
            'supplier_article' => 'LEGACY-ROUTE-'.$suffix,
            'price_byn' => 70,
            'in_stock' => true,
        ]);
        $order = Order::query()->create([
            'number' => 'ORD-SUPPLY-'.$suffix,
            'status' => 'new',
            'customer_name' => 'Покупатель',
            'customer_phone' => '+375291110000',
            'delivery_type' => 'pickup',
            'payment_type' => 'cash',
            'payment_status' => 'pending',
            'subtotal' => 240,
            'total' => 240,
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_sku' => $product->sku,
            'price' => 120,
            'quantity' => 2,
            'total' => 240,
        ]);

        return compact('order', 'item', 'product');
    }
}
