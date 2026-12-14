<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class BaniaStockOnlySyncTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private SupplierProduct $offer;

    private string $stockFile;

    private string $title = 'Парогенератор универсальный (чаша)';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $supplier = Supplier::query()->firstOrCreate(['code' => 'bania'], ['name' => 'BANIA', 'is_active' => true]);
        $category = Category::query()->firstOrCreate(['slug' => 'aksessuary-dlya-bani'], ['name' => 'Аксессуары для бани']);
        $this->product = Product::query()->create(['category_id' => $category->id, 'name' => $this->title,
            'slug' => 'bania-stock-test', 'sku' => 'PS-STOCK', 'price' => 117, 'is_active' => true, 'in_stock' => true, 'availability_status' => 'in_stock']);
        $this->offer = SupplierProduct::query()->create(['supplier_id' => $supplier->id, 'product_id' => $this->product->id,
            'supplier_article' => 'BAN-PG-1', 'supplier_article_normalized' => 'BANPG1', 'supplier_name' => $this->title,
            'price' => 96.63, 'price_byn' => 96.63, 'in_stock' => true, 'stock_quantity' => null, 'stock_status' => 'available_without_quantity',
            'match_status' => 'matched', 'match_confidence' => 'manual_price_list',
            'last_synced_at' => now()->subHours(2), 'last_stock_synced_at' => now()->subHours(2),
            'raw' => ['google_price_list' => ['name' => $this->title, 'article' => 'BAN-PG-1']]]);
        $this->stockFile = storage_path('app/bania-stock-only-test.xlsx');
    }

    protected function tearDown(): void
    {
        @unlink($this->stockFile);
        parent::tearDown();
    }

    private function stock(string $status, float $cost = 96.63): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([['Прайс-лист'], [], [], [], [],
            ['Номенклатура - ОТГРУЗКА С ОФИСА !', '', 'Артикул', 'Ед. изм.', 'Заказ офис', 'ОПТ с НДС', 'Наличие на складе'],
            [$this->title, '', 'BAN-PG-1', 'шт', '', $cost, $status]]);
        (new Xlsx($book))->save($this->stockFile);
        $book->disconnectWorksheets();
    }

    private function syncStock(array $extra = []): string
    {
        $code = Artisan::call('supplier:sync-bania-pricelist', ['--apply' => true, '--stock-only' => true,
            '--price-file' => $this->stockFile] + $extra);
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);

        return $output;
    }

    public function test_preorder_in_the_stock_file_reaches_the_card_and_reads_pod_zakaz(): void
    {
        $this->stock('Под заказ');
        $output = $this->syncStock();

        $this->assertStringContainsString('Stock-only run', $output);
        $offer = $this->offer->fresh();
        $this->assertFalse($offer->in_stock);
        $this->assertSame('preorder', $offer->stock_status);
        $product = $this->product->fresh();
        $this->assertSame(Product::AVAILABILITY_CHECK, $product->publicAvailabilityStatus());
        $this->assertSame('Под заказ', $product->publicAvailabilityLabel());
        $this->assertEquals(117, $product->price);
    }

    public function test_back_in_stock_shows_v_nalichii_again(): void
    {
        $this->stock('Под заказ');
        $this->syncStock();
        $this->stock('В наличии');
        $this->syncStock();

        $this->assertTrue($this->offer->fresh()->in_stock);
        $this->assertSame('В наличии', $this->product->fresh()->publicAvailabilityLabel());
    }

    public function test_stock_only_never_changes_the_retail_price_or_reads_the_retail_file(): void
    {
        $this->stock('В наличии', 100.5);
        $this->syncStock(['--retail-price-file' => storage_path('app/does-not-exist.xlsx')]);

        $this->assertEquals(100.5, $this->offer->fresh()->price_byn);
        $this->assertEquals(117, $this->product->fresh()->price);
    }

    public function test_if_changed_skips_the_same_rows_and_applies_new_ones(): void
    {
        $this->stock('В наличии');
        $this->syncStock(['--if-changed' => true]);
        $this->assertStringContainsString('metric.bania_sync.unchanged_file=1', $this->syncStock(['--if-changed' => true]));

        $this->stock('Под заказ');
        $this->assertStringNotContainsString('unchanged_file=1', $this->syncStock(['--if-changed' => true]));
        $this->assertSame('preorder', $this->offer->fresh()->stock_status);
    }

    public function test_same_rows_are_confirmed_again_after_six_hours(): void
    {
        $this->stock('В наличии');
        $this->syncStock(['--if-changed' => true]);
        $this->travel(7)->hours();
        $this->assertStringNotContainsString('unchanged_file=1', $this->syncStock(['--if-changed' => true]));
        $this->assertTrue($this->offer->fresh()->last_stock_synced_at->gte(now()->subMinute()));
    }

    public function test_cost_above_the_card_price_closes_presence_but_never_opens_it(): void
    {
        $this->stock('Под заказ', 500);
        $this->syncStock();
        $offer = $this->offer->fresh();
        $this->assertFalse($offer->in_stock);
        $this->assertSame('preorder', $offer->stock_status);
        $this->assertEquals(96.63, $offer->price_byn);

        $this->stock('В наличии', 500);
        $this->syncStock();
        $this->assertFalse($this->offer->fresh()->in_stock);
    }

    public function test_a_running_apply_makes_the_stock_run_step_aside(): void
    {
        $this->stock('Под заказ');
        $lock = Cache::lock('supplier:sync-bania-pricelist:apply', 60);
        $this->assertTrue($lock->get());
        try {
            $this->assertStringContainsString('metric.bania_sync.skipped_locked=1', $this->syncStock());
        } finally {
            $lock->release();
        }
        $this->assertTrue($this->offer->fresh()->in_stock);
    }

    public function test_other_suppliers_preorder_keeps_its_wording(): void
    {
        $other = Supplier::query()->create(['code' => 'tsk_nasosy', 'name' => 'ТСК', 'is_active' => true]);
        $this->offer->update(['supplier_id' => $other->id, 'in_stock' => false, 'stock_status' => 'preorder', 'last_stock_synced_at' => now()]);
        $this->product->update(['in_stock' => false, 'availability_status' => 'check']);

        $this->assertNotSame('Под заказ', $this->product->fresh()->publicAvailabilityLabel());
    }
}
