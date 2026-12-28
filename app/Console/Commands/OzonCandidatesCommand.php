<?php

namespace App\Console\Commands;

use App\Models\OneCItem;
use App\Services\Integrations\OneCBridge\OneCStock;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Goods of our own 1C warehouse worth trying on Ozon. The output may be read in public logs: the cost is not
 * printed, only the markup class of the site price (a — from 60%, b — from 35%, c — less, n — cost unknown).
 */
class OzonCandidatesCommand extends Command
{
    protected $signature = 'ozon:candidates {--min=3 : Free pieces at least} {--min-price=30} {--max-price=600}';

    protected $description = 'List goods of our 1C warehouse that could be sold on Ozon';

    public function handle(): int
    {
        $shown = 0;
        OneCItem::query()->with('product.brand')->whereNotNull('product_id')->where('is_folder', false)->where('deletion_mark', false)
            ->where('link_conflict', false)->where('stock_on_hand', '>', 0)->orderBy('product_id')->get()
            ->each(function (OneCItem $item) use (&$shown): void {
                $card = $item->product;
                $price = (float) $card?->price;
                $free = (int) floor(OneCStock::free($item));
                if (! $card?->is_active || $free < (int) $this->option('min') || $price < (float) $this->option('min-price') || $price > (float) $this->option('max-price')) {
                    return;
                }
                $markup = $item->cost_gross > 0 ? $price / $item->cost_gross - 1 : null;
                $this->line(sprintf('audit.ozon_candidates.item=%d:%s:%s:%d:%d:%s:%d', $card->id, Str::slug((string) $card->brand?->name) ?: 'none',
                    Str::slug(Str::limit((string) $card->name, 120, '')) ?: 'none', $free, (int) round($price),
                    match (true) {
                        $markup === null => 'n', $markup >= 0.6 => 'a', $markup >= 0.35 => 'b', default => 'c',
                    }, count($card->imagePaths())));
                $shown++;
            });
        $this->line('metric.ozon_candidates.items='.$shown);

        return self::SUCCESS;
    }
}
