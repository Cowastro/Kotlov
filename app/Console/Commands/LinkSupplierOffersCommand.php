<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\SupplierProduct;
use App\Services\SupplierProductAvailabilityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Attach reviewed price-list offers (supplier_products without a card) to
 * catalogue cards. The supplier syncs keep an existing product_id, so the
 * link survives the next price run. The card gets the offer's retail price
 * only when no other operational supplier prices it.
 */
class LinkSupplierOffersCommand extends Command
{
    protected $signature = 'catalog:link-offers
        {--pair=* : OFFER_ID:PRODUCT_ID — a supplier_products row and the card it belongs to}
        {--apply : Write the links}';

    protected $description = 'Link reviewed unlinked supplier offers to catalogue cards';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $stats = ['pairs' => 0, 'linked' => 0, 'retail_set' => 0, 'skipped' => 0];
        $touched = [];

        foreach ((array) $this->option('pair') as $pair) {
            $stats['pairs']++;
            if (preg_match('/^(\d+):(\d+)$/', trim((string) $pair), $m) !== 1) {
                $this->line('audit.link_offers.skip=0:0:bad_pair');
                $stats['skipped']++;
                continue;
            }
            [$offerId, $productId] = [(int) $m[1], (int) $m[2]];
            $offer = SupplierProduct::query()->with('supplier')->find($offerId);
            $product = Product::query()->find($productId);
            $reason = match (true) {
                $offer === null => 'no_offer',
                $product === null => 'no_card',
                $offer->product_id !== null && (int) $offer->product_id !== $productId => 'offer_has_other_card',
                ! $product->is_active || $product->is_archived => 'card_not_live',
                default => null,
            };
            if ($reason !== null) {
                $this->line("audit.link_offers.skip={$offerId}:{$productId}:{$reason}");
                $stats['skipped']++;
                continue;
            }

            $raw = is_array($offer->raw) ? $offer->raw : [];
            $retail = round((float) ($raw['retail'] ?? 0), 2);
            $otherSupplier = $product->operationalSupplierProducts()
                ->contains(fn (SupplierProduct $item): bool => (int) $item->id !== $offerId)
                || $product->operationalIntegrationProducts()->isNotEmpty();
            $setRetail = $retail > 0 && ! $otherSupplier;

            if ($apply) {
                DB::transaction(function () use ($offer, $product, $retail, $setRetail): void {
                    $offer->forceFill([
                        'product_id' => $product->id,
                        'product_sku' => $product->sku,
                        'match_status' => 'matched',
                        'match_confidence' => 'manual_price_list',
                    ])->save();
                    if ($setRetail) {
                        $product->forceFill(['price' => $retail, 'requires_price_confirmation' => false])->save();
                    }
                });
                $touched[] = (int) $product->id;
            }
            $stats['linked']++;
            $stats['retail_set'] += $setRetail ? 1 : 0;
            $this->line(sprintf('audit.link_offers.pair=%d:%d:%s:%d:%d', $offerId, $productId,
                (string) $offer->supplier?->code ?: 'none', (int) round($retail), $setRetail ? 1 : 0));
        }

        if ($apply && $touched !== []) {
            app(SupplierProductAvailabilityService::class)->refreshMany($touched);
        }

        $this->line('metric.link_offers.status='.($apply ? 'applied' : 'dry_run'));
        foreach ($stats as $name => $value) {
            $this->line("metric.link_offers.{$name}={$value}");
        }

        return self::SUCCESS;
    }
}
