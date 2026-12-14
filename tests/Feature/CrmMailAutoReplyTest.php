<?php

namespace Tests\Feature;

use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Services\CrmMail\ImapMailboxSynchronizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeImap;
use Tests\TestCase;

/**
 * Confirmed auto-replies (RFC 3834 «Auto-Submitted: auto-replied», «X-Autoreply: yes») with the
 * classifier off: the IMAP sync stores one normalized flag, the customer queue ignores flagged letters.
 * The path is exercised end to end through ImapMailboxSynchronizer::sync() with the imap_* functions
 * replaced by tests/Support/FakeImap.php (namespaced stubs, used whether or not the extension is installed).
 */
class CrmMailAutoReplyTest extends TestCase
{
    use RefreshDatabase;

    private CrmMailbox $mailbox;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('tests/Support/FakeImap.php');
        FakeImap::reset();
        config(['mail_intent.enabled' => false]);
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'UTC')); // 15:00 Minsk
        $this->mailbox = CrmMailbox::query()->create(['name' => 'Auto', 'email' => 'auto-test@kotlov.by', 'username' => 'auto-test@kotlov.by',
            'imap_host' => 'imap.fake-mailbox.invalid', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'imap_folder' => 'INBOX', 'password' => 'fake-imap-fixture', 'is_enabled' => true]);
    }

    /** @return array<string, array{0: string, 1: string|null}> */
    public static function headerFlags(): array
    {
        return [
            'auto-replied' => ["Auto-Submitted: auto-replied\r\n", 'yes'],
            'auto-replied with parameter, folded, any case' => ["AUTO-SUBMITTED:\r\n  Auto-Replied; owner-email=\"x@example.com\"\r\n", 'yes'],
            'x-autoreply yes' => ["X-Autoreply: yes\r\n", 'yes'],
            'auto-submitted no' => ["Auto-Submitted: no\r\n", null],
            'auto-generated is not an auto-reply' => ["Auto-Submitted: auto-generated\r\n", null],
            'x-autoreply other value' => ["X-Autoreply: maybe\r\n", null],
            'header name only inside another header' => ["X-Original-Auto-Submitted: auto-replied\r\nSubject: Auto-Submitted: auto-replied\r\n", null],
            'no header' => ['', null],
        ];
    }

    #[DataProvider('headerFlags')]
    public function test_sync_stores_only_the_normalized_flag(string $extraHeaders, ?string $expected): void
    {
        FakeImap::add(1, 'client@example.com', 'Автоматический ответ: Котёл', 'Я в отпуске до понедельника.', now()->subMinute(), 'out-1@kotlov.by', $extraHeaders);

        $this->syncThroughFake();

        $message = CrmMailMessage::query()->where('imap_uid', 1)->sole();
        $this->assertSame($expected, $message->metadata['auto_reply'] ?? null);
        $this->assertStringNotContainsString('Auto-Submitted', json_encode($message->metadata, JSON_UNESCAPED_UNICODE), 'Raw headers are not stored');
        $this->assertStringNotContainsString('owner-email', json_encode($message->metadata, JSON_UNESCAPED_UNICODE));
    }

    public function test_auto_reply_does_not_requeue_answered_thread_nor_reset_the_deadline(): void
    {
        [$thread] = $this->answeredThread();
        $deadline = now()->addDays(2)->startOfMinute();
        $thread->forceFill(['status' => 'waiting_customer', 'sales_stage' => 'proposal_sent', 'next_follow_up_at' => $deadline])->save();

        FakeImap::add(2, 'client@example.com', 'Автоматический ответ: Re: Котёл', 'Я в отпуске до понедельника.', now()->subMinute(), 'out-1@kotlov.by', "Auto-Submitted: auto-replied\r\n");
        $this->syncThroughFake();

        $auto = CrmMailMessage::query()->where('imap_uid', 2)->sole();
        $this->assertSame($thread->id, $auto->thread_id, 'The auto-reply joins the thread by In-Reply-To');
        $thread->refresh();
        $this->assertSame('waiting_customer', $thread->status);
        $this->assertSame('proposal_sent', $thread->sales_stage);
        $this->assertTrue($thread->next_follow_up_at->equalTo($deadline), 'Deadline is not reset');
        $this->assertNull($this->row($thread), 'Answered thread does not return to the queue');
    }

    public function test_auto_reply_does_not_reset_the_wait_of_a_waiting_thread(): void
    {
        $thread = $this->mailbox->threads()->create(['thread_key' => 'wait', 'participant_email' => 'client@example.com', 'subject' => 'Насос', 'status' => 'new', 'last_message_at' => now()]);
        $thread->messages()->create(['mailbox_id' => $this->mailbox->id, 'direction' => 'incoming', 'message_id' => 'in-1@example.com', 'from_email' => 'client@example.com',
            'subject' => 'Насос', 'text_body' => 'Нужен насос', 'received_at' => now()->subHours(6), 'is_read' => true]);

        FakeImap::add(3, 'client@example.com', 'Автоматический ответ: Насос', 'Я в отпуске.', now()->subHour(), 'in-1@example.com', "X-Autoreply: yes\r\n");
        $this->syncThroughFake();

        $row = $this->row($thread);
        $this->assertTrue($row->reply_waiting_since->equalTo(now()->subHours(6)));
        $this->assertTrue($row->client_last_incoming_at->equalTo(now()->subHours(6)));
    }

    public function test_real_new_customer_letter_after_auto_reply_stays_visible(): void
    {
        [$thread] = $this->answeredThread();
        FakeImap::add(4, 'client@example.com', 'Автоматический ответ: Re: Котёл', 'Я в отпуске.', now()->subHours(2), 'out-1@kotlov.by', "Auto-Submitted: auto-replied\r\n");
        FakeImap::add(5, 'client@example.com', 'Re: Котёл', 'Вернулся, пришлите счёт на котёл.', now()->subHour(), 'out-1@kotlov.by');
        $this->syncThroughFake();

        $this->assertSame(2, CrmMailMessage::query()->where('thread_id', $thread->id)->where('direction', 'incoming')->where('received_at', '>', now()->subHours(3))->count());
        $row = $this->row($thread);
        $this->assertNotNull($row, 'A genuine letter is never hidden');
        $this->assertTrue($row->reply_waiting_since->equalTo(now()->subHour()));
        $this->assertSame('waiting_manager', $thread->refresh()->status);
    }

    public function test_subject_alone_and_old_records_without_flag_behave_as_before(): void
    {
        [$thread] = $this->answeredThread();
        // A legacy row: imported before the flag existed, metadata without auto_reply (or null).
        $thread->messages()->create(['mailbox_id' => $this->mailbox->id, 'direction' => 'incoming', 'from_email' => 'client@example.com',
            'subject' => 'Автоматический ответ: Re: Котёл', 'text_body' => 'Я в отпуске.', 'received_at' => now()->subHours(2), 'metadata' => null, 'is_read' => true]);
        $this->assertNotNull($this->row($thread), 'Without the stored flag nothing is guessed from the subject');

        $other = $this->mailbox->threads()->create(['thread_key' => 'legacy', 'participant_email' => 'other@example.com', 'subject' => 'Бойлер', 'status' => 'new', 'last_message_at' => now()]);
        $other->messages()->create(['mailbox_id' => $this->mailbox->id, 'direction' => 'incoming', 'from_email' => 'other@example.com',
            'subject' => 'Бойлер', 'text_body' => 'Нужен бойлер', 'received_at' => now()->subHours(3), 'metadata' => ['size' => 10, 'references' => null], 'is_read' => true]);
        $this->assertNotNull($this->row($other));

        FakeImap::add(6, 'client@example.com', 'Автоматический ответ: Re: Котёл', 'Я в отпуске.', now()->subMinute(), 'out-1@kotlov.by');
        $this->syncThroughFake();
        $this->assertArrayNotHasKey('auto_reply', CrmMailMessage::query()->where('imap_uid', 6)->sole()->metadata);
    }

    /** @return array{0: CrmMailThread} */
    /** Runs the real sync() and proves it went through the stub, never a network connection. */
    private function syncThroughFake(): void
    {
        app(ImapMailboxSynchronizer::class)->sync($this->mailbox);
        $this->assertGreaterThan(0, FakeImap::$opened, 'sync() must use the IMAP stub, not a real connection');
    }

    private function answeredThread(): array
    {
        $thread = $this->mailbox->threads()->create(['thread_key' => 'answered', 'participant_email' => 'client@example.com', 'subject' => 'Котёл', 'status' => 'waiting_customer', 'last_message_at' => now()]);
        $thread->messages()->create(['mailbox_id' => $this->mailbox->id, 'direction' => 'incoming', 'message_id' => 'in-0@example.com', 'from_email' => 'client@example.com',
            'subject' => 'Котёл', 'text_body' => 'Нужен котёл', 'received_at' => now()->subHours(5), 'is_read' => true]);
        $thread->messages()->create(['mailbox_id' => $this->mailbox->id, 'direction' => 'outgoing', 'message_id' => 'out-1@kotlov.by', 'from_email' => $this->mailbox->email,
            'to' => [['name' => null, 'email' => 'client@example.com']], 'subject' => 'Re: Котёл', 'received_at' => now()->subHours(4), 'sent_at' => now()->subHours(4), 'is_read' => true]);
        $this->assertNull($this->row($thread));

        return [$thread];
    }

    private function row(CrmMailThread $thread): ?CrmMailThread
    {
        return CrmMailThread::query()->whereKey($thread->id)
            ->clientAwaitingReply(CrmMailThread::clientWaitingRecentSince())->withClientReplyWaiting()->first();
    }
}
