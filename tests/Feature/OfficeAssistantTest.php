<?php

namespace Tests\Feature;

use App\Jobs\OfficeAssistant\NotifyAssistantClaimed;
use App\Jobs\OfficeAssistant\ProcessAssistantMessage;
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
use App\Services\OfficeAssistant\AssistantConversationGuard;
use App\Services\OfficeAssistant\AssistantDescriptionRequest;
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

    private function managerReply(CrmMailThread $thread, CrmMailMessage $incoming, array $attributes = []): CrmMailMessage
    {
        return $this->message($thread, 'Добрый день, товар в наличии.', $attributes + [
            'direction' => 'outgoing', 'sent_by_user_id' => $this->manager->id,
            'message_id' => uniqid('reply-', true).'@example.test', 'in_reply_to' => $incoming->message_id,
            'from_email' => $this->box->email, 'to' => [['email' => 'client@example.test']],
            'sent_at' => now(), 'metadata' => ['attachments' => [['name' => 'Счет_1795508240.PDF']]],
        ]);
    }

    public function test_1264_answered_request_is_skipped_without_assignment_status_drafts_or_notification(): void
    {
        $thread = $this->thread();
        $incoming = $this->message($thread, 'Заявка', ['message_id' => '1264-in@example.test', 'received_at' => now()->subDays(14)]);
        $reply = $this->managerReply($thread, $incoming, ['sent_at' => now()->subDays(14)->addMinutes(42)]);
        $before = $thread->fresh()->getAttributes();
        $guard = app(AssistantConversationGuard::class);
        $evidence = $guard->inspect($thread);
        $this->assertSame('Менеджер уже ответил и отправил счёт', $evidence['reason']);
        $this->assertSame($reply->id, $evidence['reply_message_id']);
        $preview = view('filament.infolists.virtual-assistant', ['getRecord' => fn () => $thread->fresh()])->render();
        $this->assertStringContainsString('Менеджер уже ответил и отправил счёт', $preview);
        $this->assertStringNotContainsString('Нужно решение менеджера', $preview);
        $this->assertNull(app(AssistantOwnership::class)->claim($thread->id));
        $this->assertNull(app(AssistantWorkflow::class)->start($thread->id, $this->manager));
        app(AssistantWorkflow::class)->message($incoming->id);
        $this->assertSame($before, $thread->fresh()->getAttributes());
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        $this->assertDatabaseCount('office_assistant_events', 0);
        Queue::assertNotPushed(NotifyAssistantClaimed::class);
        Mail::assertNothingSent();
    }

    public function test_shared_mailbox_reply_without_local_author_is_found_across_linked_cards(): void
    {
        $thread = $this->thread($this->former->id);
        $incoming = $this->message($thread, 'Заявка', ['message_id' => 'cross-in@example.test', 'received_at' => now()->subDay()]);
        $box = CrmMailbox::create(['name' => 'Общий ящик', 'email' => 'shared@example.test', 'username' => 'shared', 'is_enabled' => true]);
        $linked = $this->thread($this->manager->id);
        $linked->update(['mailbox_id' => $box->id]);
        $reply = $this->managerReply($linked, $incoming, ['sent_by_user_id' => null, 'sent_at' => null, 'received_at' => now()]);
        $this->assertSame($reply->id, app(AssistantConversationGuard::class)->inspect($thread)['reply_message_id']);
        $this->assertNull(app(AssistantOwnership::class)->claim($thread->id));
        $this->assertSame($this->former->id, $thread->fresh()->assigned_user_id);
        $this->assertSame($this->manager->id, $linked->fresh()->assigned_user_id);
        Queue::assertNotPushed(NotifyAssistantClaimed::class);
    }

    public function test_new_incoming_stays_with_human_and_is_not_reclaimed_even_when_legacy_owner_is_empty(): void
    {
        $thread = $this->thread($this->manager->id);
        $first = $this->message($thread, 'Заявка', ['message_id' => 'first@example.test', 'received_at' => now()->subDay()]);
        $this->managerReply($thread, $first, ['sent_at' => now()->subHours(20)]);
        $new = $this->message($thread, 'Уточнение', ['received_at' => now()]);
        app(AssistantWorkflow::class)->message($new->id);
        $this->assertSame($this->manager->id, $thread->fresh()->assigned_user_id);
        $this->assertSame('manager_conversation_continues', app(AssistantConversationGuard::class)->inspect($thread)['code']);
        // An old missing owner is not evidence that the conversation is unhandled.
        $thread->update(['assigned_user_id' => null]);
        $this->assertNull(app(AssistantOwnership::class)->claim($thread->id));
        $this->assertDatabaseCount('office_assistant_cases', 0);
    }

    public function test_existing_assistant_case_is_not_reanalysed_or_notified_after_human_reply(): void
    {
        $thread = $this->thread();
        $incoming = $this->message($thread, 'Неоднозначная заявка', ['message_id' => 'old@example.test', 'received_at' => now()->subDay()]);
        app(AssistantWorkflow::class)->message($incoming->id);
        $case = OfficeAssistantCase::where('mail_thread_id', $thread->id)->sole();
        $this->managerReply($thread, $incoming);
        $before = [$case->fresh()->getAttributes(), $thread->fresh()->getAttributes(), DB::table('office_assistant_events')->count()];
        $workflow = app(AssistantWorkflow::class);
        $this->assertFalse($workflow->canReanalyseDescription($thread->fresh(), $this->manager));
        try {
            $workflow->reanalyseDescription($thread->id, $case->version, $incoming->id, $this->manager);
            $this->fail('Answered card must be blocked');
        } catch (\RuntimeException $e) {
            $this->assertSame('Менеджер уже ответил и отправил счёт', $e->getMessage());
        }
        $workflow->message($incoming->id);
        config(['office_assistant.telegram_enabled' => true, 'office_assistant.telegram_chat_id' => 'test-chat']);
        $telegram = \Mockery::mock(TelegramApi::class);
        $telegram->shouldNotReceive('sendMessage');
        (new NotifyAssistantClaimed($case->id))->handle(app(AssistantOwnership::class), $telegram);
        $this->assertSame($before, [$case->fresh()->getAttributes(), $thread->fresh()->getAttributes(), DB::table('office_assistant_events')->count()]);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        Mail::assertNothingSent();
    }

    public function test_answer_arriving_during_analysis_blocks_the_final_write(): void
    {
        $thread = $this->thread();
        $incoming = $this->message($thread, 'SKU-001;2', ['message_id' => 'race@example.test', 'received_at' => now()->subMinute()]);
        $case = app(AssistantOwnership::class)->claim($thread->id);
        $catalog = \Mockery::mock(AssistantCatalog::class);
        $catalog->shouldReceive('lines')->once()->andReturnUsing(function () use ($thread, $incoming) {
            $this->managerReply($thread, $incoming);

            return $this->lines();
        });
        $this->app->instance(AssistantCatalog::class, $catalog);
        app(AssistantWorkflow::class)->message($incoming->id);
        $this->assertNull($case->fresh()->processed_message_id);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
    }

    public function test_draft_forward_unrelated_request_and_private_mail_are_not_customer_answers(): void
    {
        $thread = $this->thread();
        $incoming = $this->message($thread, 'SKU-001;2', ['message_id' => 'current@example.test']);
        $this->managerReply($thread, $incoming, ['direction' => 'draft', 'sent_at' => null, 'message_id' => null]);
        $this->managerReply($thread, $incoming, ['to' => [['email' => 'supplier@example.test']]]);
        $other = $this->thread();
        $this->managerReply($other, $incoming, ['in_reply_to' => 'unrelated@example.test']);
        $privateBox = CrmMailbox::create(['name' => 'Private', 'email' => 'private@example.test', 'username' => 'private', 'is_enabled' => true]);
        $privateBox->users()->attach($this->manager);
        $private = $this->thread($this->manager->id);
        $private->update(['mailbox_id' => $privateBox->id]);
        $this->managerReply($private, $incoming);
        $this->assertNull(app(AssistantConversationGuard::class)->inspect($thread));
        $this->assertNotNull(app(AssistantOwnership::class)->claim($thread->id));
    }

    public function test_reply_audit_uses_claim_journal_and_never_changes_existing_cases(): void
    {
        $thread = $this->thread();
        $incoming = $this->message($thread, 'Нужна проверка', ['message_id' => 'audit@example.test', 'received_at' => now()->subDays(2)]);
        app(AssistantWorkflow::class)->message($incoming->id);
        $case = OfficeAssistantCase::where('mail_thread_id', $thread->id)->sole();
        $this->managerReply($thread, $incoming, ['sent_at' => now()->subDay()]);
        $before = [$thread->fresh()->getAttributes(), $case->fresh()->getAttributes(), DB::table('office_assistant_events')->count()];
        Artisan::call('crm:assistant-audit-replies');
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($report['read_only']);
        $this->assertSame(1, $report['count']);
        $this->assertSame($thread->id, $report['cards'][0]['thread_id']);
        $this->assertSame('manager_replied_with_invoice', $report['cards'][0]['reason_at_claim']['code']);
        $this->assertSame($before, [$thread->fresh()->getAttributes(), $case->fresh()->getAttributes(), DB::table('office_assistant_events')->count()]);
    }

    public function test_dispatch_skips_answered_cards_before_limit_and_audit_excludes_later_answers(): void
    {
        $answered = $this->thread();
        $old = $this->message($answered, 'Заявка', ['message_id' => 'skip@example.test', 'received_at' => now()->subDay()]);
        $this->managerReply($answered, $old);
        $eligible = $this->thread();
        $new = $this->message($eligible);
        Queue::fake();
        Artisan::call('crm:assistant-dispatch', ['--limit' => 1]);
        Queue::assertPushed(ProcessAssistantMessage::class, fn ($job) => $job->messageId === $new->id);
        Queue::assertPushed(ProcessAssistantMessage::class, 1);
        $case = app(AssistantOwnership::class)->claim($eligible->id);
        $this->managerReply($eligible, $new, ['sent_at' => now()->addHour()]);
        Artisan::call('crm:assistant-audit-replies');
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $report['count']);
        $this->assertSame($this->assistant->id, $case->thread->assigned_user_id);
    }

    public function test_import_order_does_not_override_mail_dates_or_a_later_linked_incoming(): void
    {
        $thread = $this->thread();
        $original = $this->message($thread, 'Заявка', ['message_id' => 'date@example.test', 'received_at' => now()->subDays(3)]);
        $reply = $this->managerReply($thread, $original, ['sent_at' => now()->subDays(2)]);
        $oldImportedLater = $this->message($thread, 'Старое письмо', ['received_at' => now()->subDays(4)]);
        $guard = app(AssistantConversationGuard::class);
        $this->assertSame('manager_replied_with_invoice', $guard->inspect($thread)['code']);
        $this->assertSame($original->id, $guard->inspect($thread)['incoming_message_id']);
        $linked = $this->thread($this->manager->id);
        $latest = $this->message($linked, 'Новый вопрос', ['in_reply_to' => $reply->message_id, 'received_at' => now()]);
        $block = $guard->inspect($thread);
        $this->assertSame('manager_conversation_continues', $block['code']);
        $this->assertSame($latest->id, $block['incoming_message_id']);
        $this->assertNull(app(AssistantOwnership::class)->claim($thread->id));
    }

    public function test_human_answer_blocks_existing_mail_draft_approval_and_send_without_mutations(): void
    {
        $this->catalog();
        $thread = $this->thread();
        $incoming = $this->message($thread, 'SKU-001;2', ['message_id' => 'prepared@example.test', 'received_at' => now()->subMinute()]);
        $workflow = app(AssistantWorkflow::class);
        $workflow->message($incoming->id);
        $draft = OfficeAssistantDraft::sole();
        $mail = $workflow->approveMailDraft($draft->id, $draft->version, $this->manager);
        $this->managerReply($thread, $incoming);
        $draft = $draft->fresh();
        $before = [$draft->getAttributes(), $draft->officeCase->getAttributes()];
        foreach (['approve', 'send'] as $operation) {
            try {
                if ($operation === 'approve') {
                    $workflow->approveMailDraft($draft->id, $draft->version, $this->manager);
                } else {
                    app(AssistantDraftGuard::class)->assertSendable($mail, $mail->messages()->sole(), $this->manager);
                }
                $this->fail('Existing draft should be blocked');
            } catch (\RuntimeException $e) {
                $this->assertSame('Менеджер уже ответил и отправил счёт', $e->getMessage());
            }
        }
        (new ProcessAssistantMessage($incoming->id))->failed(new \RuntimeException('old queued failure'));
        $this->assertSame($before, [$draft->fresh()->getAttributes(), $draft->officeCase->fresh()->getAttributes()]);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_crm_reply_card_without_rfc_headers_protects_the_source_request(): void
    {
        $thread = $this->thread();
        $incoming = $this->message($thread, 'Заявка', ['received_at' => now()->subDay()]);
        $replyCard = $this->thread($this->manager->id);
        $replyCard->update(['source_thread_id' => $thread->id]);
        $reply = $this->managerReply($replyCard, $incoming, ['in_reply_to' => null]);
        $block = app(AssistantConversationGuard::class)->inspect($thread);
        $this->assertSame($reply->id, $block['reply_message_id']);
        $this->assertSame($replyCard->id, $block['reply_thread_id']);
        $this->assertNull(app(AssistantOwnership::class)->claim($thread->id));
        $this->assertSame($this->manager->id, $replyCard->fresh()->assigned_user_id);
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
        $this->assertNull($draft->payload['currency']);
        $this->assertSame('final_unit_price', $draft->payload['price_basis']);
        $this->assertStringContainsString('явно указать валюту', $draft->payload['body']);
        $this->assertStringNotContainsString('НДС', $draft->payload['body']);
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
        $this->assertSame('manager_decision', $case->fresh()->state);
        $this->assertSame('reply_link_requires_review', array_values($case->fresh()->payload['supplier_replies'])[0]['decisions'][0]['reason']);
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

    private function poliplexBody(): string
    {
        return file_get_contents(base_path('tests/Fixtures/office-assistant/poliplex-1556.txt'));
    }

    private function descriptionAttachment(string $text, string $name = 'Реквизиты Полиплекс.docx'): array
    {
        $disk = Storage::disk('local');
        $path = 'crm-mail-attachments/incoming/1/1370/01-'.$name;
        $disk->makeDirectory(dirname($path));
        $zip = new \ZipArchive;
        $zip->open($disk->path($path), \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $paragraphs = collect(explode("\n", $text))->map(fn ($line) => '<w:p><w:r><w:t>'.htmlspecialchars($line, ENT_XML1, 'UTF-8').'</w:t></w:r></w:p>')->implode('');
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$paragraphs.'</w:body></w:document>');
        $zip->close();

        return ['name' => $name, 'path' => $path];
    }

    public function test_poliplex_1556_prepares_internal_literal_rfq_and_keeps_buyer_docx_private(): void
    {
        Storage::fake('local');
        // Same technical email as #1556; contact and banking details are synthetic, never production fixtures.
        $file = $this->descriptionAttachment("ООО Полиплекс\nЮр. Адрес: Тестовый адрес покупателя\nУНП 123456789\nР/с BY00TEST00000000000000000000\nБИК TESTBY00\nДиректор Тестовый");
        $t = $this->thread();
        $m = $this->message($t, $this->poliplexBody(), ['metadata' => ['attachments' => [$file]]]);
        $workflow = app(AssistantWorkflow::class);
        $workflow->message($m->id);
        $case = OfficeAssistantCase::sole();
        $draft = OfficeAssistantDraft::sole();
        $p = $draft->payload;
        $this->assertSame('supplier_review', $case->state);
        $this->assertSame('review', $draft->state);
        $this->assertSame('supplier_request', $draft->kind);
        $this->assertNull($p['recipient']);
        $this->assertNull($p['supplier_id']);
        $this->assertArrayNotHasKey('sku', $p['requested_description']);
        $this->assertEquals(12, $p['requested_description']['quantity']);
        foreach (['DN50', 'PN16', 'строго PTFE', 'двойного действия', 'ДВОЙНОГО действия', 'без возвратных пружин', 'насыщенный пар (до +155 °C)', 'не ниже +180 °C', '6 бар', '60 срабатываний', 'AISI 316', 'цену', 'наличие', 'срок поставки', 'подтвердить пригодность'] as $required) {
            $this->assertStringContainsString($required, $p['body']);
        }
        foreach (['Полиплекс', '123456789', 'BY00TEST', 'Тестовый адрес', 'Директор', '+375290000000', 'Реквизиты'] as $private) {
            $this->assertStringNotContainsString($private, $p['body']);
        }
        $this->assertSame('buyer_details', $case->payload['documents'][0]['role']);
        $this->assertSame([$file], $m->fresh()->metadata['attachments']);
        Storage::disk('local')->assertExists($file['path']);
        $before = $case->fresh()->getRawOriginal();
        $workflow->message($m->id);
        $this->assertSame($before, $case->fresh()->getRawOriginal());
        $this->assertDatabaseCount('office_assistant_drafts', 1);
        Queue::assertPushed(NotifyAssistantClaimed::class, 1);
        $this->assertDatabaseCount('crm_mail_threads', 1);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('commercial_documents', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertSame(0, CrmMailMessage::whereIn('direction', ['outgoing', 'draft'])->count());
        $preview = view('filament.infolists.virtual-assistant', ['getRecord' => fn () => $t->fresh()])->render();
        $this->assertStringContainsString('реквизиты покупателя', $preview);
        $this->assertStringContainsString('Не выбран', $preview);
        $this->assertStringContainsString('строго PTFE', $preview);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_description_request_without_recipient_cannot_be_approved_as_mail(): void
    {
        $t = $this->thread();
        app(AssistantWorkflow::class)->message($this->message($t, $this->poliplexBody())->id);
        $draft = OfficeAssistantDraft::sole();
        $this->expectExceptionMessage('Проверьте адресата.');
        app(AssistantWorkflow::class)->approveMailDraft($draft->id, $draft->version, $this->manager);
    }

    public function test_differing_specification_attachment_requires_named_clarifications_not_a_draft(): void
    {
        Storage::fake('local');
        $file = $this->descriptionAttachment(str_replace(['12 штук', 'строго PTFE'], ['10 штук', 'EPDM'], $this->poliplexBody()), 'Спецификация.docx');
        $t = $this->thread();
        app(AssistantWorkflow::class)->message($this->message($t, $this->poliplexBody(), ['metadata' => ['attachments' => [$file]]])->id);
        $case = OfficeAssistantCase::sole();
        $this->assertSame('manager_decision', $case->state);
        $questions = implode("\n", $case->payload['review_questions']);
        $this->assertStringContainsString('12 шт.', $questions);
        $this->assertStringContainsString('10 шт.', $questions);
        $this->assertStringContainsString('Спецификация.docx', $questions);
        $this->assertStringContainsString('требования', $questions);
        $this->assertStringContainsString('Материал уплотнения', $questions);
        $this->assertStringContainsString('ptfe', $questions);
        $this->assertStringContainsString('epdm', $questions);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
    }

    public function test_missing_quantity_or_requirements_gets_specific_questions(): void
    {
        foreach ([str_replace('12 штук:', '', $this->poliplexBody()) => 'количество', 'Просим предложение на 12 штук: Затвор дисковый' => 'технические требования'] as $body => $expected) {
            $t = $this->thread();
            app(AssistantWorkflow::class)->message($this->message($t, $body)->id);
            $case = OfficeAssistantCase::where('mail_thread_id', $t->id)->sole();
            $this->assertSame('manager_decision', $case->state);
            $this->assertStringContainsString($expected, implode("\n", $case->payload['review_questions']));
        }
        $this->assertDatabaseCount('office_assistant_drafts', 0);
    }

    public function test_requisites_filename_does_not_hide_conflicting_goods_or_leak_banking_data(): void
    {
        Storage::fake('local');
        $file = $this->descriptionAttachment("Юр. Адрес: Тест\nУНП 123456789\nБИК TESTBY00\n".str_replace('12 штук', '10 штук', $this->poliplexBody()));
        $t = $this->thread();
        app(AssistantWorkflow::class)->message($this->message($t, $this->poliplexBody(), ['metadata' => ['attachments' => [$file]]])->id);
        $this->assertSame('mixed_requires_review', OfficeAssistantCase::sole()->payload['documents'][0]['role']);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
    }

    public function test_description_path_cannot_claim_other_staff_closed_or_linked_requests(): void
    {
        foreach ([$this->thread($this->manager->id), $this->thread($this->former->id, 'closed')] as $t) {
            app(AssistantWorkflow::class)->message($this->message($t, $this->poliplexBody())->id);
            $this->assertSame($t->assigned_user_id, $t->fresh()->assigned_user_id);
        }
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
    }

    public function test_inline_description_is_literal_and_never_uses_similar_catalog_product(): void
    {
        $t = $this->thread($this->former->id);
        app(AssistantWorkflow::class)->message($this->message($t, 'Насос для воды DN50 PN16 — 3 шт.')->id);
        $p = OfficeAssistantDraft::sole()->payload;
        $this->assertEquals(3, $p['requested_description']['quantity']);
        $this->assertNull($p['recipient']);
        $this->assertNull($p['supplier_id']);
        $this->assertStringContainsString('Насос для воды DN50 PN16', $p['body']);
        $this->assertSame([], $p['requested_lines']);
    }

    public function test_description_reply_never_generates_invoice_even_after_manual_recipient_review(): void
    {
        $t = $this->thread();
        $workflow = app(AssistantWorkflow::class);
        $workflow->message($this->message($t, $this->poliplexBody())->id);
        $draft = OfficeAssistantDraft::sole();
        $p = $draft->payload;
        $p['recipient'] = 'supplier@example.test'; // Explicit test-only manager choice, not inferred from customer or attachment.
        $draft->update(['payload' => $p]);
        $mail = $workflow->approveMailDraft($draft->id, $draft->version, $this->manager);
        $sent = $mail->messages()->sole();
        $sent->update(['direction' => 'outgoing', 'message_id' => 'rfq@example.test', 'sent_at' => now()]);
        $workflow->message($sent->id);
        $reply = $this->message($mail, 'Всё подтверждаем, цена 10 BYN, в наличии.', ['from_email' => 'supplier@example.test', 'in_reply_to' => 'rfq@example.test']);
        $workflow->message($reply->id);
        $this->assertSame('description_product_confirmation_required', OfficeAssistantCase::sole()->last_error);
        $this->assertSame(0, OfficeAssistantDraft::whereIn('kind', ['invoice', 'customer_mail'])->count());
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('commercial_documents', 0);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_cyrillic_path_support_keeps_traversal_and_macro_guards(): void
    {
        Storage::fake('local');
        $file = $this->descriptionAttachment('УНП 123456789; БИК TESTBY00; Юр. Адрес: тест');
        $t = $this->thread();
        $m = $this->message($t, $this->poliplexBody(), ['metadata' => ['attachments' => [$file]]]);
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($file['path']));
        $zip->addFromString('word/vbaProject.bin', 'macro');
        $zip->close();
        app(AssistantWorkflow::class)->message($m->id);
        $this->assertSame('docx_unsafe_or_large', OfficeAssistantCase::sole()->last_error);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        $bad = $this->message($t, $this->poliplexBody(), ['metadata' => ['attachments' => [['name' => 'test.docx', 'path' => 'crm-mail-attachments/../secret.docx']]]]);
        app(AssistantWorkflow::class)->message($bad->id);
        $this->assertSame('attachment_path_invalid', OfficeAssistantCase::sole()->last_error);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
    }

    public function test_new_description_revision_supersedes_old_draft_but_repeat_does_not_duplicate(): void
    {
        $t = $this->thread();
        $workflow = app(AssistantWorkflow::class);
        $first = $this->message($t, $this->poliplexBody());
        $workflow->message($first->id);
        $old = OfficeAssistantDraft::sole();
        $second = $this->message($t, str_replace('12 штук', '14 штук', $this->poliplexBody()));
        $workflow->message($second->id);
        $case = OfficeAssistantCase::sole();
        $this->assertSame(2, $case->version);
        $this->assertSame('superseded', $old->fresh()->state);
        $current = $case->drafts()->where('state', 'review')->sole();
        $this->assertEquals(14, $current->payload['requested_description']['quantity']);
        $this->assertNotSame(hash('sha256', ''), $case->input_hash);
        $workflow->message($second->id);
        $workflow->message($first->id);
        $this->assertDatabaseCount('office_assistant_cases', 1);
        $this->assertDatabaseCount('office_assistant_drafts', 2);
        $this->assertSame(2, $case->fresh()->version);
        Queue::assertPushed(NotifyAssistantClaimed::class, 1);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_cyrillic_product_before_quantity_is_not_damaged_by_unicode_punctuation(): void
    {
        $t = $this->thread();
        app(AssistantWorkflow::class)->message($this->message($t, "Затвор — 12 шт.\nТребования: DN50 PN16, седло строго PTFE, пар до +155 °C.")->id);
        $request = OfficeAssistantDraft::sole()->payload['requested_description'];
        $this->assertSame('Затвор', $request['name']);
        $this->assertEquals(12, $request['quantity']);
        $this->assertStringContainsString('строго PTFE', $request['requirements']);
    }

    public function test_negative_fractional_and_ranged_quantities_are_not_turned_into_positive_counts(): void
    {
        $parser = new AssistantDescriptionRequest;
        foreach (['-12', '−12', '.5', '10-12', '10–12', '10—12', 'от 10 до 12', '10 или 12', 'около 12', 'не менее 12', '0', '1,5'] as $quantity) {
            $result = $parser->analyse(['body' => 'Просим предложение на '.$quantity.' шт: Затвор. Требования: DN50 PN16, строго PTFE.', 'attachments' => []]);
            $this->assertNotEmpty($result['issues'], $quantity);
        }
    }

    private function processedManualCase(?string $body = null, array $metadata = []): array
    {
        $t = $this->thread($this->assistant->id, 'in_progress');
        $m = $this->message($t, $body ?? $this->poliplexBody(), ['metadata' => $metadata]);
        $case = OfficeAssistantCase::create(['mail_thread_id' => $t->id, 'assistant_id' => $this->assistant->id, 'previous_owner_id' => $this->former->id, 'state' => 'manager_decision', 'version' => 1, 'attempts' => 1, 'processed_message_id' => $m->id, 'input_hash' => hash('sha256', 'old-analysis'), 'last_error' => 'attachment_path_invalid', 'claimed_at' => now()->subHour()]);
        DB::table('office_assistant_events')->insert(['case_id' => $case->id, 'event_key' => 'input:'.$case->id.':'.$m->id, 'type' => 'input_prepared', 'actor_id' => $case->assistant_id, 'evidence' => json_encode(['message_id' => $m->id, 'version' => 1, 'error' => 'attachment_path_invalid']), 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);

        return [$t->refresh(), $m, $case->refresh()];
    }

    public function test_explicit_reanalysis_of_processed_poliplex_produces_one_unaddressed_internal_draft_only(): void
    {
        Storage::fake('local');
        $file = $this->descriptionAttachment("ООО Полиплекс\nЮр. Адрес: Тестовый адрес\nУНП 123456789\nБИК TESTBY00");
        [$t, $m, $case] = $this->processedManualCase(metadata: ['attachments' => [$file]]);
        $untouched = $this->thread();
        $untouchedBefore = $untouched->fresh()->getRawOriginal();
        $workflow = app(AssistantWorkflow::class);
        $workflow->message($m->id); // Ordinary redelivery must keep its old skip guard.
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        Queue::fake();
        $workflow->reanalyseDescription($t->id, 1, $m->id, $this->manager);
        $case->refresh();
        $draft = OfficeAssistantDraft::sole();
        $this->assertSame('supplier_review', $case->state);
        $this->assertSame(2, $case->version);
        $this->assertSame(2, $case->attempts);
        $this->assertSame($this->assistant->id, $t->fresh()->assigned_user_id);
        $this->assertSame('in_progress', $t->fresh()->status);
        $this->assertSame('review', $draft->state);
        $this->assertSame('supplier_request', $draft->kind);
        $this->assertNull($draft->mail_thread_id);
        $this->assertNull($draft->payload['recipient']);
        $this->assertNull($draft->payload['supplier_id']);
        $this->assertEquals(12, $draft->payload['requested_description']['quantity']);
        foreach (['DN50', 'PN16', 'строго PTFE', 'двойного действия', 'насыщенный пар (до +155 °C)', 'подтвердить пригодность'] as $required) {
            $this->assertStringContainsString($required, $draft->payload['body']);
        }
        $this->assertStringNotContainsString('123456789', $draft->payload['body']);
        $this->assertSame('buyer_details', $case->payload['documents'][0]['role']);
        $before = $case->getRawOriginal();
        $workflow->reanalyseDescription($t->id, 1, $m->id, $this->manager);
        $workflow->reanalyseDescription($t->id, 1, $m->id, $this->manager);
        $workflow->message($m->id);
        $this->assertSame($before, $case->fresh()->getRawOriginal());
        $this->assertSame($untouchedBefore, $untouched->fresh()->getRawOriginal());
        $this->assertDatabaseCount('office_assistant_cases', 1);
        $this->assertDatabaseCount('office_assistant_drafts', 1);
        $event = DB::table('office_assistant_events')->where('type', 'manual_description_reanalysis')->sole();
        $this->assertSame($this->manager->id, (int) $event->actor_id);
        $this->assertSame(1, json_decode($event->evidence, true)['previous_version']);
        $this->assertSame(0, CrmMailMessage::whereIn('direction', ['outgoing', 'draft'])->count());
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('commercial_documents', 0);
        $this->assertDatabaseCount('order_items', 0);
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_reanalysis_does_not_turn_an_exact_sku_into_an_invoice_or_query_catalogue(): void
    {
        [$t, $m, $case] = $this->processedManualCase('SKU-001;2');
        $catalog = \Mockery::mock(AssistantCatalog::class);
        $catalog->shouldNotReceive('lines');
        $this->app->instance(AssistantCatalog::class, $catalog);
        Queue::fake();
        $workflow = app(AssistantWorkflow::class);
        $workflow->reanalyseDescription($t->id, 1, $m->id, $this->manager);
        $this->assertSame('manager_decision', $case->fresh()->state);
        $this->assertSame('description_requires_review', $case->fresh()->last_error);
        $before = $case->fresh()->getRawOriginal();
        $workflow->reanalyseDescription($t->id, 1, $m->id, $this->manager);
        $this->assertSame($before, $case->fresh()->getRawOriginal());
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        $this->assertDatabaseCount('commercial_documents', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_reanalysis_rejects_stale_version_or_message_without_erasing_processed_marker(): void
    {
        [$t, $m, $case] = $this->processedManualCase();
        $workflow = app(AssistantWorkflow::class);
        foreach ([[2, $m->id], [1, $m->id + 99]] as [$version, $message]) {
            $before = $case->fresh()->getRawOriginal();
            try {
                $workflow->reanalyseDescription($t->id, $version, $message, $this->manager);
                $this->fail('Stale action must be rejected');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Обновите заявку', $e->getMessage());
            }
            $this->assertSame($before, $case->fresh()->getRawOriginal());
        }
        $this->message($t, str_replace('12 штук', '14 штук', $this->poliplexBody()));
        $this->expectExceptionMessage('Появилось новое письмо');
        $workflow->reanalyseDescription($t->id, 1, $m->id, $this->manager);
    }

    public function test_reanalysis_cannot_take_unassigned_former_other_closed_paused_or_prepared_cards(): void
    {
        foreach (['unassigned', 'former', 'other', 'closed', 'won', 'paused', 'other_mailbox', 'not_manual', 'prepared', 'inactive_actor', 'client_actor'] as $scenario) {
            DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
            [$t, $m, $case] = $this->processedManualCase();
            $actor = $this->manager;
            if (in_array($scenario, ['unassigned', 'former', 'other'])) {
                $t->updateQuietly(['assigned_user_id' => match ($scenario) {
                    'unassigned' => null, 'former' => $this->former->id, default => $this->manager->id
                }]);
            } elseif ($scenario === 'closed') {
                $t->updateQuietly(['status' => 'closed']);
            } elseif ($scenario === 'won') {
                $t->updateQuietly(['sales_stage' => 'won']);
            } elseif ($scenario === 'paused') {
                DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
            } elseif ($scenario === 'other_mailbox') {
                config(['office_assistant.mailbox_ids' => []]);
            } elseif ($scenario === 'not_manual') {
                $case->update(['state' => 'supplier_review']);
            } elseif ($scenario === 'prepared') {
                OfficeAssistantDraft::create(['case_id' => $case->id, 'version' => 1, 'key' => 'prepared', 'kind' => 'supplier_request', 'state' => 'review', 'payload' => ['recipient' => 'supplier@example.test']]);
            } elseif ($scenario === 'inactive_actor') {
                // The caller's stale in-memory actor still says active: service must re-read it.
                DB::table('users')->where('id', $actor->id)->update(['is_active' => false]);
            } elseif ($scenario === 'client_actor') {
                $actor = User::factory()->create(['is_active' => true, 'role' => 'client']);
            }
            $before = $case->fresh()->getRawOriginal();
            $owner = $t->fresh()->assigned_user_id;
            try {
                app(AssistantWorkflow::class)->reanalyseDescription($t->id, 1, $m->id, $actor);
                $this->fail('Scope bypass: '.$scenario);
            } catch (\RuntimeException) {
                $this->assertSame($before, $case->fresh()->getRawOriginal());
                $this->assertSame($owner, $t->fresh()->assigned_user_id);
            }
            config(['office_assistant.mailbox_ids' => [$this->box->id]]);
            DB::table('users')->where('id', $this->manager->id)->update(['is_active' => true]);
        }
        $this->assertSame(0, DB::table('office_assistant_events')->where('type', 'manual_description_reanalysis')->count());
        $this->assertSame(1, OfficeAssistantDraft::count()); // Only the deliberately pre-existing internal draft.
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_reanalysis_discards_result_if_owner_pause_or_latest_input_changes_after_snapshot(): void
    {
        foreach (['owner', 'pause', 'new_message'] as $change) {
            DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
            [$t, $m, $case] = $this->processedManualCase();
            $race = (object) ['armed' => true];
            DB::listen(function ($query) use ($race, $change, $t) {
                if (! $race->armed || ! str_starts_with(strtolower($query->sql), 'select * ') || ! str_contains($query->sql, 'crm_mail_messages')) {
                    return;
                }
                $race->armed = false;
                if ($change === 'owner') {
                    DB::table('crm_mail_threads')->where('id', $t->id)->update(['assigned_user_id' => $this->manager->id]);
                } elseif ($change === 'pause') {
                    DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
                } else {
                    $this->message($t, str_replace('12 штук', '14 штук', $this->poliplexBody()));
                }
            });
            $before = $case->getRawOriginal();
            try {
                app(AssistantWorkflow::class)->reanalyseDescription($t->id, 1, $m->id, $this->manager);
                $this->fail('Changed snapshot must not be saved: '.$change);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Результат не сохранён', $e->getMessage());
            }
            $this->assertSame($before, $case->fresh()->getRawOriginal());
        }
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        $this->assertSame(0, DB::table('office_assistant_events')->where('type', 'manual_description_reanalysis')->count());
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_reanalysis_button_is_only_on_owned_manual_card_and_hides_after_preparation(): void
    {
        [$t, $m] = $this->processedManualCase();
        $this->actingAs($this->manager);
        $this->get('/admin/crm-mail-threads/'.$t->id)->assertOk()->assertSee('Повторно разобрать описание');
        app(AssistantWorkflow::class)->reanalyseDescription($t->id, 1, $m->id, $this->manager);
        $this->get('/admin/crm-mail-threads/'.$t->id)->assertOk()->assertDontSee('Повторно разобрать описание');
    }
}
