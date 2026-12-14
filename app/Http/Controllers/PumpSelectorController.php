<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\PumpCatalogGraph;
use App\Models\PumpPerformanceCurve;
use App\Services\PumpDutyPoint;
use App\Services\PumpSelectorCatalog;
use App\Services\PumpSelectorFilters;
use App\Support\Catalog\PumpCatalog;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PumpSelectorController extends Controller
{
    public function report(Request $request)
    {
        $input = $request->validate(['selected' => ['required', 'regex:/^\d+-(?:\d+|g\d+-\d+)$/'], 'q' => 'required|numeric|gt:0|max:100000', 'h' => 'required|numeric|gt:0|max:10000', 'hz' => ['required', Rule::in([50, 60])]]);
        [$productId, $curveId] = explode('-', $input['selected']);
        $product = Product::active()->notArchived()->with('brand')->findOrFail($productId);
        if (str_starts_with($curveId, 'g')) {
            $parts = explode('-', $input['selected']);
            $graph = PumpCatalogGraph::findOrFail(substr($parts[1], 1));
            abort_unless($graph->applicableTo($product, (int) $input['hz']), 404);
            $line = $graph->lines[(int) $parts[2]] ?? null;
            abort_unless($line, 404);
            $curve = new PumpPerformanceCurve;
            $curve->forceFill(['source_kind' => 'catalog_image', 'version' => $line['label'], 'frequency_hz' => $graph->frequency_hz, 'speed_rpm' => $graph->speed_rpm,
                'points' => $line['points'], 'head_uncertainty_m' => $line['head_uncertainty_m'], 'source_url' => url($graph->source_url),
                'source_revision' => 'SHA256:'.$graph->source_sha256, 'source_page' => 'Размеры и графики', 'verified_at' => $graph->imported_at]);
            $evaluation = $graph->evaluation($line, (float) $input['q'], (float) $input['h']);
        } else {
            $curve = PumpPerformanceCurve::findOrFail($curveId);
            abort_unless($curve->trustedFor($product, (int) $input['hz']), 404);
            $evaluation = PumpDutyPoint::evaluate($curve->points, (float) $input['q'], (float) $input['h'], $curve->head_uncertainty_m ?? 0);
        }
        $pdf = new Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $pdf->loadHtml(view('pages.pump-selector-report', compact('product', 'curve', 'input', 'evaluation'))->render());
        $pdf->setPaper('A4');
        $pdf->render();

        return response($pdf->output())->header('Content-Type', 'application/pdf')->header('Content-Disposition', 'inline; filename="pump-duty-point.pdf"')->header('Cache-Control', 'private, no-store');
    }

    private function input(Request $request): array
    {
        $selectedImp = is_string($selection = $request->input('selected')) && preg_match('/^(\d+)-(?:\d+|g\d+-\d+|none)$/', $selection, $selectedProduct)
            && Product::whereKey($selectedProduct[1])->whereHas('brand', fn ($brand) => $brand->where('name', 'IMP PUMPS'))->exists();
        $input = array_replace(['tip' => 'multistage', 'mode' => 'direct', 'q' => '', 'h' => '', 'qunit' => 'm3h', 'hunit' => 'm', 'hz' => 50, 'brand' => '', 'voltage' => '', 'orientation' => '', 'inlet' => '', 'outlet' => '', 'connection' => '', 'power_min' => '', 'power_max' => '', 'purpose' => '', 'execution' => '', 'length' => '', 'dn' => '', 'material' => '', 'control' => '', 'hydraulic' => 'passes', 'reserve_max' => '', 'availability' => '', 'include_imp' => $request->input('tip', 'multistage') !== 'circulation' || $request->input('brand') === 'IMP PUMPS' || $selectedImp, 'sort' => 'duty', 'selected' => '', 'run' => false, 'page' => 1], $request->validate([
            'tip' => ['sometimes', Rule::in(array_keys(PumpCatalog::SELECTOR_TYPES))],
            'mode' => ['sometimes', Rule::in(['direct', 'calculate'])],
            'q' => 'nullable|numeric|gt:0|max:100000', 'h' => 'nullable|numeric|gt:0|max:10000',
            'qunit' => ['sometimes', Rule::in(['m3h', 'lmin'])], 'hunit' => ['sometimes', Rule::in(['m', 'bar'])],
            'hz' => ['sometimes', Rule::in([50, 60])], 'sort' => ['sometimes', Rule::in(['duty', 'price', 'stock'])],
            'brand' => 'nullable|string|max:100', 'voltage' => 'nullable|string|max:30',
            'orientation' => ['nullable', Rule::in(['horizontal', 'vertical'])],
            'inlet' => 'nullable|string|max:30', 'outlet' => 'nullable|string|max:30',
            'connection' => ['nullable', Rule::in(['threaded', 'flanged'])],
            'purpose' => 'nullable|string|max:100', 'execution' => 'nullable|string|max:100', 'material' => 'nullable|string|max:100', 'control' => 'nullable|string|max:100',
            'length' => 'nullable|numeric|gt:0|max:10000', 'dn' => 'nullable|numeric|gt:0|max:10000',
            'hydraulic' => ['sometimes', Rule::in(['all', 'passes', 'verified'])], 'reserve_max' => 'nullable|numeric|min:0|max:10000',
            'availability' => ['nullable', Rule::in(['stock'])], 'include_imp' => 'sometimes|boolean',
            'power_min' => 'nullable|numeric|min:0|max:100000', 'power_max' => ['nullable', 'numeric', 'min:0', 'max:100000', Rule::when(is_numeric($request->input('power_min')), 'gte:power_min')],
            'selected' => 'nullable|string|max:40', 'run' => 'sometimes|boolean', 'page' => 'sometimes|integer|min:1|max:100000',
        ]));
        $extra = $request->validate(array_fill_keys(array_keys(PumpSelectorFilters::EXTRA_LABELS), 'nullable|string|max:100')
            + array_fill_keys(array_keys(PumpSelectorFilters::NUMERIC), 'nullable|numeric|gt:0|max:10000'));
        $input = array_replace(array_fill_keys(array_keys(PumpSelectorFilters::EXTRA_LABELS + PumpSelectorFilters::NUMERIC), ''), $input, $extra);
        $active = PumpSelectorFilters::fields($input['tip']) + PumpSelectorFilters::numericFields($input['tip']);
        foreach (array_keys(PumpSelectorFilters::LABELS + PumpSelectorFilters::EXTRA_LABELS + PumpSelectorFilters::NUMERIC) as $field) {
            if (! isset($active[$field])) {
                $input[$field] = '';
            }
        }
        foreach (['length', 'dn'] as $field) {
            if ($input[$field] !== '' && $input[$field] !== null) {
                $input[$field] = (string) (float) $input[$field];
            }
        }
        foreach (['purpose', 'execution', 'material', 'control', ...array_keys(PumpSelectorFilters::EXTRA_LABELS)] as $field) {
            $input[$field] = mb_strtolower(trim((string) $input[$field]));
        }

        return $input;
    }

    public function show(Request $request)
    {
        $input = $this->input($request);
        if ($input['run']) {
            $request->validate(['q' => 'required|numeric|gt:0', 'h' => 'required|numeric|gt:0']);
        }
        $q = $input['q'] !== '' && $input['q'] !== null ? PumpDutyPoint::flow((float) $input['q'], $input['qunit']) : null;
        $h = $input['h'] !== '' && $input['h'] !== null ? PumpDutyPoint::head((float) $input['h'], $input['hunit']) : null;
        $result = app(PumpSelectorCatalog::class)->load($input, $q, $h);

        return response()->view('pages.pump-selector', ['input' => $input, 'q' => $q, 'h' => $h, ...$result])
            ->header('Cache-Control', 'private, no-store');
    }
}
