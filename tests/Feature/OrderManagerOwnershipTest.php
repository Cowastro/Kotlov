<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Supplier;
use App\Models\SupplierOrderRequest;
use App\Models\User;
use App\Services\CrmMail\CrmMailSender;
use App\Services\Orders\OrderItemFulfillmentManager;
use App\Services\Orders\OrderManagerAccess;
use App\Services\Orders\SupplierOrderRequestBuilder;
use App\Services\Orders\SupplierReservationMailService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class OrderManagerOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['services.sms_by.enabled' => false]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_foreign_manager_can_view_but_cannot_edit_order(): void
    {
        [$owner, $other, $order] = $this->fixture();
        $this->actingAs($other);
        $this->assertTrue(OrderResource::canView($order));
        $this->assertFalse(OrderResource::canEdit($order));
        $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertForbidden();
        $this->actingAs($owner);
        $this->assertTrue(OrderResource::canEdit($order));
    }

    public function test_custom_action_rechecks_ownership_after_page_was_opened(): void
    {
        [$owner, $other, $order] = $this->fixture();
        $this->actingAs($owner);
        $action = Action::make('repeatSupplierRequest')->record($order);
        Order::whereKey($order->id)->update(['manager_id' => $other->id]);

        $this->expectException(Halt::class);
        $action->callBefore();
    }

    public function test_order_item_action_is_also_protected(): void
    {
        [, $other, $order] = $this->fixture();
        $item = $this->item($order);
        $this->actingAs($other);
        $this->expectException(Halt::class);
        Action::make('changeFulfillment')->record($item)->callBefore();
    }

    public function test_bulk_action_cannot_change_foreign_order(): void
    {
        [, $other, $order] = $this->fixture();
        $order->update(['status' => 'new']);
        $this->actingAs($other);
        Livewire::test(ListOrders::class)
            ->callTableBulkAction('markIrrelevant', [$order], ['reason' => 'Повторное действие'])
            ->assertNotified('Заказ ведёт другой менеджер');
        $this->assertSame('new', $order->fresh()->status);
        $this->assertNull($order->fresh()->archived_at);
    }

    public function test_foreign_manager_cannot_change_fulfillment_through_service(): void
    {
        [, $other, $order] = $this->fixture();
        $item = $this->item($order);
        try {
            app(OrderItemFulfillmentManager::class)->confirm($item, 'own_stock', null, $other, purchasePrice: 1);
            $this->fail('Foreign manager changed fulfillment');
        } catch (AuthorizationException) {
            $this->assertNull($item->fresh()->fulfillment_confirmed_by);
            $this->assertNull($item->fresh()->fulfillment_route);
            $this->assertDatabaseCount('order_item_fulfillment_histories', 0);
        }
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_foreign_manager_cannot_prepare_supplier_documents(): void
    {
        [, $other, $order] = $this->fixture();
        $this->expectException(AuthorizationException::class);
        app(SupplierOrderRequestBuilder::class)->buildDrafts($order, $other);
    }

    public function test_explicit_admin_transfer_allows_new_owner_and_blocks_previous_owner(): void
    {
        [$owner, $other, $order] = $this->fixture();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $access = app(OrderManagerAccess::class);
        $access->assertCanManage($order, $admin);
        Order::whereKey($order->id)->update(['manager_id' => $other->id]);
        $access->assertCanManage($order, $other);
        $this->expectException(AuthorizationException::class);
        $access->assertCanManage($order, $owner);
    }

    public static function finishedOrders(): array
    {
        return [['processing', null], ['shipped', null], ['completed', null], ['cancelled', null], ['confirmed', 'aaaaaaaa-0000-0000-0000-000000000001']];
    }

    #[DataProvider('finishedOrders')]
    public function test_even_owner_cannot_restart_reserve_after_order_was_processed(string $status, ?string $guid): void
    {
        [$owner, , $order] = $this->fixture();
        $request = $this->request($order, $owner);
        $order->forceFill(['status' => $status, 'onec_order_guid' => $guid])->save();
        try {
            app(SupplierReservationMailService::class)->sendOrderRequest($request, $owner, 'supplier@example.test', 'Повтор');
            $this->fail('Processed order allowed reserve request');
        } catch (ValidationException) {
            $this->assertNull($request->fresh()->note);
            $this->assertDatabaseCount('crm_mail_threads', 0);
        }
    }

    public function test_foreign_manager_cannot_send_existing_supplier_draft(): void
    {
        [$owner, $other, $order] = $this->fixture();
        $thread = $this->thread($this->request($order, $owner));
        $this->expectException(AuthorizationException::class);
        app(CrmMailSender::class)->sendSupplierDraft($thread, $other);
    }

    public function test_already_sent_request_cannot_be_resent_from_stale_draft(): void
    {
        [$owner, , $order] = $this->fixture();
        $request = $this->request($order, $owner);
        $original = $this->thread($request);
        $duplicate = $original->fresh(['messages']);
        CrmMailMessage::create(['thread_id' => $original->id, 'mailbox_id' => $original->mailbox_id,
            'direction' => 'outgoing', 'from_email' => 'order@kotlov.by', 'subject' => 'Тест',
            'to' => [['email' => 'supplier@example.test']], 'text_body' => 'Уже отправлено', 'sent_at' => now()]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Повторная отправка запрещена');
        app(CrmMailSender::class)->sendSupplierDraft($duplicate, $owner);
    }

    public function test_parallel_send_is_stopped_before_mail_transport(): void
    {
        [$owner, , $order] = $this->fixture();
        $request = $this->request($order, $owner);
        $thread = $this->thread($request);
        $lock = Cache::lock('supplier-reserve-mail:request:'.$request->id, 120);
        $this->assertTrue($lock->get());
        try {
            app(CrmMailSender::class)->sendSupplierDraft($thread, $owner);
            $this->fail('Concurrent send was allowed');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('уже отправляется', $exception->getMessage());
        } finally {
            $lock->release();
        }
        $this->assertDatabaseCount('crm_mail_messages', 0);
    }

    private function fixture(): array
    {
        $owner = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $order = Order::create(['number' => 'TEST-OWNERSHIP', 'manager_id' => $owner->id, 'status' => 'confirmed',
            'customer_name' => 'Тест', 'customer_phone' => '+375290000000', 'delivery_type' => 'pickup',
            'payment_type' => 'cash', 'payment_status' => 'pending', 'subtotal' => 100, 'total' => 100]);

        return [$owner, $other, $order];
    }

    private function item(Order $order): OrderItem
    {
        return OrderItem::create(['order_id' => $order->id, 'product_name' => 'Тест', 'quantity' => 1, 'price' => 100, 'total' => 100]);
    }

    private function request(Order $order, User $owner): SupplierOrderRequest
    {
        $supplier = Supplier::create(['code' => 'test-ownership', 'name' => 'Тест', 'is_active' => true]);

        return SupplierOrderRequest::create(['order_id' => $order->id, 'supplier_id' => $supplier->id,
            'created_by' => $owner->id, 'number' => 'TEST-REQUEST', 'route' => 'supplier_purchase', 'status' => 'draft',
            'supplier_name' => $supplier->name]);
    }

    private function thread(SupplierOrderRequest $request): CrmMailThread
    {
        $mailbox = CrmMailbox::firstOrCreate(['email' => 'order@kotlov.by'], ['name' => 'Тест', 'username' => 'order@kotlov.by', 'is_enabled' => true]);

        return CrmMailThread::create(['mailbox_id' => $mailbox->id, 'supplier_order_request_id' => $request->id,
            'thread_key' => 'test-'.bin2hex(random_bytes(6)), 'status' => 'draft', 'subject' => 'Тест',
            'participant_email' => 'supplier@example.test']);
    }
}
