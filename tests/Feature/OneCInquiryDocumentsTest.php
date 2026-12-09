<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\Pages\ViewCrmMailThread;
use App\Models\Category;
use App\Models\CrmCounterparty;
use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OneCAgentTask;
use App\Models\OneCReference;
use App\Models\Product;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\Integrations\OneCBridge\OneCInquiryDocuments;
use App\Services\Integrations\OneCBridge\OneCOrderMatcher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class OneCInquiryDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = '11111111-1111-4111-8111-111111111111';

    private const DOCUMENT = '22222222-2222-4222-8222-222222222222';

    private const ITEM = '33333333-3333-4333-8333-333333333333';

    private const OTHER = '44444444-4444-4444-8444-444444444444';

    private User $actor;

    private CrmMailThread $thread;

    private OneCReference $document;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->mock(OneCAgentTasks::class, fn ($mock) => $mock->shouldNotReceive('enqueue', 'wakeAgent', 'claimNext'));
        $this->mock(OneCOrderMatcher::class, fn ($mock) => $mock->shouldNotReceive('link', 'refreshSuggestions', 'linkItemsOfLinkedOrders'));
        $this->actor = User::factory()->create(['role' => 'manager', 'is_crm_user' => true, 'is_active' => true]);
        $box = CrmMailbox::create(['name' => 'Shared fixture', 'email' => 'fixture@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        $customer = CrmCounterparty::create(['name' => 'Fixture Trade', 'type' => 'organization', 'unp' => '123456789']);
        $this->thread = CrmMailThread::create(['thread_key' => 'synthetic-1562', 'participant_email' => 'client@fixture.test', 'mailbox_id' => $box->id, 'crm_counterparty_id' => $customer->id, 'assigned_user_id' => $this->actor->id, 'status' => 'new', 'subject' => 'Наличие и самовывоз сегодня']);
        OneCReference::create(['kind' => 'counterparty', 'ref_key' => self::CUSTOMER, 'description' => 'Fixture Trade', 'inn' => '123456789', 'deletion_mark' => false, 'synced_at' => now()]);
        $this->document = OneCReference::create(['kind' => 'order', 'ref_key' => self::DOCUMENT, 'description' => 'MANUAL-1562', 'code' => now('Europe/Minsk')->format('Y-m-d\T10:00:00'), 'deletion_mark' => false, 'synced_at' => now(), 'data' => ['counterparty' => self::CUSTOMER, 'status' => 'КВыполнению', 'posted' => true, 'items' => [[self::ITEM, 3, 300]], 'text' => 'BANK-SECRET CLIENT-PHONE', 'digits' => 'PRIVATE PHONE', 'bank_iban' => 'PRIVATE BANK']]);
        $category = Category::create(['name' => 'Fixture', 'slug' => 'onec-preview-fixture', 'parent_id' => 0]);
        $product = Product::create(['name' => 'Fixture exact valve', 'sku' => 'FIXTURE-1562', 'slug' => 'fixture-1562', 'category_id' => $category->id, 'is_active' => true, 'is_archived' => false]);
        $source = IntegrationSource::where('code', 'onec')->firstOrFail();
        $source->update(['is_active' => true]);
        IntegrationProduct::withoutEvents(fn () => IntegrationProduct::create(['integration_source_id' => $source->id, 'product_id' => $product->id, 'external_id' => self::ITEM, 'external_sku' => 'EXACT-1562', 'name' => $product->name, 'match_status' => 'matched', 'match_method' => 'manual_onec_catalog']));
    }

    private function preview(array $criteria = []): array
    {
        return app(OneCInquiryDocuments::class)->preview($this->thread->id, $criteria + ['unp' => '123456789', 'from' => now('Europe/Minsk')->subDay()->toDateString(), 'to' => now('Europe/Minsk')->toDateString(), 'items' => [['sku' => 'FIXTURE-1562', 'quantity' => 3]]], $this->actor);
    }

    public function test_1562_manual_order_is_visible_without_any_crm_order_and_no_writes_or_requisites_leak(): void
    {
        $before = $this->thread->fresh()->getAttributes();
        $reference = $this->document->fresh()->getRawOriginal();
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (! preg_match('/^\s*(select|pragma|show|describe|explain)/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $result = $this->preview();
        $this->assertSame('found', $result['state']);
        $this->assertSame('MANUAL-1562', $result['rows'][0]['number']);
        $this->assertSame('keys_quantities_match', $result['rows'][0]['lines']['state']);
        $this->assertNull($result['rows'][0]['reserve']);
        $this->assertNull($result['rows'][0]['manager']);
        foreach (['BANK-SECRET', 'CLIENT-PHONE', 'PRIVATE', 'bank_iban', 'digits', 'text'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($result, JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame($result, $this->preview());
        $this->assertSame([], $writes);
        $this->assertSame($before, $this->thread->fresh()->getAttributes());
        $this->assertSame($reference, $this->document->fresh()->getRawOriginal());
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('onec_agent_tasks', 0);
        Mail::assertNothingSent();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_empty_fresh_cache_is_never_proof_of_absence_and_invoice_support_is_not_invented(): void
    {
        $result = $this->preview(['number' => 'UNKNOWN']);
        $this->assertSame('incomplete', $result['state']);
        $this->assertFalse($result['complete']);
        $this->assertSame('not_supported', $result['source']['invoice_search']);
        $this->assertSame([], $result['rows']);
        OneCAgentTask::create(['type' => 'odata_read', 'title' => 'Synthetic completed read', 'status' => 'done', 'payload' => ['sync' => true, 'complete' => true, 'parts' => ['orders_1' => ['code' => 200]]], 'finished_at' => now()]);
        $this->assertNotSame('not_found_complete', $this->preview(['number' => 'UNKNOWN'])['state']);
    }

    public function test_similar_names_are_candidates_not_an_automatic_link_and_exact_unp_filters_them(): void
    {
        OneCReference::create(['kind' => 'counterparty', 'ref_key' => self::OTHER, 'description' => 'Fixture Trade Plus', 'inn' => '987654321', 'synced_at' => now()]);
        $other = $this->document->replicate();
        $other->ref_key = '55555555-5555-4555-8555-555555555555';
        $other->description = 'OTHER-DOCUMENT';
        $data = $other->data;
        $data['counterparty'] = self::OTHER;
        $other->data = $data;
        $other->save();
        $result = $this->preview(['unp' => null, 'name' => 'Fixture Trade']);
        $this->assertSame('candidates', $result['state']);
        $this->assertCount(2, $result['rows']);
        $this->assertSame('name_candidate', $result['rows'][0]['match']);
        $this->assertCount(1, $this->preview()['rows']);
        $this->assertSame([], $this->preview(['document_key' => $other->ref_key])['rows']);
    }

    public function test_exact_document_id_number_and_date_range_do_not_match_a_similar_number(): void
    {
        $this->assertCount(1, $this->preview(['document_key' => self::DOCUMENT, 'number' => 'MANUAL-1562'])['rows']);
        $this->assertSame([], $this->preview(['number' => 'MANUAL-156'])['rows']);
        $this->assertSame([], $this->preview(['from' => now()->subDays(10)->toDateString(), 'to' => now()->subDays(5)->toDateString()])['rows']);
        $this->document->update(['deletion_mark' => true]);
        $this->assertSame([], $this->preview()['rows']);
    }

    public function test_old_document_or_old_identity_is_explicitly_stale(): void
    {
        $this->document->update(['synced_at' => now()->subHour()]);
        $this->assertSame('stale', $this->preview()['state']);
        $this->document->update(['synced_at' => now()]);
        OneCReference::where('kind', 'counterparty')->update(['synced_at' => now()->subHour()]);
        $this->assertSame('stale', $this->preview()['state']);
    }

    public function test_denied_unavailable_and_incomplete_sources_remain_distinct(): void
    {
        OneCReference::where('kind', 'order')->delete();
        $this->assertSame('unavailable', $this->preview()['state']);
        $task = OneCAgentTask::create(['type' => 'odata_read', 'title' => 'Synthetic read', 'status' => 'done', 'payload' => ['sync' => true, 'parts' => ['orders_1' => ['code' => 200]]], 'finished_at' => now()]);
        $this->assertSame('incomplete', $this->preview()['state']);
        $task->update(['payload' => ['sync' => true, 'parts' => ['orders_1' => ['code' => 403]]]]);
        $this->assertSame('source_denied', $this->preview()['state']);
    }

    public function test_quantity_mismatch_missing_mapping_and_absent_expected_lines_are_not_confirmation(): void
    {
        $result = $this->preview(['items' => [['sku' => 'FIXTURE-1562', 'quantity' => 4]]]);
        $this->assertSame('quantity_mismatch', $result['rows'][0]['lines']['state']);
        $this->assertSame(3.0, $result['rows'][0]['lines']['rows'][0]['document_quantity']);
        $this->assertSame('unknown', $this->preview(['items' => [['sku' => 'UNKNOWN', 'quantity' => 3]]])['rows'][0]['lines']['state']);
        $this->assertSame('not_requested', $this->preview(['items' => []])['rows'][0]['lines']['state']);
    }

    public function test_unknown_quantity_is_not_defaulted_to_one(): void
    {
        $this->expectException(ValidationException::class);
        $this->preview(['items' => [['sku' => 'FIXTURE-1562']]]);
    }

    public function test_unbounded_search_and_invalid_identifier_are_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->preview(['from' => now()->subDays(100)->toDateString()]);
    }

    public function test_private_mailbox_cannot_read_the_snapshot(): void
    {
        $private = CrmMailbox::create(['name' => 'Private', 'email' => 'private@fixture.test', 'username' => 'private']);
        $private->users()->attach(User::factory()->create(['role' => 'manager']));
        $this->thread->update(['mailbox_id' => $private->id]);
        $this->expectException(ModelNotFoundException::class);
        $this->preview();
    }

    public function test_client_role_is_rejected_before_onec_tables_are_read(): void
    {
        $this->actor->update(['role' => 'client']);
        $read = [];
        DB::listen(function ($q) use (&$read) {
            if (str_contains($q->sql, 'onec_')) {
                $read[] = $q->sql;
            }
        });
        try {
            $this->preview();
            $this->fail('Client access must be denied.');
        } catch (AuthorizationException) {
        }
        $this->assertSame([], $read);
    }

    public function test_deactivated_actor_is_rechecked_before_snapshot_access(): void
    {
        User::whereKey($this->actor->id)->update(['is_active' => false]);
        $this->expectException(AuthorizationException::class);
        $this->preview();
    }

    public function test_missing_source_lines_are_unknown_instead_of_zero(): void
    {
        $data = $this->document->data;
        unset($data['items']);
        $this->document->update(['data' => $data]);
        $result = $this->preview();
        $this->assertSame('unknown', $result['rows'][0]['lines']['state']);
        $this->assertSame([], $result['rows'][0]['lines']['rows']);
    }

    public function test_invalid_exact_identifier_is_not_used_as_a_query(): void
    {
        $this->expectException(ValidationException::class);
        $this->preview(['unp' => "123' OR 1=1"]);
    }

    public function test_native_crm_action_opens_cached_search_with_no_submit_or_agent_task(): void
    {
        $this->actingAs($this->actor);
        $page = Livewire::test(ViewCrmMailThread::class, ['record' => $this->thread->id])
            ->assertActionVisible('previewOneCDocuments')->mountAction('previewOneCDocuments')->assertActionMounted('previewOneCDocuments')->assertStatus(200);
        $page->setActionData(['number' => 'MANUAL-1562'])->assertStatus(200);
        $action = $page->instance()->getMountedAction();
        $this->assertNull($action->getModalSubmitAction());
        $html = $page->instance()->getSchema('mountedActionSchema0')->toHtml();
        $this->assertStringContainsString('MANUAL-1562', $html);
        $this->assertStringContainsString('полнота', mb_strtolower($html));
        $this->assertStringNotContainsString('BANK-SECRET', $html);
        $this->assertDatabaseCount('onec_agent_tasks', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame($this->actor->id, $this->thread->fresh()->assigned_user_id);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }
}
