<?php

namespace Tests\Feature;

use App\Models\CrmMailAssessment;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A fresh customer letter must not vanish from «Клиенты ждут ответа» because the thread carries an
 * old service-offer subject or the letter quotes an earlier offer. The service-offer heuristic reads
 * only the letter's own text; a definite classification of the letter itself overrides it.
 */
class CrmMailAwaitingReplyOfferQuoteTest extends TestCase
{
    use RefreshDatabase;

    private const OFFER_SUBJECT = 'Здравствуйте, я со строительной фирмы. Предоставляем данный перечень услуг:';

    private CrmMailbox $mailbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $this->mailbox = CrmMailbox::query()->create(['name' => 'Offers', 'email' => 'offers-test@kotlov.by', 'username' => 'offers-test@kotlov.by', 'is_enabled' => true]);
    }

    public function test_classifier_off_reply_under_old_offer_subject_is_shown(): void
    {
        $thread = $this->thread(self::OFFER_SUBJECT);
        $this->incoming($thread, 'build@firm.example', self::OFFER_SUBJECT, 'Предоставляем данный перечень услуг: кладка, монтаж.', now()->subDays(5));
        $this->incoming($thread, 'client@example.com', 'Re: '.self::OFFER_SUBJECT, 'Добрый день! Нужен котёл на 24 кВт, сколько стоит с доставкой?', now()->subHour());

        $this->assertShown($thread);
    }

    public function test_classifier_off_quoted_old_offer_in_plain_text_does_not_hide_the_letter(): void
    {
        $thread = $this->thread('Бойлер');
        $body = "Здравствуйте, интересует бойлер на 200 л.\n\n-----Original Message-----\nFrom: someone\nПредлагаем услуги монтажа отопления под ключ.";
        $this->incoming($thread, 'client@example.com', 'Бойлер', $body, now()->subHour());
        $this->assertShown($thread);

        $quoted = $this->thread('Насос');
        $this->incoming($quoted, 'client2@example.com', 'Насос', "Нужен насос Grundfos.\nВ среду client писал:\n> Оказываем услуги по продвижению сайтов", now()->subHour());
        $this->assertShown($quoted);
    }

    public function test_standalone_service_offer_1588_and_offer_text_before_a_quote_stay_excluded(): void
    {
        $offer = $this->thread(self::OFFER_SUBJECT);
        $this->incoming($offer, 'build@firm.example', self::OFFER_SUBJECT, null, now()->subHour());
        $ownText = $this->thread('Сотрудничество');
        $this->incoming($ownText, 'seo@agency.example', 'Сотрудничество', "Добрый день! Оказываем услуги по продвижению сайтов.\n\n> Ваше письмо от понедельника", now()->subHour());

        $this->assertNotShown($offer);
        $this->assertNotShown($ownText);
    }

    public function test_definite_classification_of_the_current_letter_beats_the_heuristic(): void
    {
        $request = $this->thread(self::OFFER_SUBJECT);
        $this->assess($this->incoming($request, 'client@example.com', self::OFFER_SUBJECT, 'Предлагаем вам рассчитать для нас услуги монтажа котла 24 кВт, пришлите счёт.', now()->subHour()), 'customer_request');
        $this->assertShown($request);

        $marketing = $this->thread('Новости');
        $this->assess($this->incoming($marketing, 'news@agency.example', 'Новости', 'Акция месяца для партнёров', now()->subHour()), 'marketing');
        $this->assertNotShown($marketing);

        // «unclear» is not a decision: the heuristic still applies to the letter's own text.
        $unclear = $this->thread(self::OFFER_SUBJECT);
        $this->assess($this->incoming($unclear, 'build@firm.example', self::OFFER_SUBJECT, null, now()->subHour()), 'unclear');
        $this->assertNotShown($unclear);
    }

    public function test_classifier_on_reply_with_quoted_offer_is_shown_when_classified_as_request(): void
    {
        $thread = $this->thread(self::OFFER_SUBJECT);
        $this->assess($this->incoming($thread, 'build@firm.example', self::OFFER_SUBJECT, 'Предоставляем данный перечень услуг', now()->subDays(3)), 'cooperation');
        $this->assess($this->incoming($thread, 'client@example.com', 'Re: '.self::OFFER_SUBJECT, "Посчитайте котёл 24 кВт.\n\nОт: build@firm.example\nПредоставляем данный перечень услуг", now()->subHour()), 'customer_request');

        $this->assertShown($thread);
    }

    private function assertShown(CrmMailThread $thread): void
    {
        $this->assertTrue(CrmMailThread::query()->whereKey($thread->id)->clientAwaitingReply(CrmMailThread::clientWaitingRecentSince())->exists(), 'Thread should be shown');
    }

    private function assertNotShown(CrmMailThread $thread): void
    {
        $this->assertFalse(CrmMailThread::query()->whereKey($thread->id)->clientAwaitingReply(CrmMailThread::clientWaitingRecentSince())->exists(), 'Thread should be hidden');
    }

    private function thread(string $subject): CrmMailThread
    {
        return $this->mailbox->threads()->create(['thread_key' => fake()->uuid(), 'participant_email' => 'client@example.com', 'subject' => $subject, 'status' => 'new', 'last_message_at' => now()]);
    }

    private function incoming(CrmMailThread $thread, string $from, string $subject, ?string $body, Carbon $at): CrmMailMessage
    {
        return $thread->messages()->create(['mailbox_id' => $this->mailbox->id, 'direction' => 'incoming', 'from_email' => $from, 'subject' => $subject, 'text_body' => $body, 'received_at' => $at, 'is_read' => true]);
    }

    private function assess(CrmMailMessage $message, string $category): void
    {
        CrmMailAssessment::query()->create(['message_id' => $message->id, 'thread_id' => $message->thread_id, 'input_hash' => str_repeat('c', 64), 'category' => $category, 'workstream' => 'mail', 'action_required' => true, 'reply_required' => true, 'payload' => []]);
    }
}
