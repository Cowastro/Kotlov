<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Support\Promotions\EcokaminPromotion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class EcokaminNewYearGiftTest extends TestCase
{
    use RefreshDatabase;

    public function test_gift_fireplace_gets_its_price_shows_on_the_promotion_pages_and_returns_to_the_regular_price(): void
    {
        Carbon::setTestNow('2026-12-22 10:00:00');
        $category = Category::create(['name' => 'Печи-камины', 'slug' => 'pechi-kaminy', 'is_active' => true]);
        $brand = Brand::create(['name' => 'ЭкоКамин', 'slug' => 'ecokamin']);
        $supplier = Supplier::query()->updateOrCreate(['code' => 'sanbusinessgroup'], ['name' => 'ООО «СанБизнесГруп»', 'is_active' => true]);
        $card = fn (string $slug, array $extra) => Product::create($extra + [
            'category_id' => $category->id, 'brand_id' => $brand->id, 'name' => 'Камин '.$slug, 'slug' => $slug, 'sku' => 'T-'.$slug, 'is_active' => true,
        ]);
        $card('kamin-madrid-na-drovnike-gigant-sleva-podovyiy', ['price' => 7554.06, 'price_old' => 10072.06, 'is_sale' => true,
            'sale_campaign' => 'ecokamin-2026-10', 'sale_ends_at' => '2026-12-31 20:59:59']);
        $gift = $card(EcokaminPromotion::GIFT_SLUG, ['price' => 7559.22]);
        SupplierProduct::create(['supplier_id' => $supplier->id, 'product_id' => $gift->id, 'supplier_article' => 'KM215GLB', 'match_status' => 'matched', 'price_byn' => 7000]);

        (require database_path('migrations/2026_12_22_120000_ecokamin_newyear_gift_madrid_gigant.php'))->up();

        $gift->refresh();
        $this->assertSame(5493.68, (float) $gift->price);
        $this->assertSame(10072.06, (float) $gift->price_old);
        $this->assertSame(45, (int) $gift->discount_percent);
        $this->assertTrue($gift->isPublicSale());
        $this->assertStringContainsString('вторичного дожига', $gift->content);
        $this->assertSame(4028.97, (float) SupplierProduct::query()->where('product_id', $gift->id)->value('price_byn'));

        foreach (['/akcii', '/akcii/ecokamin-skidki'] as $url) {
            $this->get($url)->assertOk()->assertSee('Новогодний подарок')->assertSee('5 493.68 BYN')->assertSee('15.01.2027')->assertSee('−45%')->assertSee('/pechi-kaminy/'.EcokaminPromotion::GIFT_SLUG)
                ->assertDontSee('110 000')->assertDontSee('4 028');
        }

        // The December promotion is over, the gift still runs; after 15.01 the regular price returns.
        Carbon::setTestNow('2027-01-05 10:00:00');
        $this->artisan('catalog:expire-sale-campaigns', ['--apply' => true])->assertSuccessful();
        $this->get('/akcii')->assertOk()->assertSee('Новогодний подарок');
        Carbon::setTestNow('2027-01-15 21:30:00');
        $this->artisan('catalog:expire-sale-campaigns', ['--apply' => true])->assertSuccessful();
        $this->assertSame(10072.06, (float) $gift->refresh()->price);
        $this->assertNull($gift->sale_campaign);
        $this->get('/akcii')->assertOk()->assertDontSee('Новогодний подарок');
    }
}
