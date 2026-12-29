<?php

namespace Tests\Feature;

use App\Console\Commands\ApplyEcokaminDecemberSaleCommand;
use App\Console\Commands\ApplyEcokaminOctoberSaleCommand;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Support\Promotions\EcokaminPromotion;
use App\Support\Suppliers\EcokaminChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class EcokaminDecemberSaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_december_prices_come_from_the_price_lists_and_other_november_items_run_on(): void
    {
        Carbon::setTestNow('2026-11-30 18:00:00');
        Http::fake(['api.nbrb.by/*' => Http::response(['Cur_OfficialRate' => 3.61, 'Cur_Scale' => 100])]);
        $category = Category::query()->firstOrCreate(['slug' => 'kaminy'], ['name' => 'Камины', 'parent_id' => 0, 'is_active' => true]);
        $brand = Brand::query()->updateOrCreate(['slug' => 'ecokamin'], ['name' => 'ЭкоКамин', 'is_active' => true]);
        $supplier = Supplier::query()->updateOrCreate(['code' => 'sanbusinessgroup'], ['name' => 'ООО «СанБизнесГруп»', 'currency' => 'BYN', 'is_active' => true]);
        $make = function (string $name, float $price, ?string $article) use ($category, $brand, $supplier): Product {
            $product = Product::query()->create([
                'category_id' => $category->id, 'brand_id' => $brand->id, 'is_active' => true,
                'name' => $name, 'slug' => Str::slug($name), 'price' => $price, 'in_stock' => true, 'availability_status' => 'in_stock',
            ]);
            if ($article) {
                DB::table('supplier_products')->insert([
                    'supplier_id' => $supplier->id, 'product_id' => $product->id, 'supplier_article' => $article,
                    'price' => 1, 'currency' => 'RUB', 'price_byn' => $price * 0.6, 'match_status' => 'matched',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $product;
        };
        $munich = $make('Камин МЮНХЕН ГИГАНТ черный', 5956, 'PKN194');
        $vega = $make('Топка ВЕГА 1000K футеровка под кирпич', 11912, 'TBN1000KК');
        $prague = $make('Камин ПРАГА УГЛОВОЙ правый черный', 6036, 'KP196R');
        $alfa = $make('Каминная топка Альфа 01/100', 2000, 'AL100');
        // No usable article on the link: the data file names the card by slug.
        $vega1600 = $make('Каминная топка ЭкоКамин Вега 1600 подовое горение', 24000, 'ВЕГА 1600');
        $vega1600->forceFill(['slug' => 'kaminnaya-topka-ekokamin-vega-1600-podovoe-gorenie'])->save();
        $alfa->forceFill(['price' => 1500, 'price_old' => 2000, 'is_sale' => true, 'sale_campaign' => ApplyEcokaminOctoberSaleCommand::CAMPAIGN, 'sale_ends_at' => '2026-11-30 20:59:59'])->save();

        $this->artisan('catalog:apply-ecokamin-december-sale')->expectsOutputToContain('metric.ecokamin_sale.promo=4')->assertSuccessful();
        $this->assertNull($munich->fresh()->price_old);

        $this->artisan('catalog:apply-ecokamin-december-sale --apply')->expectsOutputToContain('metric.ecokamin_sale.kept_november=1')->assertSuccessful();
        $this->artisan('catalog:apply-ecokamin-december-sale --apply')->expectsOutputToContain('metric.ecokamin_sale.changed=0')->assertSuccessful();

        $rate = EcokaminChannel::rubRate();
        $munich = $munich->fresh();
        $this->assertEqualsWithDelta(123743 * $rate, (float) $munich->price, 0.01);
        $this->assertEqualsWithDelta(164990 * $rate, (float) $munich->price_old, 0.01);
        $this->assertSame(ApplyEcokaminOctoberSaleCommand::CAMPAIGN, $munich->sale_campaign);
        $this->assertSame('2027-01-31 20:59:59', $munich->sale_ends_at->utc()->format('Y-m-d H:i:s'));
        // «TBN1000Kк» (Cyrillic к = brick lining) is on the −25% stock list, apart from TBN1000K.
        $this->assertEqualsWithDelta(247493 * $rate, (float) $vega->fresh()->price, 0.01);
        $this->assertEqualsWithDelta(167192 * $rate, (float) $prague->fresh()->price, 0.01);
        $alfa = $alfa->fresh();
        $this->assertSame('1500.00', (string) $alfa->price);
        $this->assertSame('2027-01-31 20:59:59', $alfa->sale_ends_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('TDN800B', ApplyEcokaminDecemberSaleCommand::article('TDN800В'));
        $this->assertEqualsWithDelta(493993 * $rate, (float) $vega1600->fresh()->price, 0.01);
        // ЭкоКамин sells 25% below the promotional price: the link carries that purchase price.
        $this->assertEqualsWithDelta(round(123743 * $rate, 2) * 0.75, (float) DB::table('supplier_products')->where('product_id', $munich->id)->value('price_byn'), 0.02);
        $this->assertEqualsWithDelta(1125, (float) DB::table('supplier_products')->where('product_id', $alfa->id)->value('price_byn'), 0.01);

        // The offers that the January mailing does not name: December price to 31.12, the January one afterwards.
        $corner = $make('Камин ПРАГА УГЛОВОЙ левый черный', 7654, 'KP194L');
        $delta = $make('Топка ДЕЛЬТА 800R принтинг', 14900, 'TDN800R');
        $gift = $make('Камин МАДРИД Гигант слева графит', 5539, null);
        $gift->forceFill(['slug' => EcokaminPromotion::GIFT_SLUG, 'price_old' => 10072, 'is_sale' => true,
            'sale_campaign' => EcokaminPromotion::GIFT_CAMPAIGN, 'sale_ends_at' => '2027-01-15 20:59:59'])->save();
        $this->artisan('catalog:apply-ecokamin-december-sale --apply')->assertSuccessful();
        $this->assertEqualsWithDelta(146293 * $rate, (float) $corner->fresh()->price, 0.01);
        $this->assertSame('2026-12-31 20:59:59', $corner->fresh()->sale_ends_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('5539.00', (string) $gift->fresh()->price);

        Carbon::setTestNow('2026-12-31 21:05:00');
        $this->artisan('catalog:expire-sale-campaigns --apply')->assertSuccessful();
        $this->assertNull($corner->fresh()->sale_campaign);
        $this->assertNotNull($munich->fresh()->sale_campaign);
        $this->artisan('catalog:apply-ecokamin-december-sale --apply')->assertSuccessful();
        $rate = EcokaminChannel::rubRate();
        $this->assertEqualsWithDelta(167192 * $rate, (float) $corner->fresh()->price, 0.01);
        $this->assertEqualsWithDelta(305243 * $rate, (float) $delta->fresh()->price, 0.01);
        $this->assertSame('2027-01-31 20:59:59', $corner->fresh()->sale_ends_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(EcokaminPromotion::GIFT_CAMPAIGN, $gift->fresh()->sale_campaign);

        Carbon::setTestNow('2027-01-15 21:05:00');
        $this->artisan('catalog:expire-sale-campaigns --apply')->assertSuccessful();
        $this->artisan('catalog:apply-ecokamin-december-sale --apply')->assertSuccessful();
        $this->assertEqualsWithDelta(206243 * EcokaminChannel::rubRate(), (float) $gift->fresh()->price, 0.01);

        Carbon::setTestNow('2027-01-31 21:05:00');
        $this->artisan('catalog:apply-ecokamin-december-sale --apply')->assertFailed();
    }
}
