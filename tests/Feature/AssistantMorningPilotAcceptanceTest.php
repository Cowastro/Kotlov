<?php

namespace Tests\Feature;

use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\OfficeAssistantDraft;
use App\Models\User;
use App\Services\OfficeAssistant\AssistantOwnership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Morning run of the five-message pilot through the operator command only, on isolated data:
 * the general pause stays on, at most five messages after the boundary, nothing leaves the system.
 */
class AssistantMorningPilotAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private CrmMailbox $box;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests(); // SMS and Telegram go over HTTP: any attempt fails the test
        Mail::fake();
        Queue::fake();
        Notification::fake();
        Storage::fake('local');
        $this->travelTo(now()->startOfSecond());
        Artisan::call('crm:assistant-install');
        $this->actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->box = CrmMailbox::create(['name' => 'Pilot', 'email' => 'morning@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        config(['office_assistant.enabled' => true, 'office_assistant.start_at' => now()->subDay()->toIso8601String(), 'office_assistant.mailbox_ids' => [$this->box->id], 'mail_intent.enabled' => false, 'mail_intent.automatic_price_updates' => false]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
    }

    private function incoming(string $body, string $from = 'client@example.test', array $thread = []): CrmMailMessage
    {
        $t = CrmMailThread::create($thread + ['mailbox_id' => $this->box->id, 'thread_key' => uniqid('m', true), 'participant_email' => $from, 'subject' => 'Заявка', 'status' => 'new']);

        return CrmMailMessage::create(['thread_id' => $t->id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming', 'from_email' => $from, 'text_body' => $body, 'received_at' => now()]);
    }

    public function test_morning_run_via_command_processes_only_new_mail_and_sends_nothing(): void
    {
        $old = $this->incoming('Нужны 12 штук: Затвор DN50 PN16, седло PTFE.');
        $this->artisan('crm:assistant-pilot', ['--prepare' => true, '--actor' => $this->actor->id])->assertSuccessful();
        $this->travel(1)->minutes();

        $vek = $this->incoming('Новый заказ на 21vek.by: котёл, 1 шт.', 'orders@21vek.by');
        $closed = $this->incoming('Нужны 2 штуки: термометр AFRISO 63802.', 'closed@example.test', ['status' => 'closed']);
        $foreign = $this->incoming('Нужны 3 штуки: насос.', 'foreign@example.test', ['assigned_user_id' => $this->actor->id]);
        $request = $this->incoming('Нужны 12 штук: Затвор DN50 PN16, седло строго PTFE, пневмопривод двойного действия. Требования: рабочая температура +155 °C.');
        $extra = [];
        for ($i = 0; $i < 3; $i++) {
            $extra[] = $this->incoming('Нужен 1 штука: терморегулятор 16 А.', "extra$i@example.test");
        }

        $this->artisan('crm:assistant-pilot', ['--process' => true, '--actor' => $this->actor->id])->assertSuccessful();
        $entries = DB::table('office_assistant_pilot_entries')->orderBy('slot')->get()->keyBy('message_id');

        // Five slots at most, in arrival order; later new messages are untouched.
        $this->assertCount(5, $entries);
        $this->assertSame('finished', DB::table('office_assistant_pilots')->value('state'));
        $this->assertFalse($entries->has($old->id), 'mail before the boundary is never taken');
        $this->assertSame([$closed->id, $foreign->id, $request->id, $extra[0]->id, $extra[1]->id], $entries->keys()->map(fn ($id) => (int) $id)->all());
        $this->assertFalse($entries->has($extra[2]->id), 'the sixth eligible new message is left alone');
        $this->assertFalse($entries->has($vek->id), '21vek is not analysed and takes no slot');
        $this->assertDatabaseMissing('crm_mail_assessments', ['message_id' => $vek->id]);

        $this->assertSame('skipped', $entries[$closed->id]->state);
        $this->assertSame('skipped', $entries[$foreign->id]->state);
        $this->assertSame($this->actor->id, (int) $foreign->thread->fresh()->assigned_user_id);
        $this->assertSame('closed', $closed->thread->fresh()->status);
        $this->assertSame('processed', $entries[$request->id]->state);
        $this->assertSame(1, OfficeAssistantDraft::count(), 'one internal supplier request for the valve inquiry');

        // 21vek: no assistant ownership, no case and no draft.
        $this->assertNull($vek->thread->fresh()->assigned_user_id, '21vek thread must not be taken by the assistant');
        $this->assertFalse(OfficeAssistantCase::where('mail_thread_id', $vek->thread_id)->exists(), '21vek must get no case');

        // Only internal drafts: review state, no recipient; nothing sent anywhere; pause still on.
        foreach (OfficeAssistantDraft::all() as $draft) {
            $this->assertSame('review', $draft->state);
            $this->assertNull($draft->payload['recipient'] ?? null);
        }
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
        $this->assertDatabaseCount('crm_mail_messages', 8); // no outgoing or draft mail was written
        $this->assertDatabaseCount('commercial_documents', 0);
        $this->assertDatabaseCount('supplier_mail_batches', 0);
        $this->assertSame(1, (int) DB::table('office_assistant_controls')->where('id', 1)->value('paused'));

        // Repeat: no new slots, no duplicate drafts or assessments.
        $drafts = OfficeAssistantDraft::count();
        $assessments = DB::table('crm_mail_assessments')->count();
        $this->artisan('crm:assistant-pilot', ['--process' => true, '--actor' => $this->actor->id])->assertSuccessful();
        $this->artisan('crm:assistant-pilot', ['--prepare' => true, '--actor' => $this->actor->id])->assertSuccessful();
        $this->artisan('crm:assistant-pilot', ['--process' => true, '--actor' => $this->actor->id])->assertSuccessful();
        $this->assertDatabaseCount('office_assistant_pilot_entries', 5);
        $this->assertSame($drafts, OfficeAssistantDraft::count());
        $this->assertSame($assessments, DB::table('crm_mail_assessments')->count());
    }

    public function test_only_the_exact_21vek_domain_and_its_subdomains_are_excluded(): void
    {
        $this->artisan('crm:assistant-pilot', ['--prepare' => true, '--actor' => $this->actor->id])->assertSuccessful();
        $this->travel(1)->minutes();
        $exact = $this->incoming('Уведомление о заказе', ' Orders@21VEK.by ');
        $sub = $this->incoming('Уведомление о заказе', 'noreply@mail.21vek.by');
        $lookalike = $this->incoming('Нужны 2 штуки: термометр AFRISO 63802.', 'client@my21vek.by');
        $lookalikeSub = $this->incoming('Нужны 2 штуки: термометр AFRISO 63802.', 'client@shop.not21vek.by');

        $this->assertSame(2, app(\App\Services\OfficeAssistant\FiveMessagePilot::class)->process($this->actor));
        $taken = DB::table('office_assistant_pilot_entries')->pluck('message_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertSame([$lookalike->id, $lookalikeSub->id], $taken);
        $this->assertDatabaseMissing('crm_mail_assessments', ['message_id' => $exact->id]);
        $this->assertDatabaseMissing('crm_mail_assessments', ['message_id' => $sub->id]);
    }

    public function test_process_refuses_without_global_pause(): void
    {
        $this->artisan('crm:assistant-pilot', ['--prepare' => true, '--actor' => $this->actor->id])->assertSuccessful();
        $this->incoming('Нужны 2 штуки: термометр AFRISO 63802.');
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
        $this->artisan('crm:assistant-pilot', ['--process' => true, '--actor' => $this->actor->id])->assertFailed();
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
    }
}
