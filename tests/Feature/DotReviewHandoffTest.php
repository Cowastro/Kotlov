<?php

namespace Tests\Feature;

use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Filament\Resources\CrmMailThreads\Pages\ViewCrmMailThread;
use App\Filament\Resources\DotReviewTasks\Pages\ViewDotReviewTask;
use App\Models\CommercialContract;
use App\Models\CommercialDocument;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\DotReviewConnection;
use App\Models\DotReviewTask;
use App\Models\OfficeAssistantCase;
use App\Models\OfficeAssistantDraft;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CrmMail\DealCorrespondence;
use App\Services\CrmMail\IncomingMailTelegramNotifier;
use App\Services\DotReview\DotContext;
use App\Services\DotReview\DotReview;
use App\Services\DotReview\DotSignals;
use App\Services\TelegramApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DotReviewHandoffTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private CrmMailbox $box;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Notification::fake();
        Storage::fake('local');
        $this->travelTo(now()->startOfSecond());
        config(['office_assistant.enabled' => false, 'mail_intent.enabled' => false,
            'services.telegram.bot_token' => '123:fixture', 'services.telegram.mail_chat_id' => '-100123']);
        $this->actor = User::factory()->create(['role' => 'manager', 'is_active' => true, 'is_crm_user' => true]);
        $this->box = CrmMailbox::create(['name' => 'Shared fixture', 'email' => 'review@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        DotReviewConnection::create(['id' => 1, 'enabled' => true, 'mailbox_ids' => [$this->box->id],
            'event_types' => ['customer_message', 'supplier_reply'], 'enabled_at' => now()->subMinute(),
            'telegram_chat_id' => '-100123', 'telegram_bot_id' => '123', 'telegram_username' => 'Kotlov_notbot']);
    }

    private function incoming(string $body = 'Прошу КП на фланцы DN50 PN16, 16 шт.', array $thread = [], array $fields = []): CrmMailMessage
    {
        $t = CrmMailThread::create($thread + ['mailbox_id' => $this->box->id, 'thread_key' => uniqid('dot', true),
            'participant_email' => 'buyer@example.test', 'subject' => 'Synthetic request', 'status' => 'in_progress',
            'assigned_user_id' => $this->actor->id, 'manager_note' => 'Manager note stays']);

        return CrmMailMessage::create($fields + ['thread_id' => $t->id, 'mailbox_id' => $this->box->id,
            'direction' => 'incoming', 'from_email' => 'buyer@example.test', 'received_at' => now(), 'text_body' => $body]);
    }

    private function task(?CrmMailMessage $message = null): DotReviewTask
    {
        return app(DotReview::class)->request(($message ?? $this->incoming())->thread, $this->actor);
    }

    private function recommendation(CrmMailMessage $message): array
    {
        return ['request' => 'Свежий запрос на фланцы DN50 PN16, 16 шт. Старый клапан не относится к заказу.',
            'already_done' => 'Два запроса поставщикам уже отправлены. Повторно не отправлять.',
            'confirmed' => 'Отправка запросов подтверждена исходящими. Цена, наличие и срок ещё не подтверждены.',
            'recommendation' => 'Дождаться ответов по количеству, цене и сроку, затем подготовить КП.',
            'next_message' => 'Получили запрос на 16 фланцев. Уточняем условия поставки и вернёмся с предложением. Отдел продаж KOTLOV.BY',
            'references' => ['message:'.$message->id]];
    }

    public function test_signal_contains_only_protocol_id_and_url_and_receipt_is_not_a_result(): void
    {
        $m = $this->incoming('Private body +375291111111 bank BY00 secret price 77');
        $task = $this->task($m);
        $api = $this->mock(TelegramApi::class);
        $expected = 'KOTLOV_DOT_V1 '.$task->event_type.' DOT-'.$task->id."\n".$task->cardUrl();
        $api->shouldReceive('sendMessage')->once()->with('-100123', $expected, ['parse_mode' => 'HTML', 'disable_web_page_preview' => true])
            ->andReturn(['ok' => true, 'result' => ['message_id' => 7]]);
        $this->assertTrue(app(DotSignals::class)->send($task->id));
        $this->assertSame('accepted', $task->fresh()->signal_state);
        $this->assertSame('waiting', $task->fresh()->state);
        $this->assertNull($task->fresh()->result);
        app(DotReview::class)->opened($task, $this->actor);
        $this->assertSame('waiting', $task->fresh()->state);
        $this->assertNotNull($task->fresh()->opened_at);
        $this->assertFalse(app(DotSignals::class)->send($task->id));
        $this->assertSame($task->id, $this->task($m)->id);
        $this->assertSame($this->actor->id, $m->thread->fresh()->assigned_user_id);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_transport_failure_and_retry_keep_same_pending_task(): void
    {
        $task = $this->task();
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()->andThrow(new \RuntimeException('private transport error'));
        $this->assertFalse(app(DotSignals::class)->send($task->id));
        $this->assertSame('uncertain', $task->fresh()->signal_state);
        $this->assertSame('waiting', $task->fresh()->state);
        $this->assertStringNotContainsString('private', $task->fresh()->signal_error);
        app(DotSignals::class)->retry($task, $this->actor);
        $this->assertSame('pending', $task->fresh()->signal_state);
        $this->assertDatabaseCount('dot_review_tasks', 1);
    }

    public function test_new_only_capture_recovers_missing_observer_without_backlog_or_marketplace(): void
    {
        $settings = DotReviewConnection::find(1);
        $settings->update(['enabled' => false]);
        $old = $this->incoming();
        $settings->update(['enabled' => true, 'after_message_id' => $old->id, 'scanned_message_id' => $old->id]);
        $fresh = $this->incoming();
        $stale = $this->incoming(fields: ['received_at' => now()->subDay()]);
        $market = $this->incoming(fields: ['from_email' => 'shop@21vek.by']);
        $closed = $this->incoming(thread: ['status' => 'closed']);
        app(DotReview::class)->captureMissing();
        $this->assertDatabaseHas('dot_review_tasks', ['message_id' => $fresh->id, 'event_type' => 'customer_message']);
        foreach ([$old, $stale, $market, $closed] as $m) {
            $this->assertDatabaseMissing('dot_review_tasks', ['message_id' => $m->id]);
        }
        app(DotReview::class)->captureMissing();
        $this->assertDatabaseCount('dot_review_tasks', 1);
        $this->assertSame($closed->id, DotReviewConnection::find(1)->scanned_message_id);
        $this->assertFalse(config('office_assistant.enabled'));
    }

    public function test_paused_handoff_has_no_send_and_never_falls_back_to_private_email_preview(): void
    {
        $m = $this->incoming();
        DotReviewConnection::find(1)->update(['enabled' => false]);
        $this->assertTrue(app(DotReview::class)->suppressesLegacy($m));
        $this->assertNull(app(DotReview::class)->incoming($m->id));
        $this->assertSame(0, app(DotSignals::class)->tick());
        $this->mock(TelegramApi::class)->shouldNotReceive('sendMessage');
        $this->assertFalse(app(IncomingMailTelegramNotifier::class)->send($m));
    }

    public function test_configuration_is_admin_only_pins_existing_bot_and_starts_after_current_mail(): void
    {
        $old = $this->incoming();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        DotReviewConnection::find(1)->update(['enabled' => false]);
        $api = $this->mock(TelegramApi::class);
        $api->shouldReceive('getMe')->once()->andReturn(['ok' => true, 'result' => ['id' => 123, 'username' => 'Kotlov_notbot']]);
        $api->shouldReceive('getChat')->with('-100123')->once()->andReturn(['ok' => true, 'result' => ['id' => '-100123', 'type' => 'supergroup', 'title' => 'Working fixture']]);
        $settings = app(DotReview::class)->configure($admin, ['enabled' => true, 'mailbox_ids' => [$this->box->id], 'event_types' => ['customer_message'], 'confirm_channel' => true]);
        $this->assertSame($old->id, $settings->after_message_id);
        $this->assertNull(app(DotReview::class)->incoming($old->id));
        $this->assertNotNull(app(DotReview::class)->incoming($this->incoming()->id));
        $this->expectException(HttpException::class);
        app(DotReview::class)->configure($this->actor, []);
    }

    public function test_local_native_actions_save_one_internal_recommendation_without_changing_manager(): void
    {
        $m = $this->incoming();
        $thread = $m->thread;
        Livewire::actingAs($this->actor)->test(ViewCrmMailThread::class, ['record' => $thread->id])
            ->callAction('handoffToDot')->assertHasNoActionErrors();
        $task = DotReviewTask::sole();
        $context = app(DotContext::class)->read($task, $this->actor);
        $data = $this->recommendation($m);
        Livewire::actingAs($this->actor)->test(ViewDotReviewTask::class, ['record' => $task->id])
            ->callAction('writeDotRecommendation', $data + ['context_version' => $context['version']])
            ->assertHasNoActionErrors()->assertRedirect($task->cardUrl());
        $this->assertSame('ready', $task->fresh()->state);
        $this->assertSame($data, $task->fresh()->result);
        $this->assertStringNotContainsString('Свежий запрос', DB::table('dot_review_tasks')->value('result'));
        $this->assertSame($task->id, app(DotContext::class)->save($task, $this->actor, $data, $context['version'])->id);
        $this->assertDatabaseCount('dot_review_tasks', 1);
        $this->assertSame($this->actor->id, $thread->fresh()->assigned_user_id);
        $this->assertSame('in_progress', $thread->fresh()->status);
        $this->assertSame('Manager note stays', $thread->fresh()->manager_note);
        foreach (['commercial_documents', 'orders', 'office_assistant_drafts', 'onec_agent_tasks'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_new_message_rejects_stale_result_and_does_not_overwrite_new_version(): void
    {
        $m = $this->incoming();
        $task = $this->task($m);
        $context = app(DotContext::class)->read($task, $this->actor);
        $next = CrmMailMessage::create(['thread_id' => $m->thread_id, 'mailbox_id' => $this->box->id,
            'direction' => 'incoming', 'received_at' => now(), 'from_email' => 'buyer@example.test', 'text_body' => 'Нужно 20 фланцев']);
        $this->task($next);
        try {
            app(DotContext::class)->save($task, $this->actor, $this->recommendation($m), $context['version']);
            $this->fail('Stale result accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('request', $e->errors());
        }
        $this->assertNull($task->fresh()->result);
        $this->assertDatabaseCount('dot_review_tasks', 2);
    }

    public function test_edited_source_or_unrelated_reference_cannot_be_saved(): void
    {
        $m = $this->incoming();
        $task = $this->task($m);
        $context = app(DotContext::class)->read($task, $this->actor);
        $m->update(['text_body' => 'Изменено: фланцы 30 шт.']);
        try {
            app(DotContext::class)->save($task, $this->actor, $this->recommendation($m), $context['version']);
            $this->fail('Changed source accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('request', $e->errors());
        }
        $context = app(DotContext::class)->read($task->fresh(), $this->actor);
        $data = $this->recommendation($m);
        $data['references'] = ['message:999999'];
        $this->expectException(ValidationException::class);
        app(DotContext::class)->save($task->fresh(), $this->actor, $data, $context['version']);
    }

    public function test_access_is_revoked_when_actor_or_mailbox_loses_permission(): void
    {
        $task = $this->task();
        $this->assertTrue(app(DotReview::class)->canAccess($task, $this->actor));
        $this->actor->update(['is_active' => false]);
        $this->assertFalse(app(DotReview::class)->canAccess($task, $this->actor));
        $this->actor->update(['is_active' => true]);
        $other = User::factory()->create();
        $this->box->users()->attach($other);
        $this->assertFalse(app(DotReview::class)->canAccess($task->fresh(), $this->actor));
    }

    public function test_supplier_direct_reply_uses_explicit_deal_but_references_only_stays_in_its_branch(): void
    {
        $client = $this->incoming();
        $supplier = Supplier::create(['name' => 'Fixture supplier', 'code' => 'dot-fixture', 'is_active' => true]);
        $branch = $this->incoming('Ответ поставщика', ['source_thread_id' => $client->thread_id, 'supplier_id' => $supplier->id])->thread;
        $case = OfficeAssistantCase::create(['mail_thread_id' => $client->thread_id, 'assistant_id' => $this->actor->id, 'claimed_at' => now()]);
        OfficeAssistantDraft::create(['case_id' => $case->id, 'key' => 'fixture', 'version' => 1, 'kind' => 'supplier_request', 'mail_thread_id' => $branch->id,
            'payload' => ['recipient' => 'supplier@example.test']]);
        $sent = CrmMailMessage::create(['thread_id' => $branch->id, 'mailbox_id' => $this->box->id, 'direction' => 'outgoing', 'from_email' => 'review@example.test',
            'message_id' => '<fixture-request@example.test>', 'sent_at' => now(), 'text_body' => 'Запрашиваем фланцы 16 шт.']);
        $reply = $this->incoming('Есть 16 шт., цена 10 BYN, срок завтра.', fields: ['from_email' => 'supplier@example.test', 'in_reply_to' => $sent->message_id]);
        $task = DotReviewTask::where('message_id', $reply->id)->sole();
        $this->assertSame($client->thread_id, $task->thread_id);
        $this->assertSame($reply->thread_id, $task->source_thread_id);
        $this->assertSame('supplier_reply', $task->event_type);
        $this->assertSame('explicit', $task->link_state);
        $forward = $this->incoming('Переслан ответ поставщика', fields: ['from_email' => 'other@example.test', 'metadata' => ['references' => $sent->message_id]]);
        $uncertain = DotReviewTask::where('message_id', $forward->id)->sole();
        $this->assertSame($forward->thread_id, $uncertain->thread_id);
        $this->assertSame('review', $uncertain->link_state);
        $this->assertStringContainsString('не подтверждена', $uncertain->link_note);
    }

    public function test_current_flange_document_and_two_sent_candidates_do_not_become_old_valve_or_repeat_requests(): void
    {
        $old = $this->incoming('Нужен старый клапан DN25, 1 шт.');
        $files = [];
        foreach (['specification.docx' => 'Фланцы DN50 PN16, количество 16 шт.',
            'company.docx' => 'УНП 123456789; юридический адрес: Минск; директор; IBAN BY00; банк'] as $name => $text) {
            $path = 'crm-mail-attachments/fixture/'.$name;
            Storage::disk('local')->put($path, '');
            $zip = new \ZipArchive;
            $zip->open(Storage::disk('local')->path($path), \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.htmlspecialchars($text).'</w:t></w:r></w:p></w:body></w:document>');
            $zip->close();
            $files[] = ['name' => $name, 'path' => $path];
        }
        $files[] = ['name' => 'logo.png', 'path' => 'crm-mail-attachments/fixture/logo.png'];
        $fresh = CrmMailMessage::create(['thread_id' => $old->thread_id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming',
            'from_email' => 'buyer@example.test', 'text_body' => 'Прошу КП по новому вложению.', 'received_at' => now(), 'metadata' => ['attachments' => $files]]);
        $sentIds = [];
        foreach ([1, 2] as $n) {
            $thread = $this->incoming('Не связанная явно ветка '.$n)->thread;
            $sentIds[] = CrmMailMessage::create(['thread_id' => $thread->id, 'mailbox_id' => $this->box->id,
                'direction' => 'outgoing', 'from_email' => 'review@example.test', 'sent_at' => now(), 'text_body' => 'Просим цену и срок на фланцы DN50 PN16, 16 шт.'])->id;
        }
        $task = $this->task($fresh);
        $context = app(DotContext::class)->read($task, $this->actor);
        $this->assertSame('Прошу КП по новому вложению.', $context['new_text']);
        $this->assertStringContainsString('Фланцы DN50', $context['documents'][0]['text']);
        $this->assertSame('buyer_details', $context['documents'][1]['role']);
        $this->assertSame('manual_view', $context['documents'][2]['role']);
        $this->assertEqualsCanonicalizing($sentIds, $context['candidates']->modelKeys());
        $this->assertCount(2, $context['messages']);
        foreach ($sentIds as $id) {
            $this->assertArrayHasKey('candidate_message:'.$id, $context['references']);
        }
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        $this->assertStringContainsString('не доказывает', $context['onec_note']);
    }

    public function test_rollback_does_not_leave_a_task_and_marketing_has_no_task(): void
    {
        DB::beginTransaction();
        $m = $this->incoming();
        DB::rollBack();
        $this->assertDatabaseMissing('crm_mail_messages', ['id' => $m->id]);
        $this->assertDatabaseCount('dot_review_tasks', 0);
        $marketing = $this->incoming('Распродажа котлов! Скидка 10%, отписаться от рассылки.');
        $this->assertNull(app(DotReview::class)->incoming($marketing->id));
        $this->assertDatabaseCount('dot_review_tasks', 0);
    }

    public function test_native_task_page_denies_client_and_private_mailbox(): void
    {
        $task = $this->task();
        $client = User::factory()->create(['role' => 'client', 'is_active' => true]);
        Livewire::actingAs($client)->test(ViewDotReviewTask::class, ['record' => $task->id])->assertForbidden();
        $this->box->users()->attach($client);
        Livewire::actingAs($this->actor)->test(ViewDotReviewTask::class, ['record' => $task->id])->assertNotFound();
    }

    public function test_manager_confirms_sent_branch_once_without_merging_or_changing_deal_result(): void
    {
        $client = $this->incoming(thread: ['sales_stage' => 'negotiation']);
        $task = $this->task($client);
        $supplier = $this->incoming('Ветка поставщика');
        $sent = CrmMailMessage::create(['thread_id' => $supplier->thread_id, 'mailbox_id' => $this->box->id,
            'direction' => 'outgoing', 'from_email' => 'review@example.test', 'sent_at' => now(), 'text_body' => 'Запрашиваем фланцы DN50, 16 шт.']);
        $context = app(DotContext::class)->read($task, $this->actor);
        $this->assertContains($sent->id, $context['candidates']->modelKeys());
        Livewire::actingAs($this->actor)->test(ViewDotReviewTask::class, ['record' => $task->id])
            ->callAction('linkDotCorrespondence', ['context_version' => $context['version'], 'message_id' => $sent->id, 'confirm_relation' => true])
            ->assertHasNoActionErrors();
        $this->assertNull($supplier->thread->fresh()->source_thread_id);
        $this->assertSame($client->thread_id, $sent->fresh()->metadata['dot_deal_link']['thread_id']);
        $this->assertSame($this->actor->id, $sent->fresh()->metadata['dot_deal_link']['confirmed_by']);
        $this->assertSame('negotiation', $client->thread->fresh()->sales_stage);
        $this->assertSame($this->actor->id, $supplier->thread->fresh()->assigned_user_id);
        $this->assertSame($supplier->thread_id, $sent->fresh()->thread_id);
        $updated = app(DotContext::class)->read($task->fresh(), $this->actor);
        $this->assertTrue($updated['candidates']->isEmpty());
        $this->assertContains($sent->id, $updated['messages']->modelKeys());
        $this->expectException(ValidationException::class);
        app(DotContext::class)->linkCorrespondence($task, $this->actor, $sent->id, $context['version']);
    }

    public function test_cached_context_does_not_keep_access_after_mailbox_disabled_or_message_moved(): void
    {
        $m = $this->incoming();
        $task = $this->task($m);
        app(DotContext::class)->read($task, $this->actor);
        $this->box->update(['is_enabled' => false]);
        $this->assertFalse(app(DotReview::class)->canAccess($task, $this->actor));
        $this->box->update(['is_enabled' => true]);
        $other = $this->incoming()->thread;
        $m->update(['thread_id' => $other->id]);
        $this->assertFalse(app(DotReview::class)->canAccess($task, $this->actor));
    }

    public function test_two_deals_in_same_supplier_thread_link_only_their_own_outgoing_and_direct_answer(): void
    {
        $client = $this->incoming('Нужны реле DN50, 16 шт.');
        $other = $this->incoming('Нужен насос PUMP-90, 1 шт.');
        $task = $this->task($client);
        $otherTask = $this->task($other);
        $branch = $this->incoming('Переписка поставщика')->thread;
        $request = CrmMailMessage::create(['thread_id' => $branch->id, 'mailbox_id' => $this->box->id, 'direction' => 'outgoing',
            'from_email' => 'review@example.test', 'to' => [['email' => 'supplier@example.test']], 'message_id' => '<relay@example.test>',
            'sent_at' => now(), 'text_body' => 'Просим реле DN50, 16 шт.']);
        $context = app(DotContext::class)->read($task, $this->actor);
        app(DotContext::class)->linkCorrespondence($task, $this->actor, $request->id, $context['version']);
        $reply = CrmMailMessage::create(['thread_id' => $branch->id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming',
            'from_email' => 'supplier@example.test', 'in_reply_to' => $request->message_id, 'message_id' => '<relay-answer@example.test>',
            'received_at' => now(), 'text_body' => 'Реле есть, паспорт во вложении.']);
        $replyTask = DotReviewTask::where('message_id', $reply->id)->sole();
        $this->assertSame($client->thread_id, $replyTask->thread_id);
        $pump = CrmMailMessage::create(['thread_id' => $branch->id, 'mailbox_id' => $this->box->id, 'direction' => 'outgoing',
            'from_email' => 'review@example.test', 'to' => [['email' => 'supplier@example.test']], 'message_id' => '<pump@example.test>',
            'in_reply_to' => $reply->message_id, 'sent_at' => now(), 'text_body' => 'Теперь другой запрос: насос PUMP-90, 1 шт.']);
        $context = app(DotContext::class)->read($otherTask, $this->actor);
        app(DotContext::class)->linkCorrespondence($otherTask, $this->actor, $pump->id, $context['version']);
        $a = app(DotContext::class)->read($task->fresh(), $this->actor);
        $b = app(DotContext::class)->read($otherTask->fresh(), $this->actor);
        $this->assertContains($reply->id, $a['messages']->modelKeys());
        $this->assertNotContains($pump->id, $a['messages']->modelKeys());
        $this->assertNotContains($request->id, $b['messages']->modelKeys());
        $this->assertNotContains($reply->id, $b['messages']->modelKeys());
        $this->assertContains($pump->id, $b['messages']->modelKeys());
        $projection = app(DealCorrespondence::class)->read($client->thread_id, $this->actor);
        $this->assertCount(1, $projection['rows']);
        $this->assertEqualsCanonicalizing([$request->id, $reply->id], $projection['rows'][0]['messages']->pluck('id')->all());
        $forward = $this->incoming('Ответ с нового адреса', fields: ['from_email' => 'unknown@example.test', 'in_reply_to' => $request->message_id]);
        $unresolved = DotReviewTask::where('message_id', $forward->id)->sole();
        $this->assertSame($forward->thread_id, $unresolved->thread_id);
        $this->assertSame('review', $unresolved->link_state);
        $this->assertNull($branch->fresh()->source_thread_id);
    }

    public function test_native_case_reuses_its_invoice_and_contract_and_ready_does_not_change_commercial_stage(): void
    {
        $message = $this->incoming('Согласны на две позиции, просим договор.', ['sales_stage' => 'negotiation']);
        $task = $this->task($message);
        $invoice = CommercialDocument::create(['type' => 'invoice', 'status' => 'draft',
            'crm_mail_thread_id' => $message->thread_id, 'manager_id' => $this->actor->id, 'created_by' => $this->actor->id,
            'currency' => 'BYN', 'total' => 186.43, 'client_name' => 'Synthetic buyer']);
        $contract = CommercialContract::create(['commercial_document_id' => $invoice->id,
            'created_by' => $this->actor->id, 'status' => 'generated', 'seller_snapshot' => ['name' => 'Synthetic seller'],
            'buyer_snapshot' => ['name' => 'Synthetic buyer'], 'terms_snapshot' => []]);
        $url = CommercialDocumentResource::getUrl('view', ['record' => $invoice]);
        foreach ([1, 2] as $attempt) {
            Livewire::actingAs($this->actor)->test(ViewCrmMailThread::class, ['record' => $message->thread_id])
                ->assertActionHasUrl('mail_invoice_handoff', $url)->assertSee($contract->number);
        }
        Livewire::actingAs($this->actor)->test(ViewDotReviewTask::class, ['record' => $task->id])
            ->mountAction('writeDotRecommendation')->setActionData($this->recommendation($message))
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('ready', $task->fresh()->state);
        $this->assertSame('negotiation', $message->thread->fresh()->sales_stage);
        $this->assertSame($this->actor->id, $message->thread->fresh()->assigned_user_id);
        $this->assertSame('Manager note stays', $message->thread->fresh()->manager_note);
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertDatabaseCount('commercial_contracts', 1);
        $this->assertDatabaseCount('dot_review_tasks', 1);
        $this->assertDatabaseCount('orders', 0);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
}
