<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Support\Catalog\PumpCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Explicit, bounded repair; regular imports must not silently override a manager's price hold. */
class ReleaseTskPumpPriceHoldsCommand extends Command
{
    protected $signature = 'pumps:release-tsk-price-holds {products* : Exact KOTLOV product IDs} {--apply : Release eligible holds and record the repair}';

    protected $description = 'Check fresh TSK export evidence before releasing explicitly selected pump price holds.';

    public function handle(): int
    {
        $ids = array_unique($this->argument('products'));
        if (count($ids) > 100 || collect($ids)->contains(fn ($id) => ! ctype_digit((string) $id) || (int) $id <= 0)) {
            $this->error('Pass 1–100 positive product IDs.');

            return self::FAILURE;
        }
        $metrics = ['checked' => 0, 'eligible' => 0, 'released' => 0, 'skipped' => 0];
        foreach ($ids as $id) {
            $result = DB::transaction(function () use ($id, &$metrics): string {
                $product = Product::with('category')->lockForUpdate()->find($id);
                $metrics['checked']++;
                if (! $product || ! $product->is_active || $product->is_archived || ! $product->requires_price_confirmation
                    || $product->manual_stock_management || (float) $product->onec_retail_byn > 0 || $product->is_sale) {
                    return 'skip_product_state';
                }
                $categories = collect(PumpCatalog::SELECTOR_TYPES)->flatMap(fn ($type) => $type[1]);
                if (! $categories->contains($product->category?->slug)) {
                    return 'skip_not_pump';
                }
                $offers = $product->supplierProducts()->with('supplier.latestChannelTransition')->lockForUpdate()->get();
                $product->setRelation('supplierProducts', $offers);
                $offer = $product->operationalSupplierProducts()->first(fn ($offer) => $offer->supplier->code === 'tsk_nasosy'
                    && $offer->match_status === 'matched'
                    && in_array($offer->match_confidence, ['exact_supplier_article', 'brand_model', 'exact_sku'], true)
                    && ($offer->raw['source'] ?? null) === 'tsk_export'
                    && (string) ($offer->raw['article'] ?? '') === (string) $offer->supplier_article
                    && $offer->last_synced_at?->gte(now()->subHours(24))
                    && $offer->hasFreshPositiveStock() && $offer->in_stock
                    && (float) $offer->price_byn > 0 && $offer->currency === 'BYN');
                if (! $offer) {
                    return 'skip_no_fresh_export';
                }
                $retail = (float) ($offer->raw['retail'] ?? 0);
                if ($retail <= 0 || abs((float) $product->price - $retail) > 0.005
                    || ! in_array($product->currency, [null, '', 'BYN'], true)) {
                    return 'skip_retail_mismatch';
                }
                $minimumMargin = (float) config('shop.order_management.minimum_margin_percent', 10);
                if (($retail - (float) $offer->price_byn) / $retail * 100 < $minimumMargin) {
                    return 'skip_margin';
                }
                $metrics['eligible']++;
                if (! $this->option('apply')) {
                    return 'eligible';
                }
                $product->update(['requires_price_confirmation' => false]);
                ActivityLog::create([
                    'action' => 'tsk_export_price_hold_released', 'model_type' => Product::class, 'model_id' => $product->id,
                    'old_values' => ['requires_price_confirmation' => true],
                    'new_values' => ['requires_price_confirmation' => false, 'supplier_article' => $offer->supplier_article,
                        'public_retail' => $retail, 'export_seen_at' => $offer->last_synced_at->toIso8601String()],
                    'user_agent' => 'pumps:release-tsk-price-holds',
                ]);
                $metrics['released']++;

                return 'released';
            });
            $metrics['skipped'] += str_starts_with($result, 'skip_') ? 1 : 0;
            $this->line('audit.tsk_price_release.product='.(int) $id.':'.$result);
        }
        foreach ($metrics as $key => $value) {
            $this->line("metric.tsk_price_release.{$key}={$value}");
        }

        return self::SUCCESS;
    }
}
