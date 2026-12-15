<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LinkSupplierOffersCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_reviewed_pairs_are_linked_with_the_retail_price_and_bad_pairs_are_skipped(): void
    {
        $now = now();
        $category = DB::table('categories')->insertGetId(['name' => 'Котлы', 'slug' => 'kotly-lo', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $card = fn (string $slug, bool $archived = false) => DB::table('products')->insertGetId([
            'category_id' => $category, 'name' => $slug, 'slug' => $slug, 'sku' => strtoupper($slug), 'price' => 1000, 'currency' => 'BYN',
            'is_active' => true, 'is_archived' => $archived, 'in_stock' => false, 'availability_status' => 'check',
            'requires_price_confirmation' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $live = $card('haier-greenline-120-ti-lo');
        $archived = $card('old-card-lo', true);
        $supplier = Supplier::query()->create(['code' => 'termteplo_lo', 'name' => 'ТТС', 'is_active' => true]);
        $offer = fn (string $article) => SupplierProduct::query()->create([
            'supplier_id' => $supplier->id, 'supplier_article' => $article, 'supplier_name' => 'GreenLine 1.20 Ti', 'price_byn' => 1890,
            'in_stock' => true, 'stock_status' => 'in_stock', 'stock_quantity' => 3, 'match_status' => 'unmatched', 'raw' => ['retail' => 2299],
            'last_stock_synced_at' => now(), 'last_synced_at' => now(),
        ]);
        $good = $offer('GL120');
        $other = $offer('GL999');

        Artisan::call('catalog:link-offers', ['--pair' => ["{$good->id}:{$live}", "{$other->id}:{$archived}", 'x'], '--apply' => true]);
        $output = Artisan::output();

        $this->assertStringContainsString("audit.link_offers.pair={$good->id}:{$live}:termteplo_lo:2299:1", $output);
        $this->assertStringContainsString("audit.link_offers.skip={$other->id}:{$archived}:card_not_live", $output);
        $this->assertStringContainsString('metric.link_offers.linked=1', $output);
        $this->assertSame($live, (int) $good->fresh()->product_id);
        $this->assertSame('manual_price_list', $good->fresh()->match_confidence);
        $this->assertNull($other->fresh()->product_id);
        $product = Product::query()->find($live);
        $this->assertSame([2299.0, false], [(float) $product->price, (bool) $product->requires_price_confirmation]);
        foreach (explode("\n", trim($output)) as $line) {
            $this->assertMatchesRegularExpression('/^(metric\.link_offers\.[a-z_]+=[a-z0-9_]+|audit\.link_offers\.(pair=[0-9]+:[0-9]+:[a-z0-9_]+:[0-9]+:[01]|skip=[0-9]+:[0-9]+:[a-z_]+))$/', trim($line));
        }
    }
}
