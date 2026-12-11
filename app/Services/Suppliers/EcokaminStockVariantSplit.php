<?php

namespace App\Services\Suppliers;

use App\Models\Product;
use App\Models\SupplierProduct;
use App\Services\EcokaminWarehouseStockImporter;
use App\Support\Suppliers\EcokaminChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Explicit operator-approved variant repair. Never infer identity from a name. */
final class EcokaminStockVariantSplit
{
    public function split(array $payload, array $variants): array
    {
        return DB::transaction(function () use ($payload, $variants): array {
            $supplierId = EcokaminChannel::supplierId();
            $prepared = [];
            foreach ($variants as $variant) {
                $parent = Product::whereKey($variant['parent_id'])->lockForUpdate()->firstOrFail();
                if ($parent->sku !== $variant['parent_sku']) {
                    throw new RuntimeException('Исходная карточка изменилась.');
                }
                $rows = collect($payload['items'])->where('article', $variant['article']);
                if ($rows->count() !== 1) {
                    throw new RuntimeException('Нужна ровно одна строка точного артикула.');
                }
                $target = Product::where('sku', $variant['sku'])->first();
                if ($target && ($target->brand_id !== $parent->brand_id || $target->category_id !== $parent->category_id || $target->id === $parent->id)) {
                    throw new RuntimeException('SKU занят другой карточкой.');
                }
                $links = SupplierProduct::where('supplier_id', $supplierId)->where('supplier_article', $variant['article'])->lockForUpdate()->get();
                if ($links->count() > 1 || $links->contains(fn ($link) => ! in_array($link->product_id, [$parent->id, $target?->id], true))) {
                    throw new RuntimeException('Артикул уже связан с другой карточкой.');
                }
                $prepared[] = compact('variant', 'parent', 'target') + ['row' => $rows->first()];
            }
            $results = [];
            foreach ($prepared as $item) {
                ['variant' => $v, 'parent' => $parent, 'target' => $target, 'row' => $row] = $item;
                $created = ! $target;
                if (! $target) {
                    $slug = Str::slug($v['sku']);
                    if (Product::where('slug', $slug)->exists()) {
                        throw new RuntimeException('Slug новой карточки уже занят.');
                    }
                    $target = Product::create(['sku' => $v['sku'], 'slug' => $slug,
                        'name' => $row['name'].' · '.$v['article'], 'h1' => $row['name'].' · '.$v['article'],
                        'category_id' => $parent->category_id, 'brand_id' => $parent->brand_id,
                        'unit' => $row['unit'], 'currency' => 'BYN', 'price' => 0,
                        'is_active' => false, 'is_archived' => false, 'requires_price_confirmation' => true,
                        'created_via' => Product::CREATED_VIA_AWAITING_PHOTOS, 'availability_status' => Product::AVAILABILITY_CHECK]);
                }
                app(EcokaminWarehouseStockImporter::class)->link($v['article'], $target, $row['name']);
                SupplierProduct::where('supplier_id', $supplierId)->where('supplier_article', $v['article'])->update(['product_sku' => $target->sku]);
                $results[] = ['article' => $v['article'], 'product_id' => $target->id, 'sku' => $target->sku, 'created' => $created];
            }
            if (count(array_unique(array_column($results, 'product_id'))) !== count($results)) {
                throw new RuntimeException('Разные варианты попали в одну карточку.');
            }

            return $results;
        });
    }
}
