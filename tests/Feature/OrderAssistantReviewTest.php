<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OneCItem;
use App\Models\OneCReference;
use App\Models\SupplierProduct;
use App\Models\SupplierSync;
use App\Models\SupplierSyncRun;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCOrderExport;
use App\Services\Orders\OrderAssistantReview;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use RuntimeException;
use Tests\Support\OrderAssistantFixture;
use Tests\TestCase;

class OrderAssistantReviewTest extends TestCase
{
    use RefreshDatabase;

    private array $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTimezone('Europe/Minsk')->setTime(12, 0));
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Bus::fake();
        Storage::fake('local');
        config(['office_assistant.enabled' => false, 'mail_intent.enabled' => false, 'order_assistant.enabled' => true,
            'order_assistant.start_at' => now()->subHour()->toIso8601String(), 'order_assistant.after_order_id' => 311]);
        $this->f = OrderAssistantFixture::create();
    }

    private function prepare(): array
    {
        return app(OrderAssistantReview::class)->prepare(312, $this->f['actor']);
    }

    public function test_312_has_seventeen_rows_twelve_covered_and_five_exceptions_without_external_effects(): void
    {
        $before = $this->f['order']->fresh()->getAttributes();
        $items = DB::table('order_items')->get()->toJson();
        $offers = DB::table('supplier_products')->get()->toJson();
        $hash = hash_file('sha256', Storage::disk('local')->path($this->f['path']));
        $review = $this->prepare();
        $this->assertCount(17, $review['rows']);
        $this->assertCount(12, collect($review['rows'])->where('state', 'covered_by_source'));
        $this->assertCount(5, collect($review['rows'])->where('state', '!=', 'covered_by_source'));
        $missing = collect($review['rows'])->firstWhere('sku', 'BEREG-00139335');
        $this->assertNull($missing['free_quantity']);
        $this->assertSame('absent_in_file', $missing['reason']);
        $this->assertSame(39, $missing['historical_quantity']);
        $partial = collect($review['rows'])->firstWhere('sku', 'BEREG-00146401');
        $this->assertEquals(1, $partial['free_quantity']);
        $this->assertEquals(1, $partial['missing_quantity']);
        $this->assertNull($partial['reserved_for_order']);
        $this->assertSame(3, $partial['source_reserved']);
        $after = $this->f['order']->fresh()->getAttributes();
        unset($after['assistant_review']);
        unset($before['assistant_review']);
        $this->assertSame($before, $after);
        $this->assertArrayNotHasKey('assistant_review', $this->f['order']->fresh()->toArray());
        $this->assertSame($items, DB::table('order_items')->get()->toJson());
        $this->assertSame($offers, DB::table('supplier_products')->get()->toJson());
        $this->assertSame($hash, hash_file('sha256', Storage::disk('local')->path($this->f['path'])));
        foreach (['supplier_order_requests', 'commercial_documents', 'onec_agent_tasks', 'order_item_fulfillment_histories', 'order_status_sms'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame(1, (int) DB::table('office_assistant_controls')->where('id', 1)->value('paused'));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
        $this->assertFalse(User::where('service_key', 'ai_order_manager')->sole()->is_active);
        $this->assertSame('client', User::where('service_key', 'ai_order_manager')->sole()->role);
    }

    public function test_rerun_is_idempotent_and_human_takeover_stops_even_admin_cannot_overwrite(): void
    {
        $first = $this->prepare();
        $raw = $this->f['order']->fresh()->getRawOriginal('assistant_review');
        $this->assertSame($first, $this->prepare());
        $this->assertSame($raw, $this->f['order']->fresh()->getRawOriginal('assistant_review'));
        $this->f['order']->update(['manager_id' => $this->f['actor']->id]);
        $view = app(OrderAssistantReview::class)->read($this->f['order'], $this->f['actor']);
        $this->assertFalse($view['active']);
        $this->assertSame('handed_to_human', $this->f['order']->fresh()->assistant_review['state']);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->expectException(RuntimeException::class);
        app(OrderAssistantReview::class)->prepare(312, $admin);
    }

    public function test_disabled_old_closed_foreign_origin_and_legacy_owner_are_rejected(): void
    {
        foreach ([
            ['intake_channel' => null], ['intake_channel' => '21vek'], ['status' => 'confirmed'],
            ['status' => 'cancelled'], ['assigned_to' => '@unresolved-human'], ['availability_confirmed_by' => $this->f['actor']->id],
            ['created_at' => now()->subDays(2)], ['onec_order_guid' => 'already-in-onec'],
        ] as $values) {
            $order = $this->f['order']->fresh();
            $old = $order->getAttributes();
            $order->forceFill($values)->saveQuietly();
            try {
                $this->prepare();
                $this->fail('Guard missing');
            } catch (RuntimeException|AuthorizationException) {
                $this->assertNull($order->fresh()->assistant_review);
            }
            DB::table('orders')->where('id', 312)->update($old);
        }
        config(['order_assistant.enabled' => false]);
        $this->expectException(RuntimeException::class);
        $this->prepare();
    }

    public function test_item_change_invalidates_snapshot_and_new_review_has_single_next_version(): void
    {
        $this->prepare();
        $this->f['order']->items()->first()->update(['quantity' => 11]);
        $this->assertFalse(app(OrderAssistantReview::class)->read($this->f['order'], $this->f['actor'])['active']);
        $next = $this->prepare();
        $this->assertSame(2, $next['version']);
        $this->assertSame($next, $this->prepare());
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_missing_archive_hash_staleness_units_blank_quantity_duplicate_article_and_failed_latest_run_are_safe(): void
    {
        $run = $this->f['run'];
        $run->update(['source_file_sha256' => str_repeat('0', 64)]);
        $this->assertSame('source_hash_mismatch', $this->prepare()['rows'][0]['reason']);
        $run->update(['source_file_sha256' => hash_file('sha256', Storage::disk('local')->path($this->f['path']))]);
        $run->update(['source_file_name' => 'Остатки '.now()->subDays(2)->format('dmY').'.xls']);
        $this->assertSame('source_stale', $this->prepare()['rows'][0]['reason']);
        $run->update(['source_file_name' => 'Остатки '.now()->format('dmY').'.xls']);
        $path = Storage::disk('local')->path($this->f['path']);
        $book = IOFactory::load($path);
        $sheet = $book->getActiveSheet();
        $sheet->setCellValue('C2', 'упак');
        $sheet->setCellValue('D3', null);
        $sheet->fromArray([$sheet->rangeToArray('A4:E4')[0]], null, 'A20');
        (new Xls($book))->save($path);
        $run->update(['source_file_sha256' => hash_file('sha256', $path)]);
        $rows = $this->prepare()['rows'];
        $this->assertSame('unit_requires_review', $rows[0]['reason']);
        $this->assertSame('quantity_unknown', $rows[1]['reason']);
        $this->assertSame('duplicate_article', $rows[2]['reason']);
        $this->assertNull($rows[1]['free_quantity']);
        SupplierSyncRun::create(['command' => 'supplier:sync-chisty-bereg', 'status' => 'failed', 'started_at' => now(), 'finished_at' => now(), 'source_file_name' => 'broken.xls']);
        $this->assertSame($run->id, (int) preg_replace('/.*XLS №(\d+).*/u', '$1', $this->prepare()['rows'][0]['source']));
    }

    public function test_fresh_online_with_explicit_free_and_unit_beats_file_but_ambiguous_or_unconfirmed_does_not(): void
    {
        $item = $this->f['order']->items()->first();
        $source = IntegrationSource::create(['code' => 'synthetic-api', 'name' => 'Fixture online', 'supplier_id' => $this->f['supplier']->id, 'is_active' => true]);
        $offer = IntegrationProduct::create(['integration_source_id' => $source->id, 'product_id' => $item->product_id, 'external_id' => '90000001', 'external_sku' => '90000001', 'match_method' => 'manual_search', 'name' => 'Synthetic',
            'match_status' => 'matched', 'stock_quantity' => 1, 'stock_confirmed_at' => now(), 'payload' => ['unit' => 'шт.', 'quantity_kind' => 'free']]);
        $this->assertEquals(1, $this->prepare()['rows'][0]['free_quantity']);
        $offer->update(['stock_confirmed_at' => now()->subDays(2)]);
        $this->assertEquals(10, $this->prepare()['rows'][0]['free_quantity']);
    }

    public function test_successful_dry_run_does_not_replace_applied_file_and_partial_application_is_unknown(): void
    {
        $dry = SupplierSyncRun::create(['command' => 'supplier:sync-chisty-bereg', 'status' => 'success',
            'started_at' => now()->subSeconds(30), 'finished_at' => now(), 'source_file_name' => 'dry-run.xls']);
        $this->assertEquals(10, $this->prepare()['rows'][0]['free_quantity']);
        SupplierSync::where('key', 'chisty_bereg_price')->update(['last_status' => 'partial', 'last_run_at' => now()]);
        $this->assertNull($this->prepare()['rows'][0]['free_quantity']);
        $this->assertSame('applied_source_unavailable', $this->prepare()['rows'][0]['reason']);
    }

    public function test_parent_onec_balance_is_never_used_for_a_characteristic(): void
    {
        $item = $this->f['order']->items()->first();
        $source = IntegrationSource::firstOrCreate(['code' => 'onec'], ['name' => '1C', 'is_active' => true]);
        $source->update(['is_active' => true]);
        $key = '11111111-1111-4111-8111-111111111111';
        OneCItem::create(['ref_key' => $key, 'description' => 'Synthetic stock', 'stock_on_hand' => 999, 'stock_reserved' => 1, 'stock_synced_at' => now()]);
        IntegrationProduct::create(['integration_source_id' => $source->id, 'product_id' => $item->product_id, 'external_id' => $key.'#22222222-2222-4222-8222-222222222222', 'name' => 'Variant', 'match_status' => 'matched']);
        $this->assertEquals(10, $this->prepare()['rows'][0]['free_quantity']);
    }

    public function test_two_rows_of_the_same_article_share_one_pool_and_unknown_model_never_borrows_a_name_match(): void
    {
        $item = $this->f['order']->items()->first();
        $copy = $item->replicate();
        $copy->quantity = 9;
        $copy->save();
        $review = $this->prepare();
        $last = collect($review['rows'])->last();
        $this->assertEquals(8, $last['covered_quantity']);
        $this->assertEquals(1, $last['missing_quantity']);
        $copy->update(['product_id' => null, 'supplier_product_id' => null]);
        $last = collect($this->prepare()['rows'])->last();
        $this->assertNull($last['free_quantity']);
        $this->assertSame('source_required', $last['reason']);
    }

    public function test_onec_candidates_are_read_only_and_never_serialize_private_reference_payload_or_prove_absence(): void
    {
        $key = '33333333-3333-4333-8333-333333333333';
        OneCReference::create(['kind' => 'order', 'ref_key' => $key, 'description' => 'Synthetic reference', 'code' => now()->format('Y-m-d\TH:i:s'),
            'data' => ['client_number' => OneCOrderExport::clientNumber($this->f['order']),
                'number' => 'SYNTH-ONEC-1', 'text' => 'PRIVATE-REFERENCE-TEXT', 'bank_details' => 'PRIVATE-BANK']]);
        $review = $this->prepare();
        $this->assertCount(1, $review['onec_candidates']);
        $this->assertSame('SYNTH-ONEC-1', $review['onec_candidates'][0]['number']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($review));
        $this->assertStringContainsString('не подтверждены', $review['onec_check']);
        $this->assertDatabaseCount('onec_agent_tasks', 0);
        $this->assertNull($this->f['order']->fresh()->onec_order_guid);
    }

    public function test_name_only_and_unrecorded_match_cannot_confirm_exact_stock(): void
    {
        $offer = SupplierProduct::where('supplier_article', '90000001')->sole();
        foreach (['exact_name', 'fuzzy_name', null] as $method) {
            $offer->update(['match_confidence' => $method]);
            $row = $this->prepare()['rows'][0];
            $this->assertNull($row['free_quantity']);
            $this->assertSame('exact_link_required', $row['reason']);
        }
    }

    public function test_native_card_action_prepares_only_internal_review_and_plain_render_does_not_write(): void
    {
        $this->actingAs($this->f['actor']);
        Livewire::test(ViewOrder::class, ['record' => 312])->assertActionVisible('prepareAssistantReview')
            ->mountAction('prepareAssistantReview')->assertActionMounted('prepareAssistantReview')
            ->callMountedAction()->assertHasNoActionErrors()->assertSee('Внутренний разбор заказа')->assertSee('Виртуальный ассистент');
        $raw = $this->f['order']->fresh()->getRawOriginal();
        Livewire::test(ViewOrder::class, ['record' => 312])->assertSee('Свободно в источнике')->assertSee('39');
        $this->assertSame($raw, $this->f['order']->fresh()->getRawOriginal());
        $this->f['actor']->update(['is_active' => false]);
        $this->expectException(RuntimeException::class);
        $this->prepare();
    }
}
