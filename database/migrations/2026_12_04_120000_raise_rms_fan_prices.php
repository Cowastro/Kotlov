<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * RMS 140 MAX and RMS 160 PP were well below the Minsk market (WPA-140 450–485, WPA 160 826 BYN): 429 and 559 BYN.
 */
return new class extends Migration
{
    private const PRICES = ['RMS-140-MAX' => 429, 'RMS-160-PP' => 559];

    public function up(): void
    {
        foreach (self::PRICES as $sku => $price) {
            DB::table('products')->where('sku', $sku)->update(['price' => $price, 'updated_at' => now()]);
            $id = DB::table('products')->where('sku', $sku)->value('id');
            if ($id) {
                foreach (DB::table('supplier_products')->where('product_id', $id)->where('supplier_article', $sku)->get(['id', 'raw']) as $offer) {
                    $raw = json_decode((string) $offer->raw, true) ?: [];
                    $raw['retail_byn'] = $price;
                    DB::table('supplier_products')->where('id', $offer->id)->update(['raw' => json_encode($raw, JSON_UNESCAPED_UNICODE)]);
                }
            }
        }
    }

    public function down(): void {}
};
