<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * The RMS blowers go under our own brand KOTLOV (VN-108 … VN-180): SKU and supplier article are renamed, the cards are
 * rewritten from database/data/kotlov_fans_2026.json, the empty POL-FANS brand page is switched off. The supplier offer
 * keeps the maker's model name for purchasing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $data = json_decode((string) file_get_contents(base_path('database/data/kotlov_fans_2026.json')), true) ?: [];
        foreach ($data['renamed_from'] ?? [] as $old => $new) {
            if (DB::table('products')->where('sku', $new)->exists()) {
                continue;
            }
            DB::table('products')->where('sku', $old)->update(['sku' => $new, 'updated_at' => now()]);
            DB::table('supplier_products')->where('supplier_article', $old)
                ->update(['supplier_article' => $new, 'supplier_article_normalized' => $new, 'product_sku' => $new, 'updated_at' => now()]);
        }
        if (! app()->runningUnitTests() && DB::table('suppliers')->where('code', 'sanbusinessgroup')->exists()) {
            Artisan::call('catalog:create-sbg-brand-cards', ['file' => 'database/data/kotlov_fans_2026.json', '--refresh' => true, '--apply' => true]);
        }
        $polFans = DB::table('brands')->where('slug', 'pol-fans')->value('id');
        if ($polFans && ! DB::table('products')->where('brand_id', $polFans)->exists()) {
            DB::table('brands')->where('id', $polFans)->update(['is_active' => false, 'updated_at' => now()]);
        }
    }

    public function down(): void {}
};
