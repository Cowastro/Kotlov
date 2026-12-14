<?php

namespace App\Models;

use App\Services\PumpCatalogMaterials;
use App\Services\PumpDutyPoint;
use Illuminate\Database\Eloquent\Model;

/** An approximate reading of the product's own image, never a manufacturer attestation. */
class PumpCatalogGraph extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['lines' => 'array', 'calibration' => 'array', 'installation' => 'array', 'imported_at' => 'datetime', 'frequency_hz' => 'integer'];

    public function applicableTo(Product $product, int $hz): bool
    {
        if ($this->status !== 'ready' || (int) $this->product_id !== (int) $product->id
            || $this->sku !== $product->sku || $this->brand !== $product->brand?->name
            || ! hash_equals($this->identity_hash, PumpPerformanceCurve::identity($product))
            || ($this->frequency_hz !== null && $this->frequency_hz !== $hz)) {
            return false;
        }
        $graphs = app(PumpCatalogMaterials::class)->forProduct($product)['drawings'];
        if (! collect($graphs)->contains(fn ($image) => $image['is_graph'] && $image['url'] === $this->source_url)) {
            return false;
        }
        $path = self::localPath($this->source_url);

        // A replaced file stops participating until re-imported and SHA checked.
        return $path !== null && is_file($path) && filesize($path) === (int) $this->source_bytes
            && filemtime($path) === (int) $this->source_mtime
            && count($this->lines ?? []) > 0 && collect($this->lines)->every(fn ($line) => PumpDutyPoint::valid($line['points'] ?? null));
    }

    public static function localPath(string $url): ?string
    {
        $parts = parse_url($url);
        $path = $parts['path'] ?? '';
        if ($parts === false || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\\\\]/', $url)
            || str_contains(rawurldecode(rawurldecode($path)), '..')
            || (isset($parts['host']) && strtolower($parts['host']) !== 'kotlov.by')
            || ! preg_match('~^/(?:img|images|storage)/.+\.png$~i', $path)) {
            return null;
        }

        return public_path(ltrim($path, '/'));
    }

    public function evaluation(array $line, ?float $q, ?float $h): array
    {
        $evaluation = PumpDutyPoint::evaluate($q !== null && $h !== null ? $line['points'] : null, $q ?? 0, $h ?? 0, (float) $line['head_uncertainty_m']);
        $evaluation['graph_status'] = $evaluation['status'];
        // A digitized catalogue image does not certify the operating frequency/speed/version.
        if ($evaluation['status'] === 'passes') {
            $evaluation['status'] = 'unknown';
        }
        $evaluation['catalogue_graph'] = true;

        return $evaluation;
    }
}
