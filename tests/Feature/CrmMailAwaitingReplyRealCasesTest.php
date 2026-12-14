<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\Pages\ListCrmMailThreads;
use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Minimal anonymized copies of real threads №1566 (customer request) and №1588 (service offer),
 * taken read-only from the CRM interface on 09.12.2026. Only what the filter reads is kept:
 * direction, times, recipients, thread status/stage/deadline, supplier link, subject. Addresses are
 * consistent pseudonyms; bodies and attachments were not exported. The classifier is off: no
 * crm_mail_assessments rows exist, as on production.
 */
class CrmMailAwaitingReplyRealCasesTest extends TestCase
{
    use RefreshDatabase;

    private const CASES = [
        1566 => [
            'participant_email' => 'client-1566@pseudo.example',
            'subject' => 'реле потока',
            'incoming_at' => '2026-12-09 08:24:00', // 11:24 Minsk
            'next_follow_up_at' => '2026-12-09 08:29:00',
        ],
        1588 => [
            'participant_email' => 'offer-1588@pseudo.example',
            'subject' => 'Здравствуйте, я со строительной фирмы. Предоставляем данный перечень услуг:',
            'incoming_at' => '2026-12-09 13:55:00', // 16:55 Minsk
            'next_follow_up_at' => '2026-12-09 13:59:00',
        ],
    ];

    public function test_with_classifier_off_request_1566_is_shown_and_service_offer_1588_is_not(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC')); // 18:00 Minsk
        $mailbox = CrmMailbox::query()->firstOrCreate(['email' => 'info@kotlov.by'], ['name' => 'Основная', 'username' => 'info@kotlov.by', 'is_enabled' => true]);
        $threads = [];
        foreach (self::CASES as $number => $case) {
            $threads[$number] = $mailbox->threads()->create([
                'thread_key' => 'fixture-'.$number, 'participant_email' => $case['participant_email'], 'participant_name' => 'Обезличено',
                'subject' => $case['subject'], 'status' => 'new', 'sales_stage' => 'negotiation', 'priority' => 'normal',
                'messages_count' => 1, 'last_message_at' => $case['incoming_at'], 'next_follow_up_at' => $case['next_follow_up_at'],
            ]);
            $threads[$number]->messages()->create([
                'mailbox_id' => $mailbox->id, 'direction' => 'incoming', 'from_email' => $case['participant_email'],
                'to' => [['name' => null, 'email' => 'info@kotlov.by']], 'subject' => $case['subject'],
                'received_at' => $case['incoming_at'], 'is_read' => true,
            ]);
        }
        $this->assertFalse(config('mail_intent.enabled'));

        Livewire::actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]))
            ->test(ListCrmMailThreads::class)
            ->call('toggleClientsAwaitingReply')
            ->assertCanSeeTableRecords([$threads[1566]])
            ->assertCanNotSeeTableRecords([$threads[1588]])
            ->assertSeeText('Вход. 09.12 11:24');

        // The usual «Требуют реакции» queue still lists both: the preset only narrows the view.
        $this->assertEqualsCanonicalizing([$threads[1566]->id, $threads[1588]->id], CrmMailThread::query()->awaitingReply()->pluck('id')->all());
    }

    public function test_customer_asking_about_services_is_not_taken_for_an_offer(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        $mailbox = CrmMailbox::query()->firstOrCreate(['email' => 'info@kotlov.by'], ['name' => 'Основная', 'username' => 'info@kotlov.by', 'is_enabled' => true]);
        $shown = [];
        foreach (['Оказываете ли вы услуги монтажа котла?', 'Предлагаете услуги доставки в Гродно?'] as $i => $subject) {
            $thread = $mailbox->threads()->create(['thread_key' => 'ask-'.$i, 'participant_email' => "ask$i@pseudo.example", 'subject' => $subject, 'status' => 'new', 'last_message_at' => now()]);
            $thread->messages()->create(['mailbox_id' => $mailbox->id, 'direction' => 'incoming', 'from_email' => "ask$i@pseudo.example", 'subject' => $subject, 'received_at' => now()->subHour(), 'is_read' => true]);
            $shown[] = $thread->id;
        }
        $offer = $mailbox->threads()->create(['thread_key' => 'offer-body', 'participant_email' => 'seo@pseudo.example', 'subject' => 'Сотрудничество', 'status' => 'new', 'last_message_at' => now()]);
        $offer->messages()->create(['mailbox_id' => $mailbox->id, 'direction' => 'incoming', 'from_email' => 'seo@pseudo.example', 'subject' => 'Сотрудничество',
            'text_body' => 'Добрый день! Оказываем услуги по продвижению сайтов.', 'received_at' => now()->subHour(), 'is_read' => true]);

        $this->assertEqualsCanonicalizing($shown, CrmMailThread::query()->clientAwaitingReply(CrmMailThread::clientWaitingRecentSince())->pluck('id')->all());
    }
}
