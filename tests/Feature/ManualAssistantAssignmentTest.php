<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\Pages\ListCrmMailThreads;
use App\Filament\Resources\CrmMailThreads\Pages\ViewCrmMailThread;
use App\Models\CrmMailbox;
use App\Models\User;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\OfficeAssistant\ManualAssistantAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ManualAssistantAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
        Artisan::call('crm:assistant-install');
        $assistant = User::where('service_key', AssistantOwnership::SERVICE_KEY)->sole();
        $owner = User::factory()->create(['role' => 'manager', 'is_active' => true, 'is_crm_user' => true]);
        $box = CrmMailbox::create(['name' => 'Test shared mailbox', 'email' => 'manual-owner@example.test',
            'username' => 'manual-owner@example.test', 'is_enabled' => true]);
        config(['office_assistant.enabled' => true, 'office_assistant.start_at' => now()->subDay()->toIso8601String(),
            'office_assistant.mailbox_ids' => [$box->id]]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
        $thread = $box->threads()->create(['thread_key' => 'synthetic-pump', 'subject' => 'Синтетический запрос насоса',
            'participant_email' => 'buyer@example.test', 'assigned_user_id' => $owner->id,
            'status' => 'in_progress', 'unread_count' => 1, 'next_follow_up_at' => now()->addHour(),
            'follow_up_note' => 'Не менять контроль']);
        $thread->messages()->create(['mailbox_id' => $box->id, 'direction' => 'incoming',
            'from_email' => 'buyer@example.test', 'received_at' => now(), 'text_body' => 'Нужен насос.']);

        return [$thread->fresh(), $owner, $assistant, $box];
    }

    public function test_native_assignment_select_supports_the_service_user_while_paused(): void
    {
        [$thread, $owner, $assistant] = $this->fixture();
        $before = $thread->getRawOriginal();
        $account = $assistant->getRawOriginal();
        Livewire::actingAs($owner)->test(ListCrmMailThreads::class)
            ->callTableColumnAction('assignedUser.name', $thread)
            ->setActionData(['assigned_user_id' => $assistant->id])
            ->callMountedAction()->assertHasNoActionErrors()
            ->assertTableColumnStateSet('assignedUser.name', 'Виртуальный ассистент', $thread);
        $after = $thread->fresh()->getRawOriginal();
        unset($before['assigned_user_id'], $before['updated_at'], $after['assigned_user_id'], $after['updated_at']);
        $this->assertSame($before, $after);
        $this->assertSame($account, $assistant->fresh()->getRawOriginal());
        $this->assertTrue((bool) DB::table('office_assistant_controls')->where('id', 1)->value('paused'));
        $this->assertDatabaseCount('office_assistant_cases', 1);
        $this->assertDatabaseCount('office_assistant_events', 1);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        Livewire::actingAs($owner)->test(ViewCrmMailThread::class, ['record' => $thread->id])
            ->assertSee('Назначено — разбор не запускался');
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_repeat_does_not_duplicate_case_event_or_start_processing(): void
    {
        [$thread, $owner, $assistant] = $this->fixture();
        $service = app(ManualAssistantAssignment::class);
        $case = $service->assign($thread->id, $owner->id, $owner);
        $before = $case->fresh()->getRawOriginal();
        $again = $service->assign($thread->id, $owner->id, $owner);
        $this->assertSame($before, $again->fresh()->getRawOriginal());
        $this->assertSame($owner->id, (int) $case->previous_owner_id);
        $this->assertDatabaseCount('office_assistant_events', 1);
        Queue::assertNothingPushed();
    }

    public function test_a_new_human_owner_wins_the_race_against_a_stale_modal(): void
    {
        [$thread, $owner] = $this->fixture();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $newOwner = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $thread->update(['assigned_user_id' => $newOwner->id]);
        try {
            app(ManualAssistantAssignment::class)->assign($thread->id, $owner->id, $admin);
            $this->fail('Stale assignment must be rejected even for an administrator.');
        } catch (ValidationException) {
            $this->assertSame($newOwner->id, $thread->fresh()->assigned_user_id);
            $this->assertDatabaseCount('office_assistant_cases', 0);
        }
    }

    public function test_other_employee_cannot_take_a_human_owned_thread_for_the_assistant(): void
    {
        [$thread, $owner] = $this->fixture();
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->expectException(ValidationException::class);
        app(ManualAssistantAssignment::class)->assign($thread->id, $owner->id, $other);
    }

    public function test_closed_private_and_disallowed_mailboxes_are_not_available(): void
    {
        [$thread, $owner, , $box] = $this->fixture();
        $service = app(ManualAssistantAssignment::class);
        foreach (['closed', 'spam', 'draft'] as $status) {
            $thread->update(['status' => $status]);
            $this->assertFalse($service->available($thread->fresh(), $owner));
        }
        $thread->update(['status' => 'in_progress']);
        $box->users()->attach($owner);
        $this->assertFalse($service->available($thread->fresh(), $owner));
        $box->users()->detach();
        config(['office_assistant.mailbox_ids' => []]);
        $this->assertFalse($service->available($thread->fresh(), $owner));
        $this->assertDatabaseCount('office_assistant_cases', 0);
    }

    public function test_customer_cannot_assign_and_assistant_never_receives_crm_login_rights(): void
    {
        [$thread, $owner, $assistant] = $this->fixture();
        $client = User::factory()->create(['role' => 'client', 'is_active' => true]);
        $this->assertFalse(app(ManualAssistantAssignment::class)->available($thread, $client));
        app(ManualAssistantAssignment::class)->assign($thread->id, $owner->id, $owner);
        $assistant->refresh();
        $this->assertFalse($assistant->is_active);
        $this->assertFalse($assistant->is_crm_user);
        $this->assertFalse($assistant->isManager());
        $this->assertSame('client', $assistant->role);
    }
}
