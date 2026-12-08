<?php

namespace App\Services\OfficeAssistant;

use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Orders\OrderItemSupplyContextResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AssistantCatalog
{
    /** Strict SKU + explicit quantity only. No name matching or default quantity. */
    public function lines(string $text): array
    {
        if (preg_match('/прайс|price list|остатки поставщика/iu', $text)) {
            throw new RuntimeException('message_type_requires_review');
        }
        $lines = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            if (! preg_match('/^\s*([\pL\pN][\pL\pN._\/-]{2,79})\s*(?:;|\t|[xх×]|\s+(?=\d))\s*(\d+(?:[.,]\d+)?)\s*(?:шт\.?|pcs)?\s*$/iuD', $line, $m)) {
                if (trim($line) === '' || preg_match('/^(здравствуйте|добрый день|артикул[;\t]|sku[;\t])/iu', trim($line))) {
                    continue;
                }
                throw new RuntimeException('line_format_requires_review');
            }
            $sku = $m[1];
            $quantity = (float) str_replace(',', '.', $m[2]);
            if ($quantity <= 0 || $quantity > 100000) {
                throw new RuntimeException('quantity_invalid');
            }
            $ids = Product::where('is_active', true)->where('sku', $sku)->limit(2)->pluck('id');
            // Supplier/manufacturer identifiers must have an approved exact binding.
            if ($ids->isEmpty()) {
                $ids = DB::table('supplier_products')->where('supplier_article', $sku)->where('match_status', 'matched')->whereNotNull('product_id')->limit(3)->pluck('product_id')
                    ->merge(DB::table('integration_products')->where('external_sku', $sku)->where('match_status', 'matched')->whereNotNull('product_id')->limit(3)->pluck('product_id'))->unique();
            }
            if ($ids->count() !== 1) {
                throw new RuntimeException('sku_missing_or_ambiguous');
            }
            $product = Product::where('is_active', true)->find($ids->first());
            if (! $product || (float) $product->price <= 0) {
                throw new RuntimeException('sale_price_or_product_unverified');
            }
            if (isset($lines[$product->id])) {
                throw new RuntimeException('duplicate_position_requires_review');
            }
            $item = new OrderItem(['product_id' => $product->id, 'quantity' => $quantity, 'price' => $product->price]);
            $item->setRelation('product', $product);
            $supply = app(OrderItemSupplyContextResolver::class)->resolveCurrent($item);
            $at = $supply['stock_updated_at'] ?? null;
            $own = ($supply['stock_source'] ?? null) === 'onec' || ($supply['status'] ?? null) === 'own_stock';
            $freshOwn = $own && ($supply['is_available'] ?? false) === true && $at && Carbon::parse($at)->gte(now()->subHours((int) config('office_assistant.stock_max_age_hours', 3)));
            $ownQuantity = $freshOwn ? min($quantity, max(0, (float) ($supply['stock_quantity'] ?? 0))) : 0.0;
            $available = $ownQuantity >= $quantity;
            $neededQuantity = round($quantity - $ownQuantity, 3);
            $supplierId = $available ? null : ($supply['supplier_id'] ?? null);
            if (! $available && ! in_array((int) $supplierId, config('office_assistant.supplier_ids', []), true)) {
                $approved = config('office_assistant.supplier_ids', []);
                $candidates = DB::table('supplier_products')->where('product_id', $product->id)->where('match_status', 'matched')->whereIn('supplier_id', $approved)->limit(3)->pluck('supplier_id')
                    ->merge(DB::table('integration_products as ip')->join('integration_sources as src', 'src.id', '=', 'ip.integration_source_id')->where('ip.product_id', $product->id)->where('ip.match_status', 'matched')->where('src.is_active', true)->whereIn('src.supplier_id', $approved)->limit(3)->pluck('src.supplier_id'))->unique();
                if ($candidates->count() !== 1) {
                    throw new RuntimeException('approved_supplier_required');
                }
                $supplierId = $candidates->first();
            }
            $supplier = $supplierId ? Supplier::where('is_active', true)->find($supplierId) : null;
            $emails = $supplier?->contactEmailAddresses() ?? [];
            if (! $available && count($emails) !== 1) {
                throw new RuntimeException('supplier_recipient_requires_review');
            }
            $lines[$product->id] = ['product_id' => $product->id, 'sku' => $product->sku ?: $sku, 'requested_sku' => $sku, 'name' => $product->name, 'unit' => $product->unit, 'quantity' => $quantity, 'unit_price' => (float) $product->price, 'stock_confirmed' => $available, 'own_quantity' => $ownQuantity, 'needed_quantity' => $neededQuantity, 'stock_checked_at' => $at ? (string) $at : null, 'supplier_id' => $supplier?->id, 'supplier_email' => $emails[0] ?? null];
            if (count($lines) > 50) {
                throw new RuntimeException('position_limit');
            }
        }
        if (! $lines) {
            throw new RuntimeException('exact_sku_and_quantity_required');
        }

        return array_values($lines);
    }
}
