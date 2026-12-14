<?php

namespace Tests\Feature;

use App\Models\Attribute;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\PumpCatalogGraph;
use App\Models\PumpPerformanceCurve;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PumpSelectorCompactTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    private function product(string $sku, array $specs = []): Product
    {
        $category = Category::firstOrCreate(['slug' => 'tsirkulyatsionnyie'], ['name' => 'Циркуляционные', 'is_active' => true]);
        $brand = Brand::firstOrCreate(['slug' => 'synthetic-compact'], ['name' => 'SYNTHETIC COMPACT']);

        return Product::create(['name' => 'Synthetic '.$sku, 'sku' => $sku, 'slug' => strtolower($sku), 'category_id' => $category->id, 'brand_id' => $brand->id,
            'price' => 100, 'is_active' => true, 'is_archived' => false, 'specs' => $specs]);
    }

    private function graph(Product $product, array $heads): PumpCatalogGraph
    {
        $url = '/img/pump-compact-tests/'.uniqid('synthetic-').'.png';
        $file = public_path(ltrim($url, '/'));
        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, 'Synthetic graph fixture, not a manufacturer chart.');
        $this->files[] = $file;
        $product->update(['drawings' => [['label' => 'График Q–H', 'url' => $url]]]);
        $lines = [];
        foreach ($heads as $i => $head) {
            $lines[] = ['label' => 'Скорость '.($i + 1), 'color' => ['green', 'purple', 'brown'][$i], 'points' => [[0, $head + 2], [6, $head], [10, 0]], 'head_uncertainty_m' => .01, 'flow_uncertainty_m3h' => .01, 'pixel_domain' => [100, 800]];
        }

        return PumpCatalogGraph::create(['product_id' => $product->id, 'sku' => $product->sku, 'brand' => $product->brand->name,
            'identity_hash' => PumpPerformanceCurve::identity($product), 'pump_type' => 'circulation', 'source_url' => $url, 'source_sha256' => hash_file('sha256', $file),
            'source_bytes' => filesize($file), 'source_mtime' => filemtime($file), 'status' => 'ready', 'frequency_hz' => null, 'speed_rpm' => null,
            'lines' => $lines, 'calibration' => ['fixture' => 'synthetic'], 'installation' => [], 'imported_at' => now()]);
    }

    public function test_close_catalogue_curve_ranks_before_verified_but_massively_oversized_pump(): void
    {
        $high = $this->product('HIGH-HEAD');
        PumpPerformanceCurve::create(['product_id' => $high->id, 'identity_hash' => PumpPerformanceCurve::identity($high), 'brand' => $high->brand->name, 'article' => $high->sku,
            'pump_type' => 'circulation', 'version' => 'synthetic high head', 'frequency_hz' => 50, 'speed_rpm' => 2900, 'source_kind' => 'manufacturer',
            'source_url' => 'https://example.test/synthetic-only.pdf', 'source_revision' => 'test-only', 'source_page' => '1', 'verified_at' => now(), 'points' => [[0, 65], [6, 63], [10, 60]]]);
        $close = $this->product('CLOSE-POINT');
        $this->graph($close, [3.3]);
        $response = $this->get('/tools/pump-selector?tip=circulation&q=6&h=3')->assertOk();
        $this->assertSame($close->id, $response['candidates'][0]['product_id']);
        $this->assertSame(.3, $response['candidates'][0]['margin']);
        $this->assertSame('unknown', $response['candidates'][0]['status']);
        $this->assertTrue($response['candidates'][1]['excess']);
        $response = $this->get('/tools/pump-selector?tip=circulation&q=6&h=3&reserve_max=1')->assertOk();
        $this->assertCount(1, $response['candidates']);
    }

    public function test_three_speeds_have_one_card_but_all_exact_variants_and_reports_remain_selectable(): void
    {
        $product = $this->product('THREE-SPEEDS');
        $graph = $this->graph($product, [2, 3.3, 5]);
        $response = $this->get('/tools/pump-selector?tip=circulation&q=6&h=3&hydraulic=passes')->assertOk();
        $this->assertSame(1, $response['total']);
        $this->assertCount(1, $response['candidates']);
        $this->assertCount(3, $response['selected']['variants']);
        $this->assertSame($product->id.'-g'.$graph->id.'-1', $response['selected']['id']);
        $id = $product->id.'-g'.$graph->id.'-0';
        $selected = $this->get('/tools/pump-selector?tip=circulation&q=6&h=3&hydraulic=passes&selected='.$id)->assertOk()['selected'];
        $this->assertSame($id, $selected['id']);
        $this->assertSame(2.0, $selected['head']);
        $this->assertSame('insufficient', $selected['status']);
        $this->get('/tools/pump-selector/report?selected='.$id.'&q=6&h=3&hz=50')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_visible_technical_filters_use_real_specs_and_attributes_and_exclude_unknown_values(): void
    {
        $product = $this->product('WITH-SPECS', [
            ['key' => 'Назначение', 'value' => 'Отопление'], ['key' => 'Исполнение', 'value' => 'Мокрый ротор'],
            ['key' => 'Монтажная длина', 'value' => '180', 'unit' => 'мм'], ['key' => 'Диаметр патрубка DN', 'value' => '25', 'unit' => 'мм'],
            ['key' => 'Материал корпуса', 'value' => 'Чугун'], ['key' => 'Регулировка скорости', 'value' => '3 скорости'],
            ['key' => 'Потребляемая мощность', 'value' => '40', 'unit' => 'Вт'], ['key' => 'Тип присоединения', 'value' => 'Резьбовое'],
        ]);
        $this->graph($product, [3.3]);
        $unknown = $this->product('UNKNOWN-SPECS');
        $this->graph($unknown, [3.2]);
        $attribute = Attribute::create(['name' => 'Материал корпуса', 'type' => 'value', 'category_id' => $product->category_id]);
        ProductAttributeValue::create(['product_id' => $unknown->id, 'attribute_id' => $attribute->id, 'value' => 'Нержавеющая сталь']);
        $url = '/tools/pump-selector?'.http_build_query(['tip' => 'circulation', 'q' => 6, 'h' => 3, 'purpose' => 'отопление', 'execution' => 'мокрый ротор', 'length' => 180, 'dn' => 25,
            'material' => 'чугун', 'control' => '3 скорости', 'connection' => 'threaded', 'power_min' => .03, 'power_max' => .05]);
        $response = $this->get($url)->assertOk();
        $this->assertCount(1, $response['candidates']);
        $this->assertSame($product->id, $response['selected']['product_id']);
        $this->assertArrayHasKey('нержавеющая сталь', $response['facets']['material']);
        $this->assertSame(.04, $response['selected']['installation']['power_kw']);
        $this->assertSame('25', $response['selected']['filter_values']['dn']);
        $this->get('/tools/pump-selector?tip=circulation&q=6&h=3&length=999')->assertOk()->assertViewHas('total', 0);
    }

    public function test_exact_inline_type_is_not_mixed_into_legacy_circulation_category(): void
    {
        $product = $this->product('INLINE-IN-LEGACY-CATEGORY');
        $graph = $this->graph($product, [63]);
        $graph->update(['pump_type' => 'monoblock']);
        $this->get('/tools/pump-selector?tip=circulation&q=6&h=3')->assertOk()->assertViewHas('total', 0);
        $this->get('/tools/pump-selector?tip=monoblock&q=6&h=3')->assertOk()->assertViewHas('total', 1);
    }

    public function test_imp_visibility_toggle_does_not_break_explicit_brand_or_saved_variant_links(): void
    {
        $product = $this->product('SYNTHETIC-IMP');
        $product->brand->update(['name' => 'IMP PUMPS']);
        $graph = $this->graph($product, [3.3]);
        $this->get('/tools/pump-selector?tip=circulation&q=6&h=3')->assertOk()->assertViewHas('total', 0);
        $this->get('/tools/pump-selector?tip=circulation&q=6&h=3&include_imp=1')->assertOk()->assertViewHas('total', 1);
        $this->get('/tools/pump-selector?tip=circulation&q=6&h=3&brand=IMP%20PUMPS')->assertOk()->assertViewHas('total', 1);
        $id = $product->id.'-g'.$graph->id.'-0';
        $this->get('/tools/pump-selector?tip=circulation&q=6&h=3&selected='.$id)->assertOk()->assertViewHas('total', 1);
        $otherBrand = Brand::create(['name' => 'OTHER SYNTHETIC', 'slug' => 'other-synthetic']);
        $other = $this->product('OTHER-SAVED-LINK');
        $other->update(['brand_id' => $otherBrand->id]);
        $other->unsetRelation('brand');
        $otherGraph = $this->graph($other, [3.4]);
        $otherId = $other->id.'-g'.$otherGraph->id.'-0';
        $this->get('/tools/pump-selector?tip=circulation&q=6&h=3&selected='.$otherId)->assertOk()->assertViewHas('total', 1);
    }
}
