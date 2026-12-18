<?php

namespace App\Support\Catalog;

use App\Models\Brand;
use App\Models\Product;

final class EcokaminSeries
{
    public const SERIES = [
        'alfa' => ['Альфа', 'topki', 'Сравните ширину стекла и способ открытия дверцы. Для угловой облицовки проверьте, с какой стороны находится боковое стекло.'],
        'delta' => ['Дельта', 'topki', 'Для обзора огня из двух зон подойдут угловые топки. Для открытой планировки сравните трёхсторонние модели и размеры под облицовку.'],
        'vega' => ['Вега', 'topki', 'Для широкого портала сравните размеры рамки и глубину установки. У моделей с разной футеровкой посмотрите фотографии топочной камеры.'],
        'bavariya' => ['Бавария', 'pechi-kaminy', 'Для дачи с кухней посмотрите печи с плитой или духовкой. Для небольшой комнаты сравните угловые и пристенные модели по габаритам.'],
        'rio' => ['Рио', 'pechi-kaminy', 'Сравните исполнение основания и расположение дровника. До заказа проверьте габариты камина и диаметр подключения дымохода.'],
    ];

    public static function identify(Product $product): ?string
    {
        if ($product->brand?->slug !== 'ecokamin') {
            return null;
        }
        foreach (self::SERIES as $slug => [$name, $category]) {
            if ($product->category?->slug === $category && preg_match('/\b'.$name.'\b/ui', $product->name)) {
                return $slug;
            }
        }

        return null;
    }

    public static function groups(Brand $brand): array
    {
        if ($brand->slug !== 'ecokamin' || ! $brand->is_active) {
            return [];
        }

        $groups = [];
        foreach ($brand->products()->orderable()->whereHas('category', fn ($q) => $q->where('is_active', true))
            ->with('category:id,slug')->get(['id', 'category_id', 'name']) as $product) {
            $product->setRelation('brand', $brand);
            if ($slug = self::identify($product)) {
                $groups[$slug][] = $product->id;
            }
        }

        return $groups;
    }
}

