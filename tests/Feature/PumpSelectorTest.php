<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\PumpPerformanceCurve;
use App\Models\User;
use Database\Seeders\PumpSelectorDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PumpSelectorTest extends TestCase
{
    use RefreshDatabase;

    public function test_circulation_with_legacy_supplier_account_does_not_load_supplier_channel_relation_on_user(): void
    {
        $supplierAccount = User::factory()->create();
        $category = Category::firstOrCreate(['slug' => 'tsirkulyatsionnyie'], ['name' => 'Циркуляционные', 'is_active' => true]);
        $product = Product::create(['name' => 'WILO test circulation', 'sku' => 'TEST-WILO-SUPPLIER', 'slug' => 'test-wilo-supplier', 'category_id' => $category->id, 'supplier_id' => $supplierAccount->id, 'is_active' => true, 'is_archived' => false, 'price' => 100]);
        $this->get('/tools/pump-selector?run=1&tip=circulation&mode=direct&q=2&qunit=m3h&h=8&hunit=m&hz=50&voltage=&brand=&orientation=&power_min=&power_max=&inlet=&outlet=&connection=&sort=duty&hydraulic=all')
            ->assertOk()->assertSee($product->sku)->assertSee('Расчёт циркуляции и сохранение подбора');
    }

    private function seedPumps(): void
    {
        $this->seed(PumpSelectorDemoSeeder::class);
    }

    public function test_default_results_only_include_pumps_with_enough_head_and_show_all_restores_other_models(): void
    {
        $this->seedPumps();
        $response = $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62&run=1')->assertOk()->assertSee('Показать все');
        $this->assertSame('passes', $response['input']['hydraulic']);
        $this->assertSame(['DEMO-monoblock-63', 'DEMO-monoblock-76'], array_column($response['candidates'], 'sku'));
        foreach ($response['candidates'] as $candidate) {
            $this->assertGreaterThanOrEqual(62, $candidate['head']);
        }
        $all = $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62&run=1&hydraulic=all')->assertOk();
        $this->assertSame(6, $all['total']);
        $this->assertSame(['passes', 'insufficient', 'outside', 'unknown'], array_values(array_unique(array_column($all['candidates'], 'status'))));
        $unknown = Product::where('sku', 'DEMO-monoblock-UNKNOWN')->firstOrFail();
        $selected = $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62&selected='.$unknown->id.'-none')->assertOk();
        $this->assertSame('DEMO-monoblock-63', $selected['selected']['sku']);
        $this->assertSame(2, $selected['total']);
        $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62&hydraulic=passes')->assertOk()->assertViewHas('total', 2);
    }

    public function test_default_without_a_working_point_prompts_for_inputs_but_show_all_can_browse_catalogue(): void
    {
        $this->seedPumps();
        $this->get('/tools/pump-selector?tip=monoblock')->assertOk()->assertViewHas('total', 0)->assertSee('Введите расход и напор');
        $this->get('/tools/pump-selector?tip=monoblock&hydraulic=all&run=0')->assertOk()->assertViewHas('total', 6);
        $this->get('/tools/pump-selector?tip=monoblock&q=18&h=1000&run=1')->assertOk()->assertViewHas('total', 0)->assertSee('Насосов с достаточным напором не найдено');
    }

    public function test_existing_graphs_and_documents_are_shown_without_inventing_numeric_curve_data(): void
    {
        $this->seedPumps();
        $product = Product::where('sku', 'DEMO-monoblock-UNKNOWN')->firstOrFail();
        $product->update([
            'drawings' => [
                ['label' => 'График напора и расхода', 'url' => '/img/products/tsk-nasosy/razmery/grafik-12019998.png'],
                ['label' => 'Габаритные размеры', 'url' => '/img/products/tsk-nasosy/razmery/dimensions.webp'],
                ['label' => 'График', 'url' => 'https://other.example/img/graph.png'],
                ['label' => 'График', 'url' => '/img/%2e%2e/private.png'],
            ],
            'documents' => [['label' => 'Паспорт серии', 'url' => '/docs/series.pdf'], 'https://manufacturer.example/manual.pdf', 'javascript:alert(123456)'],
        ]);
        $response = $this->get('/tools/pump-selector?tip=monoblock&q=18&h=50&hydraulic=all&selected='.$product->id.'-none')->assertOk();
        $candidate = $response['selected'];
        $this->assertSame($product->id.'-none', $candidate['id']);
        $this->assertSame('unknown', $candidate['status']);
        $this->assertSame('График есть · расчёт не подключён', $candidate['status_label']);
        $this->assertSame([], $candidate['points']);
        $this->assertNull($candidate['head']);
        $this->assertNull($candidate['margin']);
        $this->assertNull($candidate['source']);
        $this->assertSame('/img/products/tsk-nasosy/razmery/grafik-12019998.png', $candidate['catalog_materials']['graph']['url']);
        $this->assertCount(2, $candidate['catalog_materials']['drawings']);
        $this->assertCount(2, $candidate['catalog_materials']['documents']);
        $this->assertSame([], $candidate['documents']);
        $neighbor = collect($response['candidates'])->first(fn ($row) => $row['product_id'] !== $product->id);
        $this->assertNull($neighbor['catalog_materials']['graph']);
    }

    public function test_dimensions_only_are_not_mislabeled_as_a_graph_and_wrong_frequency_is_unconfirmed(): void
    {
        $this->seedPumps();
        $product = Product::where('sku', 'DEMO-monoblock-63')->firstOrFail();
        $product->update(['drawings' => [['label' => 'Габаритные размеры', 'url' => '/img/products/dimensions.png']]]);
        $candidate = $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62&hz=60&hydraulic=all&selected='.$product->id.'-none')->assertOk()['selected'];
        $this->assertNull($candidate['catalog_materials']['graph']);
        $this->assertCount(1, $candidate['catalog_materials']['drawings']);
        $this->assertSame('Нет числовых данных Q–H', $candidate['status_label']);
        $this->assertSame('unknown', $candidate['status']);
        $this->assertSame([], $candidate['points']);
    }

    public function test_selector_uses_exact_curve_and_units_and_ranks_margin_instead_of_independent_maxima(): void
    {
        $this->seedPumps();
        $response = $this->get('/tools/pump-selector?tip=monoblock&q=300&qunit=lmin&h=62&run=1&hydraulic=all')->assertOk();
        $this->assertSame(18.0, $response['q']);
        $rows = collect($response['candidates'])->keyBy('sku');
        $this->assertSame('passes', $rows['DEMO-monoblock-63']['status']);
        $this->assertSame(1.0, $rows['DEMO-monoblock-63']['margin']);
        $this->assertSame(14.0, $rows['DEMO-monoblock-76']['margin']);
        $this->assertSame('insufficient', $rows['DEMO-monoblock-LOW']['status']);
        $this->assertSame('outside', $rows['DEMO-monoblock-RANGE']['status']);
        $this->assertSame('unknown', $rows['DEMO-monoblock-60HZ']['status']);
        $this->assertSame([], $rows['DEMO-monoblock-60HZ']['points']);
        $this->assertSame('DEMO-monoblock-63', $response['selected']['sku']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertSee('Монтаж сверить')->assertSee('Документы артикула');
    }

    public function test_neighbor_sku_and_changed_article_cannot_borrow_curve_or_documents(): void
    {
        $this->seedPumps();
        $curve = PumpPerformanceCurve::first();
        $product = Product::find($curve->product_id);
        $neighbor = Product::where('id', '!=', $product->id)->first();
        $this->assertFalse($curve->trustedFor($neighbor, 50));
        $this->assertFalse($curve->trustedFor($product, 60));
        $product->sku = 'CHANGED';
        $this->assertFalse($curve->trustedFor($product, 50));
        $curve->documents = [['title' => 'Private', 'url' => 'https://example.org/private.pdf', 'redistributable' => false], ['title' => 'Unsafe', 'url' => 'javascript:alert(1)', 'redistributable' => true, 'rights' => 'allowed']];
        $this->assertSame([], $curve->publicDocuments());
    }

    public function test_selecting_variant_uses_exact_documents_and_pdf_does_not_extrapolate(): void
    {
        $this->seedPumps();
        $product = Product::where('sku', 'DEMO-monoblock-RANGE')->first();
        $curve = PumpPerformanceCurve::where('product_id', $product->id)->first();
        $curve->update(['documents' => [['title' => 'Exact RANGE passport', 'url' => 'https://example.org/range.pdf', 'redistributable' => true, 'rights' => 'Synthetic test fixture']]]);
        $id = $product->id.'-'.$curve->id;
        $response = $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62&hydraulic=all&selected='.$id)->assertOk();
        $this->assertSame($id, $response['selected']['id']);
        $this->assertSame('outside', $response['selected']['status']);
        $this->assertSame('Exact RANGE passport', $response['selected']['documents'][0]['title']);
        $this->get('/tools/pump-selector/report?selected='.$id.'&q=18&h=62&hz=50')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/tools/pump-selector/report?selected='.$id.'&q=18&h=62&hz=60')->assertNotFound();
    }

    public function test_unknown_mounting_facts_do_not_satisfy_filters_and_bad_input_is_rejected(): void
    {
        $this->seedPumps();
        $response = $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62&orientation=vertical')->assertOk();
        $this->assertCount(0, $response['candidates']);
        $this->getJson('/tools/pump-selector?run=1&q=-1&h=62')->assertUnprocessable();
        $this->getJson('/tools/pump-selector?run=1&h=62')->assertUnprocessable();
        $this->get('/tools/pump-selector?tip=circulation')->assertOk()->assertSee('Расчёт циркуляции и сохранение подбора');
    }

    public function test_cards_have_catalogue_thumbnail_and_minimal_specs_without_private_price_fields(): void
    {
        $this->seedPumps();
        $product = Product::where('sku', 'DEMO-monoblock-63')->first();
        $product->update(['images' => ['img/products/own-pump.jpg'], 'purchase_price' => 99999]);
        $response = $this->get('/tools/pump-selector?tip=monoblock&q=18&h=62')->assertOk();
        $response->assertSee('img/products/own-pump.jpg')->assertSee('5.5 кВт')->assertSee('DN50')->assertDontSee('99999');
        $this->assertArrayNotHasKey('purchase_price', $response['selected']);
    }

    public function test_reviewed_import_is_dry_by_default_and_rejects_neighbor_sku_without_writing(): void
    {
        $this->seedPumps();
        $curve = PumpPerformanceCurve::first();
        $product = Product::with('brand')->find($curve->product_id);
        $row = ['product_id' => $product->id, 'brand' => $product->brand->name, 'sku' => $product->sku, 'version' => 'reviewed-import', 'frequency_hz' => 50, 'speed_rpm' => 2900, 'points' => [[0, 100], [18, 63]], 'source_url' => 'https://example.org/manufacturer.pdf', 'source_revision' => 'test-only', 'source_page' => '1', 'source_kind' => 'manufacturer', 'documents' => []];
        $file = tempnam(sys_get_temp_dir(), 'pump-import');
        try {
            $count = PumpPerformanceCurve::count();
            file_put_contents($file, json_encode([$row]));
            $this->artisan('pumps:import-curves', ['file' => $file])->assertSuccessful();
            $this->assertSame($count, PumpPerformanceCurve::count());
            $this->artisan('pumps:import-curves', ['file' => $file, '--apply' => true])->assertSuccessful();
            $this->assertSame($count + 1, PumpPerformanceCurve::count());
            $row['sku'] = 'NEIGHBOR';
            file_put_contents($file, json_encode([$row]));
            $this->artisan('pumps:import-curves', ['file' => $file, '--apply' => true])->assertFailed();
            $this->assertSame($count + 1, PumpPerformanceCurve::count());
        } finally {
            unlink($file);
        }
    }
}
