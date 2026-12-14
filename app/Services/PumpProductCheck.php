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
            ? PumpPerformanceCurve::where('product_id', $product->id)->where('frequency_hz', 50)->orderBy('id')->get() : collect();
        // Inline models can live in a legacy circulation category; match the selector classification.
        $classified = $curves->first(fn ($curve) => isset(PumpCatalog::SELECTOR_TYPES[$curve->pump_type]))?->pump_type ?? $graph?->pump_type;
        if (isset(PumpCatalog::SELECTOR_TYPES[$classified])) {
            $type = $classified;
        }
        $ready = $curves->contains(fn ($curve) => $curve->trustedFor($product, 50)) || ($graph?->applicableTo($product, 50) ?? false);
        $hasGraph = app(PumpCatalogMaterials::class)->forProduct($product)['graph'] !== null;
        $params = ['tip' => $type, 'hz' => 50];
        if ($ready || $hasGraph) {
            // Browse mode keeps this SKU selected even before Q/H are entered or if it does not fit.
            $params += ['selected' => $product->id.'-none', 'hydraulic' => 'all', 'run' => 0];
        }

        return ['ready' => $ready, 'has_graph' => $hasGraph, 'type' => $type,
            'url' => route('pump-selector', $params),
            'help_url' => $type === 'circulation' ? route('pump-calculator') : route('knowledge-base.pump-selector'),
            'help_label' => $type === 'circulation' ? 'Рассчитать параметры отопления' : 'Как определить расход и напор'];
    }
}
