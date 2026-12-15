<?php

namespace App\Services\Pricing;

use App\Models\Product;
use App\Models\ProductRetailProposal;
use App\Models\SupplierProduct;
use Illuminate\Support\Facades\DB;

/**
 * One retail price per card, from its suppliers: the minimum over the card's operational supplier offers that are in
 * stock or on order. Each offer gives its recommended retail (supplier_products.raw.retail); where it gives no margin
 * (empty or not above its BYN purchase price) its market price (raw.market_price) is used instead, as in
 * SyncChistyBeregCommand::retailPrice; with neither the offer is left out.
 *
 * A current matched offer with positive stock and a sane recommended retail takes precedence over stale/preorder
 * prices and clears the price hold. Without that evidence the hold and manager proposal workflow remain intact.
 * A card priced by 1C (onec_retail_byn) or on sale now is not touched: its price is not the suppliers' to set.
 *
 * Used by the Чистый берег import; the other syncs (АТМОС, БЛК7, Акватеплосервис…) can move to it later.
 */
final class SupplierRetailPrice
{
    /** A «retail» far above the purchase price is a different currency or unit, not a retail price. */
    public const MAX_MARKUP = 2.5;

    /** @var list<string> */
    public const ON_ORDER = ['preorder', 'on_order'];

    /**
     * @return array{price: float, supplier_id: int, supplier_product_id: int, basis: string}|null
     */
    public function candidate(Product $product): ?array
    {
        if ($verified = $this->confirmedStockCandidate($product)) {
            return $verified;
        }
        $best = null;
        foreach ($product->operationalSupplierProducts() as $offer) {
            $price = $this->offerRetail($offer);
            if ($price === null || ($best !== null && $price['price'] >= $best['price'] - 0.005)) {
                continue;
            }
            $best = $price + ['supplier_id' => (int) $offer->supplier_id, 'supplier_product_id' => (int) $offer->id];
        }

        return $best;
    }

    /** A fresh price and quantity must belong to the same matched supplier row. */
    private function confirmedStockCandidate(Product $product): ?array
    {
        $best = null;
        foreach ($product->operationalSupplierProducts() as $offer) {
            if ($offer->match_status !== 'matched' || $offer->match_confidence === 'brand_assignment'
                || ! $offer->hasFreshPositiveStock() || ! $offer->last_synced_at
                || $offer->last_synced_at->lt(now()->subHours(SupplierProduct::STALE_AFTER_HOURS))
                || (float) $offer->price_byn <= 0) {
                continue;
            }
            $price = $this->offerRetail($offer);
            if ($price === null || $price['basis'] !== 'rrc'
                || ($best !== null && $price['price'] >= $best['price'] - 0.005)) {
                continue;
            }
            $best = $price + ['supplier_id' => (int) $offer->supplier_id, 'supplier_product_id' => (int) $offer->id];
        }

        return $best;
    }

    /** @return array{price: float, basis: string}|null */
    public function offerRetail(SupplierProduct $offer): ?array
    {
        if (! $offer->in_stock && ! in_array($offer->stock_status, self::ON_ORDER, true)) {
            return null;
        }
        $raw = (array) $offer->raw;
        $purchase = (float) $offer->price_byn;
        $sane = fn (float $price): bool => $price > 0 && ($purchase <= 0 || ($price > $purchase + 0.005 && $price <= $purchase * self::MAX_MARKUP));
        if (is_numeric($raw['retail'] ?? null) && $sane((float) $raw['retail'])) {
            return ['price' => round((float) $raw['retail'], 2), 'basis' => 'rrc'];
        }
        if (is_numeric($raw['market_price'] ?? null) && $sane((float) $raw['market_price'])) {
            return ['price' => round((float) $raw['market_price'], 2), 'basis' => 'market'];
        }

        return null;
    }

    /**
     * Apply the rule to one card.
     *
     * @return array{action: string, before: float, candidate: array|null, proposal_id?: int}
     *                                                                                        action: updated | unchanged | proposed | no_candidate | onec | sale
     */
    public function apply(Product $product, string $source): array
    {
        $before = round((float) $product->price, 2);
        $candidate = $this->candidate($product);
        if ($candidate === null) {
            return ['action' => 'no_candidate', 'before' => $before, 'candidate' => null];
        }
        if ((float) $product->onec_retail_byn > 0) {
            return ['action' => 'onec', 'before' => $before, 'candidate' => $candidate];
        }
        if ($product->onSaleNow()) {
            return ['action' => 'sale', 'before' => $before, 'candidate' => $candidate];
        }
        $same = abs($before - $candidate['price']) < 0.005;
        if ($product->requires_price_confirmation && $this->confirmedStockCandidate($product) !== null) {
            return DB::transaction(function () use ($product, $before, $candidate, $same): array {
                $product->forceFill(['price' => $candidate['price'], 'requires_price_confirmation' => false])->save();
                $this->supersede($product);

                return ['action' => $same ? 'unchanged' : 'updated', 'before' => $before, 'candidate' => $candidate];
            });
        }
        if ($product->requires_price_confirmation && $same) {
            // Nothing to propose: the suppliers' minimum is the held price itself; a stale proposal is closed.
            $this->supersede($product);

            return ['action' => 'held_unchanged', 'before' => $before, 'candidate' => $candidate];
        }
        if ($product->requires_price_confirmation) {
            return ['action' => 'proposed', 'before' => $before, 'candidate' => $candidate, 'proposal_id' => $this->propose($product, $before, $candidate, $source)];
        }
        // Without a hold an open proposal is stale: the price follows the suppliers again.
        $this->supersede($product);
        if ($same) {
            return ['action' => 'unchanged', 'before' => $before, 'candidate' => $candidate];
        }
        $product->forceFill(['price' => $candidate['price']])->save();

        return ['action' => 'updated', 'before' => $before, 'candidate' => $candidate];
    }

    private function supersede(Product $product): void
    {
        ProductRetailProposal::query()->where('product_id', $product->id)->where('state', ProductRetailProposal::OPEN)->update(['state' => 'superseded', 'updated_at' => now()]);
    }

    /** One open proposal per card: a repeat with the same numbers changes nothing, new numbers update it. */
    private function propose(Product $product, float $before, array $candidate, string $source): int
    {
        return DB::transaction(function () use ($product, $before, $candidate, $source): int {
            $open = ProductRetailProposal::query()->where('product_id', $product->id)->where('state', ProductRetailProposal::OPEN)->lockForUpdate()->orderBy('id')->get();
            $keep = $open->shift();
            $open->each(fn (ProductRetailProposal $extra) => $extra->update(['state' => 'superseded']));
            $values = ['current_price' => $before, 'proposed_price' => $candidate['price'], 'supplier_id' => $candidate['supplier_id'],
                'supplier_product_id' => $candidate['supplier_product_id'], 'basis' => $candidate['basis'], 'source' => $source];
            if (! $keep) {
                // The manager already dismissed these very numbers: not asked again.
                $dismissed = ProductRetailProposal::query()->where('product_id', $product->id)->where('state', 'dismissed')->latest('id')->first();
                if ($dismissed && abs((float) $dismissed->proposed_price - $candidate['price']) < 0.005 && (int) $dismissed->supplier_id === $candidate['supplier_id']) {
                    return $dismissed->id;
                }

                return ProductRetailProposal::query()->create($values + ['product_id' => $product->id, 'state' => ProductRetailProposal::OPEN])->id;
            }
            $keep->fill($values);
            if ($keep->isDirty()) {
                $keep->save();
            }

            return $keep->id;
        });
    }

    /** A manager accepts the proposal: the price is set and the hold is lifted by a person, not by the import. */
    public function accept(ProductRetailProposal $proposal, int $userId): void
    {
        DB::transaction(function () use ($proposal, $userId): void {
            $proposal->product->forceFill(['price' => $proposal->proposed_price, 'requires_price_confirmation' => false])->save();
            $proposal->update(['state' => 'applied', 'decided_by' => $userId, 'decided_at' => now()]);
        });
    }

    public function dismiss(ProductRetailProposal $proposal, int $userId): void
    {
        $proposal->update(['state' => 'dismissed', 'decided_by' => $userId, 'decided_at' => now()]);
    }
}
