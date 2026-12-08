<?php

namespace App\Services\Shipping;

use Illuminate\Validation\ValidationException;

/** Limits for this express API: https://yandex.ru/support/delivery-profile/ru/api/express/faq */
class YandexDeliveryTariffs
{
    public const LIMITS = [
        'courier' => ['title' => 'Курьер', 'weight' => 10, 'size' => [80, 50, 50], 'use' => 'Лёгкая посылка: счётчик, небольшая арматура, документы. Курьер может быть пешим — автомобиль не гарантирован.'],
        'express' => ['title' => 'Экспресс', 'weight' => 20, 'size' => [100, 60, 50], 'use' => 'Небольшой заказ для перевозки в легковом автомобиле. Для котла, печи или нескольких тяжёлых коробок выбирайте грузовой.'],
        'van' => ['title' => 'S — маленький кузов', 'weight' => 300, 'size' => [170, 96, 90]],
        'lcv_m' => ['title' => 'M — средний кузов', 'weight' => 700, 'size' => [260, 130, 150]],
        'lcv_l' => ['title' => 'L — большой кузов', 'weight' => 1400, 'size' => [380, 180, 180]],
    ];

    public static function limit(string $tariff, ?string $cargoType = null): array
    {
        return self::LIMITS[$tariff === 'cargo' ? ($cargoType ?: 'van') : $tariff] ?? self::LIMITS['express'];
    }

    public static function cargoOptions(): array
    {
        return collect(['van', 'lcv_m', 'lcv_l'])->mapWithKeys(fn ($key) => [$key => self::LIMITS[$key]['title'].' — до '.self::LIMITS[$key]['weight'].' кг; '.implode(' × ', self::LIMITS[$key]['size']).' см'])->all();
    }

    public static function totals(array $packages): array
    {
        $weight = 0;
        $volume = 0;
        $count = 0;
        foreach ($packages as $p) {
            $qty = max(0, (int) ($p['quantity'] ?? 0));
            $count += $qty;
            $weight += max(0, (float) ($p['weight'] ?? 0)) * $qty;
            $volume += max(0, (float) ($p['length'] ?? 0)) * max(0, (float) ($p['width'] ?? 0)) * max(0, (float) ($p['height'] ?? 0)) * $qty / 1000000;
        }

        return ['count' => $count, 'weight' => round($weight, 3), 'volume' => round($volume, 6)];
    }

    public static function validate(array $data): void
    {
        $limit = self::limit($data['tariff'], $data['cargo_type'] ?? null);
        $totals = self::totals($data['packages']);
        $capacity = array_product($limit['size']) / 1000000;
        if ($totals['weight'] > $limit['weight']) {
            throw ValidationException::withMessages(['packages' => 'Суммарный вес всех мест — '.$totals['weight'].' кг. Для «'.$limit['title'].'» максимум '.$limit['weight'].' кг. Выберите другой тариф или больший кузов.']);
        }
        if ($totals['volume'] > $capacity + 0.000001) {
            throw ValidationException::withMessages(['packages' => 'Суммарный объём мест превышает объём выбранного тарифа. Выберите другой тариф или больший кузов.']);
        }
        foreach ($data['packages'] as $p) {
            foreach (['length', 'width', 'height'] as $i => $dimension) {
                if ($p[$dimension] > $limit['size'][$i]) {
                    throw ValidationException::withMessages(['packages' => 'Место не проходит по габаритам «'.$limit['title'].'»: максимум '.implode(' × ', $limit['size']).' см (Д × Ш × В). Проверьте упаковку или выберите больший тариф.']);
                }
            }
        }
    }
}
