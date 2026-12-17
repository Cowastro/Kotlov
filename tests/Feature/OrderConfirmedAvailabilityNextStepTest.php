<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Mail\OrderAvailabilityConfirmedMail;
use App\Models\Category;
use App\Models\IntegrationSource;
use App\Models\OneCAgentTask;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Orders\OrderAvailabilityConfirmation;
use App\Services\Orders\OrderStatusSmsNotifier;
use App\Services\Orders\OrderWorkflow;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class OrderConfirmedAvailabilityNextStepTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Supplier $supplier;

    private Order $order;

    private OrderItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        config(['services.sms_by.enabled' => true, 'services.sms_by.token' => 'test-only', 'services.sms_by.alphaname_id' => '42']);
        $this->actor = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->actor);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->supplier = Supplier::create(['name' => 'Тестовый поставщик', 'code' => 'availability-next-test', 'is_active' => true]);
        IntegrationSource::updateOrCreate(['code' => 'onec'], ['name' => '1С', 'supplier_id' => $this->supplier->id, 'is_active' => true]);
        $category = Category::create(['name' => 'Тест', 'slug' => 'availability-next-test']);
        $product = Product::create(['name' => 'Тестовый товар без 1С', 'slug' => 'availability-next-test', 'category_id' => $category->id, 'price' => 100, 'is_active' => true]);
        $this->order = Order::create(['number' => 'ORD-AVAILABILITY-NEXT', 'status' => 'new', 'manager_id' => $this->actor->id,
            'customer_name' => 'Тест', 'customer_email' => 'availability@example.test', 'customer_phone' => '+375290000000',
            'delivery_type' => 'pickup', 'payment_type' => 'cash', 'payment_status' => 'pending', 'subtotal' => 100, 'total' => 100]);
        $this->item = OrderItem::create(['order_id' => $this->order->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'product_sku' => 'TEST-NEXT', 'quantity' => 2, 'price' => 50, 'total' => 100]);
    }

    private function confirmItem(string $availability = 'available'): void
    {
        $this->item->update(['fulfillment_route' => 'supplier_purchase', 'fulfillment_supplier_id' => $this->supplier->id,
            'fulfillment_supplier_name' => $this->supplier->name, 'fulfillment_purchase_price' => 38.25,
            'fulfillment_availability_status' => $availability, 'fulfillment_confirmed_at' => now(), 'fulfillment_confirmed_by' => $this->actor->id]);
    }

    public function test_ordered_supplier_decision_replaces_unknown_stock_without_requesting_a_reserve(): void
    {
        Livewire::test(ViewOrder::class, ['record' => $this->order->id])
            ->callInfolistAction('items.0.supply_supplier', 'assignItemSupplier', [
                'fulfillment_route' => 'supplier_purchase', 'supplier_id' => $this->supplier->id,
                'availability_status' => 'ordered', 'purchase_price' => 38.25, 'request_reserve_now' => true,
            ])->assertHasNoInfolistActionErrors()
            ->assertSee('Заказано у поставщика')
            ->assertSee('Ожидаем поступление')
            ->assertDontSee('Наличие у поставщика требует уточнения');

        $this->assertSame('ordered', $this->item->fresh()->fulfillment_availability_status);
        $this->assertFalse($this->order->fresh()->availabilityConfirmedForAllItems());
        $this->assertFalse($this->order->supplierOrderRequests()->exists());
        Mail::assertNothingQueued();
    }

    public function test_manual_row_confirmation_notifies_once_and_opens_catalog_as_next_step(): void
    {
        Livewire::test(ViewOrder::class, ['record' => $this->order->id])
            ->callInfolistAction('items.0.supply_supplier', 'assignItemSupplier', [
                'fulfillment_route' => 'supplier_purchase', 'supplier_id' => $this->supplier->id,
                'availability_status' => 'available', 'purchase_price' => 38.25, 'request_reserve_now' => false,
            ])->assertHasNoInfolistActionErrors()
            ->assertSeeHtml('data-order-next-action="openNextCatalogStep"')
            ->assertDontSeeHtml('data-order-next-action="advanceWorkflow"');

        $this->assertSame('confirmed', $this->order->fresh()->status);
        $this->assertSame('Наличие подтверждено', $this->order->fresh()->customerStatusLabel());
        app(OrderAvailabilityConfirmation::class)->confirmIfAvailable($this->order, $this->actor);
        app(OrderAvailabilityConfirmation::class)->confirmAndNotify($this->order->fresh(), $this->actor);
        Mail::assertQueued(OrderAvailabilityConfirmedMail::class, 1);
        $this->assertSame(1, DB::table('order_status_sms')->where('order_id', $this->order->id)->where('order_status', 'confirmed')->count());
        $this->assertStringContainsString('наличие подтверждено', DB::table('order_status_sms')->where('order_id', $this->order->id)->where('order_status', 'confirmed')->value('message'));
        $page = Livewire::test(ViewOrder::class, ['record' => $this->order->id])
            ->assertSeeHtml('data-order-next-action="openNextCatalogStep"')
            ->assertDontSeeHtml('data-order-next-action="advanceWorkflow"')
            ->call('openNextCatalogStep');
        $this->assertSame('orderItemOneC', $page->instance()->getMountedAction()?->getName());
        $this->assertSame(0, OneCAgentTask::count());
        Http::assertNothingSent();
    }

    public function test_legacy_new_order_with_confirmed_rows_does_not_repeat_availability_check(): void
    {
        $this->confirmItem();
        $page = Livewire::test(ViewOrder::class, ['record' => $this->order->id])
            ->assertSee('Наличие подтверждено.')
            ->assertSeeHtml('data-order-next-action="openNextCatalogStep"')
            ->assertDontSeeHtml('data-order-next-action="advanceWorkflow"');
        $this->assertSame('new', $this->order->fresh()->status);
        Mail::assertNothingQueued();
        $this->assertSame('Подтвердить заказ клиенту', app(OrderWorkflow::class)->step($this->order->fresh())['label']);
        app(OrderWorkflow::class)->advance($this->order->fresh(), $this->actor);
        $this->assertSame('confirmed', $this->order->fresh()->status);
        $this->assertSame(0, OneCAgentTask::count());
        Http::assertNothingSent();
    }

    public function test_card_creation_in_progress_is_shown_without_queuing_another_task(): void
    {
        $this->confirmItem();
        OneCAgentTask::create(['type' => 'odata_read', 'subject_type' => $this->item->product->getMorphClass(),
            'subject_id' => $this->item->product_id, 'title' => 'Тест создания карточки', 'status' => OneCAgentTask::QUEUED]);
        Livewire::test(ViewOrder::class, ['record' => $this->order->id])
            ->assertSee('Карточка создаётся в 1С. Дождитесь завершения.')
            ->assertSee('Проверить создание карточки')
            ->call('openNextCatalogStep');
        $this->assertSame(1, OneCAgentTask::count());
        $this->assertSame('new', $this->order->fresh()->status);
        Mail::assertNothingQueued();
        Http::assertNothingSent();
    }

    public function test_waiting_partial_and_unconfirmed_positions_never_claim_availability(): void
    {
        foreach (['awaiting_supply', 'partial', 'clarifying', 'ordered', 'unavailable'] as $status) {
            $this->confirmItem($status);
            app(OrderAvailabilityConfirmation::class)->confirmIfAvailable($this->order, $this->actor);
            $this->assertSame('new', $this->order->fresh()->status);
            $this->assertStringNotContainsString('наличие подтверждено', app(OrderStatusSmsNotifier::class)->confirmationMessage($this->order->fresh()));
        }
        $this->confirmItem();
        $this->item->update(['fulfillment_confirmed_at' => null]);
        app(OrderAvailabilityConfirmation::class)->confirmIfAvailable($this->order, $this->actor);
        $this->assertSame('new', $this->order->fresh()->status);
        Mail::assertNothingQueued();
        Http::assertNothingSent();
    }
}
