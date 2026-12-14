<?php

namespace Tests\Feature;

use App\Console\Commands\SyncChistyBeregCommand;
use App\Jobs\Suppliers\ApplyBeregMailStock;
use App\Models\Category;
use App\Models\CrmCounterparty;
use App\Models\CrmMailAssessment;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierMailProfile;
use App\Models\SupplierProduct;
use App\Models\SupplierSyncRun;
use App\Services\CrmMail\ImapMailboxSynchronizer;
use App\Services\OfficeAssistant\MailMeaning;
use App\Services\Suppliers\BeregMailStockImport;
use App\Services\Suppliers\ChistyBeregPriceList;
use App\Services\SupplierSyncJournalRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\FakeImap;
use Tests\TestCase;

/** From the letter to the journal: the assistant hands the daily XLS to the standard import. */
class BeregMailStockImportTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    private CrmMailbox $box;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Storage::fake('local');
        Carbon::setTestNow('2026-12-09 05:00:00'); // 08:00 Minsk
        $this->supplier = Supplier::query()->where('code', 'chisty_bereg')->firstOrFail();
        $this->supplier->update(['is_active' => true]);
        $this->box = CrmMailbox::create(['name' => 'Закупки', 'email' => 'zakupki@kotlov.test', 'username' => 'fixture', 'is_enabled' => true]);
        SupplierMailProfile::create(['supplier_id' => $this->supplier->id, 'settings' => ['sender_emails' => ['ex@bereg.by']]]);
        config(['mail_intent.enabled' => true, 'mail_intent.bereg_stock_import' => true, 'mail_intent.automatic_price_updates' => false,
            'mail_intent.bereg_stock_mailboxes' => ['zakupki@kotlov.test'], 'office_assistant.enabled' => true]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
        // The journal confirmed once by the operator: a proven application of the 01.12 price.
        SupplierSyncRun::query()->create(['command' => SyncChistyBeregCommand::COMMAND, 'status' => 'success', 'exit_code' => 0,
            'started_at' => '2026-12-01 06:00:00', 'finished_at' => '2026-12-01 06:01:00', 'context' => ['apply' => true, 'price_date' => '2026-12-01T03:28:00+00:00']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string,int> $free */
    private function workbook(array $free, string $priceAt, array $price = [], bool $dropFree = false, array $rrc = [], array $cells = []): string
    {
        $header = ['Код', 'Категория', 'Бренд', 'Номенклатура', 'Код производителя', 'Единица измерения', 'Кол-во в упаковке', 'Остаток', 'Резерв', 'Свободно', 'Цена ОПТ с НДC, BYN', 'РРЦ с НДС, BYN'];
        if ($dropFree) {
            $header[9] = 'Прочее';
        }
        $rows = [];
        foreach ($free as $article => $value) {
            // $cells overrides cells by column index: 8 Остаток, 9 Резерв, 10 Свободно, 11 ОПТ, 12 РРЦ (null = empty cell).
            $rows[] = array_replace([null, (string) $article, 'Баки', null, 'Кронштейн '.$article, 'кррб-'.$article, 'шт.', null, $value + 2, 2, $value, $price[$article] ?? 12.7, $rrc[$article] ?? 14.54], $cells[$article] ?? []);
        }
        $book = new Spreadsheet;
        $book->getProperties()->setCreated(Carbon::parse($priceAt)->getTimestamp())->setModified(Carbon::parse($priceAt)->getTimestamp());
        $book->getActiveSheet()->setTitle('Иерархия')->fromArray([['Отчет']]);
        $book->createSheet()->setTitle('Список')->fromArray([[null, 'Отчет'], [], [null, ...$header], ...$rows], null, 'A1', true); // strict: an explicit 0 is written, null stays empty
        $path = tempnam(sys_get_temp_dir(), 'cbm');
        (new Xls($book))->save($path);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    /** A letter as the existing IMAP ingest stores it: the original attachment under crm-mail-attachments. */
    private function letter(string $bytes, string $name, array $attributes = []): CrmMailMessage
    {
        $thread = CrmMailThread::create(['mailbox_id' => $this->box->id, 'thread_key' => uniqid('bereg', true), 'participant_email' => 'ex@bereg.by', 'subject' => 'Остатки', 'status' => 'new']);
        $path = 'crm-mail-attachments/incoming/'.$this->box->id.'/'.uniqid().'/01-'.$name;
        Storage::disk('local')->put($path, $bytes);

        return CrmMailMessage::create($attributes + ['thread_id' => $thread->id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming', 'from_email' => 'ex@bereg.by',
            'subject' => 'Остатки', 'text_body' => '', 'received_at' => now(), 'attachments_count' => 1,
            'metadata' => ['attachments' => [['name' => $name, 'path' => $path, 'mime_type' => 'application/vnd.ms-excel', 'size' => strlen($bytes), 'stored' => true, 'error' => null]]]]);
    }

    /** The ingest records the meaning and queues the letter on «supplier-mail»; the queued job then runs. */
    private function receive(CrmMailMessage $message): array
    {
        app(MailMeaning::class)->record($message);
        $this->assertTrue(app(BeregMailStockImport::class)->queue($message));
        Queue::assertPushedOn(ApplyBeregMailStock::QUEUE, ApplyBeregMailStock::class, fn ($job) => $job->messageId === $message->id);
        (new ApplyBeregMailStock($message->id))->handle(app(BeregMailStockImport::class));

        return CrmMailAssessment::query()->where('message_id', $message->id)->firstOrFail()->payload['stock_import'];
    }

    private function stock(): array
    {
        return SupplierProduct::query()->where('supplier_id', $this->supplier->id)->orderBy('supplier_article')->pluck('stock_quantity', 'supplier_article')->all();
    }

    private function runs(): int
    {
        return SupplierSyncRun::query()->where('command', SyncChistyBeregCommand::COMMAND)->count();
    }

    public function test_new_daily_file_is_applied_by_the_standard_import_and_the_assistant_sees_the_result(): void
    {
        Carbon::setTestNow('2026-12-08 05:00:00');
        $first = $this->receive($this->letter($this->workbook(['00142022' => 10, '00142023' => 5, '00142024' => 7], '2026-12-08 03:28:00'), 'Остатки и цены Чистого берега на 08122026.xls'));
        $this->assertSame('applied', $first['state']);
        $this->assertSame(3, $first['processed']);

        // Next morning: one stock changes, one purchase price changes, one row is unchanged.
        Carbon::setTestNow('2026-12-09 05:00:00');
        $result = $this->receive($this->letter($this->workbook(['00142022' => 14, '00142023' => 5, '00142024' => 7], '2026-12-09 03:28:00', ['00142023' => 13.1]), 'Остатки и цены Чистого берега на 09122026.xls'));

        $this->assertSame('applied', $result['state']);
        $this->assertFalse($result['exception']);
        $this->assertSame(3, $result['processed']);
        $this->assertSame(1, $result['stock_changes']);
        $this->assertSame(1, $result['purchase_price_changes']);
        $this->assertSame(0, $result['errors']);
        $this->assertSame(['00142022' => 14, '00142023' => 5, '00142024' => 7], $this->stock());
        $run = SupplierSyncRun::query()->findOrFail($result['run_id']);
        $this->assertSame('success', $run->status);
        $this->assertTrue($run->context['apply']);
        $this->assertSame('2026-12-09T03:28:00+00:00', $run->context['price_date']);
        $this->assertSame('ai_order_manager', $run->context['actor']);
        $this->assertSame('Остатки и цены Чистого берега на 09122026.xls', $run->context['mail_attachment']);
        $this->assertSame($result['sha256'], $run->source_file_sha256);
        // The card shows the applied file; nobody is asked.
        $this->assertSame($result['sha256'], hash_file('sha256', ChistyBeregPriceList::storedPath()));
        $this->assertFalse((bool) CrmMailAssessment::query()->where('message_id', $run->context['mail_message_id'])->value('action_required'));
        Mail::assertNothingSent();
    }

    public function test_repeat_of_the_message_or_of_the_version_imports_nothing(): void
    {
        $bytes = $this->workbook(['00142022' => 14], '2026-12-09 03:28:00');
        $message = $this->letter($bytes, 'Остатки и цены Чистого берега на 09122026.xls');
        $this->receive($message);
        $runs = $this->runs();
        $offers = SupplierProduct::query()->orderBy('id')->get()->map->getAttributes()->all();

        // The same message again (job retried): no second import.
        $again = app(BeregMailStockImport::class)->run($message);
        $this->assertSame('applied', $again['state']);
        $this->assertArrayHasKey('repeat_of_run_id', $again);
        $this->assertSame($runs, $this->runs());

        // The same version in another letter: the standard import skips it, not an exception.
        $result = $this->receive($this->letter($bytes, 'Остатки и цены Чистого берега на 09122026.xls'));
        $this->assertSame('already_applied', $result['state']);
        $this->assertFalse($result['exception']);
        $this->assertSame($offers, SupplierProduct::query()->orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_older_file_is_skipped_and_handed_to_a_person(): void
    {
        $this->receive($this->letter($this->workbook(['00142022' => 9], '2026-12-09 03:28:00'), 'Остатки и цены Чистого берега на 09122026.xls'));
        Carbon::setTestNow('2026-12-09 07:00:00');
        $result = $this->receive($this->letter($this->workbook(['00142022' => 14], '2026-12-08 03:28:00'), 'Остатки и цены Чистого берега на 08122026.xls'));

        $this->assertSame('skipped', $result['state']);
        $this->assertTrue($result['exception']);
        $this->assertStringStartsWith('Файл старше применённого', $result['reason']);
        $this->assertSame(['00142022' => 9], $this->stock());
        $this->assertTrue((bool) CrmMailAssessment::query()->latest('id')->value('action_required'));
    }

    public function test_incorrect_letters_never_reach_the_import(): void
    {
        $valid = $this->workbook(['00142022' => 14], '2026-12-09 03:28:00');
        $cases = [
            'sender' => [$this->letter($valid, 'Остатки и цены Чистого берега на 09122026.xls', ['from_email' => 'noreply@bereg-fake.by']), null],
            'name date' => [$this->letter($valid, 'Остатки и цены Чистого берега на 10122026.xls'), 'не совпадает с датой выгрузки'],
            'schema' => [$this->letter($this->workbook(['00142022' => 14], '2026-12-09 03:28:00', dropFree: true), 'Остатки и цены Чистого берега на 09122026.xls'), 'Нет колонок: Свободно'],
            'undated' => [$this->letter($this->workbook(['00142022' => 14], '1999-01-01 00:00:00'), 'Остатки и цены Чистого берега на 09122026.xls'), 'нет даты выгрузки'],
        ];
        foreach ($cases as $label => [$message, $reason]) {
            app(MailMeaning::class)->record($message);
            $result = app(BeregMailStockImport::class)->run($message);
            $this->assertSame('exception', $result['state'], $label);
            $this->assertTrue($result['exception'], $label);
            if ($reason) {
                $this->assertStringContainsString($reason, $result['reason'], $label);
            }
        }
        // A sender outside the profile is not even queued; nothing was imported for any of them.
        $this->assertFalse(app(BeregMailStockImport::class)->queue($cases['sender'][0]));
        Queue::assertNotPushed(ApplyBeregMailStock::class, fn ($job) => $job->messageId === $cases['sender'][0]->id);
        $this->assertSame(1, $this->runs());
        $this->assertSame([], $this->stock());

        // Another mailbox than the allowed one.
        $other = CrmMailbox::create(['name' => 'Личный', 'email' => 'person@kotlov.test', 'username' => 'p', 'is_enabled' => true]);
        $message = $this->letter($valid, 'Остатки и цены Чистого берега на 09122026.xls', ['mailbox_id' => $other->id]);
        $this->assertStringContainsString('не разрешён', app(BeregMailStockImport::class)->run($message)['reason']);
    }

    public function test_failed_import_is_an_exception_and_the_next_letter_retries_the_version(): void
    {
        $bytes = $this->workbook(['00142022' => 14, '00142023' => 5], '2026-12-09 03:28:00');
        SupplierProduct::saving(function (SupplierProduct $offer): void {
            if ($offer->supplier_article === '00142023' && app()->bound('test.fail-row')) {
                throw new \RuntimeException('row write failed');
            }
        });
        app()->instance('test.fail-row', true);
        $result = $this->receive($this->letter($bytes, 'Остатки и цены Чистого берега на 09122026.xls'));
        app()->forgetInstance('test.fail-row');

        $this->assertSame('failed', $result['state']);
        $this->assertTrue($result['exception']);
        $this->assertSame(1, $result['errors']);
        $this->assertSame('failed', SupplierSyncRun::query()->findOrFail($result['run_id'])->status);
        // A failed version is not «already applied»: the same file in the next letter is applied.
        $retry = $this->receive($this->letter($bytes, 'Остатки и цены Чистого берега на 09122026.xls'));
        $this->assertSame('applied', $retry['state']);
        $this->assertSame(['00142022' => 14, '00142023' => 5], $this->stock());
    }

    public function test_busy_import_is_retried_later_and_disabled_flag_queues_nothing(): void
    {
        $message = $this->letter($this->workbook(['00142022' => 14], '2026-12-09 03:28:00'), 'Остатки и цены Чистого берега на 09122026.xls');
        $lock = Cache::lock(SyncChistyBeregCommand::APPLY_LOCK, 600);
        $this->assertTrue($lock->get());
        $this->assertSame('busy', app(BeregMailStockImport::class)->run($message)['state']);
        $lock->release();
        $this->assertSame('applied', app(BeregMailStockImport::class)->run($message)['state']);

        config(['mail_intent.bereg_stock_import' => false]);
        $off = $this->letter($this->workbook(['00142022' => 3], '2026-12-09 04:00:00'), 'Остатки и цены Чистого берега на 09122026.xls');
        app(MailMeaning::class)->record($off);
        $this->assertFalse(app(BeregMailStockImport::class)->queue($off));
        Queue::assertNotPushed(ApplyBeregMailStock::class, fn ($job) => $job->messageId === $off->id);
        $this->assertSame(['state' => 'disabled'], app(BeregMailStockImport::class)->run($off));
    }

    /** @return array<string,int> 40 articles in stock, as a full daily file lists them. */
    private function articles(int $from = 0, int $count = 40): array
    {
        $free = [];
        for ($i = $from; $i < $from + $count; $i++) {
            $free[sprintf('0014%04d', $i)] = 3 + $i % 7;
        }

        return $free;
    }

    private function offers(): array
    {
        return SupplierProduct::query()->orderBy('id')->get()->map(fn ($offer) => collect($offer->getAttributes())->except(['updated_at'])->all())->all();
    }

    /** The 09:00 schedule in another process: its own journal, as `php artisan` gives it. */
    private function scheduled(): SupplierSyncRun
    {
        $outer = app(SupplierSyncJournalRecorder::class);
        app()->instance(SupplierSyncJournalRecorder::class, $journal = app()->build(SupplierSyncJournalRecorder::class));
        try {
            $journal->start(SyncChistyBeregCommand::COMMAND, new ArrayInput(['--apply' => true, '--if-new' => true], new InputDefinition([
                new InputOption('file', null, InputOption::VALUE_REQUIRED),
                new InputOption('apply'), new InputOption('if-new')])));
            $id = $journal->activeRunId(SyncChistyBeregCommand::COMMAND);
            $code = Artisan::call(SyncChistyBeregCommand::COMMAND, ['--apply' => true, '--if-new' => true], new BufferedOutput);
            $journal->finish(SyncChistyBeregCommand::COMMAND, $code);
        } finally {
            app()->instance(SupplierSyncJournalRecorder::class, $outer);
        }

        return SupplierSyncRun::query()->findOrFail($id);
    }

    private function cardFile(string $bytes): void
    {
        Storage::disk('local')->put(ChistyBeregPriceList::FILE, $bytes);
    }

    public function test_fresh_truncated_file_with_right_columns_changes_nothing_and_a_full_file_applies_automatically(): void
    {
        Carbon::setTestNow('2026-12-08 05:00:00');
        $this->assertSame('applied', $this->receive($this->letter($this->workbook($this->articles(), '2026-12-08 03:28:00'), 'Остатки и цены Чистого берега на 08122026.xls'))['state']);
        $before = $this->offers();

        // Next morning the export broke off after 10 rows: right columns, right date, new hash.
        Carbon::setTestNow('2026-12-09 05:00:00');
        $truncated = $this->workbook(array_slice($this->articles(), 0, 10, true), '2026-12-09 03:28:00', ['00140001' => 99.9]);
        $result = $this->receive($this->letter($truncated, 'Остатки и цены Чистого берега на 09122026.xls'));
        $this->assertSame('incomplete', $result['state']);
        $this->assertTrue($result['exception']);
        $this->assertStringStartsWith('Файл неполный: 10 артикулов, в подтверждённом снимке', $result['reason']);
        $this->assertSame($before, $this->offers(), 'neither stock nor prices changed');
        $this->assertTrue((bool) CrmMailAssessment::query()->latest('id')->value('action_required'));
        // The schedule with the same file on the card does not apply it either.
        $this->cardFile($truncated);
        $this->assertSame('skipped', $this->scheduled()->status);
        $this->assertSame($before, $this->offers());

        // Within the norm: 2 of 40 articles sold out (5 %), one price changed — applied without anybody.
        Carbon::setTestNow('2026-12-09 07:00:00');
        $full = array_slice($this->articles(), 2, null, true);
        $result = $this->receive($this->letter($this->workbook($full, '2026-12-09 06:28:00', ['00140005' => 13.4]), 'Остатки и цены Чистого берега на 09122026.xls'));
        $this->assertSame('applied', $result['state']);
        $this->assertFalse($result['exception']);
        $this->assertSame(38, $result['processed']);
        $this->assertSame(1, $result['purchase_price_changes']);
        $this->assertSame(0, (int) SupplierProduct::query()->where('supplier_article', '00140000')->value('stock_quantity'));
        $this->assertFalse((bool) CrmMailAssessment::query()->latest('id')->value('action_required'));
    }

    public function test_more_than_the_allowed_share_vanished_is_incomplete(): void
    {
        $this->receive($this->letter($this->workbook($this->articles(), '2026-12-09 03:28:00'), 'Остатки и цены Чистого берега на 09122026.xls'));
        $before = $this->offers();
        Carbon::setTestNow('2026-12-09 07:00:00');
        // 3 of 40 gone (7.5 %) and 3 new ones: the row count alone (40/40) would pass.
        $result = $this->receive($this->letter($this->workbook($this->articles(3, 40), '2026-12-09 06:28:00'), 'Остатки и цены Чистого берега на 09122026.xls'));
        $this->assertSame('incomplete', $result['state']);
        $this->assertStringContainsString('пропали 3 из 40', $result['reason']);
        $this->assertSame($before, $this->offers());
    }

    public function test_mail_and_schedule_in_parallel_apply_same_bytes_once_and_the_journal_is_written_before_the_lock_is_released(): void
    {
        $bytes = $this->workbook($this->articles(), '2026-12-09 03:28:00');
        $this->cardFile($bytes); // the manager also uploaded the same file
        $lockHeldAtSuccess = null;
        // The journal writes the outcome with a query update: watch the statement itself.
        DB::listen(function ($query) use (&$lockHeldAtSuccess): void {
            if ($lockHeldAtSuccess === null && preg_match('/^update\s+[`"]?supplier_sync_runs[`"]?\s/i', $query->sql) === 1 && in_array('success', $query->bindings, true)) {
                $probe = Cache::lock(SyncChistyBeregCommand::APPLY_LOCK, 5);
                $lockHeldAtSuccess = ! $probe->get();
                if (! $lockHeldAtSuccess) {
                    $probe->release();
                }
            }
        });
        $during = null;
        SupplierProduct::saving(function () use (&$during): void {
            $during ??= $this->scheduled(); // the 09:00 run starts while the mail import is writing
        });

        $result = $this->receive($this->letter($bytes, 'Остатки и цены Чистого берега на 09122026.xls'));

        $this->assertSame('applied', $result['state']);
        $this->assertTrue($lockHeldAtSuccess, 'success is journalled while the lock is still held');
        $this->assertSame('skipped', $during->status);
        $this->assertSame('Идёт другой прогон применения', $during->context['skip_reason']);
        // Right after: the schedule sees these bytes as applied.
        $after = $this->scheduled();
        $this->assertSame('Этот файл уже применён', $after->context['skip_reason']);
        $sha = hash('sha256', $bytes);
        $this->assertSame(1, SupplierSyncRun::query()->where('status', 'success')->where('source_file_sha256', $sha)->count(), 'one application for the same bytes');
    }

    public function test_newer_upload_during_the_mail_import_is_not_overwritten_and_is_applied_next(): void
    {
        $mail = $this->workbook($this->articles(), '2026-12-09 03:28:00');
        $newer = $this->workbook($this->articles(), '2026-12-09 06:40:00', ['00140007' => 15.2]);
        $uploaded = false;
        SupplierProduct::saving(function () use (&$uploaded, $newer): void {
            if (! $uploaded) {
                $uploaded = true;
                ChistyBeregPriceList::store($this->tempFile($newer)); // the manager uploads a later file meanwhile
            }
        });

        $result = $this->receive($this->letter($mail, 'Остатки и цены Чистого берега на 09122026.xls'));

        $this->assertSame('applied', $result['state']);
        $this->assertSame('newer_kept', $result['card_file']);
        $this->assertSame(hash('sha256', $newer), hash_file('sha256', ChistyBeregPriceList::storedPath()));
        Carbon::setTestNow('2026-12-09 07:00:00');
        $next = $this->scheduled();
        $this->assertSame('success', $next->status);
        $this->assertSame(hash('sha256', $newer), $next->source_file_sha256);
        $this->assertSame('15.2', (string) (float) SupplierProduct::query()->where('supplier_article', '00140007')->value('price'));
    }

    private function tempFile(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cbu').'.xls';
        file_put_contents($path, $bytes);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

    public function test_job_runs_on_its_own_connection_longer_than_the_import_and_is_not_held_by_the_global_pause(): void
    {
        $job = new ApplyBeregMailStock(1);
        $this->assertSame('supplier-mail', $job->connection);
        $this->assertSame('supplier-mail', $job->queue);
        $this->assertLessThan(config('queue.connections.supplier-mail.retry_after'), $job->timeout);
        $this->assertGreaterThan(config('queue.connections.database.retry_after'), $job->timeout, 'why the default connection is not used');

        $message = $this->letter($this->workbook($this->articles(), '2026-12-09 03:28:00'), 'Остатки и цены Чистого берега на 09122026.xls');
        app(MailMeaning::class)->record($message);
        $pilot = (array) DB::table('office_assistant_pilots')->where('id', 1)->first();

        // Paused assistant, another run holds the lock: released, not an exception; the pause stays.
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
        $lock = Cache::lock(SyncChistyBeregCommand::APPLY_LOCK, 600);
        $lock->get();
        $job = (new ApplyBeregMailStock($message->id))->withFakeQueueInteractions();
        $job->handle(app(BeregMailStockImport::class));
        $job->assertReleased(ApplyBeregMailStock::RETRY_SECONDS);
        $this->assertFalse((bool) CrmMailAssessment::query()->where('message_id', $message->id)->value('action_required'));
        $lock->release();

        // Free, still paused: applied once; the pilot's five-letter limit and the pause are untouched.
        $job = (new ApplyBeregMailStock($message->id))->withFakeQueueInteractions();
        $job->handle(app(BeregMailStockImport::class));
        $job->assertNotReleased();
        $this->assertSame('applied', CrmMailAssessment::query()->where('message_id', $message->id)->firstOrFail()->payload['stock_import']['state']);
        $this->assertEquals($pilot, (array) DB::table('office_assistant_pilots')->where('id', 1)->first());
        $this->assertTrue((bool) DB::table('office_assistant_controls')->where('id', 1)->value('paused'));
        $this->assertGreaterThan(now()->addHours(5), $job->retryUntil());

        // Gave up (crash or busy past retryUntil): a person gets it.
        $other = $this->letter($this->workbook($this->articles(), '2026-12-09 04:00:00'), 'Остатки и цены Чистого берега на 09122026.xls');
        app(MailMeaning::class)->record($other);
        (new ApplyBeregMailStock($other->id))->failed(new \RuntimeException('timeout'));
        $this->assertTrue((bool) CrmMailAssessment::query()->where('message_id', $other->id)->value('action_required'));
    }

    /**
     * The whole path from the mailbox while the assistant is paused and the classifier is off (as on the live site):
     * the letter is stored once, queued once on «supplier-mail» and applied once by the standard import; no assistant
     * case, no classifier assessment, no lead and no «customer waiting» thread. A repeated, an older and a truncated
     * file arrive the same way and change nothing.
     */
    public function test_paused_assistant_still_imports_the_supplier_letter_once_from_imap_and_starts_no_customer_work(): void
    {
        require_once base_path('tests/Support/FakeImap.php');
        FakeImap::reset();
        config(['mail_intent.enabled' => false, 'office_assistant.mailbox_ids' => [$this->box->id], 'office_assistant.start_at' => '2026-01-01']);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
        $this->box->forceFill(['imap_host' => 'imap.fake-mailbox.invalid', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'imap_folder' => 'INBOX',
            'password' => 'fake-imap-fixture', 'create_leads' => true])->save();
        $pilot = (array) DB::table('office_assistant_pilots')->where('id', 1)->first();
        $leads = CrmCounterparty::query()->count();
        $sync = function (): void {
            app(ImapMailboxSynchronizer::class)->sync($this->box->fresh());
            $this->assertGreaterThan(0, FakeImap::$opened, 'sync() must use the IMAP stub, not a real connection');
        };
        $handled = [];
        $work = function () use (&$handled): array {
            $results = [];
            foreach (Queue::pushed(ApplyBeregMailStock::class) as $job) {
                if (in_array($job->messageId, $handled, true)) {
                    continue;
                }
                $handled[] = $job->messageId;
                $this->assertSame([ApplyBeregMailStock::CONNECTION, ApplyBeregMailStock::QUEUE], [$job->connection, $job->queue]);
                $job = $job->withFakeQueueInteractions();
                $job->handle(app(BeregMailStockImport::class));
                $job->assertNotReleased();
                $results[] = CrmMailMessage::query()->findOrFail($job->messageId)->metadata['stock_import'];
            }

            return $results;
        };
        $name = 'Остатки и цены Чистого берега на 09122026.xls';
        $full = $this->workbook($this->articles(), '2026-12-09 03:28:00');

        // The daily letter and a customer letter in the same run.
        FakeImap::add(1, 'ex@bereg.by', 'Остатки', 'Остатки и цены во вложении.', now()->subMinutes(5), attachments: [[$name, $full]]);
        FakeImap::add(2, 'client@example.com', 'Нужен котёл', 'Подберите котёл на 20 кВт.', now()->subMinutes(4));
        $sync();
        $letter = CrmMailMessage::query()->where('imap_uid', 1)->sole();
        $this->assertSame($full, Storage::disk('local')->get($letter->metadata['attachments'][0]['path']), 'the original bytes are stored');
        Queue::assertPushed(ApplyBeregMailStock::class, 1);
        $this->assertSame([ApplyBeregMailStock::class], array_keys(Queue::pushedJobs()), 'no assistant, classifier or notification job');

        // The same mailbox read again: the stored letter is not queued a second time.
        $sync();
        Queue::assertPushed(ApplyBeregMailStock::class, 1);

        [$result] = $work();
        $this->assertSame('applied', $result['state']);
        $this->assertSame(40, $result['processed']);
        $this->assertSame(2, $this->runs(), 'one journal run for the letter next to the confirmed one');
        $this->assertSame(['ai_order_manager', $letter->id], [SupplierSyncRun::query()->findOrFail($result['run_id'])->context['actor'], SupplierSyncRun::query()->findOrFail($result['run_id'])->context['mail_message_id']]);
        $this->assertSame(40, SupplierProduct::query()->where('supplier_id', $this->supplier->id)->count());
        $offers = $this->offers();

        // A retried job for the same letter imports nothing.
        $this->assertArrayHasKey('repeat_of_run_id', app(BeregMailStockImport::class)->run($letter));
        $this->assertSame(2, $this->runs());

        // Customer work stayed asleep: no assessment, no assistant case, no lead from the supplier, not «waiting for an answer».
        $this->assertSame(0, CrmMailAssessment::query()->count());
        $this->assertSame(0, OfficeAssistantCase::query()->count());
        $this->assertSame($leads + 1, CrmCounterparty::query()->count(), 'a lead for the customer only');
        $thread = $letter->thread->fresh();
        $this->assertNull($thread->crm_counterparty_id);
        $this->assertNull($thread->sales_stage);
        $this->assertSame('new', $thread->status);
        // The customer letter is handled exactly as before.
        $customer = CrmMailMessage::query()->where('imap_uid', 2)->sole()->thread;
        $this->assertNotNull($customer->sales_stage, 'the customer letter opens a sale as before');
        $this->assertNotNull($customer->crm_counterparty_id);
        $this->assertTrue((bool) DB::table('office_assistant_controls')->where('id', 1)->value('paused'));
        $this->assertEquals($pilot, (array) DB::table('office_assistant_pilots')->where('id', 1)->first());

        // The same file in a new letter, an older file and a truncated file: queued, none applied.
        Carbon::setTestNow('2026-12-09 07:00:00');
        FakeImap::add(3, 'ex@bereg.by', 'Остатки (повтор)', '', now()->subMinutes(9), attachments: [[$name, $full]]);
        FakeImap::add(4, 'ex@bereg.by', 'Остатки', '', now()->subMinutes(8), attachments: [['Остатки и цены Чистого берега на 08122026.xls', $this->workbook($this->articles(), '2026-12-08 03:28:00')]]);
        FakeImap::add(5, 'ex@bereg.by', 'Остатки', '', now()->subMinutes(7), attachments: [[$name, $this->workbook(array_slice($this->articles(), 0, 10, true), '2026-12-09 06:28:00', ['00140001' => 99.9])]]);
        $sync();
        Queue::assertPushed(ApplyBeregMailStock::class, 4);
        $states = array_map(fn (array $r): array => [$r['state'], $r['exception']], $work());
        $this->assertSame([['already_applied', false], ['skipped', true], ['incomplete', true]], $states);
        $this->assertSame($offers, $this->offers(), 'neither stock nor prices changed');
        $this->assertSame(0, CrmMailAssessment::query()->count());
    }

    public function test_pilot_preview_does_not_queue_the_import(): void
    {
        $message = $this->letter($this->workbook($this->articles(), '2026-12-09 03:28:00'), 'Остатки и цены Чистого берега на 09122026.xls');
        app(MailMeaning::class)->record($message, previewOnly: true);
        Queue::assertNotPushed(ApplyBeregMailStock::class);
        $this->assertSame(1, $this->runs());
    }

    public function test_linked_card_gets_purchase_price_stock_and_a_held_card_only_a_retail_proposal(): void
    {
        $category = Category::query()->create(['name' => 'Баки', 'slug' => 'baki-test', 'is_active' => true]);
        $card = Product::query()->create(['category_id' => $category->id, 'name' => 'Кронштейн 00140005', 'slug' => 'kronshtein-00140005', 'price' => 10, 'requires_price_confirmation' => true, 'is_active' => true]);
        SupplierProduct::create(['supplier_id' => $this->supplier->id, 'supplier_article' => '00140005', 'product_id' => $card->id, 'match_status' => 'matched']);

        // Held for price confirmation: the import neither changes the price nor lifts the hold; a manager gets a proposal.
        Carbon::setTestNow('2026-12-08 05:00:00');
        $this->receive($this->letter($this->workbook($this->articles(), '2026-12-08 03:28:00'), 'Остатки и цены Чистого берега на 08122026.xls'));
        $this->assertSame(10.0, (float) $card->fresh()->price);
        $this->assertTrue((bool) $card->fresh()->requires_price_confirmation);
        $this->assertSame(['10.00', '14.54', $this->supplier->id], [$card->openRetailProposal->current_price, $card->openRetailProposal->proposed_price, $card->openRetailProposal->supplier_id]);

        // The manager confirmed the price; next day the purchase price, the stock and the РРЦ of the linked row change.
        Carbon::setTestNow('2026-12-09 05:00:00');
        $card->forceFill(['requires_price_confirmation' => false])->save();
        $result = $this->receive($this->letter($this->workbook([...$this->articles(), '00140005' => 9], '2026-12-09 03:28:00', ['00140005' => 13.1], rrc: ['00140005' => 16.9]), 'Остатки и цены Чистого берега на 09122026.xls'));

        $this->assertSame('applied', $result['state']);
        $this->assertSame(1, $result['purchase_price_changes']);
        $offer = SupplierProduct::query()->where('supplier_article', '00140005')->firstOrFail();
        $this->assertSame(13.1, (float) $offer->price_byn);
        $this->assertSame(9.0, (float) $offer->stock_quantity);
        $this->assertSame(16.9, (float) $offer->raw['retail']);
        $this->assertSame(16.9, (float) $card->fresh()->price, 'without a hold the price follows the minimum РРЦ');
        $this->assertFalse((bool) $card->fresh()->requires_price_confirmation);
        $this->assertNull($card->fresh()->openRetailProposal, 'the stale proposal is closed');
    }

    public function test_file_with_every_article_but_empty_required_numbers_is_rejected_before_any_write_and_an_explicit_zero_is_applied(): void
    {
        $this->receive($this->letter($this->workbook($this->articles(), '2026-12-09 03:28:00'), 'Остатки и цены Чистого берега на 09122026.xls'));
        $before = $this->offers();

        // All 40 articles, columns and dates are right; two rows have an empty «Свободно» / «Цена ОПТ».
        Carbon::setTestNow('2026-12-09 07:00:00');
        $blank = $this->workbook($this->articles(), '2026-12-09 06:28:00', cells: ['00140003' => [10 => null], '00140004' => [11 => '']]);
        $result = $this->receive($this->letter($blank, 'Остатки и цены Чистого берега на 09122026.xls'));
        $this->assertSame('invalid', $result['state']);
        $this->assertTrue($result['exception']);
        $this->assertStringStartsWith('Пустые обязательные числовые ячейки в 2 строках (первая: 00140003 — Свободно)', $result['reason']);
        $this->assertSame($before, $this->offers(), 'nothing written');
        $this->assertTrue((bool) CrmMailAssessment::query()->latest('id')->value('action_required'));

        // An explicit zero is data, and an empty «Резерв» is normal in real files: applied.
        Carbon::setTestNow('2026-12-09 08:00:00');
        $zero = $this->workbook($this->articles(), '2026-12-09 07:28:00', cells: ['00140003' => [10 => 0, 9 => null]]);
        $result = $this->receive($this->letter($zero, 'Остатки и цены Чистого берега на 09122026.xls'));
        $this->assertSame('applied', $result['state']);
        $this->assertSame(0.0, (float) SupplierProduct::query()->where('supplier_article', '00140003')->value('stock_quantity'));
    }
}
