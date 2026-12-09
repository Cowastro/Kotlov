<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSync;
use App\Models\SupplierSyncRun;
use App\Models\User;
use App\Services\Orders\OrderItemAvailabilityChecker;
use App\Services\Orders\OrderItemAvailabilityDisplay;
use App\Services\Suppliers\ChistyBeregPriceList;
use App\Services\Suppliers\SupplierPriceFileStatus;
use App\Services\SupplierSyncJournalRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Tests\TestCase;

/** Order 312 pattern: checked 08.12 (150 / 39 / 2), supplier file 09.12 gives 132 / no row / 1. */
class OrderSupplierStockFreshnessTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Bus::fake();
        Storage::fake('local');
        $this->supplier = Supplier::query()->firstOrCreate(['code' => 'chisty_bereg'], ['name' => 'Чистый берег']);
        $this->supplier->update(['is_active' => true]);
        // A journal already confirmed once by the operator: a proven application of the 01.12 price.
        $this->journalRun(null, '2026-12-01 06:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Order, 1: list<OrderItem>, 2: list<SupplierProduct>} */
    private function order312(): array
    {
        Carbon::setTestNow('2026-12-08 08:00:00'); // 11:00 Minsk
        $category = Category::create(['name' => 'Freshness', 'slug' => 'freshness-fixture']);
        $order = Order::create(['number' => 'ORD-FRESHNESS', 'customer_name' => 'Fixture', 'customer_phone' => '123', 'status' => 'checking', 'subtotal' => 30, 'total' => 30]);
        $items = $offers = [];
        foreach (['10000001' => 150, '10000002' => 39, '10000003' => 2] as $article => $stock) {
            $product = Product::create(['name' => 'Fixture '.$article, 'sku' => 'FR-'.$article, 'slug' => 'fr-'.$article, 'category_id' => $category->id, 'price' => 10]);
            $offers[] = SupplierProduct::create(['supplier_id' => $this->supplier->id, 'product_id' => $product->id, 'supplier_article' => $article, 'price_byn' => 8, 'currency' => 'BYN',
                'stock_quantity' => $stock, 'in_stock' => true, 'stock_status' => 'in_stock', 'match_status' => 'matched',
                'last_stock_synced_at' => '2026-12-08 06:00:00', 'last_synced_at' => '2026-12-08 06:00:00', 'raw' => ['unit' => 'шт']]);
            $items[] = OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'supplier_product_id' => end($offers)->id, 'product_name' => $product->name, 'product_sku' => $product->sku, 'price' => 10, 'quantity' => 1, 'total' => 10]);
        }
        foreach ($items as $item) {
            app(OrderItemAvailabilityChecker::class)->check($item); // the manager's «Проверить наличие» on 08.12
        }

        return [$order, array_map(fn ($i) => $i->fresh(), $items), $offers];
    }

    /** What the existing 09:00 sync writes for 09.12: 132, the row is gone from the file, 1. */
    private function apply0912(array $offers): void
    {
        $at = '2026-12-09 06:00:00';
        $offers[0]->forceFill(['stock_quantity' => 132, 'last_stock_synced_at' => $at])->save();
        $offers[1]->forceFill(['in_stock' => false, 'stock_quantity' => 0, 'stock_status' => 'out_of_stock', 'stock_text' => 'Нет в файле поставщика', 'last_stock_synced_at' => $at])->save();
        $offers[2]->forceFill(['stock_quantity' => 1, 'last_stock_synced_at' => $at])->save();
        SupplierSync::query()->updateOrCreate(['key' => 'chisty_bereg_price'], ['supplier_id' => $this->supplier->id, 'name' => 'Чистый берег', 'code' => 'chisty_bereg', 'title' => 'Чистый берег', 'command' => 'supplier:sync-chisty-bereg', 'is_active' => true, 'last_run_at' => $at, 'last_status' => 'updated']);
    }

    /** @var array<string, string> the same content and price date give the same bytes */
    private array $files = [];

    /** Store a workbook whose own price date (workbook properties) is the upload time, as the 1C export does. */
    private function acceptFile(string $atUtc, string $content = 'file A'): string
    {
        $bytes = $this->files[$content.'|'.$atUtc] ??= (function () use ($atUtc, $content): string {
            $book = new Spreadsheet;
            $book->getProperties()->setCreated(Carbon::parse($atUtc)->getTimestamp())->setModified(Carbon::parse($atUtc)->getTimestamp());
            $book->getActiveSheet()->setTitle('Список')->fromArray([[$content]]);
            $path = tempnam(sys_get_temp_dir(), 'fr');
            (new Xls($book))->save($path);
            $bytes = (string) file_get_contents($path);
            @unlink($path);

            return $bytes;
        })();
        Storage::disk('local')->put(ChistyBeregPriceList::FILE, $bytes);
        touch(ChistyBeregPriceList::storedPath(), Carbon::parse($atUtc)->getTimestamp());

        return hash('sha256', $bytes);
    }

    /** A journal row as the existing recorder writes it for an applying run. */
    private function journalRun(?string $sha, string $finishedAt, string $status = 'success', int $exit = 0, array $context = ['apply' => true, 'price_date' => '2026-12-01T03:28:00+00:00']): SupplierSyncRun
    {
        return SupplierSyncRun::query()->create(['command' => 'supplier:sync-chisty-bereg', 'status' => $status, 'exit_code' => $exit, 'started_at' => Carbon::parse($finishedAt)->subMinutes(5),
            'finished_at' => $finishedAt, 'context' => $context, 'source_file_sha256' => $sha]);
    }

    private function syncRecord(string $lastStatus, string $at): void
    {
        SupplierSync::query()->updateOrCreate(['key' => 'chisty_bereg_price'], ['supplier_id' => $this->supplier->id, 'name' => 'Чистый берег', 'code' => 'chisty_bereg', 'title' => 'Чистый берег', 'command' => 'supplier:sync-chisty-bereg', 'is_active' => true, 'last_run_at' => $at, 'last_status' => $lastStatus]);
    }

    private function state(): string
    {
        return app(SupplierPriceFileStatus::class)->forSupplier($this->supplier)['state'];
    }

    private function orderRows(array $items): array
    {
        return array_map(fn (OrderItem $i) => $i->fresh()->getAttributes(), $items);
    }

    public function test_applied_supplier_stock_newer_than_the_saved_check_is_what_the_order_shows(): void
    {
        [$order, $items, $offers] = $this->order312();
        $display = app(OrderItemAvailabilityDisplay::class);
        $this->assertSame(['150 шт.', '39 шт.', '2 шт.'], array_map(fn ($i) => $display->label($i), $items));

        $this->apply0912($offers);
        Carbon::setTestNow('2026-12-09 07:00:00'); // 10:00 Minsk, page refreshed
        $before = $this->orderRows($items);
        $items = array_map(fn ($i) => $i->fresh(), $items);

        $this->assertSame(['132 шт.', 'Нет строки в последнем файле поставщика · уточнить', '1 шт.'], array_map(fn ($i) => $display->label($i), $items));
        // A row gone from the file is not an explicit 0 and not «нет в наличии».
        $this->assertNull($items[1]->currentAvailabilityForDisplay()['is_available']);
        $this->assertNull($items[1]->currentAvailabilityForDisplay()['stock_quantity']);
        $this->assertSame(132.0, $items[0]->currentAvailabilityForDisplay()['stock_quantity']);
        $this->assertStringContainsString('Данные склада: 09.12.2026 09:00', $display->details($items[0]));
        $this->assertStringContainsString('новее последней проверки наличия', $display->details($items[0]));

        // A: the accepted file is the one the journal proves applied → no «not applied» note.
        $sha = $this->acceptFile('2026-12-09 05:50:00');
        $this->journalRun($sha, '2026-12-09 06:00:00');
        $this->assertSame(SupplierPriceFileStatus::APPLIED, $this->state());
        $this->assertStringNotContainsString('Принят', $display->details($items[0]));

        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin)->get(OrderResource::getUrl('view', ['record' => $order], panel: 'admin'))->assertOk()
            ->assertSeeText('132 шт.')->assertSeeText('Нет строки в последнем файле поставщика')->assertDontSeeText('150 шт.');
        // Display only: the order, its saved check and the offers are not written.
        $this->assertSame($before, $this->orderRows($items));
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_accepted_but_not_applied_file_is_shown_as_pending_not_as_new_stock(): void
    {
        [$order, $items, $offers] = $this->order312();
        SupplierSync::query()->updateOrCreate(['key' => 'chisty_bereg_price'], ['supplier_id' => $this->supplier->id, 'name' => 'Чистый берег', 'code' => 'chisty_bereg', 'title' => 'Чистый берег', 'command' => 'supplier:sync-chisty-bereg', 'is_active' => true, 'last_run_at' => '2026-12-08 06:00:00', 'last_status' => 'updated']);
        Carbon::setTestNow('2026-12-09 07:30:00'); // 10:30 Minsk: after the 09:00 run
        $this->acceptFile('2026-12-09 07:10:00'); // uploaded 10:10 Minsk
        $before = $this->orderRows($items);
        $display = app(OrderItemAvailabilityDisplay::class);
        $item = $items[0]->fresh();

        $this->assertSame('150 шт.', $display->label($item));
        $this->assertStringContainsString('Данные склада: 08.12.2026 09:00', $display->details($item));
        $this->assertStringContainsString('Принят новый файл поставщика 09.12.2026 10:10, остатки из него ещё не применены · применение 10.12.2026 09:00', $display->details($item));

        $status = app(SupplierPriceFileStatus::class)->forSupplier($this->supplier);
        $this->assertSame(SupplierPriceFileStatus::PENDING, $status['state']);
        $this->assertSame('Файл принят 09.12.2026 10:10. Остатки ещё не применены. Применение по расписанию: 10.12.2026 09:00.', app(SupplierPriceFileStatus::class)->describe($status));
        $this->assertSame($before, $this->orderRows($items));
    }

    public function test_applied_only_when_the_journal_proves_this_exact_file_was_applied(): void
    {
        Carbon::setTestNow('2026-12-09 04:00:00'); // 07:00 Minsk
        $a = $this->acceptFile('2026-12-09 03:50:00', 'file A');
        $this->assertSame(SupplierPriceFileStatus::PENDING, $this->state());
        $this->assertSame('2026-12-09 09:00', app(SupplierPriceFileStatus::class)->forSupplier($this->supplier)['next_apply_at']->format('Y-m-d H:i'));

        // A finished time alone is not proof: an old journal row without file identity → unknown, never «applied».
        $this->syncRecord('updated', '2026-12-09 06:00:00');
        $this->journalRun(null, '2026-12-09 06:00:00');
        $this->assertSame(SupplierPriceFileStatus::UNKNOWN, $this->state());
        $this->assertStringNotContainsString('применён полностью', app(SupplierPriceFileStatus::class)->describe(app(SupplierPriceFileStatus::class)->forSupplier($this->supplier)));

        // A dry run of A proves nothing either; the applying run of A does.
        $this->journalRun($a, '2026-12-09 06:00:30', context: []);
        $this->assertSame(SupplierPriceFileStatus::UNKNOWN, $this->state());
        $this->journalRun($a, '2026-12-09 06:01:00');
        $this->assertSame(SupplierPriceFileStatus::APPLIED, $this->state());

        // B accepted while A was being applied (mtime before the run's end): not applied, and the time rule will skip it.
        Carbon::setTestNow('2026-12-09 07:00:00');
        $this->acceptFile('2026-12-09 05:58:00', 'file B');
        $status = app(SupplierPriceFileStatus::class)->forSupplier($this->supplier);
        $this->assertSame(SupplierPriceFileStatus::NOT_APPLIED, $status['state']);
        $this->assertNull($status['applied_at']);
        $this->assertStringContainsString('Следующий прогон по расписанию сравнит отпечаток файла и применит его: 10.12.2026 09:00', app(SupplierPriceFileStatus::class)->describe($status));
        $this->assertSame('Принят файл поставщика 09.12.2026 08:58, его применение не подтверждено · остатки могут быть из прежнего файла',
            app(SupplierPriceFileStatus::class)->orderNote($this->supplier->id, '2026-12-08T06:00:00+00:00'));

        // A again but superseded by a later applied B': A is not what the offers show.
        $this->acceptFile('2026-12-09 03:50:00', 'file A');
        $this->journalRun(hash('sha256', 'file B2'), '2026-12-09 06:30:00');
        $this->assertSame(SupplierPriceFileStatus::NOT_APPLIED, $this->state());
    }

    public function test_partial_or_failed_run_of_this_file_is_not_reported_as_applied(): void
    {
        Carbon::setTestNow('2026-12-09 07:00:00');
        $a = $this->acceptFile('2026-12-09 05:50:00');
        $this->journalRun($a, '2026-12-09 06:00:00');
        $this->syncRecord('partial', '2026-12-09 06:00:00'); // the sync's own mark for rows that failed
        $status = app(SupplierPriceFileStatus::class)->forSupplier($this->supplier);
        $this->assertSame(SupplierPriceFileStatus::PARTIAL, $status['state']);
        $this->assertStringContainsString('с ошибками или частично', app(SupplierPriceFileStatus::class)->describe($status));
        // Shown even for a row whose stock date is newer than the file.
        $this->assertStringContainsString('применён с ошибками', (string) app(SupplierPriceFileStatus::class)->orderNote($this->supplier->id, '2026-12-09T06:00:00+00:00'));

        $this->syncRecord('updated', '2026-12-09 06:10:00');
        $this->journalRun($a, '2026-12-09 06:10:00', 'failed', 1);
        $this->assertSame(SupplierPriceFileStatus::PARTIAL, $this->state());
        $this->syncRecord('running', '2026-12-09 06:20:00');
        $this->assertSame(SupplierPriceFileStatus::APPLYING, $this->state());
    }

    public function test_journal_does_not_credit_a_file_replaced_during_the_run(): void
    {
        Carbon::setTestNow('2026-12-09 06:00:00');
        $a = $this->acceptFile('2026-12-09 05:00:00', 'file A');
        $input = new ArrayInput(['--apply' => true, '--if-new' => true], new InputDefinition([
            new InputOption('file', null, InputOption::VALUE_REQUIRED), new InputOption('apply'), new InputOption('if-new')]));
        $journal = app(SupplierSyncJournalRecorder::class);
        $journal->start('supplier:sync-chisty-bereg', $input);
        $journal->annotate('supplier:sync-chisty-bereg', ['price_date' => '2026-12-09T05:00:00+00:00']); // as the command records it
        $b = $this->acceptFile('2026-12-09 06:00:00', 'file B'); // uploaded through the card during the run
        $this->syncRecord('updated', '2026-12-09 06:00:05');
        $journal->finish('supplier:sync-chisty-bereg', 0);

        $run = SupplierSyncRun::query()->where('command', 'supplier:sync-chisty-bereg')->latest('id')->first();
        $this->assertNull($run->source_file_sha256);
        $this->assertTrue($run->context['source_changed_during_run']);
        $this->assertTrue($run->context['apply']);
        $this->assertSame($a, $run->context['source_sha256_at_start']);
        $this->assertSame(SupplierPriceFileStatus::NOT_APPLIED, $this->state());

        // Unchanged file during a run: identity recorded, state applied.
        Carbon::setTestNow('2026-12-09 07:00:00');
        $journal->start('supplier:sync-chisty-bereg', $input);
        $journal->annotate('supplier:sync-chisty-bereg', ['price_date' => '2026-12-09T06:00:00+00:00']);
        $this->syncRecord('updated', '2026-12-09 07:00:05');
        $journal->finish('supplier:sync-chisty-bereg', 0);
        $this->assertSame($b, SupplierSyncRun::query()->latest('id')->first()->source_file_sha256);
        $this->assertSame(SupplierPriceFileStatus::APPLIED, $this->state());
    }

    public function test_saved_check_is_kept_when_it_is_newer_or_names_another_supplier(): void
    {
        [$order, $items, $offers] = $this->order312();
        $display = app(OrderItemAvailabilityDisplay::class);
        // Offer not updated after the check: the check stays.
        Carbon::setTestNow('2026-12-09 07:00:00');
        $this->assertSame('150 шт.', $display->label($items[0]->fresh()));

        // The manager's check names another supplier: newer data of this supplier does not replace it.
        $other = Supplier::create(['code' => 'freshness-other', 'name' => 'Other', 'is_active' => true]);
        $check = array_replace($items[0]->current_availability, ['supplier_id' => $other->id, 'stock_label' => 'Проверено у другого поставщика']);
        $items[0]->forceFill(['current_availability' => $check])->saveQuietly();
        $this->apply0912($offers);
        $this->assertSame('Проверено у другого поставщика', $display->label($items[0]->fresh()));
    }

    public function test_newer_stock_of_another_row_or_channel_of_the_same_supplier_does_not_replace_the_check(): void
    {
        [$order, $items, $offers] = $this->order312();
        $display = app(OrderItemAvailabilityDisplay::class);
        $this->assertSame('legacy', $items[0]->current_availability['channel']);
        $this->assertSame($offers[0]->id, $items[0]->current_availability['supplier_product_id']);
        $this->apply0912($offers);
        Carbon::setTestNow('2026-12-09 07:00:00');

        // The check was made on another article of the same supplier.
        $other = SupplierProduct::create(['supplier_id' => $this->supplier->id, 'supplier_article' => '10000999', 'stock_quantity' => 7, 'in_stock' => true, 'stock_status' => 'in_stock', 'match_status' => 'matched']);
        $check = array_replace($items[0]->current_availability, ['supplier_product_id' => $other->id, 'supplier_article' => '10000999', 'stock_label' => 'Проверено: 7 шт.']);
        $items[0]->forceFill(['current_availability' => $check])->saveQuietly();
        $this->assertSame('Проверено: 7 шт.', $display->label($items[0]->fresh()));
        $this->assertStringContainsString('но не по проверенной строке или каналу', $display->details($items[0]->fresh()));

        // The check was made on the online channel of the same supplier.
        $check = array_replace($items[0]->current_availability, ['channel' => 'integration', 'supplier_product_id' => null, 'integration_product_id' => 555, 'stock_label' => 'Онлайн: 5 шт.']);
        $items[0]->forceFill(['current_availability' => $check])->saveQuietly();
        $this->assertSame('Онлайн: 5 шт.', $display->label($items[0]->fresh()));

        // An older check without row identity: replaced only when the line itself is bound to the offer that changed.
        $legacy = array_replace(collect($items[0]->current_availability)->except(['channel', 'supplier_product_id', 'integration_product_id', 'supplier_article'])->all(),
            ['stock_label' => '150 шт.', 'stock_quantity' => 150.0]);
        $items[0]->forceFill(['current_availability' => $legacy])->saveQuietly();
        $this->assertSame('132 шт.', $display->label($items[0]->fresh()));
        $items[0]->forceFill(['supplier_product_id' => null])->saveQuietly();
        $this->assertSame('150 шт.', $display->label($items[0]->fresh()));
        $this->assertStringContainsString('проверьте наличие заново', $display->details($items[0]->fresh()));
    }

    public function test_fractional_free_stock_is_shown_with_its_unit_and_a_rounded_zero_is_not_absence(): void
    {
        [$order, $items, $offers] = $this->order312();
        Carbon::setTestNow('2026-12-09 07:00:00');
        // What the existing sync writes for «Свободно» 0.5 тыс шт: the integer column holds 0, the text keeps 0.5.
        $offers[0]->forceFill(['stock_quantity' => 0, 'in_stock' => true, 'stock_status' => 'in_stock', 'stock_text' => 'На складе Чистого берега: 0.5 тыс шт', 'last_stock_synced_at' => '2026-12-09 06:00:00'])->save();
        $offers[2]->forceFill(['stock_quantity' => 2, 'in_stock' => true, 'stock_status' => 'in_stock', 'stock_text' => 'На складе Чистого берега: 1.5 шт', 'last_stock_synced_at' => '2026-12-09 06:00:00'])->save();
        $display = app(OrderItemAvailabilityDisplay::class);

        $first = $items[0]->fresh();
        $this->assertSame('0.5 тыс шт', $display->label($first));
        $this->assertSame(0.5, $first->currentAvailabilityForDisplay()['stock_quantity']);
        $this->assertTrue($first->currentAvailabilityForDisplay()['is_available']);
        $this->assertNotSame('Сейчас нет в наличии', $display->label($first));
        $this->assertSame('1.5 шт.', $display->label($items[2]->fresh()));

        // Another supplier's wording is not read as a quantity.
        $offers[2]->forceFill(['stock_text' => 'Склад Минск: 3 дня'])->save();
        $this->assertNull($offers[2]->fresh()->exactFileStock());
        $this->assertSame('2 шт.', $display->label($items[2]->fresh()));
    }
}
