<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\TelephonyCall;
use App\Models\User;
use App\Services\Telephony\OrderCallHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderTelephonyHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_order_claims_unassigned_calls_and_history_contains_every_call_for_customer_phone(): void
    {
        $olderOrder = $this->order('ORD-CALL-OLD', '+375 29 111-22-33');
        $olderCall = $this->makeCall('call-old', '375291112233', [
            'order_id' => $olderOrder->id,
            'manager_note' => 'Первичная консультация.',
        ]);
        $unassignedCall = $this->makeCall('call-before-order', '80 (29) 111-22-33', [
            'manager_note' => 'Клиент попросил оформить заказ.',
        ]);
        $otherCall = $this->makeCall('call-other-client', '375292223344');

        $order = $this->order('ORD-CALL-NEW', '8 (029) 111-22-33');

        $this->assertSame($order->id, $unassignedCall->fresh()->order_id);
        $this->assertSame($olderOrder->id, $olderCall->fresh()->order_id);
        $this->assertNull($otherCall->fresh()->order_id);
        $this->assertEqualsCanonicalizing(
            [$olderCall->id, $unassignedCall->id],
            app(OrderCallHistory::class)->calls($order)->pluck('id')->all(),
        );
    }

    public function test_order_page_shows_complete_customer_call_history_and_recordings(): void
    {
        $order = $this->order('ORD-CALL-VIEW', '+375 29 555-44-33');
        $call = $this->makeCall('call-with-recording', '375295554433', [
            'order_id' => $order->id,
            'status' => 'answered',
            'direction' => 'outbound',
            'conversation_duration' => 125,
            'record_name' => 'recording-file',
            'manager_note' => 'Согласовали состав заказа и доставку.',
        ]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->actingAs($admin)
            ->get(OrderResource::getUrl('view', ['record' => $order], panel: 'admin'))
            ->assertOk()
            ->assertSeeText('Звонки клиента')
            ->assertSeeText('Исходящий звонок')
            ->assertSeeText('Согласовали состав заказа и доставку.')
            ->assertSee(route('telephony.a1.recording', $call), false);
    }

    private function order(string $number, string $phone): Order
    {
        return Order::query()->create([
            'number' => $number,
            'status' => 'new',
            'customer_name' => 'Клиент телефонии',
            'customer_phone' => $phone,
            'subtotal' => 100,
            'total' => 100,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function makeCall(string $uuid, string $phone, array $attributes = []): TelephonyCall
    {
        return TelephonyCall::query()->create(array_merge([
            'provider' => 'a1',
            'external_uuid' => $uuid,
            'direction' => 'inbound',
            'customer_phone' => $phone,
            'status' => 'missed',
            'handling_status' => 'callback_required',
            'started_at' => now(),
        ], $attributes));
    }
}
