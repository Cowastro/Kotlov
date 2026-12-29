<?php

namespace Tests\Feature;

use App\Filament\Pages\OzonLink;
use App\Models\Category;
use App\Models\OneCItem;
use App\Models\OzonListing;
use App\Models\OzonPosting;
use App\Models\Product;
use App\Models\User;
use App\Services\Marketplaces\Ozon\OzonCatalog;
use App\Services\Marketplaces\Ozon\OzonClient;
use App\Services\Marketplaces\Ozon\OzonMargin;
use App\Services\Marketplaces\Ozon\OzonPull;
use App\Services\TelegramApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class OzonSellerApiTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = (string) tempnam(sys_get_temp_dir(), 'ozon');
        config()->set('services.ozon', ['base_url' => 'https://ozon.test', 'client_id' => '1', 'api_key' => 'k', 'warehouse_id' => '77', 'stock_sync_enabled' => true,
            'stock_max_age_hours' => 18, 'catalog' => $this->file]);
        Http::preventStrayRequests();
        Sleep::fake();
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_the_shipped_list_is_readable(): void
    {
        config()->set('services.ozon.catalog', database_path('data/ozon_products.json'));

        foreach (app(OzonCatalog::class)->all() as $offerId => $entry) {
            $this->assertNotEmpty($entry['slug'], $offerId);
            $this->assertGreaterThanOrEqual(0, $entry['stock_limit'], $offerId);
            foreach ([...($entry['card']['images'] ?? []), ...($entry['content']['images'] ?? [])] as $image) {
                $this->assertFileExists(public_path(str_replace('https://kotlov.by/', '', $image)));
            }
        }
    }

    public function test_a_card_is_checked_and_sent_without_paid_services(): void
    {
        $this->catalog(['card' => $this->card()]);
        $this->fakeOzon();

        $this->artisan('ozon:export-products')->expectsOutput('audit.ozon_export.item=K-1:ready')->assertSuccessful();
        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), '/v3/product/import'));

        $this->artisan('ozon:export-products --apply')->assertFailed();
        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), '/v3/product/import'));

        $this->artisan('ozon:export-products --offer=K-1 --apply')->expectsOutput('audit.ozon_export.sent=K-1:imported')->assertSuccessful();
        Http::assertSent(function (Request $r): bool {
            if (! str_ends_with($r->url(), '/v3/product/import')) {
                return false;
            }
            $item = $r['items'][0];
            $this->assertSame(['1', 'k'], [$r->header('Client-Id')[0], $r->header('Api-Key')[0]]);
            $this->assertSame([10, 20, '90.00', 'BYN', '0.2'], [$item['description_category_id'], $item['type_id'], $item['price'], $item['currency_code'], $item['vat']]);
            $this->assertSame([['operation' => 'DISABLE', 'type' => 'REVIEWS_PROMO']], $item['promotions']);
            $this->assertSame(['dictionary_value_id' => 5, 'value' => 'Зелёный'], $item['attributes'][0]['values'][0]);
            $this->assertSame(['value' => '750'], $item['attributes'][1]['values'][0]);

            return true;
        });
    }

    public function test_a_card_with_gaps_is_never_sent(): void
    {
        $card = $this->card();
        $card['attributes'] = ['Цвет товара' => ['Синий'], 'Нет такой' => 'x'];
        $this->catalog(['card' => $card]);
        $this->fakeOzon();

        $this->artisan('ozon:export-products --offer=K-1 --apply')
            ->expectsOutputToContain('в списке Ozon нет «Синий»')
            ->expectsOutputToContain('«Нет такой»: найдено 0')
            ->expectsOutputToContain('нет обязательной характеристики «Диаметр, мм»')
            ->assertFailed();
        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), '/v3/product/import'));
    }

    public function test_optional_characteristics_never_stop_a_card_and_the_exact_spelling_wins(): void
    {
        $card = $this->card();
        $card['attributes']['Цвет товара'] = 'Элехант';
        $card['optional'] = ['Нет такой' => 'x'];
        $this->catalog(['card' => $card]);
        Http::fake(['*/v1/description-category/attribute/values/search' => Http::response(['result' => [['id' => 6, 'value' => 'ЭЛЕХАНТ'], ['id' => 7, 'value' => 'Элехант']]])]);
        $this->fakeOzon();

        $this->artisan('ozon:export-products --offer=K-1 --apply')
            ->expectsOutput('audit.ozon_export.note=K-1:xarakteristika-net-takoi-naideno-0')
            ->expectsOutput('audit.ozon_export.sent=K-1:imported')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/v3/product/import')
            && $r['items'][0]['attributes'][0]['values'][0] === ['dictionary_value_id' => 7, 'value' => 'Элехант']);
    }

    public function test_a_listed_good_with_zero_limit_is_not_put_on_sale(): void
    {
        $this->warehouseItem(['stock_on_hand' => 5, 'stock_reserved' => 0]);
        $this->catalog(['stock_limit' => 0]);
        $this->fakeOzon();

        $this->artisan('ozon:sync-stock --apply')->expectsOutput('metric.ozon_stock.changes=0')->assertSuccessful();
        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), '/v2/products/stocks'));
    }

    public function test_free_1c_stock_minus_ozon_reserve_is_sent_up_to_the_limit(): void
    {
        $item = $this->warehouseItem(['stock_on_hand' => 5, 'stock_reserved' => 1]);
        $this->catalog(['stock_limit' => 10]);
        $this->fakeOzon(['present' => 3, 'reserved' => 1]);

        $this->artisan('ozon:sync-stock')->expectsOutput('audit.ozon_stock.item=K-1:2:3:ok')->assertSuccessful();
        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), '/v2/products/stocks'));

        $this->artisan('ozon:sync-stock --apply')->expectsOutput('metric.ozon_stock.sent=1')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/v2/products/stocks')
            && $r['stocks'] === [['offer_id' => 'K-1', 'stock' => 3, 'warehouse_id' => 77]]);

        $this->catalog(['stock_limit' => 2]);
        $this->artisan('ozon:sync-stock --apply')->expectsOutput('audit.ozon_stock.item=K-1:2:2:limited')
            ->expectsOutput('metric.ozon_stock.changes=0')->assertSuccessful();

        // The agent has been off for too long: nothing is promised.
        $item->update(['stock_synced_at' => now()->subHours(19)]);
        $this->artisan('ozon:sync-stock --apply')->expectsOutput('audit.ozon_stock.item=K-1:2:0:stale')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/v2/products/stocks') && $r['stocks'][0]['stock'] === 0);
    }

    public function test_switched_off_stock_is_not_sent_but_can_be_zeroed(): void
    {
        config()->set('services.ozon.stock_sync_enabled', false);
        $this->warehouseItem(['stock_on_hand' => 5]);
        $this->catalog(['stock_limit' => 2]);
        $this->fakeOzon(['present' => 2, 'reserved' => 0]);

        $this->artisan('ozon:sync-stock --apply')->expectsOutputToContain('выключена')->assertFailed();
        Http::assertNothingSent();

        $this->artisan('ozon:sync-stock --zero --apply')->expectsOutput('audit.ozon_stock.item=K-1:2:0:switched_off')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/v2/products/stocks')
            && $r['stocks'] === [['offer_id' => 'K-1', 'stock' => 0, 'warehouse_id' => 77]]);
    }

    public function test_stock_is_not_sent_without_a_warehouse_or_when_reserves_are_unknown(): void
    {
        $this->warehouseItem(['stock_on_hand' => 5]);
        $this->catalog(['stock_limit' => 10]);
        Http::fake(['*' => Http::response(['message' => 'нет доступа'], 403)]);
        $this->artisan('ozon:sync-stock --apply')->expectsOutputToContain('ответ 403 — нет доступа')->assertFailed();
        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), '/v2/products/stocks'));

        config()->set('services.ozon.warehouse_id', '');
        $this->artisan('ozon:sync-stock --apply')->expectsOutputToContain('OZON_WAREHOUSE_ID')->assertFailed();
    }

    public function test_probe_only_reads(): void
    {
        Http::fake([
            '*/v1/seller/info' => Http::response(['company' => ['currency' => 'BYN']]),
            '*/v1/roles' => Http::response(['expires_at' => '2027-06-28T00:00:00Z', 'roles' => []]),
            '*/v4/product/info/limit' => Http::response(['daily_create' => ['limit' => 10, 'usage' => 1]]),
            '*/v2/warehouse/list' => Http::response(['warehouses' => []]),
        ]);
        $this->artisan('ozon:probe')->expectsOutput('audit.ozon_probe.currency=byn')->expectsOutput('audit.ozon_probe.key_expires=2027-06-28')
            ->expectsOutput('metric.ozon_probe.create_left=9')->expectsOutput('metric.ozon_probe.warehouses=0')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/v1/seller/info') && $r->body() === '{}');

        config()->set('services.ozon.api_key', '');
        $this->artisan('ozon:probe')->expectsOutput('metric.ozon_probe.configured=0')->assertFailed();
    }

    public function test_candidates_show_no_cost(): void
    {
        $item = $this->warehouseItem(['stock_on_hand' => 5, 'cost_gross' => 50]);
        $this->artisan('ozon:candidates')->expectsOutput('audit.ozon_candidates.item='.$item->product_id.':none:liuk:5:90:a:0')
            ->expectsOutput('metric.ozon_candidates.items=1')->assertSuccessful();
    }

    public function test_goods_and_orders_are_read_and_shown_and_an_order_is_announced_once(): void
    {
        config()->set('services.ozon.stock_sync_enabled', false);
        $this->warehouseItem(['stock_on_hand' => 5]);
        $this->catalog(['stock_limit' => 2]);
        config()->set('services.telegram.bot_token', 't');
        config()->set('services.telegram.orders_chat_id', '5');
        $posting = ['posting_number' => '100-1', 'status' => 'awaiting_packaging', 'in_process_at' => '2026-12-28T08:00:00Z', 'shipment_date' => '2026-12-30T09:00:00Z',
            'addressee' => ['name' => 'Иван Тестовый'],
            'products' => [['offer_id' => 'K-1', 'name' => 'Люк <1>', 'quantity' => 1, 'price' => ['amount' => '90.00', 'currency' => 'BYN']]]];
        $second = ['posting_number' => '100-2', 'status' => 'delivered'] + $posting;
        Http::fake([
            '*/v3/product/info/list' => Http::response(['items' => [['offer_id' => 'K-1', 'sku' => 681, 'name' => 'Люк', 'price' => '91.00', 'currency_code' => 'BYN',
                'statuses' => ['status_name' => 'Готов к продаже'], 'stocks' => ['stocks' => [['present' => 3, 'reserved' => 1]]],
                'errors' => [['code' => 'x', 'texts' => ['message' => 'Мало фото']]]]]]),
            ...$this->fees(price: '91.00'),
            '*/v1/product/rating-by-sku' => Http::response(['products' => [['sku' => 681, 'rating' => 62.5]]]),
            '*/v4/posting/fbs/list' => fn (Request $r) => Http::response($r['cursor'] === ''
                ? ['postings' => [$posting], 'has_next' => true, 'cursor' => 'n'] : ['postings' => [$second], 'has_next' => false, 'cursor' => '']),
        ]);
        $telegram = $this->mock(TelegramApi::class);
        $telegram->shouldReceive('sendMessage')->twice()
            ->withArgs(fn ($chat, string $text): bool => str_contains($text, '100-1') && str_contains($text, 'Люк &lt;1&gt;') && str_contains($text, '30.12.2026 12:00'))
            ->andReturn(['ok' => false], ['ok' => true]);

        $this->artisan('ozon:pull')->expectsOutput('metric.ozon_pull.postings=2')->expectsOutput('metric.ozon_pull.notified=0')->assertSuccessful();
        $this->artisan('ozon:pull')->expectsOutput('metric.ozon_pull.notified=1')->assertSuccessful();
        $this->artisan('ozon:pull')->expectsOutput('metric.ozon_pull.notified=0')->assertSuccessful();

        $this->assertSame(2, OzonPosting::query()->count());
        $this->assertStringNotContainsString('Иван', OzonPosting::query()->get()->toJson(JSON_UNESCAPED_UNICODE));
        Http::assertNotSent(fn (Request $r): bool => ! preg_match('#/v3/product/info/list$|/v4/product/info/attributes$|/v5/product/info/prices$|/v1/product/rating-by-sku$|/v4/posting/fbs/list$|nbrb#', $r->url()));

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        Livewire::test(OzonLink::class)->assertSee('Готов к продаже')->assertSee('91.00 BYN')->assertSee('90.00 BYN')->assertSee('Мало фото')->assertSee('/liuki/liuk')
            ->assertSee('ограничено лимитом 2 шт.')->assertSee('100-1')->assertSee('Нужно собрать')->assertSee('30.12.2026 12:00')->assertSee('Остатки в Ozon не отправляются');
    }

    public function test_pictures_and_rich_text_are_sent_and_a_lost_characteristic_is_noticed(): void
    {
        $image = 'https://kotlov.by/img/ozon/a.jpg';
        $this->catalog(['content' => ['images' => [$image, $image.'?2'], 'rich' => [['title' => 'Люк', 'lines' => ['Не ржавеет.']]]]]);
        $kept = [['id' => 100, 'values' => [['value' => 'Зелёный'], ['value' => 'Серый']]]];
        $swapped = [['id' => 100, 'values' => [['value' => 'Серый'], ['value' => 'Зелёный']]]];
        Http::fake([
            $image.'*' => Http::response('x', 200, ['Content-Type' => 'image/jpeg']),
            '*/v3/product/info/list' => Http::response(['items' => [['offer_id' => 'K-1', 'id' => 7, 'sku' => 681, 'price' => '90.00', 'description_category_id' => 10, 'type_id' => 20]]]),
            '*/v1/description-category/attribute' => Http::response(['result' => [['id' => 11, 'name' => 'Rich-контент JSON']]]),
            '*/v4/product/info/attributes' => Http::sequence()->push(['result' => [['offer_id' => 'K-1', 'attributes' => $kept]]])
                ->push(['result' => [['offer_id' => 'K-1', 'attributes' => $kept]]])
                ->push(['result' => [['offer_id' => 'K-1', 'attributes' => $swapped]]]),
            '*/v1/product/attributes/update' => Http::response(['task_id' => 5]),
            '*/v1/product/import/info' => Http::response(['result' => ['items' => [['offer_id' => 'K-1', 'status' => 'imported', 'errors' => []]]]]),
            '*/v2/product/pictures/import' => Http::response(['task_id' => 6]),
            '*/v1/product/rating-by-sku' => Http::response(['products' => [['sku' => 681, 'rating' => 82.0]]]),
        ]);
        $sent = fn (string $path) => fn (Request $r): bool => str_ends_with($r->url(), $path);

        $this->artisan('ozon:update-content --offer=K-1')->expectsOutput('audit.ozon_content.item=K-1:ready')->assertSuccessful();
        Http::assertNotSent($sent('/v1/product/attributes/update'));
        Http::assertNotSent($sent('/v2/product/pictures/import'));

        $this->artisan('ozon:update-content --offer=K-1 --apply')->expectsOutput('audit.ozon_content.item=K-1:sent')
            ->expectsOutput('metric.ozon_content.rating=82')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => $sent('/v2/product/pictures/import')($r) && $r['items'] === [['offer_id' => 'K-1', 'primary_image' => $image, 'images' => [$image.'?2']]]);
        Http::assertSent(function (Request $r) use ($sent): bool {
            if (! $sent('/v1/product/attributes/update')($r)) {
                return false;
            }
            $this->assertSame(['K-1', [11]], [$r['items'][0]['offer_id'], array_column($r['items'][0]['attributes'], 'id')]);
            $rich = json_decode($r['items'][0]['attributes'][0]['values'][0]['value'], true);
            $this->assertSame(['Не ржавеет.'], $rich['content'][0]['text']['content']);

            return true;
        });

        Http::assertNotSent($sent('/v3/product/import'));
        $reads = 0;
        Http::swap(new HttpFactory);
        Http::fake([
            $image.'*' => Http::response('x', 200, ['Content-Type' => 'image/jpeg']),
            '*/v3/product/info/list' => Http::response(['items' => [['offer_id' => 'K-1', 'id' => 7, 'sku' => 681, 'price' => '90.00', 'description_category_id' => 10, 'type_id' => 20]]]),
            '*/v1/description-category/attribute' => Http::response(['result' => [['id' => 11, 'name' => 'Rich-контент JSON']]]),
            '*/v4/product/info/attributes' => function () use (&$reads, $kept) {
                return Http::response(['result' => [['offer_id' => 'K-1', 'attributes' => $reads++ === 0 ? $kept : []]]]);
            },
            '*/v1/product/attributes/update' => Http::response(['task_id' => 5]),
            '*/v1/product/import/info' => Http::response(['result' => ['items' => [['offer_id' => 'K-1', 'status' => 'imported']]]]),
            '*' => Http::response([]),
        ]);
        $this->artisan('ozon:update-content --offer=K-1 --apply')->expectsOutput('audit.ozon_content.problem=K-1:lost-100')->assertFailed();
        Http::assertNotSent($sent('/v2/product/pictures/import'));
    }

    public function test_price_is_changed_from_the_page_and_a_big_change_needs_a_confirmation(): void
    {
        $this->warehouseItem(['stock_on_hand' => 5]);
        $this->catalog([]);
        OzonListing::query()->create(['offer_id' => 'K-1', 'name' => 'Люк', 'price' => 90, 'currency' => 'BYN']);
        OzonListing::query()->create(['offer_id' => 'OTHER', 'price' => 90, 'currency' => 'BYN']);
        $site = (float) Product::query()->firstOrFail()->price;
        Http::fake(['*/v1/product/import/prices' => Http::sequence()
            ->push(['result' => [['offer_id' => 'K-1', 'updated' => true, 'errors' => []]]])
            ->push(['result' => [['offer_id' => 'K-1', 'updated' => true, 'errors' => []]]])
            ->push(['result' => [['offer_id' => 'K-1', 'updated' => false, 'errors' => [['code' => 'x', 'message' => 'Слишком часто']]]]])]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $page = Livewire::test(OzonLink::class)->assertSee('Изменить цену')->assertSee('На странице:')->assertSeeHtml('data-offer="K-1"');
        $price = fn (string $offer): string => OzonListing::query()->where('offer_id', $offer)->firstOrFail()->price;

        $page->callAction('changePrice', ['price' => '9'], ['offer' => 'K-1'])->assertHasActionErrors(['confirmed']);
        Http::assertNothingSent();

        $page = Livewire::test(OzonLink::class)->callAction('changePrice', ['price' => '95.5'], ['offer' => 'K-1'])->assertHasNoActionErrors();
        $this->assertSame('95.50', $price('K-1'));
        Http::assertSent(fn (Request $r): bool => $r['prices'] === [['offer_id' => 'K-1', 'price' => '95.50', 'currency_code' => 'BYN']]);

        $page->callAction('changePrice', ['price' => '50', 'confirmed' => true], ['offer' => 'K-1'])->assertHasNoActionErrors();
        $this->assertSame('50.00', $price('K-1'));

        $page->callAction('changePrice', ['price' => '51'], ['offer' => 'K-1'])->assertNotified('Цена не изменена');
        $this->assertSame('50.00', $price('K-1'));

        $page->callAction('changePrice', ['price' => '91'], ['offer' => 'OTHER']);
        $this->assertSame('90.00', $price('OTHER'));
        Http::assertSentCount(3);
        $this->assertSame($site, (float) Product::query()->firstOrFail()->price);
    }

    public function test_a_card_still_being_created_has_no_margin_and_no_rating(): void
    {
        Http::fake();
        $fees = ['percent' => 0.0, 'acquiring_percent' => 0.0, 'handling' => 0.0, 'volume_l' => 1.2, 'rub_rate' => 0.0367];

        $this->assertNull(app(OzonMargin::class)->quote($fees, 149, 102));
        $this->assertNotNull(app(OzonMargin::class)->quote(['percent' => 12.5] + $fees, 149, 102));
        $this->assertNull(app(OzonClient::class)->contentRating(0));
        Http::assertNothingSent();
    }

    public function test_margin_is_counted_from_the_1c_cost_and_the_fees_of_ozon(): void
    {
        $item = $this->warehouseItem(['stock_on_hand' => 5, 'cost_gross' => 30, 'cost_date' => '2026-05-26']);
        $this->catalog([]);
        Http::fake(['*/v3/product/info/list' => Http::response(['items' => [['offer_id' => 'K-1', 'price' => '90.00', 'currency_code' => 'BYN']]]),
            ...$this->fees(price: '90.00'), '*/v4/posting/fbs/list' => Http::response(['postings' => [], 'has_next' => false])]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        OzonListing::query()->create(['offer_id' => 'K-1', 'price' => 90, 'currency' => 'BYN']);
        Livewire::test(OzonLink::class)->assertSee('Комиссия ещё не загружена из Ozon.')->assertSee('30.00');

        $this->artisan('ozon:pull')->expectsOutput('metric.ozon_pull.fees=1')->assertSuccessful();
        $fees = OzonListing::query()->firstOrFail()->fees;
        $this->assertEquals(['percent' => 12.5, 'acquiring_percent' => 1, 'handling' => 2.02, 'volume_l' => 35.574, 'rub_rate' => 0.036667], $fees);

        $margin = app(OzonMargin::class);
        $quote = $margin->quote($fees, 90, 30);
        $this->assertSame([11.25, 0.9], [$quote['commission'], $quote['acquiring']]);
        // 248 ₽ to Moscow and 1123 ₽ to the Far East for 35–40 l
        $this->assertSame(['delivery' => 9.09, 'profit' => 36.74, 'percent' => 40.8], $quote['regions']['Москва']);
        $this->assertSame(['delivery' => 41.18, 'profit' => 4.65, 'percent' => 5.2], $quote['regions']['Дальний Восток']);
        $this->assertLessThan(0, $margin->quote($fees, 79, 30)['regions']['Дальний Восток']['profit']);
        // 300 roubles or less go by the cheap column; without a cost only the fees are known
        $this->assertSame(['delivery' => 8.14, 'profit' => null, 'percent' => null], $margin->quote($fees, 11, null)['regions']['Беларусь']);
        $this->assertSame(86.13, $margin->quote(['volume_l' => 5000] + $fees, 90, 30)['regions']['Москва']['delivery']);
        $this->assertNull($margin->quote(null, 90, 30));

        Livewire::test(OzonLink::class)->assertSee('36.74')->assertSee('40.8%')->assertSee('12.5%')->assertSee('закупка 26.05.2026')
            ->mountAction('changePrice', ['offer' => 'K-1'])->assertMountedActionModalSee('Москва 36.74');

        // at 79 the Far East is a loss: the row is found by the filter, but it needs no attention
        OzonListing::query()->update(['price' => 79, 'present' => 2, 'status' => 'Продаётся']);
        Livewire::test(OzonLink::class)->assertSee('Есть убыток · 1')->assertSee('Нужно внимание · 0')->assertSee('Нет остатка · 0')
            ->assertSee('убыток: Дальний Восток')->assertDontSee('нужно внимание');

        $item->update(['cost_gross' => null]);
        Livewire::test(OzonLink::class)->assertSee('нет данных')->assertSee('Нужно внимание · 1')->assertSee('Есть убыток · 0')->assertDontSee('36.74');
    }

    public function test_the_tariff_table_is_complete(): void
    {
        $data = json_decode((string) file_get_contents(database_path('data/ozon_fbs_logistics.json')), true);
        $this->assertSame([], array_diff(array_keys(OzonMargin::REGIONS), $data['clusters']));
        $last = 0;
        foreach ($data['rows'] as $row) {
            $this->assertCount(count($data['clusters']), $row['usual']);
            $this->assertCount(count($data['clusters']), $row['cheap']);
            $this->assertGreaterThan($last, $row['up_to_l'] ?? PHP_INT_MAX);
            $last = $row['up_to_l'];
        }
        $this->assertNull($last);
    }

    public function test_goods_are_still_read_when_the_key_may_not_read_orders(): void
    {
        $this->catalog([]);
        Http::fake(['*/v3/product/info/list' => Http::response(['items' => [['offer_id' => 'K-1']]]), '*' => Http::response(['message' => 'нет роли'], 403)]);

        $this->artisan('ozon:pull')->expectsOutput('metric.ozon_pull.listings=1')->expectsOutput('metric.ozon_pull.failed=2')->assertFailed();
        $this->assertSame(['Ozon /v4/product/info/attributes: ответ 403 — нет роли', 'Ozon /v4/posting/fbs/list: ответ 403 — нет роли'], OzonPull::state()['errors']);
    }

    private function warehouseItem(array $data): OneCItem
    {
        $category = Category::query()->forceCreate(['name' => 'Люки', 'slug' => 'liuki', 'is_active' => true]);
        $product = Product::query()->forceCreate(['category_id' => $category->id, 'name' => 'Люк', 'slug' => 'liuk', 'price' => 90, 'is_active' => true]);

        return OneCItem::query()->forceCreate($data + ['ref_key' => (string) Str::uuid(), 'description' => 'Люк', 'product_id' => $product->id, 'stock_synced_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function fees(string $price): array
    {
        return [
            '*/v4/product/info/attributes' => Http::response(['result' => [['offer_id' => 'K-1', 'depth' => 770, 'width' => 770, 'height' => 60, 'dimension_unit' => 'mm']]]),
            '*/v5/product/info/prices' => Http::response(['items' => [['offer_id' => 'K-1', 'acquiring' => round((float) $price / 100, 4), 'price' => ['price' => (float) $price, 'currency_code' => 'BYN'],
                'commissions' => ['sales_percent_fbs' => 12.5, 'fbs_first_mile_max_amount' => 1.1, 'fbs_deliv_to_customer_amount' => 0.92]]]]),
            'https://api.nbrb.by/*' => fn () => Http::response(['Cur_Abbreviation' => 'RUB', 'Cur_Scale' => 100, 'Cur_OfficialRate' => 3.6667, 'Date' => now('Europe/Minsk')->toDateString().'T00:00:00']),
        ];
    }

    private function catalog(array $entry): void
    {
        file_put_contents($this->file, json_encode(['K-1' => $entry + ['slug' => 'liuk', 'stock_limit' => 1]]));
    }

    /** @return array<string, mixed> */
    private function card(): array
    {
        return ['name' => 'Люк', 'category' => 'Водосточные системы', 'type' => 'Люк канализационный', 'price' => 90, 'vat' => '0.2',
            'depth_mm' => 770, 'width_mm' => 770, 'height_mm' => 60, 'weight_g' => 22000, 'images' => ['https://kotlov.by/img/a.png'],
            'attributes' => ['Цвет товара' => ['зеленый'], 'Диаметр, мм' => 750]];
    }

    private function fakeOzon(array $stock = []): void
    {
        Http::fake([
            '*/v1/description-category/tree' => Http::response(['result' => [['description_category_id' => 1, 'category_name' => 'Строительство', 'children' => [
                ['description_category_id' => 10, 'category_name' => 'Водосточные системы', 'children' => [['type_id' => 20, 'type_name' => 'Люк канализационный', 'children' => []]]],
            ]]]]),
            '*/v1/description-category/attribute' => Http::response(['result' => [
                ['id' => 100, 'name' => 'Цвет товара', 'dictionary_id' => 9, 'is_collection' => true, 'is_required' => false],
                ['id' => 101, 'name' => 'Диаметр, мм', 'dictionary_id' => 0, 'is_collection' => false, 'is_required' => true],
                ['id' => 8229, 'name' => 'Тип', 'dictionary_id' => 1, 'is_collection' => false, 'is_required' => true],
            ]]),
            '*/v1/description-category/attribute/values/search' => Http::response(['result' => [['id' => 5, 'value' => 'Зелёный']]]),
            '*/v3/product/import' => Http::response(['result' => ['task_id' => 42]]),
            '*/v1/product/import/info' => Http::response(['result' => ['items' => [['offer_id' => 'K-1', 'status' => 'imported', 'errors' => []]]]]),
            '*/v1/product/info/warehouse/stocks' => Http::response(['stocks' => [['offer_id' => 'K-1'] + $stock], 'has_next' => false, 'cursor' => '']),
            '*/v2/products/stocks' => Http::response(['result' => [['offer_id' => 'K-1', 'updated' => true, 'errors' => []]]]),
        ]);
    }
}
