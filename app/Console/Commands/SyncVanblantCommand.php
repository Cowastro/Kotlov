<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSync;
use App\Services\SupplierProductAvailabilityService;
use App\Services\Suppliers\VanblantCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * «Ванблант» — the main supplier of Plamen: the stock comes from the brand tab of their warehouse sheet, the retail
 * price from the shop pechibani.by, our purchase price is the retail minus 20 % («ОПТ −20%» of the sheet).
 *
 * Every card of the brand takes the retail of the best fitting shop model (colour must not differ; the side of
 * the firebox does not change the price) and the stock of the sheet rows that fit it best (colour and side must
 * not differ; a row fitting two cards equally goes to none). The retail becomes the card price even when other
 * suppliers (Лигмет resells the same stoves) are linked. Shop models and sheet rows without a card are kept as
 * unlinked offers — candidates for new cards.
 *
 *   php artisan supplier:sync-vanblant            # dry run
 *   php artisan supplier:sync-vanblant --apply
 */
class SyncVanblantCommand extends Command
{
    protected $signature = 'supplier:sync-vanblant
        {--brand=plamen : Brand (tab of the sheet and page of the shop)}
        {--apply : Write offers, stock and prices}';

    protected $description = 'Sync stock of «Ванблант» (Google Sheet) and retail of pechibani.by: Plamen';

    public const SUPPLIER_CODE = 'vanblant';

    private const SUPPLIER_NAME = 'Ванблант (Plamen)';

    public function handle(VanblantCatalog $catalog): int
    {
        $brand = (string) $this->option('brand');
        if (! isset(VanblantCatalog::BRANDS[$brand])) {
            $this->error("Бренд {$brand} не настроен.");

            return self::FAILURE;
        }
        $site = $catalog->siteItems($brand);
        $sheet = $catalog->sheetRows($brand);
        $this->line('metric.vanblant.site_rows='.count($site));
        $this->line('metric.vanblant.sheet_rows='.count($sheet));
        if ($sheet === []) {
            $this->error('Таблица остатков не прочиталась — ничего не меняю.');

            return self::FAILURE;
        }

        $offers = $this->offers($brand, $site, $sheet);
        $slugs = DB::table('products')->whereIn('id', array_filter(array_column($offers, 'product_id')))->pluck('slug', 'id');
        foreach ($offers as $offer) {
            $this->line(sprintf('audit.vanblant.offer=%s:%s:%d:%s:%s', $offer['article'], $offer['product_id'] ? ($slugs[$offer['product_id']] ?? '') : 'none',
                $offer['stock'], $offer['retail'] ?: '-', $offer['name']));
        }
        $stats = [
            'offers' => count($offers),
            'linked' => count(array_filter($offers, fn ($o) => $o['product_id'])),
            'unlinked' => count(array_filter($offers, fn ($o) => ! $o['product_id'])),
            'in_stock' => count(array_filter($offers, fn ($o) => $o['stock'] > 0)),
        ];
        if ($this->option('apply')) {
            $stats += $this->apply($brand, $offers, $site !== []);
        }
        foreach ($stats as $key => $value) {
            $this->line("metric.vanblant.{$key}={$value}");
        }

        return self::SUCCESS;
    }

    /**
     * @return list<array{article:string,product_id:?int,name:string,url:string,image:string,retail:float,stock:int,reserved:int,rows:list<array>}>
     */
    private function offers(string $brand, array $site, array $sheet): array
    {
        $brandName = VanblantCatalog::BRANDS[$brand]['name'];
        $brandIds = DB::table('brands')->get(['id', 'name'])
            ->filter(fn ($b) => Str::slug((string) $b->name, '') === Str::slug($brandName, ''))->pluck('id')->all();
        $cards = DB::table('products')->whereIn('brand_id', $brandIds ?: [0])->where('is_archived', false)->orderBy('id')->get(['id', 'name'])
            ->mapWithKeys(fn ($c) => [(int) $c->id => VanblantCatalog::modelKey((string) $c->name)])->all();
        foreach ($site as &$item) {
            $item['key'] = VanblantCatalog::modelKey($item['name']);
        }
        unset($item);
        foreach ($sheet as &$row) {
            $row['key'] = VanblantCatalog::modelKey($row['name']);
        }
        unset($row);

        // Shop model of each card (the side does not change the price).
        $cardSite = [];
        foreach ($cards as $id => $key) {
            $best = null;
            foreach ($site as $i => $item) {
                $fit = VanblantCatalog::fit($key, $item['key'], false);
                if ($fit !== null && ($best === null || $fit > $best[1])) {
                    $best = [$i, $fit];
                }
            }
            if ($best) {
                $cardSite[$id] = $best;
            }
        }
        // Each sheet row goes to the one card it fits best.
        $cardRows = [];
        $freeRows = [];
        foreach ($sheet as $r => $row) {
            $fits = [];
            foreach ($cards as $id => $key) {
                if (($fit = VanblantCatalog::fit($key, $row['key'])) !== null) {
                    $fits[$id] = $fit;
                }
            }
            $top = $fits ? max($fits) : null;
            $ids = array_keys($fits, $top, true);
            if (count($ids) === 1) {
                $cardRows[$ids[0]][] = $r;
            } else {
                $freeRows[] = $r;
            }
        }

        $offers = [];
        $usedSite = [];
        $byItem = [];
        foreach ($cardSite as $id => [$i, $fit]) {
            $byItem[$i][$id] = $fit;
        }
        foreach ($cards as $id => $key) {
            if (! isset($cardSite[$id]) && ! isset($cardRows[$id])) {
                continue;
            }
            $item = isset($cardSite[$id]) ? $site[$cardSite[$id][0]] : null;
            $rows = array_map(fn ($r) => $sheet[$r], $cardRows[$id] ?? []);
            if ($item) {
                $i = $cardSite[$id][0];
                $usedSite[$i] = true;
                // The card fitting the shop model best keeps its id; other cards on the same model get a suffix.
                $order = $byItem[$i];
                uksort($order, fn ($a, $b) => [$order[$b], $a] <=> [$order[$a], $b]);
                $article = 'PB-'.$item['id'].(array_key_first($order) === $id ? '' : '-c'.$id);
            } else {
                $article = $rows[0]['article'] ?: 'PB-c'.$id;
            }
            $offers[] = $this->offer($article, $id, $item, $rows, $site, $rows[0]['name'] ?? '');
        }
        // Shop models without a card take the free sheet rows of the same model.
        foreach ($site as $i => $item) {
            if (isset($usedSite[$i])) {
                continue;
            }
            $rows = [];
            foreach ($freeRows as $n => $r) {
                if (VanblantCatalog::fit($item['key'], $sheet[$r]['key'], false) !== null) {
                    $rows[] = $sheet[$r];
                    unset($freeRows[$n]);
                }
            }
            $offers[] = $this->offer('PB-'.$item['id'], null, $item, $rows, $site, '');
        }
        foreach ($freeRows as $r) {
            $offers[] = $this->offer($sheet[$r]['article'], null, null, [$sheet[$r]], $site, $sheet[$r]['name']);
        }

        return $offers;
    }

    private function offer(string $article, ?int $productId, ?array $item, array $rows, array $site, string $name): array
    {
        $retail = (float) ($item['retail'] ?? 0);
        if (! $item && $rows) {
            // A sheet row without a shop page: the price of the same model in another colour or side.
            foreach ($site as $other) {
                if (VanblantCatalog::fit($rows[0]['key'], ['model' => $other['key']['model'], 'color' => null, 'side' => null], false) !== null) {
                    $retail = (float) $other['retail'];
                    break;
                }
            }
        }

        return [
            'article' => $article,
            'product_id' => $productId,
            'name' => $item['name'] ?? $name,
            'url' => $item['url'] ?? '',
            'image' => $item['image'] ?? '',
            'retail' => $retail,
            'stock' => array_sum(array_column($rows, 'stock')),
            'reserved' => array_sum(array_column($rows, 'reserved')),
            'rows' => array_map(fn ($r) => Arr::only($r, ['article', 'name', 'stock_text', 'next_supply']), $rows),
        ];
    }

    /** @return array<string,int> */
    private function apply(string $brand, array $offers, bool $siteRead): array
    {
        $supplier = Supplier::query()->firstOrCreate(['code' => self::SUPPLIER_CODE], [
            'name' => self::SUPPLIER_NAME,
            'currency' => 'BYN',
            'currency_rate' => 1,
            'is_active' => true,
            'notes' => 'Поставщик Plamen: остатки — Google-таблица склада Ванблант, розница — сайт pechibani.by, закупка = розница −20 %.',
        ]);
        $sync = SupplierSync::query()->updateOrCreate(['key' => 'vanblant_'.$brand], [
            'supplier_id' => $supplier->id,
            'name' => self::SUPPLIER_NAME,
            'code' => self::SUPPLIER_CODE,
            'title' => 'Ванблант: '.VanblantCatalog::BRANDS[$brand]['name'],
            'description' => 'Остатки — лист бренда в Google-таблице склада Ванблант, розница — сайт pechibani.by (цена карточки), закупка = розница −20 %.',
            'command' => 'supplier:sync-vanblant --brand='.$brand,
            'source_url' => VanblantCatalog::BRANDS[$brand]['page'],
            'is_active' => true,
            'last_run_at' => now(),
            'last_status' => 'running',
        ]);
        $stats = ['retail_updated' => 0, 'gone' => 0, 'errors' => 0];
        $seen = [];
        $touched = [];
        foreach ($offers as $offer) {
            try {
                $link = SupplierProduct::query()->where('supplier_id', $supplier->id)->where('supplier_article', $offer['article'])->first()
                    ?? new SupplierProduct(['supplier_id' => $supplier->id]);
                $product = $offer['product_id'] ? Product::query()->find($offer['product_id']) : null;
                $seen[] = $offer['article'];
                $retail = $offer['retail'] > 0 ? $offer['retail'] : ($siteRead ? 0.0 : (float) data_get($link->raw, 'retail', 0));
                $purchase = $retail > 0 ? round($retail * (1 - VanblantCatalog::DEALER_DISCOUNT), 2) : null;
                $stock = $offer['stock'];
                $text = $stock > 0 ? "На складе поставщика: {$stock} шт." : ($offer['reserved'] > 0 ? 'В резерве, под заказ' : 'Под заказ');
                $link->fill([
                    'supplier_article' => $offer['article'],
                    'supplier_sync_id' => $sync->id,
                    'product_id' => $product?->id,
                    'product_sku' => $product?->sku,
                    'supplier_article_normalized' => mb_strtolower($offer['article']),
                    'supplier_article_compact' => mb_strtolower(str_replace(['-', '.', ' '], '', $offer['article'])),
                    'supplier_name' => $offer['name'],
                    'source_url' => $offer['url'] ?: null,
                    'price' => $purchase,
                    'price_byn' => $purchase,
                    'currency' => 'BYN',
                    'currency_rate' => 1,
                    'in_stock' => $stock > 0,
                    'stock_quantity' => $stock > 0 ? $stock : null,
                    'stock_status' => $stock > 0 ? 'in_stock' : 'preorder',
                    'stock_text' => $text,
                    'warehouse_name' => 'Ванблант',
                    'last_stock_synced_at' => now(),
                    'match_status' => $product ? 'matched' : 'unmatched',
                    'match_confidence' => $product ? 'model' : null,
                    'raw' => array_merge(Arr::only((array) $link->raw, ['photo_searched_at', 'deal_by_id', 'no_auto_link']), [
                        'brand' => VanblantCatalog::BRANDS[$brand]['name'], 'retail' => $retail, 'image' => $offer['image'],
                        'reserved' => $offer['reserved'], 'sheet_rows' => $offer['rows'],
                    ]),
                    'last_synced_at' => now(),
                ])->save();
                if (! $product) {
                    continue;
                }
                if ($retail > 0 && (abs((float) $product->price - $retail) > 0.005 || $product->requires_price_confirmation)) {
                    $product->forceFill(['price' => $retail, 'requires_price_confirmation' => false])->save();
                    $stats['retail_updated']++;
                }
                if ($product->brand_id) {
                    $supplier->brands()->syncWithoutDetaching([$product->brand_id]);
                }
                $touched[] = (int) $product->id;
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->warn($offer['article'].': '.$e->getMessage());
            }
        }
        foreach (SupplierProduct::query()->where('supplier_id', $supplier->id)->where('supplier_sync_id', $sync->id)
            ->whereNotIn('supplier_article', $seen)->where('stock_status', '!=', 'out_of_stock')->get() as $gone) {
            $gone->forceFill(['in_stock' => false, 'stock_quantity' => null, 'stock_status' => 'out_of_stock', 'stock_text' => 'Нет у поставщика', 'last_stock_synced_at' => now()])->save();
            $stats['gone']++;
            if ($gone->product_id) {
                $touched[] = (int) $gone->product_id;
            }
        }
        app(SupplierProductAvailabilityService::class)->refreshMany(array_values(array_unique($touched)));
        $sync->forceFill(['last_status' => $stats['errors'] ? 'partial' : 'updated', 'last_exit_code' => $stats['errors'] ? 1 : 0, 'last_run_at' => now()])->save();

        return $stats;
    }
}
