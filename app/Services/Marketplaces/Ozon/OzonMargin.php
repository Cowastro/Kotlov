<?php

namespace App\Services\Marketplaces\Ozon;

use App\Models\OneCItem;
use App\Services\Integrations\OneCBridge\OneCItemCosts;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * What is left from one piece sold on Ozon (FBS, from Belarus) after its fees and the 1C cost, before our taxes.
 * The commission comes from Ozon with ozon:pull, the delivery from the tariff table of Ozon
 * (database/data/ozon_fbs_logistics.json: roubles, by volume and region; a new table has to be put there by hand).
 */
class OzonMargin
{
    /** Shown on the page, near to far; the table has every region. */
    public const REGIONS = ['Беларусь' => 'Беларусь', 'Москва, МО и Дальние регионы' => 'Москва', 'Санкт-Петербург и СЗО' => 'Санкт-Петербург',
        'Екатеринбург' => 'Екатеринбург', 'Новосибирск' => 'Новосибирск', 'Дальний Восток' => 'Дальний Восток'];

    /** Goods up to this price, in roubles, travel cheaper. */
    private const CHEAP_RUB = 300;

    /** The least profit from the cost, in percent, on a sale to Moscow. */
    public const MIN_MARKUP = 18;

    /** @var array<string, mixed>|null */
    private ?array $tariffs = null;

    public function tariffsFrom(): string
    {
        return (string) $this->tariffs()['valid_from'];
    }

    /**
     * The dearest of the 1C items of a card: the margin is never shown better than it is.
     *
     * @param  Collection<int, OneCItem>  $items
     * @return array{cost: float, label: string}|null
     */
    public function cost(Collection $items): ?array
    {
        return $items->map(fn (OneCItem $item): ?array => OneCItemCosts::basis($item))->filter()->sortByDesc('cost')->first();
    }

    /**
     * @param  array<string, mixed>|null  $fees  OzonListing::fees
     * @return array{commission: float, percent: float, acquiring: float, handling: float, regions: array<string, array{delivery: float, profit: ?float, percent: ?float}>}|null null: Ozon has not told its fees yet
     */
    public function quote(?array $fees, float $price, ?float $cost): ?array
    {
        foreach (['percent', 'acquiring_percent', 'handling', 'volume_l', 'rub_rate'] as $key) {
            if (! is_numeric($fees[$key] ?? null)) {
                return null;
            }
        }
        // Ozon answers 0 % while it is still creating the card: that is «not known yet», not a free sale.
        if ($price <= 0 || $fees['percent'] <= 0 || $fees['volume_l'] <= 0 || $fees['rub_rate'] <= 0) {
            return null;
        }
        $commission = $price * $fees['percent'] / 100;
        $acquiring = $price * $fees['acquiring_percent'] / 100;
        $regions = [];
        foreach ($this->delivery((float) $fees['volume_l'], $price / $fees['rub_rate'] <= self::CHEAP_RUB) as $region => $roubles) {
            $delivery = $roubles * $fees['rub_rate'];
            $profit = $cost === null ? null : $price - $commission - $acquiring - $fees['handling'] - $delivery - $cost;
            $regions[$region] = ['delivery' => round($delivery, 2), 'profit' => $profit === null ? null : round($profit, 2),
                'percent' => $profit === null ? null : round($profit / $price * 100, 1)];
        }

        return ['commission' => round($commission, 2), 'percent' => (float) $fees['percent'], 'acquiring' => round($acquiring, 2),
            'handling' => round((float) $fees['handling'], 2), 'regions' => $regions];
    }

    /**
     * The lowest whole price that still leaves MIN_MARKUP.
     *
     * @param  array<string, mixed>|null  $fees  OzonListing::fees
     */
    public function floor(?array $fees, ?float $cost): ?int
    {
        if ($cost === null || $cost <= 0 || $this->quote($fees, 1, $cost) === null) {
            return null;
        }
        $kept = 1 - ($fees['percent'] + $fees['acquiring_percent']) / 100;
        if ($kept <= 0) {
            return null;
        }
        foreach ([true, false] as $cheap) {
            $delivery = $this->delivery((float) $fees['volume_l'], $cheap)['Москва'] * $fees['rub_rate'];
            $price = (int) ceil(round(($cost * (1 + self::MIN_MARKUP / 100) + $fees['handling'] + $delivery) / $kept, 4));
            if ($cheap && $price / $fees['rub_rate'] <= self::CHEAP_RUB) {
                return $price;
            }
        }

        return $price;
    }

    /** @return array<string, float> roubles by the shown regions */
    private function delivery(float $volume, bool $cheap): array
    {
        $tariffs = $this->tariffs();
        foreach ($tariffs['rows'] as $row) {
            if ($row['up_to_l'] === null || $volume <= $row['up_to_l']) {
                $prices = array_combine($tariffs['clusters'], $row[$cheap ? 'cheap' : 'usual']);

                return array_combine(array_values(self::REGIONS), array_map(fn (string $cluster): float => (float) $prices[$cluster], array_keys(self::REGIONS)));
            }
        }

        throw new RuntimeException('В тарифах Ozon нет объёма '.$volume.' л.');
    }

    /** @return array<string, mixed> */
    private function tariffs(): array
    {
        return $this->tariffs ??= json_decode((string) file_get_contents(database_path('data/ozon_fbs_logistics.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
