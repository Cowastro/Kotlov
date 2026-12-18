<?php

namespace Tests\Feature;

use App\Console\Commands\SyncMaitekGroupCommand;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SyncMaitekGroupRetailTest extends TestCase
{
    use RefreshDatabase;

    private string $csv = '';

    public function test_maitek_rrp_is_the_storefront_price_only_where_maitek_supplies_and_its_stock_link_always_stays(): void
    {
        $brand = Brand::query()->create(['name' => 'Greolit', 'slug' => 'greolit', 'is_active' => true]);
        $category = Category::query()->create(['name' => 'Твердотопливные', 'slug' => 'tverdotoplivnye', 'is_active' => true]);
        $product = Product::query()->create([
            'category_id' => $category->id, 'brand_id' => $brand->id,
            'name' => 'Greolit Котел Greolit DEEP plus 20 кВт без автоматики', 'slug' => 'greolit-deep-plus-20', 'sku' => 'GR-20',
            'price' => 3260, 'is_active' => true, 'is_archived' => false, 'in_stock' => true,
            'availability_status' => Product::AVAILABILITY_IN_STOCK,
        ]);
        $maitek = Supplier::query()->create(['code' => 'maitek-group', 'name' => 'Майтек Групп', 'is_active' => true]);
        $thermokraft = Supplier::query()->create(['code' => 'thermokraft', 'name' => 'Термокрафт', 'is_active' => true]);
        SupplierProduct::query()->create([
            'supplier_id' => $thermokraft->id, 'product_id' => $product->id, 'supplier_article' => 'TK-GR-20',
            'price_byn' => 2600, 'in_stock' => true, 'stock_status' => 'in_stock',
        ]);
        SupplierProduct::query()->create([
            'supplier_id' => $maitek->id, 'product_id' => $product->id,
            'supplier_article' => 'Greolit Котел Greolit DEEP plus 20 кВт без автоматики',
            'price_byn' => 2700, 'in_stock' => false, 'stock_status' => 'out_of_stock',
        ]);

        $csv = implode("\n", [
            'Модель/ Характеристика,,"ОПТ с НДС, *","РРЦ с НДС, *","ОПТ с НДС, BYN","РРЦ с НДС,BYN","Кол-во, шт","Гарантия, мес",Бренд,Страна,Краткое описание',
            ',Котел Greolit DEEP plus 20 кВт без автоматики,,,2705.00,4050,7,24,Greolit,Беларусь,',
        ]);
        $this->csv = $csv;

        $this->runSync();

        $product->refresh();
        $this->assertSame(3260.0, (float) $product->price, 'Thermokraft buys cheaper (2600 < 2705): its retail stays.');
        $this->assertNull($product->retail_supplier_id);

        $link = DB::table('supplier_products')->where('supplier_id', $maitek->id)->where('product_id', $product->id)->first();
        $this->assertNotNull($link, 'Maitek link is kept although Thermokraft buys cheaper.');
        $this->assertSame(2705.0, (float) $link->price_byn);
        $this->assertSame(7, (int) $link->stock_quantity);
        $this->assertTrue((bool) $link->in_stock);

        $this->assertFalse(Product::retailOwnedByOtherSupplier($product->id, $thermokraft->id));

        // Maitek becomes the cheapest supplier: its RRP becomes the storefront price and Thermokraft leaves it alone.
        DB::table('supplier_products')->where('supplier_id', $thermokraft->id)->update(['price_byn' => 2800]);
        $this->runSync();
        $product->refresh();
        $this->assertSame(4050.0, (float) $product->price, 'Storefront retail = Maitek RRP where Maitek supplies.');
        $this->assertSame($maitek->id, (int) $product->retail_supplier_id);
        $this->assertTrue(Product::retailOwnedByOtherSupplier($product->id, $thermokraft->id), 'Thermokraft must leave the retail alone.');
        $this->assertFalse(Product::retailOwnedByOtherSupplier($product->id, $maitek->id));

        // Thermokraft gets cheaper again: the retail goes back to it.
        DB::table('supplier_products')->where('supplier_id', $thermokraft->id)->update(['price_byn' => 2600]);
        $this->runSync();
        $this->assertNull($product->fresh()->retail_supplier_id);
    }

    public function test_heating_elements_follow_maitek_one_to_one_and_new_ones_are_created_hidden(): void
    {
        $category = Category::query()->create(['name' => 'ТЭНы', 'slug' => 'elektricheskie-teny-dlya-otopleniya', 'is_active' => true]);
        $brand = Brand::query()->create(['name' => 'СТЭН', 'slug' => 'sten', 'is_active' => true]);
        $product = Product::query()->create([
            'category_id' => $category->id, 'brand_id' => $brand->id,
            'name' => 'ТЭНБ - 3 - 1 1/2" - Ч с колпаком', 'slug' => 'tenb-3', 'sku' => 'TENB-3',
            'price' => 95, 'is_active' => true, 'is_archived' => false, 'in_stock' => true,
            'availability_status' => Product::AVAILABILITY_IN_STOCK,
        ]);
        $maitek = Supplier::query()->create(['code' => 'maitek-group', 'name' => 'Майтек Групп', 'is_active' => true]);
        $thermokraft = Supplier::query()->create(['code' => 'thermokraft', 'name' => 'Термокрафт', 'is_active' => true]);
        SupplierProduct::query()->create([
            'supplier_id' => $thermokraft->id, 'product_id' => $product->id, 'supplier_article' => 'TK-TENB-3',
            'price_byn' => 75, 'in_stock' => true, 'stock_status' => 'in_stock',
        ]);
        SupplierProduct::query()->create([
            'supplier_id' => $maitek->id, 'product_id' => $product->id, 'supplier_article' => 'tenb-3-1-12-c-s-kolpakom',
            'supplier_article_normalized' => 'tenb-3-1-12-c-s-kolpakom', 'price_byn' => 90, 'in_stock' => true, 'stock_status' => 'in_stock',
        ]);

        $this->csv = implode("\n", [
            'Модель/ Характеристика,,"ОПТ с НДС, *","РРЦ с НДС, *","ОПТ с НДС, BYN","РРЦ с НДС,BYN","Кол-во, шт","Гарантия, мес",Бренд,Страна,Краткое описание',
            ',"ТЭНБ - 3 - 1 1/2"" - Ч с колпаком",,,90.00,110,4,12,СТЭН,Россия,',
            ',"ТЭНБ - 18 - 1 1/2"" - Ч с колпаком",,,150.00,190,2,12,СТЭН,Россия,',
        ]);
        $this->runSync(['--create-new-teny' => true]);

        $product->refresh();
        $this->assertSame(110.0, (float) $product->price, 'Heating element price = Maitek RRP although Thermokraft buys cheaper.');
        $this->assertSame($maitek->id, (int) $product->retail_supplier_id);
        $this->assertSame(4, (int) DB::table('supplier_products')->where('supplier_id', $maitek->id)->where('product_id', $product->id)->value('stock_quantity'));

        $new = Product::query()->where('name', 'like', '%ТЭНБ - 18%')->first();
        $this->assertNotNull($new, 'A new heating element of the price gets a card.');
        $this->assertFalse((bool) $new->is_active, 'Hidden until a photo is added.');
        $this->assertSame(190.0, (float) $new->price);
    }

    /** A new command per run, as every scheduled run is a fresh process. */
    /** @param array<string, mixed> $options */
    private function runSync(array $options = []): void
    {
        $command = new class($this->csv) extends SyncMaitekGroupCommand
        {
            public function __construct(private string $csv)
            {
                parent::__construct();
            }

            protected function fetch(string $url): ?string
            {
                return str_contains($url, 'export?format=csv') ? $this->csv : '';
            }
        };
        $command->setLaravel($this->app);
        $this->app->make(Kernel::class)->registerCommand($command);

        $this->artisan('supplier:sync-maitek-group', ['--apply' => true, '--sync-retail-prices' => true, '--gid' => ['1']] + $options)
            ->assertSuccessful();
    }
}
