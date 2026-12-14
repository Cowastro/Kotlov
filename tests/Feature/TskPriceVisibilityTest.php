<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TskPriceVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $model = 'CP'): Product
    {
        $category = Category::firstOrCreate(['slug' => 'tsirkulyatsionnyie'], ['name' => 'Насосы', 'is_active' => true]);
        $brand = Brand::firstOrCreate(['name' => 'UNIPUMP'], ['slug' => 'unipump']);

        return Product::create(['sku' => 'TEST-'.$model, 'name' => 'UNIPUMP '.$model.' 32-80 180', 'slug' => 'test-'.strtolower($model),
            'brand_id' => $brand->id, 'category_id' => $category->id, 'price' => 100, 'currency' => 'BYN', 'is_active' => true,
            'requires_price_confirmation' => true]);
    }

    private function item(string $model = 'CP', float $retail = 250.19, float $cost = 192.22, int $stock = 5): array
    {
        return ['article' => $model === 'CP' ? '77870' : '44338', 'name' => 'UNIPUMP '.$model.' 32-80 180',
            'brand' => 'UNIPUMP', 'price' => $cost, 'retail_price' => $retail, 'stock' => $stock, 'available' => $stock > 0];
    }

    private function sync(array $items, bool $apply = true, array $metadata = []): void
    {
        config(['services.tsk_nasosy.export_min_priced_rows' => 1]);
        $path = tempnam(sys_get_temp_dir(), 'tsk-visible').'.json';
        file_put_contents($path, json_encode($metadata + ['generated_at' => now()->toIso8601String(), 'currency' => 'BYN',
            'count' => count($items), 'products' => $items], JSON_UNESCAPED_UNICODE));
        try {
            $this->artisan('supplier:sync-tsk-nasosy', ['--export-file' => $path, $apply ? '--apply' : '--dry-run' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }
    }

    public function test_all_matched_cards_get_fresh_retail_and_old_holds_are_released_without_touching_unmatched_cards(): void
    {
        $cp = $this->product();
        $upc = $this->product('UPC');
        $unmatched = $this->product('OTHER');
        $items = [$this->item(), $this->item('UPC', 363.23, 262.07)];
        $this->sync($items, false);
        $this->assertSame(100.0, (float) $cp->fresh()->price);
        $this->assertTrue($cp->fresh()->requires_price_confirmation);
        $this->sync($items);
        foreach ([$cp, $upc] as $product) {
            $product->refresh();
            $this->assertFalse($product->requires_price_confirmation);
            $this->assertSame(Product::AVAILABILITY_IN_STOCK, $product->publicAvailabilityStatus());
        }
        $this->assertSame(250.19, (float) $cp->fresh()->price);
        $this->assertSame(363.23, (float) $upc->fresh()->price);
        $this->assertTrue($unmatched->fresh()->requires_price_confirmation);
        $this->assertSame(100.0, (float) $unmatched->fresh()->price);
        $this->assertSame(2, ActivityLog::where('action', 'tsk_export_price_hold_released')->count());
        $this->sync($items);
        $this->assertSame(2, ActivityLog::where('action', 'tsk_export_price_hold_released')->count());
        $this->sync([$this->item(retail: 270.33, cost: 200, stock: 3), $items[1]]);
        $this->assertSame(270.33, (float) $cp->fresh()->price);
        $this->assertSame(3, (int) $cp->fresh()->stock_qty);
    }

    public function test_unsafe_retail_keeps_checkout_on_hold_and_safe_later_export_recovers_it(): void
    {
        $product = $this->product();
        $product->update(['requires_price_confirmation' => false]);
        $this->sync([$this->item(retail: 200, cost: 195)]);
        $this->assertTrue($product->fresh()->requires_price_confirmation);
        $this->assertFalse($product->fresh()->canBePurchased());
        $this->assertSame(1, ActivityLog::where('action', 'tsk_export_price_hold_applied')->count());
        $this->sync([$this->item()]);
        $this->assertFalse($product->fresh()->requires_price_confirmation);
    }

    public function test_missing_retail_and_manual_stock_do_not_clear_a_hold(): void
    {
        $product = $this->product();
        $this->sync([$this->item(retail: 0)]);
        $this->assertTrue($product->fresh()->requires_price_confirmation);
        $this->assertSame(100.0, (float) $product->fresh()->price);
        $product->update(['manual_stock_management' => true]);
        $this->sync([$this->item()]);
        $this->assertTrue($product->fresh()->requires_price_confirmation);
    }

    public function test_preorder_retail_is_also_updated_without_inventing_positive_stock(): void
    {
        $product = $this->product();
        $item = $this->item(stock: 0);
        $item['lead_time'] = '1-2 нед.';
        $this->sync([$item]);
        $this->assertFalse($product->fresh()->requires_price_confirmation);
        $this->assertSame(250.19, (float) $product->fresh()->price);
        $this->assertNotSame(Product::AVAILABILITY_IN_STOCK, $product->fresh()->publicAvailabilityStatus());
    }
}
