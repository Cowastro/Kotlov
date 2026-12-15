<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditOfferCandidatesCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_unique_brand_and_model_pairs_are_proposed_and_nothing_is_written(): void
    {
        $now = now();
        $brand = DB::table('brands')->insertGetId(['name' => 'Ferrolix', 'slug' => 'ferrolix-oc', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $category = DB::table('categories')->insertGetId(['name' => 'Котлы', 'slug' => 'kotly-oc', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $card = fn (string $name, string $slug) => DB::table('products')->insertGetId([
            'category_id' => $category, 'brand_id' => $brand, 'name' => $name, 'slug' => $slug, 'sku' => strtoupper($slug),
            'price' => 1000, 'currency' => 'BYN', 'is_active' => true, 'is_archived' => false, 'in_stock' => false,
            'availability_status' => 'check', 'requires_price_confirmation' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $single = $card('Газовый котел Ferrolix Divatop 24 F', 'ferrolix-divatop-24-f');
        $card('Газовый котел Ferrolix Bluehelix 32', 'ferrolix-bluehelix-32');
        $supplier = Supplier::query()->create(['code' => 'maitek_oc', 'name' => 'Майтек', 'is_active' => true]);
        $offer = fn (string $article, string $name) => SupplierProduct::query()->create([
            'supplier_id' => $supplier->id, 'supplier_article' => $article, 'supplier_name' => $name, 'price_byn' => 900,
            'in_stock' => true, 'stock_status' => 'in_stock', 'match_status' => 'unmatched',
        ]);
        $hit = $offer('A1', 'Котел газовый FERROLIX DIVATOP 24 F (NG)');
        $offer('A2', 'Ferrolix Bluehelix 32 белый');
        $offer('A3', 'Ferrolix Bluehelix 32 серый');
        $offer('A4', 'Котел без бренда 24');

        Artisan::call('catalog:audit-offer-candidates', ['--supplier' => 'maitek_oc']);
        $output = Artisan::output();

        $this->assertStringContainsString("audit.offer_candidate=maitek_oc:{$hit->id}:{$single}:ferrolix-divatop-24-f:", $output);
        $this->assertStringContainsString('metric.offer_candidates.candidates=1', $output);
        $this->assertStringContainsString('metric.offer_candidates.ambiguous=1', $output);
        $this->assertSame(0, SupplierProduct::query()->whereNotNull('product_id')->where('supplier_id', $supplier->id)->count());
        foreach (explode("\n", trim($output)) as $line) {
            $this->assertMatchesRegularExpression('/^(metric\.offer_candidates\.[a-z0-9_]+=[0-9]+|audit\.offer_candidate=[a-z0-9_]+:[0-9]+:[0-9]+:[a-z0-9._-]+:[a-z0-9-]+:[0-9]+)$/', trim($line));
        }
    }
}
