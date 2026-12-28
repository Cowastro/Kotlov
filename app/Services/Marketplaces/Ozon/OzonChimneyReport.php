<?php

namespace App\Services\Marketplaces\Ozon;

use App\Models\Brand;
use App\Models\OneCItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\ChimneyDiameterQuickFilter;
use App\Services\Integrations\OneCBridge\OneCItemCosts;
use App\Services\Integrations\OneCBridge\OneCStock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Stainless chimney parts of «Теплов и Сухов» that are in stock: purchase, the price Ozon needs, profit and what the
 * card lacks for Ozon. Reads the site's own data only; nothing is sent to Ozon.
 */
class OzonChimneyReport
{
    public const GAP_COST = 'cost';

    public const GAP_ONEC_STOCK = 'onec_stock';

    public const GAP_WEIGHT = 'weight';

    public const GAP_SIZE = 'size';

    public const GAP_NO_VOLUME = 'no_volume';

    public const GAP_NO_PHOTO = 'no_photo';

    public const GAP_ONE_PHOTO = 'one_photo';

    public const GAP_STEEL = 'steel';

    public const GAP_THICKNESS = 'thickness';

    public const GAP_DIAMETER = 'diameter';

    public const GAP_LENGTH = 'length';

    public const GAP_TEXT = 'text';

    public const GAP_DOCUMENT = 'document';

    /** Without these a card is still accepted: they only make it weaker or are asked for later. */
    public const SOFT_GAPS = [self::GAP_ONE_PHOTO, self::GAP_TEXT, self::GAP_DOCUMENT];

    private const CACHE_KEY = 'ozon:chimney-report:v1';

    private const RATE_KEY = 'ozon:chimney-report:rub-rate';

    public function __construct(
        private readonly OzonPriceCalculator $prices,
        private readonly ChimneyParcel $parcels,
        private readonly ChimneyDiameterQuickFilter $chimney,
    ) {}

    /** @return array<string, string> */
    public static function gapLabels(): array
    {
        return [
            self::GAP_COST => 'нет закупки',
            self::GAP_ONEC_STOCK => 'нет свободного остатка в 1С',
            self::GAP_WEIGHT => 'нет веса',
            self::GAP_SIZE => 'нет габаритов упаковки',
            self::GAP_NO_VOLUME => 'объём не определить',
            self::GAP_NO_PHOTO => 'нет фото',
            self::GAP_ONE_PHOTO => 'только одно фото',
            self::GAP_STEEL => 'не указана сталь',
            self::GAP_THICKNESS => 'не указана толщина',
            self::GAP_DIAMETER => 'не указан диаметр',
            self::GAP_LENGTH => 'не указана длина',
            self::GAP_TEXT => 'нет описания',
            self::GAP_DOCUMENT => 'нет сертификата или декларации',
        ];
    }

    /** @return array{rows: Collection<int, array<string, mixed>>, rate: float, built_at: string} */
    public function build(float $markup): array
    {
        $base = Cache::remember(self::CACHE_KEY, now()->addMinutes(10), fn (): array => [
            'rows' => $this->baseRows(), 'built_at' => now()->format('d.m.Y H:i'),
        ]);
        $rate = $this->rubRate();

        return ['rows' => collect($base['rows'])->map(fn (array $row): array => $row + $this->money($row, $markup, $rate)),
            'rate' => $rate, 'built_at' => $base['built_at']];
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget(self::RATE_KEY);
    }

    /** @return list<array<string, mixed>> */
    private function baseRows(): array
    {
        $brands = Brand::query()->where('name', config('ozon.chimney_report.brand'))->pluck('id');
        $rows = [];
        Product::query()->active()->notArchived()->whereIn('brand_id', $brands)
            // Whole supplier rows: the purchase needs their «raw» to know a price without VAT.
            ->with(['category:id,name', 'attributeValues.attribute', 'oneCItems',
                'supplierProducts.supplier.latestChannelTransition',
                'integrationProducts.source.supplier', 'integrationProducts.source.latestSuccessfulCatalogExchangeRun',
                'purchasePriceSources.supplier'])
            ->chunkById(200, function (Collection $products) use (&$rows): void {
                foreach ($products as $product) {
                    $name = html_entity_decode((string) $product->name);
                    $stock = $product->confirmedStockQuantity();
                    if ($stock > 0 && preg_match('/'.implode('|', config('ozon.chimney_report.not_steel')).'/ui', $name) !== 1) {
                        $rows[] = $this->baseRow($product, $name, $stock);
                    }
                }
            });

        return $rows;
    }

    /** @return array<string, mixed> */
    private function baseRow(Product $product, string $name, float $stock): array
    {
        $items = $product->oneCItems->where('is_folder', false)->where('deletion_mark', false);
        $cost = $this->cost($product, $items);
        $parcel = $this->parcels->of($product);
        $onecFree = (float) $items->sum(fn (OneCItem $item): float => OneCStock::free($item));

        return [
            'id' => $product->id,
            'sku' => (string) $product->sku,
            'name' => $name,
            'category' => (string) $product->category?->name,
            'type' => ChimneyParcel::isPipe($name) ? 'Труба дымоходная' : (preg_match('/^комплект дымохода/ui', $name) ? 'Комплект дымохода' : 'Элемент дымохода'),
            'site_price' => (float) $product->price,
            'stock' => $stock,
            'onec_stock' => $onecFree,
            'cost' => $cost['cost'] ?? null,
            'cost_label' => $cost['label'] ?? null,
            'weight' => $parcel['weight'],
            'litres' => $parcel['litres'],
            'litres_source' => $parcel['source'],
            'photos' => count($product->imagePaths()),
            'gaps' => $this->gaps($product, $name, $cost, $parcel, $onecFree),
        ];
    }

    /** The 1C cost of the item with the largest free stock; without one, the lowest supplier purchase price. */
    private function cost(Product $product, Collection $items): ?array
    {
        $item = $items->filter(fn (OneCItem $item): bool => (float) $item->cost_gross > 0)
            ->sortByDesc(fn (OneCItem $item): float => OneCStock::free($item))->first();
        if ($item) {
            return OneCItemCosts::basis($item);
        }
        $basis = OneCItemCosts::cardSupplierBasis($product);

        return $basis ? $basis + ['label' => 'закупка поставщика'] : null;
    }

    /** @return list<string> */
    private function gaps(Product $product, string $name, ?array $cost, array $parcel, float $onecFree): array
    {
        $photos = count($product->imagePaths());
        $specs = $product->specs ?? [];
        // Clamps, plates and brackets are not described by the steel and the wall of a tube.
        $tube = preg_match('/хомут|креплени|кронштейн|фартук|лист|проход|розет|сетка|бак|штанга|сквозная/ui', ChimneyParcel::withoutClamp($name)) !== 1;
        $documents = json_encode($product->documents ?? [], JSON_UNESCAPED_UNICODE) ?: '';

        return array_keys(array_filter([
            self::GAP_COST => $cost === null,
            self::GAP_ONEC_STOCK => $onecFree <= 0,
            self::GAP_WEIGHT => $parcel['weight'] === null,
            self::GAP_SIZE => $parcel['source'] !== ChimneyParcel::PACKED,
            self::GAP_NO_VOLUME => $parcel['litres'] === null,
            self::GAP_NO_PHOTO => $photos === 0,
            self::GAP_ONE_PHOTO => $photos === 1,
            self::GAP_STEEL => $tube && $this->chimney->steelGrade($name, $specs) === null,
            self::GAP_THICKNESS => $tube && $this->chimney->wallThickness($name) === null && ! self::hasSpec($specs, '/толщина/ui'),
            self::GAP_DIAMETER => $tube && ChimneyParcel::outerDiameter($name) === null && ! self::hasSpec($specs, '/диаметр/ui'),
            self::GAP_LENGTH => ChimneyParcel::isPipe($name) && ChimneyParcel::length($name) === null && ! self::hasSpec($specs, '/^\s*длина/ui'),
            self::GAP_TEXT => trim(strip_tags((string) $product->content)) === '' && trim((string) $product->short_description) === '',
            self::GAP_DOCUMENT => preg_match('/сертификат|декларац/ui', $documents) !== 1,
        ]));
    }

    private static function hasSpec(array $specs, string $pattern): bool
    {
        return collect($specs)->contains(function (mixed $value, int|string $key) use ($pattern): bool {
            [$name, $value] = is_array($value) ? [(string) ($value['key'] ?? ''), $value['value'] ?? null] : [(string) $key, $value];

            return filled($value) && preg_match($pattern, $name) === 1;
        });
    }

    /**
     * Money of a row in BYN; the Ozon price also in RUB, as the tariff is set in it.
     *
     * @return array<string, float|bool|null>
     */
    private function money(array $row, float $markup, float $rate): array
    {
        $empty = ['ready' => array_diff($row['gaps'], self::SOFT_GAPS) === [], 'ozon_rub' => null, 'ozon_price' => null, 'break_even' => null,
            'fees' => null, 'profit' => null, 'profit_at_site_price' => null, 'times_site' => null];
        if ($row['cost'] === null || $row['litres'] === null || $rate <= 0) {
            return $empty;
        }
        $rub = $this->prices->priceFor($row['cost'] * (1 + $markup / 100) / $rate, $row['litres']);
        $payout = $this->prices->payout($rub, $row['litres']) * $rate;
        $price = round($rub * $rate, 2);

        return [
            'ozon_rub' => $rub,
            'ozon_price' => $price,
            'break_even' => round($this->prices->priceFor($row['cost'] / $rate, $row['litres']) * $rate, 2),
            'fees' => round($price - $payout, 2),
            'profit' => round($payout - $row['cost'], 2),
            'profit_at_site_price' => $row['site_price'] > 0
                ? round($this->prices->payout($row['site_price'] / $rate, $row['litres']) * $rate - $row['cost'], 2) : null,
            'times_site' => $row['site_price'] > 0 ? round($price / $row['site_price'], 2) : null,
        ] + $empty;
    }

    /** BYN for one RUB: the National Bank rate, or the last one saved for a supplier in RUB. */
    private function rubRate(): float
    {
        $rate = (float) Cache::get(self::RATE_KEY, 0);
        if ($rate > 0) {
            return $rate;
        }
        try {
            $answer = Http::timeout(5)->get('https://api.nbrb.by/exrates/rates/RUB?parammode=2')->throw()->json();
            $rate = (float) ($answer['Cur_OfficialRate'] ?? 0) / max(1, (int) ($answer['Cur_Scale'] ?? 100));
        } catch (Throwable) {
            $rate = 0.0;
        }
        if ($rate > 0) {
            Cache::put(self::RATE_KEY, $rate, now()->addHours(6));

            return $rate;
        }

        return (float) Supplier::query()->where('currency', 'RUB')->where('currency_rate', '>', 0)->latest('updated_at')->value('currency_rate');
    }
}
