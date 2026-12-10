<?php

namespace Tests\Feature;

use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * «Клиенты ждут ответа» excludes 21vek.by and its subdomains only, case-insensitive (as the pilot
 * in #854). A foreign domain that merely ends in "21vek.by" stays in the queue. Checked on both
 * levels — the thread participant and the sender of the incoming letter — and in the report.
 */
class CrmMailMarketplaceDomainTest extends TestCase
{
    use RefreshDatabase;

    private CrmMailbox $mailbox;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail_intent.enabled' => false]);
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'UTC')); // 15:00 Minsk
        $this->mailbox = CrmMailbox::query()->create(['name' => 'Vek', 'email' => 'vek-test@kotlov.by', 'username' => 'vek-test@kotlov.by', 'is_enabled' => true]);
    }

    /** @return array<string, array{0: string, 1: bool}> address => is the marketplace */
    public static function addresses(): array
    {
        return [
            'marketplace' => ['orders@21vek.by', true],
            'marketplace, any case and spaces' => ['  Orders@21VEK.By ', true],
            'marketplace subdomain' => ['noreply@mail.21vek.by', true],
            'marketplace subdomain, any case' => ['NoReply@Mail.21Vek.BY', true],
            'foreign domain ending in 21vek.by' => ['client@my21vek.by', false],
            'foreign subdomain ending in 21vek.by' => ['client@shop.not21vek.by', false],
            'ordinary client' => ['client@example.com', false],
        ];
    }

    #[DataProvider('addresses')]
    public function test_participant_address(string $email, bool $marketplace): void
    {
        $thread = $this->thread($email);
        $this->incoming($thread, 'client@example.com');

        $this->assertSame($marketplace ? '21vek' : null, $thread->clientThreadExclusion());
        $this->assertSame(CrmMailThread::isMarketplaceEmail($email), $marketplace);
        $this->assertQueue($thread, ! $marketplace);
        $this->assertReport($thread, $marketplace ? 'hidden:21vek:' : 'shown:waiting:');
    }

    #[DataProvider('addresses')]
    public function test_sender_of_incoming_letter(string $email, bool $marketplace): void
    {
        $thread = $this->thread('client@example.com');
        $this->incoming($thread, $email);

        $this->assertNull($thread->clientThreadExclusion());
        $this->assertQueue($thread, ! $marketplace);
        $this->assertReport($thread, $marketplace ? 'hidden:21vek:' : 'shown:waiting:');
    }

    private function assertQueue(CrmMailThread $thread, bool $shown): void
    {
        $this->assertSame($shown, CrmMailThread::query()->whereKey($thread->id)->clientAwaitingReply()->exists());
        $this->assertSame($shown, CrmMailThread::query()->whereKey($thread->id)->clientAwaitingReply(CrmMailThread::clientWaitingRecentSince())->exists());
    }

    private function assertReport(CrmMailThread $thread, string $expected): void
    {
        $this->assertSame(0, Artisan::call('crm-mail:clients-awaiting-reply-report'));
        $this->assertStringContainsString("audit.clients_awaiting.thread={$thread->id}:{$expected}", Artisan::output());
    }

    private function thread(string $email): CrmMailThread
    {
        return $this->mailbox->threads()->create([
            'thread_key' => fake()->uuid(), 'participant_email' => $email, 'participant_name' => 'Участник',
            'subject' => 'Запрос', 'status' => 'waiting_manager', 'last_message_at' => now(),
        ]);
    }

    private function incoming(CrmMailThread $thread, string $from): void
    {
        $thread->messages()->create([
            'mailbox_id' => $this->mailbox->id, 'direction' => 'incoming', 'from_email' => $from,
            'subject' => 'Запрос', 'text_body' => 'Нужен котёл на 24 кВт, пришлите цену.', 'received_at' => now()->subHour(), 'is_read' => true,
        ]);
    }
}
