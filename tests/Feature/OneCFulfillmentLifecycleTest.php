<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Schemas\OrderInfolist;
use App\Mail\OrderStatusUpdatedMail;
use App\Models\OneCAgentTask;
use App\Models\Order;
use App\Models\User;
use App\Services\Integrations\OneCBridge\DocumentStatusTaskHandler;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCOrderJourney;
use App\Services\Integrations\OneCBridge\OneCOrderStages;
use App\Services\Integrations\OneCBridge\OneCOrderStates;
use App\Services\Orders\OrderStatusCustomerNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\MailFake;
use Tests\TestCase;

class OneCFulfillmentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function order(array $attributes = []): Order
    {
        Mail::fake();
        $client = User::factory()->create();
        $order = Order::create($attributes + ['number' => 'SYNC-TEST', 'user_id' => $client->id, 'status' => 'confirmed',
            'customer_name' => 'Клиент', 'customer_phone' => '+375291234567', 'customer_email' => $client->email,
            'delivery_type' => 'courier', 'payment_type' => 'cash', 'payment_status' => 'pending', 'subtotal' => 200, 'total' => 200,
            'availability_confirmed_at' => now(), 'onec_order_guid' => 'aaaaaaaa-0000-0000-0000-000000000001',
            'onec_order_number' => 'TEST-1C', 'onec_posted' => true, 'onec_deleted' => false, 'onec_doc_status' => 'КОбеспечению']);
        $order->forceFill(['onec_posted' => true, 'onec_deleted' => false, 'onec_doc_status' => $attributes['onec_doc_status'] ?? 'КОбеспечению'])->save();
        $order->items()->create(['product_name' => 'Ожидаемый товар', 'quantity' => 2, 'price' => 100,
            'fulfillment_availability_status' => 'awaiting_supply', 'fulfillment_confirmed_at' => now()]);

        return $order;
    }

    private function state(Order $order, string $state, $at = null): void
    {
        app(OneCOrderStates::class)->apply([['Заказ' => $order->onec_order_guid, 'Состояние' => $state]], $at);
        $order->refresh();
    }

    public function test_waiting_ready_and_closed_order_update_the_account(): void
    {
        $order = $this->order();
        $this->state($order, 'ОжидаетсяОбеспечение');
        $this->assertSame('processing', $order->status);
        $overview = app(OneCOrderJourney::class)->render($order)->toHtml();
        $this->assertStringContainsString('Этап в 1С', $overview);
        $this->assertStringContainsString('Ожидается обеспечение', $overview);
        $this->assertStringContainsString('Ожидаем поступление', $order->customerItemFulfillment($order->items()->first()));
        $this->state($order, 'ГотовКОтгрузке');
        $this->assertSame('Готов к отгрузке', $order->customerStatusLabel());
        $this->assertStringContainsString('Готов к отгрузке', app(OneCOrderJourney::class)->render($order)->toHtml());
        $this->assertStringContainsString('Подготовлено к отгрузке: 2', $order->customerItemFulfillment($order->items()->first()));
        $this->actingAs($order->user)->get(route('account.orders.show', $order))->assertOk()->assertSeeText('Готов к отгрузке');
        $this->state($order, 'ВПроцессеОтгрузки');
        $this->state($order, 'ВПроцессеОтгрузки');
        $this->assertSame('Передан в доставку', $order->customerStatusLabel());
        $this->state($order, 'Закрыт');
        $this->state($order, 'Закрыт');
        $this->assertSame('Получен', $order->customerStatusLabel());
        $this->assertSame('delivered', $order->status);
        Mail::assertQueuedCount(3);
        $this->assertDatabaseCount('order_stage_email_claims', 3);
        $this->assertSame(3, $order->statusHistory()->count());
    }

    public function test_manual_check_reads_actual_shipping_state_and_notifies_pickup_only_once(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $order = $this->order(['delivery_type' => 'pickup', 'status' => 'processing']);
        config(['services.sms_by.enabled' => true, 'services.sms_by.token' => 'fake-token', 'services.sms_by.alphaname_id' => '42']);
        $actor = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $handler = app(DocumentStatusTaskHandler::class);
        $task = $handler->enqueueDocumentsCheck($order, $actor);
        $this->assertCount(2, $task->payload['queries']);
        $query = rawurldecode($task->payload['queries']['states_1']);
        $this->assertStringContainsString('InformationRegister_СостоянияЗаказовКлиентов', $query);
        $this->assertStringContainsString($order->onec_order_guid, $query);
        $payload = $task->payload;
        $payload['parts'] = ['orders_1' => ['code' => 200], 'states_1' => ['code' => 200]];
        $task->forceFill(['payload' => $payload, 'picked_at' => now()])->save();
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'orders_1'), json_encode(['value' => [[
            'Ref_Key' => $order->onec_order_guid, 'Posted' => true, 'Статус' => 'КОбеспечению', 'Товары' => [['Отменено' => false]]]]]));
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'states_1'), json_encode(['value' => [[
            'Заказ' => $order->onec_order_guid, 'Состояние' => 'ВПроцессеОтгрузки']]]));
        $handler->finished($task, ['ok' => true]);
        $order->refresh();
        $this->assertSame('shipped', $order->status);
        $this->assertStringContainsString('в процессе отгрузки', OrderInfolist::onecState($order)[2]);
        $this->assertStringContainsString('готов к самовывозу', $order->workflowNextStep());
        $handler->finished($task, ['ok' => true]);
        $this->assertSame(1, $order->statusSms()->where('order_status', 'shipped')->count());
        Mail::assertQueuedCount(1);
        Http::assertNothingSent();
    }

    public function test_background_check_updates_waiting_pickup_and_queues_only_one_ready_sms(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $order = $this->order(['delivery_type' => 'pickup', 'status' => 'processing', 'onec_exported_at' => now(),
            'onec_checked_at' => now()->subMinute(), 'onec_state' => 'ОжидаетсяОбеспечение']);
        config(['services.sms_by.enabled' => true, 'services.sms_by.token' => 'fake-token', 'services.sms_by.alphaname_id' => '42']);
        $handler = app(DocumentStatusTaskHandler::class);
        $task = $handler->enqueueCheck(null);
        $this->assertNull($task->created_by);
        $this->assertStringContainsString($order->onec_order_guid, rawurldecode($task->payload['queries']['states_1']));
        $payload = $task->payload;
        $payload['parts'] = ['orders_1' => ['code' => 200], 'states_1' => ['code' => 200]];
        $task->forceFill(['payload' => $payload, 'picked_at' => now()])->save();
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'orders_1'), json_encode(['value' => [[
            'Ref_Key' => $order->onec_order_guid, 'Posted' => true, 'Статус' => 'КОбеспечению', 'Товары' => [['Отменено' => false]]]]]));
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'states_1'), json_encode(['value' => [[
            'Заказ' => $order->onec_order_guid, 'Состояние' => 'ГотовКОтгрузке']]]));
        $handler->finished($task, ['ok' => true]);
        $handler->finished($task, ['ok' => true]);
        $this->assertSame('Готов к самовывозу', $order->fresh()->customerStatusLabel());
        $this->assertSame(1, $order->statusSms()->where('order_status', 'shipped')->count());
        Mail::assertQueuedCount(1);
        Http::assertNothingSent();
    }

    public function test_ready_pickup_does_not_require_site_line_confirmation_again(): void
    {
        $order = $this->order(['delivery_type' => 'pickup']);
        $this->state($order, 'ГотовКОтгрузке');
        $this->assertSame('shipped', $order->status);
        $this->assertSame('Готов к самовывозу', $order->customerStatusLabel());
        $this->assertSame(2, (int) $order->items()->sum('quantity'));
        $html = (new OrderStatusUpdatedMail($order))->render();
        $this->assertStringContainsString('Готов к самовывозу', $html);
        $this->assertStringNotContainsString('передан в доставку', $html);
        $this->assertStringNotContainsString('Ожидаем поступление', $html);
    }

    public function test_closed_pickup_is_received_and_repeated_sync_does_not_notify_again(): void
    {
        $order = $this->order(['delivery_type' => 'pickup', 'status' => 'shipped',
            'deal_control_at' => now()->subDay()]);
        $this->state($order, 'Закрыт');
        $this->state($order, 'Закрыт');
        $this->assertSame('delivered', $order->status);
        $this->assertSame('Получен', $order->customerStatusLabel());
        $this->assertSame('completed', $order->effectiveDealStage());
        $this->assertFalse($order->dealIsActive());
        $this->assertSame('Работа завершена', $order->dealControlLabel());
        $this->assertFalse(Order::query()->dealControl('overdue')->whereKey($order)->exists());
        $this->actingAs($order->user)->get(route('account.orders.show', $order))->assertOk()->assertSeeText('Получен');
        Mail::assertQueuedCount(1);
        $this->assertDatabaseCount('order_stage_email_claims', 1);
        $this->assertSame(1, $order->statusHistory()->count());
    }

    public function test_closed_pickup_document_completes_even_before_register_catches_up(): void
    {
        $order = $this->order(['delivery_type' => 'pickup', 'status' => 'shipped',
            'onec_doc_status' => 'Закрыт', 'onec_state' => 'ГотовКОтгрузке']);
        $this->assertSame('delivered', app(OneCOrderStages::class)->apply($order));
        $this->assertSame('delivered', $order->fresh()->status);
    }

    public function test_ready_to_close_pickup_is_not_received_and_cancelled_lines_do_not_complete(): void
    {
        $order = $this->order(['delivery_type' => 'pickup', 'status' => 'shipped']);
        $this->state($order, 'ГотовКЗакрытию');
        $this->assertSame('shipped', $order->status);
        $order->forceFill(['onec_doc_status' => 'Закрыт'])->save();
        $this->assertNull(app(OneCOrderStages::class)->apply($order, true));
        $this->assertSame('shipped', $order->fresh()->status);
        $order->forceFill(['onec_posted' => false])->save();
        $this->assertNull(app(OneCOrderStages::class)->apply($order));
        Mail::assertNothingQueued();
    }

    public function test_late_register_response_cannot_restore_old_waiting_or_queue_mail_again(): void
    {
        $order = $this->order();
        $this->state($order, 'ГотовКОтгрузке', now());
        $this->state($order, 'ОжидаетсяОбеспечение', now()->subHour());
        $this->assertSame('ГотовКОтгрузке', $order->onec_state);
        $this->assertSame('Готов к отгрузке', $order->customerStatusLabel());
        $this->assertFalse(app(OrderStatusCustomerNotifier::class)->notify($order));
        Mail::assertQueuedCount(1);
    }

    public function test_same_response_uses_new_register_instead_of_old_ready_state(): void
    {
        Storage::fake('local');
        $order = $this->order(['delivery_type' => 'pickup', 'onec_state' => 'ГотовКОтгрузке']);
        $task = OneCAgentTask::create(['type' => 'doc_status', 'title' => 'Test', 'status' => 'sending', 'picked_at' => now(),
            'payload' => ['queries' => ['orders_1' => 'orders', 'states_1' => 'states'], 'parts' => ['orders_1' => ['code' => 200], 'states_1' => ['code' => 200]]]]);
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'orders_1'), json_encode(['value' => [['Ref_Key' => $order->onec_order_guid,
            'Posted' => true, 'Статус' => 'КОбеспечению', 'Товары' => [['Отменено' => false]]]]]));
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'states_1'), json_encode(['value' => [['Заказ' => $order->onec_order_guid, 'Состояние' => 'ОжидаетсяОбеспечение']]]));
        app(DocumentStatusTaskHandler::class)->finished($task, ['ok' => true]);
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame('Комплектация', $order->fresh()->customerStatusLabel());
        Mail::assertQueuedCount(1);
    }

    public function test_cancelled_lines_never_become_a_successful_delivery_from_register(): void
    {
        $order = $this->order(['status' => 'processing', 'onec_doc_status' => 'Закрыт']);
        app(OneCOrderStates::class)->apply([['Заказ' => $order->onec_order_guid, 'Состояние' => 'Закрыт']], now(), [$order->onec_order_guid]);
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertNull(app(OneCOrderStages::class)->apply($order, true));
        Mail::assertNothingQueued();
    }

    public function test_closed_pickup_with_all_cancelled_lines_leaves_work_queue_without_sending(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $order = $this->order(['delivery_type' => 'pickup', 'status' => 'shipped']);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $order->forceFill(['manager_id' => $manager->id])->save();
        $beforeItems = $order->items()->get()->toArray();
        $smsCount = $order->statusSms()->count();
        $task = OneCAgentTask::create(['type' => 'doc_status', 'title' => 'Synthetic closed pickup',
            'status' => 'sending', 'picked_at' => now(), 'payload' => [
                'queries' => ['orders_1' => 'orders', 'states_1' => 'states'],
                'parts' => ['orders_1' => ['code' => 200], 'states_1' => ['code' => 200]],
            ]]);
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'orders_1'), json_encode(['value' => [[
            'Ref_Key' => $order->onec_order_guid, 'Posted' => true, 'DeletionMark' => false,
            'Статус' => 'Закрыт', 'Товары' => [['Отменено' => true]],
        ]]]));
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'states_1'), json_encode(['value' => [[
            'Заказ' => $order->onec_order_guid, 'Состояние' => 'Закрыт',
            'ПроцентОплаты' => 0, 'СуммаОплаты' => 0, 'ПроцентОтгрузки' => 0,
        ]]]));
        $handler = app(DocumentStatusTaskHandler::class);
        $handler->finished($task, ['ok' => true]);
        $handler->finished($task, ['ok' => true]);
        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertFalse($order->dealIsActive());
        $this->assertFalse($order->canRequestCustomerReview());
        $this->assertFalse(Order::query()->operationallyActive()->whereKey($order)->exists());
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame($manager->id, $order->manager_id);
        $this->assertSame($beforeItems, $order->items()->get()->toArray());
        $this->assertSame($smsCount, $order->statusSms()->count());
        $this->assertSame(1, $order->statusHistory()->where('status_to', 'cancelled')->count());
        $this->assertStringContainsString('все строки отменены', $order->statusHistory()->first()->comment);
        $html = view('filament.resources.orders.deal-progress', ['getRecord' => fn () => $order])->render();
        $this->assertStringContainsString('Закрыт с причиной', $html);
        $this->assertStringNotContainsString('aria-label="Этапы сделки"', $html);
        Mail::assertNothingQueued();
        Http::assertNothingSent();
    }

    public function test_cancelled_pickup_requires_current_explicit_zero_and_never_changes_terminal_orders(): void
    {
        foreach ([['onec_shipped_percent' => null], ['onec_shipped_percent' => 20],
            ['onec_paid_checked_at' => now()->subHour()], ['onec_checked_at' => null],
            ['onec_posted' => false], ['onec_deleted' => true], ['status' => 'delivered'],
            ['status' => 'cancelled'], ['archived_at' => now()], ['carrier_stage' => 'delivered'],
            ['delivery_type' => 'courier'], ['onec_state' => 'ГотовКЗакрытию'],
        ] as $i => $override) {
            $order = $this->order(['number' => 'CANCEL-TEST-'.$i, 'status' => 'shipped', 'delivery_type' => 'pickup']);
            $order->forceFill(array_replace(['onec_doc_status' => 'Закрыт', 'onec_state' => 'Закрыт',
                'onec_posted' => true, 'onec_deleted' => false, 'onec_checked_at' => now(),
                'onec_paid_checked_at' => now(), 'onec_shipped_percent' => 0], $override))->save();
            $status = $order->status;
            $this->assertNull(app(OneCOrderStages::class)->apply($order, true));
            $this->assertSame($status, $order->fresh()->status);
        }
        Mail::assertNothingQueued();
    }

    public function test_missing_shipping_percent_is_unknown_not_confirmed_zero(): void
    {
        $order = $this->order(['delivery_type' => 'pickup', 'status' => 'shipped']);
        $order->forceFill(['onec_doc_status' => 'Закрыт', 'onec_checked_at' => now()])->save();
        app(OneCOrderStates::class)->apply([['Заказ' => $order->onec_order_guid,
            'Состояние' => 'Закрыт']], now(), [$order->onec_order_guid]);
        $this->assertNull($order->fresh()->onec_shipped_percent);
        $this->assertSame('shipped', $order->fresh()->status);
        Mail::assertNothingQueued();
    }

    public function test_failed_queue_can_be_retried_without_claiming_a_successful_notification(): void
    {
        $order = $this->order(['status' => 'processing']);
        Mail::shouldReceive('mailer')->with('transactional')->andThrow(new \RuntimeException('Test queue failure'));
        $notifier = app(OrderStatusCustomerNotifier::class);
        $this->assertFalse($notifier->notify($order));
        $this->assertDatabaseCount('order_stage_email_claims', 0);
        Mail::swap(new MailFake(new MailManager(app())));
        $this->assertTrue($notifier->notify($order));
        $this->assertFalse($notifier->notify($order));
        Mail::assertQueuedCount(1);
    }
}
