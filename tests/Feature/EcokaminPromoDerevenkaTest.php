<?php

namespace Tests\Feature;

use App\Console\Commands\ApplyEcokaminOctoberSaleCommand;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class EcokaminPromoDerevenkaTest extends TestCase
{
    use RefreshDatabase;

    public function test_derevenka_is_listed_with_stove_fireplaces(): void
    {
        Carbon::setTestNow('2026-12-16 12:00:00');
        $cat = Category::query()->create(['slug' => 'kaminy', 'name' => 'Камины', 'parent_id' => 0, 'is_active' => true]);
        $brand = Brand::query()->create(['slug' => 'ecokamin', 'name' => 'ЭкоКамин', 'is_active' => true]);
        foreach (['Печь-камин ДЕРЕВЕНЬКА две конфорки' => 3100, 'Печь-камин БАВАРИЯ ОПТИМА' => 2054, 'Камин ЭкоКамин Рио КР206' => 6353] as $name => $price) {
            Product::query()->create([
                'category_id' => $cat->id, 'brand_id' => $brand->id, 'is_active' => true, 'name' => $name, 'slug' => Str::slug($name),
                'price' => $price, 'price_old' => $price * 1.3, 'is_sale' => true,
                'sale_campaign' => ApplyEcokaminOctoberSaleCommand::CAMPAIGN, 'sale_ends_at' => '2026-12-31 20:59:59',
            ]);
        }

        $this->get('/akcii/ecokamin-skidki')->assertOk()
            ->assertSee('data-type="bavaria" data-series="Деревенька"', false)
            ->assertDontSee('data-type="kaminy" data-series="Деревенька"', false)
            ->assertSee('data-type="kaminy" data-series="Рио"', false);
    }
}
