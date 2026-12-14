<?php

namespace Tests\Feature;

use App\Filament\Resources\DealByOrders\Pages\ViewDealByOrder;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\DealByOrderInbox;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderStatusSmsNotifier;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CancellationReasonSmsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-12-14T10:00:00Z'));
        config(['app.url' => 'https://kotlov.by', 'services.sms_by.enabled' => true,
            'services.sms_by.token' => 'fake', 'services.sms_by.alphaname_id' => '42',
            'services.sms_by.deal_by_events_from' => null, 'onec.order_queue_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake(['*sendQuickSMS' => Http::response(['sms_id' => 'demo-correction'])]);
        Mail::fake();
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function copy322(string $number = 'ORD-2026-0269'): Order
    {
        $order = Order::withoutEvents(fn () => Order::forceCreate([
            'id' => 322, 'number' => $number, 'status' => 'cancelled',
            'customer_name' => 'Synthetic customer', 'customer_phone' => '+375291110000',
            'delivery_type' => 'pickup', 'payment_type' => 'cash', 'subtotal' => 100, 'total' => 100,
            'archive_reason' => 'Нет в наличии', 'archived_at' => now()->subDay(),
            'admin_comment' => 'Private supplier price and manager note',
        ]));
        DB::table('order_status_sms')->insert(['order_id' => 322, 'event_key' => 'status:old',
            'order_status' => 'cancelled', 'message' => 'KOTLOV: '.$number.' отменён.',
            'state' => 'accepted', 'sms_id' => 'original-demo', 'sent_at' => now()->subDay(),
            'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);

        return $order;
    }

    public function test_copy_322_preview_then_confirmation_queues_one_correction_without_changing_order(): void
    {
        $order = $this->copy322();
        $before = $order->fresh()->getRawOriginal();
        $historyCount = $order->statusHistory()->count();
        $expected = 'KOTLOV: Заказ ORD-2026-0269 отменён: товара нет в наличии.';
        $page = Livewire::test(ViewOrder::class, ['record' => 322])
            ->assertActionVisible('cancellation_reason_sms')->mountAction('cancellation_reason_sms')
            ->assertActionMounted('cancellation_reason_sms');
        $modal = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->toHtml();
        $this->assertStringContainsString($expected, $modal);
        $this->assertSame('Подтвердить и поставить СМС в очередь', $page->instance()->getMountedActions()[0]->getModalSubmitActionLabel());
        $this->assertStringNotContainsString('Private supplier price and manager note', $modal);
        $this->assertSame(1, $order->statusSms()->count());
        Http::assertNothingSent();
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertFalse(app(OrderStatusSmsNotifier::class)->queueCancellationReason($order, 'out_of_stock'));
        Livewire::test(ViewOrder::class, ['record' => 322])->assertActionHidden('cancellation_reason_sms');
        $this->assertSame(2, $order->statusSms()->count());
        $this->assertSame($expected, $order->statusSms()->where('event_key', 'cancellation-reason')->sole()->message);
        $this->assertEquals($before, $order->fresh()->getRawOriginal());
        $this->assertSame($historyCount, $order->statusHistory()->count());
        Http::assertNothingSent();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r): bool => $r['message'] === $expected);
        $this->assertDatabaseHas('order_status_sms', ['order_id' => 322, 'event_key' => 'cancellation-reason',
            'state' => 'accepted', 'sms_id' => 'demo-correction']);
        $this->assertDatabaseHas('order_status_sms', ['sms_id' => 'original-demo', 'state' => 'accepted']);
        Livewire::test(ViewOrder::class, ['record' => 322])->assertSee($expected)->assertSee('Принято SMS.BY');
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_other_reason_is_neutral_and_free_text_is_never_used_as_a_code(): void
    {
        $order = $this->copy322();
        $page = Livewire::test(ViewOrder::class, ['record' => 322])->mountAction('cancellation_reason_sms')
            ->setActionData(['reason_type' => 'other'])->assertActionMounted('cancellation_reason_sms');
        $this->assertStringContainsString('KOTLOV: Заказ ORD-2026-0269 отменён.', $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->toHtml());
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('KOTLOV: Заказ ORD-2026-0269 отменён.', $order->statusSms()->where('event_key', 'cancellation-reason')->sole()->message);
        Http::assertNothingSent();
    }

    public function test_unapproved_code_and_stale_cancelled_status_are_rejected(): void
    {
        $order = $this->copy322();
        try {
            app(OrderStatusSmsNotifier::class)->queueCancellationReason($order, 'private note');
            $this->fail('Invalid reason accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason_type', $e->errors());
        }
        DB::table('orders')->where('id', 322)->update(['status' => 'processing']);
        try {
            app(OrderStatusSmsNotifier::class)->queueCancellationReason($order, 'out_of_stock');
            $this->fail('Stale cancellation accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason_type', $e->errors());
        }
        $this->assertSame(1, $order->statusSms()->count());
        Http::assertNothingSent();
    }

    public function test_no_automatic_backfill_or_second_reason_if_original_already_explained(): void
    {
        $order = $this->copy322();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->assertSame(1, $order->statusSms()->count());
        $order->statusSms()->update(['message' => app(OrderStatusSmsNotifier::class)->cancellationMessage($order, 'out_of_stock')]);
        $this->assertFalse(app(OrderStatusSmsNotifier::class)->canClarifyCancellation($order));
        Http::assertNothingSent();
    }

    public function test_deal_by_boundary_and_global_switch_still_control_manual_queue_and_worker(): void
    {
        $order = $this->copy322('DBY-DEMO-322');
        DealByOrderInbox::create(['remote_order_id' => 'DEMO-322', 'order_id' => 322,
            'first_seen_at' => now()->subDay(), 'last_seen_at' => now(), 'payload_hash' => hash('sha256', 'demo'), 'payload' => []]);
        Livewire::test(ViewDealByOrder::class, ['record' => 322])->assertActionHidden('cancellation_reason_sms');
        config(['services.sms_by.deal_by_events_from' => now()->subHour()->toIso8601String()]);
        config(['services.sms_by.enabled' => false]);
        $this->assertFalse(app(OrderStatusSmsNotifier::class)->canClarifyCancellation($order));
        config(['services.sms_by.enabled' => true]);
        $this->assertTrue(app(OrderStatusSmsNotifier::class)->queueCancellationReason($order, 'out_of_stock'));
        config(['services.sms_by.deal_by_events_from' => null]);
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->assertDatabaseHas('order_status_sms', ['order_id' => 322, 'event_key' => 'cancellation-reason', 'state' => 'skipped']);
        Http::assertNothingSent();
    }

    public function test_reopened_order_skips_pending_correction_and_timeout_is_never_retried(): void
    {
        $order = $this->copy322();
        $service = app(OrderStatusSmsNotifier::class);
        $service->queueCancellationReason($order, 'out_of_stock');
        DB::table('orders')->where('id', 322)->update(['status' => 'processing']);
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->assertSame('outdated', $order->statusSms()->where('event_key', 'cancellation-reason')->sole()->state);
        Http::assertNothingSent();
        DB::table('orders')->where('id', 322)->update(['status' => 'cancelled']);
        $this->assertFalse($service->queueCancellationReason($order, 'out_of_stock'));
    }

    public function test_correction_timeout_remains_in_journal_without_automatic_retry(): void
    {
        $order = $this->copy322();
        Http::fake(['*sendQuickSMS' => Http::failedConnection()]);
        app(OrderStatusSmsNotifier::class)->queueCancellationReason($order, 'out_of_stock');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame('unconfirmed', $order->statusSms()->where('event_key', 'cancellation-reason')->sole()->state);
    }

    public function test_reassignment_after_preview_prevents_stale_manager_from_queuing(): void
    {
        $order = $this->copy322();
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        DB::table('orders')->where('id', 322)->update(['manager_id' => $other->id]);
        try {
            app(OrderStatusSmsNotifier::class)->queueCancellationReason($order, 'out_of_stock');
            $this->fail('Stale manager queued correction');
        } catch (AuthorizationException|HttpException $error) {
            if ($error instanceof HttpException) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }
        $this->assertSame(1, $order->statusSms()->count());
        Http::assertNothingSent();
    }

    public function test_client_cannot_invoke_manager_correction(): void
    {
        $order = $this->copy322();
        $this->actingAs(User::factory()->create(['role' => 'client', 'is_active' => true]));
        try {
            app(OrderStatusSmsNotifier::class)->queueCancellationReason($order, 'out_of_stock');
            $this->fail('Client was allowed to queue SMS');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(1, $order->statusSms()->count());
        Http::assertNothingSent();
    }
}
