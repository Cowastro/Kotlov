<?php

namespace App\Services\Market\Adapters;

use App\Models\Brand;
use App\Models\MarketPriceCollectionRun;
use App\Models\MarketPriceSource;
use App\Models\Product;
use App\Services\Market\CompetitorProductMatcher;
use App\Services\Market\Concerns\ParsesStorefrontHtml;
use App\Services\Market\Contracts\MarketPriceSourceAdapter;
use App\Services\Market\MarketCollectionHttpClient;
use App\Services\Market\MarketPriceCollectionManager;
use App\Services\Market\MarketRobotsPolicy;
use DOMXPath;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A competitor storefront read the way a visitor browses it: the brands index, then each brand's listing pages.
 * Only brands we also sell are visited; every listed product is matched to our card of the same brand by model
 * (CompetitorProductMatcher). Brands are walked in turns between runs (`cursor` in collection_settings), within
 * the source's request limits and robots.txt. Defaults fit hot.by (OpenCart); other shops override the XPaths.
 */
class StorefrontBrandPagesMarketPriceAdapter implements MarketPriceSourceAdapter
{
    use ParsesStorefrontHtml;

    private const DEFAULTS = [
        'brands_path' => '/brands/',
        'card_xpath' => '//div[contains(concat(" ", normalize-space(@class), " "), " col-product ")]',
        'name_xpath' => './/a[contains(@class, "product-info__name")]',
        'price_xpath' => './/*[contains(@class, "product-price__current")]',
        'stock_xpath' => './/*[contains(@class, "product-info__instock")]',
        'page_param' => 'page',
        'max_pages_per_brand' => 10,
        'ai_matches_per_run' => 15,
        // A pause between pages keeps the load on the competitor's site at a visitor's pace.
        'delay_ms' => 800,
    ];

    public function __construct(
        private readonly MarketCollectionHttpClient $http,
        private readonly MarketPriceCollectionManager $manager,
        private readonly MarketRobotsPolicy $robots,
    ) {}

    public function key(): string
    {
        return 'brand_pages_v1';
    }

    public function collect(MarketPriceSource $source, MarketPriceCollectionRun $run): void
    {
        $settings = array_replace(self::DEFAULTS, (array) ($source->collection_settings ?? []));
        $base = rtrim((string) $source->base_url, '/');
        $index = $this->http->get($run, $base.'/'.ltrim((string) $settings['brands_path'], '/'), html: true);
        if ($index === null) {
            return;
        }

        $pairs = $this->sharedBrands($this->brandLinks($index->body(), $base));
        if ($pairs === []) {
            $this->manager->warn($run, 'no_shared_brands', 'На странице брендов источника не найдено брендов из нашего каталога.');

            return;
        }
        $allowedUrls = $this->robots->filterAllowed($source, $run, array_column($pairs, 'url'));
        $pairs = array_values(array_filter($pairs, fn (array $pair): bool => in_array($pair['url'], $allowedUrls, true)));
        if ($pairs === []) {
            return;
        }

        $matcher = new CompetitorProductMatcher((int) $settings['ai_matches_per_run']);
        $cursor = ((int) Arr::get($settings, 'cursor', 0)) % count($pairs);
        $completed = 0;
        for ($step = 0; $step < count($pairs); $step++) {
            $pair = $pairs[($cursor + $step) % count($pairs)];
            if (! $this->collectBrand($source, $run, $settings, $pair, $matcher)) {
                break;
            }
            $completed++;
        }

        $source->forceFill(['collection_settings' => array_replace((array) ($source->collection_settings ?? []), [
            'cursor' => ($cursor + $completed) % count($pairs),
            'shared_brands' => count($pairs),
        ])])->saveQuietly();
        if ($completed < count($pairs)) {
            $this->manager->warn($run, 'brands_left_for_next_run', 'Пройдено брендов: '.$completed.' из '.count($pairs).'; остальные — в следующих запусках.');
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array{url: string, name: string, brand: Brand}  $pair
     * @return bool false when the request budget ran out before the brand was finished
     */
    private function collectBrand(MarketPriceSource $source, MarketPriceCollectionRun $run, array $settings, array $pair, CompetitorProductMatcher $matcher): bool
    {
        $candidates = Product::query()
            ->active()->notArchived()
            ->where('brand_id', $pair['brand']->id)
            ->get(['id', 'name', 'slug', 'category_id', 'price', 'brand_id']);
        $seen = [];

        for ($page = 1; $page <= (int) $settings['max_pages_per_brand']; $page++) {
            $url = $page === 1 ? $pair['url'] : $pair['url'].(str_contains($pair['url'], '?') ? '&' : '?').$settings['page_param'].'='.$page;
            usleep(max(0, (int) $settings['delay_ms']) * 1000);
            $response = $this->http->get($run, $url, html: true);
            if ($response === null) {
                return false;
            }

            $cards = $this->cards($this->xpath($response->body()), $settings);
            $fresh = array_filter($cards, fn (array $card): bool => ! isset($seen[$card['url']]));
            if ($fresh === []) {
                return true;
            }
            foreach ($fresh as $card) {
                $seen[$card['url']] = true;
                $this->recordCard($source, $run, $card, $candidates, $pair, $matcher);
            }
            if (! str_contains($response->body(), $settings['page_param'].'='.($page + 1))) {
                return true;
            }
        }

        return true;
    }

    /**
     * @param  array{name: string, url: string, price: float, availability: string}  $card
     * @param  Collection<int, Product>  $candidates
     * @param  array{url: string, name: string, brand: Brand}  $pair
     */
    private function recordCard(MarketPriceSource $source, MarketPriceCollectionRun $run, array $card, Collection $candidates, array $pair, CompetitorProductMatcher $matcher): void
    {
        $match = $matcher->match($card['name'], $candidates, $pair['brand']->name);
        if (! $match) {
            $this->manager->skip($run, 'no_match', 'Нет однозначной карточки для «'.Str::limit($card['name'], 120).'».');

            return;
        }
        $verdict = $this->previousVerdict($source, $match['product'], $card['url']);
        if ($verdict === 'rejected') {
            $this->manager->skip($run, 'rejected_match', 'Сопоставление «'.Str::limit($card['name'], 120).'» ранее отклонено менеджером.');

            return;
        }

        $this->manager->recordFetched($run, $match['product'], [
            'url' => $card['url'],
            'external_name' => $card['name'],
            'observed_price' => $card['price'],
            'currency' => $source->currency ?: 'BYN',
            'exchange_rate_to_byn' => 1,
            'region' => $source->region,
            'availability_status' => $card['availability'],
            'match_method' => $match['method'],
            'match_confidence' => $match['confidence'],
            'is_confirmed' => $verdict === 'confirmed',
            'is_comparable' => $verdict === 'confirmed',
            'validation_flags' => $verdict === 'confirmed' ? ['confirmed_earlier'] : ['requires_human_confirmation'],
            'observed_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<array{name: string, url: string, price: float, availability: string}>
     */
    private function cards(DOMXPath $xpath, array $settings): array
    {
        $cards = [];
        foreach ($xpath->query((string) $settings['card_xpath']) ?: [] as $node) {
            $link = $xpath->query((string) $settings['name_xpath'], $node)?->item(0);
            $price = $this->parsePrice($xpath->query((string) $settings['price_xpath'], $node)?->item(0)?->textContent);
            $href = $link?->attributes?->getNamedItem('href')?->nodeValue;
            $name = trim(preg_replace('/\s+/u', ' ', (string) $link?->textContent) ?? '');
            if ($name === '' || ! $href || ! $price) {
                continue;
            }
            $cards[] = [
                'name' => $name,
                'url' => $href,
                'price' => $price,
                'availability' => $this->availabilityFrom($xpath->query((string) $settings['stock_xpath'], $node)?->item(0)?->textContent),
            ];
        }

        return $cards;
    }

    /** @return list<array{name: string, url: string}> */
    private function brandLinks(string $html, string $base): array
    {
        $host = parse_url($base, PHP_URL_HOST);
        $links = [];
        foreach ($this->xpath($html)->query('//a[@href]') ?: [] as $anchor) {
            $href = (string) $anchor->attributes?->getNamedItem('href')?->nodeValue;
            $name = trim(preg_replace('/\s+/u', ' ', (string) $anchor->textContent) ?? '');
            $parts = parse_url($href);
            // A brand page is a single path segment on the same host: https://hot.by/baxi/
            if ($name === '' || mb_strlen($name) > 60 || ($parts['host'] ?? null) !== $host
                || ! preg_match('#^/[a-z0-9-]+/?$#', (string) ($parts['path'] ?? '')) || isset($parts['query'])) {
                continue;
            }
            $links[$href] ??= ['name' => $name, 'url' => $href];
        }

        return array_values($links);
    }

    /**
     * @param  list<array{name: string, url: string}>  $links
     * @return list<array{url: string, name: string, brand: Brand}>
     */
    private function sharedBrands(array $links): array
    {
        $key = fn (string $value): string => preg_replace('/[^\p{L}\d]+/u', '', Str::lower(str_replace('ё', 'е', $value))) ?? '';
        $ours = Brand::query()
            ->whereHas('products', fn ($query) => $query->where('is_active', true)->where('is_archived', false))
            ->get(['id', 'name', 'slug']);
        $byKey = [];
        foreach ($ours as $brand) {
            $byKey[$key($brand->name)] ??= $brand;
            $byKey[$key((string) $brand->slug)] ??= $brand;
        }

        $pairs = [];
        foreach ($links as $link) {
            $slug = trim((string) parse_url($link['url'], PHP_URL_PATH), '/');
            $brand = $byKey[$key($link['name'])] ?? $byKey[$key(preg_replace('/-group$/', '', $slug) ?? $slug)] ?? null;
            if ($brand && ! isset($pairs[$brand->id])) {
                $pairs[$brand->id] = ['url' => $link['url'], 'name' => $link['name'], 'brand' => $brand];
            }
        }

        return array_values($pairs);
    }
}
