<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\PumpCatalogGraph;
use App\Models\PumpPerformanceCurve;
use App\Models\User;
use App\Services\PumpGraphSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class PumpGraphAutoSyncTest extends TestCase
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

    private function fixture(): array
    {
        $category = Category::create(['slug' => 'tsirkulyatsionnyie', 'name' => 'Pumps', 'is_active' => true]);
        $brand = Brand::create(['name' => 'TEST AUTO', 'slug' => 'test-auto']);
        $url = '/img/pump-auto-tests/'.uniqid('graph-').'.png';
        $path = public_path(ltrim($url, '/'));
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, 'synthetic bytes, not a manufacturer chart');
        $this->files[] = $path;
        $product = Product::create(['name' => 'Synthetic auto pump', 'sku' => 'TEST-AUTO', 'slug' => 'test-auto', 'category_id' => $category->id, 'brand_id' => $brand->id,
            'price' => 123, 'stock_qty' => 5, 'is_active' => true, 'is_archived' => false, 'drawings' => [['label' => 'График Q–H', 'url' => $url]]]);

        return [$product, $path, $url];
    }

    private function export(): array
    {
        $this->artisan('pumps:sync-catalog-graphs', ['--export' => true])->assertSuccessful();
        $path = storage_path('app/pumps/auto-pending.json');
        $this->files[] = $path;

        return json_decode(file_get_contents($path), true);
    }

    private function workerResult(array $snapshot, string $status = 'ready', array $points = [[1, 10], [3, 6]]): array
    {
        return ['product_id' => $snapshot['product_id'], 'sku' => $snapshot['sku'], 'brand' => $snapshot['brand'], 'expected_product_name' => $snapshot['name'],
            'identity_hash' => $snapshot['identity_hash'], 'pump_type' => $snapshot['pump_type'], 'source_url' => $snapshot['graphs'][0]['url'],
            'source_sha256' => $snapshot['graphs'][0]['sha256'], 'status' => $status, 'reason' => $status === 'review' ? 'unsupported_layout' : null,
            'auto_token' => $snapshot['auto_token'], 'frequency_hz' => null, 'speed_rpm' => null,
            'lines' => $status === 'ready' ? [['color' => 'blue', 'label' => 'Synthetic line', 'points' => $points, 'head_uncertainty_m' => .1, 'flow_uncertainty_m3h' => .01, 'pixel_domain' => [100, 800]]] : [], 'calibration' => ['algorithm' => 'synthetic-test']];
    }

    private function apply(array $rows): void
    {
        $path = storage_path('app/pumps/auto-results.jsonl');
        File::ensureDirectoryExists(dirname($path));
        $this->files[] = $path;
        file_put_contents($path, implode("\n", array_map(fn ($row) => json_encode($row), $rows))."\n");
        $this->artisan('pumps:sync-catalog-graphs', ['--apply' => true])->assertSuccessful();
    }

    public function test_new_graph_is_exported_once_applied_and_selected_without_product_or_stock_changes(): void
    {
        [$product] = $this->fixture();
        $snapshot = $this->export()[0];
        $this->assertArrayNotHasKey('price', $snapshot);
        $this->assertArrayNotHasKey('documents', $snapshot);
        $this->apply([$this->workerResult($snapshot)]);
        $this->assertSame([], $this->export());
        $this->assertSame(1, PumpCatalogGraph::count());
        $graph = PumpCatalogGraph::first();
        $this->assertTrue($graph->calibration['automatic']);
        $this->assertTrue($graph->applicableTo($product->fresh(), 50));
        $this->assertSame(123.0, (float) $product->fresh()->price);
        $this->assertSame(5, (int) $product->fresh()->stock_qty);
        $selected = $this->get('/tools/pump-selector?tip=circulation&q=2&h=7')->assertOk()['selected'];
        $this->assertSame(8.0, $selected['head']);
        $this->assertSame('passes', $selected['graph_status']);
        $this->assertSame('unknown', $selected['status']);
        $this->get('/tools/pump-selector/report?selected='.$selected['id'].'&q=2&h=7&hz=50')->assertOk();
    }

    public function test_replaced_same_path_same_size_same_mtime_is_detected_and_stale_result_cannot_win(): void
    {
        [$product, $path] = $this->fixture();
        $first = $this->export()[0];
        $this->apply([$this->workerResult($first)]);
        $time = filemtime($path);
        $bytes = file_get_contents($path);
        file_put_contents($path, str_repeat('x', strlen($bytes)));
        touch($path, $time);
        clearstatcache(true, $path);
        $next = $this->export()[0];
        $this->assertNotSame($first['auto_token'], $next['auto_token']);
        $this->assertFalse(PumpCatalogGraph::first()->applicableTo($product->fresh(), 50));
        $this->apply([$this->workerResult($first)]);
        $this->assertSame('pending', PumpCatalogGraph::first()->status);
        $this->apply([$this->workerResult($next, 'ready', [[1, 20], [3, 12]])]);
        $this->assertSame(16.0, $this->get('/tools/pump-selector?tip=circulation&q=2&h=7')->assertOk()['selected']['head']);
    }

    public function test_appended_graph_supersedes_old_but_dimension_drawing_does_not_and_deleted_source_is_unusable(): void
    {
        [$product, $path, $url] = $this->fixture();
        $this->apply([$this->workerResult($this->export()[0])]);
        $product->update(['drawings' => [...$product->drawings, ['label' => 'Габариты', 'url' => '/img/dimensions.png']]]);
        $this->assertTrue(PumpCatalogGraph::first()->applicableTo($product->fresh(), 50));
        $newUrl = str_replace('.png', '-new.png', $url);
        $newPath = public_path(ltrim($newUrl, '/'));
        file_put_contents($newPath, 'new synthetic source');
        $this->files[] = $newPath;
        $product->update(['drawings' => [...$product->drawings, ['label' => 'График Q–H', 'url' => $newUrl]]]);
        $this->assertFalse(PumpCatalogGraph::first()->applicableTo($product->fresh(), 50));
        $this->apply([$this->workerResult($this->export()[0])]);
        $this->assertSame($newUrl, PumpCatalogGraph::first()->source_url);
        $product->update(['drawings' => []]);
        $this->assertFalse(PumpCatalogGraph::first()->applicableTo($product->fresh(), 50));
        $this->assertSame([], $this->export());
    }

    public function test_unreadable_graph_is_reviewed_once_per_revision_without_old_numerical_fallback(): void
    {
        [$product, $path] = $this->fixture();
        $snapshot = $this->export()[0];
        $this->apply([$this->workerResult($snapshot, 'review')]);
        $this->assertSame([], $this->export());
        $selected = $this->get('/tools/pump-selector?tip=circulation&q=2&h=7&hydraulic=all')->assertOk()['selected'];
        $this->assertSame([], $selected['points']);
        $this->assertSame('review', $selected['graph_sync_status']);
        $this->assertStringContainsString('Требуется проверка', app(PumpGraphSync::class)->adminStatus($product));
        file_put_contents($path, 'another revision');
        $this->assertCount(1, $this->export());
    }

    public function test_identity_changes_reject_worker_results_and_identical_file_copy_rebinds_without_ocr(): void
    {
        [$product, $path] = $this->fixture();
        $snapshot = $this->export()[0];
        $product->update(['sku' => 'OTHER-SKU']);
        $this->apply([$this->workerResult($snapshot)]);
        $this->assertSame(0, PumpCatalogGraph::count());
        $this->apply([$this->workerResult($this->export()[0])]);
        touch($path, time() + 30);
        clearstatcache(true, $path);
        $this->assertSame([], $this->export());
        $this->assertTrue(PumpCatalogGraph::first()->applicableTo($product->fresh(), 50));
    }

    public function test_new_uploads_are_appended_without_touching_dimensions_or_accepting_paths_outside_upload_folder(): void
    {
        $data = PumpGraphSync::mergeUploads(['drawings' => [['label' => 'Габариты', 'url' => '/img/dim.png']],
            'new_pump_graphs' => ['pump-graphs/new-file.png', '../secret.png', 'pump-graphs/../../secret.png']]);
        $this->assertCount(2, $data['drawings']);
        $this->assertSame('/storage/pump-graphs/new-file.png', $data['drawings'][1]['url']);
        $this->assertArrayNotHasKey('new_pump_graphs', $data);
        $data['new_pump_graphs'] = ['pump-graphs/new-file.png'];
        $this->assertCount(2, PumpGraphSync::mergeUploads($data)['drawings']);
    }

    public function test_replacement_does_not_reactivate_old_manufacturer_curve(): void
    {
        [$product] = $this->fixture();
        $this->apply([$this->workerResult($this->export()[0])]);
        $curve = new PumpPerformanceCurve;
        $curve->forceFill(['product_id' => $product->id, 'identity_hash' => PumpPerformanceCurve::identity($product), 'article' => $product->sku, 'brand' => $product->brand->name,
            'frequency_hz' => 50, 'speed_rpm' => 2900, 'version' => 'synthetic-old', 'source_kind' => 'manufacturer', 'source_url' => 'https://example.test/old.pdf',
            'source_revision' => 'old', 'source_page' => '1', 'verified_at' => now(), 'points' => [[1, 999], [3, 998]]]);
        $this->assertFalse($curve->trustedFor($product, 50));
    }

    public function test_admin_can_upload_and_save_twice_without_losing_or_duplicating_graphs(): void
    {
        [$product] = $this->fixture();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Storage::fake('public');
        $upload = UploadedFile::fake()->createWithContent('curve.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII='));
        $page = Livewire::actingAs($admin)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSee('Размеры и графики')
            ->fillForm(['new_pump_graphs' => [$upload]])
            ->call('save')->assertHasNoFormErrors();
        $drawings = $product->fresh()->drawings;
        $this->assertCount(2, $drawings);
        $this->assertStringStartsWith('/storage/pump-graphs/', $drawings[1]['url']);
        Storage::disk('public')->assertExists(substr($drawings[1]['url'], strlen('/storage/')));
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame($drawings, $product->fresh()->drawings);
    }
}
