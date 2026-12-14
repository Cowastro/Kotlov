<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\PumpCatalogGraph;
use App\Models\PumpPerformanceCurve;
use App\Support\Catalog\PumpCatalog;
use Illuminate\Support\Facades\DB;

/** Only public product identities and their own graph files cross the worker boundary. */
class PumpGraphSync
{
    public static function mergeUploads(array $data): array
    {
        foreach ($data['new_pump_graphs'] ?? [] as $path) {
            if (is_string($path) && preg_match('~^pump-graphs/[a-zA-Z0-9_-]+\.(?:png|jpe?g|webp)$~i', $path)) {
                $url = '/storage/'.$path;
                if (! collect($data['drawings'] ?? [])->contains(fn ($drawing) => ($drawing['url'] ?? null) === $url)) {
                    $data['drawings'][] = ['label' => 'График Q–H', 'url' => $url];
                }
            }
        }
        unset($data['new_pump_graphs']);

        return $data;
    }

    public function adminStatus(?Product $product): string
    {
        if (! $product || ! $this->type($product)) {
            return 'Графики насосов обрабатываются автоматически после сохранения карточки.';
        }
        $record = PumpCatalogGraph::where('product_id', $product->id)->first();
        $snapshot = $this->snapshot($product);
        if ($snapshot && $this->current($record, $snapshot)) {
            return $record->status === 'ready' ? 'Подключён к подбору · обновлён '.$record->imported_at->format('d.m.Y H:i')
                : 'Требуется проверка · шкалы или кривые не распознаны надёжно. Старая кривая не используется.';
        }
        if (! app(PumpCatalogMaterials::class)->forProduct($product)['graph']) {
            return 'Добавьте график Q–H — он подключится к подбору после фоновой обработки.';
        }

        return $snapshot ? 'Ожидает фоновой обработки · обычно в течение 15 минут, без ручного подключения.'
            : 'Нужна проверка файла · для автоматического расчёта требуется доступный локальный PNG, JPEG или WebP до 20 МБ.';
    }

    public function type(Product $product): ?string
    {
        $category = $product->category;
        $seen = [];
        while ($category && ! isset($seen[$category->id])) {
            $seen[$category->id] = true;
            foreach (PumpCatalog::SELECTOR_TYPES as $type => [, $slugs]) {
                if (in_array($category->slug, $slugs, true)) {
                    return $type === 'circulation' && preg_match('/\bin[- ]?line\b|ин[- ]?лайн/iu', $product->name) ? 'monoblock' : $type;
                }
            }
            $category = $category->parent_id ? Category::find($category->parent_id) : null;
        }

        return null;
    }

    public function snapshot(Product $product): ?array
    {
        $type = $this->type($product);
        $graph = app(PumpCatalogMaterials::class)->forProduct($product)['graph'];
        $path = $graph ? PumpCatalogGraph::localPath($graph['url']) : null;
        if (! $type || ! $graph || ! $path || ! is_file($path) || ! $product->brand?->name || ! $product->sku
            || filesize($path) > 20 * 1024 * 1024) {
            return null;
        }
        clearstatcache(true, $path);
        $sha = @hash_file('sha256', $path);
        if (! $sha) {
            return null;
        }
        $identity = PumpPerformanceCurve::identity($product);

        return ['product_id' => $product->id, 'sku' => $product->sku, 'brand' => $product->brand->name,
            'name' => $product->name, 'identity_hash' => $identity, 'category' => $product->category->slug, 'pump_type' => $type,
            'graphs' => [['url' => $graph['url'], 'sha256' => $sha]], 'facts' => [],
            'auto_token' => hash('sha256', implode('|', [$identity, $type, $graph['url'], $sha]))];
    }

    public function current(?PumpCatalogGraph $record, array $snapshot): bool
    {
        return $record && in_array($record->status, ['ready', 'review'], true)
            && $record->identity_hash === $snapshot['identity_hash'] && $record->sku === $snapshot['sku'] && $record->brand === $snapshot['brand']
            && $record->pump_type === $snapshot['pump_type'] && $record->source_url === $snapshot['graphs'][0]['url']
            && $record->source_sha256 === $snapshot['graphs'][0]['sha256'];
    }

    /** Scan also catches SQL imports and file replacements that bypass Eloquent events. */
    public function export(int $limit): array
    {
        $slugs = array_merge(...array_column(PumpCatalog::SELECTOR_TYPES, 1));
        $categories = Category::get(['id', 'parent_id', 'slug']);
        $ids = $categories->whereIn('slug', $slugs)->pluck('id')->all();
        do {
            $count = count($ids);
            $ids = array_values(array_unique([...$ids, ...$categories->whereIn('parent_id', $ids)->pluck('id')->all()]));
        } while (count($ids) !== $count);
        $pending = [];
        $counts = ['scanned' => 0, 'pending' => 0, 'missing' => 0, 'ready' => 0, 'review' => 0];
        Product::active()->notArchived()->whereIn('category_id', $ids)->whereNotNull('drawings')
            ->with(['brand', 'category'])->select(['id', 'sku', 'name', 'brand_id', 'category_id', 'drawings'])
            ->chunkById(150, function ($products) use (&$pending, &$counts, $limit) {
                $records = PumpCatalogGraph::whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');
                foreach ($products as $product) {
                    $counts['scanned']++;
                    $record = $records->get($product->id);
                    $snapshot = $this->snapshot($product);
                    if ($snapshot && $this->current($record, $snapshot)) {
                        $counts[$record->status]++;
                        // Identical file contents copied to a new mtime need no OCR.
                        $path = PumpCatalogGraph::localPath($record->source_url);
                        if ((int) $record->source_bytes !== filesize($path) || (int) $record->source_mtime !== filemtime($path)) {
                            $record->update(['source_bytes' => filesize($path), 'source_mtime' => filemtime($path)]);
                        }

                        continue;
                    }
                    if ($record && $record->status !== 'pending') {
                        $record->update(['status' => 'pending', 'calibration' => [...($record->calibration ?? []), 'supersedes_manufacturer' => true]]);
                    }
                    if (! $snapshot) {
                        $counts['missing']++;

                        continue;
                    }
                    $counts['pending']++;
                    if (count($pending) < $limit) {
                        $pending[] = $snapshot;
                    }
                }
            });

        return [$pending, $counts];
    }

    /** One changed product cannot poison the rest of the batch; stale results never win. */
    public function apply(array $row, callable $import): bool
    {
        return DB::transaction(function () use ($row, $import) {
            $product = Product::active()->notArchived()->with(['brand', 'category'])->lockForUpdate()->find($row['product_id'] ?? 0);
            $snapshot = $product ? $this->snapshot($product) : null;
            if (! $snapshot || ! is_string($row['auto_token'] ?? null) || ! hash_equals($snapshot['auto_token'], $row['auto_token'])
                || ($row['source_url'] ?? null) !== $snapshot['graphs'][0]['url'] || ($row['source_sha256'] ?? null) !== $snapshot['graphs'][0]['sha256']
                || ($row['pump_type'] ?? null) !== $snapshot['pump_type']) {
                return false;
            }
            $row['calibration'] = [...($row['calibration'] ?? []), 'automatic' => true, 'auto_token' => $snapshot['auto_token'], 'supersedes_manufacturer' => true];

            return $import($row);
        }, 3);
    }
}
