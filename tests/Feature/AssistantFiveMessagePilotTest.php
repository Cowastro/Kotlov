<?php

namespace Tests\Feature;

use App\Jobs\OfficeAssistant\ProcessAssistantMessage;
use App\Models\CrmMailAssessment;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\OfficeAssistantDraft;
use App\Models\Supplier;
use App\Models\SupplierMailProfile;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\OfficeAssistant\AssistantPilotScope;
use App\Services\OfficeAssistant\AssistantWorkflow;
use App\Services\OfficeAssistant\FiveMessagePilot;
use App\Services\OfficeAssistant\MailMeaning;
use App\Services\OfficeAssistant\MeaningReplyReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use Tests\TestCase;

class AssistantFiveMessagePilotTest extends TestCase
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
        $this->box = CrmMailbox::create(['name' => 'Pilot', 'email' => 'five@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        config(['office_assistant.enabled' => true, 'office_assistant.start_at' => now()->subDay()->toIso8601String(), 'office_assistant.mailbox_ids' => [$this->box->id], 'mail_intent.enabled' => false, 'mail_intent.automatic_price_updates' => false]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
    }

    private function incoming(string $body = 'Предлагаем котлы по акции', array $attributes = []): CrmMailMessage
    {
        $thread = CrmMailThread::create(['mailbox_id' => $this->box->id, 'thread_key' => uniqid('five', true), 'participant_email' => 'client@example.test', 'subject' => 'Письмо', 'status' => 'new']);

        return CrmMailMessage::create($attributes + ['thread_id' => $thread->id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming', 'from_email' => 'client@example.test', 'text_body' => $body, 'received_at' => now()]);
    }

    public function test_prepare_captures_boundary_but_processes_nothing_and_cannot_reset_it(): void
    {
        $old = $this->incoming();
        $p = app(FiveMessagePilot::class)->prepare($this->actor);
        $this->assertSame($old->id, (int) $p->after_message_id);
        $this->assertSame('prepared', $p->state);
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
        $this->assertSame(0, app(FiveMessagePilot::class)->process($this->actor));
        $this->incoming();
        $again = app(FiveMessagePilot::class)->prepare($this->actor);
        $this->assertEquals($p, $again);
        $this->assertFalse(app(AssistantOwnership::class)->running());
    }

    public function test_exactly_five_new_messages_in_total_including_marketing_and_retries(): void
    {
        $old = $this->incoming('Нужны 12 штук: Затвор DN50 PN16, седло PTFE.');
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->incoming('Предлагаем котлы по акции', ['received_at' => now()->subDay()]); // late import is not new mail
        $new = [];
        for ($i = 0; $i < 7; $i++) {
            $new[] = $this->incoming();
        }
        $this->assertSame(5, app(FiveMessagePilot::class)->process($this->actor));
        $this->assertSame(0, app(FiveMessagePilot::class)->process($this->actor));
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->assertSame(0, app(FiveMessagePilot::class)->process($this->actor));
        $this->assertSame(array_map(fn ($m) => $m->id, array_slice($new, 0, 5)), DB::table('office_assistant_pilot_entries')->orderBy('slot')->pluck('message_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([1, 2, 3, 4, 5], DB::table('office_assistant_pilot_entries')->orderBy('slot')->pluck('slot')->map(fn ($n) => (int) $n)->all());
        $this->assertSame('finished', DB::table('office_assistant_pilots')->value('state'));
        $this->assertDatabaseCount('crm_mail_assessments', 5);
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertNull($old->thread->fresh()->assigned_user_id);
        $this->assertDatabaseMissing('crm_mail_assessments', ['message_id' => $old->id]);
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }

    public function test_drafts_only_with_global_pause_and_old_dispatcher_still_disabled(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $m = $this->incoming('Нужны 12 штук: Затвор DN50 PN16, седло строго PTFE, пневмопривод двойного действия. Требования: насыщенный пар до +155 °C.');
        $this->assertSame(1, app(FiveMessagePilot::class)->process($this->actor));
        $draft = OfficeAssistantDraft::sole();
        $this->assertSame('review', $draft->state);
        $this->assertNotNull($draft->payload['pilot_entry_id']);
        $this->assertNull($draft->payload['recipient']);
        $this->assertFalse(app(AssistantOwnership::class)->running());
        $this->assertFalse(app(AssistantPilotScope::class)->active());
        $this->artisan('crm:assistant-dispatch', ['--limit' => 50])->assertSuccessful();
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        $this->assertDatabaseCount('commercial_documents', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('supplier_mail_batches', 0);
        $payload = $draft->payload;
        $payload['recipient'] = 'supplier@example.test';
        $draft->update(['payload' => $payload]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Пилот');
        app(AssistantWorkflow::class)->approveMailDraft($draft->id, $draft->version, $this->actor);
    }

    public function test_closed_employee_owned_and_preexisting_cases_are_skipped_without_mutation(): void
    {
        $assistant = User::where('service_key', AssistantOwnership::SERVICE_KEY)->sole();
        $old = $this->incoming();
        $old->thread->update(['assigned_user_id' => $assistant->id]);
        OfficeAssistantCase::create(['mail_thread_id' => $old->thread_id, 'assistant_id' => $assistant->id, 'state' => 'manager_decision', 'claimed_at' => now()]);
        app(FiveMessagePilot::class)->prepare($this->actor);
        $employee = $this->incoming();
        $employee->thread->update(['assigned_user_id' => $this->actor->id]);
        $closed = $this->incoming();
        $closed->thread->update(['status' => 'closed']);
        $followup = $this->incoming('', ['thread_id' => $old->thread_id]);
        $before = OfficeAssistantCase::sole()->getAttributes();
        $this->assertSame(3, app(FiveMessagePilot::class)->process($this->actor));
        $this->assertSame(['employee_owned', 'closed_or_missing', 'existing_case'], DB::table('office_assistant_pilot_entries')->orderBy('slot')->pluck('reason')->all());
        $this->assertSame($before, OfficeAssistantCase::sole()->getAttributes());
        $this->assertSame($this->actor->id, $employee->thread->fresh()->assigned_user_id);
        $this->assertSame('closed', $closed->thread->fresh()->status);
        $this->assertDatabaseCount('crm_mail_assessments', 0);
    }

    public function test_failure_consumes_one_slot_rolls_back_partial_changes_and_clears_scope(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $m = $this->incoming();
        CrmMailAssessment::creating(function () use ($m): void {
            DB::table('crm_mail_threads')->where('id', $m->thread_id)->update(['status' => 'in_progress']);
            throw new \RuntimeException('fixture');
        });
        $this->assertSame(1, app(FiveMessagePilot::class)->process($this->actor));
        $this->assertSame(0, app(FiveMessagePilot::class)->process($this->actor));
        CrmMailAssessment::flushEventListeners();
        $this->assertSame('new', $m->thread->fresh()->status);
        $this->assertSame('error', DB::table('office_assistant_pilot_entries')->value('state'));
        $this->assertFalse(app(AssistantPilotScope::class)->active());
        $this->assertSame(1, (int) DB::table('office_assistant_pilots')->value('used_count'));
    }

    public function test_price_updates_are_blocked_even_if_global_auto_price_flags_are_on(): void
    {
        $supplier = Supplier::where('code', 'chisty_bereg')->firstOrFail();
        $offer = SupplierProduct::create(['supplier_id' => $supplier->id, 'supplier_article' => '00001611', 'price' => 100, 'price_byn' => 100, 'currency' => 'BYN', 'currency_rate' => 1, 'stock_quantity' => 10, 'in_stock' => true, 'raw' => ['unit' => 'шт.']]);
        SupplierMailProfile::create(['supplier_id' => $supplier->id, 'approved_by' => $this->actor->id, 'approved_at' => now(), 'automatic_updates' => true, 'watermark_date' => now()->subDay()->toDateString(), 'settings' => ['sender_emails' => ['ex@bereg.by'], 'currency' => 'BYN', 'vat' => 'included', 'max_price_change_percent' => 5, 'max_stock_change' => 50]]);
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Список');
        $book->getActiveSheet()->fromArray([['Код', 'Номенклатура', 'Единица измерения', 'Свободно', 'Цена ОПТ с НДС, BYN'], ['00001611', 'Товар', 'шт.', 12, 101]]);
        Storage::disk('local')->makeDirectory('crm-mail-attachments');
        $path = 'crm-mail-attachments/pilot.xls';
        (new Xls($book))->save(Storage::disk('local')->path($path));
        $book->disconnectWorksheets();
        app(FiveMessagePilot::class)->prepare($this->actor);
        $m = $this->incoming('', ['from_email' => 'ex@bereg.by', 'metadata' => ['attachments' => [['path' => $path, 'name' => 'Остатки и цены на '.now()->format('dmY').'.xls']]]]);
        config(['mail_intent.enabled' => true, 'mail_intent.automatic_price_updates' => true]);
        app(FiveMessagePilot::class)->process($this->actor);
        $this->assertSame('supplier_price', CrmMailAssessment::sole()->category);
        $this->assertSame('100.00', $offer->fresh()->price);
        $this->assertSame(10, $offer->fresh()->stock_quantity);
        $this->assertDatabaseCount('supplier_mail_batches', 0);
    }

    public function test_cooperation_pilot_draft_cannot_be_approved_into_an_outgoing_message(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $m = $this->incoming('Предлагаем сотрудничество. Производим насосы.');
        app(MailMeaning::class)->record($m); // Already classified by normal intake, not yet approved.
        app(FiveMessagePilot::class)->process($this->actor);
        $a = CrmMailAssessment::sole();
        $this->assertNotNull($a->payload['reply_draft']);
        config(['mail_intent.enabled' => true]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Пилот');
        app(MeaningReplyReview::class)->approve($a->id, $this->actor);
    }

    public function test_already_approved_manager_draft_is_not_changed_by_the_pilot(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $m = $this->incoming('Предлагаем сотрудничество. Производим насосы.');
        $a = app(MailMeaning::class)->record($m);
        $a->update(['approved_at' => now(), 'approved_by' => $this->actor->id]);
        $before = $a->fresh()->getAttributes();
        app(FiveMessagePilot::class)->process($this->actor);
        $this->assertSame($before, $a->fresh()->getAttributes());
        $this->assertSame('approved_draft_exists', DB::table('office_assistant_pilot_entries')->value('reason'));
        $this->assertNull($m->thread->fresh()->assigned_user_id);
    }

    public function test_pilot_neither_reads_nor_drains_an_existing_queue_job(): void
    {
        $old = $this->incoming('Нужны 12 штук: Затвор DN50 PN16, седло PTFE.');
        ProcessAssistantMessage::dispatch($old->id)->onQueue('office-assistant');
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->incoming();
        app(FiveMessagePilot::class)->process($this->actor);
        Queue::assertPushed(ProcessAssistantMessage::class, 1);
        Queue::assertPushed(ProcessAssistantMessage::class, fn ($job) => $job->messageId === $old->id);
        $this->assertDatabaseMissing('crm_mail_assessments', ['message_id' => $old->id]);
        $this->assertNull($old->thread->fresh()->assigned_user_id);
    }

    public function test_prepared_mailbox_scope_cannot_expand_or_include_personal_mail(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $other = CrmMailbox::create(['name' => 'Outside snapshot', 'email' => 'outside@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        config(['office_assistant.mailbox_ids' => [$this->box->id, $other->id]]);
        $this->incoming('', ['mailbox_id' => $other->id]);
        $this->box->users()->attach($this->actor->id);
        $this->incoming();
        $this->assertSame(0, app(FiveMessagePilot::class)->process($this->actor));
        $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
        $this->assertDatabaseCount('crm_mail_assessments', 0);
    }

    public function test_missing_assistant_start_configuration_cannot_consume_the_budget(): void
    {
        app(FiveMessagePilot::class)->prepare($this->actor);
        $this->incoming();
        config(['office_assistant.start_at' => null]);
        try {
            app(FiveMessagePilot::class)->process($this->actor);
            $this->fail('Missing configuration must stop the pilot.');
        } catch (\RuntimeException) {
            $this->assertSame(0, (int) DB::table('office_assistant_pilots')->value('used_count'));
            $this->assertDatabaseCount('office_assistant_pilot_entries', 0);
        }
    }

    public function test_command_has_no_resume_or_limit_override_and_does_not_prepare_by_default(): void
    {
        $this->artisan('crm:assistant-pilot')->assertSuccessful();
        $this->assertSame('disabled', DB::table('office_assistant_pilots')->value('state'));
        $this->artisan('crm:assistant-pilot', ['--prepare' => true, '--process' => true, '--actor' => $this->actor->id])->assertFailed();
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
        $this->expectException(\RuntimeException::class);
        app(FiveMessagePilot::class)->prepare($this->actor);
    }
}
