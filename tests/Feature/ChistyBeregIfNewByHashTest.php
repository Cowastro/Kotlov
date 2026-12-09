<?php

namespace Tests\Feature;

use App\Console\Commands\SyncChistyBeregCommand;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSyncRun;
use App\Services\Suppliers\ChistyBeregPriceList;
use App\Services\Suppliers\SupplierPriceFileStatus;
use App\Services\SupplierSyncJournalRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Tests\TestCase;

/** --if-new compares the file's SHA-256 with the last fully successful application, not upload time with last_run_at. */
class ChistyBeregIfNewByHashTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->supplier = Supplier::query()->where('code', 'chisty_bereg')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param int|array<string,int> $free free stock of 00142022, or free stock per article */
    private function workbook(int|array $free): string
    {
        $free = is_int($free) ? ['00142022' => $free, '00142023' => 5] : $free;
        $rows = [];
        foreach ($free as $article => $value) {
            $rows[] = [null, (string) $article, 'Баки', null, 'Кронштейн '.$article, 'кррб-'.$article, 'шт.', null, $value + 2, 2, $value, 12.7, 14.54];
        }
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Иерархия')->fromArray([['Отчет']]);
        $book->createSheet()->setTitle('Список')->fromArray([
            [null, 'Отчет', 'Цены сформированы без учета 125 Постановления'],
            [],
            [null, 'Код', 'Категория', 'Бренд', 'Номенклатура', 'Код производителя', 'Единица измерения', 'Кол-во в упаковке', 'Остаток', 'Резерв', 'Свободно', 'Цена ОПТ с НДC, BYN', 'РРЦ с НДС, BYN'],
            ...$rows,
        ]);
        $path = tempnam(sys_get_temp_dir(), 'cb').'.xls';
        (new Xls($book))->save($path);

        return $path;
    }

    /** Upload through the card's existing service. */
    private function accept(string $path): string
    {
        ChistyBeregPriceList::store($path);
        touch(ChistyBeregPriceList::storedPath(), now()->getTimestamp());

        return hash_file('sha256', $path);
    }

    /** What `php artisan` does around the scheduled command: journal start → command → journal finish. */
    private function scheduled(?callable $during = null): string
    {
        $input = new ArrayInput(['--apply' => true, '--if-new' => true], new InputDefinition([
            new InputOption('file', null, InputOption::VALUE_REQUIRED), new InputOption('apply'), new InputOption('if-new')]));
        $journal = app(SupplierSyncJournalRecorder::class);
        $journal->start(SyncChistyBeregCommand::COMMAND, $input);
        $code = Artisan::call(SyncChistyBeregCommand::COMMAND, ['--apply' => true, '--if-new' => true]);
        $output = Artisan::output();
        if ($during) {
            $during();
        }
        $journal->finish(SyncChistyBeregCommand::COMMAND, $code);

        return $output;
    }

    private function free(): ?int
    {
        return SupplierProduct::query()->where('supplier_id', $this->supplier->id)->where('supplier_article', '00142022')->value('stock_quantity');
    }

    private function lastRun(): SupplierSyncRun
    {
        return SupplierSyncRun::query()->where('command', SyncChistyBeregCommand::COMMAND)->latest('id')->firstOrFail();
    }

    public function test_file_uploaded_while_a_is_applied_is_applied_by_the_next_run_and_then_skipped(): void
    {
        Carbon::setTestNow('2026-12-09 06:00:00');
        $a = $this->accept($this->workbook(14));
        $bPath = $this->workbook(9);
        $b = hash_file('sha256', $bPath);

        // B is uploaded while A is being applied; its upload time is before the run's last_run_at.
        $this->scheduled(function () use ($bPath): void {
            Carbon::setTestNow('2026-12-09 05:59:00');
            $this->accept($bPath);
            Carbon::setTestNow('2026-12-09 06:00:00');
        });
        $this->assertSame(14, $this->free());
        $this->assertSame('success', $this->lastRun()->status);
        // The journal holds the hash of the data imported (A), not of the file present at the end (B).
        $this->assertSame($a, $this->lastRun()->source_file_sha256);
        $this->assertSame(SupplierPriceFileStatus::NOT_APPLIED, app(SupplierPriceFileStatus::class)->forSupplier($this->supplier)['state']);

        Carbon::setTestNow('2026-12-10 06:00:00');
        $this->assertStringContainsString('metric.chisty_bereg.offers=2', $this->scheduled());
        $this->assertSame(9, $this->free());
        $this->assertSame($b, $this->lastRun()->source_file_sha256);
        $this->assertSame(SupplierPriceFileStatus::APPLIED, app(SupplierPriceFileStatus::class)->forSupplier($this->supplier)['state']);

        // Repeating B changes nothing.
        $before = SupplierProduct::query()->where('supplier_id', $this->supplier->id)->orderBy('id')->get()->map->getAttributes()->all();
        Carbon::setTestNow('2026-12-11 06:00:00');
        $this->assertStringContainsString('metric.chisty_bereg.new_file=0', $this->scheduled());
        $this->assertSame('skipped', $this->lastRun()->status);
        $this->assertSame('Этот файл уже применён', $this->lastRun()->context['skip_reason']);
        $this->assertSame($before, SupplierProduct::query()->where('supplier_id', $this->supplier->id)->orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_dry_run_and_partial_application_are_not_successful_applications(): void
    {
        Carbon::setTestNow('2026-12-09 06:00:00');
        $a = $this->accept($this->workbook(14));
        $journal = app(SupplierSyncJournalRecorder::class);

        // A dry run of A is journaled, but it is not an application.
        $journal->start(SyncChistyBeregCommand::COMMAND, new ArrayInput([], new InputDefinition([new InputOption('apply')])));
        Artisan::call(SyncChistyBeregCommand::COMMAND);
        $journal->finish(SyncChistyBeregCommand::COMMAND, 0);
        $this->assertNull(SyncChistyBeregCommand::lastAppliedSha256());
        $this->assertFalse($this->lastRun()->context['apply']);

        // Partial: one row fails to save → exit code 1, journal «failed», sync «partial».
        SupplierProduct::saving(function (SupplierProduct $offer): void {
            if ($offer->supplier_article === '00142023' && $offer->stock_quantity !== null && app()->bound('test.fail-row')) {
                throw new \RuntimeException('row write failed');
            }
        });
        app()->instance('test.fail-row', true);
        $this->scheduled();
        $this->assertSame('failed', $this->lastRun()->status);
        $this->assertSame(1, (int) $this->lastRun()->exit_code);
        $this->assertSame($a, $this->lastRun()->source_file_sha256);
        $this->assertNull(SyncChistyBeregCommand::lastAppliedSha256());
        $this->assertSame(SupplierPriceFileStatus::PARTIAL, app(SupplierPriceFileStatus::class)->forSupplier($this->supplier)['state']);

        // The next scheduled run retries the same file instead of skipping it.
        app()->forgetInstance('test.fail-row');
        Carbon::setTestNow('2026-12-10 06:00:00');
        $this->assertStringNotContainsString('new_file=0', $this->scheduled());
        $this->assertSame('success', $this->lastRun()->status);
        $this->assertSame($a, SyncChistyBeregCommand::lastAppliedSha256());
    }

    public function test_a_parallel_applying_run_is_skipped_and_writes_nothing(): void
    {
        Carbon::setTestNow('2026-12-09 06:00:00');
        $this->accept($this->workbook(14));
        $held = Cache::lock(SyncChistyBeregCommand::APPLY_LOCK, 600);
        $this->assertTrue($held->get());

        $this->assertStringContainsString('metric.chisty_bereg.locked=1', $this->scheduled());
        $this->assertSame('skipped', $this->lastRun()->status);
        $this->assertSame('Идёт другой прогон применения', $this->lastRun()->context['skip_reason']);
        $this->assertNull($this->free());
        $this->assertNull(SyncChistyBeregCommand::lastAppliedSha256());

        $held->release();
        $this->assertStringContainsString('metric.chisty_bereg.offers=2', $this->scheduled());
        $this->assertSame(14, $this->free());
        // The lock is released after the run: a later run is not blocked.
        $this->assertTrue(Cache::lock(SyncChistyBeregCommand::APPLY_LOCK, 1)->get());
    }

    private function stock(): array
    {
        return SupplierProduct::query()->where('supplier_id', $this->supplier->id)->orderBy('supplier_article')->pluck('stock_quantity', 'supplier_article')->all();
    }

    public function test_a_after_a_partial_b_is_applied_again_and_only_then_skipped(): void
    {
        $aFree = ['00142022' => 14, '00142023' => 5, '00142024' => 8];
        $bFree = ['00142022' => 3, '00142023' => 1, '00142024' => 2];
        $aPath = $this->workbook($aFree);
        $a = hash_file('sha256', $aPath);

        Carbon::setTestNow('2026-12-09 06:00:00');
        $this->accept($aPath);
        $this->scheduled();
        $this->assertSame($aFree, $this->stock());
        $this->assertSame($a, SyncChistyBeregCommand::lastAppliedSha256());

        // B writes part of its rows and fails on one: the offers now hold a mix of A and B.
        SupplierProduct::saving(function (SupplierProduct $offer): void {
            if ($offer->supplier_article === '00142023' && app()->bound('test.fail-row')) {
                throw new \RuntimeException('row write failed');
            }
        });
        app()->instance('test.fail-row', true);
        Carbon::setTestNow('2026-12-09 07:00:00');
        $this->accept($this->workbook($bFree));
        $this->scheduled();
        app()->forgetInstance('test.fail-row');
        $this->assertSame('failed', $this->lastRun()->status);
        $this->assertSame(['00142022' => 3, '00142023' => 5, '00142024' => 2], $this->stock());
        $this->assertNull(SyncChistyBeregCommand::lastAppliedSha256());

        // A uploaded again: its hash equals the last successful import, but a later run wrote data → apply A.
        Carbon::setTestNow('2026-12-10 06:00:00');
        $this->accept($aPath);
        $output = $this->scheduled();
        $this->assertStringNotContainsString('new_file=0', $output);
        $this->assertStringContainsString('metric.chisty_bereg.offers=3', $output);
        $this->assertSame('success', $this->lastRun()->status);
        $this->assertSame($aFree, $this->stock());
        $this->assertSame($a, SyncChistyBeregCommand::lastAppliedSha256());
        $this->assertSame(SupplierPriceFileStatus::APPLIED, app(SupplierPriceFileStatus::class)->forSupplier($this->supplier)['state']);

        // Repeating A: skipped, nothing written.
        $before = SupplierProduct::query()->where('supplier_id', $this->supplier->id)->orderBy('id')->get()->map->getAttributes()->all();
        Carbon::setTestNow('2026-12-11 06:00:00');
        $this->assertStringContainsString('metric.chisty_bereg.new_file=0', $this->scheduled());
        $this->assertSame('Этот файл уже применён', $this->lastRun()->context['skip_reason']);
        $this->assertSame($before, SupplierProduct::query()->where('supplier_id', $this->supplier->id)->orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_a_run_that_may_have_written_blocks_the_skip_unless_it_provably_wrote_nothing(): void
    {
        Carbon::setTestNow('2026-12-09 06:00:00');
        $a = $this->accept($this->workbook(14));
        $this->scheduled();
        $this->assertSame($a, SyncChistyBeregCommand::lastAppliedSha256());
        $row = fn (array $attributes) => SupplierSyncRun::query()->create(['command' => SyncChistyBeregCommand::COMMAND, 'started_at' => now(), ...$attributes]);

        // Provably nothing written: a skipped check and a dry run.
        $row(['status' => 'skipped', 'finished_at' => now(), 'exit_code' => 0, 'context' => ['apply' => true, 'skip_reason' => 'Идёт другой прогон применения']]);
        $row(['status' => 'success', 'finished_at' => now(), 'exit_code' => 0, 'context' => ['apply' => false]]);
        $this->assertSame($a, SyncChistyBeregCommand::lastAppliedSha256());

        // Cannot be excluded: an interrupted run, and an older row without the apply mark.
        $interrupted = $row(['status' => 'running', 'context' => ['apply' => true]]);
        $this->assertNull(SyncChistyBeregCommand::lastAppliedSha256());
        $interrupted->delete();
        $row(['status' => 'success', 'finished_at' => now(), 'exit_code' => 0, 'context' => []]);
        $this->assertNull(SyncChistyBeregCommand::lastAppliedSha256());
    }
}
