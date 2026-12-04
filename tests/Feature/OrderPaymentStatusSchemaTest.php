<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OrderPaymentStatusSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_accepts_the_payment_states_used_by_the_application(): void
    {
        Http::preventStrayRequests();
        config(['services.sms_by.enabled' => false]);
        $order = Order::create(['number' => 'PAYMENT-SCHEMA-TEST', 'status' => 'new',
            'customer_name' => 'Тест', 'customer_phone' => '+375291234567', 'delivery_type' => 'pickup',
            'payment_type' => 'cash', 'payment_status' => 'pending', 'subtotal' => 100, 'total' => 100]);
        foreach (['paid' => 'Оплачен', 'failed' => 'Ошибка оплаты', 'refunded' => 'Возврат', 'pending' => 'Оплата при получении'] as $state => $label) {
            $order->update(['payment_status' => $state]);
            $this->assertSame($state, $order->fresh()->payment_status);
            $this->assertSame($label, $order->fresh()->paymentStatusLabel());
            $this->assertSame('new', $order->fresh()->status);
            $this->assertSame('100.00', $order->fresh()->total);
        }
        $this->assertSame(0, $order->statusSms()->count());
        Http::assertNothingSent();
    }
}
