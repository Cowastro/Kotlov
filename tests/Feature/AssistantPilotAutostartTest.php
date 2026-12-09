<?php

namespace Tests\Feature;

use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantDraft;
use App\Models\User;
use App\Services\OfficeAssistant\AssistantPilotAutostart;
use App\Services\OfficeAssistant\FiveMessagePilot;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AssistantPilotAutostartTest extends TestCase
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
        Artisan::call('crm:assistant-install');
        $this->actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->box = CrmMailbox::create(['name' => 'Shared', 'email' => 'shared@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        config(['office_assistant.enabled' => true, 'office_assistant.start_at' => now()->subDay()->toIso8601String(),
            'office_assistant.mailbox_ids' => [$this->box->id], 'mail_intent.enabled' => false,
            'mail_intent.automatic_price_updates' => false,
            'office_assistant.pilot_autostart' => ['enabled' => false, 'actor_id' => $this->actor->id,
                'mailbox_ids' => [$this->box->id], 'confirmation' => '', 'expires_at' => now()->addHour()->toIso8601String()]]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
    }

    private function incoming(string $body = 'Предлагаем котлы по акции', array $attributes = []): CrmMailMessage
    {
        $thread = CrmMailThread::create(['mailbox_id' => $this->box->id, 'thread_key' => uniqid('autostart', true),
            'participant_email' => 'buyer@example.test', 'subject' => 'Письмо', 'status' => 'new']);

        return CrmMailMessage::create($attributes + ['thread_id' => $thread->id, 'mailbox_id' => $this->box->id,
            'direction' => 'incoming', 'from_email' => 'buyer@example.test', 'text_body' => $body, 'received_at' => now()]);
    }

    private function confirm(): void
    {
        $status = app(AssistantPilotAutostart::class)->status();
        $this->assertArrayHasKey('confirmation_candidate', $status, json_encode($status));
        config(['office_assistant.pilot_autostart.confirmation' => $status['confirmation_candidate'],
            'office_assistant.pilot_autostart.enabled' => true]);
    }

    public function test_default_is_disabled_and_schedule_cannot_run(): void
    {
        $this->incoming();
        $this->artisan('crm:assistant-pilot-autostart', ['--run' => true])->expectsOutputToContain('disabled')->assertSuccessful();
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
        $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains($event->command ?? '', 'crm:assistant-pilot-autostart'));
        $this->assertCount(1, $events);
        $event = $events->sole();
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
        $this->assertFalse($event->filtersPass($this->app));
    }

    public function test_refuses_missing_preparation_and_missing_confirmation(): void
    {
        config(['office_assistant.pilot_autostart.enabled' => true]);
        $this->assertSame('pilot_not_prepared', app(AssistantPilotAutostart::class)->run()['reason']);
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->incoming();
        $this->assertSame('boundary_not_confirmed', app(AssistantPilotAutostart::class)->run()['reason']);
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
    }

    public function test_native_command_runs_under_same_transaction_and_total_budget_survives_ticks(): void
    {
        $old = $this->incoming();
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->confirm();
        $this->artisan('crm:assistant-pilot-autostart')->expectsOutputToContain('ready')->assertSuccessful();
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0); // bare command is read-only
        $native = Artisan::getFacadeRoot();
        Artisan::shouldReceive('call')->times(4)
            ->with('crm:assistant-pilot', ['--process' => true, '--actor' => $this->actor->id])
            ->andReturnUsing(function (string $command, array $arguments) use ($native): int {
                $this->assertGreaterThan(1, DB::transactionLevel()); // RefreshDatabase + wrapper lock

                return $native->call($command, $arguments); // real native processor, not a stub
            });
        $service = app(AssistantPilotAutostart::class);
        $this->assertSame('idle', $service->run()['state']);
        $first = $this->incoming();
        $this->assertSame(1, $service->run()['processed']);
        $this->assertSame('idle', $service->run()['state']);
        $employee = $this->incoming();
        $employee->thread->update(['assigned_user_id' => $this->actor->id]);
        $closed = $this->incoming();
        $closed->thread->update(['status' => 'closed']);
        $this->incoming();
        $this->incoming();
        $sixth = $this->incoming();
        $this->assertSame(['state' => 'finished', 'processed' => 4, 'used' => 5, 'remaining' => 0], $service->run());
        $this->assertSame('budget_exhausted', $service->run()['reason']);
        $this->assertDatabaseCount('office_assistant_pilot_entries', 5);
        $this->assertDatabaseHas('office_assistant_pilot_entries', ['message_id' => $first->id]);
        $this->assertDatabaseMissing('office_assistant_pilot_entries', ['message_id' => $old->id]);
        $this->assertDatabaseMissing('office_assistant_pilot_entries', ['message_id' => $sixth->id]);
        $this->assertSame($this->actor->id, $employee->thread->fresh()->assigned_user_id);
        $this->assertSame('closed', $closed->thread->fresh()->status);
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        $this->assertPausedAndNoSends();
    }

    public function test_existing_descriptive_request_creates_only_internal_review_draft(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->confirm();
        $this->incoming('Нужны 12 штук: Затвор DN50 PN16, седло строго PTFE, пневмопривод двойного действия. Требования: насыщенный пар до +155 °C.');
        $this->artisan('crm:assistant-pilot-autostart', ['--run' => true])->expectsOutputToContain('processed')->assertSuccessful();
        $draft = OfficeAssistantDraft::sole();
        $this->assertSame('review', $draft->state);
        $this->assertNull($draft->payload['recipient']);
        $this->assertNotNull($draft->payload['pilot_entry_id']);
        $this->assertSame(0, app(AssistantPilotAutostart::class)->run()['processed']);
        $this->assertDatabaseCount('office_assistant_drafts', 1);
        $this->assertDatabaseCount('commercial_documents', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('supplier_mail_batches', 0);
        $this->assertDatabaseMissing('crm_mail_messages', ['direction' => 'outgoing']);
        $this->assertPausedAndNoSends();
    }

    public function test_configuration_changes_and_expiry_fail_closed_without_consuming_slots(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->confirm();
        $this->incoming();
        $original = config('office_assistant.pilot_autostart');
        foreach ([['actor_id' => 99999, 'reason' => 'actor_not_confirmed'],
            ['mailbox_ids' => [], 'reason' => 'mailbox_scope_not_confirmed'],
            ['expires_at' => now()->subSecond()->toIso8601String(), 'reason' => 'boundary_or_expiry_invalid'],
            ['expires_at' => now()->addDays(2)->toIso8601String(), 'reason' => 'boundary_or_expiry_invalid'],
            ['expires_at' => 'tomorrow', 'reason' => 'boundary_or_expiry_missing'],
            ['confirmation' => '', 'reason' => 'boundary_not_confirmed']] as $change) {
            $reason = $change['reason'];
            unset($change['reason']);
            config(['office_assistant.pilot_autostart' => array_replace($original, $change)]);
            $this->assertSame($reason, app(AssistantPilotAutostart::class)->run()['reason']);
        }
        config(['office_assistant.pilot_autostart' => $original]);
        $this->actor->update(['is_active' => false]);
        $this->assertSame('actor_not_confirmed', app(AssistantPilotAutostart::class)->run()['reason']);
        $this->actor->update(['is_active' => true]);
        $this->box->update(['is_enabled' => false]);
        $this->assertSame('mailbox_not_allowed', app(AssistantPilotAutostart::class)->run()['reason']);
        $this->box->update(['is_enabled' => true, 'email' => 'order@kotlov.by']);
        $this->assertSame('mailbox_not_allowed', app(AssistantPilotAutostart::class)->run()['reason']);
        $this->box->update(['email' => 'shared@example.test']);
        $this->box->users()->attach($this->actor);
        $this->assertSame('mailbox_not_allowed', app(AssistantPilotAutostart::class)->run()['reason']);
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
        $this->assertPausedAndNoSends();
    }

    public function test_boundary_change_invalidates_consent_and_pause_cannot_be_removed(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->confirm();
        $message = $this->incoming();
        DB::transaction(fn () => DB::table('office_assistant_pilots')->where('id', 1)->lockForUpdate()->update(['after_message_id' => $message->id]));
        $this->assertSame('boundary_not_confirmed', app(AssistantPilotAutostart::class)->run()['reason']);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
        $this->assertSame('global_pause_required', app(AssistantPilotAutostart::class)->run()['reason']);
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
        $this->assertFalse((bool) DB::table('office_assistant_controls')->value('paused'));
    }

    public function test_unfinished_slot_requires_manual_review(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->confirm();
        DB::table('office_assistant_pilots')->where('id', 1)->update(['used_count' => 1]);
        $this->assertSame('pilot_entries_require_review', app(AssistantPilotAutostart::class)->run()['reason']);
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
    }

    public function test_native_failure_rolls_back_tick_and_does_not_prepare_or_resume(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->confirm();
        $before = (array) DB::table('office_assistant_pilots')->where('id', 1)->first();
        Artisan::shouldReceive('call')->once()
            ->with('crm:assistant-pilot', ['--process' => true, '--actor' => $this->actor->id])
            ->andReturnUsing(function (): int {
                DB::table('office_assistant_pilots')->where('id', 1)->update(['used_count' => 1]);

                return 1;
            });
        try {
            app(AssistantPilotAutostart::class)->run();
            $this->fail('A native command failure must roll back the tick.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('отказал', $exception->getMessage());
        }
        $this->assertSame($before, (array) DB::table('office_assistant_pilots')->where('id', 1)->first());
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
        $this->assertPausedAndNoSends();
    }

    private function assertPausedAndNoSends(): void
    {
        $this->assertTrue((bool) DB::table('office_assistant_controls')->value('paused'));
        $this->assertFalse(config('mail_intent.automatic_price_updates'));
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }
}
