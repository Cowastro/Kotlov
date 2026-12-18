<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FaeksCabinetsSupplierTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_contact_and_fourteen_in_stock_cabinets_with_vat_purchase_and_recommended_retail(): void
    {
        // The test database ran the migration already: start from production's state (counterparty from mail, no UNP).
        DB::table('suppliers')->where('code', 'kachestvennye-resheniya')->delete();
        DB::table('crm_contact_points')->delete();
        DB::table('crm_contacts')->delete();
        DB::table('crm_counterparties')->delete();
        Category::query()->create(['name' => 'Коллекторные шкафы', 'slug' => 'kollektornye-shkafy', 'is_active' => true]);
        $counterparty = DB::table('crm_counterparties')->insertGetId([
            'type' => 'organization', 'classification' => 'unclassified', 'status' => 'lead', 'name' => 'ООО "Качественные решения"',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (require database_path('migrations/2026_12_19_100000_add_kachestvennye_resheniya_faeks_cabinets.php'))->up();
        (require database_path('migrations/2026_12_19_100000_add_kachestvennye_resheniya_faeks_cabinets.php'))->up(); // re-run is harmless

        $supplier = Supplier::query()->where('code', 'kachestvennye-resheniya')->firstOrFail();
        $this->assertSame($counterparty, (int) $supplier->crm_counterparty_id);
        $this->assertSame('693329274', DB::table('crm_counterparties')->where('id', $counterparty)->value('unp'));
        $this->assertSame('supplier', DB::table('crm_counterparties')->where('id', $counterparty)->value('classification'));
        $this->assertSame(1, DB::table('crm_contacts')->where('counterparty_id', $counterparty)->where('full_name', 'Екатерина')->count());
        $this->assertSame(4, DB::table('crm_contact_points')->where('counterparty_id', $counterparty)->count());

        $this->artisan('catalog:create-sbg-brand-cards', ['file' => 'database/data/faeks_kollektornye_shkafy_2026_11.json', '--apply' => true])->assertSuccessful();

        $this->assertSame(14, SupplierProduct::query()->where('supplier_id', $supplier->id)->count());
        $card = Product::query()->where('sku', 'FAEKS-SHRN-1')->firstOrFail();
        $this->assertSame(132.0, (float) $card->price);
        $this->assertFalse((bool) $card->is_active, 'Hidden until it has photos.');
        $this->assertStringContainsString('ФАЭКС', $card->name);
        $offer = SupplierProduct::query()->where('supplier_id', $supplier->id)->where('supplier_article', 'ШРН-1')->firstOrFail();
        $this->assertSame(79.2, (float) $offer->price_byn);
        $this->assertTrue((bool) $offer->in_stock);
        $this->assertSame('in_stock', $offer->stock_status);
        $this->assertSame('ООО «Качественные решения»', $offer->warehouse_name);
        $this->assertContains(['key' => 'Страна производства', 'value' => 'Россия'], $card->specs);
    }
}
