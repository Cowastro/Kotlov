<?php

namespace App\Services\Marketplaces\Ozon;

use App\Models\OzonListing;

/** «Выгодно / невыгодно»: how Ozon compares our price with the same goods elsewhere, and what we can do about it. */
class OzonPriceIndex
{
    public const LABELS = ['super' => 'Супер-выгодный', 'green' => 'Выгодный', 'yellow' => 'Умеренный', 'red' => 'Невыгодный', 'none' => 'Нет индекса'];

    public const SOURCES = ['ozon' => 'На Ozon', 'external' => 'На других площадках', 'self' => 'Наша цена на других площадках'];

    /** The longer names go first: NON_PROFIT contains PROFIT. */
    private const COLORS = ['WITHOUT' => 'none', 'UNSPECIFIED' => 'none', 'SUPER' => 'super', 'NON_PROFIT' => 'red', 'AVG_PROFIT' => 'yellow',
        'RED' => 'red', 'YELLOW' => 'yellow', 'GREEN' => 'green', 'PROFIT' => 'green'];

    public function __construct(private readonly OzonMargin $margin) {}

    /**
     * @param  array<string, mixed>  $item  a good from /v3/product/info/list
     * @return array{color: string, sources: array<string, array{price: float, currency: string, index: ?float}>}|null null: Ozon did not say, the old one stays
     */
    public static function parse(array $item): ?array
    {
        $data = $item['price_indexes'] ?? null;
        if (! is_array($data)) {
            return null;
        }
        $name = strtoupper((string) ($data['color_index'] ?? $data['price_index'] ?? ''));
        $color = null;
        foreach (self::COLORS as $part => $value) {
            if (str_contains($name, $part)) {
                $color = $value;
                break;
            }
        }
        if ($color === null) {
            return null;
        }
        $sources = [];
        foreach (['ozon' => 'ozon_index_data', 'external' => 'external_index_data', 'self' => 'self_marketplaces_index_data'] as $source => $key) {
            $row = (array) ($data[$key] ?? []);
            $price = $row['minimal_price'] ?? $row['min_price'] ?? null;
            if (is_numeric($price) && (float) $price > 0) {
                $index = $row['price_index_value'] ?? null;
                $sources[$source] = ['price' => (float) $price, 'currency' => (string) ($row['minimal_price_currency'] ?? $row['min_price_currency'] ?? ''),
                    'index' => is_numeric($index) && (float) $index > 0 ? (float) $index : null];
            }
        }

        return ['color' => $color, 'sources' => $sources];
    }

    /** The lowest price of a competitor in BYN; our own price on other marketplaces is not one. */
    public static function rival(OzonListing $listing): ?float
    {
        $prices = [];
        foreach (['ozon', 'external'] as $source) {
            $row = $listing->price_index['sources'][$source] ?? null;
            $rate = match ($row['currency'] ?? null) {
                'BYN' => 1.0,
                'RUB' => (float) ($listing->fees['rub_rate'] ?? 0),
                default => 0.0,
            };
            if ($rate > 0) {
                $prices[] = round($row['price'] * $rate, 2);
            }
        }

        return $prices === [] ? null : min($prices);
    }

    /**
     * Only a hint for a person, nothing is changed by it.
     *
     * @param  bool  $keepPrice  ozon_products.json «keep_price»: goods whose price is not lowered for the market
     * @return array{action: string, text: string}|null null: nothing to decide
     */
    public function advice(?OzonListing $listing, ?float $cost, bool $keepPrice): ?array
    {
        if (! $listing || ! in_array($listing->price_index['color'] ?? null, ['red', 'yellow'], true)) {
            return null;
        }
        if ($keepPrice) {
            return ['action' => 'keep', 'text' => 'Цену держим'];
        }
        $rival = self::rival($listing);
        $floor = $this->margin->floor($listing->fees, $cost);
        $price = (float) $listing->price;

        return match (true) {
            $rival === null => ['action' => 'unknown', 'text' => 'Ozon не показал цену конкурента'],
            $rival >= $price => ['action' => 'best', 'text' => 'Не снижать: наша цена не выше конкурентов'],
            $cost === null || $floor === null => ['action' => 'unknown', 'text' => 'Нет закупки или комиссии для расчёта'],
            $rival < $cost => ['action' => 'check', 'text' => 'Проверить сравнение: у конкурента дешевле нашей закупки'],
            $floor <= $rival => ['action' => 'lower', 'text' => 'Можно снизить до '.floor($rival).' BYN'],
            default => ['action' => 'stay', 'text' => 'Не снижать: наш минимум '.$floor.' BYN'],
        };
    }
}
