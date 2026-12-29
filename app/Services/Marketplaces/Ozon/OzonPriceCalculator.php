<?php

namespace App\Services\Marketplaces\Ozon;

/** What Ozon keeps from a sale and the price that leaves the wanted sum, all in RUB. */
class OzonPriceCalculator
{
    public function commissionRate(float $price): float
    {
        foreach (config('ozon.commission') as $tier) {
            if ($tier['up_to'] === null || $price <= $tier['up_to']) {
                return (float) $tier['rate'];
            }
        }

        return 0.0;
    }

    /** Between the known volumes the fee grows evenly; past the last one it keeps the last slope. */
    public function delivery(float $litres): float
    {
        $points = config('ozon.delivery');
        $volumes = array_keys($points);
        if ($litres <= $volumes[0]) {
            return (float) $points[$volumes[0]];
        }
        $last = count($volumes) - 1;
        for ($i = 1; $i <= $last; $i++) {
            if ($litres <= $volumes[$i] || $i === $last) {
                [$from, $to] = [$volumes[$i - 1], $volumes[$i]];

                return round($points[$from] + ($litres - $from) * ($points[$to] - $points[$from]) / ($to - $from), 2);
            }
        }

        return (float) $points[$volumes[$last]];
    }

    /** What is left for the seller from a sale at the price. */
    public function payout(float $price, float $litres): float
    {
        return round($price * (1 - $this->commissionRate($price) - (float) config('ozon.acquiring')) - $this->delivery($litres), 2);
    }

    /** The lowest whole price that leaves at least the wanted sum. */
    public function priceFor(float $payout, float $litres): float
    {
        $floor = 0.0;
        foreach (config('ozon.commission') as $tier) {
            $price = max($floor + 1, ceil(round(($payout + $this->delivery($litres)) / (1 - $tier['rate'] - (float) config('ozon.acquiring')), 6)));
            if ($tier['up_to'] === null || $price <= $tier['up_to']) {
                return (float) $price;
            }
            $floor = (float) $tier['up_to'];
        }

        return 0.0;
    }
}
