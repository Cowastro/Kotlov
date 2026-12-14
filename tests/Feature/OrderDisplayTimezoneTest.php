<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Order;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderDisplayTimezoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'UTC', 'app.display_timezone' => 'Europe/Minsk', 'services.sms_by.enabled' => false]);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Http::preventStrayRequests();
        Bus::fake();
        Mail::fake();
    }

    public static function times(): array
    {
        return [
            'winter' => ['2026-12-10 14:35:32', '10.12.2026 17:35'],
            'summer' => ['2026-07-10 14:35:32', '10.07.2026 17:35'],
            'next year' => ['2026-12-31 22:35:32', '01.01.2027 01:35'],
        ];
    }

    #[DataProvider('times')]
    public function test_order_history_and_sms_show_minsk_time_without_rewriting_or_resending(string $utc, string $display): void
    {
        $order = $this->fixture($utc);
        DB::table('order_status_sms')->insert(['order_id' => $order->id, 'event_key' => 'synthetic-track',
            'order_status' => 'shipped', 'message' => 'Synthetic tracking notification', 'state' => 'accepted',
            'sms_id' => 'synthetic-sms', 'sent_at' => $utc, 'created_at' => $utc, 'updated_at' => $utc]);
        DB::table('order_status_history')->insert(['order_id' => $order->id, 'status_from' => 'processing',
            'status_to' => 'shipped', 'comment' => 'Synthetic stage history', 'created_at' => $utc, 'updated_at' => $utc]);
        $before = $this->snapshot($order);

        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->assertSeeInOrder(['Время отправки (Минск)', $display, 'Дата (Минск)', $display])
            ->assertSee($display)
            ->assertDontSee(date('d.m.Y H:i', strtotime($utc.' UTC')));

        $this->assertSame($before, $this->snapshot($order));
        $this->assertSame('UTC', config('app.timezone'));
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
        Mail::assertNothingSent();
    }

    public function test_order_list_and_card_use_the_same_display_timezone(): void
    {
        $order = $this->fixture('2026-12-10 14:35:32');
        Livewire::test(ListOrders::class)->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$order])
            ->assertSee('10.12.2026 17:35')
            ->assertTableColumnFormattedStateSet('created_at', '10.12.2026 17:35', $order)
            ->assertTableColumnFormattedStateSet('updated_at', '10.12.2026 17:35', $order);
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertSee('10.12.2026 17:35');
        $this->assertSame('2026-12-10 14:35:32', $order->fresh()->getRawOriginal('created_at'));
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    private function fixture(string $utc): Order
    {
        return Order::withoutEvents(function () use ($utc): Order {
            $order = new Order;
            $order->forceFill(['number' => 'ORD-TIMEZONE-TEST', 'status' => 'processing',
                'customer_name' => 'Тест времени', 'customer_phone' => '+375290000001',
                'delivery_type' => 'evropochta', 'payment_type' => 'cash', 'payment_status' => 'pending',
                'subtotal' => 10, 'total' => 10, 'created_at' => $utc, 'updated_at' => $utc, 'corrected_at' => $utc]);
            $order->save();

            return $order;
        });
    }

    private function snapshot(Order $order): array
    {
        return [
            (array) DB::table('orders')->find($order->id),
            DB::table('order_status_sms')->where('order_id', $order->id)->orderBy('id')->get()->toJson(),
            DB::table('order_status_history')->where('order_id', $order->id)->orderBy('id')->get()->toJson(),
        ];
    }
}
