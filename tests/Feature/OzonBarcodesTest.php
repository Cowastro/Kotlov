<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\OzonListing;
use App\Models\Product;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Marketplaces\Ozon\OzonBarcodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class OzonBarcodesTest extends TestCase
{
    use RefreshDatabase;

    private const ZERO = '00000000-0000-0000-0000-000000000000';

    private string $file;

    /** @var array<string, string> 1C keys by offer_id */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = (string) tempnam(sys_get_temp_dir(), 'ozon');
        config()->set('services.ozon', ['base_url' => 'https://ozon.test', 'client_id' => '1', 'api_key' => 'k', 'catalog' => $this->file]);
        Storage::fake('local');
        Http::preventStrayRequests();
        $category = Category::query()->forceCreate(['name' => 'Трубы', 'slug' => 'truby', 'is_active' => true]);
        $catalog = [];
        foreach (range(1, 7) as $i) {
            $catalog['K-'.$i] = ['slug' => 't'.$i, 'stock_limit' => 1];
            $product = Product::query()->forceCreate(['category_id' => $category->id, 'name' => 'Труба '.$i, 'slug' => 't'.$i, 'price' => 9, 'is_active' => true]);
            OzonListing::query()->create(['offer_id' => 'K-'.$i, 'sku' => 100 + $i, 'barcodes' => $i === 2 ? ['4006381333931'] : []]);
            if ($i !== 7) {
                $this->keys['K-'.$i] = (string) Str::uuid();
                OneCItem::query()->forceCreate(['ref_key' => $this->keys['K-'.$i], 'description' => 'Труба', 'product_id' => $product->id]);
            }
        }
        file_put_contents($this->file, json_encode($catalog));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_only_checked_1c_codes_of_a_piece_go_to_ozon_and_nothing_is_generated(): void
    {
        Http::fake([
            '*/v1/barcode/add' => Http::response(['errors' => [['code' => 'x', 'error' => 'Штрихкод занят', 'barcode' => '96385074', 'sku' => 101]]]),
            '*/v3/product/info/list' => Http::response(['items' => [['offer_id' => 'K-1', 'barcodes' => ['5901234123457']]]]),
        ]);
        $this->artisan('ozon:barcodes')->assertFailed();
        $this->artisan('ozon:barcodes --read')->assertSuccessful();
        $task = OneCAgentTask::query()->sole();
        $this->assertCount(1, $task->payload['queries']);
        $this->assertStringContainsString($this->keys['K-1'], rawurldecode($task->payload['queries']['codes_0']));
        $this->answer($task, [
            $this->row('K-1', '5901234123457'), $this->row('K-1', '96385074'), $this->row('K-1', '5901234123457', (string) Str::uuid()),
            $this->row('K-2', '4006381333931'),
            $this->row('K-3', '036000291452'), $this->row('K-4', '036000291452'),
            $this->row('K-5', '5901234123450'), $this->row('K-5', 'OZN123'),
        ]);

        $this->artisan('ozon:barcodes')->expectsOutput('audit.ozon_barcodes.item=K-1:ok:5901234123457,96385074')->expectsOutput('audit.ozon_barcodes.item=K-2:already:4006381333931')
            ->expectsOutput('audit.ozon_barcodes.item=K-3:duplicate:-')->expectsOutput('audit.ozon_barcodes.item=K-5:format:-')->expectsOutput('audit.ozon_barcodes.item=K-6:none:-')
            ->expectsOutput('audit.ozon_barcodes.item=K-7:no_1c_item:-')->expectsOutput('metric.ozon_barcodes.new=2')->assertSuccessful();
        Http::assertNothingSent();

        $this->artisan('ozon:barcodes --apply')->expectsOutput('audit.ozon_barcodes.refused=K-1:strixkod-zaniat')->expectsOutput('metric.ozon_barcodes.taken=1')->assertSuccessful();
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/v1/barcode/add')
            && $r['barcodes'] === [['barcode' => '5901234123457', 'sku' => 101], ['barcode' => '96385074', 'sku' => 101]]);
        Http::assertSentCount(2);
        $this->assertSame(['5901234123457'], OzonListing::query()->where('offer_id', 'K-1')->sole()->barcodes);
    }

    public function test_a_package_code_and_an_incomplete_answer_are_not_used(): void
    {
        $this->artisan('ozon:barcodes --read')->assertSuccessful();
        $task = OneCAgentTask::query()->sole();
        $this->answer($task, [$this->row('K-1', '5901234123457', (string) Str::uuid())]);
        $this->assertSame('package', app(OzonBarcodes::class)->plan()['K-1']['reason']);

        Http::fake(['*/v1/barcode/add' => Http::response(['message' => 'Bad barcode'], 400)]);
        $this->answer($task, [$this->row('K-1', '5901234123457')]);
        $this->artisan('ozon:barcodes --apply')->expectsOutput('audit.ozon_barcodes.failed=ozon-v1barcodeadd-otvet-400-bad-barcode')->assertFailed();

        $this->answer($task, [], 500);
        $this->artisan('ozon:barcodes --apply')->assertFailed();
    }

    /** @return array<string, string> */
    private function row(string $offer, string $code, string $package = self::ZERO): array
    {
        return ['Номенклатура_Key' => $this->keys[$offer], 'Характеристика_Key' => self::ZERO, 'Упаковка_Key' => $package, 'Штрихкод' => $code];
    }

    /** @param  list<array<string, string>>  $rows */
    private function answer(OneCAgentTask $task, array $rows, int $code = 200): void
    {
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'codes_0'), json_encode(['value' => $rows]));
        $task->forceFill(['status' => OneCAgentTask::DONE, 'finished_at' => now(), 'payload' => ['parts' => ['codes_0' => ['code' => $code, 'bytes' => 1]]] + $task->payload])->save();
    }
}
