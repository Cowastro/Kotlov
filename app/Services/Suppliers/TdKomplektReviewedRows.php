<?php

namespace App\Services\Suppliers;

use App\Models\Product;

/** Decisions are bound to the reviewed supplier identity, never to an ID alone. */
final class TdKomplektReviewedRows
{
    private array $records;

    public function __construct(?array $records = null)
    {
        $this->records = $records ?? json_decode(file_get_contents(resource_path('data/td-komplekt-review-2026-12-16.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function decision(array $row): ?array
    {
        $decision = $this->records[(string) $row['id']] ?? null;
        if (! $decision) {
            return null;
        }
        foreach ($decision['identity'] as $key => $value) {
            if (trim((string) ($row[$key] ?? '')) !== $value) {
                return null;
            }
        }
        if (isset($decision['product_id'])) {
            $p = Product::with('brand')->find($decision['product_id']);
            if (! $p || $p->is_archived || $p->sku !== $decision['product_sku']
                || $p->name !== $decision['product_name']
                || TdKomplektMatcher::brandKey($p->brand?->name ?? '') !== TdKomplektMatcher::brandKey($row['brand'])) {
                return null;
            }
        }

        return $decision;
    }
}