<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Support\Promotions\EcokaminPromotion;
use App\Support\Suppliers\EcokaminChannel;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ЭкоКамин December 2026 promotion from the maker's price lists «+ акция от 01.12.26» (database/data/
 * ecokamin_sale_2026_12.json: article, regular and promotional rouble price). New: Мюнхен and Мадрид Гигант −25%,
 * Родос 800/900 −25%, the corner left Прага from stock −30%, Деревенька −25%, Вега and Дельта with white chamotte
 * from stock −25%; the November items continue (−15…−28%). Cards of the running campaign that the lists do not name
 * (Альфа, Primo) keep their November prices: «остальные акции ноября продлеваются».
 *
 * The mailing of 29.12.2026 «Акции в январе 2027» extends everything to 31.01.2027 except two offers it no longer names:
 * the corner left Прага −30% and the corner Дельта −28% run to 31.12.2026, then `january_rub` applies (Прага −20%,
 * Дельта −25% with white chamotte, −20% the rest). routes/console.php re-runs the command on 1 January for them and on
 * 16 January, when the «Новогодний подарок» fireplace returns to −25%. catalog:expire-sale-campaigns restores the
 * regular prices after the end date.
 *
 *   php artisan catalog:apply-ecokamin-december-sale            # dry run
 *   php artisan catalog:apply-ecokamin-december-sale --apply
 */
class ApplyEcokaminDecemberSaleCommand extends Command
{
    protected $signature = 'catalog:apply-ecokamin-december-sale {--apply : Set the promotional prices}';

    protected $description = 'ЭкоКамин December 2026 promotion from the maker\'s price lists';

    private const DATA = 'database/data/ecokamin_sale_2026_12.json';

    /** The last moment of the offers that the January mailing does not extend. */
    public const DECEMBER_ENDS_AT = '2026-12-31 23:59:59';

    /** ЭкоКамин sells to us 25% below any retail price, the promotional one included. */
    public const DEALER_DISCOUNT = 25;

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $supplierId = EcokaminChannel::supplierId();
        if (! $supplierId) {
            $this->error('Поставщик ЭкоКамин не найден.');

            return self::FAILURE;
        }
        $rows = json_decode((string) file_get_contents(base_path(self::DATA)), true) ?: [];
        $byArticle = [];
        foreach ($rows as $row) {
            $byArticle[self::article((string) $row['article'])] ??= $row;
        }

        $productByArticle = [];
        $allArticles = [];
        foreach (EcokaminChannel::links($supplierId)->whereNotNull('product_id')->get(['product_id', 'supplier_article']) as $link) {
            $key = self::article((string) $link->supplier_article);
            $allArticles[$key] = true;
            if (isset($byArticle[$key])) {
                $productByArticle[$key][] = (int) $link->product_id;
            }
        }
        // Cards whose ЭкоКамин link carries no usable article are named by slug in the data file.
        foreach ($byArticle as $key => $row) {
            foreach (Product::query()->whereIn('slug', (array) ($row['slugs'] ?? []))->pluck('id') as $id) {
                $productByArticle[$key][] = (int) $id;
            }
        }
        $rate = EcokaminChannel::rubRate();
        $endsAt = CarbonImmutable::parse(ApplyEcokaminOctoberSaleCommand::ENDS_AT, 'Europe/Minsk')->utc();
        if (now()->gte($endsAt)) {
            $this->error('Акция закончилась: цены не меняем.');

            return self::FAILURE;
        }
        $decemberEndsAt = CarbonImmutable::parse(self::DECEMBER_ENDS_AT, 'Europe/Minsk')->utc();
        $campaign = ApplyEcokaminOctoberSaleCommand::CAMPAIGN;
        $giftId = EcokaminPromotion::giftProduct()?->id;

        $stats = ['price_rows' => count($byArticle), 'rows_on_site' => 0, 'rows_missing' => 0, 'promo' => 0, 'kept_november' => 0, 'low_margin' => 0, 'changed' => 0, 'purchase_set' => 0];
        $writes = [];
        foreach ($byArticle as $key => $row) {
            $ids = array_values(array_unique($productByArticle[$key] ?? []));
            if ($ids === []) {
                $stats['rows_missing']++;
                // Linked articles of the same model (the first six characters) hint at a differently written article.
                $hints = array_slice(array_filter(array_keys($allArticles), fn (string $a): bool => str_starts_with($a, substr($key, 0, 6))), 0, 4);
                $slug = fn (string $a): string => strtolower(trim((string) preg_replace('/[^A-Z0-9]+/', '-', $a), '-'));
                $this->line('audit.ecokamin_sale.missing='.$slug($key).($hints ? '--'.implode('--', array_map($slug, $hints)) : ''));

                continue;
            }
            $stats['rows_on_site']++;
            $isDecemberOffer = isset($row['january_rub']) && now()->lt($decemberEndsAt);
            $promoRub = isset($row['january_rub']) && ! $isDecemberOffer ? $row['january_rub'] : $row['promo_rub'];
            foreach ($ids as $id) {
                // The gift fireplace has a deeper discount with its own end date.
                if ($id === $giftId) {
                    continue;
                }
                $price = round($promoRub * $rate, 2);
                $priceOld = round($row['regular_rub'] * $rate, 2);
                $writes[$id] = ['price' => $price, 'price_old' => $priceOld, 'is_sale' => true, 'sale_campaign' => $campaign, 'sale_ends_at' => $isDecemberOffer ? $decemberEndsAt : $endsAt];
            }
        }

        $products = Product::query()
            ->where(fn ($q) => $q->whereIn('id', array_keys($writes))->orWhere('sale_campaign', $campaign))
            ->where('is_archived', false)
            ->get();
        foreach ($products as $product) {
            if (! isset($writes[$product->id])) {
                // Not in the December lists: the November promotion simply runs on.
                $stats['kept_november']++;
                $writes[$product->id] = ['sale_ends_at' => $endsAt];
                $this->line(sprintf('audit.ecokamin_sale.item=%d:%s:kept:%d:%d', $product->id, $product->slug, (int) $product->price_old, (int) $product->price));

                continue;
            }
            $stats['promo']++;
            $w = $writes[$product->id];
            $cost = round($w['price'] * (100 - self::DEALER_DISCOUNT) / 100, 2);
            $margin = $cost > 0 ? (int) round(($w['price'] - $cost) / $w['price'] * 100) : null;
            if ($margin !== null && $margin < 10) {
                $stats['low_margin']++;
            }
            $this->line(sprintf('audit.ecokamin_sale.item=%d:%s:%d:%d:%d:%s', $product->id, $product->slug,
                (int) round((1 - $w['price'] / $w['price_old']) * 100), (int) round($w['price_old']), (int) round($w['price']), $margin === null ? 'nocost' : 'm'.$margin));
        }

        if ($apply) {
            DB::transaction(function () use ($writes, $products, &$stats, $supplierId, $rate): void {
                foreach ($products as $product) {
                    $product->forceFill($writes[$product->id]);
                    if ($product->isDirty()) {
                        $product->save();
                        $stats['changed']++;
                    }
                    // Purchase = sale price − 25%: the ЭкоКамин link carried the retail price, so every promo looked unprofitable.
                    $costByn = round((float) $product->price * (100 - self::DEALER_DISCOUNT) / 100, 2);
                    $stats['purchase_set'] += EcokaminChannel::links($supplierId)->where('product_id', $product->id)
                        ->where(fn ($q) => $q->whereNull('price_byn')->orWhere('price_byn', '!=', $costByn))
                        ->update(['price_byn' => $costByn, 'price' => round($costByn / $rate, 2), 'updated_at' => now()]);
                }
            });
            Cache::forget('home:data:v6');
            EcokaminPromotion::forget();
        }

        foreach ($stats as $key => $value) {
            $this->line("metric.ecokamin_sale.{$key}={$value}");
        }
        if (! $apply) {
            $this->warn('Предпросмотр: цены не изменены. Для записи добавьте --apply.');
        }

        return self::SUCCESS;
    }

    /** «TDN800В», «KP 001-02В», «TBN800к» => Latin upper case without spaces (the lists mix Cyrillic look-alikes in). */
    public static function article(string $article): string
    {
        $article = mb_strtoupper(preg_replace('/\s+/u', '', $article) ?? $article);

        return strtr($article, ['А' => 'A', 'В' => 'B', 'С' => 'C', 'Е' => 'E', 'Н' => 'H', 'К' => 'K', 'М' => 'M', 'О' => 'O', 'Р' => 'P', 'Т' => 'T', 'Х' => 'X']);
    }
}
