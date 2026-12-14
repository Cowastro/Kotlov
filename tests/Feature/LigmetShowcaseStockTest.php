<?php

namespace Tests\Feature;

use App\Console\Commands\CreateKaminovSiteCardsCommand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

class LigmetShowcaseStockTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $ligmet;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ligmet = Supplier::query()->firstOrCreate(['code' => 'ligmet'], ['name' => 'Лигмет', 'is_active' => true]);
        $this->category = Category::query()->firstOrCreate(['slug' => 'pechki'], ['name' => 'Печи']);
    }

    private function card(string $slug, bool $inStock = true): Product
    {
        return Product::query()->create(['category_id' => $this->category->id, 'name' => $slug, 'slug' => $slug, 'sku' => 'T-'.$slug,
            'price' => 1125, 'is_active' => true, 'in_stock' => $inStock, 'availability_status' => $inStock ? 'in_stock' : 'check']);
    }

    private function showcaseRow(Product $product, string $article): SupplierProduct
    {
        return SupplierProduct::query()->create(['supplier_id' => $this->ligmet->id, 'product_id' => $product->id,
            'supplier_article' => $article, 'supplier_article_normalized' => $article, 'supplier_name' => $product->name,
            'in_stock' => true, 'stock_status' => 'in_stock', 'stock_text' => 'В наличии (100kaminov.by)', 'delivery_days' => 0,
            'match_status' => 'matched', 'last_stock_synced_at' => now()->subDays(14), 'last_synced_at' => now()->subDays(14)]);
    }

    private function migrate(): void
    {
        $migration = require database_path('migrations/2026_12_14_120000_reset_ligmet_showcase_stock.php');
        $migration->up();
    }

    public function test_showcase_rows_missing_from_the_price_list_become_utochnyaite(): void
    {
        $card = $this->card('lokomotiv-200');
        $row = $this->showcaseRow($card, 'ПО.29.000.00');
        $observed = $row->last_stock_synced_at;

        $this->migrate();

        $row->refresh();
        $this->assertFalse($row->in_stock);
        $this->assertSame('unknown', $row->stock_status);
        $this->assertSame(CreateKaminovSiteCardsCommand::SHOWCASE_STOCK_TEXT, $row->stock_text);
        $this->assertNull($row->delivery_days);
        $this->assertTrue($row->last_stock_synced_at->equalTo($observed));
        $this->assertSame($card->id, $row->product_id);
        $card->refresh();
        $this->assertFalse($card->in_stock);
        $this->assertSame(Product::AVAILABILITY_CHECK, $card->availability_status);
        $this->assertEquals(1125, $card->price);
    }

    public function test_rows_in_the_price_list_with_a_cost_or_another_channel_are_kept(): void
    {
        $varvara = $this->showcaseRow($this->card('varvara-bannik'), 'ВББН12');
        $priced = $this->showcaseRow($this->card('priced'), 'X-1');
        $priced->update(['price_byn' => 900]);
        $shared = $this->card('shared');
        $this->showcaseRow($shared, 'X-2');
        $other = Supplier::query()->firstOrCreate(['code' => 'bania'], ['name' => 'BANIA', 'is_active' => true]);
        SupplierProduct::query()->create(['supplier_id' => $other->id, 'product_id' => $shared->id, 'supplier_article' => 'B-1',
            'supplier_article_normalized' => 'B-1', 'in_stock' => true, 'stock_status' => 'available_without_quantity', 'match_status' => 'matched']);

        $this->migrate();

        $this->assertTrue($varvara->fresh()->in_stock);
        $this->assertTrue($priced->fresh()->in_stock);
        $this->assertTrue($shared->fresh()->in_stock);
    }

    public function test_manual_stock_is_not_touched(): void
    {
        $card = $this->card('manual');
        $card->update(['manual_stock_management' => true]);
        $this->showcaseRow($card, 'X-3');

        $this->migrate();

        $this->assertTrue($card->fresh()->in_stock);
    }

    public function test_a_new_showcase_row_never_claims_stock(): void
    {
        $card = $this->card('new-from-showcase', false);
        $method = new ReflectionMethod(CreateKaminovSiteCardsCommand::class, 'upsertOffer');
        $method->setAccessible(true);
        $method->invoke(new CreateKaminovSiteCardsCommand, ['sku' => 'pk187', 'deal_id' => '1', 'name' => 'Печь-камин Бавария 12',
            'url' => '/p1-bavariya.html', 'price' => 3282.0, 'in_stock' => true], $card->id, $this->ligmet->id, 'site_catalog');

        $row = DB::table('supplier_products')->where('supplier_article', 'PK187')->first();
        $this->assertSame(0, (int) $row->in_stock);
        $this->assertSame('unknown', $row->stock_status);
        $this->assertSame(CreateKaminovSiteCardsCommand::SHOWCASE_STOCK_TEXT, $row->stock_text);
        $this->assertTrue(json_decode($row->raw, true)['showcase_in_stock']);
    }
}
