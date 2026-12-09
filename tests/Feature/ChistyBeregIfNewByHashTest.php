<?php

namespace Tests\Feature;

use App\Console\Commands\SyncChistyBeregCommand;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSyncRun;
use App\Services\Suppliers\ChistyBeregPriceList;
use App\Services\Suppliers\SupplierPriceFileStatus;
use App\Services\SupplierSyncJournalRecorder;
use App\Services\SupplierSyncSourceArchive;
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
        $this->confirmedBaseline();
    }

    /** A journal already confirmed once by the operator: a proven application of the 01.12 price. */
    private function confirmedBaseline(): SupplierSyncRun
    {
        return SupplierSyncRun::query()->create(['command' => SyncChistyBeregCommand::COMMAND, 'status' => 'success', 'exit_code' => 0,
            'started_at' => '2026-12-01 06:00:00', 'finished_at' => '2026-12-01 06:01:00', 'context' => ['apply' => true, 'price_date' => '2026-12-01T03:28:00+00:00']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param int|array<string,int> $free free stock of 00142022, or free stock per article */
    private function workbook(int|array $free, ?string $priceAt = null): string
    {
        $priceAt = Carbon::parse($priceAt ?? now())->getTimestamp();
        $free = is_int($free) ? ['00142022' => $free, '00142023' => 5] : $free;
        $rows = [];
        foreach ($free as $article => $value) {
            $rows[] = [null, (string) $article, 'Баки', null, 'Кронштейн '.$article, 'кррб-'.$article, 'шт.', null, $value + 2, 2, $value, 12.7, 14.54];
        }
        $book = new Spreadsheet;
        // The price date as the supplier's 1C export writes it into the workbook properties.
        $book->getProperties()->setCreated($priceAt)->setModified($priceAt);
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
        $a = $this->accept($this->workbook(14, '2026-12-08 03:30:00'));
        $bPath = $this->workbook(9, '2026-12-09 03:30:00');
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
        Carbon::setTestNow('2026-12-09 06:00:00');
        $aPath = $this->workbook($aFree); // price date 09.12 09:00 Minsk
        $a = hash_file('sha256', $aPath);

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

    public function test_yesterdays_file_after_todays_was_applied_is_not_applied_automatically(): void
    {
        Carbon::setTestNow('2026-12-09 06:00:00');
        $this->accept($this->workbook(9, '2026-12-09 03:28:00')); // today's price
        $this->scheduled();
        $this->assertSame(9, $this->free());

        // Yesterday's export uploaded later: a newer upload time, an older price date.
        Carbon::setTestNow('2026-12-09 08:00:00');
        $this->accept($this->workbook(14, '2026-12-08 03:28:00'));
        Carbon::setTestNow('2026-12-10 06:00:00');
        $output = $this->scheduled();
        $this->assertStringContainsString('metric.chisty_bereg.price_date=2026-12-08T06:28', $output);
        $this->assertStringContainsString('metric.chisty_bereg.new_file=0', $output);
        $this->assertSame('skipped', $this->lastRun()->status);
        $this->assertSame('Файл старше применённого: прайс от 08.12.2026 06:28, применён прайс от 09.12.2026 06:28', $this->lastRun()->context['skip_reason']);
        $this->assertSame(9, $this->free());
        $status = app(SupplierPriceFileStatus::class)->forSupplier($this->supplier);
        $this->assertSame(SupplierPriceFileStatus::OLDER, $status['state']);
        $this->assertStringContainsString('старше применённого', app(SupplierPriceFileStatus::class)->describe($status));
    }

    public function test_a_file_without_a_reliable_price_date_is_not_applied_automatically(): void
    {
        Carbon::setTestNow('2026-12-09 06:00:00');
        $this->accept($this->workbook(14, '1999-01-01 00:00:00')); // an implausible workbook date
        $output = $this->scheduled();
        $this->assertStringContainsString('metric.chisty_bereg.price_date=unknown', $output);
        $this->assertSame('Дата прайса в файле не определена — автоматически не применяется', $this->lastRun()->context['skip_reason']);
        $this->assertNull($this->free());
        $this->assertSame(SupplierPriceFileStatus::UNDATED, app(SupplierPriceFileStatus::class)->forSupplier($this->supplier)['state']);

        // An empty «xls» has no workbook properties at all.
        $empty = tempnam(sys_get_temp_dir(), 'cb');
        $this->assertNull(ChistyBeregPriceList::priceDate($empty));
        @unlink($empty);
    }

    /** What the operator runs once, through `php artisan`, with the verified original: a manual application. */
    private function operatorConfirms(string $verifiedOriginal): string
    {
        $input = new ArrayInput(['--apply' => true, '--file' => $verifiedOriginal], new InputDefinition([
            new InputOption('file', null, InputOption::VALUE_REQUIRED), new InputOption('apply'), new InputOption('if-new')]));
        $journal = app(SupplierSyncJournalRecorder::class);
        $journal->start(SyncChistyBeregCommand::COMMAND, $input);
        $code = Artisan::call(SyncChistyBeregCommand::COMMAND, ['--apply' => true, '--file' => $verifiedOriginal]);
        $output = Artisan::output();
        $journal->finish(SyncChistyBeregCommand::COMMAND, $code);

        return $output;
    }

    public function test_unknown_journal_does_not_let_yesterdays_file_overwrite_todays_stock(): void
    {
        SupplierSyncRun::query()->delete(); // the old journal, before this change
        Carbon::setTestNow('2026-12-09 06:00:00');
        $todayPath = $this->workbook(9, '2026-12-09 03:28:00');
        $yesterdayPath = $this->workbook(14, '2026-12-08 03:28:00');
        // Today's stock is in the offers (applied before the deploy).
        Artisan::call(SyncChistyBeregCommand::COMMAND, ['--apply' => true, '--file' => $todayPath]);
        $this->assertSame(9, $this->free());
        $offers = fn () => SupplierProduct::query()->where('supplier_id', $this->supplier->id)->orderBy('id')->get()->map->getAttributes()->all();
        $prices = fn () => Product::query()->orderBy('id')->pluck('price', 'id')->all();

        // Old successful run without the apply mark, its archive no longer readable …
        $old = SupplierSyncRun::query()->create(['command' => SyncChistyBeregCommand::COMMAND, 'status' => 'success', 'exit_code' => 0,
            'started_at' => now(), 'finished_at' => now(), 'context' => []]);
        app(SupplierSyncSourceArchive::class)->archive($old, $todayPath, 'latest.xls');
        Storage::disk('local')->delete($old->fresh()->source_file_path);
        // … and a newer legacy dry run without the apply mark whose archive (yesterday's file) is readable.
        $dry = SupplierSyncRun::query()->create(['command' => SyncChistyBeregCommand::COMMAND, 'status' => 'success', 'exit_code' => 0,
            'started_at' => now()->addMinute(), 'finished_at' => now()->addMinute(), 'context' => []]);
        app(SupplierSyncSourceArchive::class)->archive($dry, $yesterdayPath, 'latest.xls');
        $this->assertNull(SyncChistyBeregCommand::appliedPriceDate()); // a dry run is no proof of the stock

        // Yesterday's file is uploaded: the scheduled run skips it with a clear reason and writes nothing.
        Carbon::setTestNow('2026-12-09 08:00:00');
        $this->accept($yesterdayPath);
        $beforeOffers = $offers();
        $beforePrices = $prices();
        Carbon::setTestNow('2026-12-10 06:00:00');
        $output = $this->scheduled();
        $this->assertStringContainsString('metric.chisty_bereg.new_file=0', $output);
        $this->assertSame('skipped', $this->lastRun()->status);
        $this->assertStringStartsWith('Дата последнего применения не подтверждена журналом — автоматически не применяется', $this->lastRun()->context['skip_reason']);
        $this->assertStringContainsString('--apply --file=<проверенный оригинал>', $this->lastRun()->context['skip_reason']);
        $this->assertSame($beforeOffers, $offers());
        $this->assertSame($beforePrices, $prices());
        $this->assertSame(9, $this->free());
        $this->assertSame(SupplierPriceFileStatus::UNCONFIRMED, app(SupplierPriceFileStatus::class)->forSupplier($this->supplier)['state']);
        // Today's file is not applied automatically either until the operator confirms.
        $this->accept($todayPath);
        Carbon::setTestNow('2026-12-10 06:30:00');
        $this->scheduled();
        $this->assertStringStartsWith('Дата последнего применения не подтверждена', $this->lastRun()->context['skip_reason']);

        // One-time operator confirmation with the verified original (today's export).
        Carbon::setTestNow('2026-12-10 07:00:00');
        $this->assertStringContainsString('metric.chisty_bereg.price_date=2026-12-09T06:28', $this->operatorConfirms($todayPath));
        $this->assertSame(['apply' => true, 'price_date' => '2026-12-09T03:28:00+00:00'], collect($this->lastRun()->context)->only(['apply', 'price_date'])->all());
        $this->assertEquals(Carbon::parse('2026-12-09 03:28:00'), SyncChistyBeregCommand::appliedPriceDate());
        $this->assertSame(9, $this->free());

        // From now on the scheduled run decides by itself: yesterday's file is older → skipped; today's → already applied.
        $this->accept($yesterdayPath);
        Carbon::setTestNow('2026-12-11 06:00:00');
        $this->scheduled();
        $this->assertStringStartsWith('Файл старше применённого', $this->lastRun()->context['skip_reason']);
        $this->assertSame(9, $this->free());
        $this->accept($todayPath);
        Carbon::setTestNow('2026-12-11 06:30:00');
        $this->scheduled();
        $this->assertSame('Этот файл уже применён', $this->lastRun()->context['skip_reason']);
    }

    public function test_a_proven_application_with_a_readable_archive_gives_the_date_and_without_it_none(): void
    {
        SupplierSyncRun::query()->delete();
        Carbon::setTestNow('2026-12-09 06:00:00');
        $path = $this->workbook(9, '2026-12-09 03:28:00');
        $run = SupplierSyncRun::query()->create(['command' => SyncChistyBeregCommand::COMMAND, 'status' => 'success', 'exit_code' => 0,
            'started_at' => now(), 'finished_at' => now(), 'context' => ['apply' => true]]);
        app(SupplierSyncSourceArchive::class)->archive($run, $path, 'latest.xls');
        $this->assertEquals(Carbon::parse('2026-12-09 03:28:00'), SyncChistyBeregCommand::appliedPriceDate());
        Storage::disk('local')->delete($run->fresh()->source_file_path);
        $this->assertNull(SyncChistyBeregCommand::appliedPriceDate());
    }

    public function test_temporary_copies_are_removed_after_applied_and_skipped_runs(): void
    {
        $temporary = fn (): array => glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'bereg*') ?: [];
        $before = $temporary();
        Carbon::setTestNow('2026-12-09 06:00:00');
        $this->accept($this->workbook(14, '2026-12-09 03:28:00'));
        $this->scheduled(); // applied
        $this->scheduled(); // skipped: same file
        Artisan::call(SyncChistyBeregCommand::COMMAND); // dry run
        $this->assertSame($before, $temporary());
    }
}
