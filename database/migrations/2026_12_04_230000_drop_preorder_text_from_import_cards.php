<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cards imported from Poland (KG Elektronik, KOTLOV VN blowers, M PLUS M) and their brands no longer tell the buyer
 * «Поставка под заказ из Польши, срок уточняйте у менеджера»: the sentences go from descriptions and meta texts.
 */
return new class extends Migration
{
    private const PATTERNS = [
        '~\s*<p>(Поставка под заказ из Польши|Продукция поставляется под заказ), срок (поставки )?уточняйте у менеджера\.</p>~u',
        '~\s*(Поставка под заказ из Польши|Поставка под заказ|Продукция поставляется под заказ), срок (поставки )?уточняйте у менеджера\.~u',
        '~\s*(Под заказ из Польши|Поставляется под заказ|Под заказ)\.~u',
    ];

    public function up(): void
    {
        $clean = function (?string $text): ?string {
            if ($text === null) {
                return null;
            }
            $text = preg_replace(self::PATTERNS, '', $text) ?? $text;

            return trim(str_replace('<p></p>', '', $text));
        };
        $products = DB::table('products')
            ->where(fn ($q) => $q->where('sku', 'like', 'KG-%')->orWhere('sku', 'like', 'KOTLOV-VN-%')->orWhere('sku', 'like', 'MPLUSM-%'))
            ->get(['id', 'content', 'short_description', 'meta_description']);
        foreach ($products as $product) {
            $fields = ['content' => $clean($product->content), 'short_description' => $clean($product->short_description), 'meta_description' => $clean($product->meta_description)];
            if ($fields !== ['content' => $product->content, 'short_description' => $product->short_description, 'meta_description' => $product->meta_description]) {
                DB::table('products')->where('id', $product->id)->update($fields + ['updated_at' => now()]);
            }
        }
        foreach (DB::table('brands')->whereIn('slug', ['kg-elektronik', 'm-plus-m'])->get(['id', 'content', 'meta_description']) as $brand) {
            DB::table('brands')->where('id', $brand->id)->update(['content' => $clean($brand->content), 'meta_description' => $clean($brand->meta_description), 'updated_at' => now()]);
        }
    }

    public function down(): void {}
};
