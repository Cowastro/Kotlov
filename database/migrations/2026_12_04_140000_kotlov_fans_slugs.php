<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The KOTLOV VN blowers kept the URLs of their first names («…-rms-120-b-…»): new URLs from the current names with a
 * 301 from the old ones. The empty POL-FANS brand is removed, so its page no longer exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        $products = DB::table('products as p')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.sku', 'like', 'KOTLOV-VN-%')->where('p.slug', 'like', '%rms%')
            ->get(['p.id', 'p.name', 'p.slug', 'c.slug as category']);
        foreach ($products as $product) {
            $base = Str::limit(Str::slug($product->name), 180, '');
            $slug = $base;
            for ($i = 2; DB::table('products')->where('slug', $slug)->where('id', '!=', $product->id)->exists(); $i++) {
                $slug = $base.'-'.$i;
            }
            DB::table('products')->where('id', $product->id)->update(['slug' => $slug, 'updated_at' => now()]);
            DB::table('redirects')->updateOrInsert(
                ['from_url' => '/'.$product->category.'/'.$product->slug],
                ['to_url' => '/'.$product->category.'/'.$slug, 'status_code' => 301, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]
            );
        }

        $polFans = DB::table('brands')->where('slug', 'pol-fans')->value('id');
        if ($polFans && ! DB::table('products')->where('brand_id', $polFans)->exists()) {
            DB::table('brand_supplier')->where('brand_id', $polFans)->delete();
            DB::table('brands')->where('id', $polFans)->delete();
            DB::table('redirects')->updateOrInsert(
                ['from_url' => '/brands/pol-fans'],
                ['to_url' => '/catalog/ventilyatory-nadduva', 'status_code' => 301, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }

    public function down(): void {}
};
