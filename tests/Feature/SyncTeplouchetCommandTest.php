<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\CrmContactPoint;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

class SyncTeplouchetCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_is_read_only_and_apply_imports_prices_stock_contacts_and_analogs(): void
    {
        $brand = Brand::create(['name' => 'DAB', 'slug' => 'dab-test', 'is_active' => true]);
        $category = Category::create(['name' => 'Насосы', 'slug' => 'dab-test']);
        $product = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Циркуляционный насос DAB A 50/180 M',
            'slug' => 'dab-a-50-180-m-test',
            'sku' => '505803001',
            'price' => 1300,
            'is_active' => true,
            'availability_status' => Product::AVAILABILITY_CHECK,
        ]);
        $minskProduct = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Поверхностный насос DAB B 50/250.40 M',
            'slug' => 'dab-b-50-250-40-m-test',
            'sku' => 'KOTLOV-DAB-B-50-250',
            'price' => 9000,
            'is_active' => true,
            'availability_status' => Product::AVAILABILITY_CHECK,
        ]);
        $misbrandedProduct = Product::create([
            'category_id' => $category->id,
            'name' => 'Старая карточка без указанного бренда',
            'slug' => 'dab-a-50-180-xm-without-brand-test',
            'sku' => '505802041',
            'price' => 1300,
            'is_active' => true,
            'availability_status' => Product::AVAILABILITY_CHECK,
        ]);
        $wiloBrand = Brand::create(['name' => 'Wilo', 'slug' => 'wilo-test', 'is_active' => true]);
        $wiloAnalog = Product::create([
            'category_id' => $category->id,
            'brand_id' => $wiloBrand->id,
            'name' => 'Циркуляционный насос WILO TOP-S 25/5 EM PN6/10',
            'slug' => 'wilo-top-s-25-5-em-test',
            'sku' => 'WILO-TOP-S-25-5-EM',
            'price' => 1500,
            'is_active' => true,
            'availability_status' => Product::AVAILABILITY_CHECK,
        ]);
        $referenceOnlyDab = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Циркуляционный насос DAB VA 25/130',
            'slug' => 'dab-va-25-130-reference-test',
            'sku' => '505100962',
            'price' => 500,
            'is_active' => true,
            'availability_status' => Product::AVAILABILITY_CHECK,
        ]);
        $referenceOnlyWilo = Product::create([
            'category_id' => $category->id,
            'brand_id' => $wiloBrand->id,
            'name' => 'Циркуляционный насос Wilo Star-RS 25/4-130',
            'slug' => 'wilo-star-rs-25-4-130-reference-test',
            'sku' => 'WILO-STAR-RS-25-4-130',
            'price' => 500,
            'is_active' => true,
            'availability_status' => Product::AVAILABILITY_CHECK,
        ]);

        $this->artisan('supplier:sync-teplouchet', ['--dry-run' => true, '--match-existing' => true])
            ->expectsOutput('metric.teplouchet.rows=186')
            ->expectsOutput('metric.teplouchet.duplicate_rows=14')
            ->expectsOutput('metric.teplouchet.safe_unique_offers=172')
            ->expectsOutput('metric.teplouchet.retail_below_purchase=0')
            ->expectsOutput('metric.teplouchet.reference_rows=382')
            ->assertSuccessful();
        $this->assertDatabaseMissing('suppliers', ['code' => 'teplouchet']);

        $this->artisan('supplier:sync-teplouchet', [
            '--apply' => true,
            '--match-existing' => true,
            '--sync-retail-prices' => true,
        ])->assertSuccessful();

        $supplier = Supplier::where('code', 'teplouchet')->firstOrFail();
        $this->assertSame('ООО «ТЕПЛОУЧЁТ»', $supplier->name);
        // 172 DAB rows and 247 of the other brands.
        $this->assertSame(419, $supplier->supplierProducts()->count());
        $this->assertSame(2, CrmContactPoint::where('counterparty_id', $supplier->crm_counterparty_id)->count());

        $link = $supplier->supplierProducts()->where('supplier_article_normalized', '505803001')->firstOrFail();
        $this->assertSame($product->id, $link->product_id);
        $this->assertSame('1255.18', $link->price_byn);
        $this->assertFalse($link->in_stock);
        $this->assertNull($link->stock_quantity);
        $this->assertSame('preorder', $link->stock_status);
        $this->assertSame(10, $link->delivery_days);
        $this->assertSame('2026-12-22', $link->last_stock_synced_at->toDateString());
        $this->assertSame('1443.46', $product->fresh()->price);
        $this->assertSame(Product::AVAILABILITY_CHECK, $product->fresh()->effectiveAvailabilityStatus());
        $this->assertSame('Поставка до 10 рабочих дней', $product->fresh()->publicAvailabilityLabel());
        $this->assertStringContainsString('UPS 25-55-180', collect($product->fresh()->specs)->firstWhere('key', 'Аналоги Grundfos')['value']);
        $this->assertStringContainsString('TOP S 25/5', collect($product->fresh()->specs)->firstWhere('key', 'Аналоги Wilo')['value']);
        $this->assertDatabaseHas('product_analogs', [
            'product_id' => $product->id,
            'analog_product_id' => $wiloAnalog->id,
            'source' => 'teplouchet',
            'match_method' => 'exact_model',
        ]);
        $this->assertDatabaseHas('product_analogs', [
            'product_id' => $referenceOnlyDab->id,
            'analog_product_id' => $referenceOnlyWilo->id,
            'source' => 'teplouchet',
            'match_method' => 'exact_model',
        ]);
        $this->assertSame($wiloAnalog->id, $product->fresh()->analogProducts()->firstOrFail()->id);
        $this->assertSame($product->id, $wiloAnalog->fresh()->analogOfProducts()->firstOrFail()->id);

        $minskLink = $supplier->supplierProducts()->where('supplier_article_normalized', '505812041')->firstOrFail();
        $this->assertSame($minskProduct->id, $minskLink->product_id);
        $this->assertSame('exact_dab_core_model', $minskLink->match_confidence);
        $this->assertTrue($minskLink->in_stock);
        $this->assertSame('always_available', $minskLink->stock_status);
        $this->assertSame('ТЕПЛОУЧЁТ · Минск', $minskLink->warehouse_name);
        $this->assertSame(Product::AVAILABILITY_IN_STOCK, $minskProduct->fresh()->effectiveAvailabilityStatus());
        $this->assertSame('В наличии', $minskProduct->fresh()->publicAvailabilityLabel());

        $misbrandedLink = $supplier->supplierProducts()->where('supplier_article_normalized', '505802041')->firstOrFail();
        $this->assertSame($misbrandedProduct->id, $misbrandedLink->product_id);
        $this->assertSame('exact_sku', $misbrandedLink->match_confidence);

        $this->get('/'.$category->slug.'/'.$product->slug)
            ->assertOk()
            ->assertDontSee('Совместимые аналоги');

        $this->artisan('supplier:sync-teplouchet', [
            '--apply' => true,
            '--match-existing' => true,
            '--create-missing-products' => true,
            '--sync-retail-prices' => true,
        ])->assertSuccessful();

        $created = Product::query()->where('sku', '60110426')->firstOrFail();
        $this->assertSame($brand->id, $created->brand_id);
        $this->assertNotNull($created->category_id);
        $this->assertSame('Аксессуар DAB 1/2" F UNION KIT. (гайки ду 15мм DAB, Италия)', $created->name);
        $this->assertSame('65.81', $created->price);
        $this->assertSame('60110426', collect($created->specs)->firstWhere('key', 'Артикул производителя')['value']);
        $this->assertDatabaseHas('supplier_products', [
            'supplier_id' => $supplier->id,
            'supplier_article_normalized' => '60110426',
            'product_id' => $created->id,
            'match_status' => 'matched',
            'match_confidence' => 'created_from_unique_supplier_article',
        ]);

        $this->artisan('supplier:sync-teplouchet', [
            '--apply' => true,
            '--match-existing' => true,
            '--create-missing-products' => true,
        ])->assertSuccessful();
        $duplicates = Product::query()->where('brand_id', $brand->id)->get()->groupBy('sku')->filter(fn ($items) => $items->count() > 1)->map->count()->all();
        $this->assertSame([], $duplicates, json_encode($duplicates, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, Product::query()->where('sku', '60110426')->count(), 'Повторная синхронизация не должна дублировать созданную карточку.');
    }

    public function test_other_brands_get_purchase_price_and_stock_and_keep_the_retail_price_of_another_supplier(): void
    {
        $category = Category::create(['name' => 'Насосы', 'slug' => 'nasosy-test']);
        $brands = collect(['Wilo', 'IMP Pumps', 'Shimge'])->mapWithKeys(fn (string $name) => [$name => Brand::create(['name' => $name, 'slug' => Str::slug($name).'-t', 'is_active' => true])]);
        $card = fn (string $brand, string $name, float $price) => Product::create(['category_id' => $category->id, 'brand_id' => $brands[$brand]->id,
            'name' => $name, 'slug' => Str::slug($name), 'sku' => 'T-'.md5($name), 'price' => $price, 'is_active' => true]);
        $tsk = Supplier::create(['code' => 'tsk_nasosy', 'name' => 'ТСК', 'is_active' => true]);
        $supply = fn (Product $product, string $article) => SupplierProduct::create(['supplier_id' => $tsk->id, 'product_id' => $product->id,
            'supplier_article' => $article, 'supplier_article_normalized' => $article, 'match_status' => 'matched', 'price_byn' => 100]);

        $free = $card('Wilo', 'Циркуляционный насос Wilo TOP-S 25/7 EM PN6/10', 2058.50);
        $loss = $card('Wilo', 'Насос циркуляционный Wilo STRATOS 50/1-10 PN6/10 (2103619)', 2586.85);
        $far = $card('Wilo', 'Насос Wilo STAR-RSD 30/6', 9000);
        $pn16 = $card('Wilo', 'Циркуляционный насос Wilo TOP-Z 65/10 DM PN 16', 7073);
        $duplicate = $card('Wilo', 'Насос циркуляционный Wilo TOP-S50/7 EM PN6/10 2 speeds 2165529', 1608);
        $kept = $card('Wilo', 'Циркуляционный насос Wilo TOP-S 50/7 EM PN6/10', 4916.25);
        $kept->update(['slug' => 'cirkuliacionnyi-nasos-wilo-top-s-507-em-pn610']);
        $imp = $card('IMP Pumps', 'IMP PUMPS NMT SMART II 25/100-180', 2976.15);
        $supply($imp, '979528386');
        $double = [$card('Shimge', 'Насос APM 25-8-180 N с гайками Shimge', 672), $card('Shimge', 'Насос циркуляционный APM 25-8-180N (с гайками) Shimge', 553.86)];

        $run = function (): void {
            $code = Artisan::call('supplier:sync-teplouchet', ['--apply' => true, '--match-existing' => true, '--sync-retail-prices' => true]);
            $this->assertSame(0, $code, Artisan::output());
        };
        $same = $card('Wilo', 'Циркуляционный насос Wilo TOP-Z 25/6 EM PN6/10', 1541);
        foreach ([$free, $same, $far, $imp] as $product) {
            $product->forceFill(['requires_price_confirmation' => true])->save();
        }

        $run();
        $run();

        $supplier = Supplier::where('code', 'teplouchet')->firstOrFail();
        $offer = fn (Product $product) => $supplier->supplierProducts()->where('product_id', $product->id)->first();
        $this->assertSame(['2040.00', '2346.00'], [$offer($free)->price_byn, (string) $free->fresh()->price]);
        $this->assertTrue($offer($free)->in_stock);
        $this->assertSame(Product::AVAILABILITY_IN_STOCK, $free->fresh()->effectiveAvailabilityStatus());
        $this->assertTrue($free->fresh()->hasVerifiedPublicPrice());
        $this->assertTrue($same->fresh()->hasVerifiedPublicPrice());
        $this->assertTrue($far->fresh()->requires_price_confirmation, 'A price under review is not confirmed.');
        $this->assertTrue($imp->fresh()->requires_price_confirmation, 'Another supplier confirms its own price.');
        // 2 586.85 is below the purchase price of 3 190: corrected although the difference is over 30%.
        $this->assertSame('3668.50', (string) $loss->fresh()->price);
        $this->assertSame(['1962.00', '9000.00'], [$offer($far)->price_byn, (string) $far->fresh()->price]);
        $this->assertNull($offer($pn16), 'PN 16 is another pump than PN 6/10.');
        $this->assertNull($offer($duplicate));
        $this->assertSame('5175.00', (string) $kept->fresh()->price);
        $this->assertSame(['2183.00', '2976.15'], [$offer($imp)->price_byn, (string) $imp->fresh()->price]);
        foreach ($double as $product) {
            $this->assertNull($offer($product), 'Two cards of one pump need a person.');
        }
        $this->assertSame(1, $supplier->sources()->count());
        // The set with adapters is a separate offer, not the bare pump.
        $this->assertSame(2, $supplier->supplierProducts()->where('supplier_name', 'like', '%GHND 32/70-180%')->count());
    }
}
