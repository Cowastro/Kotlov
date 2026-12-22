<?php

use App\Models\Product;
use App\Support\Promotions\EcokaminPromotion;
use App\Support\Suppliers\EcokaminChannel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Камин МЮНХЕН угловой графит (PK177) came back from the archive with a price of an old price list (3 663 BYN).
 * The maker no longer lists the article; the card describes the same fireplace as its twin PKN176 (2480×771×411 mm,
 * 136 kg, flue 150 mm), so it takes the twin's price and December promotion.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'sale_ends_at')) {
            return;
        }
        $card = Product::query()->where('slug', 'kamin-ecokamin-myunhen-uglovoy-grafit-bez-peremyichki')->first();
        $twin = Product::query()->where('slug', 'kamin-ecokamin-myunhen-pristenno-uglovoy-grafit')->first();
        // Only the old price: a price somebody has set since stays.
        if (! $card || ! $twin || (float) $twin->price <= 0 || abs((float) $card->price - 3663) > 0.005) {
            return;
        }

        $card->forceFill($twin->only(['price', 'price_old', 'is_sale', 'sale_campaign', 'sale_ends_at']))->save();

        if ($supplierId = EcokaminChannel::supplierId()) {
            $purchase = EcokaminChannel::links($supplierId)->where('product_id', $twin->id)->where('price_byn', '>', 0)
                ->first(['price', 'price_byn', 'currency_rate']);
            if ($purchase) {
                DB::table('supplier_products')->where('supplier_id', $supplierId)->where('product_id', $card->id)
                    ->where(fn ($query) => $query->whereNull('price_byn')->orWhere('price_byn', '<=', 0))
                    ->update((array) $purchase + ['currency' => EcokaminChannel::CURRENCY, 'updated_at' => now()]);
            }
        }
        EcokaminPromotion::forget();
    }

    public function down(): void
    {
        // The old price was wrong; nothing to restore.
    }
};
