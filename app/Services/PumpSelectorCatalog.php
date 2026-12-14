<?php

namespace App\Services;

use App\Models\Brand;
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
            $query->where(function ($native) use ($input, $hasCurves, $hasGraphs) {
                $native->whereHas('category', fn ($category) => $category->whereIn('slug', PumpCatalog::SELECTOR_TYPES[$input['tip']][1]));
                // Exact curve classification overrides a legacy broad category (e.g. inline in circulation).
                if ($hasGraphs) {
                    $native->whereNotIn('products.id', PumpCatalogGraph::select('product_id')->where('pump_type', '!=', $input['tip']));
                }
                if ($hasCurves) {
                    $native->whereNotIn('products.id', PumpPerformanceCurve::select('product_id')->whereNotNull('pump_type')->where('pump_type', '!=', $input['tip']));
                }
            });
            if ($hasCurves) {
                $query->orWhereIn('products.id', PumpPerformanceCurve::select('product_id')->where('pump_type', $input['tip'])->where('frequency_hz', $input['hz']));
            }
            if ($hasGraphs) {
                $query->orWhereIn('products.id', PumpCatalogGraph::select('product_id')->where('pump_type', $input['tip']));
            }
        });
        $brands = Brand::whereIn('id', (clone $query)->select('products.brand_id'))->orderBy('name')->pluck('name')->all();
        if (! ($input['include_imp'] ?? true)) {
            $query->where(fn ($query) => $query->whereDoesntHave('brand')->orWhereHas('brand', fn ($brand) => $brand->where('name', '!=', 'IMP PUMPS')));
        }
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
        $filters = app(PumpSelectorFilters::class);
        $facets = array_fill_keys(array_keys(PumpSelectorFilters::LABELS + PumpSelectorFilters::EXTRA_LABELS), []);
        $facets['connection'] = ['threaded' => 'Резьбовое', 'flanged' => 'Фланцевое'];
        $needsStock = $input['sort'] === 'stock' || ($input['availability'] ?? '') === 'stock';
        $query->with(['category', 'brand']);
        if ($needsStock) {
            $query->withSupplierChannels()->with('supplier');
        } else {
            $query->select(['products.id', 'name', 'slug', 'sku', 'brand_id', 'category_id', 'drawings', 'specs', 'price', 'price_old', 'onec_retail_byn', 'is_sale', 'sale_ends_at', 'requires_price_confirmation']);
        }
        $query->chunkById(150, function ($products) use (&$candidates, &$pool, &$lineCache, &$facets, $curves, $graphs, $input, $q, $h, $materials, $filters, $needsStock) {
            $attributeRows = $filters->rowsFor($products->pluck('id')->all());
            foreach ($products as $product) {
                $technical = $filters->facts($product, $attributeRows[$product->id] ?? []);
                $facts = $technical['catalog'];
                foreach ($technical['labels'] as $field => $labels) {
                    $facets[$field] = array_replace($facets[$field], $labels);
                }
                foreach (array_keys(PumpSelectorFilters::fields($input['tip'])) as $field) {
                    if (! in_array($field, ['connection', 'dn'], true) && ($input[$field] ?? '') !== '' && ($input[$field] ?? null) !== null
                        && (string) ($technical['options'][$field] ?? '') !== (string) $input[$field]) {
                        continue 2;
                    }
                }
                foreach (PumpSelectorFilters::numericFields($input['tip']) as $field => [, $fact, $minimum]) {
                    if (($input[$field] ?? '') !== '' && ($input[$field] ?? null) !== null
                        && (! isset($technical['numbers'][$fact])
                            || ($minimum ? $technical['numbers'][$fact] < $input[$field] : $technical['numbers'][$fact] > $input[$field]))) {
                        continue 2;
                    }
                }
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
                $stock = $needsStock ? $product->publicAvailabilityLabel() : '';
                $available = $needsStock && $product->publicAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK;
                if (($input['availability'] ?? '') === 'stock' && ! $available) {
                    continue;
                }
                foreach ($variants as $variant) {
                    $curve = $variant['curve'];
                    $imageCurve = $variant['graph'];
                    $line = $variant['line'];
                    $installation = array_replace($technical['installation'], $curve?->installation ?? $imageCurve?->installation ?? []);
                    $technicalOptions = $technical['options'];
                    if (! isset($technicalOptions['dn']) && isset($installation['inlet'], $installation['outlet'])
                        && $installation['inlet'] === $installation['outlet'] && preg_match('/^DN\s*(\d+)$/i', $installation['inlet'], $diameter)) {
                        $technicalOptions['dn'] = $diameter[1];
                        $facets['dn'][$diameter[1]] = $diameter[1];
                    }
                    if (($input['dn'] ?? '') !== '' && ($input['dn'] ?? null) !== null && ($technicalOptions['dn'] ?? '') !== (string) $input['dn']) {
                        continue;
                    }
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
                    $mathematicalPass = $evaluation['status'] === 'passes' || ($evaluation['graph_status'] ?? null) === 'passes';
                    $filterMatch = ! ((($input['hydraulic'] ?? 'passes') === 'passes' && ! $mathematicalPass)
                        || (($input['hydraulic'] ?? 'passes') === 'verified' && $evaluation['status'] !== 'passes')
                        || (($input['reserve_max'] ?? '') !== '' && ($input['reserve_max'] ?? null) !== null
                            && ($evaluation['margin'] === null || $evaluation['margin'] < 0 || $evaluation['margin'] > (float) $input['reserve_max'])));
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
                        'filter_values' => $technicalOptions, 'filter_match' => $filterMatch, 'status_label' => $statusLabel, ...$evaluation,
                    ];
                }
            }
        });
        $rank = fn ($row) => [
            ($row['status'] === 'passes' || ($row['graph_status'] ?? null) === 'passes') ? ($row['excess'] ? 2 : 0)
                : ($row['uncertain'] ? 1 : ['insufficient' => 3, 'outside' => 4, 'unknown' => 5][$row['status']]),
            abs($row['margin'] ?? INF), $row['status'] === 'passes' ? 0 : 1, $pool[$row['id']]['key'] === 'none' ? 1 : 0, $row['id'],
        ];
        usort($candidates, fn ($a, $b) => match ($input['sort']) {
            'price' => [$a['price'] ?? INF, $rank($a)] <=> [$b['price'] ?? INF, $rank($b)],
            'stock' => [! $a['available'], $rank($a)] <=> [! $b['available'], $rank($b)],
            default => $rank($a) <=> $rank($b),
        });
        $groups = collect($candidates)->groupBy('product_id');
        $allCandidates = $candidates;
        $candidates = collect($candidates)->filter(fn ($row) => $row['filter_match'])->unique('product_id')->values()->all();
        $total = count($candidates);
        $selectedId = (string) ($input['selected'] ?? '');
        // Old links selected a product before its curve was digitized.
        if (preg_match('/^(\d+)-none$/', $selectedId, $oldSelection)) {
            $selectedId = collect($candidates)->firstWhere('product_id', (int) $oldSelection[1])['id'] ?? $selectedId;
        }
        $selectedVariant = collect($allCandidates)->firstWhere('id', $selectedId);
        // A replaced curve must keep the requested product, never select a neighbour silently.
        if (! $selectedVariant && preg_match('/^(\d+)-(?:\d+|g\d+-\d+)$/', $selectedId, $previousSelection)) {
            $selectedVariant = collect($candidates)->firstWhere('product_id', (int) $previousSelection[1]);
            $selectedId = $selectedVariant['id'] ?? $selectedId;
        }
        $page = (int) ($input['page'] ?? 1);
        if ($selectedId && ! request()->has('page')) {
            $index = $selectedVariant ? array_search($selectedVariant['product_id'], array_column($candidates, 'product_id'), true) : false;
            if ($index !== false) {
                $page = (int) floor($index / self::PAGE_SIZE) + 1;
            }
        }
        $page = min($page, max(1, (int) ceil($total / self::PAGE_SIZE)));
        $visible = array_slice($candidates, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        foreach ($visible as &$card) {
            if ($selectedVariant && $selectedVariant['product_id'] === $card['product_id']) {
                $card = $selectedVariant;
            }
        }
        unset($card);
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
            $candidate['evidence_key'] = PumpCheckEvidence::key($product, $curve, $graph, $line, (int) $input['hz']);
            $candidate['source'] = $curve ? ['url' => $curve->source_url, 'revision' => $curve->source_revision, 'page' => $curve->source_page, 'synthetic' => $curve->source_kind === 'synthetic', 'digitization' => $curve->digitization]
                : ($graph ? ['url' => url($graph->source_url), 'revision' => 'SHA256:'.$graph->source_sha256, 'page' => 'Размеры и графики', 'synthetic' => false, 'catalogue' => true,
                    'note' => 'Расчёт по изображению карточки. Частоту, скорость и исполнение необходимо сверить по паспорту. Пунктирные продолжения не используются.'] : null);
            $candidate['variants'] = $groups->get($candidate['product_id'])->map(function ($row) use ($pool, $product, $input) {
                $variant = $pool[$row['id']];
                $curve = $variant['curve'];
                $graph = $variant['graph'];
                $line = $variant['line'];

                return [...collect($row)->only(['id', 'product_id', 'version', 'hz', 'rpm', 'impeller', 'installation', 'status', 'graph_status', 'catalogue_graph', 'head', 'margin', 'uncertainty', 'uncertain', 'boundary', 'excess', 'status_label'])->all(),
                    'points' => $curve?->points ?? $line['points'] ?? [], 'curve_color' => $line['color'] ?? 'blue', 'documents' => $curve?->publicDocuments() ?? [],
                    'evidence_key' => PumpCheckEvidence::key($product, $curve, $graph, $line, (int) $input['hz']),
                    'source' => $curve ? ['url' => $curve->source_url, 'revision' => $curve->source_revision, 'page' => $curve->source_page, 'synthetic' => $curve->source_kind === 'synthetic', 'digitization' => $curve->digitization]
                        : ($graph ? ['url' => url($graph->source_url), 'revision' => 'SHA256:'.$graph->source_sha256, 'page' => 'Размеры и графики', 'synthetic' => false, 'catalogue' => true,
                            'note' => 'Расчёт по изображению карточки. Частоту, скорость и исполнение необходимо сверить по паспорту. Пунктирные продолжения не используются.'] : null)];
            })->values()->all();
        }
        unset($candidate);
        $pagination = new LengthAwarePaginator($visible, $total, self::PAGE_SIZE, $page, ['path' => route('pump-selector'), 'query' => request()->except('page', 'selected')]);

        foreach ($facets as &$options) {
            uasort($options, fn ($a, $b) => strnatcasecmp($a, $b));
        }
        unset($options);

        return ['candidates' => $visible, 'selected' => collect($visible)->firstWhere('id', $selectedId) ?? ($visible[0] ?? null), 'pagination' => $pagination, 'total' => $total, 'limited' => false, 'facets' => $facets, 'brands' => $brands];
    }
}
