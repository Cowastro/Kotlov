<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderArchiveRestorer;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class OrderArchiveRestorerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.sms_by.enabled' => true, 'services.sms_by.token' => 'fake', 'services.sms_by.alphaname_id' => '42']);
        Mail::fake();
        Queue::fake();
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function archived(string $status = 'checking'): Order
    {
        $order = Order::withoutEvents(fn () => Order::create([
            'number' => 'ORD-RESTORE-'.Order::count(), 'status' => 'cancelled',
            'customer_name' => 'Test customer', 'customer_phone' => '+375291110000',
            'subtotal' => 100, 'total' => 108, 'delivery_price' => 8,
            'manager_id' => auth()->id(), 'payment_status' => 'pending',
            'archived_at' => now(), 'archived_by' => auth()->id(), 'archive_reason' => 'Ошибка менеджера',
        ]));
        $order->statusHistory()->create(['status_from' => $status, 'status_to' => 'cancelled', 'comment' => 'Архивирование']);

        return $order;
    }

    public function test_restore_preserves_business_data_and_records_actor_without_replaying_side_effects(): void
    {
        $order = $this->archived('processing');
        $other = $this->archived();
        $before = $order->fresh()->getRawOriginal();
        $history = $order->statusHistory()->sole();
        $changes = [];
        Order::updated(function () use (&$changes): void { $changes[] = true; });

        $restored = app(OrderArchiveRestorer::class)->restore($order, auth()->user(), $history->id);

        $this->assertSame('processing', $restored->status);
        $this->assertNull($restored->archived_at);
        $this->assertNull($restored->archived_by);
        $this->assertNull($restored->archive_reason);
        $this->assertTrue(Order::operationallyActive()->whereKey($order->id)->exists());
        $allowed = array_flip(['status', 'archived_at', 'archived_by', 'archive_reason', 'deal_stage', 'deal_version', 'deal_on_hold', 'deal_control_notified_at', 'updated_at']);
        $this->assertSame(array_diff_key($before, $allowed), array_diff_key($restored->getRawOriginal(), $allowed));
        $audit = $restored->statusHistory()->latest('id')->first();
        $this->assertSame(auth()->id(), $audit->user_id);
        $this->assertSame('cancelled', $audit->status_from);
        $this->assertSame('processing', $audit->status_to);
        $this->assertStringContainsString('Повторные уведомления клиенту не отправлялись', $audit->comment);
        $this->assertSame([], $changes);
        $this->assertNotNull($other->fresh()->archived_at);
        $this->assertDatabaseCount('order_status_sms', 0);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_repeated_or_stale_submission_cannot_restore_another_archive_event(): void
    {
        $order = $this->archived();
        $history = $order->statusHistory()->sole();
        $service = app(OrderArchiveRestorer::class);
        $service->restore($order, auth()->user(), $history->id);
        try {
            $service->restore($order, auth()->user(), $history->id);
            $this->fail('Repeated restore must be rejected');
        } catch (ValidationException) {
            $this->assertSame(2, $order->statusHistory()->count());
        }
        $order->refresh()->forceFill(['status' => 'cancelled', 'archived_at' => now()])->saveQuietly();
        $order->statusHistory()->create(['status_from' => 'processing', 'status_to' => 'cancelled']);
        $this->expectException(ValidationException::class);
        $service->restore($order, auth()->user(), $history->id);
    }

    public function test_missing_history_never_falls_back_to_an_arbitrary_stage(): void
    {
        $order = $this->archived();
        $order->statusHistory()->delete();
        $this->assertNull(app(OrderArchiveRestorer::class)->previousTransition($order));
        $this->expectException(ValidationException::class);
        app(OrderArchiveRestorer::class)->restore($order, auth()->user(), 1);
    }

    public function test_other_manager_cannot_restore_by_calling_service_directly(): void
    {
        $order = $this->archived();
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->expectException(AuthorizationException::class);
        app(OrderArchiveRestorer::class)->restore($order, $other, $order->statusHistory()->sole()->id);
    }

    public function test_header_action_restores_previous_stage_and_disappears(): void
    {
        $order = $this->archived();
        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->assertActionVisible('restoreFromArchive')
            ->callAction('restoreFromArchive')
            ->assertHasNoActionErrors()
            ->assertActionHidden('restoreFromArchive');
        $this->assertSame('checking', $order->fresh()->status);
        $this->assertSame(2, $order->statusHistory()->count());
    }

    public function test_archived_table_action_restores_a_delivery_refusal(): void
    {
        $order = $this->archived('shipped');
        Livewire::test(ListOrders::class, ['activeTab' => 'archived'])
            ->assertCanSeeTableRecords([$order])
            ->callTableAction('restoreFromArchive', $order)
            ->assertHasNoTableActionErrors()
            ->assertCanNotSeeTableRecords([$order]);
        $this->assertSame('shipped', $order->fresh()->status);
    }
}
