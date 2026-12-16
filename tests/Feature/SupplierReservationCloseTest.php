<?php

namespace Tests\Feature;

use App\Filament\Pages\SupplierReservations;
use App\Models\{Category, CrmMailbox, CrmMailThread, Order, Product, Supplier, SupplierOrderRequest, User};
use App\Services\Orders\SupplierReservationDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class SupplierReservationCloseTest extends TestCase
{
    use RefreshDatabase;

    public function test_close_confirmed_request_archives_it_and_records_the_manager_once(): void
    {
        [$user, $supplier, $order, $product, $mailbox] = $this->fixture();
        $request = SupplierOrderRequest::create(['order_id' => $order->id, 'supplier_id' => $supplier->id, 'created_by' => $user->id,
            'supplier_name' => $supplier->name, 'number' => 'SR-CLOSE', 'route' => 'supplier_purchase', 'status' => 'acknowledged',
            'acknowledged_at' => now()->subHour(), 'supplier_response_note' => 'Подтверждены 2 штуки']);
        $thread = $this->thread($user, $supplier, $product, $mailbox, $request->id);
        Mail::fake();
        Livewire::test(SupplierReservations::class)->assertSee('Закрыть')
            ->callAction('closeReservation', arguments: ['kind' => 'request', 'id' => $request->id])->assertHasNoActionErrors()
            ->assertDontSee('SR-CLOSE')->set('state', 'archive')->assertSee('SR-CLOSE')->assertSee('Закрыт');
        $this->assertSame('closed', $request->fresh()->status);
        $this->assertNotNull($request->fresh()->acknowledged_at);
        $this->assertSame('Подтверждены 2 штуки', $request->fresh()->supplier_response_note);
        $this->assertNull($request->fresh()->fulfilled_at);
        $this->assertSame('new', $order->fresh()->status);
        $this->assertSame('closed', $thread->fresh()->status);
        $this->assertNull($thread->fresh()->next_follow_up_at);
        $this->assertStringContainsString('Условия поставщика', $thread->fresh()->manager_note);
        $this->assertCount(1, $thread->messages);
        app(SupplierReservationDesk::class)->close('request', $request->id, $user);
        $this->assertSame(1, $request->statusHistories()->count());
        $this->assertDatabaseHas('supplier_order_request_status_histories', ['supplier_order_request_id' => $request->id,
            'user_id' => $user->id, 'status_from' => 'acknowledged', 'status_to' => 'closed']);
        Mail::assertNothingSent();
    }

    public function test_close_standalone_reserve_keeps_mail_and_is_idempotent(): void
    {
        [$user, $supplier, , $product, $mailbox] = $this->fixture();
        $thread = $this->thread($user, $supplier, $product, $mailbox);
        Livewire::test(SupplierReservations::class)->callAction('closeReservation', arguments: ['kind' => 'product', 'id' => $thread->id])
            ->assertHasNoActionErrors()->set('state', 'archive')->assertSee('Резерв товара №'.$thread->id);
        $this->assertSame('closed', $thread->fresh()->status);
        $this->assertNull($thread->fresh()->next_follow_up_at);
        $this->assertStringContainsString($user->name, $thread->fresh()->manager_note);
        $this->assertStringContainsString('Условия поставщика', $thread->fresh()->manager_note);
        $this->assertCount(1, $thread->messages);
        $this->assertSame(0, SupplierOrderRequest::count());
        $before = $thread->fresh()->manager_note;
        app(SupplierReservationDesk::class)->close('product', $thread->id, $user);
        $this->assertSame($before, $thread->fresh()->manager_note);
    }

    public function test_close_cannot_target_private_mail_or_accounting(): void
    {
        [$user, $supplier, , $product, $mailbox] = $this->fixture();
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $mailbox->users()->attach($other);
        $thread = $this->thread($other, $supplier, $product, $mailbox);
        Livewire::test(SupplierReservations::class)->callAction('closeReservation', arguments: ['kind' => 'product', 'id' => $thread->id])->assertStatus(404);
        $this->assertSame('waiting_customer', $thread->fresh()->status);
        $mailbox->users()->detach();
        $accounting = $this->thread($user, $supplier, $product, $mailbox, null, 'order_accounting_payment');
        Livewire::test(SupplierReservations::class)->callAction('closeReservation', arguments: ['kind' => 'product', 'id' => $accounting->id])->assertStatus(404);
        $this->assertSame('waiting_customer', $accounting->fresh()->status);
    }

    private function fixture(): array
    {
        $user = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->actingAs($user);
        $supplier = Supplier::create(['code' => 'close-test', 'name' => 'Поставщик', 'is_active' => true]);
        $category = Category::create(['name' => 'Тест', 'slug' => 'close-test', 'parent_id' => 0]);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Товар', 'slug' => 'close-test', 'sku' => 'CLOSE-1', 'price' => 100]);
        $order = Order::create(['number' => 'ORD-CLOSE', 'status' => 'new', 'customer_name' => 'Тест', 'customer_phone' => '+375290000000',
            'delivery_type' => 'pickup', 'payment_type' => 'cash', 'payment_status' => 'pending', 'subtotal' => 100, 'total' => 100]);
        $mailbox = CrmMailbox::create(['email' => 'close@example.test', 'name' => 'Тест', 'username' => 'close@example.test', 'is_enabled' => true]);

        return [$user, $supplier, $order, $product, $mailbox];
    }

    private function thread($user, $supplier, $product, $mailbox, $requestId = null, $source = 'supplier_product_reserve'): CrmMailThread
    {
        $thread = CrmMailThread::create(['mailbox_id' => $mailbox->id, 'supplier_order_request_id' => $requestId,
            'product_id' => $product->id, 'supplier_id' => $supplier->id, 'assigned_user_id' => $user->id,
            'participant_email' => 'supplier@example.test', 'status' => 'waiting_customer', 'thread_key' => uniqid('reserve-'),
            'next_follow_up_at' => now()->addDay(), 'follow_up_note' => 'Контроль', 'manager_note' => 'Условия поставщика']);
        $thread->messages()->create(['mailbox_id' => $mailbox->id, 'from_email' => 'supplier@example.test', 'direction' => 'outgoing', 'metadata' => ['source' => $source]]);

        return $thread;
    }
}
