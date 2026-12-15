<?php

namespace Tests\Feature;

use App\Console\Commands\Concerns\ScrapesAqualiderCard;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TskArticlePhotoTest extends TestCase
{
    use RefreshDatabase;

    public function test_generic_site_open_graph_icon_is_not_a_product_photo(): void
    {
        $reader = new class
        {
            use ScrapesAqualiderCard;

            public function photos(string $html): array
            {
                return $this->productPhotoUrls($html);
            }
        };
        $html = '<meta property="og:image" content="https://aqualider.by/static/icon.png">'
            .'<script type="application/ld+json">{"@type":"Product","sku":"GM-5-V"}</script>';
        $this->assertSame([], $reader->photos($html));
        $this->assertSame(['https://aqualider.by/static/products/tank.jpg'], $reader->photos($html
            .'<img class="aq-zoom__img" src="https://aqualider.by/static/products/tank.jpg">'));
    }

    public function test_login_response_is_an_access_error_and_is_not_repeated_for_every_card(): void
    {
        $category = Category::create(['name' => 'Тест', 'slug' => 'login-photo-test', 'is_active' => true]);
        $supplier = Supplier::create(['code' => 'tsk_nasosy', 'name' => 'ТСК', 'is_active' => true]);
        foreach (['LOGIN-1', 'LOGIN-2'] as $article) {
            $card = Product::create(['category_id' => $category->id, 'name' => $article, 'slug' => strtolower($article), 'price' => 10]);
            SupplierProduct::create(['supplier_id' => $supplier->id, 'product_id' => $card->id,
                'supplier_article' => $article, 'match_status' => 'matched']);
        }
        Http::preventStrayRequests();
        Http::fake(['https://aqualider.by/sitemap.xml' => Http::response('<urlset/>'),
            'https://aqualider.by/search*' => Http::response('<title>Вход — поставщик</title>')]);
        $this->artisan('supplier:enrich-tsk-nasosy', ['--images-only' => true, '--apply' => true, '--sleep' => 0])
            ->expectsOutputToContain('Public supplier search unavailable or requires authorization')->assertFailed();
        $this->assertCount(1, Http::recorded(fn ($request) => str_contains($request->url(), '/search?')));
        $this->assertNull(Product::where('slug', 'login-1')->first()->images);
        $this->assertNull(Product::where('slug', 'login-2')->first()->images);
    }

    public function test_full_alphanumeric_article_downloads_photos_only_and_rejects_another_sku(): void
    {
        $category = Category::create(['name' => 'КИП', 'slug' => 'tsk-photo-test', 'is_active' => true]);
        $supplier = Supplier::create(['code' => 'tsk_nasosy', 'name' => 'ТСК', 'is_active' => true]);
        $cards = [];
        foreach (['RIM-0006-800415', 'WRONG-800415', 'FALLBACK/0042'] as $i => $article) {
            $card = Product::create(['category_id' => $category->id, 'name' => 'Термоманометр '.$article,
                'slug' => 'tsk-test-'.$i, 'price' => 27.31, 'is_active' => false, 'content' => '<p>Наш текст</p>']);
            SupplierProduct::create(['supplier_id' => $supplier->id, 'product_id' => $card->id,
                'supplier_article' => $article, 'match_status' => 'matched', 'price_byn' => 21.28,
                'stock_quantity' => 10, 'in_stock' => true]);
            $cards[] = $card;
        }
        $image = imagecreatetruecolor(640, 640);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);
        Http::preventStrayRequests();
        Http::fake([
            'https://aqualider.by/sitemap.xml' => Http::response('<urlset><url><loc>https://aqualider.by/p/termomanometr-radialnyy-rim-0006-800415</loc></url><url><loc>https://aqualider.by/p/termomanometr-wrong-800415</loc></url></urlset>'),
            'https://aqualider.by/search*' => Http::response('<table><tr><td><button aria-label="Скопировать артикул FALLBACK/0042">FALLBACK/0042</button><a href="/p/fallback-synthetic-0042">Товар</a></td></tr><tr><td><button aria-label="Скопировать артикул OTHER">OTHER</button><a href="/p/other-search-result">Чужой</a></td></tr></table>'),
            'https://aqualider.by/p/fallback-synthetic-0042' => Http::response('<script type="application/ld+json">'.json_encode(['@type' => 'Product', 'sku' => 'FALLBACK/0042', 'image' => ['https://aqualider.by/static/products/photo.png']]).'</script>'),
            'https://aqualider.by/p/*' => Http::response('<script type="application/ld+json">'.json_encode([
                '@type' => 'Product', 'name' => 'Термоманометр', 'sku' => 'RIM-0006-800415',
                'image' => ['https://aqualider.by/static/products/photo.png'],
                'description' => 'Не заменять наш текст',
            ]).'</script>'),
            'https://aqualider.by/static/products/photo.png' => Http::response($bytes, 200, ['Content-Type' => 'image/png']),
        ]);
        try {
            // One candidate has a confirmed full SKU; another page suffix is not proof of identity.
            $this->artisan('supplier:enrich-tsk-nasosy', ['--images-only' => true, '--apply' => true, '--sleep' => 0])
                ->expectsOutputToContain('[article mismatch] WRONG-800415')->assertFailed();
            $good = $cards[0]->fresh();
            $this->assertCount(1, $good->images);
            $this->assertFileExists(public_path($good->images[0]));
            $this->assertEmpty($cards[1]->fresh()->images);
            $this->assertCount(1, $cards[2]->fresh()->images);
            Http::assertNotSent(fn ($request) => str_contains($request->url(), '/p/other-search-result'));
            foreach ($cards as $card) {
                $card->refresh();
                $this->assertSame(27.31, (float) $card->price);
                $this->assertSame('<p>Наш текст</p>', $card->content);
                $this->assertFalse($card->is_active);
                $this->assertSame(10, $card->supplierProducts()->first()->stock_quantity);
                $this->assertSame(21.28, (float) $card->supplierProducts()->first()->price_byn);
            }
            $this->assertSame(0, DB::table('product_attribute_values')->whereIn('product_id', array_map(fn ($card) => $card->id, $cards))->count());
        } finally {
            foreach ($cards as $card) {
                foreach ($card->fresh()->images ?: [] as $path) {
                    File::delete(public_path($path));
                }
            }
        }
    }
}
