<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSync;
use App\Models\User;
use App\Services\Orders\OrderItemAvailabilityChecker;
use App\Services\Orders\OrderItemAvailabilityDisplay;
use App\Services\Suppliers\ChistyBeregPriceList;
use App\Services\Suppliers\SupplierPriceFileStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Order 312 pattern: checked 08.12 (150 / 39 / 2), supplier file 09.12 gives 132 / no row / 1. */
class OrderSupplierStockFreshnessTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Bus::fake();
        Storage::fake('local');
        $this->supplier = Supplier::query()->firstOrCreate(['code' => 'chisty_bereg'], ['name' => 'Чистый берег']);
        $this->supplier->update(['is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Order, 1: list<OrderItem>, 2: list<SupplierProduct>} */
    private function order312(): array
    {
        Carbon::setTestNow('2026-12-08 08:00:00'); // 11:00 Minsk
        $category = Category::create(['name' => 'Freshness', 'slug' => 'freshness-fixture']);
        $order = Order::create(['number' => 'ORD-FRESHNESS', 'customer_name' => 'Fixture', 'customer_phone' => '123', 'status' => 'checking', 'subtotal' => 30, 'total' => 30]);
        $items = $offers = [];
        foreach (['10000001' => 150, '10000002' => 39, '10000003' => 2] as $article => $stock) {
            $product = Product::create(['name' => 'Fixture '.$article, 'sku' => 'FR-'.$article, 'slug' => 'fr-'.$article, 'category_id' => $category->id, 'price' => 10]);
            $offers[] = SupplierProduct::create(['supplier_id' => $this->supplier->id, 'product_id' => $product->id, 'supplier_article' => $article, 'price_byn' => 8, 'currency' => 'BYN',
                'stock_quantity' => $stock, 'in_stock' => true, 'stock_status' => 'in_stock', 'match_status' => 'matched',
                'last_stock_synced_at' => '2026-12-08 06:00:00', 'last_synced_at' => '2026-12-08 06:00:00', 'raw' => ['unit' => 'шт']]);
            $items[] = OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'supplier_product_id' => end($offers)->id, 'product_name' => $product->name, 'product_sku' => $product->sku, 'price' => 10, 'quantity' => 1, 'total' => 10]);
        }
        foreach ($items as $item) {
            app(OrderItemAvailabilityChecker::class)->check($item); // the manager's «Проверить наличие» on 08.12
        }

        return [$order, array_map(fn ($i) => $i->fresh(), $items), $offers];
    }

    /** What the existing 09:00 sync writes for 09.12: 132, the row is gone from the file, 1. */
    private function apply0912(array $offers): void
    {
        $at = '2026-12-09 06:00:00';
        $offers[0]->forceFill(['stock_quantity' => 132, 'last_stock_synced_at' => $at])->save();
        $offers[1]->forceFill(['in_stock' => false, 'stock_quantity' => 0, 'stock_status' => 'out_of_stock', 'stock_text' => 'Нет в файле поставщика', 'last_stock_synced_at' => $at])->save();
        $offers[2]->forceFill(['stock_quantity' => 1, 'last_stock_synced_at' => $at])->save();
        SupplierSync::query()->updateOrCreate(['key' => 'chisty_bereg_price'], ['supplier_id' => $this->supplier->id, 'name' => 'Чистый берег', 'code' => 'chisty_bereg', 'title' => 'Чистый берег', 'command' => 'supplier:sync-chisty-bereg', 'is_active' => true, 'last_run_at' => $at, 'last_status' => 'updated']);
    }

    private function acceptFile(string $atUtc): void
    {
        Storage::disk('local')->put(ChistyBeregPriceList::FILE, 'fixture');
        touch(ChistyBeregPriceList::storedPath(), Carbon::parse($atUtc)->getTimestamp());
    }

    private function orderRows(array $items): array
    {
        return array_map(fn (OrderItem $i) => $i->fresh()->getAttributes(), $items);
    }

    public function test_applied_supplier_stock_newer_than_the_saved_check_is_what_the_order_shows(): void
    {
        [$order, $items, $offers] = $this->order312();
        $display = app(OrderItemAvailabilityDisplay::class);
        $this->assertSame(['150 шт.', '39 шт.', '2 шт.'], array_map(fn ($i) => $display->label($i), $items));

        $this->apply0912($offers);
        Carbon::setTestNow('2026-12-09 07:00:00'); // 10:00 Minsk, page refreshed
        $before = $this->orderRows($items);
        $items = array_map(fn ($i) => $i->fresh(), $items);

        $this->assertSame(['132 шт.', 'Нет строки в последнем файле поставщика · уточнить', '1 шт.'], array_map(fn ($i) => $display->label($i), $items));
        // A row gone from the file is not an explicit 0 and not «нет в наличии».
        $this->assertNull($items[1]->currentAvailabilityForDisplay()['is_available']);
        $this->assertNull($items[1]->currentAvailabilityForDisplay()['stock_quantity']);
        $this->assertSame(132.0, $items[0]->currentAvailabilityForDisplay()['stock_quantity']);
        $this->assertStringContainsString('Данные склада: 09.12.2026 09:00', $display->details($items[0]));
        $this->assertStringContainsString('новее последней проверки наличия', $display->details($items[0]));

        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin)->get(OrderResource::getUrl('view', ['record' => $order], panel: 'admin'))->assertOk()
            ->assertSeeText('132 шт.')->assertSeeText('Нет строки в последнем файле поставщика')->assertDontSeeText('150 шт.');
        // Display only: the order, its saved check and the offers are not written.
        $this->assertSame($before, $this->orderRows($items));
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_accepted_but_not_applied_file_is_shown_as_pending_not_as_new_stock(): void
    {
        [$order, $items, $offers] = $this->order312();
        SupplierSync::query()->updateOrCreate(['key' => 'chisty_bereg_price'], ['supplier_id' => $this->supplier->id, 'name' => 'Чистый берег', 'code' => 'chisty_bereg', 'title' => 'Чистый берег', 'command' => 'supplier:sync-chisty-bereg', 'is_active' => true, 'last_run_at' => '2026-12-08 06:00:00', 'last_status' => 'updated']);
        Carbon::setTestNow('2026-12-09 07:30:00'); // 10:30 Minsk: after the 09:00 run
        $this->acceptFile('2026-12-09 07:10:00'); // uploaded 10:10 Minsk
        $before = $this->orderRows($items);
        $display = app(OrderItemAvailabilityDisplay::class);
        $item = $items[0]->fresh();

        $this->assertSame('150 шт.', $display->label($item));
        $this->assertStringContainsString('Данные склада: 08.12.2026 09:00', $display->details($item));
        $this->assertStringContainsString('Принят новый файл поставщика 09.12.2026 10:10, остатки из него ещё не применены · применение 10.12.2026 09:00', $display->details($item));

        $status = app(SupplierPriceFileStatus::class)->forSupplier($this->supplier);
        $this->assertTrue($status['pending']);
        $this->assertSame('Файл принят 09.12.2026 10:10, остатки ещё не применены (применено 08.12.2026 09:00). Применение по расписанию: 10.12.2026 09:00.', app(SupplierPriceFileStatus::class)->describe($status));
        $this->assertSame($before, $this->orderRows($items));
    }

    public function test_file_accepted_before_nine_is_applied_today_and_then_no_longer_pending(): void
    {
        [$order, $items, $offers] = $this->order312();
        Carbon::setTestNow('2026-12-09 04:00:00'); // 07:00 Minsk
        $this->acceptFile('2026-12-09 03:50:00');
        $status = app(SupplierPriceFileStatus::class)->forSupplier($this->supplier);
        $this->assertTrue($status['pending']);
        $this->assertSame('2026-12-09 09:00', $status['next_apply_at']->format('Y-m-d H:i'));

        $this->apply0912($offers);
        Carbon::setTestNow('2026-12-09 07:00:00');
        $status = app(SupplierPriceFileStatus::class)->forSupplier($this->supplier);
        $this->assertFalse($status['pending']);
        $this->assertNull(app(SupplierPriceFileStatus::class)->orderNote($this->supplier->id, '2026-12-09T06:00:00+00:00'));
    }

    public function test_saved_check_is_kept_when_it_is_newer_or_names_another_supplier(): void
    {
        [$order, $items, $offers] = $this->order312();
        $display = app(OrderItemAvailabilityDisplay::class);
        // Offer not updated after the check: the check stays.
        Carbon::setTestNow('2026-12-09 07:00:00');
        $this->assertSame('150 шт.', $display->label($items[0]->fresh()));

        // The manager's check names another supplier: newer data of this supplier does not replace it.
        $other = Supplier::create(['code' => 'freshness-other', 'name' => 'Other', 'is_active' => true]);
        $check = array_replace($items[0]->current_availability, ['supplier_id' => $other->id, 'stock_label' => 'Проверено у другого поставщика']);
        $items[0]->forceFill(['current_availability' => $check])->saveQuietly();
        $this->apply0912($offers);
        $this->assertSame('Проверено у другого поставщика', $display->label($items[0]->fresh()));
    }
}
