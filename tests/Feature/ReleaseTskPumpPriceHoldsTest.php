<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReleaseTskPumpPriceHoldsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $category = Category::firstOrCreate(['slug' => 'tsirkulyatsionnyie'], ['name' => 'Насосы', 'is_active' => true]);
        $product = Product::create(['sku' => 'TEST-CP', 'name' => 'UNIPUMP CP 32-80 180', 'slug' => 'test-cp',
            'category_id' => $category->id, 'price' => 250.19, 'currency' => 'BYN', 'is_active' => true,
            'requires_price_confirmation' => true, 'in_stock' => true, 'stock_qty' => 5]);
        $supplier = Supplier::create(['name' => 'ТСК Насосы', 'code' => 'tsk_nasosy', 'currency' => 'BYN', 'is_active' => true]);
        $offer = SupplierProduct::create(['product_id' => $product->id, 'supplier_id' => $supplier->id,
            'supplier_article' => '77870', 'match_status' => 'matched', 'match_confidence' => 'exact_supplier_article',
            'price_byn' => 192.22, 'price' => 192.22, 'currency' => 'BYN', 'in_stock' => true,
            'stock_status' => 'in_stock', 'stock_quantity' => 5, 'last_synced_at' => now(), 'last_stock_synced_at' => now(),
            'raw' => ['article' => '77870', 'source' => 'tsk_export', 'retail' => 250.19]]);

        return [$product, $offer];
    }

    public function test_explicit_repair_is_dry_by_default_and_releases_only_confirmed_hold_without_changing_prices(): void
    {
        [$product, $offer] = $this->fixture();
        $this->artisan('pumps:release-tsk-price-holds', ['products' => [$product->id]])
            ->expectsOutputToContain('metric.tsk_price_release.eligible=1')->assertSuccessful();
        $this->assertTrue($product->fresh()->requires_price_confirmation);
        $this->assertSame(0, ActivityLog::where('action', 'tsk_export_price_hold_released')->count());
        for ($i = 0; $i < 2; $i++) {
            $this->artisan('pumps:release-tsk-price-holds', ['products' => [$product->id], '--apply' => true])->assertSuccessful();
        }
        $product->refresh();
        $this->assertFalse($product->requires_price_confirmation);
        $this->assertSame(250.19, (float) $product->price);
        $this->assertSame(192.22, (float) $offer->fresh()->price_byn);
        $this->assertSame(Product::AVAILABILITY_IN_STOCK, $product->publicAvailabilityStatus());
        $this->assertSame(1, ActivityLog::where('action', 'tsk_export_price_hold_released')->count());
    }

    public function test_stale_evidence_wrong_retail_and_unsafe_margin_never_release_a_hold(): void
    {
        [$product, $offer] = $this->fixture();
        $original = $offer->getAttributes();
        $changes = [
            ['last_stock_synced_at' => now()->subDays(2)],
            ['last_synced_at' => now()->subDays(2)],
            ['raw' => ['article' => '77870', 'source' => 'tsk_export', 'retail' => 192.22]],
            ['raw' => ['article' => 'OTHER', 'source' => 'tsk_export', 'retail' => 250.19]],
            ['raw' => ['article' => '77870', 'source' => 'sheet', 'retail' => 250.19]],
            ['price_byn' => 249], ['stock_quantity' => 0], ['match_status' => 'unmatched'],
        ];
        foreach ($changes as $change) {
            $offer->setRawAttributes($original)->save();
            $offer->update($change);
            $this->artisan('pumps:release-tsk-price-holds', ['products' => [$product->id], '--apply' => true])
                ->expectsOutputToContain('metric.tsk_price_release.released=0')->assertSuccessful();
            $this->assertTrue($product->fresh()->requires_price_confirmation);
        }
    }

    public function test_manual_stock_and_unrequested_products_are_preserved(): void
    {
        [$product] = $this->fixture();
        $other = $product->replicate();
        $other->sku = 'OTHER';
        $other->slug = 'other';
        $other->save();
        $product->update(['manual_stock_management' => true]);
        $this->artisan('pumps:release-tsk-price-holds', ['products' => [$product->id], '--apply' => true])->assertSuccessful();
        $this->assertTrue($product->fresh()->requires_price_confirmation);
        $this->assertTrue($other->fresh()->requires_price_confirmation);
        $this->artisan('pumps:release-tsk-price-holds', ['products' => ['invalid'], '--apply' => true])->assertFailed();
    }
}
