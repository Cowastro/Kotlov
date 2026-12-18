<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\SeoMetadataBuilder;
use App\Support\Catalog\EcokaminSeries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EcokaminSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_series_use_existing_products_and_have_their_own_canonical(): void
    {
        $brand = Brand::updateOrCreate(['slug' => 'ecokamin'], ['name' => 'ЭкоКамин', 'is_active' => true]);
        $ids = [];
        foreach (EcokaminSeries::SERIES as $slug => [$name, $category]) {
            $cat = Category::firstOrCreate(['slug' => $category], ['name' => $category, 'is_active' => true]);
            $ids[$slug] = Product::create(['category_id' => $cat->id, 'brand_id' => $brand->id,
                'name' => 'Модель '.mb_strtoupper($name).' 700', 'slug' => 'eco-test-'.$slug, 'sku' => 'ECO-'.$slug,
                'is_active' => true, 'is_archived' => false, 'price' => 999, 'availability_status' => 'check'])->id;
        }
        $groups = EcokaminSeries::groups($brand);
        $main = $this->get('/brands/ecokamin')->assertOk();
        foreach ($ids as $slug => $id) {
            $this->assertSame([$id], $groups[$slug]);
            $main->assertSee('/brands/ecokamin/'.$slug, false);
        }
        $this->get('/brands/ecokamin/alfa')->assertOk()
            ->assertSee('https://kotlov.by/brands/ecokamin/alfa', false)
            ->assertSee('/topki/eco-test-alfa', false)->assertDontSee('/topki/eco-test-delta', false);
        $seo = app(SeoMetadataBuilder::class);
        $p = Product::findOrFail($ids['alfa']);
        $p->meta_title = 'Купить в Москве';
        $p->meta_description = 'Доставка по России';
        $p->requires_price_confirmation = true;
        $this->assertStringContainsString('купить в Минске', $seo->productTitle($p, 'в Минске'));
        $this->assertStringNotContainsString('России', $seo->productDescription($p, 'в Минске'));
        $this->assertStringNotContainsString('999', $seo->productDescription($p, 'в Минске'));
        $this->get('/brands/ecokamin?page=2')->assertNotFound();
        foreach (range(1, 21) as $i) {
            $p->replicate()->forceFill(['name' => 'Другая модель '.$i, 'slug' => 'other-eco-'.$i, 'sku' => 'OTHER-'.$i])->save();
        }
        $second = $this->get('/brands/ecokamin?page=2')->assertOk();
        $second->assertSee('rel="canonical" href="https://kotlov.by/brands/ecokamin?page=2"', false);
        $second->assertDontSee('/topki/eco-test-alfa', false);
        $p->update(['is_archived' => true]);
        $this->assertArrayNotHasKey('alfa', EcokaminSeries::groups($brand));
        $this->get('/brands/ecokamin/alfa')->assertNotFound();
    }
}

