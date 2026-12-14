<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\PumpPerformanceCurve;
use App\Services\PumpProductCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PumpProductCheckTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $slug = 'tsirkulyatsionnyie'): Product
    {
        $category = Category::firstOrCreate(['slug' => $slug], ['name' => 'Synthetic category', 'is_active' => true, 'parent_id' => 0]);
        $brand = Brand::firstOrCreate(['slug' => 'synthetic-engineering'], ['name' => 'SYNTHETIC ENGINEERING']);

        return Product::create(['name' => 'Synthetic pump', 'sku' => uniqid('SYNTHETIC-'), 'slug' => uniqid('synthetic-pump-'),
            'category_id' => $category->id, 'brand_id' => $brand->id, 'is_active' => true, 'is_archived' => false, 'price' => 100]);
    }

    private function curve(Product $product): PumpPerformanceCurve
    {
        return PumpPerformanceCurve::create(['product_id' => $product->id, 'identity_hash' => PumpPerformanceCurve::identity($product),
            'brand' => $product->brand->name, 'article' => $product->sku, 'pump_type' => 'monoblock', 'version' => 'Synthetic speed 1',
            'frequency_hz' => 50, 'speed_rpm' => 2900, 'source_kind' => 'synthetic', 'source_url' => 'https://example.test/fixture.pdf',
            'source_revision' => 'test-only', 'source_page' => '1', 'verified_at' => now(), 'points' => [[0, 10], [10, 5]]]);
    }

    public function test_card_opens_the_exact_inline_model_and_keeps_it_selected_even_when_it_does_not_fit(): void
    {
        $product = $this->product();
        $curve = $this->curve($product);
        $other = $this->product();
        $this->curve($other)->update(['points' => [[0, 100], [10, 80]]]);
        $response = $this->get('/'.$product->category->slug.'/'.$product->slug)->assertOk()
            ->assertSee('Проверить рабочую точку')->assertSee('График этой модели');
        $block = $response['pumpProductCheck'];
        $this->assertTrue($block['ready']);
        parse_str(parse_url($block['url'], PHP_URL_QUERY), $params);
        $this->assertSame('monoblock', $params['tip']);
        $this->assertSame($product->id.'-none', $params['selected']);
        $this->assertSame('all', $params['hydraulic']);
        $selected = $this->get($block['url'])->assertOk();
        $this->assertSame($product->id, $selected['selected']['product_id']);
        $selected->assertSee('name="selected"', false);
        $selected->assertSee('value="'.$product->id.'-none"', false);
        // Simulate entering a duty point after following the product's check link.
        $params = array_replace($params, ['q' => 6, 'h' => 62, 'run' => 1]);
        $result = $this->get('/tools/pump-selector?'.http_build_query($params))->assertOk();
        $this->assertSame($product->id.'-'.$curve->id, $result['selected']['id']);
        $this->assertSame('insufficient', $result['selected']['status']);
        $this->assertSame($block['evidence'][$product->id.'-'.$curve->id.':50'], $result['selected']['evidence_key']);
        $this->assertSame($result['selected']['evidence_key'], $result['selected']['variants'][0]['evidence_key']);
        $staleParams = array_replace($params, ['selected' => $product->id.'-g999999-2']);
        $stale = $this->get('/tools/pump-selector?'.http_build_query($staleParams))->assertOk();
        $this->assertSame($product->id, $stale['selected']['product_id']);
        $this->assertSame($product->id.'-'.$curve->id, $stale['selected']['id']);
        $result->assertSee('data-duty-context="model"', false)
            ->assertSee($result['selected']['url'].'#product-purchase', false)
            ->assertSee('Вернуться к покупке')
            ->assertSee('inputmode="decimal"', false)
            ->assertSee('formaction="'.route('pump-selector').'#duty-chart"', false);
        $response->assertSee('id="product-purchase"', false);
    }

    public function test_missing_and_image_only_curves_do_not_promise_numeric_verification(): void
    {
        $product = $this->product();
        $service = app(PumpProductCheck::class);
        $without = $service->forProduct($product);
        $this->assertFalse($without['ready']);
        $this->assertStringNotContainsString('selected=', $without['url']);
        $this->get('/'.$product->category->slug.'/'.$product->slug)->assertOk()
            ->assertSee('Для этой модели расчётной кривой пока нет.')->assertDontSee('Проверить рабочую точку');
        $product->update(['drawings' => [['label' => 'График Q–H', 'url' => '/img/synthetic-pump-graph.png']]]);
        $withImage = $service->forProduct($product);
        $this->assertFalse($withImage['ready']);
        $this->assertTrue($withImage['has_graph']);
        $this->get('/'.$product->category->slug.'/'.$product->slug)->assertOk()
            ->assertSee('Открыть график и подбор')->assertSee('Числовая проверка этого графика пока недоступна.');
    }

    public function test_non_pumps_archived_and_repurposed_curves_do_not_receive_a_false_check_badge(): void
    {
        $service = app(PumpProductCheck::class);
        $this->assertNull($service->forProduct($this->product('teplovyie-nasosyi')));
        $product = $this->product();
        $this->curve($product);
        $product->update(['name' => 'Repurposed synthetic model']);
        $this->assertFalse($service->forProduct($product)['ready']);
        $this->assertSame([], $service->forProduct($product)['evidence']);
        $product->update(['is_archived' => true]);
        $this->assertNull($service->forProduct($product));
    }

    public function test_card_evidence_changes_with_curve_revision_and_never_substitutes_frequency(): void
    {
        $product = $this->product();
        $curve = $this->curve($product);
        $service = app(PumpProductCheck::class);
        $key = $product->id.'-'.$curve->id;
        $old = $service->forProduct($product)['evidence'][$key.':50'];
        $curve->update(['points' => [[0, 9], [10, 4]]]);
        $this->assertNotSame($old, $service->forProduct($product)['evidence'][$key.':50']);
        $curve->update(['frequency_hz' => 60]);
        $card = $service->forProduct($product);
        $this->assertFalse($card['ready']);
        $this->assertArrayNotHasKey($key.':50', $card['evidence']);
        $this->assertArrayHasKey($key.':60', $card['evidence']);
    }
}
