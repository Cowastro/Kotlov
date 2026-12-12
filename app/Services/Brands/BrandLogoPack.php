<?php

namespace App\Services\Brands;

use App\Models\Brand;
use Illuminate\Support\Facades\Storage;

/**
 * Applies a reviewed slug → logo pack (database/data/brand_logos_*.json) to brands whose logo
 * is empty or points to a missing file. Working logos are never replaced.
 */
class BrandLogoPack
{
    /** @return array{updated:int, kept:int, missing_brand:int, missing_file:int} */
    public function apply(string $path): array
    {
        $stats = ['updated' => 0, 'kept' => 0, 'missing_brand' => 0, 'missing_file' => 0];
        $pack = json_decode((string) file_get_contents($path), true) ?: [];

        foreach ($pack as $slug => $entry) {
            $logo = ltrim((string) ($entry['logo'] ?? ''), '/');
            if ($logo === '' || ! is_file(public_path($logo))) {
                $stats['missing_file']++;
                continue;
            }

            $brand = Brand::query()->where('slug', (string) $slug)->first();
            if (! $brand) {
                $stats['missing_brand']++;
                continue;
            }

            if ($this->works($brand->logo)) {
                $stats['kept']++;
                continue;
            }

            $brand->forceFill(['logo' => $logo])->save();
            $stats['updated']++;
        }

        return $stats;
    }

    public function works(?string $logo): bool
    {
        $logo = trim((string) $logo);
        if ($logo === '') {
            return false;
        }
        if (str_starts_with($logo, 'http://') || str_starts_with($logo, 'https://')) {
            return true;
        }

        $relative = ltrim($logo, '/');

        return is_file(public_path($relative))
            || Storage::disk('public')->exists($relative)
            || is_file(public_path('images/'.$relative));
    }
}
