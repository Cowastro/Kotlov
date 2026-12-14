<?php

namespace App\Support;

use App\Models\ContactRequest;
use App\Models\Product;

final class ContactRequestProductContext
{
    /** @return array{product: ?Product, name: ?string, url: ?string} */
    public static function for(ContactRequest $lead): array
    {
        $url = self::storefrontUrl($lead->product_url);
        $product = $lead->product;

        if (! $product && $url) {
            $segments = explode('/', trim((string) parse_url($url, PHP_URL_PATH), '/'));

            if (in_array(count($segments), [2, 3], true)) {
                $slug = array_pop($segments);
                $category = array_pop($segments);
                $parent = array_pop($segments);
                $product = Product::query()->where('slug', $slug)
                    ->whereHas('category', fn ($query) => $query->where('slug', $category)
                        ->when($parent, fn ($query) => $query->whereHas('parent', fn ($query) => $query->where('slug', $parent))))
                    ->first();
            }
        }

        if (! $url && $product?->category && filled($product->slug)) {
            $url = url('/'.$product->category->slug.'/'.$product->slug);
        }

        return ['product' => $product, 'name' => $lead->product_name ?: $product?->name, 'url' => $url];
    }

    private static function storefrontUrl(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || preg_match('~[\x00-\x20\x7f\\\\]~', $value)) {
            return null;
        }

        if (str_starts_with($value, '/') && ! str_starts_with($value, '//')) {
            return url($value);
        }

        $parts = parse_url($value);
        $host = strtolower($parts['host'] ?? '');
        $storefront = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        if (! in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || ! ($host === $storefront || $host === 'kotlov.by' || str_ends_with($host, '.kotlov.by'))) {
            return null;
        }

        return $value;
    }
}
