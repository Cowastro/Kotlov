<?php

namespace Tests\Feature;

use App\Models\OneCAgentTask;
use App\Models\OneCOrderProfile;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\CustomerOrderReturns;
use App\Services\Orders\CustomerReturnReceipt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CustomerReturnReceiptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_receipt_is_private_and_remains_unchanged_after_order_edits_and_payout(): void
    {
        [$order, $return, $manager] = $this->fixture();
        app(CustomerOrderReturns::class)->resolve($order, $return->id, 'received', $this->data(), $manager->id);
        $return->refresh();
        $pdf = app(CustomerReturnReceipt::class)->contents($order, $return);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame('received', $return->status);
        $this->assertSame('75.00', $return->receipt_refund_amount);
        $this->assertSame('193265863', $return->receipt_seller['unp']);
        $this->assertSame(hash('sha256', $pdf), $return->receipt_sha256);
        $this->assertArrayNotHasKey('receipt_path', $return->toArray());
        $order->update(['customer_name' => 'Изменено после приёма']);
        $order->forceFill(['evropochta_tracking_number' => 'BY999999999991'])->saveQuietly();
        $return->update(['tracking_number' => 'BY999999999992']);
        app(CustomerOrderReturns::class)->resolve($order, $return->id, 'refunded', [
            'refund_amount' => 75, 'refund_reference' => 'TEST-PAYOUT', 'refund_confirmed' => true,
        ], $manager->id);
        $this->assertSame($pdf, app(CustomerReturnReceipt::class)->contents($order, $return->fresh()));
        $this->actingAs($manager)->get(route('admin.orders.returns.receipt', [$order, $return]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertContent($pdf);
        Http::assertNothingSent();
    }

    public function test_customers_inactive_staff_and_wrong_order_cannot_download_receipt(): void
    {
        [$order, $return, $manager] = $this->fixture();
        app(CustomerReturnReceipt::class)->record($order, $return->id, $this->data(), $manager->id);
        $url = route('admin.orders.returns.receipt', [$order, $return]);
        $this->get($url)->assertRedirect();
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => false]))->get($url)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]))->get($url)->assertNotFound();
        [$other] = $this->fixture();
        $this->actingAs($manager)->get(route('admin.orders.returns.receipt', [$other, $return]))->assertNotFound();
    }

    public function test_repeat_receipt_does_not_overwrite_the_original_document(): void
    {
        [$order, $return, $manager] = $this->fixture();
        $receipts = app(CustomerReturnReceipt::class);
        $receipts->record($order, $return->id, $this->data(), $manager->id);
        $path = $return->fresh()->receipt_path;
        try {
            $receipts->record($order, $return->id, $this->data(), $manager->id, receive: false);
            $this->fail('Existing receipt must not be overwritten.');
        } catch (ValidationException) {
            $this->assertSame([$path], Storage::disk('local')->allFiles('order-return-documents'));
        }
    }

    public function test_missing_or_changed_document_blocks_recording_payout(): void
    {
        [$order, $return, $manager] = $this->fixture();
        app(CustomerReturnReceipt::class)->record($order, $return->id, $this->data(), $manager->id);
        Storage::disk('local')->put($return->fresh()->receipt_path, 'changed');
        $this->expectException(ValidationException::class);
        try {
            app(CustomerOrderReturns::class)->resolve($order, $return->id, 'refunded', [
                'refund_amount' => 75, 'refund_reference' => 'TEST-PAYOUT',
            ], $manager->id);
        } finally {
            $this->assertSame('received', $return->fresh()->status);
            $this->assertNull($return->fresh()->refund_reference);
        }
    }

    public function test_amount_different_from_the_receipt_blocks_recording_payout(): void
    {
        [$order, $return, $manager] = $this->fixture();
        app(CustomerReturnReceipt::class)->record($order, $return->id, $this->data(), $manager->id);
        $this->expectException(ValidationException::class);
        try {
            app(CustomerOrderReturns::class)->resolve($order, $return->id, 'refunded', [
                'refund_amount' => 70, 'refund_reference' => 'TEST-PAYOUT',
            ], $manager->id);
        } finally {
            $this->assertSame('received', $return->fresh()->status);
        }
    }

    public function test_legacy_received_return_requires_receipt_and_keeps_original_acceptance_date(): void
    {
        [$order, $return, $manager] = $this->fixture();
        $original = now()->subDays(3)->startOfSecond();
        $return->update(['status' => 'received', 'received_at' => $original, 'received_by' => $manager->id]);
        try {
            app(CustomerOrderReturns::class)->resolve($order, $return->id, 'refunded', [
                'refund_amount' => 75, 'refund_reference' => 'TEST-PAYOUT',
            ], $manager->id);
            $this->fail('Legacy return requires a receipt before payout.');
        } catch (ValidationException) {
            $this->assertSame('received', $return->fresh()->status);
        }
        app(CustomerReturnReceipt::class)->record($order, $return->id, $this->data(), $manager->id, receive: false);
        $this->assertTrue($return->fresh()->received_at->equalTo($original));
        $this->assertNotNull($return->fresh()->receipt_created_at);
    }

    public function test_storage_failure_leaves_return_ready_and_without_document(): void
    {
        [$order, $return, $manager] = $this->fixture();
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('put')->once()->andReturn(false);
        $disk->shouldReceive('delete')->once()->andReturn(true);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->expectException(ValidationException::class);
        try {
            app(CustomerReturnReceipt::class)->record($order, $return->id, $this->data(), $manager->id);
        } finally {
            $this->assertSame('ready', $return->fresh()->status);
            $this->assertNull($return->fresh()->receipt_path);
        }
    }

    public function test_incomplete_receipt_or_excess_amount_leaves_return_ready(): void
    {
        [$order, $return, $manager] = $this->fixture();
        foreach ([['receipt_confirmed' => false], ['receipt_notes' => '   '], ['receipt_refund_amount' => 80]] as $invalid) {
            try {
                app(CustomerReturnReceipt::class)->record($order, $return->id, array_replace($this->data(), $invalid), $manager->id);
                $this->fail('Invalid receipt must not be recorded.');
            } catch (ValidationException) {
                $this->assertSame('ready', $return->fresh()->status);
                $this->assertNull($return->receipt_path);
                $this->assertSame([], Storage::disk('local')->allFiles('order-return-documents'));
            }
        }
    }

    public function test_other_manager_cannot_record_receipt_even_with_a_stale_page(): void
    {
        [$order, $return] = $this->fixture();
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->expectException(AuthorizationException::class);
        try {
            app(CustomerReturnReceipt::class)->record($order, $return->id, $this->data(), $other->id);
        } finally {
            $this->assertSame('ready', $return->fresh()->status);
            $this->assertNull($return->receipt_path);
        }
    }

    public function test_successful_sale_task_determines_seller_even_if_current_profile_changed(): void
    {
        [$order, $return, $manager] = $this->fixture();
        OneCAgentTask::query()->create([
            'type' => 'onec_order', 'title' => 'Тестовая задача продажи', 'subject_type' => $order->getMorphClass(), 'subject_id' => $order->id,
            'status' => 'done', 'payload' => ['body' => ['Организация_Key' => '6e310ed3-97e4-11e9-b722-1c1b0d1de7c2']],
        ]);
        OneCOrderProfile::findOrFail($order->onec_profile_id)->update([
            'header' => ['Организация_Key' => 'c5322188-0f48-11e9-bad6-1c1b0d1de7c2'],
        ]);
        app(CustomerReturnReceipt::class)->record($order, $return->id, $this->data(), $manager->id);
        $return->refresh();
        $this->assertSame('193265863', $return->receipt_seller['unp']);
        $this->assertStringStartsWith('task:', $return->receipt_seller['source']);
        $before = $return->receipt_seller;
        OneCOrderProfile::findOrFail($order->onec_profile_id)->delete();
        $this->assertSame($before, $return->fresh()->receipt_seller);
    }

    public function test_sanbusinessgroup_sale_keeps_its_own_seller(): void
    {
        [$order, $return, $manager] = $this->fixture();
        OneCOrderProfile::findOrFail($order->onec_profile_id)->update([
            'header' => ['Организация_Key' => 'c5322188-0f48-11e9-bad6-1c1b0d1de7c2'],
        ]);
        app(CustomerReturnReceipt::class)->record($order, $return->id, $this->data(), $manager->id);
        $this->assertSame('191355768', $return->fresh()->receipt_seller['unp']);
    }

    public function test_unknown_seller_blocks_receipt_instead_of_substituting_common_requisites(): void
    {
        [$order, $return, $manager] = $this->fixture();
        OneCAgentTask::query()->create([
            'type' => 'onec_order', 'title' => 'Тестовая задача продажи', 'subject_type' => $order->getMorphClass(), 'subject_id' => $order->id,
            'status' => 'done', 'payload' => ['body' => ['Организация_Key' => '11111111-1111-1111-1111-111111111111']],
        ]);
        $this->expectException(ValidationException::class);
        try {
            app(CustomerReturnReceipt::class)->record($order, $return->id, $this->data(), $manager->id);
        } finally {
            $this->assertSame('ready', $return->fresh()->status);
            $this->assertNull($return->receipt_path);
            $this->assertSame([], Storage::disk('local')->allFiles('order-return-documents'));
        }
    }

    private function data(): array
    {
        return ['receipt_confirmed' => true, 'receipt_notes' => 'Полный комплект, без повреждений. Одна позиция по цене заказа.', 'receipt_refund_amount' => 75];
    }

    private function fixture(): array
    {
        $manager = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $order = Order::query()->create([
            'number' => 'TEST-RETURN-'.Str::random(8), 'status' => 'delivered',
            'customer_name' => 'Тестовый покупатель', 'customer_phone' => '+375290000000',
            'delivery_type' => 'evropochta', 'payment_type' => 'evropochta_cod', 'payment_status' => 'paid',
            'subtotal' => 75, 'total' => 75, 'delivery_price' => 0, 'manager_id' => $manager->id,
        ]);
        $profile = OneCOrderProfile::query()->create([
            'name' => 'Тестовая розница', 'document' => 'customer', 'customer_mode' => 'retail',
            'header' => ['Организация_Key' => '6e310ed3-97e4-11e9-b722-1c1b0d1de7c2'],
        ]);
        $order->forceFill(['onec_profile_id' => $profile->id, 'evropochta_tracking_number' => 'BY080000000001'])->saveQuietly();
        $return = $order->customerReturns()->create([
            'status' => 'ready', 'items' => [['id' => 1, 'name' => 'Тестовый датчик', 'quantity' => 1]],
            'reason' => 'Не подошёл', 'tracking_number' => 'BY'.str_pad((string) $order->id, 12, '0', STR_PAD_LEFT),
        ]);

        return [$order, $return, $manager];
    }
}
