<?php

namespace Tests\Feature;

use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantDraft;
use App\Models\User;
use App\Services\OfficeAssistant\FiveMessagePilot;
use App\Services\OfficeAssistant\MailMeaning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MailTransportOfferTest extends TestCase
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
        $this->app->detectEnvironment(fn () => 'production');
        Artisan::call('crm:assistant-install');
        $this->actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->box = CrmMailbox::create(['name' => 'Shared fixture', 'email' => 'shared@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        config(['office_assistant.enabled' => true, 'office_assistant.start_at' => now()->subDay()->toIso8601String(),
            'office_assistant.mailbox_ids' => [$this->box->id], 'office_assistant.telegram_enabled' => false,
            'office_assistant.intake_review' => false, 'mail_intent.enabled' => false, 'mail_intent.automatic_price_updates' => false]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
    }

    private function incoming(string $body, array $extra = []): CrmMailMessage
    {
        $thread = CrmMailThread::create(['mailbox_id' => $this->box->id, 'thread_key' => uniqid('transport', true),
            'participant_email' => 'fixture@example.test', 'subject' => 'КП', 'status' => 'new']);

        return CrmMailMessage::create($extra + ['thread_id' => $thread->id, 'mailbox_id' => $this->box->id,
            'direction' => 'incoming', 'from_email' => 'fixture@example.test', 'text_body' => $body, 'received_at' => now()]);
    }

    private function offer(): string
    {
        // Synthetic plain-text format: greeting, provider voice, rail services, cooperation, make+delivery, digits.
        // No production body, business name, sender or contact is copied here.
        return "Здравствуйте!\nПредлагаем сотрудничество в области железнодорожных перевозок.\n"
            ."Осуществляем доставку грузов, оказываем транспортные услуги. Сделаем доставку за 3 дня.\n"
            .'Работаем с контейнерами и вагонами.';
    }

    public function test_plain_service_offer_is_not_claimed_or_given_a_reply_draft_on_the_real_pilot_path(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $message = $this->incoming($this->offer());
        $this->assertSame(1, app(FiveMessagePilot::class)->process($this->actor));
        $this->assertDatabaseHas('crm_mail_assessments', ['message_id' => $message->id, 'category' => 'marketing', 'action_required' => false, 'reply_required' => false]);
        $this->assertNull($message->thread->fresh()->assigned_user_id);
        $this->assertSame('new', $message->thread->fresh()->status);
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        $this->assertSame(0, app(FiveMessagePilot::class)->process($this->actor));
        $this->assertDatabaseCount('crm_mail_assessments', 1);
        $this->assertDatabaseCount('office_assistant_pilot_entries', 1);
        $this->assertNoSends();
    }

    public function test_provider_variants_and_quoted_old_request_do_not_become_customer_requests(): void
    {
        $offers = [
            $this->offer(),
            'Оказываем транспортные услуги. Предлагаем железнодорожные перевозки. Можем сделать доставку за 3 дня.',
            'Предоставляем логистические услуги. Рассчитаем доставку за 2 часа.',
            'Предлагаем железнодорожные перевозки. Организуем поставки насосов. Сделаем доставку за 3 дня.',
            'Организуем грузоперевозки. Предлагаем транспортные услуги. Нужна доставка? Сделаем за 3 дня.',
            $this->offer()."\n> Выставьте счёт на 3 насоса с доставкой.",
        ];
        foreach ($offers as $body) {
            $result = app(MailMeaning::class)->inspect($this->incoming($body));
            $this->assertSame('marketing', $result['category']);
            $this->assertFalse($result['reply_required']);
            $this->assertNull($result['reply_draft']);
        }
        $html = $this->incoming('', ['html_body' => '<p>Здравствуйте!</p><p>Предлагаем железнодорожные перевозки.</p><p>Сделаем доставку за 3 дня.</p>']);
        $this->assertSame('marketing', app(MailMeaning::class)->inspect($html)['category']);
    }

    public function test_real_client_requests_with_delivery_and_new_request_over_forwarded_offer_are_preserved(): void
    {
        $requests = [
            'Нужны 3 котла с доставкой в Гродно. Посчитайте стоимость.',
            'Рассчитайте доставку котла в Гродно.',
            'Предлагаем железнодорожные перевозки. Для нашего склада нужны 3 насоса, посчитайте с доставкой.',
            'Мы осуществляем грузоперевозки. Нам нужны 2 котла с доставкой.',
            'Мы организуем железнодорожные перевозки. Нужны 3 котла с доставкой.',
            'Мы оказываем транспортные услуги. Прошу сделать расчёт доставки заказа.',
            "Выставьте счёт на 3 насоса с доставкой.\n> Предлагаем железнодорожные перевозки. Сделаем доставку за 3 дня.",
            'Вы оказываете транспортные услуги? Рассчитайте доставку заказа.',
            'Предлагаем железнодорожные перевозки. Please provide quotation for 3 pumps with delivery.',
        ];
        foreach ($requests as $body) {
            $result = app(MailMeaning::class)->inspect($this->incoming($body));
            $this->assertSame('customer_request', $result['category'], $body);
            $this->assertTrue($result['reply_required']);
        }
    }

    public function test_actual_product_request_prepares_internal_draft_and_foreign_closed_cards_are_untouched(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->incoming('Нужны 12 штук: Затвор DN50 PN16, седло строго PTFE, пневмопривод двойного действия. Требования: насыщенный пар до +155 °C. Доставка в Гродно.');
        $foreign = $this->incoming($this->offer());
        $foreign->thread->update(['assigned_user_id' => $this->actor->id]);
        $closed = $this->incoming($this->offer());
        $closed->thread->update(['status' => 'closed']);
        $this->assertSame(3, app(FiveMessagePilot::class)->process($this->actor));
        $draft = OfficeAssistantDraft::sole();
        $this->assertSame('supplier_request', $draft->kind);
        $this->assertSame('review', $draft->state);
        $this->assertNull($draft->payload['recipient']);
        $this->assertSame($this->actor->id, $foreign->thread->fresh()->assigned_user_id);
        $this->assertSame('closed', $closed->thread->fresh()->status);
        $this->assertDatabaseCount('office_assistant_drafts', 1);
        $this->assertNoSends();
    }

    private function assertNoSends(): void
    {
        $this->assertSame(1, (int) DB::table('office_assistant_controls')->value('paused'));
        $this->assertDatabaseCount('commercial_documents', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseMissing('crm_mail_messages', ['direction' => 'outgoing']);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }
}
