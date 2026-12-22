<?php

use App\Models\Product;
use App\Models\SupplierProduct;
use App\Services\SupplierProductAvailabilityService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Eleven «УЦЕНКА» pieces of Чистый берег were linked to nine cards of new products by the maker's code. They come off;
 * the two Wester cabinets sold at the price of the worn piece, below the purchase of a new one, take the РРЦ of the new.
 */
return new class extends Migration
{
    private const PIECES = ['00108528', '00148082', '00146780', '00141886', '00136733', '00142787', '00129172', '00132956', '00144214', '00145712', '00147768'];

    /** Row of the new cabinet => [price of the worn piece, РРЦ of the new one]. */
    private const PRICES = ['00051776' => [104.76, 153.19], '00058911' => [127.96, 204.94]];

    public function up(): void
    {
        if (! Schema::hasColumn('products', 'requires_price_confirmation')) {
            return;
        }
        $rows = fn () => SupplierProduct::query()->whereNotNull('product_id')
            ->whereHas('supplier', fn ($query) => $query->where('code', 'chisty_bereg'));

        $pieces = $rows()->whereIn('supplier_article', self::PIECES)->where('supplier_name', 'like', 'УЦЕНКА%');
        $cards = (clone $pieces)->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $pieces->update(['product_id' => null, 'product_sku' => null, 'match_status' => 'unmatched', 'match_confidence' => null, 'updated_at' => now()]);

        foreach (self::PRICES as $article => [$worn, $new]) {
            $card = Product::query()->find($rows()->where('supplier_article', $article)->value('product_id'));
            // Only the price of the worn piece: a price somebody has set since stays.
            if ($card && abs((float) $card->price - $worn) < 0.005) {
                $card->forceFill(['price' => $new])->save();
            }
        }
        if ($cards !== []) {
            app(SupplierProductAvailabilityService::class)->refreshMany($cards);
        }
    }

    public function down(): void
    {
        // The links were wrong; nothing to restore.
    }
};
