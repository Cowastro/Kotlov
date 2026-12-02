<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Suppliers\VanblantCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SyncVanblantCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_plamen_stock_comes_from_the_sheet_and_retail_from_the_shop(): void
    {
        $item = fn (string $id, string $slug, string $name, string $price) => '<div class="cols"><div class="product"><div class="image"><a href="https://pechibani.by/plamen/'.$slug.'/">'
            .'<img class="lazyATS" src="data:image/gif;base64,R0" data-src="https://pechibani.by/image/cache/'.$slug.'.jpg" /></a></div>'
            .'<div class="product-about"><div class="name"><a href="https://pechibani.by/plamen/'.$slug.'/">'.$name.'</a></div>'
            .'<div class="oct-cat-stock"><span class="stock-orange">Заканчивается</span></div>'
            .'<div class="price"><span class="pb-currency-amount">'.$price.'&nbsp;<span class="pb-byn-sign">BYN</span></span></div>'
            .'<div class="product-buttons"><a class="cart button-cart" onclick="addToCart(\''.$id.'\');">В корзину</a></div></div></div></div>';
        $page = '<html><body>'
            .$item('13590', 'plamen-tena-n', 'Plamen Tena N', '4 658')
            .$item('13583', 'plamen-slavonac-n', 'Plamen Slavonac N — чёрная', '5 534')
            .$item('2709', 'plamen-850-glas-bezhevaya', 'Plamen 850 Glas N — бежевая', '5 534')
            .$item('5148', 'plamen-tara', 'Plamen Tara', '2 803')
            .$item('13591', 'plamen-eco-35', 'Plamen Eco 35', '6 592')
            .'</body></html>';
        $csv = "\"\",ОПТ -20%\nфото,артикул,наименование,Мощность Max,\"размер, ВхШхГ\",\"РРЦ, бел. руб.\",магазин Каменногорская,магазин Победителей,магазин Независимости,товар на складе,ближайшая поставка\n"
            .",0.37440,ТENA N,12 Kw,,,,,,7+3 (резерв Ан),\n"
            .",0.31331,TARA,8 Kw,,,,,,12,\n"
            .",0.36765,ECO 35,13 Kw,,,,,,1,\n"
            .",0.23224,Печь отопительно-варочная TERMO 850 GLAS N (кремовый-левый),,,,,,,1+1 (резерв СГ),\n"
            .",0.32991,Печь отопительно-варочная SLOVANAC N  (белый-левый,,,,,,,1 (резерв СГ),\n";
        Http::fake([
            'pechibani.by/plamen/*' => Http::response($page),
            'docs.google.com/*' => Http::response($csv),
            '*' => Http::response('', 404),
        ]);

        $category = Category::query()->firstOrCreate(['slug' => 'pechi-kaminy'], ['name' => 'Печи-камины', 'parent_id' => 0, 'is_active' => true]);
        $brand = Brand::query()->create(['name' => 'Plamen', 'slug' => 'plamen', 'is_active' => true]);
        $card = fn (string $name, float $price) => Product::query()->create(['name' => $name, 'slug' => Str::slug($name), 'category_id' => $category->id,
            'brand_id' => $brand->id, 'price' => $price, 'is_active' => true]);
        $tena = $card('Печь-камин Plamen Tena N', 4700);
        $tara = $card('Печь-камин Plamen Tara', 2803);
        $taraGraphite = $card('Печь-камин Plamen Tara (графитовая)', 2803);
        $slavonacL = $card('Печь-камин Plamen Slavonac N (левый)', 5000);
        $slavonacR = $card('Печь-камин Plamen Slavonac N (правый)', 5000);
        $glasRight = $card('Печь-камин Plamen 850 Glas N (кремовый, правая)', 5534);

        // Лигмет resells the same stove: the card still takes the retail of pechibani.by.
        $ligmet = Supplier::query()->create(['code' => 'ligmet', 'name' => 'Лигмет', 'currency' => 'BYN', 'is_active' => true]);
        SupplierProduct::query()->create(['supplier_id' => $ligmet->id, 'product_id' => $tena->id, 'supplier_article' => 'L-1', 'price_byn' => 4000, 'stock_status' => 'in_stock']);

        $this->artisan('supplier:sync-vanblant')->expectsOutputToContain('metric.vanblant.linked=6')->assertSuccessful();
        $this->assertSame(0, SupplierProduct::query()->whereHas('supplier', fn ($q) => $q->where('code', 'vanblant'))->count());

        $this->artisan('supplier:sync-vanblant', ['--apply' => true])
            ->expectsOutputToContain('metric.vanblant.site_rows=5')
            ->expectsOutputToContain('metric.vanblant.sheet_rows=5')
            ->expectsOutputToContain('metric.vanblant.linked=6')
            ->assertSuccessful();
        $supplier = Supplier::query()->where('code', 'vanblant')->sole();
        $offer = fn (Product $p) => SupplierProduct::query()->where('supplier_id', $supplier->id)->where('product_id', $p->id)->sole();

        $this->assertSame(4658.0, (float) $tena->fresh()->price);
        $this->assertSame(['PB-13590', 'in_stock', 7, 3726.4], [$offer($tena)->supplier_article, $offer($tena)->stock_status, $offer($tena)->stock_quantity, (float) $offer($tena)->price_byn]);
        // «TARA» goes to the plain Tara; the graphite one gets the price of the model, no stock.
        $this->assertSame(['PB-5148', 12], [$offer($tara)->supplier_article, $offer($tara)->stock_quantity]);
        $this->assertSame(['PB-5148-c'.$taraGraphite->id, 'preorder'], [$offer($taraGraphite)->supplier_article, $offer($taraGraphite)->stock_status]);
        // Both sides of Slavonac take the shop price; the reserved white left one is no stock.
        $this->assertSame([5534.0, 5534.0], [(float) $slavonacL->fresh()->price, (float) $slavonacR->fresh()->price]);
        $this->assertSame('preorder', $offer($slavonacL)->stock_status);
        // The left 850 Glas N is not our right card: an unlinked offer with the shop price of the model.
        $this->assertSame('PB-2709', $offer($glasRight)->supplier_article);
        $this->assertSame('preorder', $offer($glasRight)->stock_status);
        $left = SupplierProduct::query()->where('supplier_id', $supplier->id)->where('supplier_article', '0.23224')->sole();
        $this->assertNull($left->product_id);
        $this->assertSame([1, 4427.2], [$left->stock_quantity, (float) $left->price_byn]);
        // Eco 35 is in the shop and on the sheet but not on our site: one unlinked offer with its stock.
        $eco = SupplierProduct::query()->where('supplier_id', $supplier->id)->where('supplier_article', 'PB-13591')->sole();
        $this->assertSame([null, 1, 5273.6], [$eco->product_id, $eco->stock_quantity, (float) $eco->price_byn]);

        // A second run does not duplicate offers.
        $count = SupplierProduct::query()->where('supplier_id', $supplier->id)->count();
        $this->artisan('supplier:sync-vanblant', ['--apply' => true])->assertSuccessful();
        $this->assertSame($count, SupplierProduct::query()->where('supplier_id', $supplier->id)->count());
    }

    public function test_missing_plamen_cards_are_created_once_and_linked_by_the_sync(): void
    {
        Category::query()->firstOrCreate(['slug' => 'pechi-kaminy'], ['name' => 'Печи-камины', 'parent_id' => 0, 'is_active' => true]);
        Brand::query()->create(['name' => 'Plamen', 'slug' => 'plamen', 'is_active' => true]);
        $file = 'database/data/plamen_vanblant_cards_2026.json';

        $this->artisan('supplier:vanblant-create', ['file' => $file])->expectsOutputToContain('metric.vanblant_create.created=9')->assertSuccessful();
        $this->assertSame(0, Product::query()->where('sku', 'like', 'PLAMEN-%')->count());
        $this->artisan('supplier:vanblant-create', ['file' => $file, '--apply' => true])
            ->expectsOutputToContain('metric.vanblant_create.created=9')
            ->expectsOutputToContain('metric.vanblant_create.missing_photos=0')
            ->assertSuccessful();
        $this->artisan('supplier:vanblant-create', ['file' => $file, '--apply' => true])->expectsOutputToContain('metric.vanblant_create.kept=9')->assertSuccessful();

        $eco = Product::query()->where('sku', 'PLAMEN-ECO-50')->sole();
        $this->assertSame(['Печь-камин Plamen Eco 50', 6592.0, true], [$eco->name, (float) $eco->price, (bool) $eco->is_active]);
        $this->assertFileExists(public_path($eco->images[0]));
        $this->assertStringNotContainsString('pechibani', mb_strtolower(json_encode([$eco->content, $eco->images], JSON_UNESCAPED_UNICODE)));
        $glas = Product::query()->where('sku', 'PLAMEN-850GLASN-CREAM-L')->sole();
        $this->assertSame(['model' => '850 glas', 'color' => 'cream', 'side' => 'L'], VanblantCatalog::modelKey($glas->name));

        Http::fake([
            'pechibani.by/plamen/*' => Http::response('<div class="product"><div class="name"><a href="https://pechibani.by/plamen/plamen-eco-50/">Plamen Eco 50</a></div>'
                .'<div class="price"><span class="pb-currency-amount">6 592&nbsp;</span></div><a onclick="addToCart(\'13589\');"></a></div>'),
            'docs.google.com/*' => Http::response("артикул,наименование,товар на складе\n0.36766,ECO 50,3\n0.23224,Печь отопительно-варочная TERMO 850 GLAS N (кремовый-левый),1+1 (резерв СГ)\n"),
        ]);
        $this->artisan('supplier:sync-vanblant', ['--apply' => true])->expectsOutputToContain('metric.vanblant.linked=2')->assertSuccessful();
        $offer = SupplierProduct::query()->where('product_id', $eco->id)->sole();
        $this->assertSame(['PB-13589', 3], [$offer->supplier_article, $offer->stock_quantity]);
        $this->assertSame(1, SupplierProduct::query()->where('product_id', $glas->id)->sole()->stock_quantity);
    }

    public function test_model_key_and_stock(): void
    {
        $this->assertSame(['model' => 'tena', 'color' => null, 'side' => null], VanblantCatalog::modelKey('ТENA N'));
        $this->assertSame(['model' => '850 glas', 'color' => 'cream', 'side' => 'L'], VanblantCatalog::modelKey('Печь отопительно-варочная TERMO 850 GLAS N (кремовый-левый)'));
        $this->assertSame(['model' => 'termo glas', 'color' => null, 'side' => 'R'], VanblantCatalog::modelKey('Печь-камин Plamen Termo Glas N (правый)'));
        $this->assertSame(['model' => 'slavonac', 'color' => 'white', 'side' => 'L'], VanblantCatalog::modelKey('SLOVANAC N  (белый-левый'));
        $this->assertSame(['model' => 'gala', 'color' => 'black', 'side' => null], VanblantCatalog::modelKey('GALA-черная эмаль'));
        $this->assertSame([7, 3], VanblantCatalog::stock('7+3 (резерв Ан)'));
        $this->assertSame([0, 1], VanblantCatalog::stock('1 (резерв СГ)'));
        $this->assertSame([12, 0], VanblantCatalog::stock('12'));
        $this->assertSame([0, 0], VanblantCatalog::stock(''));
    }
}
