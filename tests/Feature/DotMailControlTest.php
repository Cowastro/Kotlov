<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\Pages\ViewCrmMailThread;
use App\Filament\Resources\DotReviewTasks\Pages\ViewDotReviewTask;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\DotReviewConnection;
use App\Models\DotReviewTask;
use App\Models\User;
use App\Services\CrmMail\IncomingMailTelegramNotifier;
use App\Services\DotReview\DotContext;
use App\Services\DotReview\DotMailControl;
use App\Services\DotReview\DotSignals;
use App\Services\TelegramApi;
use Filament\Notifications\Livewire\DatabaseNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class DotMailControlTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private CrmMailbox $box;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->travelTo(now()->startOfSecond());
        config(['office_assistant.enabled' => false, 'mail_intent.enabled' => false, 'services.telegram.bot_token' => '123:fixture', 'services.telegram.mail_chat_id' => '-100123']);
        $this->owner = User::factory()->create(['role' => 'manager', 'is_active' => true, 'is_crm_user' => true]);
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_crm_user' => true]);
        $this->box = CrmMailbox::create(['name' => 'Shared fixture', 'email' => 'shared@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        DotReviewConnection::create(['id' => 1, 'enabled' => false, 'mailbox_ids' => [$this->box->id], 'event_types' => ['customer_message'],
            'telegram_chat_id' => '-100123', 'telegram_bot_id' => '123', 'updated_by' => $this->admin->id, 'enabled_at' => now()->subMinute()]);
    }

    private function incoming(string $body = 'Просим рассчитать насос PUMP-90, 2 шт.', array $fields = []): CrmMailMessage
    {
        $thread = CrmMailThread::create(['mailbox_id' => $this->box->id, 'thread_key' => uniqid('control'), 'participant_email' => 'private@example.test',
            'subject' => 'PRIVATE-SUBJECT', 'status' => 'in_progress', 'assigned_user_id' => $this->owner->id, 'manager_note' => 'Existing manager note']);

        return CrmMailMessage::create($fields + ['mailbox_id' => $this->box->id, 'thread_id' => $thread->id, 'direction' => 'incoming', 'from_email' => 'private@example.test',
            'subject' => 'PRIVATE-SUBJECT', 'text_body' => $body, 'received_at' => now()]);
    }

    public function test_pause_creates_one_assigned_internal_control_without_body_or_telegram(): void
    {
        $message = $this->incoming('Просим КП на насос PUMP-90, 2 шт. PRIVATE-BODY +375291111111');
        $this->mock(TelegramApi::class)->shouldNotReceive('sendMessage');
        $notifier = app(IncomingMailTelegramNotifier::class);
        $this->assertFalse($notifier->send($message));
        $this->assertFalse($notifier->send($message));
        $notice = $this->owner->notifications()->sole();
        $this->assertSame($message->id, $notice->data['dot_mail_control']['message_id']);
        $this->assertSame($this->owner->id, $notice->data['dot_mail_control']['controller_id']);
        $this->assertSame(now()->addMinutes(15)->toIso8601String(), $notice->data['dot_mail_control']['due_at']);
        $serialized = json_encode($notice->data, JSON_UNESCAPED_UNICODE);
        foreach (['PRIVATE-BODY', 'PRIVATE-SUBJECT', 'private@example.test', '+375291111111', 'PUMP-90'] as $private) {
            $this->assertStringNotContainsString($private, $serialized);
        }
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('dot_review_tasks', 0);
        $this->assertSame($this->owner->id, $message->thread->fresh()->assigned_user_id);
        $this->assertSame('Existing manager note', $message->thread->fresh()->manager_note);
        Livewire::actingAs($this->owner)->test(DatabaseNotifications::class)->assertSee('Резервный контроль')->assertSee('Контроль до');
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_actionable_excluded_event_has_control_but_marketing_does_not(): void
    {
        DotReviewConnection::find(1)->update(['enabled' => true]);
        $cooperation = $this->incoming('Предлагаем сотрудничество, производим насосы. Дилерские условия обсудим.');
        app(IncomingMailTelegramNotifier::class)->send($cooperation);
        $this->assertDatabaseMissing('dot_review_tasks', ['message_id' => $cooperation->id]);
        $this->assertCount(1, $this->owner->notifications);
        $marketing = $this->incoming('Акция! Предлагаем скидки на котлы. Отписаться от рассылки.');
        app(IncomingMailTelegramNotifier::class)->send($marketing);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_failed_signal_and_retries_keep_one_control_and_one_dot_id(): void
    {
        DotReviewConnection::find(1)->update(['enabled' => true]);
        $m = $this->incoming();
        $task = DotReviewTask::where('message_id', $m->id)->sole();
        $api = $this->mock(TelegramApi::class);
        $api->shouldReceive('sendMessage')->twice()->andReturn(['ok' => false, 'error_code' => 500], ['ok' => true, 'result' => ['message_id' => 1]]);
        $this->assertFalse(app(DotSignals::class)->send($task->id));
        $before = $this->owner->notifications()->sole();
        app(IncomingMailTelegramNotifier::class)->send($m);
        app(DotSignals::class)->retry($task, $this->owner);
        $this->assertTrue(app(DotSignals::class)->send($task->id));
        app(IncomingMailTelegramNotifier::class)->send($m);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('dot_review_tasks', 1);
        $this->assertSame('waiting', $task->fresh()->state);
        $this->assertSame('accepted', $task->fresh()->signal_state);
        $this->assertNull($task->fresh()->result);
        $after = $this->owner->notifications()->sole();
        $this->assertSame($before->id, $after->id);
        $this->assertSame($before->data, $after->data);
        $this->assertNull($after->read_at);
        Livewire::actingAs($this->owner)->test(DatabaseNotifications::class)
            ->assertSee('Резервный контроль')->assertSee('Контроль до')->assertDontSee('PRIVATE-SUBJECT');
    }

    public function test_unknown_transport_outcome_keeps_control_visible(): void
    {
        DotReviewConnection::find(1)->update(['enabled' => true]);
        $m = $this->incoming();
        $task = DotReviewTask::where('message_id', $m->id)->sole();
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()->andThrow(new \RuntimeException('private transport error'));
        app(DotSignals::class)->send($task->id);
        $this->assertSame('uncertain', $task->fresh()->signal_state);
        $this->assertCount(1, $this->owner->unreadNotifications);
    }

    public function test_delivered_task_has_no_new_fallback_and_inactive_owner_uses_controller(): void
    {
        DotReviewConnection::find(1)->update(['enabled' => true]);
        $m = $this->incoming();
        $task = DotReviewTask::where('message_id', $m->id)->sole();
        $task->update(['signal_state' => 'accepted']);
        $this->assertFalse(app(DotMailControl::class)->ensure($m));
        $this->owner->update(['is_active' => false]);
        $task->update(['signal_state' => 'failed']);
        $this->assertTrue(app(DotMailControl::class)->ensure($m));
        $this->assertCount(1, $this->admin->notifications);
        $this->assertCount(0, $this->owner->notifications);
    }

    public function test_outside_selected_mailboxes_uses_unchanged_legacy_notification(): void
    {
        DotReviewConnection::find(1)->update(['mailbox_ids' => []]);
        $m = $this->incoming();
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()->withArgs(fn ($chat, $text) => $chat === '-100123' && str_contains($text, 'PRIVATE-SUBJECT'))
            ->andReturn(['ok' => true, 'result' => ['message_id' => 1]]);
        $this->assertTrue(app(IncomingMailTelegramNotifier::class)->send($m));
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_control_is_rerouted_without_a_duplicate_or_deadline_reset_when_owner_becomes_inactive(): void
    {
        $m = $this->incoming();
        app(DotMailControl::class)->ensure($m);
        $notice = $this->owner->notifications()->sole();
        $due = $notice->data['dot_mail_control']['due_at'];
        $this->owner->update(['is_active' => false]);
        $this->travel(2)->minutes();
        app(DotMailControl::class)->ensure($m);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame($this->admin->id, (int) $notice->fresh()->notifiable_id);
        $this->assertSame($due, $notice->fresh()->data['dot_mail_control']['due_at']);
    }

    public function test_isolated_contract_one_test_letter_one_signal_and_one_native_recommendation_is_not_real_dot_execution(): void
    {
        DotReviewConnection::find(1)->update(['enabled' => true]);
        $message = $this->incoming('Нужны 2 насоса PUMP-90. Synthetic fixture, not a real customer.');
        $task = DotReviewTask::where('message_id', $message->id)->sole();
        $signal = null;
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()->withArgs(function ($chat, $text) use (&$signal, $task) {
            $signal = $text;

            return $text === 'KOTLOV_DOT_V1 customer_message DOT-'.$task->id."\n".$task->cardUrl();
        })->andReturn(['ok' => true, 'result' => ['message_id' => 999]]);
        app(DotSignals::class)->send($task->id);
        $this->assertSame(2, count(explode("\n", $signal)));
        $this->assertStringNotContainsString('PUMP-90', $signal);
        $this->assertSame('waiting', $task->fresh()->state);
        // Test operator supplies a fixture through the real form. This does NOT claim that current Dot ran.
        $context = app(DotContext::class)->read($task, $this->owner);
        $result = ['request' => 'Нужны 2 насоса PUMP-90.', 'already_done' => 'Есть одно входящее; внешних запросов не было.',
            'confirmed' => 'Количество — 2 шт., источник: тестовое входящее. Наличие и цена не подтверждены.',
            'recommendation' => 'Уточнить требуемую рабочую точку и питание перед подбором.',
            'next_message' => 'Подскажите требуемую подачу, напор и питание. Отдел продаж KOTLOV.BY',
            'references' => ['message:'.$message->id]];
        Livewire::actingAs($this->owner)->test(ViewDotReviewTask::class, ['record' => $task->id])
            ->callAction('writeDotRecommendation', $result + ['context_version' => $context['version']])->assertHasNoActionErrors();
        Livewire::actingAs($this->owner)->test(ViewCrmMailThread::class, ['record' => $message->thread_id])
            ->assertSee('Уточнить требуемую рабочую точку');
        $this->assertFalse(app(DotSignals::class)->send($task->id));
        DotReviewConnection::find(1)->update(['enabled' => false]);
        app(IncomingMailTelegramNotifier::class)->send($message);
        $this->assertDatabaseCount('dot_review_tasks', 1);
        $this->assertSame($result, $task->fresh()->result);
        $this->assertSame($this->owner->id, $message->thread->fresh()->assigned_user_id);
        $this->assertSame(1, (int) DB::table('office_assistant_controls')->where('id', 1)->value('paused'));
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_one_undelivered_signal_keeps_one_assigned_control_and_task_after_deadline(): void
    {
        DotReviewConnection::find(1)->update(['enabled' => true]);
        $message = $this->incoming();
        $message->thread->update(['sales_stage' => 'negotiation']);
        $task = DotReviewTask::where('message_id', $message->id)->sole();
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()->andReturn(['ok' => false, 'error_code' => 503]);
        $this->assertFalse(app(DotSignals::class)->send($task->id));
        $notice = $this->owner->notifications()->sole();
        $due = $notice->data['dot_mail_control']['due_at'];
        $this->travel(20)->minutes();
        app(IncomingMailTelegramNotifier::class)->send($message);
        app(IncomingMailTelegramNotifier::class)->send($message);
        $after = $this->owner->notifications()->sole();
        $this->assertTrue(Carbon::parse($due)->isPast());
        $this->assertSame($notice->id, $after->id);
        $this->assertSame($notice->data, $after->data);
        $this->assertNull($after->read_at);
        $this->assertSame(url('/admin/crm-mail-threads/'.$message->thread_id).'#message-'.$message->id, $after->data['actions'][0]['url']);
        Livewire::actingAs($this->owner)->test(DatabaseNotifications::class)->assertSee('Резервный контроль')->assertSee('Контроль до');
        Livewire::actingAs($this->owner)->test(ViewCrmMailThread::class, ['record' => $message->thread_id])->assertSuccessful()->assertSee('Ожидает разбора');
        Livewire::actingAs($this->owner)->test(ViewDotReviewTask::class, ['record' => $task->id])->assertSuccessful()->assertSee('результат ещё не сохранён');
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('dot_review_tasks', 1);
        $this->assertSame('failed', $task->fresh()->signal_state);
        $this->assertSame(1, $task->fresh()->signal_attempts);
        $this->assertSame('waiting', $task->fresh()->state);
        $this->assertNull($task->fresh()->result);
        $this->assertSame('negotiation', $message->thread->fresh()->sales_stage);
        $this->assertSame($this->owner->id, $message->thread->fresh()->assigned_user_id);
        $this->assertSame('Existing manager note', $message->thread->fresh()->manager_note);
        $this->assertSame(1, (int) DB::table('office_assistant_controls')->where('id', 1)->value('paused'));
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
}
