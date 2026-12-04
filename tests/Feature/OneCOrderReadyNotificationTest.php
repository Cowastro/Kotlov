<?php

namespace Tests\Feature;

use App\Models\OneCAgentTask;
use App\Models\OneCSupplierOrder;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Integrations\OneCBridge\DocumentStatusTaskHandler;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCOrderStates;
use App\Services\Integrations\OneCBridge\OneCSupplierOrderStates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OneCOrderReadyNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function order(array $attributes = []): Order
    {
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('local');
        // The entire scenario runs in SQLite, with no external requests or SMS sends.
        config(['services.sms_by.enabled' => true, 'services.sms_by.token' => 'fake-token', 'services.sms_by.alphaname_id' => '42']);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $order = Order::create($attributes + ['number' => 'ORD-2026-0250', 'manager_id' => $manager->id,
            'status' => 'processing', 'customer_name' => 'Тестовый клиент', 'customer_phone' => '+375291234567',
            'delivery_type' => 'courier', 'payment_type' => 'cash', 'payment_status' => 'pending',
            'subtotal' => 755.84, 'total' => 755.84, 'availability_confirmed_at' => now(),
            'onec_order_guid' => 'aaaaaaaa-0000-0000-0000-000000000001', 'onec_order_number' => 'МПУТ-000793',
            'onec_exported_at' => now(), 'onec_checked_at' => now()]);
        $order->forceFill(['onec_posted' => true, 'onec_deleted' => false,
            'onec_doc_status' => 'КОбеспечению', 'onec_state' => 'ОжидаетсяОбеспечение'])->save();

        return $order;
    }

    private function state(Order $order, string $state, $at = null, array $cancelled = []): void
    {
        app(OneCOrderStates::class)->apply([['Заказ' => $order->onec_order_guid, 'Состояние' => $state]], $at, $cancelled);
    }

    private function finish(OneCAgentTask $task, Order $order, string $state): void
    {
        $payload = $task->payload;
        $payload['parts'] = ['orders_1' => ['code' => 200], 'states_1' => ['code' => 200]];
        $task->forceFill(['payload' => $payload, 'picked_at' => now()])->save();
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'orders_1'), json_encode(['value' => [[
            'Ref_Key' => $order->onec_order_guid, 'Posted' => true, 'DeletionMark' => false,
            'Статус' => 'КОбеспечению', 'Товары' => [['Отменено' => false]]]]]));
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'states_1'), json_encode(['value' => [[
            'Заказ' => $order->onec_order_guid, 'Состояние' => $state]]]));
        app(DocumentStatusTaskHandler::class)->finished($task, ['ok' => true]);
    }

    public function test_ord_0250_background_ready_notifies_responsible_once_without_sms(): void
    {
        $order = $this->order();
        $other = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $smsCount = $order->statusSms()->count();
        $handler = app(DocumentStatusTaskHandler::class);
        $background = $handler->enqueueCheck(null);
        $this->assertNull($background->created_by);
        $this->finish($background, $order, 'ОжидаетсяОбеспечение');
        $this->assertDatabaseCount('notifications', 0);
        $this->finish($background, $order, 'ГотовКОтгрузке');
        $notice = $order->manager->notifications()->sole();
        $this->assertSame('Готов к отгрузке · ORD-2026-0250', $notice->data['title']);
        $this->assertStringContainsString('МПУТ-000793', $notice->data['body']);
        $this->assertSame($order->id, $notice->data['onec_ready_order_id']);
        $this->assertStringContainsString('/admin/orders/'.$order->id, $notice->data['actions'][0]['url']);
        $notice->markAsRead();
        $this->finish($background, $order, 'ГотовКОтгрузке');
        $manual = $handler->enqueueDocumentsCheck($order, $other);
        $this->finish($manual, $order, 'ГотовКОтгрузке');
        $this->assertDatabaseCount('notifications', 1);
        $this->assertNotNull($notice->fresh()->read_at);
        $this->assertSame(0, $other->notifications()->count());
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame('Готов к отгрузке', $order->fresh()->customerStatusLabel());
        $this->assertSame($smsCount, $order->statusSms()->count());
        Mail::assertNothingQueued();
        Http::assertNothingSent();
    }

    public function test_supplier_receipt_alone_is_not_customer_order_readiness(): void
    {
        $order = $this->order();
        $supplier = Supplier::create(['code' => 'rn-test', 'name' => 'RN-Profi', 'is_active' => true]);
        $purchase = OneCSupplierOrder::create(['order_id' => $order->id, 'supplier_id' => $supplier->id,
            'status' => 'created', 'onec_order_guid' => 'bbbbbbbb-0000-0000-0000-000000000001',
            'onec_order_number' => '00УТ-000687', 'onec_posted' => true, 'onec_deleted' => false]);
        app(OneCSupplierOrderStates::class)->apply([['Заказ_Key' => $purchase->onec_order_guid, 'Состояние' => 'Закрыт']], now());
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame('ОжидаетсяОбеспечение', $order->fresh()->onec_state);
        $this->state($order, 'ГотовКОтгрузке');
        $this->assertDatabaseCount('notifications', 1);
        Http::assertNothingSent();
    }

    public function test_repeated_waiting_ready_and_late_responses_do_not_duplicate_notice(): void
    {
        $order = $this->order();
        $this->state($order, 'ОжидаетсяОбеспечение');
        $this->state($order, 'ГотовКОтгрузке', now()->subHour());
        $this->assertDatabaseCount('notifications', 0);
        $this->state($order, 'ГотовКОтгрузке');
        $this->state($order, 'ОжидаетсяОбеспечение');
        $this->state($order, 'ГотовКОтгрузке');
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_invalid_or_finished_orders_and_cancelled_lines_do_not_notify(): void
    {
        $order = $this->order();
        foreach ([['onec_posted' => false], ['onec_deleted' => true], ['onec_doc_status' => 'Закрыт'],
            ['archived_at' => now()], ['status' => 'cancelled'], ['status' => 'delivered'], ['status' => 'shipped']] as $attributes) {
            $order->forceFill(['onec_posted' => true, 'onec_deleted' => false, 'onec_doc_status' => 'КОбеспечению',
                'archived_at' => null, 'status' => 'processing'])->saveQuietly();
            $order->forceFill($attributes)->saveQuietly();
            $this->state($order, 'ГотовКОтгрузке');
        }
        $order->forceFill(['status' => 'processing'])->saveQuietly();
        $this->state($order, 'ГотовКОтгрузке', null, [$order->onec_order_guid]);
        $this->assertDatabaseCount('notifications', 0);
        Http::assertNothingSent();
    }

    public function test_telegram_assignment_resolves_responsible_and_missing_manager_falls_back_to_admin(): void
    {
        $order = $this->order();
        $manager = $order->manager;
        $manager->forceFill(['telegram_username' => 'responsible_test'])->save();
        $order->forceFill(['manager_id' => null, 'assigned_to' => '@responsible_test'])->save();
        $this->state($order, 'ГотовКОтгрузке');
        $this->assertSame(1, $manager->notifications()->count());
        $this->assertDatabaseCount('notifications', 1);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $inactive = User::factory()->create(['role' => 'admin', 'is_active' => false]);
        $manager->forceFill(['is_active' => false])->save();
        $this->state($order, 'ГотовКОтгрузке');
        $this->state($order, 'ГотовКОтгрузке');
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(0, $inactive->notifications()->count());
    }

    public function test_rolled_back_state_does_not_lose_notification_on_retry(): void
    {
        $order = $this->order();
        DB::beginTransaction();
        $this->state($order, 'ГотовКОтгрузке');
        $this->assertDatabaseCount('notifications', 1);
        DB::rollBack();
        $this->assertDatabaseCount('notifications', 0);
        $this->state($order, 'ГотовКОтгрузке');
        $this->state($order, 'ГотовКОтгрузке');
        $this->assertDatabaseCount('notifications', 1);
        Http::assertNothingSent();
    }
}
