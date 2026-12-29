<?php

namespace Tests\Feature;

use App\Filament\Pages\OzonLink;
use App\Models\Category;
use App\Models\OneCItem;
use App\Models\OzonIndexChange;
use App\Models\OzonListing;
use App\Models\Product;
use App\Models\User;
use App\Services\Marketplaces\Ozon\OzonIndexWatch;
use App\Services\Marketplaces\Ozon\OzonMargin;
use App\Services\Marketplaces\Ozon\OzonPriceIndex;
use App\Services\TelegramApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class OzonPriceIndexTest extends TestCase
{
    use RefreshDatabase;

    private const FEES = ['percent' => 51.0, 'acquiring_percent' => 1.0, 'handling' => 2.02, 'volume_l' => 5.0, 'rub_rate' => 0.0367];

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = (string) tempnam(sys_get_temp_dir(), 'ozon');
        file_put_contents($this->file, json_encode(['K-1' => ['slug' => 'truba', 'stock_limit' => 5]]));
        config()->set('services.ozon', ['base_url' => 'https://ozon.test', 'client_id' => '1', 'api_key' => 'k', 'warehouse_id' => '77', 'stock_max_age_hours' => 18, 'catalog' => $this->file]);
        config()->set('services.telegram.bot_token', 't');
        config()->set('services.telegram.orders_chat_id', '5');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_both_spellings_of_the_colour_are_read_and_a_missing_answer_is_not_a_colour(): void
    {
        foreach (['COLOR_INDEX_RED' => 'red', 'YELLOW' => 'yellow', 'COLOR_INDEX_GREEN' => 'green', 'SUPER' => 'super', 'COLOR_INDEX_WITHOUT_INDEX' => 'none',
            'PRICE_INDEX_NON_PROFIT' => 'red', 'AVG_PROFIT' => 'yellow', 'PROFIT' => 'green'] as $name => $color) {
            $this->assertSame($color, OzonPriceIndex::parse(['price_indexes' => ['color_index' => $name]])['color'] ?? null, $name);
        }
        $this->assertNull(OzonPriceIndex::parse([]));
        $this->assertNull(OzonPriceIndex::parse(['price_indexes' => ['color_index' => 'BLUE']]));
        $index = OzonPriceIndex::parse(['price_indexes' => ['price_index' => 'RED', 'ozon_index_data' => ['minimal_price' => '0'],
            'external_index_data' => ['minimal_price' => '57.44', 'minimal_price_currency' => 'BYN', 'price_index_value' => 1.43]]]);
        $this->assertSame(['external' => ['price' => 57.44, 'currency' => 'BYN', 'index' => 1.43]], $index['sources']);
    }

    public function test_the_floor_is_the_lowest_whole_price_with_18_percent_from_the_cost(): void
    {
        $margin = app(OzonMargin::class);
        foreach ([1.0, 3.5, 20.0, 60.0, 190.0] as $cost) {
            $floor = $margin->floor(self::FEES, $cost);
            $profit = fn (int $price): float => $margin->quote(self::FEES, $price, $cost)['regions']['Москва']['profit'];
            $this->assertGreaterThanOrEqual(round($cost * 0.18, 2) - 0.01, $profit($floor), (string) $cost);
            $this->assertLessThan($cost * 0.18, $profit($floor - 1), (string) $cost);
        }
        $this->assertNull($margin->floor(self::FEES, null));
        $this->assertNull($margin->floor(null, 20.0));
    }

    public function test_the_advice_never_goes_below_the_floor_and_keeps_our_brands(): void
    {
        $floor = app(OzonMargin::class)->floor(self::FEES, 20.0);
        $advice = fn (float $rival, bool $keep = false, string $color = 'red', ?float $cost = 20.0, string $currency = 'BYN'): ?array => app(OzonPriceIndex::class)
            ->advice(new OzonListing(['price' => 100, 'currency' => 'BYN', 'fees' => self::FEES, 'price_index' => $this->index($color, $rival, $currency)]), $cost, $keep);

        $this->assertSame(['action' => 'lower', 'text' => 'Можно снизить до '.($floor + 3).' BYN'], $advice($floor + 3.9));
        $this->assertSame(['action' => 'stay', 'text' => 'Не снижать: наш минимум '.$floor.' BYN'], $advice($floor - 0.5));
        $this->assertSame('check', $advice(19.0)['action']);
        $this->assertSame('best', $advice(100)['action']);
        $this->assertSame('keep', $advice($floor + 3, keep: true)['action']);
        $this->assertSame('unknown', $advice($floor + 3, cost: null)['action']);
        $this->assertSame('unknown', $advice($floor + 3, currency: 'KZT')['action']);
        $this->assertSame('best', $advice(3000, currency: 'RUB')['action']);
        $this->assertNull($advice(50, color: 'green'));
    }

    public function test_the_pull_saves_the_index_barcodes_and_rating_and_the_page_shows_them(): void
    {
        $this->item(20);
        $listing = OzonListing::query()->create(['offer_id' => 'K-1', 'name' => 'Труба', 'sku' => 681, 'price' => 100, 'currency' => 'BYN', 'fees' => self::FEES]);
        $answer = ['offer_id' => 'K-1', 'sku' => 681, 'name' => 'Труба', 'price' => '100', 'currency_code' => 'BYN'];
        $full = $answer + ['barcodes' => [], 'price_indexes' => ['color_index' => 'COLOR_INDEX_RED', 'external_index_data' => ['minimal_price' => '90.5', 'minimal_price_currency' => 'BYN', 'price_index_value' => 1.1]]];
        Http::fake([
            '*/v3/product/info/list' => Http::sequence()->push(['items' => [$full]])->push(['items' => [$answer]]),
            '*/v1/product/rating-by-sku' => Http::response(['products' => [['sku' => 681, 'rating' => 62.5]]]),
            '*/v4/posting/fbs/list' => Http::response(['postings' => [], 'has_next' => false]),
            '*/v4/product/info/attributes' => Http::response(['result' => []]),
            '*/v5/product/info/prices' => Http::response(['items' => []]),
        ]);

        $this->artisan('ozon:pull')->expectsOutput('metric.ozon_pull.index_red=1')->expectsOutput('metric.ozon_pull.barcode_missing=1')->assertSuccessful();
        // an answer without the fields does not wipe what is known
        $this->artisan('ozon:pull')->expectsOutput('metric.ozon_pull.index_red=1')->assertSuccessful();
        $listing->refresh();
        $this->assertSame([[], 62.5], [$listing->barcodes, $listing->content_rating]);
        $this->assertSame(1, OzonIndexChange::query()->count());

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        Livewire::test(OzonLink::class)->assertSee('Невыгодный')->assertSee('Можно снизить до 90 BYN')->assertSee('Невыгодные · 1')->assertSee('Можно снизить · 1')
            ->assertSee('Без штрихкода · 1')->assertSee('62.5 из 100')->assertSeeHtml('data-red="1"')
            ->mountAction('changePrice', ['offer' => 'K-1'])->assertMountedActionModalSee('Минимум для прибыли 18 % от закупки');
        $listing->update(['barcodes' => ['4810000000001']]);
        Livewire::test(OzonLink::class)->assertSee('Без штрихкода · 0')->assertSee('4810000000001');
    }

    public function test_telegram_hears_once_a_day_only_about_what_became_worse(): void
    {
        $texts = [];
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->andReturnUsing(function ($chat, string $text) use (&$texts): array {
            $texts[] = $text;

            return ['ok' => count($texts) > 1];
        });
        $listing = OzonListing::query()->create(['offer_id' => 'K-1', 'name' => 'Труба <1>', 'price' => 100, 'price_index' => $this->index('yellow', 95)]);
        $watch = app(OzonIndexWatch::class);
        $step = function (string $time, ?array $index = null) use ($listing, $watch): int {
            $this->travelTo(Carbon::parse($time, 'Europe/Minsk'));
            $index && $listing->update(['price_index' => $index]);
            $watch->record(collect([$listing->refresh()]));

            return $watch->digest();
        };

        $this->assertSame(0, $step('2026-12-30 12:00'));   // the first look is only a starting point
        $this->assertSame(0, $step('2026-12-30 13:00', $this->index('red', 80)));
        $this->assertSame(0, $step('2026-12-31 09:50'));
        $this->assertSame([], $texts);
        $this->assertSame(0, $step('2026-12-31 10:00'));   // Telegram did not take it
        $this->assertSame(1, $step('2026-12-31 10:10'));
        $this->assertSame(0, $step('2026-12-31 10:20', $this->index('red', 70)));
        $this->assertCount(2, $texts);
        $this->assertStringContainsString('Труба &lt;1&gt;: стал невыгодным, конкурент снизил цену 95.00 → 80.00, у нас 100.00 BYN', $texts[1]);
        $this->assertSame(1, $step('2027-01-01 10:00'));
        $this->assertSame(0, $step('2027-01-02 10:00', $this->index('green', 120)));   // better is no news
        $this->assertCount(3, $texts);
        $this->assertSame(4, OzonIndexChange::query()->count());
    }

    /** @return array<string, mixed> */
    private function index(string $color, float $rival, string $currency = 'BYN'): array
    {
        return ['color' => $color, 'sources' => ['external' => ['price' => $rival, 'currency' => $currency, 'index' => 1.2]]];
    }

    private function item(float $cost): void
    {
        $category = Category::query()->forceCreate(['name' => 'Трубы', 'slug' => 'truby', 'is_active' => true]);
        $product = Product::query()->forceCreate(['category_id' => $category->id, 'name' => 'Труба', 'slug' => 'truba', 'price' => 90, 'is_active' => true]);
        OneCItem::query()->forceCreate(['ref_key' => (string) Str::uuid(), 'description' => 'Труба', 'product_id' => $product->id, 'stock_synced_at' => now(), 'stock_on_hand' => 5, 'cost_gross' => $cost, 'cost_date' => '2026-05-26']);
    }
}
