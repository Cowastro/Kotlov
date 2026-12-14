<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EnrichTskAqualiderFullTest extends TestCase
{
    use RefreshDatabase;

    private ?int $productId = null;

    private const CARD = 'https://aqualider.by/p/vintovoy-skvazhinnyy-2-eco-vint-0-370-12580';

    protected function tearDown(): void
    {
        File::deleteDirectory(public_path('docs/tsk-nasosy'));
        File::deleteDirectory(public_path('img/products/tsk-nasosy/razmery'));
        if ($this->productId) {
            File::delete(glob(public_path('img/products/tsk-nasosy/aq-'.$this->productId.'-*')) ?: []);
        }
        parent::tearDown();
    }

    public function test_full_pass_takes_photos_specs_documents_and_drawings_and_keeps_existing_documents(): void
    {
        Storage::fake('local');
        $category = Category::query()->create(['name' => 'Скважинные насосы', 'slug' => 'skv-test', 'parent_id' => 0, 'is_active' => true]);
        $product = Product::query()->create(['category_id' => $category->id, 'is_active' => true, 'price' => 300, 'slug' => 'eco-vint-0',
            'name' => 'Насос UNIPUMP ECO VINT 0', 'content' => '<p>Есть описание</p>',
            'documents' => [['label' => 'Наш паспорт', 'url' => '/docs/own/passport.pdf']]]);
        $this->productId = $product->id;
        $supplier = Supplier::query()->create(['code' => 'tsk_nasosy', 'name' => 'ТСК Насосы', 'currency' => 'BYN', 'is_active' => true]);
        DB::table('supplier_products')->insert(['supplier_id' => $supplier->id, 'product_id' => $product->id, 'supplier_article' => '12580',
            'supplier_article_normalized' => '12580', 'price' => 280, 'currency' => 'BYN', 'price_byn' => 280, 'in_stock' => true,
            'created_at' => now(), 'updated_at' => now()]);

        $png = $this->png(900, 520);
        Http::fake([
            'https://aqualider.by/sitemap.xml' => Http::response('<urlset><url><loc>'.self::CARD.'</loc></url></urlset>'),
            self::CARD => Http::response($this->card()),
            'https://aqualider.by/static/products/*' => Http::response($this->png(800, 800), 200, ['Content-Type' => 'image/png']),
            // dddd… is the same file as cccc… under another address.
            'https://aqualider.by/static/document-archive/*' => fn ($request) => Http::response('%PDF-1.4 '.str_replace('dddd', 'cccc', substr(basename($request->url()), 0, 8)), 200, ['Content-Type' => 'application/pdf']),
            'https://aqualider.by/api/grafik*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
            'https://aqualider.by/static/razmery/*' => Http::response($png, 200, ['Content-Type' => 'image/webp']),
        ]);

        $this->artisan('supplier:enrich-tsk-nasosy', ['--full' => true, '--apply' => true, '--sleep' => 0, '--skip-ai' => true])
            ->expectsOutputToContain('metric.tsk_enrich.documents=5')
            ->assertSuccessful();

        $product->refresh();
        $this->assertCount(1, $product->images);
        $this->assertEquals([
            ['label' => 'Наш паспорт', 'url' => '/docs/own/passport.pdf'],
            ['label' => 'Сертификат соответствия ECO VINT (PDF)', 'url' => '/docs/tsk-nasosy/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.pdf'],
            ['label' => 'Инструкция по эксплуатации UNIPUMP ESO VINT 0 (PDF)', 'url' => '/docs/tsk-nasosy/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.pdf'],
            ['label' => 'Декларация о соответствии 1 (PDF)', 'url' => '/docs/tsk-nasosy/cccccccccccccccccccccccccccccccc.pdf'],
            ['label' => 'Декларация о соответствии 1, файл 2 (PDF)', 'url' => '/docs/tsk-nasosy/eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.pdf'],
            ['label' => 'Инструкция UNIPUMP серии UPC (new) (PDF)', 'url' => '/docs/tsk-nasosy/ffffffffffffffffffffffffffffffff.pdf'],
        ], $product->documents);
        $this->assertSame(['График напора и расхода', 'Габаритные размеры'], array_column($product->drawings, 'label'));
        $this->assertFileExists(public_path(ltrim($product->drawings[1]['url'], '/')));
        $this->assertSame(2, DB::table('product_attribute_values')->where('product_id', $product->id)->count());
        $this->assertSame('<p>Есть описание</p>', $product->content);

        // The card is done: the next pass skips it without a request.
        Http::fake();
        $this->artisan('supplier:enrich-tsk-nasosy', ['--full' => true, '--apply' => true, '--sleep' => 0, '--skip-ai' => true])
            ->expectsOutputToContain('metric.tsk_enrich.skipped_done=1')->assertSuccessful();

        $this->get('/skv-test/eco-vint-0')->assertOk()->assertSee('Размеры и графики')->assertSee('Габаритные размеры');
    }

    public function test_a_partial_download_keeps_the_documents_the_card_already_has_and_is_retried(): void
    {
        Storage::fake('local');
        $category = Category::query()->create(['name' => 'Скважинные насосы', 'slug' => 'skv-test', 'parent_id' => 0, 'is_active' => true]);
        $before = [['label' => 'Инструкция (PDF)', 'url' => '/docs/tsk-nasosy/old.pdf']];
        $product = Product::query()->create(['category_id' => $category->id, 'is_active' => true, 'price' => 300, 'slug' => 'eco-vint-0',
            'name' => 'Насос UNIPUMP ECO VINT 0', 'content' => '<p>Есть описание</p>', 'documents' => $before]);
        $this->productId = $product->id;
        $supplier = Supplier::query()->create(['code' => 'tsk_nasosy', 'name' => 'ТСК Насосы', 'currency' => 'BYN', 'is_active' => true]);
        DB::table('supplier_products')->insert(['supplier_id' => $supplier->id, 'product_id' => $product->id, 'supplier_article' => '12580',
            'supplier_article_normalized' => '12580', 'price' => 280, 'currency' => 'BYN', 'price_byn' => 280, 'in_stock' => true,
            'created_at' => now(), 'updated_at' => now()]);
        Http::fake([
            'https://aqualider.by/sitemap.xml' => Http::response('<urlset><url><loc>'.self::CARD.'</loc></url></urlset>'),
            self::CARD => Http::response($this->card()),
            'https://aqualider.by/static/products/*' => Http::response($this->png(800, 800), 200, ['Content-Type' => 'image/png']),
            'https://aqualider.by/static/document-archive/aaaa*' => Http::response('%PDF-1.4 a', 200, ['Content-Type' => 'application/pdf']),
            'https://aqualider.by/static/document-archive/*' => Http::response('gateway timeout', 504),
            'https://aqualider.by/api/grafik*' => Http::response($this->png(900, 520), 200, ['Content-Type' => 'image/png']),
            'https://aqualider.by/static/razmery/*' => Http::response($this->png(900, 520), 200, ['Content-Type' => 'image/webp']),
        ]);

        $this->artisan('supplier:enrich-tsk-nasosy', ['--full' => true, '--apply' => true, '--sleep' => 0, '--skip-ai' => true])
            ->expectsOutputToContain('metric.tsk_enrich.files_incomplete=1')->assertSuccessful();
        $this->assertEquals($before, $product->fresh()->documents);
        $this->assertCount(2, $product->fresh()->drawings, 'complete drawings are still saved');

        // A chart saved before the mark was painted over is cleaned on the next run.
        $chart = public_path(ltrim(collect($product->fresh()->drawings)->first(fn ($d) => str_contains($d['url'], 'grafik-'))['url'], '/'));
        $marked = imagecreatetruecolor(1800, 1040);
        imagefill($marked, 0, 0, imagecolorallocate($marked, 255, 255, 255));
        imagefilledrectangle($marked, 1585, 62, 1745, 90, imagecolorallocate($marked, 195, 202, 211));
        imagepng($marked, $chart);

        $this->artisan('supplier:enrich-tsk-nasosy', ['--full' => true, '--apply' => true, '--sleep' => 0, '--skip-ai' => true])
            ->expectsOutputToContain('metric.tsk_enrich.skipped_done=0')->assertSuccessful();
        $this->assertSame(0xFFFFFF, imagecolorat(imagecreatefrompng($chart), 1660, 75) & 0xFFFFFF);
    }

    public function test_a_file_too_large_to_keep_is_skipped_and_the_rest_is_saved(): void
    {
        Storage::fake('local');
        $category = Category::query()->create(['name' => 'Скважинные насосы', 'slug' => 'skv-test', 'parent_id' => 0, 'is_active' => true]);
        $before = [['label' => 'Инструкция (PDF)', 'url' => '/docs/tsk-nasosy/old.pdf']];
        $product = Product::query()->create(['category_id' => $category->id, 'is_active' => true, 'price' => 300, 'slug' => 'eco-vint-0',
            'name' => 'Насос UNIPUMP ECO VINT 0', 'content' => '<p>Есть описание</p>', 'documents' => $before]);
        $this->productId = $product->id;
        $supplier = Supplier::query()->create(['code' => 'tsk_nasosy', 'name' => 'ТСК Насосы', 'currency' => 'BYN', 'is_active' => true]);
        DB::table('supplier_products')->insert(['supplier_id' => $supplier->id, 'product_id' => $product->id, 'supplier_article' => '12580',
            'supplier_article_normalized' => '12580', 'price' => 280, 'currency' => 'BYN', 'price_byn' => 280, 'in_stock' => true,
            'created_at' => now(), 'updated_at' => now()]);
        Http::fake([
            'https://aqualider.by/sitemap.xml' => Http::response('<urlset><url><loc>'.self::CARD.'</loc></url></urlset>'),
            self::CARD => Http::response($this->card()),
            'https://aqualider.by/static/products/*' => Http::response($this->png(800, 800), 200, ['Content-Type' => 'image/png']),
            'https://aqualider.by/static/document-archive/aaaa*' => Http::response('%PDF-1.4 a', 200, ['Content-Type' => 'application/pdf']),
            // bbbb… is a 67 MB catalogue: only its size is asked, it is never downloaded.
            'https://aqualider.by/static/document-archive/bbbb*' => fn ($request) => $request->method() === 'HEAD'
                ? Http::response('', 200, ['Content-Type' => 'application/pdf', 'Content-Length' => (string) (67 * 1024 * 1024)])
                : Http::response('must not be downloaded', 500),
            'https://aqualider.by/static/document-archive/*' => Http::response('%PDF-1.4 other', 200, ['Content-Type' => 'application/pdf']),
            'https://aqualider.by/api/grafik*' => Http::response($this->png(900, 520), 200, ['Content-Type' => 'image/png']),
            'https://aqualider.by/static/razmery/*' => Http::response($this->png(900, 520), 200, ['Content-Type' => 'image/webp']),
        ]);

        $this->artisan('supplier:enrich-tsk-nasosy', ['--full' => true, '--apply' => true, '--sleep' => 0, '--skip-ai' => true])
            ->expectsOutputToContain('metric.tsk_enrich.files_skipped=1')
            ->expectsOutputToContain('metric.tsk_enrich.files_incomplete=0')->assertSuccessful();
        $urls = array_column($product->fresh()->documents, 'url');
        $this->assertContains('/docs/tsk-nasosy/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.pdf', $urls);
        $this->assertNotContains('/docs/tsk-nasosy/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.pdf', $urls);
        Http::assertNotSent(fn ($request) => $request->method() === 'GET' && str_contains($request->url(), 'bbbbbbbb'));

        $this->artisan('supplier:enrich-tsk-nasosy', ['--full' => true, '--apply' => true, '--sleep' => 0, '--skip-ai' => true])
            ->expectsOutputToContain('metric.tsk_enrich.skipped_done=1')->assertSuccessful();
    }

    public function test_the_supplier_mark_is_painted_over_on_the_chart_and_grid_lines_stay(): void
    {
        $image = imagecreatetruecolor(1800, 1040);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imageline($image, 1550, 40, 1550, 900, imagecolorallocate($image, 232, 236, 241));
        imagefilledrectangle($image, 1585, 62, 1745, 90, imagecolorallocate($image, 195, 202, 211));
        ob_start();
        imagepng($image);

        $clean = imagecreatefromstring(app(\App\Console\Commands\EnrichTskNasosyCommand::class)->withoutChartWatermark((string) ob_get_clean()));
        $this->assertSame(0xFFFFFF, imagecolorat($clean, 1660, 75) & 0xFFFFFF);
        $this->assertSame(0xE8ECF1, imagecolorat($clean, 1550, 75) & 0xFFFFFF);
    }

    private function card(): string
    {
        return <<<'HTML'
<html><head><script type="application/ld+json">{"@type":"Product","name":"ECO VINT 0","sku":"12580","image":["https://aqualider.by/static/products/1-md.webp"]}</script></head><body>
<div class="aq-gallery__big"><label class="aq-gallery__slide"><img src="https://aqualider.by/static/products/1-md.webp" alt=""/></label></div>
<div class="aq-zoom"><div class="aq-zoom__stage"><img class="aq-zoom__img" src="https://aqualider.by/static/products/1-lg.webp" alt=""/></div></div>
<div class="tr-product__props"><dl><dt>Максимальный напор, м</dt><dd>52</dd><dt>Длина кабеля, м</dt><dd>20</dd></dl></div>
<div class="aq-tabs__pane aq-tabs__pane--desc"><div class="aq-text"><p>Погружной насос.</p></div></div><div class="aq-tabs__pane aq-tabs__pane--docs"><div class="aq-docs">
<a href="/p/x/dokumenty?file=https%3A%2F%2Faqualider.by%2Fstatic%2Fdocument-archive%2Faaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.pdf" download="" class="aq-doc" aria-busy="false"><i>PDF</i><span>Nasosy-pogruzhnye-skvazhinnye-ECO-VINT-Sertifikat-sootvetstviya</span></a>
<a href="/p/x/dokumenty?file=https%3A%2F%2Faqualider.by%2Fstatic%2Fdocument-archive%2Fbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.pdf" download="" class="aq-doc" aria-busy="false"><i>PDF</i><span>Instruktsiya-UNIPUMP-serii-ESO-VINT-0_V2312</span></a>
<a href="/p/x/dokumenty?file=https%3A%2F%2Faqualider.by%2Fstatic%2Fdocument-archive%2Fcccccccccccccccccccccccccccccccc.pdf" download="" class="aq-doc" aria-busy="false"><i>PDF</i><span>Декларация о соответствии_1</span></a>
<a href="/p/x/dokumenty?file=https%3A%2F%2Faqualider.by%2Fstatic%2Fdocument-archive%2Fdddddddddddddddddddddddddddddddd.pdf" download="" class="aq-doc" aria-busy="false"><i>PDF</i><span>Декларация о соответствии_1</span></a>
<a href="/p/x/dokumenty?file=https%3A%2F%2Faqualider.by%2Fstatic%2Fdocument-archive%2Feeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.pdf" download="" class="aq-doc" aria-busy="false"><i>PDF</i><span>Декларация о соответствии_1</span></a>
<a href="/p/x/dokumenty?file=https%3A%2F%2Faqualider.by%2Fstatic%2Fdocument-archive%2Fffffffffffffffffffffffffffffffff.pdf" download="" class="aq-doc" aria-busy="false"><i>PDF</i><span>Инструкция UNIPUMP серии UPC (new)</span></a>
</div></div><div class="aq-tabs__pane aq-tabs__pane--razmery"><div class="aq-razmery">
<img src="/api/grafik?art=12580&amp;v=768ddacc15&amp;o=3" alt="График напора и расхода: ECO VINT 0" class="grafik__kartinka"/>
<img src="https://aqualider.by/static/razmery/1791676983199-744e5faa.webp" alt="Размеры: ECO VINT 0" loading="lazy"/>
</div></div><div class="aq-tabs__pane aq-tabs__pane--payment"></div></body></html>
HTML;
    }

    private function png(int $w, int $h): string
    {
        $image = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
