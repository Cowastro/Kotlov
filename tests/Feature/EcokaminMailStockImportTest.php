<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\Pages\ViewCrmMailThread;
use App\Jobs\Suppliers\ApplyEcokaminMailStock;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CrmCounterparty;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OfficeAssistantCase;
use App\Models\Product;
use App\Models\ProductWarehouseStock;
use App\Models\Supplier;
use App\Models\SupplierMailBatch;
use App\Models\SupplierMailProfile;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\CrmMail\ImapMailboxSynchronizer;
use App\Services\EcokaminB2bOfferPublisher;
use App\Services\EcokaminWarehouseStockImporter;
use App\Services\Suppliers\EcokaminMailStockImport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\FakeImap;
use Tests\TestCase;

class EcokaminMailStockImportTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    private CrmMailbox $box;

    private User $actor;

    private SupplierMailProfile $profile;

    private array $products;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-11 12:00:00');
        Storage::fake('local');
        Http::preventStrayRequests();
        Mail::fake();
        config(['mail_intent.ecokamin_stock_import' => true, 'mail_intent.ecokamin_stock_mailboxes' => ['stock@example.test'],
            'mail_intent.ecokamin_stock_senders' => ['source@ecokamin.test']]);
        $this->actor = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->supplier = Supplier::updateOrCreate(['code' => 'sanbusinessgroup'], ['name' => 'Demo supplier', 'is_active' => true]);
        $category = Category::create(['name' => 'Demo', 'slug' => 'eco-stock-demo']);
        $brand = Brand::create(['name' => 'ЭкоКамин', 'slug' => 'ecokamin']);
        $this->products = [];
        foreach (['AA1' => 2, 'BB2' => 7, 'CC3' => 4, 'DD4' => 9] as $article => $qty) {
            $p = Product::create(['category_id' => $category->id, 'brand_id' => $brand->id, 'sku' => $article, 'slug' => 'eco-'.strtolower($article),
                'name' => 'Demo '.$article, 'unit' => 'шт', 'price' => 100, 'is_active' => true, 'is_archived' => false]);
            ProductWarehouseStock::create(['product_id' => $p->id, 'supplier_id' => $this->supplier->id, 'warehouse_code' => 'ecokamin-moscow',
                'warehouse_name' => 'Склад Москва', 'available_quantity' => $qty, 'as_of_date' => '2026-12-04', 'last_synced_at' => '2026-12-04 10:00:00']);
            $this->products[$article] = $p;
        }
        app(EcokaminB2bOfferPublisher::class)->sync();
        IntegrationProduct::where('product_id', $this->products['AA1']->id)->update(['price' => 71, 'price_byn' => 71]);
        $this->box = CrmMailbox::create(['name' => 'Demo shared', 'email' => 'stock@example.test', 'username' => 'demo', 'is_enabled' => true]);
        $this->profile = SupplierMailProfile::create(['supplier_id' => $this->supplier->id, 'automatic_updates' => false,
            'settings' => ['other_price_profile' => 'preserve', 'ecokamin_stock' => ['automatic' => true, 'approved_by' => $this->actor->id,
                'approved_at' => now()->toIso8601String(), 'min_rows' => 2, 'max_quantity_delta' => 50, 'watermark_date' => '2026-12-04']]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Exact real layout, synthetic values. Strict-null writes explicit zero as a numeric cell. */
    private function workbook(array $amounts, string $column = 'D', bool $truncate = false): string
    {
        $book = new Spreadsheet;
        $s = $book->getActiveSheet();
        foreach (['H' => 'В наличии', 'I' => 'В резерве', 'J' => 'Отгружается', 'K' => 'Доступно'] as $c => $name) {
            $s->setCellValue($c.'1', $name);
        }
        $s->setCellValue('A2', 'Артикул')->setCellValue($column.'2', 'Номенклатура')->setCellValue('G2', 'Ед. изм.');
        $s->setCellValue($column.'3', 'ПРОДУКЦИЯ ЭКОКАМИН')->setCellValue('K3', array_sum(array_map(fn ($n) => (float) $n, $amounts)));
        $i = 4;
        foreach ($amounts as $article => $amount) {
            $s->setCellValue('A'.$i, $article)->setCellValue($column.$i, 'Demo '.$article)->setCellValue('G'.$i, 'шт');
            if ($amount !== null) {
                $s->setCellValue('K'.$i, $amount);
            } else {
                $s->setCellValueExplicit('K'.$i, '#NULL!', DataType::TYPE_ERROR);
            }
            $i++;
        }
        if ($truncate) {
            $s->removeRow($i - 1);
        }
        $path = tempnam(sys_get_temp_dir(), 'eco');
        (new Xlsx($book))->save($path);
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    private function letter(string $bytes, string $name = 'остатки на 11.12.xlsx', array $attributes = []): CrmMailMessage
    {
        $thread = CrmMailThread::create(['mailbox_id' => $this->box->id, 'thread_key' => uniqid('eco', true), 'participant_email' => 'source@ecokamin.test', 'subject' => 'Stock', 'status' => 'new']);
        $path = 'crm-mail-attachments/incoming/'.$this->box->id.'/'.uniqid().'/01-'.$name;
        Storage::disk('local')->put($path, $bytes);

        return CrmMailMessage::create($attributes + ['mailbox_id' => $this->box->id, 'thread_id' => $thread->id, 'direction' => 'incoming',
            'from_email' => 'source@ecokamin.test', 'received_at' => now(), 'subject' => 'Stock', 'text_body' => '', 'attachments_count' => 1,
            'metadata' => ['attachments' => [['name' => $name, 'path' => $path, 'stored' => true]]]]);
    }

    private function stock(string $article): ProductWarehouseStock
    {
        return ProductWarehouseStock::where('product_id', $this->products[$article]->id)->where('warehouse_code', 'ecokamin-moscow')->firstOrFail();
    }

    public function test_partial_preserves_unknown_absent_own_warehouses_prices_and_rights_and_is_idempotent(): void
    {
        $local = ProductWarehouseStock::create(['product_id' => $this->products['AA1']->id, 'supplier_id' => $this->supplier->id,
            'warehouse_code' => 'local', 'warehouse_name' => 'Own', 'available_quantity' => 19]);
        $source = IntegrationSource::where('code', 'ecokamin_moscow')->firstOrFail();
        $sourceBefore = $source->getRawOriginal();
        $localBefore = $local->fresh()->getRawOriginal();
        $unknownBefore = $this->stock('BB2')->getRawOriginal();
        $missingBefore = $this->stock('DD4')->getRawOriginal();
        $message = $this->letter($this->workbook(['AA1' => 3, 'BB2' => null, 'CC3' => 0]));
        $service = app(EcokaminMailStockImport::class);
        $preview = $service->inspect($message);
        $this->assertSame(2, $preview['plan']['eligible']);
        $this->assertSame(0, $preview['plan']['will_zero']);
        $this->assertSame(1, $preview['plan']['would_zero_if_complete']); // unknown BB2 is protected, only absent DD4 is a candidate
        $result = $service->run($message);
        $this->assertSame('applied', $result['state']);
        $this->assertEquals(3, $this->stock('AA1')->available_quantity);
        $this->assertEquals(0, $this->stock('CC3')->available_quantity);
        $this->assertSame($unknownBefore, $this->stock('BB2')->getRawOriginal());
        $this->assertSame($missingBefore, $this->stock('DD4')->getRawOriginal());
        $this->assertSame($localBefore, $local->fresh()->getRawOriginal());
        $this->assertSame($sourceBefore, $source->fresh()->getRawOriginal());
        $this->assertEquals(100, $this->products['AA1']->fresh()->price);
        $this->assertEquals(71, IntegrationProduct::where('product_id', $this->products['AA1']->id)->value('price_byn'));
        $this->assertSame('preserve', $this->profile->fresh()->settings['other_price_profile']);
        $before = $this->stock('AA1')->getRawOriginal();
        Carbon::setTestNow(now()->addHour());
        $repeat = $this->letter($this->workbook(['AA1' => 3, 'BB2' => null, 'CC3' => 0])); // use exact bytes below for hash repeat
        $repeat->metadata = $message->metadata;
        $repeat->save();
        $this->assertSame('already_applied', $service->run($repeat)['state']);
        $this->assertSame($before, $this->stock('AA1')->getRawOriginal());
        $this->assertSame(1, SupplierMailBatch::count());
    }

    public function test_column_c_is_still_supported_and_full_apply_refuses_unknown_quantity(): void
    {
        $message = $this->letter($this->workbook(['AA1' => 5, 'BB2' => null], 'C'));
        $inspection = app(EcokaminMailStockImport::class)->inspect($message);
        $this->assertSame('C', $inspection['payload']['name_column']);
        $before = $this->stock('AA1')->getRawOriginal();
        try {
            app(EcokaminWarehouseStockImporter::class)->importPayload($inspection['payload']);
            $this->fail('full snapshot should reject blanks');
        } catch (\RuntimeException) {
            $this->assertSame($before, $this->stock('AA1')->getRawOriginal());
        }
    }

    public function test_old_same_date_changed_file_truncated_file_and_outlier_do_not_change_stock(): void
    {
        $service = app(EcokaminMailStockImport::class);
        $this->assertSame('applied', $service->run($this->letter($this->workbook(['AA1' => 3, 'CC3' => 1])))['state']);
        $before = $this->stock('AA1')->getRawOriginal();
        foreach ([
            [$this->workbook(['AA1' => 4, 'CC3' => 1]), 'остатки на 04.12.xlsx'],
            [$this->workbook(['AA1' => 4, 'CC3' => 1]), 'остатки на 11.12.xlsx'],
            [$this->workbook(['AA1' => 4, 'CC3' => 1], 'D', true), 'остатки на 11.12.xlsx'],
        ] as [$bytes, $name]) {
            $this->assertSame('blocked', $service->run($this->letter($bytes, $name))['state']);
            $this->assertSame($before, $this->stock('AA1')->getRawOriginal());
        }
        $this->profile->refresh();
        $settings = $this->profile->settings;
        $settings['ecokamin_stock']['watermark_date'] = '2026-12-04';
        $this->profile->update(['settings' => $settings]);
        $this->assertSame('blocked', $service->run($this->letter($this->workbook(['AA1' => 999, 'CC3' => 1])))['state']);
        $this->assertSame($before, $this->stock('AA1')->getRawOriginal());
    }

    public function test_duplicate_target_and_ambiguous_article_are_skipped_not_last_row_wins(): void
    {
        $a = $this->products['AA1'];
        SupplierProduct::create(['supplier_id' => $this->supplier->id, 'product_id' => $a->id, 'supplier_article' => 'ALIAS', 'match_status' => 'matched']);
        SupplierProduct::create(['supplier_id' => $this->supplier->id, 'product_id' => $this->products['BB2']->id, 'supplier_article' => 'AA1', 'match_status' => 'matched']);
        $message = $this->letter($this->workbook(['AA1' => 4, 'ALIAS' => 5, 'CC3' => 0]));
        $plan = app(EcokaminMailStockImport::class)->inspect($message)['plan'];
        $this->assertSame('ambiguous', $plan['rows'][0]['reason']);
        SupplierProduct::where('supplier_article', 'AA1')->delete();
        $plan = app(EcokaminMailStockImport::class)->inspect($message)['plan'];
        $this->assertSame(1, $plan['duplicate_targets']);
        $before = $this->stock('AA1')->getRawOriginal();
        app(EcokaminMailStockImport::class)->run($message);
        $this->assertSame($before, $this->stock('AA1')->getRawOriginal());
    }

    public function test_wrong_sender_mailbox_disabled_switch_and_profile_cannot_queue_or_apply(): void
    {
        Queue::fake();
        $service = app(EcokaminMailStockImport::class);
        $good = $this->letter($this->workbook(['AA1' => 3, 'CC3' => 1]));
        $this->assertTrue($service->queue($good));
        Queue::assertPushedOn('supplier-mail', ApplyEcokaminMailStock::class);
        $wrong = $this->letter($this->workbook(['AA1' => 6, 'CC3' => 1]), attributes: ['from_email' => 'spoof@example.test']);
        $this->assertFalse($service->queue($wrong));
        config(['mail_intent.ecokamin_stock_mailboxes' => []]);
        $this->assertFalse($service->queue($good));
        config(['mail_intent.ecokamin_stock_mailboxes' => ['stock@example.test'], 'mail_intent.ecokamin_stock_import' => false]);
        $this->assertSame(['state' => 'disabled'], $service->run($good));
        $this->assertFalse($service->queue($good));
        $this->assertEquals(2, $this->stock('AA1')->available_quantity);
        $this->assertSame(0, SupplierMailBatch::count());
    }

    public function test_confirmed_complete_snapshot_uses_only_available_and_treats_blank_as_zero(): void
    {
        $settings = $this->profile->settings;
        $settings['ecokamin_stock']['blank_is_zero'] = true;
        $settings['ecokamin_stock']['full_snapshot'] = true;
        $this->profile->update(['settings' => $settings]);
        $this->stock('BB2')->update(['total_quantity' => 17, 'reserved_quantity' => 5, 'shipping_quantity' => 1]);
        $result = app(EcokaminMailStockImport::class)->run($this->letter($this->workbook(['AA1' => 3, 'BB2' => null, 'CC3' => -2])));
        $this->assertSame('applied', $result['state']);
        $this->assertEquals(0, $this->stock('BB2')->available_quantity);
        $this->assertEquals(17, $this->stock('BB2')->total_quantity);
        $this->assertEquals(5, $this->stock('BB2')->reserved_quantity);
        $this->assertEquals(1, $this->stock('BB2')->shipping_quantity);
        $this->assertEquals(0, $this->stock('CC3')->available_quantity);
        $this->assertEquals(0, $this->stock('DD4')->available_quantity);
        $this->assertSame(1, $result['zeroed_missing']);
        $this->assertEquals(71, IntegrationProduct::where('product_id', $this->products['AA1']->id)->value('price_byn'));
    }

    public function test_manager_preview_action_is_read_only(): void
    {
        $message = $this->letter($this->workbook(['AA1' => 3, 'BB2' => null]));
        $before = $this->stock('AA1')->getRawOriginal();
        $this->actingAs($this->actor);
        $test = Livewire::test(ViewCrmMailThread::class, ['record' => $message->thread_id])
            ->assertActionVisible('previewEcokaminStock')->mountAction('previewEcokaminStock')->assertActionMounted('previewEcokaminStock');
        $html = $test->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('Частичный режим', $html);
        $this->assertStringContainsString('Количество не подтверждено', $html);
        $this->assertSame($before, $this->stock('AA1')->getRawOriginal());
        $this->assertSame(0, SupplierMailBatch::count());
    }

    public function test_profile_configuration_preserves_price_settings_and_cannot_rewind_actual_stock(): void
    {
        $this->artisan('crm:ecokamin-stock-profile', ['--actor' => $this->actor->id, '--baseline-date' => '2026-12-04',
            '--min-rows' => 100, '--max-quantity-delta' => 100, '--approve' => true, '--blank-is-zero' => true, '--full-snapshot' => true])
            ->assertExitCode(0);
        $profile = $this->profile->fresh();
        $this->assertSame('preserve', $profile->settings['other_price_profile']);
        $this->assertFalse($profile->automatic_updates);
        $this->assertFalse($profile->settings['ecokamin_stock']['automatic']);
        $this->assertTrue($profile->settings['ecokamin_stock']['blank_is_zero']);
        $this->stock('AA1')->update(['as_of_date' => '2026-12-11']);
        $before = $profile->getRawOriginal();
        $this->artisan('crm:ecokamin-stock-profile', ['--actor' => $this->actor->id, '--baseline-date' => '2026-12-04',
            '--min-rows' => 100, '--max-quantity-delta' => 100, '--approve' => true])->assertExitCode(2);
        $this->assertSame($before, $profile->fresh()->getRawOriginal());
    }

    public function test_unit_mismatch_and_revoked_profile_do_not_apply_or_renew_freshness(): void
    {
        $this->products['AA1']->update(['unit' => 'м']);
        $message = $this->letter($this->workbook(['AA1' => 3, 'CC3' => 1]));
        $before = $this->stock('AA1')->getRawOriginal();
        $this->assertSame('unit_mismatch', app(EcokaminMailStockImport::class)->inspect($message)['plan']['rows'][0]['reason']);
        app(EcokaminMailStockImport::class)->run($message);
        $this->assertSame($before, $this->stock('AA1')->getRawOriginal());
        $this->actor->update(['is_active' => false]);
        $this->assertSame('blocked', app(EcokaminMailStockImport::class)->run($message)['state']);
        $this->assertSame($before, $this->stock('AA1')->getRawOriginal());
    }

    public function test_failed_stock_publication_rolls_back_all_stock_and_batch_writes(): void
    {
        IntegrationSource::where('code', 'ecokamin_moscow')->update(['is_active' => false]);
        $before = $this->stock('AA1')->getRawOriginal();
        $message = $this->letter($this->workbook(['AA1' => 3, 'CC3' => 1]));
        $this->assertSame('blocked', app(EcokaminMailStockImport::class)->run($message)['state']);
        $this->assertSame($before, $this->stock('AA1')->getRawOriginal());
        $this->assertSame(0, SupplierMailBatch::count());
    }

    public function test_imap_persists_original_and_queues_once_without_lead_or_resuming_assistant(): void
    {
        require_once base_path('tests/Support/FakeImap.php');
        FakeImap::reset();
        Queue::fake();
        config(['mail_intent.enabled' => false]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
        $this->box->forceFill(['imap_host' => 'imap.fake-mailbox.invalid', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_folder' => 'INBOX', 'password' => 'synthetic-only', 'create_leads' => true])->save();
        $bytes = $this->workbook(['AA1' => 3, 'CC3' => 1]);
        FakeImap::add(1, 'source@ecokamin.test', 'Stock', 'Stock attached', now()->subMinutes(5),
            attachments: [['остатки на 11.12.xlsx', $bytes]]);
        $leads = CrmCounterparty::count();
        $pilot = (array) DB::table('office_assistant_pilots')->where('id', 1)->first();
        $sync = app(ImapMailboxSynchronizer::class);
        $sync->sync($this->box->fresh());
        $sync->sync($this->box->fresh());
        Queue::assertPushed(ApplyEcokaminMailStock::class, 1);
        $this->assertSame([ApplyEcokaminMailStock::class], array_keys(Queue::pushedJobs()));
        $message = CrmMailMessage::where('imap_uid', 1)->sole();
        $this->assertSame($bytes, Storage::disk('local')->get($message->metadata['attachments'][0]['path']));
        $this->assertNull($message->thread->sales_stage);
        $this->assertNull($message->thread->crm_counterparty_id);
        $this->assertSame($leads, CrmCounterparty::count());
        $this->assertSame(0, OfficeAssistantCase::count());
        $this->assertSame($pilot, (array) DB::table('office_assistant_pilots')->where('id', 1)->first());
        $this->assertTrue((bool) DB::table('office_assistant_controls')->where('id', 1)->value('paused'));
        Queue::pushed(ApplyEcokaminMailStock::class)->first()->handle(app(EcokaminMailStockImport::class));
        $this->assertSame('applied', $message->fresh()->metadata['ecokamin_stock_import']['state']);
    }
}
