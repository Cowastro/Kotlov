<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\PumpPerformanceCurve;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PumpReviewedCurvesTest extends TestCase
{
    use RefreshDatabase;

    private function catalogue(): array
    {
        $rows = json_decode(file_get_contents(database_path('data/pump-reviewed-curves-2026-12-14.json')), true);
        $category = Category::firstOrCreate(['slug' => 'tsirkulyatsionnyie'], ['name' => 'Циркуляционные', 'is_active' => true]);
        foreach ($rows as $row) {
            $brand = Brand::firstOrCreate(['name' => $row['brand']], ['slug' => strtolower($row['brand'])]);
            $product = new Product;
            $product->forceFill(['id' => $row['product_id'], 'sku' => $row['sku'], 'name' => $row['expected_product_name'], 'slug' => strtolower($row['sku']), 'brand_id' => $brand->id, 'category_id' => $category->id, 'price' => 100, 'is_active' => true, 'is_archived' => false, 'drawings' => [['label' => 'График', 'url' => '/img/products/grafik-'.$row['digitization']['manufacturer_article'].'-review.png']]])->save();
        }

        return $rows;
    }

    public function test_reviewed_exact_articles_import_idempotently_and_are_visible_in_inline_without_moving_categories(): void
    {
        $rows = $this->catalogue();
        $file = database_path('data/pump-reviewed-curves-2026-12-14.json');
        $this->artisan('pumps:import-curves', ['file' => $file])->assertSuccessful();
        $this->assertSame(0, PumpPerformanceCurve::count());
        foreach ([1, 2] as $attempt) {
            $this->artisan('pumps:import-curves', ['file' => $file, '--apply' => true])->assertSuccessful();
            $this->assertSame(3, PumpPerformanceCurve::count());
        }
        $response = $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62&run=1&hydraulic=all')->assertOk();
        $candidates = collect($response['candidates'])->keyBy('sku');
        $this->assertCount(3, $candidates);
        $this->assertSame('outside', $candidates['KOTLOV-004011']['status']);
        $this->assertNull($candidates['KOTLOV-004011']['head']);
        $this->assertSame(62.7, $candidates['KOTLOV-024598']['head']);
        $this->assertSame('100590581', $candidates['KOTLOV-026712']['source']['digitization']['manufacturer_article']);
        $this->assertSame('KOTLOV-004011', $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62&hydraulic=all&selected=16289-none')->assertOk()['selected']['sku']);
        foreach ($candidates as $candidate) {
            $this->assertStringContainsString('/tsirkulyatsionnyie/', $candidate['url']);
            $this->assertGreaterThan(0, $candidate['uncertainty']);
        }
        $this->assertSame(100.0, (float) Product::find($rows[0]['product_id'])->price);
        $this->assertCount(0, $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62&hz=60')->assertOk()['candidates']);
        $selected = $candidates['KOTLOV-026712']['id'];
        $this->get('/tools/pump-selector/report?selected='.$selected.'&q=18&h=62&hz=50')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_changed_execution_or_manufacturer_article_blocks_the_whole_import(): void
    {
        $rows = $this->catalogue();
        $file = database_path('data/pump-reviewed-curves-2026-12-14.json');
        $product = Product::find($rows[2]['product_id']);
        $name = $product->name;
        $product->update(['name' => $name.' OTHER']);
        $this->artisan('pumps:import-curves', ['file' => $file, '--apply' => true])->assertFailed();
        $this->assertSame(0, PumpPerformanceCurve::count());
        $product->update(['name' => $name, 'drawings' => [['url' => '/img/grafik-NEIGHBOR.png']]]);
        $this->artisan('pumps:import-curves', ['file' => $file, '--apply' => true])->assertFailed();
        $this->assertSame(0, PumpPerformanceCurve::count());
    }

    public function test_reviewed_curves_are_not_dropped_by_the_first_600_catalogue_rows(): void
    {
        $category = Category::firstOrCreate(['slug' => 'in-lain-nasosy'], ['name' => 'In-Line', 'is_active' => true]);
        $rows = [];
        for ($i = 1; $i <= 601; $i++) {
            $rows[] = ['id' => 100000 + $i, 'sku' => 'UNREVIEWED-'.$i, 'name' => 'Unreviewed '.$i, 'slug' => 'unreviewed-'.$i, 'category_id' => $category->id, 'is_active' => true, 'is_archived' => false, 'price' => 100];
        }
        Product::insert($rows);
        $this->catalogue();
        // Move only the test fixture's numeric identity past all unreviewed IDs.
        $product = Product::findOrFail(27978);
        $copy = $product->replicate();
        $copy->forceFill(['id' => 200000, 'sku' => 'AFTER-CAP', 'slug' => 'after-cap'])->save();
        $manifest = json_decode(file_get_contents(database_path('data/pump-reviewed-curves-2026-12-14.json')), true)[2];
        $curve = new PumpPerformanceCurve;
        $curve->forceFill(['product_id' => $copy->id, 'identity_hash' => PumpPerformanceCurve::identity($copy), 'brand' => $manifest['brand'], 'article' => $copy->sku, 'version' => $manifest['version'], 'frequency_hz' => 50, 'speed_rpm' => 3000, 'points' => $manifest['points'], 'source_url' => $manifest['source_url'], 'source_revision' => $manifest['source_revision'], 'source_page' => $manifest['source_page'], 'source_kind' => 'manufacturer', 'verified_at' => now(), 'pump_type' => 'monoblock'])->save();
        $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62')->assertOk()->assertViewHas('total', 1);
        $response = $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62&hydraulic=all')->assertOk();
        $this->assertFalse($response['limited']);
        $this->assertSame(602, $response['total']);
        $this->assertCount(60, $response['candidates']);
        $this->assertSame('AFTER-CAP', $response['selected']['sku']);
    }
}
