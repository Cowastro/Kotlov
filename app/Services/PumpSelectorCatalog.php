<?php

namespace App\Services;

use App\Models\Product;
use App\Models\PumpCatalogGraph;
use App\Models\PumpPerformanceCurve;
use App\Support\Catalog\PumpCatalog;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;

/** Rank the entire selected catalogue in bounded chunks; hydrate only the visible page. */
final class PumpSelectorCatalog
{
    public const PAGE_SIZE = 60;

    public function load(array $input, ?float $q, ?float $h): array
    {
        $hasCurves = Schema::hasTable('pump_performance_curves');
        $hasGraphs = Schema::hasTable('pump_catalog_graphs');
        $query = Product::active()->notArchived()->whereHas('category')->where(function ($query) use ($input, $hasCurves, $hasGraphs) {
            $query->whereHas('category', fn ($category) => $category->whereIn('slug', PumpCatalog::SELECTOR_TYPES[$input['tip']][1]));
            if ($hasCurves) {
                $query->orWhereIn('products.id', PumpPerformanceCurve::select('product_id')->where('pump_type', $input['tip'])->where('frequency_hz', $input['hz']));
            }
            if ($hasGraphs) {
                $query->orWhereIn('products.id', PumpCatalogGraph::select('product_id')->where('pump_type', $input['tip']));
            }
        });
        if ($input['brand']) {
            $query->whereHas('brand', fn ($brand) => $brand->where('name', $input['brand']));
        }
        $productIds = (clone $query)->select('products.id');
        $curves = $hasCurves ? PumpPerformanceCurve::whereIn('product_id', $productIds)->where('frequency_hz', $input['hz'])->get()->groupBy('product_id') : collect();
        $graphs = $hasGraphs ? PumpCatalogGraph::whereIn('product_id', $productIds)->get()->keyBy('product_id') : collect();
        $candidates = [];
        $pool = [];
        $lineCache = [];
        $catalog = app(PumpCatalog::class);
        $materials = app(PumpCatalogMaterials::class);
        $needsVoltageFacts = ! empty($input['voltage']);
        $query->with(['category', 'brand']);
        if ($needsVoltageFacts) {
            $query->with(['allAttributeValues.attribute', 'allAttributeValues.option']);
        }
        if ($input['sort'] === 'stock') {
            $query->withSupplierChannels()->with('supplier');
        } else {
            $query->select(['products.id', 'name', 'slug', 'sku', 'brand_id', 'category_id', 'drawings', 'price', 'price_old', 'onec_retail_byn', 'is_sale', 'sale_ends_at', 'requires_price_confirmation', ...($needsVoltageFacts ? ['specs'] : [])]);
        }
        $query->chunkById(150, function ($products) use (&$candidates, &$pool, &$lineCache, $curves, $graphs, $input, $q, $h, $catalog, $materials, $needsVoltageFacts) {
            foreach ($products as $product) {
                $facts = $needsVoltageFacts ? $catalog->productFacts($product, $product->category->slug, $catalog->dimensions($product->category->slug)) : ['options' => [], 'card' => []];
                $verified = $curves->get($product->id, collect())->filter(fn ($curve) => $curve->trustedFor($product, (int) $input['hz']));
                $graph = $graphs->get($product->id);
                $variants = [];
                foreach ($verified as $curve) {
                    $variants[] = ['key' => (string) $curve->id, 'curve' => $curve, 'graph' => null, 'line' => null];
                }
                if ($variants === [] && $graph?->applicableTo($product, (int) $input['hz'])) {
                    // Share immutable geometry only after each SKU/image binding is checked.
                    // Both the image SHA and exact stored line payload must match.
                    $geometryKey = $graph->source_sha256.':'.hash('sha256', $graph->getRawOriginal('lines'));
                    $lines = $lineCache[$geometryKey] ??= $graph->lines;
                    foreach ($lines as $i => $line) {
                        $variants[] = ['key' => 'g'.$graph->id.'-'.$i, 'curve' => null, 'graph' => $graph, 'line' => $line];
                    }
                }
                if ($variants === []) {
                    $variants[] = ['key' => 'none', 'curve' => null, 'graph' => null, 'line' => null];
                }
                // Resolve stock once per product using the same public resolver as its card.
                $stock = $input['sort'] === 'stock' ? $product->publicAvailabilityLabel() : '';
                $available = $input['sort'] === 'stock' && $product->publicAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK;
                foreach ($variants as $variant) {
                    $curve = $variant['curve'];
                    $imageCurve = $variant['graph'];
                    $line = $variant['line'];
                    $installation = $curve?->installation ?? $imageCurve?->installation ?? [];
                    if (! isset($installation['voltage']) && count($facts['options']['voltage'] ?? []) === 1) {
                        $installation['voltage'] = $facts['options']['voltage'][0];
                    }
                    foreach (['voltage', 'orientation', 'inlet', 'outlet', 'connection'] as $filter) {
                        if ($input[$filter] && (string) ($installation[$filter] ?? '') !== $input[$filter]) {
                            continue 2;
                        }
                    }
                    foreach (['power_min' => true, 'power_max' => false] as $filter => $minimum) {
                        if ($input[$filter] !== '' && $input[$filter] !== null
                            && (! isset($installation['power_kw']) || ($minimum ? $installation['power_kw'] < $input[$filter] : $installation['power_kw'] > $input[$filter]))) {
                            continue 2;
                        }
                    }
                    $evaluation = $imageCurve ? $imageCurve->evaluation($line, $q, $h)
                        : PumpDutyPoint::evaluate($q !== null && $h !== null ? $curve?->points : null, $q ?? 0, $h ?? 0, $curve?->head_uncertainty_m ?? 0);
                    $statusLabel = PumpDutyPoint::LABELS[$evaluation['status']];
                    if ($evaluation['uncertain']) {
                        $statusLabel = 'В пределах точности графика · проверить';
                    } elseif ($imageCurve && ($evaluation['graph_status'] ?? null) === 'passes') {
                        $statusLabel = 'По графику есть запас · исполнение сверить';
                    } elseif ($evaluation['status'] === 'unknown') {
                        $statusLabel = ($curve || $imageCurve) ? 'Введите расход и напор'
                            : ($materials->forProduct($product)['graph'] ? 'График есть · расчёт не подключён' : 'Нет числовых данных Q–H');
                        if (! $curve && ! $imageCurve && $graph) {
                            $statusLabel = $graph->frequency_hz !== null && $graph->frequency_hz !== (int) $input['hz']
                                ? 'График другой частоты · сверить' : 'График требует проверки';
                        }
                    }
                    $id = $product->id.'-'.$variant['key'];
                    $pool[$id] = $variant;
                    $candidates[] = [
                        'id' => $id, 'product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'brand' => $product->brand?->name,
                        'summary' => array_slice($facts['card'] ?? [], 0, 3, true), 'url' => url('/'.$product->category->slug.'/'.$product->slug),
                        'price' => $product->requires_price_confirmation ? null : ((float) $product->price ?: null), 'stock' => $stock, 'available' => $available,
                        'version' => $curve?->version ?? ($line['label'] ?? null), 'hz' => $curve?->frequency_hz ?? $imageCurve?->frequency_hz,
                        'rpm' => $curve?->speed_rpm ?? $imageCurve?->speed_rpm, 'impeller' => $curve?->impeller_mm, 'installation' => $installation,
                        'status_label' => $statusLabel, ...$evaluation,
                    ];
                }
            }
        });
        $rank = fn ($row) => [
            $row['status'] === 'passes' ? 0 : (($row['graph_status'] ?? null) === 'passes' ? 1 : ($row['uncertain'] ? 2 : ['insufficient' => 3, 'outside' => 4, 'unknown' => 5][$row['status']])),
            $row['excess'] ? 1 : 0, abs($row['margin'] ?? INF), $pool[$row['id']]['key'] === 'none' ? 1 : 0, $row['id'],
        ];
        usort($candidates, fn ($a, $b) => match ($input['sort']) {
            'price' => [$a['price'] ?? INF, $rank($a)] <=> [$b['price'] ?? INF, $rank($b)],
            'stock' => [! $a['available'], $rank($a)] <=> [! $b['available'], $rank($b)],
            default => $rank($a) <=> $rank($b),
        });
        $total = count($candidates);
        $selectedId = (string) ($input['selected'] ?? '');
        // Old links selected a product before its curve was digitized.
        if (preg_match('/^(\d+)-none$/', $selectedId, $oldSelection)) {
            $selectedId = collect($candidates)->firstWhere('product_id', (int) $oldSelection[1])['id'] ?? $selectedId;
        }
        $page = (int) ($input['page'] ?? 1);
        if ($selectedId && ! request()->has('page')) {
            $index = array_search($selectedId, array_column($candidates, 'id'), true);
            if ($index !== false) {
                $page = (int) floor($index / self::PAGE_SIZE) + 1;
            }
        }
        $page = min($page, max(1, (int) ceil($total / self::PAGE_SIZE)));
        $visible = array_slice($candidates, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $displayProducts = Product::whereIn('id', array_column($visible, 'product_id'))->withSupplierChannels()
            ->with(['category', 'brand', 'allAttributeValues.attribute', 'allAttributeValues.option', 'supplier'])->get()->keyBy('id');
        foreach ($visible as &$candidate) {
            $variant = $pool[$candidate['id']];
            $product = $displayProducts[$candidate['product_id']];
            $curve = $variant['curve'];
            $graph = $variant['graph'];
            $line = $variant['line'];
            $candidate['image'] = $product->image_url;
            $facts = $catalog->productFacts($product, $product->category->slug, $catalog->dimensions($product->category->slug));
            $candidate['summary'] = array_slice($facts['card'] ?? [], 0, 3, true);
            if (! isset($candidate['installation']['voltage']) && count($facts['options']['voltage'] ?? []) === 1) {
                $candidate['installation']['voltage'] = $facts['options']['voltage'][0];
            }
            $candidate['price'] = $product->requires_price_confirmation ? null : ((float) $product->price ?: null);
            $candidate['stock'] = $product->publicAvailabilityLabel();
            $candidate['available'] = $product->publicAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK;
            $candidate['catalog_materials'] = $materials->forProduct($product);
            $candidate['graph_sync_status'] = $candidate['catalog_materials']['graph'] && ! $curve && ! $graph
                ? (($graphs->get($product->id)?->status === 'review') ? 'review' : 'pending') : null;
            $candidate['points'] = $curve?->points ?? $line['points'] ?? [];
            $candidate['documents'] = $curve?->publicDocuments() ?? [];
            $candidate['curve_color'] = $line['color'] ?? 'blue';
            $candidate['source'] = $curve ? ['url' => $curve->source_url, 'revision' => $curve->source_revision, 'page' => $curve->source_page, 'synthetic' => $curve->source_kind === 'synthetic', 'digitization' => $curve->digitization]
                : ($graph ? ['url' => url($graph->source_url), 'revision' => 'SHA256:'.$graph->source_sha256, 'page' => 'Размеры и графики', 'synthetic' => false, 'catalogue' => true,
                    'note' => 'Расчёт по изображению карточки. Частоту, скорость и исполнение необходимо сверить по паспорту. Пунктирные продолжения не используются.'] : null);
        }
        unset($candidate);
        $pagination = new LengthAwarePaginator($visible, $total, self::PAGE_SIZE, $page, ['path' => route('pump-selector'), 'query' => request()->except('page', 'selected')]);

        return ['candidates' => $visible, 'selected' => collect($visible)->firstWhere('id', $selectedId) ?? ($visible[0] ?? null), 'pagination' => $pagination, 'total' => $total, 'limited' => false];
    }
}
