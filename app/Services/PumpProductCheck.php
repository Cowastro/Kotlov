<?php

namespace App\Services;

use App\Models\Product;
use App\Models\PumpCatalogGraph;
use App\Models\PumpPerformanceCurve;
use App\Support\Catalog\PumpCatalog;
use Illuminate\Support\Facades\Schema;

/** An honest entry into engineering selection from the exact product being viewed. */
final class PumpProductCheck
{
    public function forProduct(Product $product): ?array
    {
        $type = collect(PumpCatalog::SELECTOR_TYPES)->search(fn ($type) => in_array($product->category?->slug, $type[1], true));
        if ($type === false || ! $product->is_active || $product->is_archived) {
            return null;
        }

        $graph = Schema::hasTable('pump_catalog_graphs') ? PumpCatalogGraph::where('product_id', $product->id)->first() : null;
        $curves = Schema::hasTable('pump_performance_curves')
            ? PumpPerformanceCurve::where('product_id', $product->id)->whereIn('frequency_hz', [50, 60])->orderBy('frequency_hz')->orderBy('id')->get() : collect();
        // Inline models can live in a legacy circulation category; match the selector classification.
        $classified = $curves->first(fn ($curve) => isset(PumpCatalog::SELECTOR_TYPES[$curve->pump_type]))?->pump_type ?? $graph?->pump_type;
        if (isset(PumpCatalog::SELECTOR_TYPES[$classified])) {
            $type = $classified;
        }
        $evidence = [];
        $speeds = [];
        foreach ([50, 60] as $hz) {
            $trusted = $curves->filter(fn ($curve) => $curve->trustedFor($product, $hz));
            if ($trusted->isNotEmpty()) {
                foreach ($trusted as $curve) {
                    $evidence[$product->id.'-'.$curve->id.':'.$hz] = PumpCheckEvidence::key($product, $curve, null, null, $hz);
                    $speeds[$product->id.'-'.$curve->id.':'.$hz] = $this->speedLabel($curve->version, $curve->speed_rpm);
                }
            } elseif ($graph?->applicableTo($product, $hz)) {
                foreach ($graph->lines as $index => $line) {
                    $evidence[$product->id.'-g'.$graph->id.'-'.$index.':'.$hz] = PumpCheckEvidence::key($product, null, $graph, $line, $hz);
                    $speeds[$product->id.'-g'.$graph->id.'-'.$index.':'.$hz] = $this->speedLabel($line['label'] ?? null, $graph->speed_rpm);
                }
            }
        }
        $ready = collect(array_keys($evidence))->contains(fn ($key) => str_ends_with($key, ':50'));
        $hasGraph = app(PumpCatalogMaterials::class)->forProduct($product)['graph'] !== null;
        $params = ['tip' => $type, 'hz' => 50];
        if ($ready || $hasGraph) {
            // Browse mode keeps this SKU selected even before Q/H are entered or if it does not fit.
            $params += ['selected' => $product->id.'-none', 'hydraulic' => 'all', 'run' => 0];
        }

        return ['ready' => $ready, 'has_graph' => $hasGraph, 'type' => $type, 'evidence' => $evidence, 'speeds' => $speeds,
            'url' => route('pump-selector', $params),
            'help_url' => $type === 'circulation' ? route('pump-calculator') : route('knowledge-base.pump-selector'),
            'help_label' => $type === 'circulation' ? 'Рассчитать параметры отопления' : 'Как определить расход и напор'];
    }

    private function speedLabel(?string $version, ?int $rpm): ?string
    {
        if (preg_match('/скорость\s*(\d+)/iu', $version ?? '', $match)) {
            return 'Скорость '.$match[1];
        }

        return $rpm > 0 ? $rpm.' об/мин' : null;
    }
}
