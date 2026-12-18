<?php

use App\Models\BlogPost;
use App\Models\Brand;
use App\Models\Category;
use App\Models\City;
use App\Models\InstallerProfile;
use App\Models\PartnerBranch;
use App\Models\Product;
use App\Support\Catalog\BoilerCatalog;
use App\Support\Catalog\WaterHeaterCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

Route::get('/sitemap.xml', function (Request $request) {
    $baseDomain = config('app.base_domain', 'kotlov.by');
    if ($request->getHost() !== $baseDomain) {
        $host = $request->getHost();
        $slug = str_ends_with($host, '.'.$baseDomain)
            ? str_replace('.'.$baseDomain, '', $host)
            : '';
        $city = $slug !== '' ? City::findBySlug($slug) : null;

        if (! $city || ! PartnerBranch::query()->visibleIn($city)->exists()) {
            return redirect()->away('https://'.$baseDomain.'/sitemap.xml', 301);
        }

        $xml = Cache::remember('sitemap.city.'.$city->slug.'.v4', 3600, function () use ($host, $city) {
            $categories = Category::active()
                ->whereNotNull('slug')
                ->where('slug', '!=', 'aktsiiiskidki')
                ->get(['id', 'parent_id', 'slug', 'sort_order', 'updated_at']);
            $categoriesById = $categories->keyBy('id');
            $publishedCategoryIds = [];

            foreach (Product::orderable()->whereNotNull('category_id')->distinct()->pluck('category_id') as $categoryId) {
                $current = $categoriesById->get((int) $categoryId);
                while ($current) {
                    $publishedCategoryIds[(int) $current->id] = true;
                    $current = $current->parent_id ? $categoriesById->get((int) $current->parent_id) : null;
                }
            }

            $gasCategory = $categories->firstWhere('slug', WaterHeaterCatalog::GAS);
            $gasAlias = $categories->firstWhere('slug', 'gas');
            if ($gasCategory && $gasAlias && isset($publishedCategoryIds[$gasAlias->id])) {
                $publishedCategoryIds[$gasCategory->id] = true;
            }

            $cityNews = BlogPost::published()->regional()->where('city_id', $city->id)->get();
            $urls = collect([
                ['location' => 'https://'.$host.'/', 'last_modified' => null],
                ['location' => 'https://'.$host.'/catalog', 'last_modified' => null],
            ])
                ->when($cityNews->isNotEmpty(), fn ($urls) => $urls->push(['location' => 'https://'.$host.'/news', 'last_modified' => null]))
                ->concat($categories
                    ->filter(fn (Category $category): bool => isset($publishedCategoryIds[(int) $category->id])
                        && ($category->slug !== 'gas' || ! $gasCategory))
                    ->sortBy(fn (Category $category): string => str_pad((string) $category->sort_order, 10, '0', STR_PAD_LEFT).'-'.str_pad((string) $category->id, 10, '0', STR_PAD_LEFT))
                    ->map(fn (Category $category): array => [
                        'location' => 'https://'.$host.'/'.$category->slug,
                        'last_modified' => $category->updated_at?->toAtomString(),
                    ]))
                ->concat($cityNews->map(fn (BlogPost $post): array => [
                        'location' => $post->publicUrl(), 'last_modified' => $post->updated_at?->toAtomString(),
                    ]));

            $doc = new DOMDocument('1.0', 'UTF-8');
            $doc->formatOutput = true;
            $namespace = 'http://www.sitemaps.org/schemas/sitemap/0.9';
            $urlset = $doc->createElementNS($namespace, 'urlset');
            $doc->appendChild($urlset);

            foreach ($urls as $url) {
                $urlNode = $doc->createElementNS($namespace, 'url');
                $location = $doc->createElementNS($namespace, 'loc');
                $location->appendChild($doc->createTextNode($url['location']));
                $urlNode->appendChild($location);

                if ($url['last_modified']) {
                    $lastModified = $doc->createElementNS($namespace, 'lastmod');
                    $lastModified->appendChild($doc->createTextNode($url['last_modified']));
                    $urlNode->appendChild($lastModified);
                }

                $urlset->appendChild($urlNode);
            }

            return $doc->saveXML();
        });

        return response($xml, 200)
            ->header('Content-Type', 'application/xml; charset=UTF-8')
            ->header('Cache-Control', 'public, max-age=3600');
    }

    $xml = Cache::remember('sitemap.xml.v8', 3600, function () {
        $baseUrl = 'https://kotlov.by';
        $urls = [];

        $addUrl = function (string $path, $lastModified = null, ?string $image = null, ?string $imageTitle = null) use (&$urls, $baseUrl) {
            $path = '/'.ltrim($path, '/');
            $location = $baseUrl.($path === '/' ? '' : $path);

            $imageUrl = null;
            if ($image && ! str_contains($image, 'product-placeholder')) {
                $candidate = str_starts_with($image, 'http://') || str_starts_with($image, 'https://')
                    ? $image
                    : $baseUrl.'/'.ltrim($image, '/');

                if (parse_url($candidate, PHP_URL_HOST) === 'kotlov.by') {
                    $imageUrl = $candidate;
                }
            }

            $urls[$location] = [
                'location' => $location,
                'last_modified' => $lastModified?->toAtomString(),
                'image' => $imageUrl,
                'image_title' => $imageUrl ? $imageTitle : null,
            ];
        };

        foreach ([
            '/', '/about', '/dostavka', '/vozvrat', '/reviews', '/catalog', '/regions', '/regions/news',
            '/brands', '/akcii', '/akcii/kotlov-xo-evo-26', '/akcii/hotta-ceramik-20-30', '/contacts', '/installers', '/become-installer',
            '/montazh-teplovyh-nasosov', '/montazh-kaminov', '/partners', '/suppliers', '/baza-znaniy', '/baza-znaniy/belomo-kata-skat-oboznacheniya', '/faq', '/privacy', '/blog',
            '/teplovye-nasosy-r290', '/teplovye-nasosy-dlya-radiatorov',
            '/teplovye-nasosy-dlya-teplogo-pola', '/teplovye-nasosy-dlya-doma',
        ] as $path) {
            $addUrl($path);
        }

        foreach (BoilerCatalog::LANDINGS as $slug => $landing) {
            if (Category::active()->where('slug', $slug)->exists()) {
                $addUrl('/'.$slug.'/'.$landing['slug']);
            }
        }

        if (Category::active()->where('slug', 'electric')->exists()) {
            foreach (array_keys(WaterHeaterCatalog::LANDINGS) as $selection) {
                $addUrl('/electric/'.$selection);
            }
        }

        if ($fittings = Category::active()->where('slug', \App\Support\Catalog\ThreadedFittingCatalog::ROOT)->first()) {
            foreach (app(\App\Support\Catalog\ThreadedFittingCatalog::class)->links(collect([$fittings->id])) as $link) {
                $addUrl($link['path']);
            }
        }

        Category::active()
            ->whereIn('id', app(\App\Services\CatalogPublishedCategories::class)->ids())
            ->when(Category::active()->where('slug', WaterHeaterCatalog::GAS)->exists(), fn ($query) => $query->where('slug', '!=', 'gas'))
            ->whereNotNull('slug')
            ->where('slug', '!=', 'aktsiiiskidki')
            ->orderBy('sort_order')->orderBy('id')
            ->get(['slug', 'updated_at'])->each(fn ($c) => $addUrl($c->slug, $c->updated_at));

        Product::orderable()
            ->with('category:id,slug,is_active')
            ->whereHas('category', fn ($q) => $q->where('is_active', true))
            ->orderBy('id')
            ->select(['id', 'category_id', 'slug', 'name', 'sku', 'images', 'updated_at'])
            ->chunk(500, function ($products) use ($addUrl) {
                foreach ($products as $product) {
                    if ($product->category?->slug && $product->slug) {
                        $addUrl(
                            $product->category->slug.'/'.$product->slug,
                            $product->updated_at,
                            $product->image_url,
                            $product->name
                        );
                    }
                }
            });

        Brand::active()
            ->whereNotNull('slug')
            ->whereHas('products', fn ($q) => $q->orderable())
            ->orderBy('name')
            ->get(['slug', 'updated_at'])->each(fn ($b) => $addUrl('brands/'.strtolower($b->slug), $b->updated_at));

        $ecokamin = Brand::active()->where('slug', 'ecokamin')->first();
        if ($ecokamin) {
            foreach (array_keys(\App\Support\Catalog\EcokaminSeries::groups($ecokamin)) as $slug) {
                $addUrl('brands/ecokamin/'.$slug);
            }
        }

        BlogPost::published()->general()->whereNotNull('slug')->orderByDesc('published_at')
            ->get(['slug', 'updated_at'])->each(fn ($p) => $addUrl('blog/'.$p->slug, $p->updated_at));

        InstallerProfile::query()->where('is_published', true)->whereNotNull('slug')
            ->orderBy('id')->get(['slug', 'updated_at'])
            ->each(fn ($i) => $addUrl('installers/'.$i->slug, $i->updated_at));

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $sitemapNamespace = 'http://www.sitemaps.org/schemas/sitemap/0.9';
        $imageNamespace = 'http://www.google.com/schemas/sitemap-image/1.1';
        $urlset = $doc->createElementNS($sitemapNamespace, 'urlset');
        $urlset->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:image', $imageNamespace);
        $doc->appendChild($urlset);

        foreach (array_values($urls) as $url) {
            $urlNode = $doc->createElementNS($sitemapNamespace, 'url');
            $locNode = $doc->createElementNS($sitemapNamespace, 'loc');
            $locNode->appendChild($doc->createTextNode($url['location']));
            $urlNode->appendChild($locNode);

            if ($url['last_modified']) {
                $lastmodNode = $doc->createElementNS($sitemapNamespace, 'lastmod');
                $lastmodNode->appendChild($doc->createTextNode($url['last_modified']));
                $urlNode->appendChild($lastmodNode);
            }

            if ($url['image']) {
                $imageNode = $doc->createElementNS($imageNamespace, 'image:image');
                $imageLocationNode = $doc->createElementNS($imageNamespace, 'image:loc');
                $imageLocationNode->appendChild($doc->createTextNode($url['image']));
                $imageNode->appendChild($imageLocationNode);

                if ($url['image_title']) {
                    $imageTitleNode = $doc->createElementNS($imageNamespace, 'image:title');
                    $imageTitleNode->appendChild($doc->createTextNode($url['image_title']));
                    $imageNode->appendChild($imageTitleNode);
                }

                $urlNode->appendChild($imageNode);
            }

            $urlset->appendChild($urlNode);
        }

        return $doc->saveXML();
    });

    return response($xml, 200)
        ->header('Content-Type', 'application/xml; charset=UTF-8')
        ->header('Cache-Control', 'public, max-age=86400');
})->name('sitemap');
