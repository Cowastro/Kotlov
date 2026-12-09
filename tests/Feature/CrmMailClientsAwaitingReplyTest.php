<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\Pages\ListCrmMailThreads;
use App\Models\CrmMailAssessment;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class CrmMailClientsAwaitingReplyTest extends TestCase
{
    use RefreshDatabase;

    private CrmMailbox $mailbox;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        // 00:30 in Minsk on 12.11 = 21:30 UTC on 11.11: «yesterday» starts at 10.11 21:00 UTC.
        $this->travelTo(Carbon::parse('2026-11-11 21:30:00', 'UTC'));
        $this->mailbox = CrmMailbox::create(['name' => 'Info', 'email' => 'info-test@kotlov.by', 'username' => 'info-test@kotlov.by', 'is_enabled' => true]);
        $this->manager = User::factory()->create(['role' => 'manager', 'is_active' => true, 'name' => 'Ирина Ответственная']);
    }

    public function test_yesterdays_request_is_shown_and_older_one_is_not(): void
    {
        $yesterday = $this->thread('buyer@example.com');
        $this->incoming($yesterday, Carbon::parse('2026-11-10 21:05:00', 'UTC')); // 11.11 00:05 Minsk
        $yesterday->update(['assigned_user_id' => $this->manager->id]);
        $older = $this->thread('old@example.com');
        $this->incoming($older, Carbon::parse('2026-11-10 20:55:00', 'UTC')); // 10.11 23:55 Minsk

        $this->page()
            ->assertCanSeeTableRecords([$yesterday])
            ->assertCanNotSeeTableRecords([$older])
            ->assertSeeText('Вход. 11.11 00:05')
            ->assertSeeText('Ирина Ответственная');

        // Without the preset the queue is the usual «Требуют реакции».
        Livewire::actingAs($this->manager)->test(ListCrmMailThreads::class)
            ->set('activeTab', 'needs_response')
            ->assertCanSeeTableRecords([$yesterday, $older]);
    }

    public function test_new_customer_letter_returns_answered_thread_to_the_list(): void
    {
        $thread = $this->thread('buyer@example.com');
        $this->incoming($thread, now()->subHours(5));
        $this->outgoing($thread, now()->subHours(4), 'buyer@example.com');
        $this->page()->assertCanNotSeeTableRecords([$thread]);

        $this->incoming($thread, now()->subHour());
        $this->page()->assertCanSeeTableRecords([$thread]);
    }

    public function test_letter_to_supplier_and_internal_draft_do_not_hide_the_thread(): void
    {
        $thread = $this->thread('buyer@example.com');
        $this->incoming($thread, now()->subHours(3));
        $this->outgoing($thread, now()->subHours(2), 'sales@supplier.by');
        $thread->messages()->create(['mailbox_id' => $this->mailbox->id, 'direction' => 'draft', 'from_email' => $this->mailbox->email, 'to' => [['name' => null, 'email' => 'buyer@example.com']], 'received_at' => now()->subHour(), 'is_read' => true]);

        $this->page()->assertCanSeeTableRecords([$thread]);
    }

    public function test_letter_to_customer_hides_the_thread(): void
    {
        $thread = $this->thread('Buyer@Example.com');
        $this->incoming($thread, now()->subHours(3), 'Buyer@Example.com');
        $this->outgoing($thread, now()->subHours(2), 'buyer@example.com');

        $this->page()->assertCanNotSeeTableRecords([$thread]);
    }

    public function test_regression_supplier_letter_keeps_request_confirmed_reply_removes_new_letter_returns(): void
    {
        $thread = $this->thread('client@example.com');
        $this->incoming($thread, now()->subHours(6));

        $this->outgoing($thread, now()->subHours(5), 'zakaz@supplier.by');
        $this->page()->assertCanSeeTableRecords([$thread]);

        $this->outgoing($thread, now()->subHours(4), 'client@example.com');
        $this->page()->assertCanNotSeeTableRecords([$thread]);

        $this->incoming($thread, now()->subHours(2));
        $this->page()->assertCanSeeTableRecords([$thread])->assertSeeText('Вход. 11.11 22:30');
    }

    public function test_outgoing_without_recipients_is_not_a_reply_and_is_marked_for_checking(): void
    {
        $thread = $this->thread('client@example.com');
        $this->incoming($thread, now()->subHours(3));
        foreach ([null, []] as $recipients) {
            $thread->messages()->create([
                'mailbox_id' => $this->mailbox->id, 'direction' => 'outgoing', 'from_email' => $this->mailbox->email,
                'to' => $recipients, 'received_at' => now()->subHours(2), 'sent_at' => now()->subHours(2), 'is_read' => true,
            ]);
        }

        $this->page()->assertCanSeeTableRecords([$thread])
            ->assertSeeText('Проверить: исходящее без адресатов 11.11 22:30');
        $this->assertSame(1, CrmMailThread::query()->clientAwaitingReply(CrmMailThread::clientWaitingRecentSince())->count());
    }

    public function test_price_lists_service_offers_spam_closed_and_21vek_are_excluded(): void
    {
        $price = $this->thread('prices@supplier.by');
        $this->assess($this->incoming($price, now()->subHours(2)), 'supplier_price', 'purchasing');
        $offer = $this->thread('seo@agency.by');
        $this->assess($this->incoming($offer, now()->subHours(2)), 'marketing', 'mail');
        $spam = $this->thread('spam@example.com', 'spam');
        $this->incoming($spam, now()->subHours(2));
        $closed = $this->thread('closed@example.com', 'closed');
        $this->incoming($closed, now()->subHours(2));
        $vek = $this->thread('orders@21vek.by');
        $this->incoming($vek, now()->subHours(2));
        $supplierThread = $this->thread('manager@supplier.by');
        $supplierThread->update(['supplier_id' => Supplier::query()->create(['name' => 'Поставщик', 'code' => 'test_supplier'])->id]);
        $this->incoming($supplierThread, now()->subHours(2));
        $customer = $this->thread('buyer@example.com');
        $this->assess($this->incoming($customer, now()->subHours(2)), 'customer_request', 'sales');

        $this->page()
            ->assertCanSeeTableRecords([$customer])
            ->assertCanNotSeeTableRecords([$price, $offer, $spam, $closed, $vek, $supplierThread]);
    }

    public function test_deadline_first_then_longest_wait_and_toggle_is_read_only(): void
    {
        $longWait = $this->thread('long@example.com');
        $this->incoming($longWait, now()->subHours(20));
        $shortWait = $this->thread('short@example.com');
        $this->incoming($shortWait, now()->subHours(2));
        $nearDeadline = $this->thread('near@example.com');
        $nearDeadline->update(['next_follow_up_at' => now()->addHours(3)]);
        $this->incoming($nearDeadline, now()->subMinutes(10));
        $overdue = $this->thread('overdue@example.com');
        $overdue->update(['next_follow_up_at' => now()->subHour()]);
        $this->incoming($overdue, now()->subMinutes(5));
        $before = CrmMailThread::query()->orderBy('id')->get(['status', 'updated_at', 'assigned_user_id', 'next_follow_up_at'])->toJson();
        $messages = CrmMailMessage::query()->count();

        $page = Livewire::actingAs($this->manager)->test(ListCrmMailThreads::class)
            ->call('toggleClientsAwaitingReply')
            ->assertSet('activeTab', 'needs_response')
            ->assertSet('clientWaiting', 'recent')
            ->assertCanSeeTableRecords([$overdue, $nearDeadline, $longWait, $shortWait], inOrder: true)
            ->assertSeeText('Клиенты ждут ответа · сегодня и вчера');
        $this->assertSame(4, $page->instance()->clientsAwaitingReplyCount());

        $page->call('toggleClientsAwaitingReply')->assertSet('clientWaiting', '');
        $this->assertSame($before, CrmMailThread::query()->orderBy('id')->get(['status', 'updated_at', 'assigned_user_id', 'next_follow_up_at'])->toJson());
        $this->assertSame($messages, CrmMailMessage::query()->count());
    }

    private function page()
    {
        return Livewire::actingAs($this->manager)->test(ListCrmMailThreads::class)->call('toggleClientsAwaitingReply');
    }

    private function thread(string $email, string $status = 'waiting_manager'): CrmMailThread
    {
        return $this->mailbox->threads()->create([
            'thread_key' => fake()->uuid(), 'participant_email' => $email, 'participant_name' => $email,
            'subject' => 'Запрос', 'status' => $status, 'last_message_at' => now(),
        ]);
    }

    private function incoming(CrmMailThread $thread, Carbon $at, ?string $from = null): CrmMailMessage
    {
        return $thread->messages()->create([
            'mailbox_id' => $this->mailbox->id, 'direction' => 'incoming',
            'from_email' => $from ?? $thread->participant_email, 'received_at' => $at, 'is_read' => true,
        ]);
    }

    private function outgoing(CrmMailThread $thread, Carbon $at, string $to): void
    {
        $thread->messages()->create([
            'mailbox_id' => $this->mailbox->id, 'direction' => 'outgoing', 'from_email' => $this->mailbox->email,
            'to' => [['name' => null, 'email' => $to]], 'sent_at' => $at, 'received_at' => $at, 'is_read' => true,
        ]);
    }

    private function assess(CrmMailMessage $message, string $category, string $workstream): void
    {
        CrmMailAssessment::query()->create([
            'message_id' => $message->id, 'thread_id' => $message->thread_id, 'input_hash' => str_repeat('a', 64),
            'category' => $category, 'workstream' => $workstream, 'action_required' => false,
            'reply_required' => $category === 'customer_request', 'payload' => [],
        ]);
    }
}
