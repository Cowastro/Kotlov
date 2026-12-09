<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\Pages\ViewCrmMailThread;
use App\Models\Category;
use App\Models\CrmCounterparty;
use App\Models\CrmMailAssessment;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OfficeAssistantCase;
use App\Models\OfficeAssistantDraft;
use App\Models\OneCItem;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\OfficeAssistant\AssistantIntakeReview;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\OfficeAssistant\AssistantPilotScope;
use App\Services\OfficeAssistant\AssistantWorkflow;
use App\Services\OfficeAssistant\FiveMessagePilot;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AssistantIntakeReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private CrmMailbox $box;

    private User $former;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Notification::fake();
        Storage::fake('local');
        $this->travelTo(now()->startOfSecond());
        Artisan::call('crm:assistant-install');
        $this->actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->former = User::factory()->create(['role' => 'manager', 'is_active' => false]);
        $this->box = CrmMailbox::create(['name' => 'Общий тестовый', 'email' => 'intake@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        config(['office_assistant.enabled' => true, 'office_assistant.intake_review' => true,
            'office_assistant.start_at' => now()->subDay()->toIso8601String(), 'office_assistant.mailbox_ids' => [$this->box->id],
            'office_assistant.former_manager_id' => $this->former->id, 'services.serper.key' => '',
            'mail_intent.enabled' => false, 'mail_intent.automatic_price_updates' => false]);
    }

    private function incoming(string $body, array $threadFields = [], array $messageFields = []): CrmMailMessage
    {
        $t = CrmMailThread::create($threadFields + ['mailbox_id' => $this->box->id, 'thread_key' => uniqid('intake', true), 'participant_email' => 'client@example.test', 'subject' => 'Запрос', 'status' => 'new']);

        return CrmMailMessage::create($messageFields + ['thread_id' => $t->id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming', 'from_email' => 'client@example.test', 'text_body' => $body, 'received_at' => now()]);
    }

    private function startPilot(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
    }

    private function product(bool $offer = true, bool $fresh = true): Product
    {
        $c = Category::create(['name' => 'Насосы', 'slug' => 'fixture-pumps']);
        $p = Product::create(['name' => 'Точная модель насоса PUMP-50 DN50', 'sku' => 'PUMP-50', 'slug' => 'fixture-pump', 'category_id' => $c->id, 'is_active' => true, 'is_archived' => false, 'price' => 130, 'currency' => 'BYN', 'unit' => 'шт.']);
        if ($offer) {
            $s = Supplier::create(['name' => 'Проверенный поставщик', 'code' => 'fixture', 'is_active' => true]);
            SupplierProduct::create(['supplier_id' => $s->id, 'product_id' => $p->id, 'product_sku' => $p->sku, 'supplier_article' => 'PUMP-50', 'supplier_name' => $p->name, 'match_status' => 'matched', 'match_confidence' => 'manual_admin', 'price_byn' => 77, 'currency' => 'BYN', 'in_stock' => true, 'stock_quantity' => 8, 'stock_status' => 'in_stock', 'last_stock_synced_at' => $fresh ? now() : now()->subDays(3)]);
        }

        return $p;
    }

    private function safe(): void
    {
        $this->assertTrue((bool) DB::table('office_assistant_controls')->value('paused'));
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('office_assistant_drafts', 1);
        $this->assertDatabaseMissing('office_assistant_drafts', ['kind' => 'invoice']);
        $this->assertDatabaseMissing('crm_mail_messages', ['direction' => 'draft']);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_unreadable_pump_produces_one_precise_question_in_same_case_and_replay_is_idempotent(): void
    {
        $this->startPilot();
        $m = $this->incoming('Нужен насос 1 шт., шильдик не читается. Подберите замену.', ['assigned_user_id' => $this->former->id],
            ['metadata' => ['attachments' => [['name' => 'pump.jpg', 'path' => 'crm-mail-attachments/pump.jpg']]]]);
        Storage::disk('local')->put('crm-mail-attachments/pump.jpg', 'synthetic-not-an-image');
        $this->assertSame(1, app(FiveMessagePilot::class)->process($this->actor));
        $d = OfficeAssistantDraft::sole();
        $this->assertStringContainsString('читаемое фото шильдика', $d->payload['body']);
        $this->assertStringNotContainsString('в наличии', $d->payload['body']);
        $case = OfficeAssistantCase::sole();
        $this->assertSame($m->thread_id, $case->mail_thread_id);
        $assistant = User::where('service_key', AssistantOwnership::SERVICE_KEY)->sole();
        $this->assertSame($assistant->id, $m->thread->fresh()->assigned_user_id);
        app(AssistantPilotScope::class)->within($m, 1, fn () => app(AssistantWorkflow::class)->message($m->id));
        $this->assertSame(1, OfficeAssistantDraft::count());
        $this->assertSame(1, OfficeAssistantCase::sole()->attempts);
        $this->safe();
    }

    public function test_ready_selection_reads_attachment_and_keeps_buyer_details_internal(): void
    {
        $this->product();
        $this->startPilot();
        Storage::disk('local')->put('crm-mail-attachments/spec.txt', 'PUMP-50;2');
        Storage::disk('local')->put('crm-mail-attachments/details.txt', 'УНП: 123456789. IBAN BYSECRET. Юридический адрес: PRIVATE STREET. Директор PRIVATE PERSON.');
        $m = $this->incoming('Просим рассчитать PUMP-50.', [], ['metadata' => ['attachments' => [
            ['name' => 'spec.txt', 'path' => 'crm-mail-attachments/spec.txt'],
            ['name' => 'details.txt', 'path' => 'crm-mail-attachments/details.txt'],
        ]]]);
        $this->assertSame(1, app(FiveMessagePilot::class)->process($this->actor));
        $d = OfficeAssistantDraft::sole();
        $this->assertSame('customer_mail', $d->kind);
        $this->assertStringContainsString('2 шт.', $d->payload['body']);
        $this->assertStringContainsString('130,00 BYN', $d->payload['body']);
        foreach (['77', 'PRIVATE', 'BYSECRET', 'Виртуальный ассистент'] as $secret) {
            $this->assertStringNotContainsString($secret, $d->payload['body']);
        }
        $r = OfficeAssistantCase::sole()->payload['intake_review'];
        $this->assertSame('Проверенный поставщик', $r['recommended']['supplier']);
        $this->assertSame('not_requested', $r['external']['status']);
        $this->assertFalse($r['onec']['complete']);
        $this->assertSame('buyer_details', $r['documents'][1]['role']);
        $this->actingAs($this->actor);
        $html = view('filament.infolists.virtual-assistant', ['getRecord' => fn () => $m->thread->fresh()])->render();
        $this->assertStringContainsString('На чём основан вывод', $html);
        $this->assertStringContainsString('Проверенный поставщик', $html);
        $this->assertStringContainsString('срез неполный', $html);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ViewCrmMailThread::class, ['record' => $m->thread_id])
            ->assertSuccessful()->assertSee('На чём основан вывод')->assertSee('Проверенный поставщик');
        $this->safe();
    }

    public function test_new_five_slots_include_active_closed_answered_marketing_and_price_without_claims(): void
    {
        $this->startPilot();
        $active = $this->incoming('Нужен насос PUMP-50;2', ['assigned_user_id' => $this->actor->id]);
        $closed = $this->incoming('Нужен насос PUMP-50;2', ['status' => 'closed']);
        $answered = $this->incoming('Нужен насос PUMP-50;2');
        CrmMailMessage::create(['thread_id' => $answered->thread_id, 'mailbox_id' => $this->box->id, 'direction' => 'outgoing', 'sent_by_user_id' => $this->actor->id,
            'from_email' => $this->box->email, 'to' => [['email' => 'client@example.test']], 'text_body' => 'Счёт приложен', 'message_id' => 'reply@example.test', 'sent_at' => now()->addSecond()]);
        $marketing = $this->incoming('Предлагаем котлы по акции. Отписаться от рассылки.');
        $price = $this->incoming('Ежедневный прайс и остатки поставщика.');
        $sixth = $this->incoming('Нужен насос, шильдик не читается, 1 шт.');
        $this->assertSame(5, app(FiveMessagePilot::class)->process($this->actor));
        $this->assertSame(0, app(FiveMessagePilot::class)->process($this->actor));
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        $this->assertSame($this->actor->id, $active->thread->fresh()->assigned_user_id);
        foreach ([$closed, $answered, $marketing, $price, $sixth] as $m) {
            $this->assertNull($m->thread->fresh()->assigned_user_id);
        }
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }

    public function test_existing_crm_order_blocks_before_assignment_and_does_not_change_order(): void
    {
        $buyer = CrmCounterparty::create(['name' => 'Синтетический покупатель', 'type' => 'organization', 'unp' => '123456789']);
        $order = Order::create(['number' => 'SYNTH-312', 'status' => 'new', 'crm_counterparty_id' => $buyer->id, 'customer_name' => 'Fixture', 'customer_phone' => '+375290000000', 'subtotal' => 100, 'total' => 100]);
        $before = $order->fresh()->getAttributes();
        $this->startPilot();
        $m = $this->incoming("Просим рассчитать:\nPUMP-50;2", ['crm_counterparty_id' => $buyer->id]);
        $this->assertSame(1, app(FiveMessagePilot::class)->process($this->actor));
        $this->assertNull($m->thread->fresh()->assigned_user_id);
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        $this->assertSame($before, $order->fresh()->getAttributes());
        $r = CrmMailAssessment::sole()->payload['intake_review'];
        $this->assertTrue($r['blocked']);
        $this->assertSame($order->id, $r['existing_orders'][0]['id']);
    }

    public function test_stale_offer_uses_only_public_model_query_and_never_promises_listing_stock(): void
    {
        $this->product(true, false);
        config(['services.serper.key' => 'synthetic-key']);
        Http::fake(['google.serper.dev/*' => Http::response(['organic' => [['title' => 'Public model', 'link' => 'https://vendor.example/product']]])]);
        $this->startPilot();
        $m = $this->incoming("Просим рассчитать:\nPUMP-50;2\nС уважением, PRIVATE CLIENT client-secret@example.test");
        app(FiveMessagePilot::class)->process($this->actor);
        $r = OfficeAssistantCase::sole()->payload['intake_review'];
        $this->assertNull($r['offers'][0]['quantity']);
        $this->assertSame('unverified', $r['external']['status']);
        $this->assertNull(OfficeAssistantDraft::sole()->payload['recipient']);
        Http::assertSent(fn ($request) => $request['q'] === 'PUMP-50 Точная модель насоса PUMP-50 DN50' && ! str_contains(json_encode($request->data()), 'PRIVATE'));
        $this->assertStringNotContainsString('77', OfficeAssistantDraft::sole()->payload['body']);
        Mail::assertNothingSent();
    }

    public function test_saved_onec_order_blocks_without_enqueuing_refresh_or_claiming(): void
    {
        $buyer = CrmCounterparty::create(['name' => 'Fixture buyer', 'type' => 'organization', 'unp' => '123456789']);
        $key = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
        OneCReference::create(['kind' => 'counterparty', 'ref_key' => $key, 'description' => 'Fixture', 'inn' => '123456789', 'synced_at' => now()]);
        OneCReference::create(['kind' => 'order', 'ref_key' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb', 'description' => 'ONEC-SYNTH', 'code' => now()->format('Y-m-d\\TH:i:s'), 'data' => ['counterparty' => $key, 'items' => []], 'synced_at' => now()]);
        $this->startPilot();
        $m = $this->incoming("Просим рассчитать:\nPUMP-50;2", ['crm_counterparty_id' => $buyer->id],
            ['metadata' => ['attachments' => [['name' => 'unreadable.jpg', 'path' => 'crm-mail-attachments/missing.jpg']]]]);
        app(FiveMessagePilot::class)->process($this->actor);
        $r = CrmMailAssessment::sole()->payload['intake_review'];
        $this->assertTrue($r['blocked']);
        $this->assertSame('ONEC-SYNTH', $r['onec']['rows'][0]['number']);
        $this->assertFalse($r['onec']['complete']);
        $this->assertNull($m->thread->fresh()->assigned_user_id);
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertDatabaseCount('onec_agent_tasks', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_conflicting_quantity_is_a_question_not_a_ready_selection(): void
    {
        $this->product();
        $this->startPilot();
        Storage::disk('local')->put('crm-mail-attachments/spec.txt', 'PUMP-50;3');
        $this->incoming("Просим рассчитать:\nPUMP-50;2", [], ['metadata' => ['attachments' => [['name' => 'spec.txt', 'path' => 'crm-mail-attachments/spec.txt']]]]);
        app(FiveMessagePilot::class)->process($this->actor);
        $d = OfficeAssistantDraft::sole();
        $this->assertSame('customer_mail', $d->kind);
        $this->assertStringContainsString('Уточните', $d->payload['body']);
        $this->assertStringNotContainsString('130,00 BYN', $d->payload['body']);
        $this->assertNull(OfficeAssistantCase::sole()->payload['intake_review']['recommended']);
        $this->safe();
    }

    public function test_manager_claim_during_public_lookup_stops_draft_creation(): void
    {
        $this->product(false);
        $this->startPilot();
        $m = $this->incoming("Просим рассчитать:\nPUMP-50;2");
        config(['services.serper.key' => 'fixture-key']);
        Http::fake(function () use ($m) {
            $m->thread->update(['assigned_user_id' => $this->actor->id]);

            return Http::response(['organic' => []]);
        });
        app(FiveMessagePilot::class)->process($this->actor);
        $this->assertSame($this->actor->id, $m->thread->fresh()->assigned_user_id);
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }

    public function test_production_environment_cannot_enable_local_adapter(): void
    {
        $this->startPilot();
        $m = $this->incoming("Просим рассчитать:\nPUMP-50;2");
        $this->app->instance('env', 'production');
        app(AssistantPilotScope::class)->within($m, 1, function () {
            $this->assertFalse(app(AssistantIntakeReview::class)->enabled());
        });
    }

    public function test_saved_own_stock_subtracts_reserve_without_changing_it_or_searching_web(): void
    {
        $p = $this->product(false);
        $supplier = Supplier::create(['name' => 'Наш склад', 'code' => 'own', 'is_active' => true]);
        $source = IntegrationSource::updateOrCreate(['code' => 'onec'], ['supplier_id' => $supplier->id, 'name' => '1С', 'driver' => 'commerceml', 'is_active' => true]);
        $key = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
        IntegrationProduct::withoutEvents(fn () => IntegrationProduct::create([
            'integration_source_id' => $source->id, 'product_id' => $p->id, 'external_id' => $key, 'external_sku' => $p->sku,
            'name' => $p->name, 'match_status' => 'matched', 'match_method' => 'manual_onec_catalog', 'stock_quantity' => 999, 'stock_confirmed_at' => now(),
        ]));
        $item = OneCItem::create(['ref_key' => $key, 'product_id' => $p->id, 'description' => $p->name, 'stock_on_hand' => 9, 'stock_reserved' => 7, 'stock_synced_at' => now(), 'is_folder' => false, 'deletion_mark' => false]);
        $before = $item->fresh()->getAttributes();
        $this->startPilot();
        $this->incoming("Просим рассчитать:\nPUMP-50;2");
        app(FiveMessagePilot::class)->process($this->actor);
        $r = OfficeAssistantCase::sole()->payload['intake_review'];
        $this->assertSame(2.0, (float) $r['recommended']['quantity']);
        $this->assertTrue($r['recommended']['own']);
        $this->assertSame($before, $item->fresh()->getAttributes());
        $this->safe();
    }

    public function test_private_mailbox_and_client_cannot_access_the_workflow_ui(): void
    {
        $this->box->users()->attach($this->actor->id);
        $this->assertFalse(app(AssistantOwnership::class)->allowedMailbox($this->incoming('Нужен насос 2 шт.')->thread));
        $client = User::factory()->create(['role' => 'client', 'is_active' => true]);
        $m = $this->incoming('Нужен насос 2 шт.');
        $this->actingAs($client)->get('/admin/crm-mail-threads/'.$m->thread_id)->assertForbidden();
        $this->assertDatabaseCount('office_assistant_cases', 0);
    }
}
