<?php

namespace Tests\Feature;

use App\Filament\Resources\CompetitorPrices\Pages\ListCompetitorPrices;
use App\Models\Brand;
use App\Models\Category;
use App\Models\MarketPriceObservation;
use App\Models\MarketPriceSource;
use App\Models\Product;
use App\Models\User;
use App\Services\Market\CompetitorPriceComparison;
use App\Services\Market\CompetitorProductMatcher;
use App\Services\Market\MarketPriceCollector;
use App\Services\Market\MarketPublicHostGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class CompetitorPriceComparisonTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ai.api_key' => '', 'services.ai.api_url' => '']);
        $this->mock(MarketPublicHostGuard::class)->shouldReceive('allows')->andReturnTrue();
        $this->category = Category::query()->create(['slug' => 'kaminnye-topki', 'name' => 'Каминные топки', 'is_active' => true]);
        $this->brand = Brand::query()->create(['name' => 'ЭкоКамин', 'slug' => 'ekokamin', 'is_active' => true]);
    }

    public function test_matcher_needs_the_same_model_numbers_and_one_clear_winner(): void
    {
        $lb = $this->product('Каминная топка ЭкоКамин Альфа 700 LB, 2 стекла, левая, шамот', 4300);
        $rb = $this->product('Каминная топка ЭкоКамин Альфа 700 RB, 2 стекла, правая, шамот', 4300);
        $this->product('Каминная топка ЭкоКамин Альфа 1000 B', 5100);
        $matcher = new CompetitorProductMatcher(0);

        $match = $matcher->match('Каминная топка Экокамин Альфа 700 LB два стекла левая черный шамот', Product::all(), 'ЭкоКамин');
        $this->assertSame($lb->id, $match['product']->id);
        $this->assertSame('name_model', $match['method']);
        $this->assertSame($rb->id, $matcher->match('Экокамин Альфа 700 RB правая', Product::all(), 'ЭкоКамин')['product']->id);
        $this->assertNull($matcher->match('Экокамин Альфа 800', Product::all(), 'ЭкоКамин'), 'Different model number never matches.');
        $this->assertSame(
            $matcher->tokens('Топка Дельта 1200х800х450 PB')['numbers'],
            $matcher->tokens('Топка Дельта 1200 x 800*450 PB')['numbers'],
        );
        $this->assertNull($matcher->match('Экокамин Альфа 700', Product::all(), 'ЭкоКамин'), 'Two equally close cards without AI stay unmatched.');
    }

    public function test_hot_by_brand_pages_are_collected_within_robots_and_matched_to_our_cards(): void
    {
        $lb = $this->product('Каминная топка ЭкоКамин Альфа 700 LB, 2 стекла, левая, шамот', 4400);
        $rb = $this->product('Каминная топка ЭкоКамин Альфа 700 RB, 2 стекла, правая, шамот', 4400);
        $source = $this->source('hot-by', 'https://hot.by', 'brand_pages_v1', ['brands_path' => '/brands/', 'delay_ms' => 0]);
        Http::fake([
            'https://hot.by/robots.txt' => Http::response("User-agent: *\nDisallow: /*route=product/search\nDisallow: /admin\n"),
            'https://hot.by/brands/' => Http::response('<a href="https://hot.by/ekokamin-group/">Экокамин</a><a href="https://hot.by/baxi/">BAXI</a><a href="https://hot.by/kaminnye-topki/">Каминные топки</a>'),
            'https://hot.by/ekokamin-group/?page=2' => Http::response('<html><body></body></html>'),
            'https://hot.by/ekokamin-group/' => Http::response(file_get_contents(base_path('tests/Fixtures/hot_by_brand_page.html'))),
        ]);

        $run = app(MarketPriceCollector::class)->collect($source, 'manual');

        $this->assertSame(2, $run->recorded_count, json_encode($run->events, JSON_UNESCAPED_UNICODE));
        $observation = MarketPriceObservation::query()->where('product_id', $lb->id)->sole();
        $this->assertSame('4233.00', (string) $observation->price_byn);
        $this->assertSame('in_stock', $observation->availability_status);
        $this->assertSame('name_model', $observation->match_method);
        $this->assertFalse($observation->is_confirmed);
        $this->assertStringContainsString('alfa-700-lb', $observation->url);
        $this->assertTrue(MarketPriceObservation::query()->where('product_id', $rb->id)->exists());
        $this->assertSame(1, $source->fresh()->collection_settings['shared_brands']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'route=product/search'));
    }

    public function test_teplodvor_price_comes_from_the_page_our_card_was_built_from(): void
    {
        $product = $this->product('Муфта Profactor PF TF 57', 60, ['content_source_url' => 'https://teplodvor.by/shop/tryby/mufta-profactor-2-pf-tf-57/']);
        $this->product('Без источника', 10);
        $source = $this->source('teplodvor-by', 'https://www.teplodvor.by', 'content_source_url_v1', ['delay_ms' => 0]);
        Http::fake([
            'https://www.teplodvor.by/robots.txt' => Http::response("User-agent: *\nDisallow: /search/\n"),
            'https://www.teplodvor.by/shop/tryby/mufta-profactor-2-pf-tf-57/' => Http::response(
                '<h1 itemprop="name">Муфта Profactor 2 PF TF 57</h1><meta itemprop="price" content="54.43"><link itemprop="availability" content="InStock">'
            ),
        ]);

        $run = app(MarketPriceCollector::class)->collect($source, 'manual');

        $this->assertSame(1, $run->recorded_count, json_encode($run->events, JSON_UNESCAPED_UNICODE));
        $observation = MarketPriceObservation::query()->where('product_id', $product->id)->sole();
        $this->assertSame('54.43', (string) $observation->price_byn);
        $this->assertTrue($observation->is_confirmed);
        $this->assertSame('source_url', $observation->match_method);
        $this->assertSame('in_stock', $observation->availability_status);
    }

    public function test_report_shows_where_we_are_dearer_suggests_a_price_and_remembers_the_managers_verdict(): void
    {
        $source = $this->source('hot-by', 'https://hot.by', 'brand_pages_v1');
        $dearer = $this->product('Топка Альфа 700 LB', 2000);
        $cheaper = $this->product('Топка Альфа 1000', 900);
        $same = $this->product('Топка Дельта 1200', 1000);
        $this->observe($source, $dearer, 1800);
        $this->observe($source, $cheaper, 1000);
        $rejected = $this->observe($source, $same, 1005);
        $comparison = app(CompetitorPriceComparison::class);

        $this->assertSame(['dearer' => 1, 'cheaper' => 1, 'same' => 1, 'total' => 3, 'unconfirmed' => 3], $comparison->digest());
        $analysis = $comparison->analyse(MarketPriceObservation::query()->where('product_id', $dearer->id)->sole());
        $this->assertSame('dearer', $analysis['status']);
        $this->assertSame(11.1, $analysis['diff_percent']);
        $this->assertSame(1782.0, $analysis['suggested_price']);
        $this->assertSame(990.0, $comparison->analyse(MarketPriceObservation::query()->where('product_id', $cheaper->id)->sole())['suggested_price']);

        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        Livewire::test(ListCompetitorPrices::class)
            ->assertOk()
            ->assertCanSeeTableRecords(MarketPriceObservation::query()->where('product_id', $dearer->id)->get())
            ->assertCanNotSeeTableRecords(MarketPriceObservation::query()->where('product_id', $cheaper->id)->get())
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords(MarketPriceObservation::query()->where('product_id', $dearer->id)->get())
            ->callTableAction('reject', $rejected);

        $this->assertSame(['rejected_match'], $rejected->fresh()->validation_flags);
        $this->assertSame(2, $comparison->digest()['total'], 'A rejected pair disappears from the report.');
    }

    public function test_row_status_uses_the_same_one_percent_boundary_as_the_tabs(): void
    {
        $source = $this->source('hot-by', 'https://hot.by', 'brand_pages_v1');
        $product = $this->product('Ferroli LEB 12.0', 2890);
        $observation = $this->observe($source, $product, 2860); // +1.05%: rounds to «1,0%», but is above the 1% line
        $comparison = app(CompetitorPriceComparison::class);

        $this->assertSame(1, $comparison->whereStatus($comparison->latestQuery(), 'dearer')->count());
        $analysis = $comparison->analyse($observation);
        $this->assertSame('dearer', $analysis['status']);
        $this->assertSame(2831.0, $analysis['suggested_price']);
    }

    public function test_morning_digest_notifies_managers_without_changing_prices(): void
    {
        $source = $this->source('hot-by', 'https://hot.by', 'brand_pages_v1');
        $product = $this->product('Топка Альфа 700 LB', 2000);
        $this->observe($source, $product, 1800);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);

        $this->artisan('market:competitor-digest')->expectsOutputToContain('metric.competitor_digest dearer=1')->assertSuccessful();

        $this->assertSame('2000.00', (string) $product->fresh()->price);
        $this->assertStringContainsString('мы дороже в 1 товаре', (string) $manager->notifications()->sole()->data['title']);
    }

    private function product(string $name, float $price, array $extra = []): Product
    {
        return Product::query()->create([
            'category_id' => $this->category->id, 'brand_id' => $this->brand->id, 'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(4), 'sku' => 'T-'.Str::random(8),
            'price' => $price, 'currency' => 'BYN', 'is_active' => true, 'is_archived' => false, ...$extra,
        ]);
    }

    private function source(string $code, string $base, string $adapter, array $settings = []): MarketPriceSource
    {
        return MarketPriceSource::query()->updateOrCreate(['code' => $code], [
            'name' => $code, 'kind' => 'competitor', 'collection_method' => 'scrape',
            'adapter_key' => $adapter, 'collection_settings' => $settings, 'base_url' => $base, 'currency' => 'BYN',
            'region' => 'Беларусь', 'freshness_hours' => 72, 'collection_interval_minutes' => 60,
            'max_requests_per_run' => 20, 'max_requests_per_day' => 100, 'respect_robots_txt' => true,
            'collection_authorized' => true, 'minimum_match_confidence' => 0.7, 'is_active' => true,
        ]);
    }

    private function observe(MarketPriceSource $source, Product $product, float $price): MarketPriceObservation
    {
        $url = 'https://hot.by/item-'.$product->id.'/';

        return MarketPriceObservation::query()->create([
            'product_id' => $product->id, 'market_price_source_id' => $source->id,
            'fingerprint' => hash('sha256', $url.$price), 'url' => $url, 'url_hash' => hash('sha256', $url),
            'external_name' => $product->name, 'observed_price' => $price, 'currency' => 'BYN', 'exchange_rate_to_byn' => 1,
            'price_byn' => $price, 'availability_status' => 'in_stock', 'match_method' => 'name_model',
            'match_confidence' => 0.9, 'is_confirmed' => false, 'is_comparable' => false,
            'validation_flags' => ['requires_human_confirmation'], 'observed_at' => now(),
        ]);
    }
}
