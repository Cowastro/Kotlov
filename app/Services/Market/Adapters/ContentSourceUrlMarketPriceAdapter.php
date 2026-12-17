<?php

namespace App\Services\Market\Adapters;

use App\Models\MarketPriceCollectionRun;
use App\Models\MarketPriceSource;
use App\Models\Product;
use App\Services\Market\Concerns\ParsesStorefrontHtml;
use App\Services\Market\Contracts\MarketPriceSourceAdapter;
use App\Services\Market\MarketCollectionHttpClient;
use App\Services\Market\MarketPriceCollectionManager;
use App\Services\Market\MarketRobotsPolicy;
use Illuminate\Support\Facades\DB;

/**
 * Competitor price from the very page our card was enriched from (`products.content_source_url` on the source's
 * host, e.g. teplodvor.by). The product identity is the page itself, so the observation is an exact match.
 * The stalest cards go first, so every card is revisited in turn within the daily request limit.
 */
class ContentSourceUrlMarketPriceAdapter implements MarketPriceSourceAdapter
{
    use ParsesStorefrontHtml;

    public function __construct(
        private readonly MarketCollectionHttpClient $http,
        private readonly MarketPriceCollectionManager $manager,
        private readonly MarketRobotsPolicy $robots,
    ) {}

    public function key(): string
    {
        return 'content_source_url_v1';
    }

    public function collect(MarketPriceSource $source, MarketPriceCollectionRun $run): void
    {
        $base = rtrim((string) $source->base_url, '/');
        $host = (string) parse_url($base, PHP_URL_HOST);
        $bareHost = preg_replace('/^www\./', '', $host) ?? $host;
        // One request goes to robots.txt; the rest of the run's budget goes to product pages.
        $limit = max(1, (int) $source->max_requests_per_run - 1);

        $lastSeen = DB::table('market_price_observations')
            ->selectRaw('product_id, MAX(observed_at) as last_seen')
            ->where('market_price_source_id', $source->id)
            ->groupBy('product_id');
        $products = Product::query()
            ->active()->notArchived()
            ->where(fn ($query) => $query
                ->where('content_source_url', 'like', 'https://'.$bareHost.'/%')
                ->orWhere('content_source_url', 'like', 'https://www.'.$bareHost.'/%'))
            ->leftJoinSub($lastSeen, 'seen', 'seen.product_id', '=', 'products.id')
            ->orderByRaw('seen.last_seen IS NOT NULL')
            ->orderBy('seen.last_seen')
            ->orderBy('products.id')
            ->limit($limit)
            ->get(['products.id', 'products.name', 'products.content_source_url']);
        if ($products->isEmpty()) {
            $this->manager->warn($run, 'no_source_pages', 'Нет активных карточек со страницей-источником на '.$host.'.');

            return;
        }

        // Cards saved with or without «www.» are fetched on the source's own host (redirects are not followed).
        $urls = $products->mapWithKeys(fn (Product $product): array => [
            $product->id => preg_replace('#^https://(www\.)?'.preg_quote($bareHost, '#').'#', 'https://'.$host, (string) $product->content_source_url),
        ]);
        $allowed = array_flip($this->robots->filterAllowed($source, $run, $urls->values()->unique()->all()));

        foreach ($products as $product) {
            $url = $urls[$product->id];
            if (! isset($allowed[$url])) {
                continue;
            }
            usleep(max(0, (int) data_get($source->collection_settings, 'delay_ms', 800)) * 1000);
            $response = $this->http->get($run, $url, html: true);
            if ($response === null) {
                if ($this->budgetSpent($run, $source)) {
                    return;
                }

                continue;
            }

            $html = $response->body();
            $price = $this->pagePrice($html);
            if ($price === null) {
                $this->manager->skip($run, 'price_not_found', 'На странице '.$url.' не найдена цена.');

                continue;
            }
            if ($this->previousVerdict($source, $product, $url) === 'rejected') {
                $this->manager->skip($run, 'rejected_match', 'Страница '.$url.' ранее отклонена менеджером для карточки #'.$product->id.'.');

                continue;
            }

            $this->manager->recordFetched($run, $product, [
                'url' => $url,
                'external_name' => $this->pageName($html),
                'observed_price' => $price,
                'currency' => $source->currency ?: 'BYN',
                'exchange_rate_to_byn' => 1,
                'region' => $source->region,
                'availability_status' => preg_match('/itemprop=["\']availability["\'][^>]*content=["\']([^"\']+)/i', $html, $m)
                    ? $this->availabilityFrom($m[1])
                    : 'unknown',
                'match_method' => 'source_url',
                'match_confidence' => 1,
                // The card was built from this page: same model by construction.
                'is_confirmed' => true,
                'is_comparable' => true,
                'validation_flags' => ['matched_by_content_source'],
                'observed_at' => now(),
            ]);
        }
    }

    private function pagePrice(string $html): ?float
    {
        foreach ([
            '/itemprop=["\']price["\'][^>]*content=["\']([0-9.,\s]+)["\']/i',
            '/<meta[^>]+property=["\']product:price:amount["\'][^>]+content=["\']([0-9.,]+)["\']/i',
        ] as $pattern) {
            if (preg_match($pattern, $html, $match) && ($price = $this->parsePrice($match[1]))) {
                return $price;
            }
        }

        return null;
    }

    private function pageName(string $html): ?string
    {
        return preg_match('/<h1[^>]*>(.*?)<\/h1>/isu', $html, $match)
            ? mb_substr(trim(html_entity_decode(strip_tags($match[1]))), 0, 250)
            : null;
    }

    private function budgetSpent(MarketPriceCollectionRun $run, MarketPriceSource $source): bool
    {
        $fresh = MarketPriceCollectionRun::query()->find($run->id);

        return ! $fresh || $fresh->status !== 'running' || $fresh->requested_count >= $source->max_requests_per_run;
    }
}
