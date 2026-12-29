<?php

namespace App\Services\Marketplaces\Ozon;

use App\Models\OrderItem;
use App\Models\OzonPosting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Pieces already sold that the 1C stock does not know of: Ozon orders nobody has entered into 1C and lines of open
 * site orders 1C does not hold yet. Orders are read once per instance.
 */
class OzonHolds
{
    /** Older unfinished site orders are forgotten ones; the 1C exchange drops them after the same time. */
    private const ORDER_DAYS = 60;

    /** 1C reads its registers a little before the site stores the answer. */
    private const READ_MINUTES = 5;

    /** States of a posted 1C order whose goods are not reserved in 1C yet. */
    private const NOT_RESERVED = ['ОжидаетсяСогласование', 'ОжидаетсяАвансДоОбеспечения', 'ГотовКОбеспечению', 'ОжидаетсяОбеспечение'];

    /** @var Collection<int, OzonPosting>|null */
    private ?Collection $postings = null;

    /** @var Collection<int, float>|null quantity by product */
    private ?Collection $orders = null;

    /**
     * Sold on Ozon and not in the 1C stock we hold.
     *
     * @param  int  $reserved  what Ozon itself reserves now; an order newer than our last reading of orders is in it only
     */
    public function ozon(string $offerId, int $reserved, ?Carbon $stockAt): int
    {
        $held = $known = 0;
        foreach ($this->postings ??= OzonPosting::query()->whereNotIn('status', OzonPosting::CANCELLED)->get() as $posting) {
            $quantity = (int) collect($posting->products)->where('offer_id', $offerId)->sum('quantity');
            if ($quantity === 0) {
                continue;
            }
            if (in_array($posting->status, OzonPosting::NOT_SHIPPED, true)) {
                $known += $quantity;
            }
            // Entered into 1C counts from the next reading of the 1C stock.
            $entered = $posting->onec_entered_at;
            if ($entered === null || $stockAt === null || $entered->gt($stockAt->copy()->subMinutes(self::READ_MINUTES))) {
                $held += $quantity;
            }
        }

        return $held + max(0, $reserved - $known);
    }

    /** Lines of open kotlov.by orders for our own stock that 1C has not reserved. */
    public function site(int $productId): int
    {
        $this->orders ??= OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('orders.archived_at')
            ->whereIn('orders.status', ['new', 'checking', 'confirmed', 'processing', 'shipped'])
            ->where('orders.created_at', '>', now()->subDays(self::ORDER_DAYS))
            ->whereNotNull('order_items.product_id')
            ->where(fn ($q) => $q->whereNull('order_items.fulfillment_route')
                ->orWhereNotIn('order_items.fulfillment_route', ['supplier_purchase', 'direct_supplier']))
            ->whereNot(fn ($q) => $q->whereNotNull('orders.onec_order_guid')->where('orders.onec_order_guid', '!=', '')
                ->whereNotNull('orders.onec_posted')->where('orders.onec_posted', true)->where('orders.onec_deleted', false)
                ->whereNotNull('orders.onec_state')->whereNotIn('orders.onec_state', self::NOT_RESERVED))
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, SUM(order_items.quantity) as held')
            ->toBase()->pluck('held', 'product_id')->map(fn ($n): float => (float) $n);

        return (int) ceil($this->orders->get($productId, 0.0));
    }
}
