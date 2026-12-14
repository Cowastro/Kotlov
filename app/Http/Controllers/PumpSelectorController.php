<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\PumpPerformanceCurve;
use App\Services\PumpCatalogMaterials;
use App\Services\PumpDutyPoint;
use App\Support\Catalog\PumpCatalog;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class PumpSelectorController extends Controller
{
    public function report(Request $request)
    {
        $input = $request->validate(['selected' => ['required', 'regex:/^\d+-\d+$/'], 'q' => 'required|numeric|gt:0|max:100000', 'h' => 'required|numeric|gt:0|max:10000', 'hz' => ['required', Rule::in([50, 60])]]);
        [$productId, $curveId] = explode('-', $input['selected']);
        $product = Product::active()->notArchived()->with('brand')->findOrFail($productId);
        $curve = PumpPerformanceCurve::findOrFail($curveId);
        abort_unless($curve->trustedFor($product, (int) $input['hz']), 404);
        $evaluation = PumpDutyPoint::evaluate($curve->points, (float) $input['q'], (float) $input['h'], $curve->head_uncertainty_m ?? 0);
        $pdf = new Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $pdf->loadHtml(view('pages.pump-selector-report', compact('product', 'curve', 'input', 'evaluation'))->render());
        $pdf->setPaper('A4');
        $pdf->render();

        return response($pdf->output())->header('Content-Type', 'application/pdf')->header('Content-Disposition', 'inline; filename="pump-duty-point.pdf"')->header('Cache-Control', 'private, no-store');
    }

    private function input(Request $request): array
    {
        return array_replace(['tip' => 'multistage', 'mode' => 'direct', 'q' => '', 'h' => '', 'qunit' => 'm3h', 'hunit' => 'm', 'hz' => 50, 'brand' => '', 'voltage' => '', 'orientation' => '', 'inlet' => '', 'outlet' => '', 'connection' => '', 'power_min' => '', 'power_max' => '', 'sort' => 'duty', 'selected' => '', 'run' => false], $request->validate([
            'tip' => ['sometimes', Rule::in(array_keys(PumpCatalog::SELECTOR_TYPES))],
            'mode' => ['sometimes', Rule::in(['direct', 'calculate'])],
            'q' => 'nullable|numeric|gt:0|max:100000', 'h' => 'nullable|numeric|gt:0|max:10000',
            'qunit' => ['sometimes', Rule::in(['m3h', 'lmin'])], 'hunit' => ['sometimes', Rule::in(['m', 'bar'])],
            'hz' => ['sometimes', Rule::in([50, 60])], 'sort' => ['sometimes', Rule::in(['duty', 'price', 'stock'])],
            'brand' => 'nullable|string|max:100', 'voltage' => 'nullable|string|max:30',
            'orientation' => ['nullable', Rule::in(['horizontal', 'vertical'])],
            'inlet' => 'nullable|string|max:30', 'outlet' => 'nullable|string|max:30',
            'connection' => ['nullable', Rule::in(['threaded', 'flanged'])],
            'power_min' => 'nullable|numeric|min:0|max:100000', 'power_max' => 'nullable|numeric|min:0|max:100000|gte:power_min',
            'selected' => 'nullable|string|max:40', 'run' => 'sometimes|boolean',
        ]));
    }

    public function show(Request $request)
    {
        $input = $this->input($request);
        if ($input['run']) {
            $request->validate(['q' => 'required|numeric|gt:0', 'h' => 'required|numeric|gt:0']);
        }
        $q = $input['q'] !== '' && $input['q'] !== null ? PumpDutyPoint::flow((float) $input['q'], $input['qunit']) : null;
        $h = $input['h'] !== '' && $input['h'] !== null ? PumpDutyPoint::head((float) $input['h'], $input['hunit']) : null;
        $hasCurves = Schema::hasTable('pump_performance_curves');
        $reviewedIds = $hasCurves ? PumpPerformanceCurve::select('product_id')->where('pump_type', $input['tip'])->where('frequency_hz', $input['hz'])->where('source_kind', 'manufacturer') : null;
        // Reviewed In-Line models can live in legacy circulation categories. Keep their URLs intact.
        $query = Product::active()->notArchived()->whereHas('category')->where(function ($query) use ($input, $reviewedIds) {
            $query->whereHas('category', fn ($category) => $category->whereIn('slug', PumpCatalog::SELECTOR_TYPES[$input['tip']][1]));
            if ($reviewedIds) {
                $query->orWhereIn('products.id', $reviewedIds);
            }
        });
        if ($input['brand']) {
            $query->whereHas('brand', fn ($query) => $query->where('name', $input['brand']));
        }
        // Bounded catalogue read. No supplier/private price fields are sent to the browser.
        if ($hasCurves) {
            // Do not lose reviewed models behind the bounded catalogue's first 600 IDs.
            $query->orderByDesc(PumpPerformanceCurve::selectRaw('COUNT(*)')->whereColumn('product_id', 'products.id')->where('frequency_hz', $input['hz']));
        }
        // Product::supplier is a legacy User account, not the Supplier channel model.
        // Channel transitions are already loaded through withSupplierChannels().
        $products = $query->withSupplierChannels()->with(['category', 'brand', 'allAttributeValues.attribute', 'allAttributeValues.option', 'supplier'])->orderBy('id')->limit(601)->get();
        $limited = $products->count() > 600;
        $products = $products->take(600);
        $curves = $hasCurves
            ? PumpPerformanceCurve::whereIn('product_id', $products->modelKeys())->orderBy('id')->get()->groupBy('product_id') : collect();
        $candidates = [];
        foreach ($products as $product) {
            $materials = app(PumpCatalogMaterials::class)->forProduct($product);
            $catalog = app(PumpCatalog::class);
            $facts = $catalog->productFacts($product, $product->category->slug, $catalog->dimensions($product->category->slug));
            $rows = in_array($input['tip'], ['multistage', 'monoblock'], true)
                ? ($curves->get($product->id, collect())->filter(fn ($curve) => $curve->trustedFor($product, (int) $input['hz']))) : collect();
            foreach ($rows->isEmpty() ? [null] : $rows as $curve) {
                $installation = $curve?->installation ?? [];
                if (! isset($installation['voltage']) && count($facts['options']['voltage'] ?? []) === 1) {
                    $installation['voltage'] = $facts['options']['voltage'][0];
                }
                // Missing installation data never satisfies a requested installation filter.
                foreach (['voltage', 'orientation', 'inlet', 'outlet', 'connection'] as $filter) {
                    if ($input[$filter] && (string) ($installation[$filter] ?? '') !== $input[$filter]) {
                        continue 2;
                    }
                }
                if (($input['power_min'] !== '' && $input['power_min'] !== null && (! isset($installation['power_kw']) || $installation['power_kw'] < $input['power_min']))
                    || ($input['power_max'] !== '' && $input['power_max'] !== null && (! isset($installation['power_kw']) || $installation['power_kw'] > $input['power_max']))) {
                    continue;
                }
                $evaluation = PumpDutyPoint::evaluate($q !== null && $h !== null ? $curve?->points : null, $q ?? 0, $h ?? 0, $curve?->head_uncertainty_m ?? 0);
                $statusLabel = $evaluation['status'] === 'unknown'
                    ? ($evaluation['uncertain'] ? 'В пределах точности графика · проверить' : ($curve ? 'Введите расход и напор' : ($materials['graph'] ? 'График есть · расчёт не подключён' : 'Нет числовых данных Q–H')))
                    : PumpDutyPoint::LABELS[$evaluation['status']];
                $candidates[] = [
                    'id' => $product->id.'-'.($curve?->id ?? 'none'), 'product_id' => $product->id,
                    'name' => $product->name, 'sku' => $product->sku, 'brand' => $product->brand?->name,
                    'image' => $product->image_url,
                    'summary' => array_slice($facts['card'] ?? [], 0, 3, true),
                    'url' => url('/'.$product->category->slug.'/'.$product->slug),
                    'price' => $product->requires_price_confirmation ? null : ((float) $product->price ?: null),
                    // This is the public stock resolver, not the unverified imported in_stock flag.
                    'stock' => $product->publicAvailabilityLabel(),
                    'available' => $product->publicAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK,
                    'version' => $curve?->version, 'hz' => $curve?->frequency_hz, 'rpm' => $curve?->speed_rpm,
                    'impeller' => $curve?->impeller_mm, 'points' => $curve?->points ?? [],
                    'source' => $curve ? ['url' => $curve->source_url, 'revision' => $curve->source_revision, 'page' => $curve->source_page, 'synthetic' => $curve->source_kind === 'synthetic', 'digitization' => $curve->digitization] : null,
                    'documents' => $curve?->publicDocuments() ?? [], 'installation' => $installation,
                    'catalog_materials' => $materials, 'status_label' => $statusLabel,
                    ...$evaluation,
                ];
            }
        }
        usort($candidates, function ($a, $b) use ($input) {
            $rank = fn ($row) => [$row['uncertain'] ? 1 : ['passes' => 0, 'insufficient' => 2, 'outside' => 3, 'unknown' => 4][$row['status']], empty($row['points']) ? 1 : 0, $row['excess'] ? 1 : 0, abs($row['margin'] ?? INF), $row['id']];

            return match ($input['sort']) {
                'price' => [$a['price'] ?? INF, $rank($a)] <=> [$b['price'] ?? INF, $rank($b)],
                'stock' => [! $a['available'], $rank($a)] <=> [! $b['available'], $rank($b)],
                default => $rank($a) <=> $rank($b),
            };
        });
        $selected = collect($candidates)->firstWhere('id', $input['selected']) ?? ($candidates[0] ?? null);

        return response()->view('pages.pump-selector', compact('input', 'q', 'h', 'candidates', 'selected', 'limited'))
            ->header('Cache-Control', 'private, no-store');
    }
}
