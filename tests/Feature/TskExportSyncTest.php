<?php

namespace Tests\Feature;

use App\Filament\Resources\Suppliers\Pages\ViewSupplier;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Suppliers\TskExportLink;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TskExportSyncTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://tsk-nasosy.by/vygruzka/TestToken0123456789abcdefXYZ.json';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.tsk_nasosy.export_min_priced_rows' => 1]);
        Storage::fake('local');
    }

    public function test_linked_rows_keep_their_purchase_price_until_the_export_price_is_switched_on(): void
    {
        [$station] = $this->catalogue();
        $item = $this->item('28677', 'Станция авт.водоснабжения AUTO QB 70', 324.18, 421.95, stock: 3, available: true);
        $sheet = tempnam(sys_get_temp_dir(), 'tsk').'.csv';
        file_put_contents($sheet, "Артикул,,Наименование,Бренд,Модель,Опт 1,МРЦ,Наличие\n28677,,AUTO QB 70,UNIPUMP,AUTO QB 70,\"311,32\",\"421,95\",под заказ\n");
        $this->artisan('supplier:sync-tsk-nasosy', ['--apply' => true, '--stock-file' => $sheet])->assertSuccessful();

        $this->artisan('supplier:sync-tsk-nasosy', ['--apply' => true, '--export-file' => $this->exportFile([$item])])
            ->expectsOutputToContain('metric.tsk_sync.purchase_kept=1')->assertSuccessful();
        $link = $station->supplierProducts()->sole();
        $this->assertSame('311.32', number_format((float) $link->price_byn, 2, '.', ''), 'Опт 1 stays');
        $this->assertTrue((bool) $link->in_stock);
        $this->assertSame(3, (int) $link->stock_quantity);
        $this->assertSame(324.18, $link->raw['export_price']);

        app(TskExportLink::class)->save(self::LINK, true, true);
        $this->artisan('supplier:sync-tsk-nasosy', ['--apply' => true, '--export-file' => $this->exportFile([$item])])
            ->expectsOutputToContain('metric.tsk_sync.purchase_kept=0')->assertSuccessful();
        $this->assertSame('324.18', number_format((float) $station->supplierProducts()->sole()->price_byn, 2, '.', ''));
    }

    public function test_export_gives_purchase_retail_minsk_stock_and_lead_time(): void
    {
        [$station, $pump, $tank] = $this->catalogue();
        $file = $this->exportFile([
            $this->item('28677', 'Станция авт.водоснабжения AUTO QB 70', 311.32, 421.95, stock: 4, available: true),
            $this->item('38873', 'Поверхностный вихревой насос QB 80', 184.87, 250.56, lead: '3-4 мес.'),
            $this->item('11111', 'Мембранный бак UNIPUMP 24 л', 0, 0),
        ]);

        $products = Product::query()->count();
        $file2 = $this->exportFile([
            $this->item('28677', 'Станция авт.водоснабжения AUTO QB 70', 311.32, 421.95, stock: 4, available: true),
            $this->item('38873', 'Поверхностный вихревой насос QB 80', 184.87, 250.56, lead: '3-4 мес.'),
            $this->item('11111', 'Мембранный бак UNIPUMP 24 л', 0, 0),
            $this->item('99999', 'Насос циркуляционный UNIPUMP UPC 32-80 180', 150, 200, stock: 2, available: true),
        ]);
        foreach ([$file, $file2, $file2] as $run) {
            $this->artisan('supplier:sync-tsk-nasosy', ['--apply' => true, '--export-file' => $run])
                ->expectsOutputToContain('metric.tsk_sync.export_unpriced=1')
                ->assertSuccessful();
        }
        // No new cards, one supplier row per article however often it runs.
        $this->assertSame($products, Product::query()->count());
        $this->assertSame(3, DB::table('supplier_products')->join('suppliers', 'suppliers.id', '=', 'supplier_products.supplier_id')
            ->where('suppliers.code', 'tsk_nasosy')->count());

        $link = $station->supplierProducts()->sole();
        $this->assertSame('311.32', number_format((float) $link->price_byn, 2, '.', ''));
        $this->assertTrue((bool) $link->in_stock);
        $this->assertSame(4, (int) $link->stock_quantity);
        $this->assertSame('421.95', number_format((float) $station->fresh()->price, 2, '.', ''));

        $preorder = $pump->supplierProducts()->sole();
        $this->assertSame('preorder', $preorder->stock_status);
        $this->assertSame(120, (int) $preorder->delivery_days);
        $this->assertSame('под заказ, срок 3-4 мес.', $preorder->stock_text);
        $this->assertSame(0, $tank->supplierProducts()->count(), 'a row without a price is not linked');
    }

    public function test_a_truncated_stale_or_small_export_changes_nothing(): void
    {
        [$station] = $this->catalogue();
        $good = $this->item('28677', 'Станция авт.водоснабжения AUTO QB 70', 311.32, 421.95, stock: 4, available: true);

        $truncated = $this->exportFile([$good], ['count' => 5]);
        $stale = $this->exportFile([$good], ['generated_at' => now()->subDays(3)->toIso8601String()]);
        foreach ([$truncated, $stale] as $file) {
            $this->artisan('supplier:sync-tsk-nasosy', ['--apply' => true, '--export-file' => $file])
                ->expectsOutputToContain('metric.tsk_sync.export_rejected=1')->assertFailed();
        }
        config(['services.tsk_nasosy.export_min_priced_rows' => 3000]);
        $this->artisan('supplier:sync-tsk-nasosy', ['--apply' => true, '--export-file' => $this->exportFile([$good])])->assertFailed();

        $this->assertSame(0, DB::table('supplier_products')->join('suppliers', 'suppliers.id', '=', 'supplier_products.supplier_id')
            ->where('suppliers.code', 'tsk_nasosy')->count());
        $this->assertSame('300.00', number_format((float) $station->fresh()->price, 2, '.', ''));
    }

    public function test_admin_saves_the_link_encrypted_and_the_scheduled_run_reads_it_only_when_switched_on(): void
    {
        Storage::fake('local');
        [$station] = $this->catalogue();
        $supplier = Supplier::query()->create(['code' => 'tsk_nasosy', 'name' => 'ТСК Насосы', 'currency' => 'BYN', 'is_active' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));

        Livewire::test(ViewSupplier::class, ['record' => $supplier->getRouteKey()])
            ->callAction('tskExportLink', ['url' => 'https://example.com/vygruzka/x.json', 'enabled' => true])
            ->assertHasActionErrors(['url']);
        Livewire::test(ViewSupplier::class, ['record' => $supplier->getRouteKey()])
            ->callAction('tskExportLink', ['url' => self::LINK, 'enabled' => false])
            ->assertHasNoActionErrors();

        $stored = Storage::disk('local')->get('suppliers/tsk-nasosy/export-link.enc');
        $this->assertStringNotContainsString('TestToken', $stored);
        $links = app(TskExportLink::class);
        $this->assertSame(self::LINK, $links->url());
        $this->assertFalse($links->enabled());
        $this->assertStringNotContainsString('TestToken', $links->masked());
        Livewire::test(ViewSupplier::class, ['record' => $supplier->getRouteKey()])->mountAction('tskExportLink')
            ->assertSchemaStateSet(['url' => '', 'enabled' => false]);

        // Saving again with an empty field keeps the link and switches the export on.
        $links->save('', true);
        $this->assertSame(self::LINK, $links->url());
        $this->assertTrue($links->enabled());

        Http::fake([self::LINK => Http::sequence()->push($this->export([
            $this->item('28677', 'Станция авт.водоснабжения AUTO QB 70', 311.32, 421.95, stock: 10, available: true),
        ]))->whenEmpty(Http::response('gone', 404))]);
        $exit = Artisan::call('supplier:sync-tsk-nasosy', ['--apply' => true]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('metric.tsk_sync.source_export=1', $output);
        $this->assertStringNotContainsString('TestToken', $output);
        $this->assertSame(10, (int) $station->supplierProducts()->sole()->stock_quantity);

        $exit = Artisan::call('supplier:sync-tsk-nasosy', ['--apply' => true]);
        $output = Artisan::output();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('404', $output);
        $this->assertStringNotContainsString('TestToken', $output);

        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        Livewire::test(ViewSupplier::class, ['record' => $supplier->getRouteKey()])->assertActionHidden('tskExportLink');
    }

    /** @return array{0: Product, 1: Product, 2: Product} */
    private function catalogue(): array
    {
        $category = Category::query()->firstOrCreate(['slug' => 'nasosnye-stancii'], ['name' => 'Насосные станции', 'parent_id' => 0, 'is_active' => true]);
        Brand::query()->create(['name' => 'UNIPUMP', 'slug' => 'unipump', 'is_active' => true]);
        $make = fn (string $name, string $slug) => Product::query()->create(['category_id' => $category->id, 'is_active' => true, 'price' => 300, 'name' => $name, 'slug' => $slug]);

        return [
            $make('Насосная станция UNIPUMP AUTO QB 70', 'auto-qb-70'),
            $make('Насос поверхностный UNIPUMP QB-80', 'qb-80'),
            $make('Мембранный бак UNIPUMP 24 л', 'bak-24'),
        ];
    }

    private function item(string $article, string $name, float $price, float $retail, int $stock = 0, bool $available = false, ?string $lead = null): array
    {
        return ['article' => $article, 'name' => $name, 'brand' => 'UNIPUMP', 'category' => ['Насосы'], 'price' => $price,
            'retail_price' => $retail, 'stock' => $stock, 'lead_time' => $lead, 'url' => null, 'image' => null,
            'attributes' => [], 'barcode' => null, 'available' => $available];
    }

    private function export(array $items, array $override = []): array
    {
        return $override + ['generated_at' => now()->toIso8601String(), 'currency' => 'BYN', 'count' => count($items), 'products' => $items];
    }

    private function exportFile(array $items, array $override = []): string
    {
        $file = tempnam(sys_get_temp_dir(), 'tsk').'.json';
        file_put_contents($file, json_encode($this->export($items, $override), JSON_UNESCAPED_UNICODE));

        return $file;
    }
}
