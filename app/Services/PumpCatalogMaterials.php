<?php

namespace App\Services;

use App\Models\Product;

/** Reuse files already published on this exact product's card, without interpreting pixels as Q/H. */
final class PumpCatalogMaterials
{
    public function forProduct(Product $product): array
    {
        $drawings = [];
        foreach (is_array($product->drawings) ? $product->drawings : [] as $drawing) {
            if (! is_array($drawing) || ! $this->allowedUrl($drawing['url'] ?? null, true)) {
                continue;
            }
            $label = is_string($drawing['label'] ?? null) ? $drawing['label'] : 'Размеры и графики';
            $drawings[] = ['title' => mb_substr($label, 0, 200), 'url' => $drawing['url'],
                'is_graph' => (bool) preg_match('/график|характеристик|крив|curve|grafik|q[\s–—-]*h/iu', $label.' '.basename(parse_url($drawing['url'], PHP_URL_PATH)))];
        }
        $documents = [];
        foreach (is_array($product->documents) ? $product->documents : [] as $document) {
            $url = is_array($document) ? ($document['url'] ?? null) : $document;
            if (! $this->allowedUrl($url)) {
                continue;
            }
            $label = is_array($document) && is_string($document['label'] ?? null) ? $document['label'] : 'Документ';
            $documents[] = ['title' => mb_substr($label, 0, 200), 'url' => $url];
        }

        // A newly appended Q–H graph supersedes the older one. Dimension drawings do not.
        return ['graph' => collect($drawings)->last(fn ($drawing) => $drawing['is_graph']), 'drawings' => $drawings, 'documents' => $documents];
    }

    private function allowedUrl(mixed $url, bool $image = false): bool
    {
        if (! is_string($url) || preg_match('/[\x00-\x20\\\\]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $path = $parts['path'] ?? '';
        if (str_contains(rawurldecode(rawurldecode($path)), '..') || str_starts_with($url, '//')) {
            return false;
        }
        $relative = ! isset($parts['scheme'], $parts['host']) && str_starts_with($url, '/');
        $https = ($parts['scheme'] ?? '') === 'https' && ! empty($parts['host']);
        if ($image) {
            $ownHost = ! isset($parts['host']) || in_array(strtolower($parts['host']), [strtolower(config('app.base_domain', 'kotlov.by')), strtolower(request()->getHost())], true);

            return ($relative || $https) && $ownHost && preg_match('~^/(?:img|images|storage|docs|proxy-image)/~', $path)
                && preg_match('/\.(?:png|jpe?g|webp|gif|avif|svg)$/i', $path);
        }

        return $https || ($relative && (bool) preg_match('~^/(?:img|images|storage|docs)/~', $path));
    }
}
