<?php

namespace App\Services\Market;

use App\Models\MarketPriceObservation;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\Orders\OrderItemSupplyContextResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The morning view of competitor prices: the latest fresh observation per card and competitor, our price against
 * theirs, and a suggestion that never goes below the minimum margin. Nothing here changes a price.
 */
class CompetitorPriceComparison
{
    /** Within ±1% the prices are treated as equal. */
    public const SAME_PERCENT = 1.0;

    /** We are cheaper by more than this — room to raise the price while staying below the competitor. */
    public const RAISE_PERCENT = 3.0;

    public const UNDERCUT = 0.99;

    public const FRESH_HOURS = 72;

    /** @var array<int, array<string, mixed>> */
    private array $supplyCache = [];

    public function __construct(private readonly OrderItemSupplyContextResolver $supplyContexts) {}

    /** Latest fresh, not rejected observation per (card, competitor) of active competitor sources. */
    public function latestQuery(): Builder
    {
        $latestIds = DB::table('market_price_observations as o')
            ->join('market_price_sources as s', 's.id', '=', 'o.market_price_source_id')
            ->where('s.kind', 'competitor')
            ->where('s.is_active', true)
            ->where('o.observed_at', '>=', now()->subHours(self::FRESH_HOURS))
            ->selectRaw('MAX(o.id)')
            ->groupBy('o.product_id', 'o.market_price_source_id');

        return MarketPriceObservation::query()
            ->whereIn('market_price_observations.id', $latestIds)
            ->where(fn (Builder $query) => $query
                ->whereNull('validation_flags')
                ->orWhere('validation_flags', 'not like', '%rejected_match%'))
            ->whereHas('product', fn (Builder $query) => $query->where('is_active', true)->where('is_archived', false)->where('price', '>', 0));
    }

    /** SQL condition on the latest query: «we are dearer» / «we are cheaper enough to raise» / «same». */
    public function whereStatus(Builder $query, string $status): Builder
    {
        $ours = '(select p.price from products p where p.id = market_price_observations.product_id)';
        $same = self::SAME_PERCENT / 100;

        return match ($status) {
            'dearer' => $query->whereRaw("{$ours} > market_price_observations.price_byn * ?", [1 + $same]),
            'cheaper' => $query->whereRaw("{$ours} < market_price_observations.price_byn * ?", [1 - self::RAISE_PERCENT / 100]),
            'same' => $query->whereRaw("{$ours} between market_price_observations.price_byn * ? and market_price_observations.price_byn * ?", [1 - $same, 1 + $same]),
            default => $query,
        };
    }

    /** @return array<string, mixed> */
    public function analyse(MarketPriceObservation $observation): array
    {
        $product = $observation->product;
        $ours = (float) $product->price;
        $theirs = (float) $observation->price_byn;
        $diff = $theirs > 0 ? round(($ours - $theirs) / $theirs * 100, 1) : null;
        // Exactly the same boundaries as whereStatus(), so a row never sits in «Мы дороже» saying «Цены совпадают».
        $same = self::SAME_PERCENT / 100;
        $status = match (true) {
            $theirs <= 0 => 'unknown',
            $ours > $theirs * (1 + $same) => 'dearer',
            $ours < $theirs * (1 - self::RAISE_PERCENT / 100) => 'cheaper',
            $ours >= $theirs * (1 - $same) => 'same',
            default => 'close',
        };

        $supply = $this->supply($product);
        $purchase = $supply['has_purchase_price'] ? (float) $supply['wholesale_price'] : null;
        $minimumMargin = (float) config('shop.order_management.minimum_margin_percent', 10);
        $suggested = in_array($status, ['dearer', 'cheaper'], true) ? $this->round($theirs * self::UNDERCUT) : null;
        $note = match ($status) {
            'dearer' => 'Мы дороже — предложена цена на 1% ниже конкурента.',
            'cheaper' => 'Мы заметно дешевле — можно поднять цену и остаться ниже конкурента.',
            'same' => 'Цены совпадают.',
            'close' => 'Мы немного дешевле — менять не нужно.',
            default => '',
        };
        if ($suggested !== null && $purchase !== null) {
            $marginAtSuggested = $suggested > 0 ? ($suggested - $purchase) / $suggested * 100 : null;
            if ($status === 'dearer' && $marginAtSuggested !== null && $marginAtSuggested < $minimumMargin) {
                $floor = $this->round($purchase / (1 - $minimumMargin / 100));
                $suggested = $floor < $ours ? $floor : null;
                $note = $suggested
                    ? 'Цену конкурента не догнать: при '.number_format($minimumMargin, 0).'% маржи ниже '.number_format($floor, 2, '.', ' ').' BYN нельзя.'
                    : 'Снижать нельзя: цена конкурента ниже нашей минимальной маржи.';
            }
        }

        return [
            'our_price' => $ours,
            'their_price' => $theirs,
            'diff_percent' => $diff,
            'status' => $status,
            'purchase_price' => $purchase,
            'current_margin_percent' => $purchase !== null && $ours > 0 ? round(($ours - $purchase) / $ours * 100, 1) : null,
            'suggested_price' => $suggested,
            'suggested_margin_percent' => $suggested !== null && $purchase !== null && $suggested > 0
                ? round(($suggested - $purchase) / $suggested * 100, 1)
                : null,
            'note' => $note,
        ];
    }

    /** @return array{dearer: int, cheaper: int, same: int, total: int, unconfirmed: int} */
    public function digest(): array
    {
        $count = fn (string $status): int => $this->whereStatus($this->latestQuery(), $status)->count();

        return [
            'dearer' => $count('dearer'),
            'cheaper' => $count('cheaper'),
            'same' => $count('same'),
            'total' => $this->latestQuery()->count(),
            'unconfirmed' => $this->latestQuery()->where('is_confirmed', false)->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function supply(Product $product): array
    {
        if (! isset($this->supplyCache[$product->id])) {
            $item = new OrderItem(['product_id' => $product->id, 'price' => (float) $product->price, 'quantity' => 1]);
            $item->setRelation('product', $product);
            $this->supplyCache[$product->id] = $this->supplyContexts->resolve($item);
        }

        return $this->supplyCache[$product->id];
    }

    /** Whole roubles for anything from 100 BYN, kopecks below. */
    private function round(float $price): float
    {
        return $price >= 100 ? floor($price) : round($price, 2);
    }
}
