<?php

namespace Tests\Feature;

use App\Console\Commands\SyncChistyBeregCommand;
use App\Jobs\Suppliers\ApplyBeregMailStock;
use App\Models\CrmMailAssessment;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\Supplier;
use App\Models\SupplierMailProfile;
use App\Models\SupplierProduct;
use App\Models\SupplierSyncRun;
use App\Services\OfficeAssistant\MailMeaning;
use App\Services\Suppliers\BeregMailStockImport;
use App\Services\Suppliers\ChistyBeregPriceList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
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
            'mail_intent.bereg_stock_mailboxes' => ['zakupki@kotlov.test']]);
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
    private function workbook(array $free, string $priceAt, array $price = [], bool $dropFree = false): string
    {
        $header = ['Код', 'Категория', 'Бренд', 'Номенклатура', 'Код производителя', 'Единица измерения', 'Кол-во в упаковке', 'Остаток', 'Резерв', 'Свободно', 'Цена ОПТ с НДC, BYN', 'РРЦ с НДС, BYN'];
        if ($dropFree) {
            $header[9] = 'Прочее';
        }
        $rows = [];
        foreach ($free as $article => $value) {
            $rows[] = [null, (string) $article, 'Баки', null, 'Кронштейн '.$article, 'кррб-'.$article, 'шт.', null, $value + 2, 2, $value, $price[$article] ?? 12.7, 14.54];
        }
        $book = new Spreadsheet;
        $book->getProperties()->setCreated(Carbon::parse($priceAt)->getTimestamp())->setModified(Carbon::parse($priceAt)->getTimestamp());
        $book->getActiveSheet()->setTitle('Иерархия')->fromArray([['Отчет']]);
        $book->createSheet()->setTitle('Список')->fromArray([[null, 'Отчет'], [], [null, ...$header], ...$rows]);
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

    /** The existing ingest step records the meaning; the queued job then runs on the assistant queue. */
    private function receive(CrmMailMessage $message): array
    {
        app(MailMeaning::class)->record($message);
        Queue::assertPushedOn('office-assistant', ApplyBeregMailStock::class, fn ($job) => $job->messageId === $message->id);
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
        Queue::assertNotPushed(ApplyBeregMailStock::class, fn ($job) => $job->messageId === $off->id);
        $this->assertSame(['state' => 'disabled'], app(BeregMailStockImport::class)->run($off));
    }
}
