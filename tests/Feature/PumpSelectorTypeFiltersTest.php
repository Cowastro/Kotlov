<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Services\PumpSelectorFilters;
use App\Support\Catalog\PumpCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PumpSelectorTypeFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_type_renders_its_fields_and_ignores_obsolete_circulation_dimensions(): void
    {
        foreach (array_keys(PumpCatalog::SELECTOR_TYPES) as $type) {
            $response = $this->get('/tools/pump-selector?'.http_build_query(['tip' => $type, 'length' => 180, 'hydraulic' => 'all']))->assertOk();
            foreach (PumpSelectorFilters::fields($type) + PumpSelectorFilters::numericFields($type) as $field => $label) {
                $response->assertSee('name="'.$field.'"', false);
            }
            if ($type !== 'circulation') {
                $response->assertDontSee('name="length"', false);
                $this->assertSame('', $response['input']['length']);
            }
            if (in_array($type, ['borehole', 'drainage', 'stations', 'surface', 'sewage'], true)) {
                $response->assertDontSee('name="orientation"', false);
            }
            if (in_array($type, ['borehole', 'drainage', 'stations', 'surface'], true)) {
                $response->assertDontSee('name="dn"', false);
            }
            if ($type === 'sewage') {
                $response->assertDontSee('name="immersion_min"', false)->assertDontSee('name="cable_min"', false);
            }
        }
    }

    private function product(string $sku, array $specs): Product
    {
        $category = Category::firstOrCreate(['slug' => 'skvajinnye-nasosy'], ['name' => 'Скважинные', 'is_active' => true]);

        return Product::create(['name' => 'Synthetic '.$sku, 'sku' => $sku, 'slug' => strtolower($sku), 'category_id' => $category->id,
            'price' => 100, 'is_active' => true, 'is_archived' => false, 'specs' => $specs]);
    }

    public function test_borehole_filters_use_explicit_units_and_exclude_missing_or_conflicting_values(): void
    {
        $good = $this->product('BORE-GOOD', [
            ['key' => 'Диаметр насоса', 'value' => '75', 'unit' => 'мм'],
            ['key' => 'Длина кабеля', 'value' => '50 м'],
            ['key' => 'Тип насоса', 'value' => 'Центробежный'],
            ['key' => 'Выходной патрубок', 'value' => '1 1/4', 'unit' => 'дюймы'],
        ]);
        $this->product('BORE-NO-UNITS', [['key' => 'Диаметр насоса', 'value' => '75'], ['key' => 'Длина кабеля', 'value' => '50']]);
        $this->product('BORE-CONFLICT', [['key' => 'Диаметр насоса', 'value' => '75 мм'], ['key' => 'Диаметр насоса', 'value' => '110 мм'], ['key' => 'Длина кабеля', 'value' => '50 м']]);
        $this->product('BORE-LARGE', [['key' => 'Диаметр насоса', 'value' => '110 мм'], ['key' => 'Длина кабеля', 'value' => '50 м']]);
        $response = $this->get('/tools/pump-selector?tip=borehole&hydraulic=all&diameter_max=75&cable_min=50')->assertOk();
        $this->assertSame([$good->id], array_column($response['candidates'], 'product_id'));
        $this->assertSame('1 1/4', $response['facets']['outlet_size']['1 1/4']);
        $this->get('/tools/pump-selector?tip=borehole&hydraulic=all&diameter_max=74')->assertOk()->assertViewHas('total', 0);
        $this->get('/tools/pump-selector?tip=borehole&hydraulic=all&cable_min=51')->assertOk()->assertViewHas('total', 0);
    }

    public function test_station_capacity_and_drainage_units_are_distinct(): void
    {
        $product = $this->product('EXPLICIT-SPECS', [
            ['key' => 'Максимальная высота всасывания', 'value' => '8 м'],
            ['key' => 'Объём бака', 'value' => '24', 'unit' => 'л'],
            ['key' => 'Размер твёрдых частиц', 'value' => '35 мм'],
            ['key' => 'Материал крыльчатки', 'value' => 'Латунь'],
            ['key' => 'Материал обмотки', 'value' => 'Медь'],
        ])->load('category');
        $facts = app(PumpSelectorFilters::class)->facts($product, []);
        $this->assertSame(['suction' => 8.0, 'tank' => 24.0, 'solids' => 35.0], $facts['numbers']);
        $this->assertSame('латунь', $facts['options']['impeller_material']);
        $this->assertSame('медь', $facts['options']['winding']);
    }
}
