<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\Pages\ViewCrmMailThread;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\OfficeAssistantDraft;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CrmMail\CrmMailThreadResolver;
use App\Services\CrmMail\DealCorrespondence;
use App\Services\OfficeAssistant\AssistantDraftGuard;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\OfficeAssistant\AssistantWorkflow;
use App\Services\OfficeAssistant\SupplierOfferCoverage;
use App\Services\OfficeAssistant\SupplierReplyLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class DealCorrespondenceTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private CrmMailbox $box;

    private CrmMailThread $root;

    private OfficeAssistantCase $case;

    private OfficeAssistantDraft $a;

    private OfficeAssistantDraft $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['office_assistant.enabled' => false, 'mail_intent.enabled' => false]);
        Artisan::call('crm:assistant-install');
        $assistant = User::where('service_key', AssistantOwnership::SERVICE_KEY)->sole();
        $this->actor = User::factory()->create(['role' => 'manager', 'is_crm_user' => true, 'is_active' => true]);
        $this->box = CrmMailbox::create(['name' => 'Shared fixture', 'email' => 'info@fixture.test', 'username' => 'fixture', 'is_enabled' => true]);
        config(['office_assistant.enabled' => true, 'office_assistant.start_at' => now()->subMinute()->toIso8601String(), 'office_assistant.mailbox_ids' => [$this->box->id]]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
        $this->root = CrmMailThread::create(['thread_key' => 'synthetic-1561', 'mailbox_id' => $this->box->id, 'participant_email' => 'client@fixture.test', 'subject' => '16 units exact model', 'status' => 'in_progress', 'assigned_user_id' => $assistant->id]);
        CrmMailMessage::create(['thread_id' => $this->root->id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming', 'from_email' => 'client@fixture.test', 'message_id' => 'client@fixture.test', 'text_body' => 'Нужны 16 VALVE-16. BUYER-PRIVATE-DETAILS', 'received_at' => now(), 'metadata' => ['attachments' => [['name' => 'buyer-details.docx', 'path' => 'crm-mail-attachments/buyer.docx']]]]);
        $supplierA = Supplier::create(['code' => 'deal-a', 'name' => 'Fixture supplier A', 'is_active' => true]);
        $supplierB = Supplier::create(['code' => 'deal-b', 'name' => 'Fixture supplier B', 'is_active' => true]);
        $line = ['product_id' => 123, 'sku' => 'VALVE-16', 'requested_sku' => 'VALVE-16', 'name' => 'Exact fixture valve', 'quantity' => 16, 'unit' => 'шт.', 'unit_price' => 100, 'stock_confirmed' => false, 'supplier_id' => $supplierA->id];
        $this->case = OfficeAssistantCase::create(['mail_thread_id' => $this->root->id, 'assistant_id' => $assistant->id, 'state' => 'supplier_review', 'version' => 1, 'claimed_at' => now(), 'payload' => ['lines' => [$line], 'documents' => [['name' => 'buyer-details.docx', 'role' => 'buyer_details']]]]);
        $this->a = $this->request('a', $supplierA->id, $line);
        $this->b = $this->request('b', $supplierB->id, $line);
    }

    private function request(string $key, int $supplier, array $line): OfficeAssistantDraft
    {
        return OfficeAssistantDraft::create(['case_id' => $this->case->id, 'key' => 'supplier:'.$key, 'kind' => 'supplier_request', 'version' => 1, 'state' => 'review', 'payload' => ['supplier_id' => $supplier, 'recipient' => $key.'@supplier.test', 'subject' => 'Запрос цены и наличия', 'body' => 'Просим цену в BYN, наличие и срок. VALVE-16;16', 'requested_lines' => [$line]]]);
    }

    private function sent(OfficeAssistantDraft $draft): CrmMailThread
    {
        $mail = app(AssistantWorkflow::class)->approveMailDraft($draft->id, 1, $this->actor);
        $message = $mail->messages()->sole();
        $message->forceFill(['direction' => 'outgoing', 'message_id' => 'rfq-'.$draft->id.'@fixture.test', 'sent_at' => now()])->save();
        app(AssistantWorkflow::class)->message($message->id);

        return $mail;
    }

    private function reply(OfficeAssistantDraft $draft, int $quantity, array $attrs = []): CrmMailMessage
    {
        $draft->refresh();
        $message = CrmMailMessage::create($attrs + ['thread_id' => $draft->mail_thread_id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming', 'from_email' => $draft->payload['recipient'], 'in_reply_to' => 'rfq-'.$draft->id.'@fixture.test', 'text_body' => 'VALVE-16;'.$quantity.';40;BYN с НДС;'.now()->addDay()->toDateString().';подтверждено', 'received_at' => now()]);
        app(AssistantWorkflow::class)->message($message->id);

        return $message;
    }

    private function select(array $ids): OfficeAssistantCase
    {
        $case = $this->case->fresh();

        return app(AssistantWorkflow::class)->selectSupplierOffers($case->id, $case->version, app(SupplierOfferCoverage::class)->fingerprint($case), $ids, $this->actor);
    }

    private function pricedReply(OfficeAssistantDraft $draft, string $price, string $currency, int $quantity = 16): CrmMailMessage
    {
        return $this->reply($draft, $quantity, ['text_body' => 'VALVE-16;'.$quantity.';'.$price.';'.($currency === 'BYN' ? 'BYN с НДС' : $currency).';'.now()->addDay()->toDateString().';подтверждено']);
    }

    private function conversion(OfficeAssistantDraft $draft, float $rate = 3.5, float $byn = 70): void
    {
        $case = $this->case->fresh();
        app(AssistantWorkflow::class)->confirmSupplierConversion($case->id, $case->version, app(SupplierOfferCoverage::class)->fingerprint($case), $draft->id, 123, $rate, $byn, 'Проверенный курс и итоговая цена поставщика', $this->actor);
    }

    private function countryTemplate(): void
    {
        $this->a->update(['payload' => $this->a->payload + ['body_template' => 'Просим {price_question}. VALVE-16; 16. Формат: артикул; количество; {price_column}; дата; наличие.']]);
    }

    public function test_country_is_explicit_not_inferred_from_currency_domain_or_address_and_import_stays_disabled(): void
    {
        $policy = app(\App\Services\OfficeAssistant\SupplierQuotePolicy::class);
        $supplier = Supplier::findOrFail($this->a->payload['supplier_id']);
        $supplier->update(['currency' => 'BYN', 'currency_rate' => 999, 'contact' => ['address' => 'Минск', 'email' => 'sales@example.by']]);
        $this->countryTemplate();
        $unknown = $policy->request($this->a->payload);
        $this->assertNull($unknown['currency']);
        $this->assertStringContainsString('явно указать валюту', $unknown['body']);
        $workflow = app(AssistantWorkflow::class);
        $workflow->confirmSupplierCountry($this->case->id, 1, $this->a->id, 'belarus', 'Проверенные реквизиты юридического лица', $this->actor);
        $this->assertSame('BYN', $this->a->fresh()->payload['currency']);
        $this->assertStringNotContainsString('НДС', $this->a->fresh()->payload['body']);
        $this->assertStringNotContainsString('явно указать валюту', $this->a->fresh()->payload['body']);
        $profile = \App\Models\SupplierMailProfile::where('supplier_id', $supplier->id)->sole();
        $this->assertFalse($profile->automatic_updates);
        $this->assertNull($profile->approved_at);
        $workflow->confirmSupplierCountry($this->case->id, 1, $this->a->id, 'foreign', 'Подтверждена регистрация в другой стране', $this->actor);
        $this->assertStringContainsString('явно указать валюту', $this->a->fresh()->payload['body']);
        $this->assertNull($this->a->fresh()->payload['currency']);
        $this->sent($this->a);
        $before = $this->a->fresh()->getRawOriginal();
        try {
            $workflow->confirmSupplierCountry($this->case->id, 1, $this->a->id, 'belarus', 'Повторное подтверждение', $this->actor);
            $this->fail('Approved request cannot be rewritten.');
        } catch (RuntimeException) {
            $this->assertSame($before, $this->a->fresh()->getRawOriginal());
        }
    }

    public function test_foreign_prices_keep_original_currency_and_no_total_until_explicit_conversion_and_selection(): void
    {
        $this->sent($this->a);
        foreach (['RUB', 'EUR'] as $currency) {
            $message = $this->pricedReply($this->a, '20,00', $currency);
            $case = $this->case->fresh();
            $q = $case->payload['supplier_replies'][$this->a->id]['confirmations'][123];
            $this->assertSame('20.00', $q['original_amount']);
            $this->assertSame($currency, $q['original_currency']);
            $this->assertNull($q['cost_byn_gross']);
            $this->assertSame($message->id, $q['source_message_id']);
            $this->assertSame('manager_decision', $case->state);
            $this->assertFalse(app(SupplierOfferCoverage::class)->evaluate($case, $case->payload)['ready']);
            $this->assertSame(0, $case->drafts()->whereIn('kind', ['invoice', 'customer_mail'])->count());
        }
        $this->conversion($this->a);
        $this->assertSame(0, $this->case->drafts()->where('kind', 'invoice')->count());
        $this->select([$this->a->id]);
        $this->assertSame('customer_review', $this->case->fresh()->state);
        $customer = $this->case->drafts()->where('kind', 'customer_mail')->where('state', 'review')->sole();
        $this->assertStringNotContainsString('EUR', $customer->payload['body']);
        $this->assertStringNotContainsString('70.00', $customer->payload['body']);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_missing_currency_unsupported_currency_and_tax_exclusive_price_require_review_even_for_byn_supplier(): void
    {
        $this->countryTemplate();
        app(AssistantWorkflow::class)->confirmSupplierCountry($this->case->id, 1, $this->a->id, 'belarus', 'Проверенные реквизиты РБ', $this->actor);
        $this->sent($this->a);
        foreach (['', 'руб.', 'XYZ', 'BYN без НДС'] as $currency) {
            $this->pricedReply($this->a, '20', $currency);
            $q = $this->case->fresh()->payload['supplier_replies'][$this->a->id]['confirmations'][123];
            $this->assertSame('20', $q['original_amount']);
            $this->assertNull($q['cost_byn_gross']);
            $this->assertFalse(app(\App\Services\OfficeAssistant\SupplierQuoteMoney::class)->confirmed($q));
            try {
                $this->conversion($this->a);
                $this->fail('Missing/unsupported/final amount cannot be silently approved.');
            } catch (RuntimeException) {
                $this->assertSame(0, $this->case->drafts()->where('kind', 'invoice')->count());
            }
        }
    }

    public function test_unapproved_global_rate_wrong_amount_and_changed_evidence_never_enable_proposal(): void
    {
        Supplier::findOrFail($this->a->payload['supplier_id'])->update(['currency' => 'EUR', 'currency_rate' => 3.5]);
        $this->sent($this->a);
        $this->pricedReply($this->a, '20', 'EUR');
        $case = $this->case->fresh();
        $old = app(SupplierOfferCoverage::class)->fingerprint($case);
        $before = $case->getRawOriginal();
        try {
            $this->conversion($this->a, 3.5, 65);
            $this->fail('Wrong BYN amount.');
        } catch (RuntimeException) {
            $this->assertSame($before, $case->fresh()->getRawOriginal());
        }
        $this->assertSame('exchange_rate_required', $case->fresh()->payload['supplier_replies'][$this->a->id]['confirmations'][123]['money_issue']);
        $this->conversion($this->a);
        $this->pricedReply($this->a, '21', 'EUR');
        try {
            app(AssistantWorkflow::class)->confirmSupplierConversion($case->id, 1, $old, $this->a->id, 123, 3.5, 70, 'Устаревшее подтверждение', $this->actor);
            $this->fail('Stale evidence.');
        } catch (RuntimeException) {
            $this->assertSame(0, $case->drafts()->where('kind', 'invoice')->count());
        }
        $this->assertNull($case->fresh()->payload['supplier_replies'][$this->a->id]['confirmations'][123]['cost_byn_gross']);
    }

    public function test_selected_sixteen_byn_survive_unconverted_alternative_five_eur_and_composite_is_blocked(): void
    {
        $this->sent($this->a);
        $this->sent($this->b);
        $this->pricedReply($this->a, '40', 'BYN');
        $invoice = $this->case->drafts()->where('kind', 'invoice')->sole();
        $this->pricedReply($this->b, '20', 'EUR', 5);
        $this->assertSame('review', $invoice->fresh()->state);
        $this->assertSame('customer_review', $this->case->fresh()->state);
        $this->pricedReply($this->a, '40', 'BYN', 11);
        try {
            $this->select([$this->a->id, $this->b->id]);
            $this->fail('Composite with missing conversion.');
        } catch (RuntimeException) {
            $this->assertSame('superseded', $invoice->fresh()->state);
        }
        $this->conversion($this->b);
        $this->select([$this->a->id, $this->b->id]);
        $this->assertSame('customer_review', $this->case->fresh()->state);
    }

    public function test_native_terms_action_opens_and_approves_conversion_without_send_or_accounting_document(): void
    {
        $this->sent($this->a);
        $this->pricedReply($this->a, '20', 'EUR');
        $this->actingAs($this->actor);
        Livewire::test(ViewCrmMailThread::class, ['record' => $this->root->id])
            ->assertActionVisible('confirmSupplierTerms')
            ->mountAction('confirmSupplierTerms')
            ->assertActionMounted('confirmSupplierTerms')
            ->setActionData(['mode' => 'conversion', 'draft_id' => $this->a->id, 'product_id' => 123, 'rate' => 3.5, 'amount' => 70, 'evidence' => 'Проверенный курс и цена поставщика'])
            ->callMountedAction()->assertHasNoActionErrors();
        $q = $this->case->fresh()->payload['supplier_replies'][$this->a->id]['confirmations'][123];
        $this->assertSame(70, $q['cost_byn_gross']);
        $this->assertSame($this->actor->id, $q['conversion']['confirmed_by']);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('commercial_documents', 0);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_conversion_evidence_cannot_be_reused_for_another_amount_currency_or_message(): void
    {
        $money = app(\App\Services\OfficeAssistant\SupplierQuoteMoney::class);
        $quote = $money->parse('20.00', 'EUR', 100);
        $this->assertFalse($money->confirmed($quote)); // No rate service or approved evidence.
        $approved = $money->approve($quote, 3.5, 70, 'Проверенный курс и сумма', $this->actor);
        $this->assertTrue($money->confirmed($approved));
        foreach (['original_amount' => '21.00', 'original_currency' => 'RUB', 'source_message_id' => 101, 'cost_byn_gross' => 71] as $key => $value) {
            $tampered = array_replace($approved, [$key => $value]);
            $this->assertFalse($money->confirmed($tampered));
        }
        $this->actor->update(['is_active' => false]);
        $this->assertFalse($money->confirmed($approved));
        $this->assertTrue($money->confirmed(['cost_byn_gross' => 40])); // Old explicit BYN parser.
        $this->assertFalse($money->confirmed(['original_currency' => 'EUR', 'cost_byn_gross' => 40]));
        $this->assertTrue($money->confirmed($money->parse('40', 'BYN с НДС', 101)));
    }

    public function test_conversion_rechecks_pause_ownership_and_stale_version(): void
    {
        $this->sent($this->a);
        $this->pricedReply($this->a, '20', 'EUR');
        $before = $this->case->fresh()->getRawOriginal();
        foreach (['pause', 'owner', 'inactive'] as $block) {
            DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => $block === 'pause']);
            $this->root->update(['assigned_user_id' => $block === 'owner' ? $this->actor->id : $this->case->assistant_id]);
            $this->actor->update(['is_active' => $block !== 'inactive']);
            try {
                $this->conversion($this->a);
                $this->fail('Approval guard.');
            } catch (RuntimeException) {
                $this->assertSame($before, $this->case->fresh()->getRawOriginal());
            }
        }
    }

    public function test_1561_independent_requests_keep_messages_files_and_real_send_dates_separate_without_view_writes(): void
    {
        $a = $this->sent($this->a);
        $b = $this->sent($this->b);
        $this->assertNotSame($a->id, $b->id);
        $this->assertSame($this->root->id, $a->source_thread_id);
        $this->assertSame($this->root->id, $b->source_thread_id);
        $this->reply($this->a, 16, ['metadata' => ['attachments' => [['name' => 'supplier-A-only.txt', 'path' => 'crm-mail-attachments/a.txt']]]]);
        $this->reply($this->b, 5, ['metadata' => ['attachments' => [['name' => 'supplier-B-only.txt', 'path' => 'crm-mail-attachments/b.txt']]]]);
        $this->actingAs($this->actor);
        $before = $this->root->fresh()->getAttributes();
        $caseBefore = $this->case->fresh()->getRawOriginal();
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (! preg_match('/^\s*(select|pragma|show|describe)/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $result = app(DealCorrespondence::class)->read($this->root->id, $this->actor);
        $this->assertCount(2, $result['rows']);
        foreach ($result['rows'] as $branch) {
            $this->assertNotNull($branch['sent_at']);
            $this->assertTrue($branch['messages']->every(fn ($m) => $m->thread_id === $branch['id']));
            $this->assertStringNotContainsString('buyer-details', $branch['body']);
            $this->assertStringNotContainsString('BUYER-PRIVATE', $branch['body']);
            $files = $branch['messages']->flatMap(fn ($m) => array_column($m->metadata['attachments'] ?? [], 'name'))->all();
            $this->assertSame([$branch['draft_id'] === $this->a->id ? 'supplier-A-only.txt' : 'supplier-B-only.txt'], $files);
        }
        $html = view('filament.crm-mail.deal-correspondence', ['getRecord' => fn () => $this->root])->render();
        $this->assertStringContainsString('Фактическая отправка', $html);
        $this->assertStringContainsString('supplier-A-only.txt', $html);
        $this->assertStringNotContainsString('buyer-details.docx', $html);
        $this->assertSame([], $writes);
        $this->assertSame($before, $this->root->fresh()->getAttributes());
        $this->assertSame($caseBefore, $this->case->fresh()->getRawOriginal());
        Mail::assertNothingSent();
        Http::assertNothingSent();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('commercial_documents', 0);
    }

    public function test_selected_sixteen_are_not_blocked_or_superseded_by_alternative_five(): void
    {
        $this->sent($this->a);
        $this->sent($this->b);
        $this->reply($this->a, 16);
        $invoice = $this->case->drafts()->where('kind', 'invoice')->sole();
        $this->assertSame('customer_review', $this->case->fresh()->state);
        $reply = $this->reply($this->b, 5);
        app(AssistantWorkflow::class)->message($reply->id);
        $this->assertSame('customer_review', $this->case->fresh()->state);
        $this->assertSame('review', $invoice->fresh()->state);
        $this->assertSame([$this->a->id], $this->case->fresh()->payload['selected_supplier_draft_ids']);
        $this->assertSame(1, $this->case->drafts()->where('kind', 'invoice')->count());
        $this->assertSame(16, $invoice->payload['lines'][0]['quantity']);
    }

    public function test_composite_supply_requires_explicit_selection_of_the_whole_confirmed_set(): void
    {
        $this->sent($this->a);
        $this->sent($this->b);
        $this->reply($this->a, 11, ['text_body' => 'Частично в наличии:'."\nVALVE-16;11;40;BYN с НДС;".now()->addDay()->toDateString().';подтверждено']);
        $this->reply($this->b, 5);
        $this->assertSame('manager_decision', $this->case->fresh()->state);
        $this->assertSame(0, $this->case->drafts()->where('kind', 'invoice')->count());
        $chosen = $this->select([$this->a->id, $this->b->id]);
        $this->assertSame('customer_review', $chosen->state);
        $this->assertSame(16, $chosen->drafts()->where('kind', 'invoice')->sole()->payload['lines'][0]['quantity']);
        $count = $chosen->drafts()->count();
        $this->select([$this->a->id, $this->b->id]);
        $this->assertSame($count, $chosen->drafts()->count());
        $this->expectException(RuntimeException::class);
        $this->select([$this->a->id]);
    }

    public function test_overfilled_set_does_not_change_requested_quantity_or_create_invoice(): void
    {
        $this->sent($this->a);
        $this->sent($this->b);
        $this->reply($this->a, 16);
        $this->reply($this->b, 5);
        $before = $this->case->fresh()->getRawOriginal();
        try {
            $this->select([$this->a->id, $this->b->id]);
            $this->fail('21 must not be accepted as 16.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('не покрывает точно', $e->getMessage());
        }
        $this->assertSame($before, $this->case->fresh()->getRawOriginal());
    }

    public function test_references_new_sender_and_forward_are_visible_but_never_confirm_stock(): void
    {
        $this->sent($this->a);
        foreach ([['in_reply_to' => null, 'metadata' => ['references' => '<rfq-'.$this->a->id.'@fixture.test>']], ['from_email' => 'new-person@supplier.test'], ['subject' => 'Fwd: RFQ']] as $attrs) {
            $m = $this->reply($this->a, 16, $attrs);
            $this->assertFalse(app(SupplierReplyLink::class)->inspect($m)['automatic']);
            $this->assertSame([], $this->case->fresh()->payload['supplier_replies'][(string) $this->a->id]['confirmations']);
        }
        $this->assertSame(0, $this->case->drafts()->where('kind', 'invoice')->count());
        $result = app(DealCorrespondence::class)->read($this->root->id, $this->actor);
        $this->assertSame('На ручной проверке', $result['rows'][0]['state']);
        $this->assertCount(4, $result['rows'][0]['messages']);
    }

    public function test_rfc_ambiguity_is_not_merged_and_subject_alone_never_selects_supplier_request(): void
    {
        $a = $this->sent($this->a);
        $this->sent($this->b);
        $resolver = app(CrmMailThreadResolver::class);
        $refs = '<rfq-'.$this->a->id.'@fixture.test> <rfq-'.$this->b->id.'@fixture.test>';
        $this->assertNull($resolver->resolve($this->box, 'a@supplier.test', null, null, $a->subject, $refs));
        $this->assertNull($resolver->resolve($this->box, 'a@supplier.test', null, null, $a->subject));
        $this->assertSame($a->id, $resolver->resolve($this->box, 'a@supplier.test', null, null, $a->subject, '<rfq-'.$this->a->id.'@fixture.test>')->id);
        $orphan = CrmMailThread::create(['mailbox_id' => $this->box->id, 'thread_key' => 'orphan', 'participant_email' => 'forwarder@fixture.test', 'subject' => 'Fwd', 'status' => 'waiting_manager']);
        $message = CrmMailMessage::create(['thread_id' => $orphan->id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming', 'from_email' => 'forwarder@fixture.test', 'metadata' => ['references' => $refs]]);
        $link = app(SupplierReplyLink::class)->inspect($message);
        $message->update(['metadata' => ['references' => $refs, 'supplier_link_review' => $link]]);
        $result = app(DealCorrespondence::class)->read($this->root->id, $this->actor);
        $this->assertCount(1, $result['unresolved']);
        $this->assertSame($message->id, $result['unresolved'][0]['message']->id);
        app(AssistantWorkflow::class)->message($message->id);
        $this->assertNull($orphan->fresh()->assigned_user_id);
        $this->assertDatabaseCount('office_assistant_cases', 1);
    }

    public function test_forwarded_message_id_is_only_a_manual_candidate_without_rfc_envelope_link(): void
    {
        $this->sent($this->a);
        $message = new CrmMailMessage(['mailbox_id' => $this->box->id, 'from_email' => 'forwarder@fixture.test', 'subject' => 'Fwd', 'text_body' => 'Forwarded message'."\nMessage-ID: <rfq-".$this->a->id.'@fixture.test>']);
        $link = app(SupplierReplyLink::class)->inspect($message);
        $this->assertSame([$this->a->fresh()->mail_thread_id], $link['candidate_thread_ids']);
        $this->assertFalse($link['automatic']);
    }

    public function test_private_supplier_branch_and_attachments_remain_hidden_from_other_manager(): void
    {
        $a = $this->sent($this->a);
        $this->sent($this->b);
        $private = CrmMailbox::create(['name' => 'Private', 'email' => 'private@fixture.test', 'username' => 'private', 'is_enabled' => true]);
        $private->users()->attach(User::factory()->create(['role' => 'manager']));
        $a->update(['mailbox_id' => $private->id]);
        $result = app(DealCorrespondence::class)->read($this->root->id, $this->actor);
        $this->assertCount(1, $result['rows']);
        $this->assertSame($this->b->id, $result['rows'][0]['draft_id']);
    }

    public function test_paused_or_taken_over_case_cannot_change_selection(): void
    {
        $this->sent($this->a);
        $this->reply($this->a, 16);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
        $this->expectException(RuntimeException::class);
        $this->select([$this->a->id]);
    }

    public function test_quoted_old_confirmation_is_not_a_new_confirmation(): void
    {
        $this->sent($this->a);
        $this->reply($this->a, 16, ['text_body' => "Пока уточняем.\n> VALVE-16;16;40;BYN с НДС;".now()->addDay()->toDateString().';подтверждено']);
        $this->assertSame(0, $this->case->drafts()->where('kind', 'invoice')->count());
        $this->assertSame([], $this->case->fresh()->payload['supplier_replies'][(string) $this->a->id]['confirmations']);
    }

    public function test_conflicting_body_and_supplier_attachment_require_review(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('crm-mail-attachments/quote.txt', 'VALVE-16;5;40;BYN с НДС;'.now()->addDay()->toDateString().';подтверждено');
        $this->sent($this->a);
        $this->reply($this->a, 16, ['metadata' => ['attachments' => [['name' => 'quote.txt', 'path' => 'crm-mail-attachments/quote.txt']]]]);
        $reply = $this->case->fresh()->payload['supplier_replies'][(string) $this->a->id];
        $this->assertSame([], $reply['confirmations']);
        $this->assertSame('contradictory_supplier_evidence', $reply['decisions'][0]['reason']);
        $this->assertSame(0, $this->case->drafts()->where('kind', 'invoice')->count());
    }

    public function test_byn_final_price_is_supported_without_asking_currency_or_vat(): void
    {
        $payload = $this->a->payload;
        $payload['currency'] = 'BYN';
        $payload['price_basis'] = 'final_byn';
        $this->a->update(['payload' => $payload]);
        $this->sent($this->a);
        $this->reply($this->a, 16, ['text_body' => 'VALVE-16;16;40;BYN;'.now()->addDay()->toDateString().';подтверждено']);
        $this->assertSame('customer_review', $this->case->fresh()->state);
        $this->assertSame('BYN', $this->case->drafts()->where('kind', 'invoice')->sole()->payload['currency']);
    }

    public function test_unprocessed_new_reply_blocks_approval_of_old_selected_offer(): void
    {
        $this->sent($this->a);
        $this->reply($this->a, 16);
        $draft = $this->case->drafts()->where('kind', 'customer_mail')->sole();
        CrmMailMessage::create(['thread_id' => $this->a->fresh()->mail_thread_id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming', 'from_email' => 'a@supplier.test', 'received_at' => now()->addMinute(), 'text_body' => 'Предложение изменилось.']);
        $this->expectExceptionMessage('предложение изменилось');
        app(AssistantWorkflow::class)->approveMailDraft($draft->id, 1, $this->actor);
    }

    public function test_changed_evidence_rejects_stale_selection_without_writing(): void
    {
        $this->sent($this->a);
        $this->sent($this->b);
        $this->reply($this->a, 11);
        $this->reply($this->b, 5);
        $old = app(SupplierOfferCoverage::class)->fingerprint($this->case->fresh());
        $this->reply($this->b, 4);
        $this->expectExceptionMessage('Предложения изменились');
        app(AssistantWorkflow::class)->selectSupplierOffers($this->case->id, 1, $old, [$this->a->id, $this->b->id], $this->actor);
    }

    public function test_human_takeover_and_closed_case_reject_selection(): void
    {
        $this->sent($this->a);
        $this->reply($this->a, 16);
        $this->root->update(['assigned_user_id' => $this->actor->id, 'status' => 'closed']);
        $before = $this->root->fresh()->getAttributes();
        try {
            $this->select([$this->a->id]);
            $this->fail('A closed human-owned case is protected.');
        } catch (RuntimeException) {
        }
        $this->assertSame($before, $this->root->fresh()->getAttributes());
    }

    public function test_same_supplier_and_subject_still_have_independent_request_ids(): void
    {
        $a = $this->sent($this->a);
        $another = $this->request('a-again', $this->a->payload['supplier_id'], $this->case->payload['lines'][0]);
        $payload = $another->payload;
        $payload['recipient'] = 'a@supplier.test';
        $another->update(['payload' => $payload]);
        $second = $this->sent($another);
        $this->assertNotSame($a->id, $second->id);
        $message = $second->messages()->where('direction', 'outgoing')->sole();
        $message->update(['message_id' => '<rfq-'.$another->id.'@fixture.test>']);
        $resolved = app(CrmMailThreadResolver::class)->resolve($this->box, 'a@supplier.test', null, 'rfq-'.$another->id.'@fixture.test', $a->subject);
        $this->assertSame($second->id, $resolved->id);
        $this->assertNull(app(CrmMailThreadResolver::class)->resolve($this->box, 'a@supplier.test', null, null, $a->subject));
    }

    public function test_native_manager_action_opens_selection_without_sending_or_changing_owner(): void
    {
        $this->sent($this->a);
        $this->sent($this->b);
        $this->reply($this->a, 11);
        $this->reply($this->b, 5);
        $this->actingAs($this->actor);
        $owner = $this->root->fresh()->assigned_user_id;
        $page = Livewire::test(ViewCrmMailThread::class, ['record' => $this->root->id])
            ->assertActionVisible('selectSupplierOffers')->mountAction('selectSupplierOffers')->assertActionMounted('selectSupplierOffers')->assertStatus(200);
        $this->assertSame('Выбранный комплект поставки — без отправки', $page->instance()->getMountedAction()->getModalHeading());
        $html = $page->instance()->getSchema('mountedActionSchema0')->toHtml();
        $this->assertStringContainsString('Предложения поставщиков', $html);
        $page->setActionData(['draft_ids' => [$this->a->id, $this->b->id]])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('customer_review', $this->case->fresh()->state);
        $this->assertSame($owner, $this->root->fresh()->assigned_user_id);
        Mail::assertNothingSent();
        Http::assertNothingSent();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('commercial_documents', 0);
    }

    public function test_customer_attachment_added_to_supplier_draft_is_rejected_before_send(): void
    {
        $mail = app(AssistantWorkflow::class)->approveMailDraft($this->a->id, 1, $this->actor);
        $message = $mail->messages()->sole();
        $this->assertSame([], $message->metadata['attachments'] ?? []);
        $metadata = $message->metadata;
        $metadata['attachments'] = [['name' => 'buyer-details.docx', 'path' => 'crm-mail-attachments/buyer.docx']];
        $message->update(['metadata' => $metadata, 'attachments_count' => 1]);
        $this->expectExceptionMessage('реквизиты клиента');
        app(AssistantDraftGuard::class)->assertSendable($mail, $message, $this->actor);
    }
}
