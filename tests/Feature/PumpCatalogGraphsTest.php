<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\PumpCatalogGraph;
use App\Models\PumpPerformanceCurve;
use App\Support\Catalog\PumpCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PumpCatalogGraphsTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    /** Synthetic parser/import fixture; never a manufacturer performance claim. */
    private function fixture(string $type = 'circulation', ?int $hz = null): array
    {
        $category = Category::firstOrCreate(['slug' => PumpCatalog::SELECTOR_TYPES[$type][1][0]], ['name' => $type, 'is_active' => true]);
        $brand = Brand::firstOrCreate(['name' => 'TEST-GRAPHS'], ['slug' => 'test-graphs']);
        $url = '/img/pump-graph-fixtures/'.uniqid('test-').'.png';
        $path = public_path(ltrim($url, '/'));
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII='));
        $this->files[] = $path;
        $product = Product::create(['sku' => uniqid('TEST-'), 'name' => 'Synthetic graph fixture', 'slug' => uniqid('fixture-'), 'brand_id' => $brand->id, 'category_id' => $category->id, 'price' => 100, 'is_active' => true, 'is_archived' => false,
            'drawings' => [['label' => 'График напора и расхода', 'url' => $url]], 'documents' => [['label' => 'Exact test document', 'url' => '/docs/exact-test.pdf']]]);
        $line = ['color' => 'green', 'label' => 'Тестовая линия', 'points' => [[1, 10], [3, 6]], 'head_uncertainty_m' => .1, 'flow_uncertainty_m3h' => .01, 'pixel_domain' => [100, 800]];
        $row = ['product_id' => $product->id, 'sku' => $product->sku, 'brand' => $brand->name, 'expected_product_name' => $product->name, 'identity_hash' => PumpPerformanceCurve::identity($product), 'pump_type' => $type,
            'source_url' => $url, 'source_sha256' => hash_file('sha256', $path), 'status' => 'ready', 'reason' => null, 'frequency_hz' => $hz, 'speed_rpm' => null, 'lines' => [$line], 'calibration' => ['fixture' => 'synthetic-only']];

        return [$product, $row, $path];
    }

    private function import(array $rows, bool $apply = true): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pump-graph-test');
        $this->files[] = $path;
        file_put_contents($path, json_encode($rows));
        $this->artisan('pumps:import-catalog-graphs', ['file' => $path, '--apply' => $apply])->assertSuccessful();
    }

    public function test_all_pump_types_can_show_a_bound_image_curve_and_duty_point_without_certifying_unknown_frequency(): void
    {
        $fixtures = [];
        foreach (array_keys(PumpCatalog::SELECTOR_TYPES) as $type) {
            [$product, $row] = $this->fixture($type);
            $fixtures[$type] = [$product, $row];
        }
        $this->import(array_map(fn ($entry) => $entry[1], array_values($fixtures)), false);
        $this->assertSame(0, PumpCatalogGraph::count());
        $this->import(array_map(fn ($entry) => $entry[1], array_values($fixtures)));
        $this->assertSame(count($fixtures), PumpCatalogGraph::count());
        foreach ($fixtures as $type => [$product]) {
            $response = $this->get('/tools/pump-selector?tip='.$type.'&brand=TEST-GRAPHS&q=2&h=7&run=1')->assertOk();
            $candidate = collect($response['candidates'])->firstWhere('product_id', $product->id);
            $this->assertNotNull($candidate);
            $this->assertSame(8.0, $candidate['head']);
            $this->assertSame(1.0, $candidate['margin']);
            $this->assertSame('unknown', $candidate['status']);
            $this->assertSame('passes', $candidate['graph_status']);
            $this->assertNull($candidate['hz']);
            $this->assertTrue($candidate['source']['catalogue']);
            $this->assertCount(2, $candidate['points']);
            $this->assertSame('Exact test document', $candidate['catalog_materials']['documents'][0]['title']);
            $this->get('/tools/pump-selector/report?selected='.$candidate['id'].'&q=2&h=7&hz=50&hydraulic=all')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }
    }

    public function test_frequency_mismatch_source_replacement_and_changed_identity_never_borrow_a_curve(): void
    {
        [$product, $row, $path] = $this->fixture('circulation', 60);
        $this->import([$row]);
        $response = $this->get('/tools/pump-selector?tip=circulation&brand=TEST-GRAPHS&q=2&h=7&hz=50&hydraulic=all')->assertOk();
        $this->assertSame([], $response['selected']['points']);
        $this->assertNull($response['selected']['head']);
        $candidate = $this->get('/tools/pump-selector?tip=circulation&brand=TEST-GRAPHS&q=2&h=7&hz=60&hydraulic=all')->assertOk()['selected'];
        $this->assertCount(2, $candidate['points']);
        $this->get('/tools/pump-selector/report?selected='.$candidate['id'].'&q=2&h=7&hz=50&hydraulic=all')->assertNotFound();
        file_put_contents($path, 'changed', FILE_APPEND);
        clearstatcache(true, $path);
        $this->assertSame([], $this->get('/tools/pump-selector?tip=circulation&brand=TEST-GRAPHS&q=2&h=7&hz=60&hydraulic=all')->assertOk()['selected']['points']);
        $this->get('/tools/pump-selector/report?selected='.$candidate['id'].'&q=2&h=7&hz=60&hydraulic=all')->assertNotFound();
    }

    public function test_outside_and_low_head_are_not_hidden_by_catalogue_image_provenance(): void
    {
        [$product, $row] = $this->fixture();
        $this->import([$row]);
        $this->assertSame('insufficient', $this->get('/tools/pump-selector?tip=circulation&brand=TEST-GRAPHS&q=2&h=9&hydraulic=all')->assertOk()['selected']['status']);
        $outside = $this->get('/tools/pump-selector?tip=circulation&brand=TEST-GRAPHS&q=4&h=7&hydraulic=all')->assertOk()['selected'];
        $this->assertSame('outside', $outside['status']);
        $this->assertNull($outside['head']);
    }

    public function test_import_rejects_bad_hash_and_duplicate_product_atomically(): void
    {
        [$product, $row] = $this->fixture();
        [, $other] = $this->fixture();
        $original = $other;
        $other['source_sha256'] = str_repeat('0', 64);
        $path = sys_get_temp_dir().'/'.uniqid('pump-jsonl-test').'.jsonl';
        $this->files[] = $path;
        file_put_contents($path, json_encode($row)."\n".json_encode($other)."\n");
        $this->artisan('pumps:import-catalog-graphs', ['file' => $path, '--apply' => true])->assertFailed();
        $this->assertSame(0, PumpCatalogGraph::count());
        $this->assertSame(100.0, (float) $product->fresh()->price);
        file_put_contents($path, json_encode($row)."\n".json_encode($row)."\n");
        $this->artisan('pumps:import-catalog-graphs', ['file' => $path, '--apply' => true])->assertFailed();
        $this->assertSame(0, PumpCatalogGraph::count());
        file_put_contents($path, json_encode($row)."\n".json_encode($original)."\n");
        foreach ([1, 2] as $attempt) {
            $this->artisan('pumps:import-catalog-graphs', ['file' => $path, '--apply' => true])->assertSuccessful();
            $this->assertSame(2, PumpCatalogGraph::count());
        }
    }
}
