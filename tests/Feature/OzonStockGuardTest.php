<?php

namespace Tests\Feature;

use App\Filament\Pages\OzonLink;
use App\Models\Category;
use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OzonPosting;
use App\Models\Product;
use App\Models\User;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCStock;
use App\Services\Marketplaces\Ozon\OzonStock;
use App\Services\TelegramApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Nothing sold already may be offered on Ozon again. */
class OzonStockGuardTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    private Product $product;

    private OneCItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-29 15:00', 'Europe/Minsk')->setTimezone(config('app.timezone')));
        $this->file = (string) tempnam(sys_get_temp_dir(), 'ozon');
        file_put_contents($this->file, json_encode(['K-1' => ['slug' => 'schetchik', 'stock_limit' => 100]]));
        config()->set('services.ozon', ['client_id' => '1', 'api_key' => 'k', 'warehouse_id' => '77', 'stock_sync_enabled' => true, 'stock_max_age_hours' => 18, 'catalog' => $this->file]);
        $category = Category::query()->forceCreate(['name' => 'Счётчики', 'slug' => 'schetchiki', 'is_active' => true]);
        $this->product = Product::query()->forceCreate(['category_id' => $category->id, 'name' => 'Счётчик газа', 'slug' => 'schetchik', 'price' => 90, 'is_active' => true]);
        $this->item = OneCItem::query()->forceCreate(['ref_key' => (string) Str::uuid(), 'description' => 'Счётчик', 'product_id' => $this->product->id,
            'stock_on_hand' => 5, 'stock_reserved' => 0, 'stock_synced_at' => now()]);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_shipped_ozon_order_is_kept_back_until_1c_is_read_after_the_mark(): void
    {
        $posting = $this->posting('awaiting_packaging', 2);
        $this->assertSame(3, $this->stock(reserved: 2), 'the reserve of Ozon and the order are the same pieces');
        $this->assertSame(2, $this->stock(reserved: 3), 'an order we have not read yet is in the reserve only');

        $posting->update(['status' => 'delivering']);
        $this->assertSame(3, $this->stock(), 'shipped, but 1C still counts the goods');

        $posting->update(['onec_entered_at' => now()]);
        $this->assertSame(3, $this->stock(), 'the stock we hold was read before the mark');

        $this->travelTo(now()->addMinutes(30));
        $this->item->update(['stock_on_hand' => 3, 'stock_synced_at' => now()]);
        $this->assertSame(3, $this->stock(), '1C has written the goods off itself');
    }

    public function test_an_order_entered_before_the_shipment_is_not_counted_twice(): void
    {
        $this->posting('awaiting_deliver', 1)->update(['onec_entered_at' => now()->subHour()]);
        $this->item->update(['stock_reserved' => 1]);

        $this->assertSame(4, $this->stock(reserved: 1));
    }

    public function test_a_cancelled_order_gives_the_goods_back(): void
    {
        $this->posting('cancelled', 2);

        $this->assertSame(5, $this->stock());
    }

    public function test_site_orders_count_until_1c_reserves_their_goods(): void
    {
        $order = $this->order(['status' => 'new'], 2);
        $this->assertSame(3, $this->stock());

        $order->forceFill(['onec_order_guid' => (string) Str::uuid(), 'onec_posted' => false])->save();
        $this->assertSame(3, $this->stock(), 'a draft reserves nothing');

        $order->forceFill(['onec_posted' => true, 'onec_state' => 'ГотовКОбеспечению'])->save();
        $this->assertSame(3, $this->stock(), 'posted, but not reserved');

        $order->forceFill(['onec_state' => 'ГотовКОтгрузке'])->save();
        $this->assertSame(5, $this->stock(), 'from here the 1C reserve speaks');
    }

    public function test_site_orders_that_take_nothing_from_our_warehouse_do_not_count(): void
    {
        $this->order(['status' => 'cancelled'], 1);
        $this->order(['status' => 'delivered'], 1);
        $this->order(['status' => 'new', 'archived_at' => now()], 1);
        $this->order(['status' => 'new', 'created_at' => now()->subDays(90)], 1);
        $this->order(['status' => 'confirmed'], 1, 'supplier_purchase');
        $this->order(['status' => 'confirmed'], 1, 'direct_supplier');
        $this->assertSame(5, $this->stock());

        $this->order(['status' => 'confirmed'], 1, 'own_stock');
        $this->assertSame(4, $this->stock());
    }

    public function test_the_order_is_marked_and_unmarked_on_the_page(): void
    {
        $posting = $this->posting('delivering', 1);
        $this->actingAs($user = User::factory()->create(['role' => 'admin']));

        $page = Livewire::test(OzonLink::class)->assertSee('не внесён')->assertSeeHtml('data-search="счетчик газа');
        $page->callAction('onecEntered', arguments: ['posting' => $posting->id])->assertHasNoActionErrors()->assertSee('Снять отметку');
        $this->assertNotNull($posting->fresh()->onec_entered_at);
        $this->assertSame($user->id, (int) $posting->fresh()->onec_entered_by);

        $page->callAction('onecNotEntered', arguments: ['posting' => $posting->id])->assertHasNoActionErrors();
        $this->assertNull($posting->fresh()->onec_entered_at);
    }

    public function test_stock_without_reserves_or_with_a_broken_answer_is_not_taken(): void
    {
        Storage::fake('local');
        $before = $this->item->fresh()->only(['stock_on_hand', 'stock_reserved', 'stock_synced_at']);
        $this->travelTo(now()->addMinutes(30));
        $stock = json_encode(['value' => [['Номенклатура_Key' => $this->item->ref_key, 'ВНаличииBalance' => 9, 'КОтгрузкеBalance' => 0]]]);
        $reserves = json_encode(['value' => [['Номенклатура_Key' => $this->item->ref_key, 'ВРезервеBalance' => 4, 'КОтгрузкеBalance' => 0]]]);

        foreach ([[$stock, 500, '{}'], [$stock, 200, '{"val'], ['{}', 200, $reserves]] as [$goods, $code, $held]) {
            $this->assertStringStartsWith('Остатки не обновлены', app(OneCStock::class)->import($this->read($goods, $code, $held)));
            $this->assertEquals($before, $this->item->fresh()->only(array_keys($before)));
        }

        app(OneCStock::class)->import($this->read($stock, 200, $reserves));
        $this->assertSame(5.0, OneCStock::free($this->item->fresh()));
        $this->assertTrue($this->item->fresh()->stock_synced_at->equalTo(now()));
    }

    public function test_silence_of_1c_is_reported_once_a_day_in_working_hours(): void
    {
        config()->set('services.telegram.bot_token', 't');
        config()->set('services.telegram.orders_chat_id', '5');
        $telegram = $this->mock(TelegramApi::class);
        $telegram->shouldReceive('sendMessage')->times(3)
            ->withArgs(fn ($chat, string $text): bool => $chat === '5' && str_contains($text, '29.12.2026 15:00'))
            ->andReturn(['ok' => false], ['ok' => true], ['ok' => true]);
        $watch = function (string $time, int $silent): void {
            $this->travelTo(Carbon::parse($time, 'Europe/Minsk')->setTimezone(config('app.timezone')));
            $this->artisan('onec:watch-stock')->expectsOutput('metric.onec_watch_stock.silent='.$silent)->assertSuccessful()->run();
        };

        $watch('2026-12-29 16:50', 0);
        $watch('2026-12-29 17:10', 1); // not delivered
        $watch('2026-12-29 17:20', 1);
        $watch('2026-12-29 17:30', 1); // already told
        $watch('2026-12-29 20:00', 0);
        $watch('2026-12-30 10:50', 0); // the night does not count
        $watch('2026-12-30 11:10', 1);
    }

    private function stock(int $reserved = 0): int
    {
        return app(OzonStock::class)->available('K-1', ['slug' => 'schetchik', 'stock_limit' => 100], $reserved)['stock'];
    }

    private function posting(string $status, int $quantity): OzonPosting
    {
        return OzonPosting::query()->create(['posting_number' => '100-'.Str::random(5), 'status' => $status, 'ordered_at' => now(),
            'products' => [['offer_id' => 'K-1', 'name' => 'Счётчик', 'quantity' => $quantity, 'price' => '90.00', 'currency' => 'BYN'],
                ['offer_id' => 'K-2', 'name' => 'Другой', 'quantity' => 7, 'price' => '1.00', 'currency' => 'BYN']]]);
    }

    /** @param array<string, mixed> $data */
    private function order(array $data, int $quantity, ?string $route = null): Order
    {
        $order = Order::withoutEvents(fn (): Order => Order::query()->forceCreate($data + ['number' => 'T-'.Str::random(8), 'customer_name' => 'Тест', 'customer_phone' => '+375290000000',
            'subtotal' => 90, 'total' => 90]));
        OrderItem::withoutEvents(fn () => OrderItem::query()->forceCreate(['order_id' => $order->id, 'product_id' => $this->product->id, 'product_name' => 'Счётчик', 'price' => 90,
            'quantity' => $quantity, 'total' => 90 * $quantity, 'fulfillment_route' => $route]));

        return $order;
    }

    private function read(string $goods, int $code, string $reserves): OneCAgentTask
    {
        $task = OneCAgentTask::query()->create(['type' => ODataReadTaskHandler::TYPE, 'title' => 'Остатки', 'status' => OneCAgentTask::SENDING,
            'payload' => ['queries' => ['stock' => 'a', 'reserves' => 'b'], 'stock' => true]]);
        app(ODataReadTaskHandler::class)->storePart($task, 'stock', 200, $goods);
        app(ODataReadTaskHandler::class)->storePart($task, 'reserves', $code, $reserves);

        return $task->fresh();
    }
}
