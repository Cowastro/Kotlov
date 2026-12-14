<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class SyncKiperCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = Category::query()->create(['parent_id' => 0, 'name' => 'ИБП', 'slug' => 'istochniki-besperebojnogo-pitaniya', 'is_active' => true]);
        $this->file = $this->price([
            ['8023', 'Аккумуляторная батарея Security Power SPL 12-100 12V/100Ah', 456, 432, 410.4, '****'],
            ['7745', 'Аккумуляторная батарея Security Power SPL 12-65 12V/65Ah', 306, 290, 275.4, '*'],
            ['8898', 'Аккумуляторная батарея Security Power SPL 12-55 12V/55Ah', ' ', ' ', ' ', ' '],
            ['7460', 'Аккумуляторная батарея Security Power SP 12-7 12V/7Ah', 32.4, 30.8, 29.16, '*****'],
            ['8001', 'Аккумуляторная батарея Security Power SP 12-7 F2 12V/7Ah', 33, 31, 30, '*****'],
            ['8925', 'Стабилизатор напряжения Kiper Power Slim 1000 LCD (1000VA/600W)', 102, 96.9, 91.8, ''],
        ]);
    }

    public function test_audit_links_cards_by_model_and_lists_unlinked_batteries_without_saving(): void
    {
        $spl100 = $this->card('Аккумуляторная батарея (АКБ) для ИБП 100А/h (Security Power SPL 12-100)', 'spl-12-100');
        $spl65 = $this->card('Аккумуляторная батарея (АКБ) для ИБП 65А/h (Security Power SPL 12-65)', 'spl-12-65');
        $sp7 = $this->card('Аккумулятор Security Power SP 12-7', 'sp-12-7');
        $spl55 = $this->card('Аккумуляторная батарея Security Power SPL 12-55', 'spl-12-55');
        $ventura = $this->card('Аккумуляторная батарея (АКБ) для ИБП 65А/h (Ventura GPL12-65)', 'ventura-65');

        $linksBefore = SupplierProduct::query()->count();
        Artisan::call('supplier:sync-kiper', ['--file' => $this->file, '--audit' => true, '--unlinked' => true]);
        $out = Artisan::output();

        $this->assertStringContainsString(":8023:spl12-100:{$spl100->id}:spl-12-100:model_key", $out);
        $this->assertStringContainsString(":7745:spl12-65:{$spl65->id}:spl-12-65:model_key", $out);
        // «SP 12-7» and «SP 12-7 F2» both fit the card without a terminal: neither is linked by the model alone.
        $this->assertStringContainsString(':7460:sp12-7:0:-:ambiguous_card', $out);
        $this->assertStringContainsString(':8898:spl12-55:0:-:no_price', $out);
        $this->assertStringContainsString("audit.kiper.unlinked={$spl100->id}:spl-12-100:active:security_power:8023", $out);
        $this->assertStringContainsString("audit.kiper.unlinked={$ventura->id}:ventura-65:active:other:-", $out);
        $this->assertStringContainsString("audit.kiper.unlinked={$sp7->id}:sp-12-7:active:security_power:", $out);
        $this->assertStringContainsString("audit.kiper.unlinked={$spl55->id}:spl-12-55:active:security_power:-", $out);
        $this->assertStringContainsString('metric.kiper.matched=2', $out);
        // Every audit line passes the whitelist of the server workflow (nothing else leaves the server).
        foreach (preg_split('/\R/', trim($out)) as $line) {
            $this->assertMatchesRegularExpression('/^(metric\.kiper\.[a-z_]+=[0-9]+'
                .'|audit\.kiper\.row=[a-z0-9-]+:[0-9]+:[a-z0-9-]+:[0-9]+:[a-z0-9._(),-]+:[a-z_]+'
                .'|audit\.kiper\.unlinked=[0-9]+:[a-z0-9._(),-]+:(active|hidden):[a-z_]+:[0-9-]+)$/', $line);
        }
        $this->assertSame($linksBefore, SupplierProduct::query()->count());
        $this->assertNull(Supplier::query()->where('code', 'kiper')->first());
    }

    public function test_apply_saves_dealer_cost_and_stock_and_closes_rows_gone_from_the_price(): void
    {
        $spl100 = $this->card('Аккумуляторная батарея (АКБ) для ИБП 100А/h (Security Power SPL 12-100)', 'spl-12-100');
        $slim = $this->card('Стабилизатор напряжения Kiper Power Slim 1000', 'kiper-slim-1000', 'Kiper');
        $this->card('Аккумуляторная батарея Security Power SPL 12-55', 'spl-12-55');

        $this->artisan('supplier:sync-kiper', ['--file' => $this->file, '--apply' => true])->assertSuccessful();

        $supplier = Supplier::query()->where('code', 'kiper')->firstOrFail();
        $battery = SupplierProduct::query()->where('supplier_id', $supplier->id)->where('supplier_article_normalized', '8023')->firstOrFail();
        $this->assertSame($spl100->id, (int) $battery->product_id);
        $this->assertSame(410.4, (float) $battery->price_byn);
        $this->assertTrue((bool) $battery->in_stock);
        $this->assertSame('В наличии (менее 500 шт.)', $battery->stock_text);
        $stabilizer = SupplierProduct::query()->where('supplier_article_normalized', '8925')->firstOrFail();
        $this->assertSame($slim->id, (int) $stabilizer->product_id);
        $this->assertFalse((bool) $stabilizer->in_stock);
        $this->assertSame('Под заказ', $stabilizer->stock_text);
        // No price → no link.
        $this->assertFalse(SupplierProduct::query()->where('supplier_article_normalized', '8898')->exists());
        $this->assertTrue((bool) $spl100->fresh()->in_stock);

        // The next price has no SPL 12-100: the offer is closed, not left «в наличии».
        $this->file = $this->price([
            ['7745', 'Аккумуляторная батарея Security Power SPL 12-65 12V/65Ah', 306, 290, 275.4, '*'],
            ['8925', 'Стабилизатор напряжения Kiper Power Slim 1000 LCD (1000VA/600W)', 102, 96.9, 91.8, ''],
        ]);
        $this->artisan('supplier:sync-kiper', ['--file' => $this->file, '--apply' => true])->assertSuccessful();
        $battery->refresh();
        $this->assertFalse((bool) $battery->in_stock);
        $this->assertSame('out_of_stock', $battery->stock_status);
    }

    public function test_retail_goes_on_cards_without_another_supplier_and_battery_rows_without_a_card_stay_as_offers(): void
    {
        $spl100 = $this->card('Аккумуляторная батарея (АКБ) для ИБП 100А/h (Security Power SPL 12-100)', 'spl-12-100');
        $spl100->forceFill(['requires_price_confirmation' => true])->save();
        $spl65 = $this->card('Аккумуляторная батарея (АКБ) для ИБП 65А/h (Security Power SPL 12-65)', 'spl-12-65');
        $other = Supplier::query()->create(['code' => 'other-akb', 'name' => 'Другой', 'is_active' => true]);
        SupplierProduct::query()->create(['supplier_id' => $other->id, 'product_id' => $spl65->id, 'supplier_article' => 'X1', 'supplier_article_normalized' => 'X1',
            'price_byn' => 250, 'in_stock' => true, 'stock_status' => 'in_stock', 'match_status' => 'matched', 'last_stock_synced_at' => now(), 'last_synced_at' => now()]);

        $this->artisan('supplier:sync-kiper', ['--file' => $this->file, '--apply' => true, '--sync-retail-prices' => true])
            ->expectsOutputToContain('metric.kiper.retail_updated=1')
            ->expectsOutputToContain('metric.kiper.retail_kept_other_supplier=1')
            ->assertSuccessful();

        $this->assertSame(456.0, (float) $spl100->fresh()->price);
        $this->assertFalse((bool) $spl100->fresh()->requires_price_confirmation);
        $this->assertSame(100.0, (float) $spl65->fresh()->price);
        // SP 12-7 (battery section, no card): kept as an offer for supplier:kiper-create; the household Mirex cells are not.
        $offer = SupplierProduct::query()->where('supplier_article_normalized', '7460')->firstOrFail();
        $this->assertNull($offer->product_id);
        $this->assertSame(29.16, (float) $offer->price_byn);
        $this->assertFalse(SupplierProduct::query()->where('supplier_article_normalized', '90001')->exists());
    }

    private function card(string $name, string $slug, ?string $brand = null): Product
    {
        $brandId = $brand ? Brand::query()->firstOrCreate(['slug' => \Illuminate\Support\Str::slug($brand)], ['name' => $brand, 'is_active' => true])->id : null;

        return Product::query()->create(['category_id' => $this->category->id, 'brand_id' => $brandId, 'name' => $name, 'slug' => $slug,
            'sku' => strtoupper($slug), 'price' => 100, 'is_active' => true, 'is_archived' => false, 'in_stock' => false,
            'availability_status' => Product::AVAILABILITY_CHECK]);
    }

    /** @param list<array{0:string,1:string,2:mixed,3:mixed,4:mixed,5:string}> $items */
    private function price(array $items): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(['ООО "Кипер Трэйд"', 'www.kiper.by'], null, 'A1');
        $sheet->fromArray([' ', 'Артикул', 'Наименование', 'Описание', 'ГС', '1 Розница с НДС', '2 Опт с НДС', '2,5 Дилер с НДС', 'Остаток', 'Примечание'], null, 'A11');
        $sheet->setCellValue('A12', 'Аккумуляторные батареи промышленные AGM & GEL');
        $r = 13;
        foreach ($items as $item) {
            $sheet->fromArray(['', $item[0], $item[1], ' ', '-', $item[2], $item[3], $item[4], $item[5], 'https://www.kiper.by/catalog/x/'.$item[0].'/'], null, 'A'.$r++);
        }
        // The command refuses a price with fewer than 100 rows (a broken download).
        $sheet->setCellValue('A'.$r++, 'Элементы питания');
        for ($i = 0; $i < 100; $i++) {
            $sheet->fromArray(['', (string) (90000 + $i), 'Элемент питания Mirex LR'.$i, ' ', '-', 1, 0.9, 0.8, '***', ''], null, 'A'.$r++);
        }
        $path = tempnam(sys_get_temp_dir(), 'kiper').'.xlsx';
        (new Xlsx($book))->save($path);

        return $path;
    }
}

