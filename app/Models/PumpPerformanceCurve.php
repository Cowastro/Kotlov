<?php

namespace App\Models;

use App\Services\PumpDutyPoint;
use Illuminate\Database\Eloquent\Model;

class PumpPerformanceCurve extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['points' => 'array', 'documents' => 'array', 'installation' => 'array', 'digitization' => 'array', 'head_uncertainty_m' => 'float', 'verified_at' => 'datetime'];

    /** A rename / changed SKU invalidates the attestation until reviewed. */
    public static function identity(Product $product): string
    {
        return hash('sha256', implode('|', [$product->id, $product->brand_id, $product->sku, $product->name]));
    }

    public function trustedFor(Product $product, int $hz): bool
    {
        // An explicitly replaced catalogue graph must not silently fall back to an older attestation.
        $catalogue = PumpCatalogGraph::where('product_id', $product->id)->first();
        if ($catalogue && (($catalogue->calibration['supersedes_manufacturer'] ?? false) || ! $catalogue->applicableTo($product, $hz))) {
            return false;
        }

        return (int) $this->product_id === (int) $product->id && hash_equals($this->identity_hash, self::identity($product))
            && $this->article === $product->sku && $this->brand === $product->brand?->name
            && (int) $this->frequency_hz === $hz && $this->speed_rpm > 0 && trim($this->version) !== ''
            && $this->verified_at && trim($this->source_revision) !== '' && trim($this->source_page) !== ''
            && (preg_match('~^https://~', $this->source_url) || ($this->source_kind === 'synthetic' && app()->environment('local', 'testing')))
            && ($this->source_kind === 'manufacturer' || ($this->source_kind === 'synthetic' && app()->environment('local', 'testing')))
            && PumpDutyPoint::valid($this->points);
    }

    public function publicDocuments(): array
    {
        return array_values(array_filter($this->documents ?? [], fn ($doc) => is_array($doc)
            && ($doc['redistributable'] ?? false) === true && ! empty($doc['rights']) && ! empty($doc['title'])
            && preg_match('~^https://~', $doc['url'] ?? '')));
    }
}
