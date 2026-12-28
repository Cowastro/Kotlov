<?php

namespace Tests\Feature;

use App\Filament\Pages\OzonChimneyReport as ReportPage;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Marketplaces\Ozon\ChimneyParcel;
use App\Services\Marketplaces\Ozon\OzonChimneyReport;
use App\Services\Marketplaces\Ozon\OzonPriceCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class OzonChimneyReportTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.nbrb.by/*' => Http::response(['Cur_OfficialRate' => 4.0, 'Cur_Scale' => 100])]);
        $this->supplier = Supplier::query()->create(['code' => 'tis-test', 'name' => 'Поставщик', 'currency' => 'BYN', 'is_active' => true]);
        $this->category = Category::query()->create(['name' => 'Трубы моно', 'slug' => 'truby-mono-test', 'is_active' => true]);
    }

    public function test_price_covers_every_fee_and_steps_over_commission_tiers(): void
    {
        $prices = new OzonPriceCalculator;

        $this->assertSame(128.0, $prices->delivery(0.4));
        $this->assertSame(163.0, $prices->delivery(10));
        $this->assertSame(182.5, $prices->delivery(15));
        // Past the last known volume the last slope goes on: (868 − 675) / 40 a litre.
        $this->assertSame(916.25, $prices->delivery(200));

        foreach ([[0, 1], [20, 1], [90, 1], [400, 10], [5000, 80]] as [$payout, $litres]) {
            $price = $prices->priceFor($payout, $litres);
            $this->assertGreaterThanOrEqual($payout, $prices->payout($price, $litres), "{$payout} / {$litres}");
        }
        // 163 delivery + 400 wanted = 563, and 48 % of the price is left.
        $this->assertSame(1173.0, $prices->priceFor(400, 10));
        // At 23 % it would need 324 RUB, which is over that tier already.
        $this->assertSame(513.0, $prices->priceFor(118, 1));
    }

    public function test_volume_is_estimated_by_the_sizes_in_the_name(): void
    {
        $this->assertSame([1020.0, 140.0, 140.0], ChimneyParcel::sidesFromName('Труба Моно Теплов и Сухов ТМ-Р, L1000, 430-0,8, Ø 120'));
        $this->assertSame([320.0, 140.0, 140.0], ChimneyParcel::sidesFromName('Труба телескопическая Моно Теплов и Сухов, L300-450, 304-0,8, Ø 120'));
        $this->assertSame(180, ChimneyParcel::outerDiameter('Переход Моно/Термо Теплов и Сухов ПМТ(М)-Р, 430-0,8/430-0,5, Ø 120/180'));
        $this->assertSame(210, ChimneyParcel::outerDiameter('Труба ТермоВент L1000 304-0,8/430 115/150/210 (260)'));
        $this->assertSame(210, ChimneyParcel::outerDiameter('Проход ППУ - Р 500х500 MC Black (t < 200°С) D180-210'));
        $this->assertSame([520.0, 520.0, 60.0], ChimneyParcel::sidesFromName('Проход ППУ - Р 500х500 MC Black (t < 200°С) D180-210'));
        $this->assertSame([380.0, 280.0, 280.0], ChimneyParcel::sidesFromName('Тройник Термо Теплов и Сухов Стандарт 50 ТРТ-Р 87°, 304-0,8/304, Ø 115/210*, с хомутом'));
        $this->assertSame([250.0, 250.0, 60.0], ChimneyParcel::sidesFromName('Хомут растяжки Теплов и Сухов, Ø 210'));
        $this->assertNull(ChimneyParcel::sidesFromName('ППШ-Б бак 40л и пароперегреватель трубный D115'));
        $this->assertNull(ChimneyParcel::sidesFromName('Шибер Моно Теплов и Сухов ШМ(М)-Р, 430-0,8, MC Black до 600 °С'));
    }

    public function test_report_keeps_only_the_brand_in_stock_and_counts_money(): void
    {
        $tis = Brand::query()->firstOrCreate(['name' => 'Теплов и Сухов'], ['slug' => 'tis-test', 'is_active' => true]);
        $ferrum = Brand::query()->firstOrCreate(['name' => 'Ferrum'], ['slug' => 'ferrum-test', 'is_active' => true]);
        $pipe = $this->product($tis, 'Труба Моно Теплов и Сухов ТМ-Р, L1000, 430-0,8, Ø 120', 40, cost: 20, stock: 3);
        $bare = $this->product($tis, 'Шибер Моно Теплов и Сухов ШМ(М)-Р, 430-0,8, MC Black до 600 °С', 50, cost: null, stock: 1);
        $this->product($tis, 'Отвод Моно Теплов и Сухов ОМ-Р 45°, 304-0,8, Ø 130', 30, cost: 10, stock: 0);
        $this->product($tis, 'Силиконовое уплотнительное кольцо дымохода ф120', 5, cost: 2, stock: 9);
        $this->product($ferrum, 'Труба Ferrum L1000 430/0,8 Ø 120', 40, cost: 20, stock: 5);

        $rows = app(OzonChimneyReport::class)->build(50)['rows']->keyBy('id');

        $this->assertEqualsCanonicalizing([$pipe->id, $bare->id], $rows->keys()->all());
        $row = $rows[$pipe->id];
        $this->assertEqualsWithDelta(20, $row['cost'], 0.01);
        $this->assertSame(20.0, $row['litres']);
        // (20 × 1.5 / 0.04 + 202) / 0.48 = 1983.3 → 1984 RUB.
        $this->assertSame(1984.0, $row['ozon_rub']);
        $this->assertSame(79.36, $row['ozon_price']);
        $this->assertEqualsWithDelta(10, $row['profit'], 0.05);
        $this->assertEqualsWithDelta($row['ozon_price'], $row['fees'] + $row['cost'] + $row['profit'], 0.02);
        $this->assertLessThan(0, $row['profit_at_site_price']);
        $this->assertContains(OzonChimneyReport::GAP_SIZE, $row['gaps']);
        $this->assertContains(OzonChimneyReport::GAP_ONEC_STOCK, $row['gaps']);
        $this->assertNotContains(OzonChimneyReport::GAP_COST, $row['gaps']);
        $this->assertNotContains(OzonChimneyReport::GAP_DIAMETER, $row['gaps']);

        $this->assertNull($rows[$bare->id]['ozon_price']);
        $this->assertContains(OzonChimneyReport::GAP_COST, $rows[$bare->id]['gaps']);
        $this->assertContains(OzonChimneyReport::GAP_NO_VOLUME, $rows[$bare->id]['gaps']);
        $this->assertFalse($rows[$bare->id]['ready']);

        // Nothing but the exchange rate leaves the site.
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'nbrb.by'));
    }

    public function test_page_is_for_managers_filters_and_downloads(): void
    {
        $tis = Brand::query()->firstOrCreate(['name' => 'Теплов и Сухов'], ['slug' => 'tis-test', 'is_active' => true]);
        $this->product($tis, 'Труба Моно Теплов и Сухов ТМ-Р, L1000, 430-0,8, Ø 120', 40, cost: 20, stock: 3);
        $this->product($tis, 'Зонт Моно Теплов и Сухов ЗМ-Р, 430-0,5, Ø 120', 25, cost: null, stock: 2);

        $this->actingAs(User::factory()->create(['role' => 'client']));
        $this->assertFalse(ReportPage::canAccess());

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $page = Livewire::test(ReportPage::class)->assertOk()->assertSee('Труба Моно')->assertSee('Зонт Моно')
            ->set('gap', OzonChimneyReport::GAP_COST)->assertDontSee('Труба Моно')->assertSee('Зонт Моно')
            ->set('gap', '')->set('markup', '')->assertOk()
            ->set('search', 'труба')->assertDontSee('Зонт Моно');

        $response = $page->instance()->download();
        ob_start();
        $response->sendContent();
        $file = tempnam(sys_get_temp_dir(), 'ozon');
        file_put_contents($file, ob_get_clean());
        $sheet = IOFactory::createReader('Xlsx')->load($file)->getActiveSheet();
        unlink($file);
        $this->assertSame('Чего не хватает', $sheet->getCell('W1')->getValue());
        $this->assertStringContainsString('Труба Моно', $sheet->getCell('C2')->getValue());
        $this->assertEqualsWithDelta(20, $sheet->getCell('F2')->getValue(), 0.01);
        $this->assertNull($sheet->getCell('C3')->getValue());
    }

    private function product(Brand $brand, string $name, float $price, ?float $cost, int $stock): Product
    {
        static $n = 0;
        $n++;
        $product = Product::query()->create(['name' => $name, 'slug' => 'ozon-test-'.$n, 'sku' => 'OZ-'.$n, 'brand_id' => $brand->id,
            'category_id' => $this->category->id, 'price' => $price, 'is_active' => true, 'in_stock' => true, 'availability_status' => 'in_stock']);
        SupplierProduct::query()->create(['supplier_id' => $this->supplier->id, 'product_id' => $product->id, 'supplier_article' => 'A-'.$n,
            'supplier_name' => $name, 'price_byn' => $cost, 'stock_quantity' => $stock, 'in_stock' => $stock > 0, 'stock_status' => $stock > 0 ? 'in_stock' : 'out_of_stock',
            'match_status' => 'matched', 'last_synced_at' => now(), 'last_stock_synced_at' => now()]);

        return $product;
    }
}
