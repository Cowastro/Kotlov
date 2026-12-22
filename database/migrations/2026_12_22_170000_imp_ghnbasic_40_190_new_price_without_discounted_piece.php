<?php

use App\Models\Product;
use App\Models\SupplierProduct;
use App\Services\SupplierProductAvailabilityService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * IMP GHNbasic II 40-190F sold as new for 1 200 BYN: that is the price of one «УЦЕНКА» piece of Чистый берег, linked
 * by the maker's code. The piece comes off the card, the card takes the РРЦ of Теплоучёт (purchase 2 914).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'requires_price_confirmation')) {
            return;
        }
        $card = Product::query()->where('slug', 'imp-pumps-cirkuliacionnyi-nasos-ghnbasic-ii-40-190-f')->first();
        if (! $card) {
            return;
        }
        SupplierProduct::query()->where('product_id', $card->id)->where('supplier_article', '00143482')
            ->whereHas('supplier', fn ($query) => $query->where('code', 'chisty_bereg'))
            ->update(['product_id' => null, 'product_sku' => null, 'match_status' => 'unmatched', 'match_confidence' => null, 'updated_at' => now()]);

        // Only the discounted price: a price somebody has set since stays.
        if (abs((float) $card->price - 1200) < 0.005) {
            $card->forceFill(['price' => 3898.51, 'requires_price_confirmation' => false])->save();
        }
        app(SupplierProductAvailabilityService::class)->refreshMany([$card->id]);
    }

    public function down(): void
    {
        // The price of the discounted piece was wrong for a new pump; nothing to restore.
    }
};
