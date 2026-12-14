<?php

namespace App\Services;

use App\Models\Product;
use App\Models\PumpCatalogGraph;
use App\Models\PumpPerformanceCurve;

/** Bind a browser's last verdict to the exact current curve, model and frequency. */
final class PumpCheckEvidence
{
    public static function key(Product $product, ?PumpPerformanceCurve $curve, ?PumpCatalogGraph $graph, ?array $line, int $hz): ?string
    {
        if ($curve) {
            $source = ['curve', $curve->id, $curve->source_revision, $curve->source_url, $curve->version,
                $curve->frequency_hz, $curve->speed_rpm, $curve->impeller_mm, $curve->points, $curve->head_uncertainty_m];
        } elseif ($graph && $line) {
            $source = ['graph', $graph->id, $graph->source_sha256, $graph->source_url, $graph->frequency_hz,
                $graph->speed_rpm, $line['label'], $line['points'], $line['head_uncertainty_m']];
        } else {
            return null;
        }

        return hash('sha256', json_encode([PumpPerformanceCurve::identity($product), $hz, $source], JSON_THROW_ON_ERROR));
    }
}
