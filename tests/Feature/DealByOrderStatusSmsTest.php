<?php

namespace Tests\Feature;

use App\Filament\Resources\DealByOrders\DealByOrderResource;
use App\Filament\Resources\DealByOrders\Pages\ViewDealByOrder;
use App\Models\DealByOrderInbox;
use App\Models\IntegrationSource;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Services\Marketplaces\DealByOrderProjector;
use App\Services\Marketplaces\DealByOrderStatusSync;
use App\Services\Orders\OrderStatusSmsNotifier;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class DealByOrderStatusSmsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://app.sms.by/api/v1/sendQuickSMS';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-12-12T12:00:00+00:00'));
        config(['app.url' => 'https://kotlov.by', 'services.sms_by.enabled' => true, 'services.sms_by.token' => 'fake-only', 'services.sms_by.alphaname_id' => '42', 'services.sms_by.deal_by_events_from' => '2026-12-12T11:00:00Z', 'onec.order_queue_enabled' => false]);
        IntegrationSource::where('code', 'onec')->update(['is_active' => false]);
        Http::preventStrayRequests();
        Http::fake([self::URL => Http::response(['sms_id' => 'demo-321'])]);
        Mail::fake();
        $this->mock(DealByOrderStatusSync::class, fn ($mock) => $mock->shouldReceive('syncSafely')->andReturn(true));
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function oldCopy(): Order
    {
        $o = Order::withoutEvents(fn () => Order::forceCreate(['id' => 321, 'number' => 'DBY-DEMO-321', 'status' => 'checking', 'customer_name' => 'Demo customer', 'customer_phone' => '+375291110000', 'delivery_type' => 'courier', 'payment_type' => 'cash', 'subtotal' => 100, 'total' => 100, 'created_at' => '2026-12-11 17:26:02']));
        DealByOrderInbox::create(['remote_order_id' => 'DEMO-321', 'order_id' => $o->id, 'remote_created_at' => '2026-12-11 17:26:02', 'processed_at' => '2026-12-11 17:26:02', 'first_seen_at' => '2026-12-11 17:26:02', 'last_seen_at' => now(), 'payload_hash' => hash('sha256', 'demo'), 'payload' => []]);

        return $o;
    }

    public function test_copy_321_only_new_status_event_creates_one_sms_and_history_is_visible(): void
    {
        $o = $this->oldCopy();
        $old = OrderStatusHistory::forceCreate(['order_id' => $o->id, 'status_from' => 'new', 'status_to' => 'checking', 'created_at' => now()->subDay()]);
        $n = app(OrderStatusSmsNotifier::class);
        $n->record($o, 'checking', 'status:'.$old->id);
        $o->update(['admin_comment' => 'Internal note only']);
        Livewire::test(ViewDealByOrder::class, ['record' => 321])->assertSee('Уведомлений пока нет');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->assertSame(0, $o->statusSms()->count());
        Http::assertNothingSent();
        $o->items()->create(['product_name' => 'Demo item', 'quantity' => 1, 'price' => 100, 'total' => 100, 'fulfillment_confirmed_at' => now(), 'fulfillment_route' => 'own_stock', 'fulfillment_availability_status' => 'available']);
        Livewire::test(ViewDealByOrder::class, ['record' => 321])->callAction('advanceWorkflow')->assertHasNoActionErrors();
        $o->refresh();
        $this->assertSame('confirmed', $o->status);
        $event = $o->statusHistory()->latest('id')->first();
        $n->record($o, 'confirmed', 'status:'.$event->id);
        $this->assertSame(1, $o->statusSms()->count());
        Http::assertNothingSent();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('order_status_sms', ['order_id' => 321, 'state' => 'accepted', 'sms_id' => 'demo-321']);
        Livewire::test(ViewDealByOrder::class, ['record' => 321])->assertSee('СМС покупателю')->assertSee('Принято SMS.BY')->assertSee('KOTLOV: Заказ DBY-DEMO-321')->assertSee('12.12.2026 15:00')->assertSee('Время отправки (Минск)');
        $this->actingAs(User::factory()->create(['role' => 'client', 'is_active' => true]))->get(DealByOrderResource::getUrl('view', ['record' => 321], panel: 'admin'))->assertForbidden();
        $this->assertEquals(100, $o->fresh()->total);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_fresh_projection_notifies_once_but_historical_import_and_repoll_do_not(): void
    {
        $make = fn ($id, $created) => DealByOrderInbox::create(['remote_order_id' => $id, 'remote_status' => 'pending', 'remote_created_at' => $created, 'first_seen_at' => now(), 'last_seen_at' => now(), 'payload_hash' => hash('sha256', $id), 'payload' => ['phone' => '+375291110000', 'client_first_name' => 'Demo', 'products' => [['name' => 'Demo item', 'quantity' => 1, 'price' => 100]]]]);
        $p = app(DealByOrderProjector::class);
        $old = $p->project($make('OLD', now()->subMonth()));
        $fresh = $make('FRESH', now()->subMinutes(5));
        $new = $p->project($fresh);
        $p->project($fresh->fresh());
        $this->assertSame(0, $old->statusSms()->count());
        $this->assertSame(1, $new->statusSms()->count());
        Http::assertNothingSent();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_missing_invalid_or_future_boundary_fails_closed_and_old_pending_is_not_sent(): void
    {
        $o = $this->oldCopy();
        $event = $o->statusHistory()->create(['status_from' => 'new', 'status_to' => 'checking']);
        $n = app(OrderStatusSmsNotifier::class);
        foreach ([null, 'yesterday', '2026-02-30T00:00:00Z', '2026-12-13T00:00:00Z'] as $boundary) {
            config(['services.sms_by.deal_by_events_from' => $boundary]);
            $n->record($o, 'checking', 'status:'.$event->id);
            $this->assertSame(0, $o->statusSms()->count());
        }
        config(['services.sms_by.deal_by_events_from' => '2026-12-12T11:00:00Z']);
        DB::table('order_status_sms')->insert(['order_id' => 321, 'event_key' => 'status:'.$event->id, 'order_status' => 'checking', 'message' => 'Demo stale event', 'state' => 'pending', 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->assertDatabaseHas('order_status_sms', ['order_id' => 321, 'state' => 'skipped']);
        Http::assertNothingSent();
    }

    public function test_event_ownership_timeout_and_global_switch_are_protected(): void
    {
        $o = $this->oldCopy();
        $n = app(OrderStatusSmsNotifier::class);
        $other = Order::withoutEvents(fn () => Order::forceCreate(['number' => 'DBY-DEMO-OTHER', 'status' => 'checking', 'customer_name' => 'Other demo', 'customer_phone' => '+375291110001', 'delivery_type' => 'courier', 'payment_type' => 'cash', 'subtotal' => 100, 'total' => 100]));
        $foreignEvent = $other->statusHistory()->create(['status_from' => 'new', 'status_to' => 'checking']);
        $n->record($o, 'checking', 'status:'.$foreignEvent->id);
        $this->assertSame(0, $o->statusSms()->count());
        $n->record($o, 'checking', 'status:99999');
        $this->assertSame(0, $o->statusSms()->count());
        config(['services.sms_by.enabled' => false]);
        $o->transitionTo('confirmed');
        $this->assertSame(0, $o->statusSms()->count());
        config(['services.sms_by.enabled' => true]);
        Http::fake([self::URL => Http::failedConnection()]);
        $o->transitionTo('processing');
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        $this->artisan('orders:send-status-sms')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame('unconfirmed', $o->statusSms()->sole()->state);
    }
}
