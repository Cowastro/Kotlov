<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RusklimatSyncSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_prints_a_safe_summary_with_rows_that_have_no_card(): void
    {
        if (! DB::table('suppliers')->where('code', 'rusklimat')->exists()) {
            DB::table('suppliers')->insert(['code' => 'rusklimat', 'name' => 'Русклимат', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $file = tempnam(sys_get_temp_dir(), 'rk').'.csv';
        file_put_contents($file, "Группа,Модель,\"Наличие,шт\",\"Розница, BYN\",\"Дилер, BYN\",НС-код,Бренд\n"
            ."Кондиционеры Ballu,BSGRI-09HN8_22Y,40,1700,1100,НС-1408803,Ballu\n");

        $this->artisan('supplier:sync-rusklimat', ['--dry-run' => true, '--stock-file' => $file, '--no-images' => true])
            ->expectsOutputToContain('metric.rusklimat_sync.matched=')
            ->expectsOutputToContain('audit.rusklimat_sync.new=ns-1408803:ballu:40:1700:')
            ->assertSuccessful();
    }

    public function test_dry_run_lists_low_confidence_matches_with_the_proposed_card(): void
    {
        if (! DB::table('suppliers')->where('code', 'rusklimat')->exists()) {
            DB::table('suppliers')->insert(['code' => 'rusklimat', 'name' => 'Русклимат', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $now = now();
        $brandId = (int) DB::table('brands')->whereRaw('lower(name) = ?', ['zilon'])->value('id');
        if ($brandId === 0) {
            $brandId = (int) DB::table('brands')->insertGetId(['name' => 'Zilon', 'slug' => 'zilon-review-test', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Тепловые завесы', 'slug' => 'zavesy-review-test', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $productId = DB::table('products')->insertGetId([
            'category_id' => $categoryId, 'brand_id' => $brandId, 'name' => 'Zilon ZVV QX7 RT9',
            'slug' => 'zilon-zvv-qx7-rt9-review-test', 'sku' => 'ZRT-REVIEW-1', 'price' => 500, 'currency' => 'BYN',
            'is_active' => true, 'is_archived' => false, 'in_stock' => true, 'availability_status' => 'in_stock',
            'requires_price_confirmation' => false, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $file = tempnam(sys_get_temp_dir(), 'rk').'.csv';
        file_put_contents($file, "Группа,Модель,\"Наличие,шт\",\"Розница, BYN\",\"Дилер, BYN\",НС-код,Бренд
"
            ."Тепловые завесы Zilon,ZVV QX7 RT9 W2,3,620,400,НС-7700001,Zilon
");

        $this->artisan('supplier:sync-rusklimat', ['--dry-run' => true, '--stock-file' => $file, '--no-images' => true])
            ->expectsOutputToContain("audit.rusklimat_sync.review=ns-7700001:zilon:{$productId}:3:620")
            ->assertSuccessful();
    }

    public function test_dry_run_lists_guessed_first_links_with_the_card_and_whitelisted_shape(): void
    {
        if (! DB::table('suppliers')->where('code', 'rusklimat')->exists()) {
            DB::table('suppliers')->insert(['code' => 'rusklimat', 'name' => 'Русклимат', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $now = now();
        $brandId = (int) DB::table('brands')->whereRaw('lower(name) = ?', ['zilon'])->value('id');
        if ($brandId === 0) {
            $brandId = (int) DB::table('brands')->insertGetId(['name' => 'Zilon', 'slug' => 'zilon-match-test', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Тепловые завесы', 'slug' => 'zavesy-match-test', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $productId = DB::table('products')->insertGetId([
            'category_id' => $categoryId, 'brand_id' => $brandId, 'name' => 'Тепловая завеса Zilon ZVV-1.5E9S',
            'slug' => 'zilon-zvv-15e9s-match-test', 'sku' => 'ZM-MATCH-1', 'price' => 500, 'currency' => 'BYN',
            'is_active' => true, 'is_archived' => false, 'in_stock' => false, 'availability_status' => 'check',
            'requires_price_confirmation' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $file = tempnam(sys_get_temp_dir(), 'rk').'.csv';
        file_put_contents($file, "Группа,Модель,\"Наличие,шт\",\"Розница, BYN\",\"Дилер, BYN\",НС-код,Бренд\n"
            ."Тепловые завесы Zilon,Тепловая завеса Zilon ZVV-1.5E9S,3,620,400,НС-7700002,Zilon\n");

        $this->artisan('supplier:sync-rusklimat', ['--dry-run' => true, '--stock-file' => $file, '--no-images' => true])
            ->expectsOutputToContain("audit.rusklimat_sync.match=ns-7700002:zilon:{$productId}:zilon-zvv-15e9s-match-test:")
            ->assertSuccessful();

        Artisan::call('supplier:sync-rusklimat', ['--dry-run' => true, '--stock-file' => $file, '--no-images' => true]);
        $lines = preg_grep('/^audit\.rusklimat_sync\.match=/', explode("\n", Artisan::output()));
        $this->assertNotEmpty($lines);
        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('/^audit\.rusklimat_sync\.match=[a-z0-9-]+:[a-z0-9-]+:[0-9]+:[a-z0-9._-]+:[a-z0-9-]+:[0-9]+:[a-z_]+$/', trim($line));
        }
    }

    public function test_boneco_accessories_go_to_humidifiers(): void
    {
        if (! DB::table('suppliers')->where('code', 'rusklimat')->exists()) {
            DB::table('suppliers')->insert(['code' => 'rusklimat', 'name' => 'Русклимат', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $now = now();
        if (! DB::table('brands')->whereRaw('lower(name) = ?', ['boneco'])->exists()) {
            DB::table('brands')->insert(['name' => 'BONECO', 'slug' => 'boneco-accessory-test', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        if (! DB::table('categories')->where('slug', 'uvlazhniteli-vozdukha')->exists()) {
            DB::table('categories')->insert(['name' => 'Увлажнители воздуха', 'slug' => 'uvlazhniteli-vozdukha', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        $file = tempnam(sys_get_temp_dir(), 'rk').'.csv';
        file_put_contents($file, "Группа,Модель,\"Наличие,шт\",\"Розница, BYN\",\"Дилер, BYN\",НС-код,Бренд
"
            ."Акcессуары к BONECO,A7417 Calcoff,11,65,40,НС-0070577,BONECO
");

        $this->artisan('supplier:sync-rusklimat', ['--dry-run' => true, '--stock-file' => $file, '--no-images' => true])
            ->expectsOutputToContain('audit.rusklimat_sync.new=ns-0070577:boneco:11:65:create_candidate')
            ->assertSuccessful();
    }

    public function test_link_option_attaches_a_row_to_the_chosen_card(): void
    {
        if (! DB::table('suppliers')->where('code', 'rusklimat')->exists()) {
            DB::table('suppliers')->insert(['code' => 'rusklimat', 'name' => 'Русклимат', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $now = now();
        $brandId = (int) DB::table('brands')->whereRaw('lower(name) = ?', ['ballu'])->value('id');
        if ($brandId === 0) {
            $brandId = (int) DB::table('brands')->insertGetId(['name' => 'Ballu', 'slug' => 'ballu-link-test', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Водонагреватели', 'slug' => 'vodonagrevateli-link-test', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $productId = DB::table('products')->insertGetId([
            'category_id' => $categoryId, 'brand_id' => $brandId, 'name' => 'Водонагреватель Ballu BWH/S 50 RODON',
            'slug' => 'ballu-rodon-50-link-test', 'sku' => 'RODON-LINK-1', 'price' => 499, 'currency' => 'BYN',
            'is_active' => true, 'is_archived' => false, 'in_stock' => false, 'availability_status' => 'check',
            'requires_price_confirmation' => false, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $file = tempnam(sys_get_temp_dir(), 'rk').'.csv';
        file_put_contents($file, "Группа,Модель,\"Наличие,шт\",\"Розница, BYN\",\"Дилер, BYN\",НС-код,Бренд
"
            ."Водонагреватели,BWH/S 50 RODON SP,2,499,374,НС-1602450,Ballu
");

        $this->artisan('supplier:sync-rusklimat', ['--dry-run' => true, '--stock-file' => $file, '--no-images' => true, '--link' => ["1602450:{$productId}"]])
            ->expectsOutputToContain("audit.rusklimat_sync.linked=ns-1602450:{$productId}")
            ->assertSuccessful();
        $this->assertDatabaseMissing('supplier_products', ['product_id' => $productId]);

        $this->artisan('supplier:sync-rusklimat', ['--apply' => true, '--stock-file' => $file, '--no-images' => true, '--link' => ["1602450:{$productId}"]])
            ->expectsOutputToContain("audit.rusklimat_sync.linked=ns-1602450:{$productId}")
            ->assertSuccessful();
        $this->assertDatabaseHas('supplier_products', ['product_id' => $productId, 'match_confidence' => 'manual_admin']);
    }
}
