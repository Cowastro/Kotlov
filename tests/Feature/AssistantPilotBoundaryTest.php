<?php

namespace Tests\Feature;

use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\User;
use App\Services\OfficeAssistant\FiveMessagePilot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AssistantPilotBoundaryTest extends TestCase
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
        $this->box = CrmMailbox::create(['name' => 'Pilot', 'email' => 'boundary@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        config(['office_assistant.enabled' => true, 'office_assistant.start_at' => now()->subDays(2)->toIso8601String(), 'office_assistant.mailbox_ids' => [$this->box->id], 'mail_intent.enabled' => false, 'mail_intent.automatic_price_updates' => false]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
    }

    private function incoming(string $body = 'Нужны 2 штуки: термометр AFRISO 63802.'): CrmMailMessage
    {
        $t = CrmMailThread::create(['mailbox_id' => $this->box->id, 'thread_key' => uniqid('b', true), 'participant_email' => 'client@example.test', 'subject' => 'Заявка', 'status' => 'new']);

        return CrmMailMessage::create(['thread_id' => $t->id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming', 'from_email' => 'client@example.test', 'text_body' => $body, 'received_at' => now()]);
    }

    /** Yesterday's state on production: prepared, 0 of 5 used, mail piled up behind the old boundary. */
    private function stalePrepared(int $backlog = 3): array
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->travel(1)->minutes();
        $old = [];
        for ($i = 0; $i < $backlog; $i++) {
            $old[] = $this->incoming();
        }
        $this->travel(1)->minutes();

        return $old;
    }

    private function pilot(): object
    {
        return DB::table('office_assistant_pilots')->where('id', 1)->first();
    }

    public function test_dry_run_reports_the_move_and_writes_nothing(): void
    {
        $old = $this->stalePrepared(3);
        $before = $this->pilot();

        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--actor' => $this->actor->id])
            ->expectsOutputToContain('"dry_run":true')
            ->expectsOutputToContain('metric.assistant_pilot_boundary.applied=0')
            ->expectsOutputToContain('metric.assistant_pilot_boundary.skipped_messages=3')
            ->expectsOutputToContain('metric.assistant_pilot_boundary.new_after_message_id='.end($old)->id)
            ->assertSuccessful();

        $this->assertEquals($before, $this->pilot());
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
    }

    public function test_apply_moves_boundary_keeps_budget_and_processes_nothing(): void
    {
        $old = $this->stalePrepared(3);
        $before = $this->pilot();

        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--apply' => true, '--actor' => $this->actor->id])
            ->expectsOutputToContain('metric.assistant_pilot_boundary.applied=1')->assertSuccessful();

        $after = $this->pilot();
        $this->assertSame(end($old)->id, (int) $after->after_message_id);
        $this->assertSame('prepared', $after->state);
        $this->assertSame(0, (int) $after->used_count);
        $this->assertSame($before->mailbox_ids, $after->mailbox_ids);
        $this->assertSame($before->actor_id, $after->actor_id);
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
        $this->assertDatabaseCount('crm_mail_assessments', 0);
        $this->assertSame(1, (int) DB::table('office_assistant_controls')->value('paused'));

        // The backlog behind the new boundary is never taken; new mail still gets the full budget.
        $this->assertSame(0, app(FiveMessagePilot::class)->process($this->actor));
        $this->travel(1)->minutes();
        $fresh = $this->incoming();
        $this->assertSame(1, app(FiveMessagePilot::class)->process($this->actor));
        $this->assertSame([$fresh->id], DB::table('office_assistant_pilot_entries')->pluck('message_id')->map(fn ($id) => (int) $id)->all());

        // Once a slot is used the boundary is frozen again.
        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--apply' => true, '--actor' => $this->actor->id])->assertFailed();
        $this->assertSame(end($old)->id, (int) $this->pilot()->after_message_id);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_repeated_apply_is_a_no_op(): void
    {
        $this->stalePrepared(2);
        $first = app(FiveMessagePilot::class)->moveBoundary($this->actor, true);
        $second = app(FiveMessagePilot::class)->moveBoundary($this->actor, true);
        $this->assertTrue($first['applied']);
        $this->assertFalse($second['applied']);
        $this->assertSame($first['new_after_message_id'], $second['old_after_message_id']);
        $this->assertSame(0, $second['skipped_messages']);
    }

    public function test_refused_without_global_pause(): void
    {
        $this->stalePrepared();
        $before = $this->pilot();
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--actor' => $this->actor->id])->assertFailed();
        $this->assertEquals($before, $this->pilot());
    }

    public function test_refused_for_disabled_or_finished_pilot(): void
    {
        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--apply' => true, '--actor' => $this->actor->id])->assertFailed();
        $this->assertSame('disabled', $this->pilot()->state);

        $this->stalePrepared();
        DB::table('office_assistant_pilots')->where('id', 1)->update(['state' => 'finished']);
        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--apply' => true, '--actor' => $this->actor->id])->assertFailed();
    }

    public function test_refused_when_a_slot_is_used_or_reserved(): void
    {
        $old = $this->stalePrepared();
        $boundary = (int) $this->pilot()->after_message_id;

        // A reservation row without a counted slot (e.g. an interrupted run) also freezes the boundary.
        DB::table('office_assistant_pilot_entries')->insert(['pilot_id' => 1, 'message_id' => $old[0]->id, 'thread_id' => $old[0]->thread_id, 'slot' => 1, 'state' => 'processing', 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--apply' => true, '--actor' => $this->actor->id])->assertFailed();
        $this->assertSame($boundary, (int) $this->pilot()->after_message_id);

        DB::table('office_assistant_pilot_entries')->delete();
        DB::table('office_assistant_pilots')->where('id', 1)->update(['used_count' => 1]);
        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--apply' => true, '--actor' => $this->actor->id])->assertFailed();
        $this->assertSame($boundary, (int) $this->pilot()->after_message_id);
    }

    public function test_refused_for_inactive_or_non_manager_actor(): void
    {
        $this->stalePrepared();
        $before = $this->pilot();
        $viewer = User::factory()->create(['role' => 'client', 'is_active' => true]);
        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--apply' => true, '--actor' => $viewer->id])->assertFailed();
        $this->actor->update(['is_active' => false]);
        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--apply' => true, '--actor' => $this->actor->id])->assertFailed();
        $this->assertEquals($before, $this->pilot());
    }

    public function test_option_combinations_are_strict(): void
    {
        $this->stalePrepared();
        $before = $this->pilot();
        $this->artisan('crm:assistant-pilot', ['--apply' => true, '--actor' => $this->actor->id])->assertFailed();
        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--process' => true, '--actor' => $this->actor->id])->assertFailed();
        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--prepare' => true, '--actor' => $this->actor->id])->assertFailed();
        $this->artisan('crm:assistant-pilot', ['--move-boundary' => true, '--preview' => true, '--actor' => $this->actor->id])->assertFailed();
        $this->assertEquals($before, $this->pilot());
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
    }

    public function test_status_prints_safe_metrics(): void
    {
        $this->stalePrepared();
        $this->artisan('crm:assistant-pilot')
            ->expectsOutputToContain('metric.assistant_pilot.state_prepared=1')
            ->expectsOutputToContain('metric.assistant_pilot.used=0')
            ->expectsOutputToContain('metric.assistant_pilot.paused=1')
            ->assertSuccessful();
    }
}
