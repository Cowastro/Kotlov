<?php

namespace Tests\Feature;

use App\Jobs\OfficeAssistant\NotifyAssistantClaimed;
use App\Models\Category;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OfficeAssistantCase;
use App\Models\OfficeAssistantDraft;
use App\Models\OneCItem;
use App\Models\Product;
use App\Models\User;
use App\Services\OfficeAssistant\AssistantCatalog;
use App\Services\OfficeAssistant\AssistantDraftGuard;
use App\Services\OfficeAssistant\AssistantInput;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\OfficeAssistant\AssistantWorkflow;
use App\Services\TelegramApi;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OfficeAssistantTest extends TestCase
{
    use RefreshDatabase;

    private User $assistant;

    private User $former;

    private User $manager;

    private CrmMailbox $box;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->travelTo(now()->startOfSecond());
        config(['office_assistant.enabled' => false]);
        Artisan::call('crm:assistant-install');
        $this->assistant = User::where('service_key', AssistantOwnership::SERVICE_KEY)->sole();
        $this->former = User::factory()->create(['name' => 'Горбачевская Наталья', 'role' => 'manager', 'is_active' => false]);
        $this->manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->box = CrmMailbox::create(['name' => 'Fixture', 'email' => 'assistant-test@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
        config(['office_assistant.enabled' => true, 'office_assistant.start_at' => now()->subMinute()->toIso8601String(), 'office_assistant.mailbox_ids' => [$this->box->id], 'office_assistant.former_manager_id' => $this->former->id]);
    }

    private function thread(?int $owner = null, string $status = 'new'): CrmMailThread
    {
        return CrmMailThread::create(['mailbox_id' => $this->box->id, 'thread_key' => hash('sha256', uniqid('fixture', true)), 'participant_email' => 'client@example.test', 'subject' => 'Заявка', 'status' => $status, 'assigned_user_id' => $owner]);
    }

    private function message(CrmMailThread $t, string $body = 'SKU-001;2', array $attrs = []): CrmMailMessage
    {
        return CrmMailMessage::create($attrs + ['thread_id' => $t->id, 'mailbox_id' => $t->mailbox_id, 'from_email' => 'client@example.test', 'direction' => 'incoming', 'text_body' => $body, 'received_at' => now()]);
    }

    private function lines(bool $own = false): array
    {
        return [['product_id' => 123, 'sku' => 'SKU-001', 'requested_sku' => 'SKU-001', 'name' => 'Fixture product', 'unit' => 'шт.', 'quantity' => 2.0, 'unit_price' => 100.0, 'stock_confirmed' => $own, 'stock_checked_at' => now()->toIso8601String(), 'supplier_id' => $own ? null : 77, 'supplier_email' => $own ? null : 'supplier@example.test']];
    }

    private function catalog(bool $own = false): void
    {
        $mock = \Mockery::mock(AssistantCatalog::class);
        $mock->shouldReceive('lines')->andReturn($this->lines($own));
        $this->app->instance(AssistantCatalog::class, $mock);
    }

    public function test_claims_only_unassigned_and_the_one_explicit_former_manager_and_never_closed(): void
    {
        $service = app(AssistantOwnership::class);
        $free = $this->thread();
        $former = $this->thread($this->former->id);
        $another = $this->thread($this->manager->id);
        $otherInactive = User::factory()->create(['is_active' => false, 'role' => 'manager']);
        $inactive = $this->thread($otherInactive->id);
        $closed = $this->thread($this->former->id, 'closed');
        $spam = $this->thread(null, 'spam');
        $won = $this->thread();
        $won->update(['sales_stage' => 'won']);
        $this->assertNotNull($service->claim($free->id));
        $this->assertNotNull($service->claim($former->id));
        foreach ([$another, $inactive, $closed, $spam, $won] as $t) {
            $this->assertNull($service->claim($t->id));
        }
        $this->assertSame($this->manager->id, $another->fresh()->assigned_user_id);
        $this->assertSame('closed', $closed->fresh()->status);
        $this->assertSame('in_progress', $free->fresh()->status);
        $this->assertSame($this->assistant->id, $former->fresh()->assigned_user_id);
        $this->assertDatabaseCount('office_assistant_cases', 2);
    }

    public function test_repeated_claim_and_button_share_one_case_and_one_claim_event(): void
    {
        $thread = $this->thread();
        $this->message($thread);
        $first = app(AssistantOwnership::class)->claim($thread->id);
        $again = app(AssistantOwnership::class)->claim($thread->id);
        $manual = app(AssistantWorkflow::class)->start($thread->id, $this->manager);
        $this->assertSame($first->id, $again->id);
        $this->assertSame($first->id, $manual->id);
        $this->assertDatabaseCount('office_assistant_cases', 1);
        $this->assertSame(1, DB::table('office_assistant_events')->where('type', 'claimed')->count());
        $this->assertNull($first->telegram_attempted_at);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_compare_and_set_skips_manager_who_wins_between_read_and_update(): void
    {
        $thread = $this->thread($this->former->id);
        $injected = false;
        DB::listen(function ($e) use ($thread, &$injected) {
            if (! $injected && str_starts_with(strtolower($e->sql), 'select') && str_contains($e->sql, 'crm_mail_threads') && in_array($thread->id, $e->bindings, true)) {
                $injected = true;
                DB::table('crm_mail_threads')->where('id', $thread->id)->update(['assigned_user_id' => $this->manager->id]);
            }
        });
        $this->assertNull(app(AssistantOwnership::class)->claim($thread->id));
        $this->assertSame($this->manager->id, $thread->fresh()->assigned_user_id);
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
    }

    public function test_personal_service_disabled_and_unapproved_mailboxes_are_excluded(): void
    {
        $thread = $this->thread();
        $this->box->users()->attach($this->manager);
        $this->assertNull(app(AssistantOwnership::class)->claim($thread->id));
        $this->box->users()->detach();
        $this->box->update(['email' => 'order@kotlov.by']);
        $this->assertNull(app(AssistantOwnership::class)->claim($thread->id));
        $this->box->update(['email' => 'working@example.test', 'is_enabled' => false]);
        $this->assertNull(app(AssistantOwnership::class)->claim($thread->id));
        $this->box->update(['is_enabled' => true]);
        config(['office_assistant.mailbox_ids' => []]);
        $this->assertNull(app(AssistantOwnership::class)->claim($thread->id));
    }

    public function test_technical_identity_cannot_log_in_reset_password_or_receive_manager_role(): void
    {
        $this->assertFalse($this->assistant->isManager());
        $this->assertFalse($this->assistant->isAdmin());
        $this->assertNull(Auth::getProvider()->retrieveById($this->assistant->id));
        $this->assertNull(Auth::getProvider()->retrieveByCredentials(['email' => $this->assistant->email]));
        $this->assertSame(Password::INVALID_USER, Password::sendResetLink(['email' => $this->assistant->email]));
        Artisan::call('crm:assistant-install');
        $this->assertSame(1, User::where('service_key', AssistantOwnership::SERVICE_KEY)->count());
        $this->expectException(\DomainException::class);
        $this->assistant->forceFill(['role' => 'admin', 'is_active' => true])->save();
    }

    public function test_telegram_is_only_after_claim_and_one_attempt_even_after_uncertain_response(): void
    {
        $thread = $this->thread();
        $case = app(AssistantOwnership::class)->claim($thread->id);
        config(['office_assistant.telegram_enabled' => true, 'office_assistant.telegram_chat_id' => 'test-chat']);
        $telegram = \Mockery::mock(TelegramApi::class);
        $telegram->shouldReceive('sendMessage')->once()->withArgs(function ($chat, $text, $extra) use ($thread) {
            $this->assertSame($this->assistant->id, $thread->fresh()->assigned_user_id);

            return $chat === 'test-chat' && str_contains($text, 'Виртуальный ассистент взял заявку №'.$thread->id) && str_contains($text, '/admin/crm-mail-threads/'.$thread->id);
        })->andThrow(new \RuntimeException('timeout'));
        $job = new NotifyAssistantClaimed($case->id);
        $job->handle(app(AssistantOwnership::class), $telegram);
        $job->handle(app(AssistantOwnership::class), $telegram);
        $this->assertSame('uncertain', $case->fresh()->telegram_result);
        $this->assertNotNull($case->fresh()->telegram_attempted_at);
    }

    public function test_no_drafts_or_notification_when_human_took_over(): void
    {
        $thread = $this->thread();
        $message = $this->message($thread);
        $case = app(AssistantOwnership::class)->claim($thread->id);
        $thread->update(['assigned_user_id' => $this->manager->id]);
        app(AssistantWorkflow::class)->message($message->id);
        config(['office_assistant.telegram_enabled' => true, 'office_assistant.telegram_chat_id' => 'test-chat']);
        $telegram = \Mockery::mock(TelegramApi::class);
        $telegram->shouldNotReceive('sendMessage');
        (new NotifyAssistantClaimed($case->id))->handle(app(AssistantOwnership::class), $telegram);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        $this->assertSame($this->manager->id, $thread->fresh()->assigned_user_id);
    }

    public function test_supplier_request_stays_review_until_human_creates_and_sends_mail_draft(): void
    {
        $this->catalog();
        $thread = $this->thread();
        $message = $this->message($thread);
        app(AssistantWorkflow::class)->message($message->id);
        app(AssistantWorkflow::class)->message($message->id);
        $case = OfficeAssistantCase::sole();
        $draft = $case->drafts()->sole();
        $this->assertSame('supplier_review', $case->state);
        $this->assertSame('review', $draft->state);
        $this->assertNull($draft->mail_thread_id);
        $mail = app(AssistantWorkflow::class)->approveMailDraft($draft->id, $case->version, $this->manager);
        $again = app(AssistantWorkflow::class)->approveMailDraft($draft->id, $case->version, $this->manager);
        $this->assertSame($mail->id, $again->id);
        $this->assertSame('supplier_review', $case->fresh()->state);
        $outgoing = $mail->messages()->sole();
        $outgoing->forceFill(['direction' => 'outgoing', 'message_id' => 'request-fixture@example.test', 'sent_at' => now()])->save();
        app(AssistantWorkflow::class)->message($outgoing->id);
        $this->assertSame('waiting_supplier', $case->fresh()->state);
        $this->assertSame('Ждём поставщика', $thread->fresh()->follow_up_note);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Http::assertNothingSent();
    }

    private function supplierRequest(): array
    {
        $this->catalog();
        $thread = $this->thread();
        $message = $this->message($thread);
        app(AssistantWorkflow::class)->message($message->id);
        $case = OfficeAssistantCase::sole();
        $draft = $case->drafts()->sole();
        $mail = app(AssistantWorkflow::class)->approveMailDraft($draft->id, $case->version, $this->manager);
        $sent = $mail->messages()->sole();
        $sent->forceFill(['direction' => 'outgoing', 'message_id' => 'request-fixture@example.test', 'sent_at' => now()])->save();
        app(AssistantWorkflow::class)->message($sent->id);

        return [$case, $mail];
    }

    public function test_exact_supplier_confirmation_prepares_invoice_and_customer_mail_without_purchase_price(): void
    {
        [$case,$mail] = $this->supplierRequest();
        $reply = $this->message($mail, 'SKU-001;2;40;BYN с НДС;'.now()->addDay()->toDateString().';подтверждено', ['from_email' => 'supplier@example.test', 'in_reply_to' => 'request-fixture@example.test']);
        app(AssistantWorkflow::class)->message($reply->id);
        app(AssistantWorkflow::class)->message($reply->id);
        $this->assertSame('customer_review', $case->fresh()->state);
        $this->assertSame(3, $case->drafts()->count());
        $invoice = $case->drafts()->where('kind', 'invoice')->sole()->payload;
        $customer = $case->drafts()->where('kind', 'customer_mail')->sole()->payload;
        $this->assertFalse($invoice['issued']);
        $this->assertNull($invoice['number']);
        $this->assertSame(200, $invoice['total']);
        foreach (['supplier@example.test', 'cost_byn', 'purchase_price', '40.00', 'маржа'] as $s) {
            $this->assertStringNotContainsString($s, json_encode($invoice, JSON_UNESCAPED_UNICODE));
            $this->assertStringNotContainsString($s, $customer['body']);
        }
        $this->assertDatabaseCount('commercial_documents', 0);
        $this->assertDatabaseCount('orders', 0);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_partial_confirmation_goes_to_manager_without_invoice(): void
    {
        [$case,$mail] = $this->supplierRequest();
        $reply = $this->message($mail, 'SKU-001;1;40;BYN с НДС;'.now()->addDay()->toDateString().';подтверждено', ['from_email' => 'supplier@example.test', 'in_reply_to' => 'request-fixture@example.test']);
        app(AssistantWorkflow::class)->message($reply->id);
        $this->assertSame('manager_decision', $case->fresh()->state);
        $this->assertSame('SKU-001', array_values($case->fresh()->payload['supplier_replies'])[0]['decisions'][0]['sku']);
        $this->assertSame(0, $case->drafts()->where('kind', 'invoice')->count());
    }

    public function test_wrong_supplier_or_missing_reply_reference_does_not_confirm(): void
    {
        [$case,$mail] = $this->supplierRequest();
        $reply = $this->message($mail, 'SKU-001;2;40;BYN с НДС;'.now()->addDay()->toDateString().';подтверждено', ['from_email' => 'wrong@example.test', 'in_reply_to' => 'request-fixture@example.test']);
        app(AssistantWorkflow::class)->message($reply->id);
        $this->assertSame('waiting_supplier', $case->fresh()->state);
        $this->assertSame(1, $case->drafts()->count());
    }

    public function test_old_prepared_mail_is_blocked_after_new_client_message(): void
    {
        $this->catalog(true);
        $thread = $this->thread();
        $message = $this->message($thread);
        app(AssistantWorkflow::class)->message($message->id);
        $case = OfficeAssistantCase::sole();
        $draft = $case->drafts()->where('kind', 'customer_mail')->sole();
        $mail = app(AssistantWorkflow::class)->approveMailDraft($draft->id, 1, $this->manager);
        app(AssistantDraftGuard::class)->assertSendable($mail, $mail->messages()->sole(), $this->manager);
        $new = $this->message($thread, 'SKU-001;3');
        app(AssistantWorkflow::class)->message($new->id);
        $this->assertSame(2, $case->fresh()->version);
        $this->expectException(\RuntimeException::class);
        app(AssistantDraftGuard::class)->assertSendable($mail, $mail->messages()->sole(), $this->manager);
    }

    public function test_unknown_quantity_is_not_defaulted_and_pilot_can_be_paused(): void
    {
        $thread = $this->thread();
        $m = $this->message($thread, 'Нужен товар SKU-001, количество уточним');
        app(AssistantWorkflow::class)->message($m->id);
        $this->assertSame('manager_decision', OfficeAssistantCase::sole()->state);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        config(['office_assistant.enabled' => false]);
        $new = $this->thread($this->former->id);
        $this->assertNull(app(AssistantOwnership::class)->claim($new->id));
    }

    public function test_pause_during_preparation_and_human_takeover_during_preparation_block_every_draft(): void
    {
        foreach (['pause', 'takeover'] as $mode) {
            Artisan::call('crm:assistant-pause', ['--resume' => true]);
            $thread = $this->thread();
            $m = $this->message($thread);
            $mock = \Mockery::mock(AssistantCatalog::class);
            $mock->shouldReceive('lines')->once()->andReturnUsing(function () use ($thread, $mode) {
                if ($mode === 'pause') {
                    Artisan::call('crm:assistant-pause');
                } else {
                    $thread->update(['assigned_user_id' => $this->manager->id]);
                }

                return $this->lines(true);
            });
            $this->app->instance(AssistantCatalog::class, $mock);
            app(AssistantWorkflow::class)->message($m->id);
            $this->assertSame(0, OfficeAssistantDraft::count());
        }
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_replayed_supplier_sent_event_never_regresses_customer_review(): void
    {
        [$case,$mail] = $this->supplierRequest();
        $reply = $this->message($mail, 'SKU-001;2;40;BYN с НДС;'.now()->addDay()->toDateString().';подтверждено', ['from_email' => 'supplier@example.test', 'in_reply_to' => 'request-fixture@example.test']);
        app(AssistantWorkflow::class)->message($reply->id);
        $sent = $mail->messages()->where('direction', 'outgoing')->sole();
        app(AssistantWorkflow::class)->message($sent->id);
        $this->assertSame('customer_review', $case->fresh()->state);
        $corrected = $this->message($mail, 'SKU-001;1;40;BYN с НДС;'.now()->addDay()->toDateString().';подтверждено', ['from_email' => 'supplier@example.test', 'in_reply_to' => 'request-fixture@example.test']);
        app(AssistantWorkflow::class)->message($corrected->id);
        $this->assertSame('manager_decision', $case->fresh()->state);
        $this->assertSame(2, $case->drafts()->where('state', 'superseded')->count());
    }

    public function test_docx_table_is_read_without_running_macros_or_following_links(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $disk->makeDirectory('crm-mail-attachments');
        $path = $disk->path('crm-mail-attachments/fixture.docx');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:tbl><w:tr><w:tc><w:p><w:r><w:t>SKU-001</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>2</w:t></w:r></w:p></w:tc></w:tr></w:tbl></w:body></w:document>');
        $zip->close();
        $t = $this->thread();
        $m = $this->message($t, '', ['metadata' => ['attachments' => [['path' => 'crm-mail-attachments/fixture.docx', 'name' => 'fixture.docx']]]]);
        $text = app(AssistantInput::class)->read($m);
        $this->assertStringContainsString('SKU-001;2', $text);
        $zip->open($path);
        $zip->addFromString('word/vbaProject.bin', 'macro');
        $zip->close();
        $this->expectExceptionMessage('docx_unsafe_or_large');
        app(AssistantInput::class)->read($m);
    }

    public function test_catalog_checks_exact_own_stock_without_saving_or_defaulting_quantity(): void
    {
        $category = Category::create(['name' => 'Fixture', 'slug' => 'assistant-fixture']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Fixture', 'slug' => 'assistant-stock-fixture', 'sku' => 'EXACT-001', 'price' => 100, 'is_active' => true]);
        $source = IntegrationSource::where('code', 'onec')->sole();
        $source->update(['is_active' => true]);
        IntegrationProduct::create(['integration_source_id' => $source->id, 'product_id' => $product->id, 'external_id' => '00000000-0000-0000-0000-000000000033', 'match_status' => 'matched', 'price_byn' => 40]);
        OneCItem::create(['ref_key' => '00000000-0000-0000-0000-000000000033', 'stock_on_hand' => 7, 'stock_reserved' => 3, 'stock_synced_at' => now()]);
        $catalog = new AssistantCatalog;
        $lines = $catalog->lines('EXACT-001;2');
        $this->assertTrue($lines[0]['stock_confirmed']);
        $this->assertSame(2.0, $lines[0]['quantity']);
        $this->assertDatabaseCount('order_items', 0);
        $this->expectExceptionMessage('approved_supplier_required');
        $catalog->lines('EXACT-001;5');
    }

    public function test_preview_ui_is_on_the_existing_mail_card(): void
    {
        $this->catalog(true);
        $t = $this->thread();
        $m = $this->message($t);
        app(AssistantWorkflow::class)->message($m->id);
        $this->actingAs($this->manager);
        $this->get('/admin/crm-mail-threads/'.$t->id)->assertOk()->assertSee('Виртуальный ассистент')->assertSee('Черновик счёта');
    }

    public function test_partial_own_stock_requests_only_missing_quantity_and_invoice_keeps_whole_order(): void
    {
        $line = array_replace($this->lines(false)[0], ['quantity' => 5.0, 'own_quantity' => 4.0, 'needed_quantity' => 1.0]);
        $mock = \Mockery::mock(AssistantCatalog::class);
        $mock->shouldReceive('lines')->andReturn([$line]);
        $this->app->instance(AssistantCatalog::class, $mock);
        $thread = $this->thread();
        $message = $this->message($thread, 'SKU-001;5');
        app(AssistantWorkflow::class)->message($message->id);
        $case = OfficeAssistantCase::sole();
        $draft = $case->drafts()->sole();
        $this->assertSame(1, $draft->payload['requested_lines'][0]['quantity']);
        $this->assertSame(5, $draft->payload['requested_lines'][0]['ordered_quantity']);
        $mail = app(AssistantWorkflow::class)->approveMailDraft($draft->id, 1, $this->manager);
        $sent = $mail->messages()->sole();
        $sent->forceFill(['direction' => 'outgoing', 'message_id' => 'partial-request@example.test', 'sent_at' => now()])->save();
        // Reply may be processed before the outgoing event: the persisted send proof is sufficient.
        $reply = $this->message($mail, 'SKU-001;1;40;BYN с НДС;'.now()->addDay()->toDateString().';подтверждено', ['from_email' => 'supplier@example.test', 'in_reply_to' => 'partial-request@example.test']);
        app(AssistantWorkflow::class)->message($reply->id);
        $this->assertSame('customer_review', $case->fresh()->state);
        $invoice = $case->drafts()->where('kind', 'invoice')->sole()->payload;
        $this->assertSame(5, $invoice['lines'][0]['quantity']);
        $this->assertSame(500, $invoice['total']);
    }

    public function test_private_or_other_manager_mail_bodies_are_never_loaded_by_the_worker(): void
    {
        $private = $this->thread();
        $privateMessage = $this->message($private, 'PRIVATE CONTENT');
        $this->box->users()->attach($this->manager);
        $queries = [];
        DB::listen(function ($e) use (&$queries) {
            if (str_contains($e->sql, 'crm_mail_messages')) {
                $queries[] = $e->sql;
            }
        });
        app(AssistantWorkflow::class)->message($privateMessage->id);
        $privateQueries = $queries;
        $this->box->users()->detach();
        $other = $this->thread($this->manager->id);
        $otherMessage = $this->message($other, 'OTHER MANAGER CONTENT');
        $queries = [];
        app(AssistantWorkflow::class)->message($otherMessage->id);
        $this->assertNotEmpty($queries);
        foreach (array_merge($privateQueries, $queries) as $sql) {
            $this->assertStringNotContainsString('text_body', $sql);
            $this->assertStringNotContainsString('html_body', $sql);
            $this->assertDoesNotMatchRegularExpression('/select\s+\*/i', $sql);
        }
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
    }

    public function test_released_unassigned_case_is_resumed_without_a_second_case(): void
    {
        $this->catalog(true);
        $t = $this->thread();
        $m = $this->message($t);
        app(AssistantWorkflow::class)->message($m->id);
        $case = OfficeAssistantCase::sole();
        $t->update(['assigned_user_id' => $this->manager->id]);
        $this->assertNull(app(AssistantOwnership::class)->claim($t->id));
        $t->update(['assigned_user_id' => null]);
        $resumed = app(AssistantOwnership::class)->claim($t->id);
        $this->assertSame($case->id, $resumed->id);
        $this->assertSame(2, $resumed->version);
        $this->assertDatabaseCount('office_assistant_cases', 1);
        $this->assertSame(2, $case->drafts()->where('state', 'superseded')->count());
    }

    public function test_claim_notifications_are_delayed_without_spending_the_one_delivery_attempt(): void
    {
        config(['office_assistant.telegram_chat_id' => 'rate-test-chat']);
        $job = new NotifyAssistantClaimed(999999);
        $queue = \Mockery::mock(Job::class);
        $queue->shouldReceive('release')->with(5)->twice();
        $job->setJob($queue);
        $middleware = $job->middleware()[0];
        $calls = 0;
        $next = function () use (&$calls) {
            $calls++;
        };
        $middleware->handle($job, $next);
        $middleware->handle($job, $next);
        $this->assertSame(1, $calls);
        for ($i = 1; $i < 15; $i++) {
            $this->travel(1)->seconds();
            $middleware->handle($job, $next);
        }
        $this->travel(1)->seconds();
        $middleware->handle($job, $next);
        $this->assertSame(15, $calls);
        $this->assertSame(0, $job->tries);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }
}
