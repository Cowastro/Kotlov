<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Suppliers\KiperCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CreateKiperCardsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '<html><head><meta property="og:image" content="https://www.kiper.by/upload/iblock/2a7/abc/Kiper-Power-Smart-RT-1000.png"></head><body>'
        .'<h1>ИБП Kiper Power Smart RT 1000 (1000VA/600W)</h1>'
        .'<div class="item_slider"><ul class="slides"><li id="photo-0"><a href="/upload/iblock/2a7/abc/Kiper-Power-Smart-RT-1000.png"><img></a></li>'
        .'<li id="photo-1"><a href="/upload/iblock/878/def/UPS-Kiper-Power-Smart-RT-1000-Rear.jpg"><img></a></li></ul></div>'
        .'<div class="item_slider flex"><ul class="slides"><li><a href="/upload/iblock/2a7/abc/Kiper-Power-Smart-RT-1000.png"></a></li></ul></div>'
        .'<div class="preview_text">UPS Kiper Power Smart RT 1000 &#40;1000VA/600W&#41;<br /> ИБП для газовых котлов и насосных групп с внешним АКБ.</div>'
        .'<ul class="tabs_content"><li class="current"><div class="detail_text">Источник бесперебойного питания <b>Kiper Power Smart RT 1000</b><br>- Чистая синусоида на выходе<br></div> </li>'
        .'<li><table class="props_list"><tr><td class="char_name"><span>Артикул</span></td><td class="char_value"><span> 8930 </span></td></tr>'
        .'<tr><td class="char_name"><span>Форма выходного напряжения</span></td><td class="char_value"><span> Чистая синусоида </span></td></tr>'
        .'<tr><td class="char_name"><span>Мощность, ВА</span></td><td class="char_value"><span> 1000 </span></td></tr>'
        .'<tr><td class="char_name"><span>Cрок службы</span></td><td class="char_value"><span> ~ 12лет </span></td></tr>'
        .'<tr><td class="char_name"><span>Типоразмер батареи (bat_type)</span></td><td class="char_value"><span> 12_65 </span></td></tr></table></li></ul></body></html>';

    public function test_page_gives_gallery_texts_and_specs_without_the_supplier_article(): void
    {
        $page = KiperCatalog::parsePage(self::PAGE);

        $this->assertSame('ИБП Kiper Power Smart RT 1000 (1000VA/600W)', $page['title']);
        $this->assertSame([
            'https://www.kiper.by/upload/iblock/2a7/abc/Kiper-Power-Smart-RT-1000.png',
            'https://www.kiper.by/upload/iblock/878/def/UPS-Kiper-Power-Smart-RT-1000-Rear.jpg',
        ], $page['images']);
        $this->assertStringContainsString('ИБП для газовых котлов', $page['preview']);
        $this->assertStringContainsString('- Чистая синусоида на выходе', $page['description']);
        $this->assertSame(['Форма выходного напряжения' => 'Чистая синусоида', 'Мощность, ВА' => '1000', 'Срок службы' => '~ 12лет'], $page['specs']);
    }

    public function test_g_energy_batteries_and_a_wrong_price_link_fixed_by_hand(): void
    {
        $image = imagecreatetruecolor(500, 500);
        imagefilledrectangle($image, 80, 40, 420, 460, imagecolorallocate($image, 90, 200, 60));
        imagefilledrectangle($image, 0, 0, 500, 30, imagecolorallocate($image, 30, 30, 30));
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        Http::fake([
            'www.kiper.by/upload/*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
            'www.kiper.by/catalog/g-energy/*' => Http::response(self::PAGE),
            'www.kiper.by/catalog/ups-smart/ibp-kiper-power-smart-universal-1500-1500va-1000w/' => Http::response(self::PAGE),
            '*' => Http::response('', 404),
        ]);
        Category::query()->firstOrCreate(['slug' => 'istochniki-besperebojnogo-pitaniya'], ['name' => 'ИБП', 'parent_id' => 0, 'is_active' => true]);
        $supplier = Supplier::query()->create(['code' => 'kiper', 'name' => 'ООО «Кипер Трэйд»', 'is_active' => true]);
        $offer = fn (string $article, string $name, string $url, float $retail) => SupplierProduct::query()->create([
            'supplier_id' => $supplier->id, 'supplier_article' => $article, 'supplier_article_normalized' => $article, 'supplier_name' => $name,
            'source_url' => $url, 'price_byn' => $retail * 0.9, 'in_stock' => true, 'stock_status' => 'in_stock', 'match_status' => 'unmatched',
            'last_stock_synced_at' => now(), 'last_synced_at' => now(),
            // Saved before G-energy was a brand of the price: no family in the row.
            'raw' => ['retail' => $retail, 'family' => '', 'model' => '', 'section' => 'Аккумуляторные батареи промышленные AGM & GEL', 'description' => ''],
        ]);
        $offer('7746', 'Аккумуляторная батарея G-energy 12-7', 'https://www.kiper.by/catalog/g-energy/akkumulyatornaya-batareya-g-energy-12-7/', 26.4);
        $offer('8934', 'Источник бесперебойного питания Kiper Power Smart Universal 1500 (1500VA/1000W)',
            'https://www.kiper.by/catalog/ups-smart/ibp-kiper-power-smart-universal-1500-1500va-900w/', 636);

        $this->artisan('supplier:kiper-create', ['--apply' => true, '--only' => '7746,8934',
            '--page' => ['8934=https://www.kiper.by/catalog/ups-smart/ibp-kiper-power-smart-universal-1500-1500va-1000w/']])
            ->expectsOutputToContain('metric.kiper_create.created=2')
            ->expectsOutputToContain('metric.kiper_create.errors=0')
            ->assertSuccessful();
        $battery = Product::query()->where('sku', 'KIPER-7746')->sole();
        $this->assertSame(['G-energy', 26.4], [$battery->brand?->name, (float) $battery->price]);
        $ups = Product::query()->where('sku', 'KIPER-8934')->sole();
        $this->assertSame('https://www.kiper.by/catalog/ups-smart/ibp-kiper-power-smart-universal-1500-1500va-1000w/', $ups->content_source_url);
        foreach ([$battery, $ups] as $card) {
            foreach ((array) $card->images as $path) {
                @unlink(public_path($path));
            }
        }
    }

    public function test_cards_are_made_for_offers_without_a_card_but_never_twice_for_a_model(): void
    {
        $image = imagecreatetruecolor(500, 500);
        imagefilledrectangle($image, 80, 40, 420, 460, imagecolorallocate($image, 90, 200, 60));
        imagefilledrectangle($image, 0, 0, 500, 30, imagecolorallocate($image, 30, 30, 30));
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        Http::fake([
            'www.kiper.by/upload/*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
            'www.kiper.by/catalog/ups-smart/*' => Http::response(self::PAGE),
            '*' => Http::response('', 404),
        ]);
        $category = Category::query()->firstOrCreate(['slug' => 'istochniki-besperebojnogo-pitaniya'], ['name' => 'ИБП', 'parent_id' => 0, 'is_active' => true]);
        $supplier = Supplier::query()->create(['code' => 'kiper', 'name' => 'ООО «Кипер Трэйд»', 'is_active' => true]);
        $security = Brand::query()->create(['name' => 'Security Power', 'slug' => 'security-power', 'is_active' => true]);
        Product::query()->create(['name' => 'Аккумуляторная батарея (АКБ) для ИБП 65А/h (Security Power SPL 12-65)', 'slug' => 'spl-12-65',
            'category_id' => $category->id, 'brand_id' => $security->id, 'price' => 300, 'is_active' => true, 'is_archived' => false]);
        $offer = fn (string $article, string $name, string $url, float $retail, string $family, string $model) => SupplierProduct::query()->create([
            'supplier_id' => $supplier->id, 'supplier_article' => $article, 'supplier_article_normalized' => $article, 'supplier_name' => $name,
            'source_url' => $url, 'price_byn' => $retail * 0.9, 'in_stock' => true, 'stock_status' => 'in_stock', 'match_status' => 'unmatched',
            'last_stock_synced_at' => now(), 'last_synced_at' => now(),
            'raw' => ['retail' => $retail, 'family' => $family, 'model' => $model, 'section' => 'Источники бесперебойного питания (ИБП) (UPS)', 'description' => ''],
        ]);
        $offer('8930', 'Источник бесперебойного питания Kiper Power Smart RT 1000 (1000VA/600W)',
            'https://www.kiper.by/catalog/ups-smart/ibp-kiper-power-smart-rt-1000-1000va-600w/', 480, 'kiper', 'SMARTRT1000');
        $offer('7745', 'Аккумуляторная батарея Security Power SPL 12-65 12V/65Ah',
            'https://www.kiper.by/catalog/security-power-spl/spl-12-65/', 306, 'security_power', 'SPL12-65');

        $this->artisan('supplier:kiper-create')
            ->expectsOutputToContain('audit.kiper_create.offer=8930:kiper:smartrt1000')
            ->expectsOutputToContain('audit.kiper_create.card_exists=7745:')
            ->assertSuccessful();
        $this->assertSame(0, Product::query()->where('sku', 'like', 'KIPER-%')->count());

        $this->artisan('supplier:kiper-create', ['--apply' => true])
            ->expectsOutputToContain('metric.kiper_create.created=1')
            ->assertSuccessful();
        $card = Product::query()->where('sku', 'KIPER-8930')->sole();
        $this->assertSame([$category->id, 480.0, true], [$card->category_id, (float) $card->price, (bool) $card->is_active]);
        $this->assertSame('Kiper', $card->brand?->name);
        $this->assertNotEmpty($card->imagePaths());
        $this->assertSame($card->id, (int) SupplierProduct::query()->where('supplier_article_normalized', '8930')->value('product_id'));
        $specs = collect($card->specs)->pluck('value', 'key');
        $this->assertSame('1000', (string) $specs['Мощность, ВА']);
        $this->assertArrayNotHasKey('Артикул', $specs->all());

        // A second run finds the card it made.
        $this->artisan('supplier:kiper-create', ['--apply' => true])->expectsOutputToContain('metric.kiper_create.created=0')->assertSuccessful();
        foreach ((array) $card->images as $path) {
            @unlink(public_path($path));
        }
    }
}
