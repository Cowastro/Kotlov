<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\IntegrationSource;
use App\Models\Product;
use App\Models\ProductWarehouseStock;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Support\Suppliers\EcokaminChannel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EcokaminWarehouseStockImporter
{
    /** Partial mode upserts only proven rows; skipped rows retain all values and dates. */
    public function importPayload(array $payload, bool $partial = false): array
    {
        return $this->applyStock($payload, $partial, true);
    }

    /** A catalogue migration can run before the first publication of the Moscow B2B feed. */
    public function backfillAvailable(array $payload): array
    {
        $payload['available_only'] = true;
        $published = IntegrationSource::where('code', EcokaminB2bOfferPublisher::SOURCE_CODE)->exists();

        return $this->applyStock($payload, true, $published);
    }

    private function applyStock(array $payload, bool $partial, bool $publish): array
    {
        $supplierId = EcokaminChannel::supplierId();
        $supplier = $supplierId ? Supplier::query()->find($supplierId) : null;
        if (! $supplier || ! $supplier->is_active) {
            throw new \RuntimeException('Не найден действующий поставщик СанБизнесГруп.');
        }

        return DB::transaction(function () use ($payload, $partial, $supplier, $publish): array {
            Supplier::whereKey($supplier->id)->lockForUpdate()->firstOrFail();
            // Recompute under the same supplier lock as mail/profile imports.
            $plan = $this->plan($payload, $partial);
            if (! $partial && collect($plan['rows'])->contains(fn ($r) => $r['available'] === null || $r['reason'] === 'duplicate_target')) {
                throw new \RuntimeException('Полный снимок не подтверждён: пустое/неверное количество или повторное назначение карточки.');
            }
            $code = 'ecokamin-moscow';
            if (($payload['warehouse_code'] ?? $code) !== $code) {
                throw new \RuntimeException('Разрешён только склад ecokamin-moscow.');
            }
            $latest = ProductWarehouseStock::where('supplier_id', $supplier->id)->where('warehouse_code', $code)->max('as_of_date');
            if (($partial || ($payload['available_only'] ?? false)) && (empty($payload['as_of_date']) || ($latest && $payload['as_of_date'] < substr($latest, 0, 10)))) {
                throw new \RuntimeException('Старый или недатированный файл не обновляет остаток и свежесть.');
            }
            if (! $partial && ! ($payload['available_only'] ?? false)) {
                ProductWarehouseStock::where('warehouse_code', $code)->where('supplier_id', '!=', $supplier->id)->delete();
            }
            $ids = [];
            foreach ($plan['rows'] as $row) {
                if ($row['reason'] !== null) {
                    continue;
                }
                $item = $row['combined_item'] ?? $payload['items'][$row['index']];
                $values = ['warehouse_name' => $payload['warehouse_name'] ?? 'Склад Москва',
                    'external_article' => $row['article'], 'source_product_name' => $row['name'],
                    'available_quantity' => $row['available'], 'delivery_days' => $payload['delivery_days'] ?? 7,
                    'as_of_date' => $payload['as_of_date'] ?? null, 'source_file' => $payload['source_file'] ?? null,
                    'last_synced_at' => now(), 'raw' => $item];
                foreach (['total' => 'total_quantity', 'reserved' => 'reserved_quantity', 'shipping' => 'shipping_quantity'] as $input => $field) {
                    if (! ($payload['available_only'] ?? false) && isset($item[$input]) && is_numeric($item[$input]) && (float) $item[$input] >= 0) {
                        $values[$field] = (float) $item[$input];
                    }
                }
                ProductWarehouseStock::updateOrCreate(['product_id' => $row['product_id'], 'supplier_id' => $supplier->id, 'warehouse_code' => $code], $values);
                $ids[] = $row['product_id'];
            }
            $zeroed = 0;
            if (! $partial && $ids !== []) {
                $zeroed = ProductWarehouseStock::where('supplier_id', $supplier->id)->where('warehouse_code', $code)->whereIn('product_id', $plan['zero_product_ids'])
                    ->update((($payload['available_only'] ?? false) ? [] : ['total_quantity' => 0, 'reserved_quantity' => 0, 'shipping_quantity' => 0]) + ['available_quantity' => 0,
                        'as_of_date' => $payload['as_of_date'] ?? null, 'source_file' => $payload['source_file'] ?? null, 'last_synced_at' => now(), 'updated_at' => now()]);
            }
            if ($publish && ($partial || ($payload['available_only'] ?? false)) && $ids !== []) {
                app(EcokaminB2bOfferPublisher::class)->syncStockOnly(array_merge($ids, $partial ? [] : $plan['zero_product_ids']));
            } elseif (! $partial) {
                app(EcokaminB2bOfferPublisher::class)->sync();
            }
            $skipped = array_values(array_filter($plan['rows'], fn ($r) => $r['reason'] !== null));

            return ['matched' => count($ids), 'unmatched' => count($skipped), 'zeroed' => $zeroed,
                'unmatched_items' => $skipped, 'touched_ids' => array_merge($ids, $partial ? [] : $plan['zero_product_ids']), 'partial' => $partial];
        });
    }

    /** Only the two approved NEW variants share a stock card with their predecessor. */
    private function combineBavariaRows(array $rows, array $items): array
    {
        foreach (['PK007', 'PK145'] as $article) {
            $pair = collect($rows)->filter(fn ($row) => in_array($row['article'], [$article, $article.'N'], true));
            if ($pair->count() !== 2 || $pair->pluck('article')->unique()->count() !== 2
                || $pair->pluck('product_id')->unique()->count() !== 1
                || $pair->contains(fn ($row) => $row['by'] !== 'article' || ! $row['unit_matches'] || $row['available'] === null)) {
                continue;
            }

            $base = $pair->search(fn ($row) => $row['article'] === $article);
            $new = $pair->search(fn ($row) => $row['article'] === $article.'N');
            $item = $items[$base];
            $item['components'] = [$items[$base], $items[$new]];
            $item['available'] = $rows[$base]['available'] = $pair->sum('available');
            foreach (['total', 'reserved', 'shipping'] as $field) {
                $values = array_column($item['components'], $field);
                unset($item[$field]);
                if (count($values) === 2 && is_numeric($values[0]) && is_numeric($values[1]) && min($values) >= 0) {
                    $item[$field] = array_sum($values);
                }
            }
            $rows[$base]['combined_item'] = $item;
            $rows[$base]['candidates'] = $pair->pluck('candidates')->flatten()->unique()->values()->all();
            unset($rows[$new]);
        }

        return $rows;
    }

    public function plan(array $payload, bool $partial = false): array
    {
        $payload['strict_articles'] = $partial || ($payload['strict_articles'] ?? false);
        $rows = $this->combineBavariaRows($this->preview($payload), $payload['items'] ?? []);
        $duplicates = collect($rows)->filter(fn ($r) => $r['product_id'] !== null)->groupBy('product_id')->filter(fn ($r) => $r->count() > 1)->keys()->all();
        foreach ($rows as $i => &$row) {
            $row['index'] = $i;
            $row['reason'] = match (true) {
                $row['article'] === '' => 'missing_article',
                $row['available'] === null => 'unknown_quantity',
                ! $row['unit_matches'] => 'unit_mismatch',
                $row['product_id'] === null => count($row['candidates']) > 1 ? 'ambiguous' : 'unmatched',
                in_array($row['product_id'], $duplicates) => 'duplicate_target',
                default => null,
            };
        }
        unset($row);
        $valid = collect($rows)->whereNull('reason');
        $sourceArticles = collect($payload['items'])->pluck('article')->map(fn ($v) => $this->key($v))->filter()->all();
        $sourceNames = collect($payload['items'])->pluck('name')->map(fn ($v) => $this->key($v))->filter()->all();
        $protected = collect($rows)->flatMap(fn ($r) => $r['candidates'])->unique()->all();
        $zero = ProductWarehouseStock::where('supplier_id', EcokaminChannel::supplierId())->where('warehouse_code', 'ecokamin-moscow')->get()
            ->filter(fn ($stock) => ! in_array($stock->product_id, $protected)
                && ! in_array($this->key($stock->external_article), $sourceArticles)
                && ! in_array($this->key($stock->source_product_name), $sourceNames));
        $wouldZero = $zero->where('available_quantity', '>', 0)->count();

        return ['rows' => array_values($rows), 'eligible' => $valid->count(), 'skipped' => count($rows) - $valid->count(),
            'duplicate_targets' => count($duplicates), 'zero_product_ids' => $zero->pluck('product_id')->all(),
            'would_zero_if_complete' => $wouldZero, 'will_zero' => $partial ? 0 : $wouldZero];
    }

    /**
     * What an import would do, without writing: per row the card it reaches (by article, else by name),
     * or why none — no card, or an article / name shared by several cards.
     *
     * @return list<array{article: string, name: string, available: float, product_id: ?int, by: ?string, candidates: list<int>}>
     */
    public function preview(array $payload): array
    {
        $brand = Brand::query()->where('slug', 'ecokamin')->orWhere('name', 'like', '%ЭкоКамин%')->first();
        if (! $brand) {
            throw new \RuntimeException('Не найден бренд ЭкоКамин.');
        }
        $products = Product::query()->where('brand_id', $brand->id)->with('supplierProducts:id,supplier_id,product_id,supplier_article,supplier_name,match_status')->get();
        [$articleIndex, $nameIndex] = $this->indexes($products, (bool) ($payload['strict_articles'] ?? false));
        $rows = [];
        foreach ((array) ($payload['items'] ?? []) as $item) {
            $article = trim((string) ($item['article'] ?? ''));
            $name = trim((string) ($item['name'] ?? ''));
            $byArticle = $articleIndex[$this->key($article)] ?? collect();
            $byName = $nameIndex[$this->key($name)] ?? collect();
            [$product, $by] = match (true) {
                $byArticle->count() === 1 => [$byArticle->first(), 'article'],
                ! ($payload['strict_articles'] ?? false) && $byName->count() === 1 => [$byName->first(), 'name'],
                default => [null, null],
            };
            $rows[] = ['article' => $article, 'name' => $name, 'available' => isset($item['available']) && is_numeric($item['available']) && (float) $item['available'] >= 0 ? (float) $item['available'] : null,
                'product_id' => $product?->id, 'by' => $by,
                'unit_matches' => ! $product || rtrim(mb_strtolower(trim((string) ($item['unit'] ?? $product->unit))), '.') === rtrim(mb_strtolower(trim((string) $product->unit)), '.'),
                'candidates' => $byArticle->merge($byName)->pluck('id')->unique()->map(fn ($id): int => (int) $id)->values()->all()];
        }

        return $rows;
    }

    /**
     * Ties a stock article to a card: the СанБизнесГруп link of that article moves to the card, or is made.
     * The price syncs of ЭкоКамин find cards by this link first, so it stays.
     *
     * @return string «moved» or «created»
     */
    public function link(string $article, Product $product, string $name = ''): string
    {
        $supplierId = EcokaminChannel::supplierId();
        if (! $supplierId) {
            throw new \RuntimeException('Не найден поставщик СанБизнесГруп.');
        }
        $normalized = mb_strtoupper(trim(preg_replace('/\s+/u', '', str_replace(['–', '—', '−'], '-', html_entity_decode($article, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? $article));
        $rows = SupplierProduct::query()->where('supplier_id', $supplierId)
            ->where(fn ($query) => $query->where('supplier_article', $article)->orWhere('supplier_article_normalized', $normalized))->get();
        if ($rows->isEmpty()) {
            SupplierProduct::query()->create(['supplier_id' => $supplierId, 'product_id' => $product->id, 'supplier_article' => $article,
                'supplier_article_normalized' => $normalized, 'supplier_name' => $name ?: null, 'match_status' => 'matched', 'match_confidence' => 'manual_link']);

            return 'created';
        }
        foreach ($rows as $row) {
            $row->update(['product_id' => $product->id, 'match_status' => 'matched', 'match_confidence' => 'manual_link']);
        }

        return 'moved';
    }

    public function importJson(string $path): array
    {
        $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return $this->importPayload($payload);
    }

    /** @return array{0:array<string,Collection<int,Product>>,1:array<string,Collection<int,Product>>} */
    private function indexes(Collection $products, bool $strict = false): array
    {
        $articles = [];
        $names = [];

        foreach ($products as $product) {
            foreach ([$product->sku, ...($strict ? $product->supplierProducts->where('supplier_id', EcokaminChannel::supplierId())->where('match_status', 'matched') : $product->supplierProducts)->pluck('supplier_article')->all()] as $article) {
                if ($key = $this->key($article)) {
                    $articles[$key] = collect($articles[$key] ?? [])->push($product)->unique('id')->values();
                }
            }
            foreach ([$product->name, ...$product->supplierProducts->pluck('supplier_name')->all()] as $name) {
                if ($key = $this->key($name)) {
                    $names[$key] = collect($names[$key] ?? [])->push($product)->unique('id')->values();
                }
            }
        }

        return [$articles, $names];
    }

    private function uniqueMatch(array $index, string $key): ?Product
    {
        $matches = $key !== '' ? ($index[$key] ?? collect()) : collect();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function key(mixed $value): string
    {
        $value = mb_strtoupper(trim((string) $value));
        $value = strtr($value, [
            'А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M',
            'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T',
            'Х' => 'X', 'У' => 'Y',
        ]);

        return preg_replace('/[^\pL\pN]+/u', '', mb_strtolower($value)) ?? '';
    }
}
