<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Mail\OrderStatusUpdatedMail;
use App\Models\IntegrationSource;
use App\Models\Order;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCOrderStages;
use App\Services\Orders\OrderStatusSmsNotifier;
use App\Services\Orders\OrderWorkflow;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class OrderStatusSmsTest extends TestCase
{
    use RefreshDatabase;

    private const SMS_URL = 'https://app.sms.by/api/v1/sendQuickSMS';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://kotlov.by',
            'services.sms_by.enabled' => true,
            'services.sms_by.base_url' => 'https://app.sms.by',
            'services.sms_by.token' => 'test-token',
            'services.sms_by.alphaname_id' => '42',
        ]);
        Http::preventStrayRequests();
    }

    public function test_delivery_check_reads_the_existing_sms_without_resending_it(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $order = $this->order();
        DB::table('order_status_sms')->insert(['order_id' => $order->id, 'event_key' => 'shipment-test',
            'order_status' => 'shipped', 'message' => 'Готов к самовывозу', 'sms_id' => '44146369',
            'state' => 'accepted', 'created_at' => now(), 'updated_at' => now()]);
        Http::fake(['*checkSMS*' => Http::response(['sms_id' => '44146369', 'sent' => true, 'delivered' => true])]);
        $before = DB::table('order_status_sms')->count();
        $notifier = app(OrderStatusSmsNotifier::class);
        $this->assertSame('Доставлено', $notifier->checkDelivery($order));
        $this->assertSame('delivered', $order->statusSms()->where('sms_id', '44146369')->value('state'));
        $this->assertSame('Доставлено', $notifier->checkDelivery($order));
        $this->assertSame($before, DB::table('order_status_sms')->count());
        Http::assertSentCount(1);
    }

    public function test_pickup_notice_uses_warehouse_number_and_working_hours_without_sending(): void
    {
        $order = $this->order(['delivery_type' => 'pickup']);
        $order->forceFill(['status' => 'shipped', 'onec_order_number' => 'МПУТ-000900',
            'onec_order_guid' => '11111111-1111-1111-1111-111111111111', 'onec_state' => 'Закрыт']);
        app(OrderStatusSmsNotifier::class)->record($order, 'shipped', 'pickup-test');
        $message = DB::table('order_status_sms')->where('event_key', 'pickup-test')->value('message');
        $this->assertStringContainsString('МПУТ-000900', $message);
        $this->assertStringContainsString('Ждём вас в рабочее время', $message);
        $this->assertStringContainsString(config('shop.delivery_methods.pickup.address'), $message);
        $mail = new OrderStatusUpdatedMail($order);
        $this->assertSame('Готов к самовывозу', $order->customerStatusLabel());
        $this->assertSame($order->pickupReadyMessage(), $mail->statusDetails['message']);
        Http::assertNothingSent();
    }

    public function test_order_lifecycle_sends_the_buyer_each_status_and_includes_the_tracking_number_on_handover(): void
    {
        // This scenario exercises the standalone workflow, without export to 1C.
        IntegrationSource::query()->where('code', 'onec')->update(['is_active' => false]);

        $sent = [];
        Http::fake([
            self::SMS_URL => function (Request $request) use (&$sent) {
                $this->assertSame('375291110000', $request['phone']);
                $this->assertSame('42', $request['alphaname_id']);
                $sent[] = $request['message'];

                return Http::response(['sms_id' => 'order-test-'.count($sent)]);
            },
        ]);

        $order = $this->order();
        Http::assertNothingSent();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $order->transitionTo('checking');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $order->transitionTo('confirmed');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $order->transitionTo('processing');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $order->forceFill(['evropochta_tracking_number' => 'BY080027046773'])->save();
        app(OrderWorkflow::class)->advance($order, null);
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->assertTrue($order->fresh()->markDeliveryRefused('Клиент отказался при получении.'));
        $order->fresh()->transitionTo('cancelled');

        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->artisan('orders:send-status-sms')->assertSuccessful();

        $this->assertSame([
            'KOTLOV: ORD-2026-0010 принят.',
            'KOTLOV: ORD-2026-0010 проверяем наличие.',
            'KOTLOV: Заказ ORD-2026-0010 принят. Дату отправки и детали уточнит менеджер.',
            'KOTLOV: ORD-2026-0010 передан в доставку. Трек BY080027046773.',
            'KOTLOV: Заказ ORD-2026-0010 отменён.',
        ], $sent);
        $this->assertDatabaseHas('order_status_sms', [
            'order_id' => $order->id, 'order_status' => 'cancelled',
            'state' => 'accepted', 'sms_id' => 'order-test-5',
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('СМС покупателю')
            ->assertSee('Принято SMS.BY')
            ->assertSee('KOTLOV: Заказ ORD-2026-0010 отменён.');
    }

    public function test_out_of_stock_closure_sends_the_public_reason_once_without_the_manager_note(): void
    {
        Http::fake([self::SMS_URL => Http::response(['sms_id' => 'stock-cancellation'])]);
        $order = $this->order();
        $note = 'Внутренний комментарий менеджера';
        $expected = 'KOTLOV: Заказ ORD-2026-0010 отменён: товара нет в наличии.';

        $this->assertTrue($order->markIrrelevant($note, 'out_of_stock'));
        $this->assertSame('Нет в наличии: '.$note, $order->fresh()->archive_reason);
        $this->assertSame($expected, $order->statusSms()->where('order_status', 'cancelled')->sole()->message);
        Http::assertNothingSent();

        $this->assertFalse($order->fresh()->markIrrelevant($note, 'out_of_stock'));
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->artisan('orders:send-status-sms')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['message'] === $expected);
    }

    public function test_stock_words_in_an_internal_comment_do_not_select_the_public_template(): void
    {
        $other = $this->order();
        $this->assertTrue($other->markIrrelevant('Нет в наличии: внутренний текст', 'other'));
        $this->assertSame('KOTLOV: Заказ ORD-2026-0010 отменён.', $other->statusSms()->where('order_status', 'cancelled')->sole()->message);

        $unstructured = $this->order(['number' => 'ORD-2026-0011']);
        $this->assertTrue($unstructured->transitionTo('cancelled', 'Нет в наличии'));
        $this->assertSame('KOTLOV: Заказ ORD-2026-0011 отменён.', $unstructured->statusSms()->where('order_status', 'cancelled')->sole()->message);
        Http::assertNothingSent();
    }

    public function test_a_manually_created_order_in_processing_gets_one_acceptance_sms_and_pickup_uses_its_own_text(): void
    {
        Http::fake([self::SMS_URL => Http::response(['sms_id' => 'order-test'])]);
        $order = $this->order(['status' => 'processing', 'delivery_type' => 'pickup']);
        $this->assertSame(['new'], $order->statusSms()->pluck('order_status')->all());
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $order->transitionTo('shipped');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $order->transitionTo('delivered');
        $this->artisan('orders:send-status-sms')->assertSuccessful();

        $this->assertSame([
            'KOTLOV: ORD-2026-0010 принят.',
            'KOTLOV: '.$order->pickupReadyMessage(),
            'KOTLOV: ORD-2026-0010 доставлен.',
            'KOTLOV: Оставьте отзыв: https://kotlov.by/r/'.$order->fresh()->review_sms_token,
        ], Http::recorded()->map(fn (array $entry): string => $entry[0]['message'])->all());
    }

    public function test_successful_one_c_closure_sends_one_review_sms_and_records_it_without_a_manager(): void
    {
        Mail::fake();
        Http::fake([self::SMS_URL => Http::response(['sms_id' => 'closed-order'])]);
        $order = $this->order([
            'status' => 'shipped',
            'onec_order_guid' => '6297bf5c-8b7b-4b73-8536-874d0677d501',
        ]);
        $order->forceFill([
            'onec_posted' => true,
            'onec_doc_status' => 'Закрыт',
        ])->save();
        $stages = app(OneCOrderStages::class);
        $this->assertNull($stages->apply($order, allLinesCancelled: true));
        $this->assertDatabaseMissing('order_status_sms', ['event_key' => 'customer-review']);
        $this->assertSame('delivered', $stages->apply($order));
        $this->assertNull($stages->apply($order));
        $this->assertDatabaseHas('order_status_sms', ['event_key' => 'customer-review', 'state' => 'pending']);
        Http::assertNothingSent();

        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->assertNull($stages->apply($order));
        $this->artisan('orders:send-status-sms')->assertSuccessful();

        $requests = Http::recorded(fn (Request $request): bool => str_contains($request['message'], 'Оставьте отзыв'));
        $this->assertCount(1, $requests);
        $this->assertSame('375291110000', $requests->first()[0]['phone']);
        $this->assertSame('closed-order', $order->fresh()->review_sms_id);
        $this->assertDatabaseHas('order_status_sms', ['event_key' => 'customer-review', 'state' => 'accepted']);
        $this->assertNull($order->statusHistory()->where('comment', 'like', 'Автоматически отправлена ссылка на отзыв%')->sole()->user_id);
    }

    public function test_review_sms_skips_cancelled_and_previously_contacted_orders_and_does_not_retry_timeout(): void
    {
        Http::fake([self::SMS_URL => Http::failedConnection()]);
        $cancelled = $this->order(['status' => 'shipped']);
        $cancelled->transitionTo('delivered');
        $cancelled->transitionTo('cancelled');
        $contacted = $this->order(['number' => 'ORD-CONTACTED', 'status' => 'shipped']);
        $contacted->transitionTo('delivered');
        $contacted->forceFill(['review_sms_sent_at' => now(), 'review_sms_id' => 'manual-review'])->save();
        $timeout = $this->order(['number' => 'ORD-TIMEOUT', 'status' => 'shipped']);
        $timeout->transitionTo('delivered');

        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->artisan('orders:send-status-sms')->assertSuccessful();

        $requests = Http::recorded(fn (Request $request): bool => str_contains($request['message'], 'Оставьте отзыв'));
        $this->assertCount(1, $requests);
        $this->assertSame('not_needed', $cancelled->statusSms()->where('event_key', 'customer-review')->value('state'));
        $this->assertSame('not_needed', $contacted->statusSms()->where('event_key', 'customer-review')->value('state'));
        $this->assertSame('unconfirmed', $timeout->statusSms()->where('event_key', 'customer-review')->value('state'));
        $this->assertNull($timeout->fresh()->review_sms_id);
    }

    public function test_rollback_and_marketplace_import_do_not_send_and_uncertain_sends_are_not_retried(): void
    {
        Http::fake([self::SMS_URL => Http::failedConnection()]);
        DB::beginTransaction();
        $this->order();
        DB::rollBack();
        $this->assertDatabaseCount('order_status_sms', 0);

        $this->order(['number' => 'DBY-100']);
        $this->order(['number' => 'ORD-NO-PHONE', 'customer_phone' => 'Не указан']);
        $order = $this->order();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->artisan('orders:send-status-sms')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertDatabaseCount('order_status_sms', 2);
        $this->assertDatabaseHas('order_status_sms', ['order_id' => $order->id, 'state' => 'unconfirmed']);
        $this->assertDatabaseHas('order_status_sms', ['state' => 'no_phone']);
        $this->assertSame('new', $order->fresh()->status);
    }

    public function test_old_stage_sms_are_skipped_when_order_advanced_before_the_worker_runs(): void
    {
        Http::fake([self::SMS_URL => Http::response(['sms_id' => 'latest-only'])]);
        $order = $this->order();
        $order->transitionTo('processing');
        $order->transitionTo('shipped');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('order_status_sms', ['order_id' => $order->id, 'order_status' => 'processing', 'state' => 'outdated']);
    }

    public function test_confirmation_uses_dispatch_date_without_supplier_or_restock_details(): void
    {
        $this->travelTo(new \DateTimeImmutable('2026-12-05T10:00:00+03:00'));
        $order = $this->order(['planned_delivery_date' => '2026-12-08', 'fulfillment_customer_note' => 'Докупить у поставщика в понедельник']);
        $order->items()->create(['product_name' => 'Счётчик', 'quantity' => 2, 'price' => 100,
            'fulfillment_availability_status' => 'awaiting_supply', 'fulfillment_expected_date' => '2026-12-07']);
        $notifier = app(OrderStatusSmsNotifier::class);
        $notifier->record($order, 'confirmed', 'estimate');
        $notifier->record($order, 'confirmed', 'estimate');
        $this->assertSame('KOTLOV: Заказ ORD-2026-0010 принят. Ориентировочная отправка — 08.12. Детали уточнит менеджер.',
            $order->statusSms()->where('event_key', 'estimate')->sole()->message);
        Http::assertNothingSent();
    }

    public function test_unknown_or_past_dispatch_date_is_not_replaced_by_restock_date(): void
    {
        $this->travelTo(new \DateTimeImmutable('2026-12-05T10:00:00+03:00'));
        foreach ([null, '2026-12-04'] as $index => $date) {
            $order = $this->order(['number' => 'ORD-ESTIMATE-'.$index, 'planned_delivery_date' => $date]);
            $order->items()->create(['product_name' => 'Счётчик', 'quantity' => 2, 'price' => 100,
                'fulfillment_availability_status' => 'awaiting_supply', 'fulfillment_expected_date' => '2026-12-07']);
            $this->assertSame('KOTLOV: Заказ '.$order->number.' принят. Дату отправки и детали уточнит менеджер.',
                app(OrderStatusSmsNotifier::class)->confirmationMessage($order));
        }
        Http::assertNothingSent();
    }

    public function test_pickup_acceptance_does_not_promise_dispatch_or_claim_readiness(): void
    {
        $order = $this->order(['delivery_type' => 'pickup', 'planned_delivery_date' => today()->addDays(2)]);
        $this->assertSame('KOTLOV: Заказ ORD-2026-0010 принят. О готовности к самовывозу сообщим дополнительно.',
            app(OrderStatusSmsNotifier::class)->confirmationMessage($order));
        Http::assertNothingSent();
    }

    public function test_quick_transfer_preserves_one_acceptance_notice_instead_of_duplicate_stage_sms(): void
    {
        Http::fake([self::SMS_URL => Http::response(['sms_id' => 'estimate-test'])]);
        $order = $this->order(['planned_delivery_date' => today()->addDays(2)]);
        $order->transitionTo('confirmed');
        $order->transitionTo('processing');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $notices = Http::recorded(fn (Request $request): bool => str_contains($request['message'], 'Ориентировочная отправка'));
        $this->assertCount(1, $notices);
        $this->assertSame('accepted', $order->statusSms()->where('order_status', 'confirmed')->sole()->state);
        $this->assertSame(0, $order->statusSms()->where('order_status', 'processing')->count());
    }

    public function test_already_sent_confirmation_is_not_repeated_when_execution_starts(): void
    {
        Http::fake([self::SMS_URL => Http::response(['sms_id' => 'estimate-test'])]);
        $order = $this->order(['planned_delivery_date' => today()->addDays(2)]);
        $order->transitionTo('confirmed');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $order->transitionTo('processing');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_contains($request['message'], 'Ориентировочная отправка')));
        $this->assertSame(0, $order->statusSms()->where('order_status', 'processing')->count());
    }

    public function test_a_changed_estimate_replaces_the_pending_old_confirmation(): void
    {
        Http::fake([self::SMS_URL => Http::response(['sms_id' => 'estimate-test'])]);
        $order = $this->order(['planned_delivery_date' => today()->addDays(2)]);
        $order->transitionTo('confirmed');
        $order->update(['planned_delivery_date' => today()->addDays(3)]);
        $order->transitionTo('processing');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $notices = Http::recorded(fn (Request $request): bool => str_contains($request['message'], 'Ориентировочная отправка'));
        $this->assertCount(1, $notices);
        $this->assertStringContainsString(today()->addDays(3)->format('d.m'), $notices->first()[0]['message']);
        $this->assertSame('outdated', $order->statusSms()->where('order_status', 'confirmed')->sole()->state);
    }

    public function test_legacy_confirmation_does_not_gain_permission_to_send_after_transfer(): void
    {
        Http::fake([self::SMS_URL => Http::response(['sms_id' => 'estimate-test'])]);
        $order = $this->order();
        DB::table('order_status_sms')->insert(['order_id' => $order->id, 'event_key' => 'legacy-confirmed',
            'order_status' => 'confirmed', 'message' => 'KOTLOV: '.$order->number.' принят в обработку. Состав и сроки — в письме или у менеджера.',
            'state' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $order->transitionTo('processing');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->assertSame('outdated', $order->statusSms()->where('event_key', 'legacy-confirmed')->sole()->state);
        $this->assertCount(0, Http::recorded(fn (Request $request): bool => str_contains($request['message'], 'Состав и сроки')));
    }

    private function order(array $overrides = []): Order
    {
        return Order::query()->create($overrides + [
            'number' => 'ORD-2026-0010',
            'status' => 'new',
            'customer_name' => 'Тестовый покупатель',
            'customer_phone' => '8 (029) 111-00-00',
            'delivery_type' => 'evropochta',
            'payment_type' => 'evropochta_cod',
            'payment_status' => 'pending',
            'subtotal' => 100,
            'total' => 100,
        ]);
    }
}
