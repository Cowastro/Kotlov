<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\Pages\ListCrmMailThreads;
use App\Models\CrmMailAssessment;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Auto-replies and delivery failure notices in «Клиенты ждут ответа».
 * Only signals the sync already stores are used: the sender address of the notice and its exact
 * In-Reply-To link (in_reply_to = message_id of our outgoing letter). Subjects decide nothing.
 */
class CrmMailAwaitingReplyDeliveryNoticeTest extends TestCase
{
    use RefreshDatabase;

    private const DSN_SUBJECT = 'Delivery Status Notification (Failure)';

    private CrmMailbox $mailbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'UTC')); // 15:00 Minsk
        $this->mailbox = CrmMailbox::query()->create(['name' => 'Notices', 'email' => 'notices-test@kotlov.by', 'username' => 'notices-test@kotlov.by', 'is_enabled' => true]);
    }

    public function test_classifier_off_linked_bounce_is_not_a_reply_and_asks_to_check_delivery(): void
    {
        $thread = $this->thread();
        $this->incoming($thread, 'client@example.com', 'Котёл', now()->subHours(5));
        $this->outgoing($thread, 'out-1@kotlov.by', 'client@example.com', now()->subHours(4));
        $this->incoming($thread, 'mailer-daemon@googlemail.com', self::DSN_SUBJECT, now()->subHours(4)->addMinute(), 'out-1@kotlov.by');

        $row = $this->row($thread);
        $this->assertNotNull($row, 'Bounced answer must not count as a reply');
        $this->assertTrue($row->reply_waiting_since->equalTo(now()->subHours(5)), 'Wait starts at the customer letter, not at the notice');
        $this->assertTrue($row->client_last_incoming_at->equalTo(now()->subHours(5)));
        $this->assertTrue($row->reply_delivery_failed_at->equalTo(now()->subHours(4)->addMinute()));

        $this->page()->assertCanSeeTableRecords([$thread])->assertSeeText('Проверить доставку 10.12 11:01');
        $this->artisan('crm-mail:clients-awaiting-reply-report')
            ->expectsOutputToContain('audit.clients_awaiting.thread='.$thread->id.':shown:delivery_failed:20261210T1000:0:-')
            ->assertSuccessful();
    }

    public function test_classifier_on_linked_bounce_marked_service_still_asks_to_check_delivery(): void
    {
        $thread = $this->thread();
        $this->incoming($thread, 'client@example.com', 'Котёл', now()->subHours(5));
        $this->outgoing($thread, 'out-2@kotlov.by', 'client@example.com', now()->subHours(4));
        $this->assess($this->incoming($thread, 'postmaster@mail.example', 'Undelivered Mail Returned to Sender', now()->subHours(3), 'out-2@kotlov.by'), 'service');

        $row = $this->row($thread);
        $this->assertNotNull($row);
        $this->assertNotNull($row->reply_delivery_failed_at);
        $this->assertTrue($row->reply_waiting_since->equalTo(now()->subHours(5)));
    }

    public function test_bounce_without_exact_link_neither_requeues_nor_guesses_the_outgoing(): void
    {
        $thread = $this->thread();
        $this->incoming($thread, 'client@example.com', 'Котёл', now()->subHours(5));
        $this->outgoing($thread, 'out-3@kotlov.by', 'client@example.com', now()->subHours(4));
        $this->incoming($thread, 'mailer-daemon@googlemail.com', self::DSN_SUBJECT, now()->subHours(3)); // no In-Reply-To
        $this->incoming($thread, 'mailer-daemon@googlemail.com', self::DSN_SUBJECT, now()->subHours(2), 'unknown-id@elsewhere');

        $this->assertNull($this->row($thread), 'A notice is not a customer letter, and without an exact link the answer stands');

        $onlyNotice = $this->thread();
        $this->incoming($onlyNotice, 'MAILER-DAEMON@mx.example', self::DSN_SUBJECT, now()->subHour());
        $this->assertNull($this->row($onlyNotice));
        $this->artisan('crm-mail:clients-awaiting-reply-report')
            ->expectsOutputToContain('audit.clients_awaiting.thread='.$thread->id.':hidden:answered_to_client:')
            ->expectsOutputToContain('audit.clients_awaiting.thread='.$onlyNotice->id.':hidden:delivery_notice:')
            ->assertSuccessful();
    }

    public function test_classifier_on_auto_reply_does_not_requeue_or_reset_the_wait(): void
    {
        $answered = $this->thread();
        $this->incoming($answered, 'client@example.com', 'Котёл', now()->subHours(5));
        $this->outgoing($answered, 'out-4@kotlov.by', 'client@example.com', now()->subHours(4));
        $this->assess($this->incoming($answered, 'client@example.com', 'Автоматический ответ: Re: Котёл', now()->subHours(4)->addMinute(), 'out-4@kotlov.by'), 'service');
        $this->assertNull($this->row($answered));

        $waiting = $this->thread();
        $this->incoming($waiting, 'client@example.com', 'Насос', now()->subHours(6));
        $this->assess($this->incoming($waiting, 'client@example.com', 'Автоматический ответ: Насос', now()->subHour()), 'service');
        $row = $this->row($waiting);
        $this->assertTrue($row->reply_waiting_since->equalTo(now()->subHours(6)));
        $this->assertTrue($row->client_last_incoming_at->equalTo(now()->subHours(6)));
    }

    public function test_classifier_off_auto_reply_recognisable_only_by_subject_is_not_hidden(): void
    {
        $thread = $this->thread();
        $this->incoming($thread, 'client@example.com', 'Котёл', now()->subHours(5));
        $this->outgoing($thread, 'out-5@kotlov.by', 'client@example.com', now()->subHours(4));
        $this->incoming($thread, 'client@example.com', 'Автоматический ответ: Re: Котёл', now()->subHours(3), 'out-5@kotlov.by');

        // No stored Auto-Submitted header and no classification: a subject alone hides nothing.
        $this->assertNotNull($this->row($thread));
    }

    public function test_real_customer_letter_under_inherited_dsn_subject_stays_visible(): void
    {
        $thread = $this->thread();
        $this->outgoing($thread, 'out-6@kotlov.by', 'client@example.com', now()->subDays(2));
        $this->incoming($thread, 'mailer-daemon@googlemail.com', self::DSN_SUBJECT, now()->subDays(2)->addMinute(), 'out-6@kotlov.by');
        $this->incoming($thread, 'client@example.com', 'Re: '.self::DSN_SUBJECT, now()->subHour());

        $row = $this->row($thread);
        $this->assertNotNull($row);
        $this->assertTrue($row->client_last_incoming_at->equalTo(now()->subHour()));
        $this->assertNull($row->reply_delivery_failed_at, 'The old failure was before the customer wrote again');
    }

    private function row(CrmMailThread $thread): ?CrmMailThread
    {
        return CrmMailThread::query()->whereKey($thread->id)
            ->clientAwaitingReply(CrmMailThread::clientWaitingRecentSince())->withClientReplyWaiting()->first();
    }

    private function page()
    {
        return Livewire::actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]))
            ->test(ListCrmMailThreads::class)->call('toggleClientsAwaitingReply');
    }

    private function thread(): CrmMailThread
    {
        return $this->mailbox->threads()->create(['thread_key' => fake()->uuid(), 'participant_email' => 'client@example.com', 'subject' => 'Котёл', 'status' => 'waiting_manager', 'last_message_at' => now()]);
    }

    private function incoming(CrmMailThread $thread, string $from, string $subject, Carbon $at, ?string $inReplyTo = null): CrmMailMessage
    {
        return $thread->messages()->create(['mailbox_id' => $this->mailbox->id, 'direction' => 'incoming', 'from_email' => $from, 'subject' => $subject,
            'text_body' => 'Текст', 'in_reply_to' => $inReplyTo, 'received_at' => $at, 'is_read' => true]);
    }

    private function outgoing(CrmMailThread $thread, string $messageId, string $to, Carbon $at): void
    {
        $thread->messages()->create(['mailbox_id' => $this->mailbox->id, 'direction' => 'outgoing', 'message_id' => $messageId, 'from_email' => $this->mailbox->email,
            'to' => [['name' => null, 'email' => $to]], 'subject' => 'Re: Котёл', 'received_at' => $at, 'sent_at' => $at, 'is_read' => true]);
    }

    private function assess(CrmMailMessage $message, string $category): void
    {
        CrmMailAssessment::query()->create(['message_id' => $message->id, 'thread_id' => $message->thread_id, 'input_hash' => str_repeat('d', 64),
            'category' => $category, 'workstream' => 'mail', 'action_required' => false, 'reply_required' => false, 'payload' => []]);
    }
}
