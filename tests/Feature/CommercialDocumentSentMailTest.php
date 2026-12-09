<?php

namespace Tests\Feature;

use App\Filament\Resources\CommercialDocuments\Pages\ViewCommercialDocument;
use App\Models\Category;
use App\Models\CommercialDocument;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\Product;
use App\Models\User;
use App\Services\CommercialDocuments\CommercialDocumentReadiness;
use App\Services\CommercialDocuments\CommercialDocumentSentMail;
use App\Services\CommercialDocuments\CommercialDocumentWorkflow;
use App\Services\CommercialDocuments\CommercialOfferCopilotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CommercialDocumentSentMailTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $owner = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $mailbox = CrmMailbox::create(['name' => 'Общий ящик', 'email' => 'shared@example.test', 'username' => 'shared@example.test', 'is_enabled' => true]);
        $thread = CrmMailThread::create(['mailbox_id' => $mailbox->id, 'thread_key' => 'synthetic-1570',
            'participant_email' => 'buyer@example.test', 'subject' => 'Другой заголовок', 'status' => 'waiting_manager',
            'assigned_user_id' => $owner->id, 'next_follow_up_at' => now()->addHour()]);
        $quote = CommercialDocument::create(['type' => 'quote', 'status' => 'draft', 'number' => 'КП-2026-00072',
            'manager_id' => $manager->id, 'client_email' => 'buyer@example.test',
            'payment_terms' => 'Предоплата', 'delivery_terms' => 'Самовывоз']);
        $quote->items()->create(['name' => 'Синтетическая позиция', 'quantity' => 1, 'unit_price' => 12240]);
        $message = CrmMailMessage::create(['thread_id' => $thread->id, 'mailbox_id' => $mailbox->id,
            'sent_by_user_id' => $owner->id, 'from_email' => 'shared@example.test', 'direction' => 'outgoing', 'sent_at' => now()->subMinutes(5),
            'subject' => 'Ответ на запрос', 'to' => [['email' => 'buyer@example.test']],
            'metadata' => ['attachments' => [['name' => 'Коммерческое-предложение-КП-2026-00072.pdf']]]]);

        return [$quote->fresh(), $manager, $message, $thread, $mailbox];
    }

    public function test_exact_sent_pdf_can_be_linked_without_resending_or_changing_thread_owner(): void
    {
        Mail::fake();
        [$quote, $manager, $message, $thread] = $this->fixture();
        $threadBefore = $thread->fresh()->getRawOriginal();
        $itemsBefore = $quote->items()->get()->toArray();
        $totalBefore = $quote->total;
        $service = app(CommercialDocumentSentMail::class);
        $service->link($quote, $message->id, $manager);
        $quote->refresh();
        $this->assertSame('sent', $quote->status);
        $this->assertSame($message->id, $quote->sent_mail_message_id);
        $this->assertSame($thread->id, $quote->crm_mail_thread_id);
        $this->assertSame($manager->id, $quote->manager_id);
        $this->assertSame($itemsBefore, $quote->items()->get()->toArray());
        $this->assertSame($totalBefore, $quote->total);
        $this->assertTrue($message->sent_at->equalTo($quote->sent_at));
        $this->assertSame($threadBefore, $thread->fresh()->getRawOriginal());
        $before = $quote->getRawOriginal();
        $service->link($quote, $message->id, $manager);
        $this->assertSame($before, $quote->fresh()->getRawOriginal());
        $this->assertCount(1, $quote->contact_history);
        $this->assertSame($thread->id, app(CommercialDocumentWorkflow::class)->createMailDraft($quote, $manager)->id);
        $this->assertDatabaseCount('crm_mail_messages', 1);
        $this->assertDatabaseCount('commercial_document_portal_links', 0);
        Mail::assertNothingSent();
    }

    public function test_subject_recipient_revision_drafts_and_private_mail_are_not_false_matches(): void
    {
        [$quote, $manager, $message, , $mailbox] = $this->fixture();
        $service = app(CommercialDocumentSentMail::class);
        $original = $message->getAttributes();
        foreach ([
            ['to' => [['email' => 'another@example.test']]],
            ['direction' => 'incoming'],
            ['direction' => 'draft'],
            ['sent_at' => null],
            ['metadata' => [], 'subject' => $quote->number],
            ['metadata' => ['attachments' => [['name' => 'Коммерческое-предложение-КП-2026-000720.pdf']]]],
            ['metadata' => ['attachments' => [['name' => 'Коммерческое-предложение-КП-2026-00072-редакция-2.pdf']]]],
        ] as $changes) {
            $message->setRawAttributes($original)->fill($changes)->save();
            $this->assertCount(0, $service->candidates($quote, $manager));
        }
        $message->setRawAttributes($original)->save();
        $privateOwner = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $mailbox->users()->attach($privateOwner);
        $this->assertCount(0, $service->candidates($quote, $manager));
        $this->assertCount(1, $service->candidates($quote, $privateOwner));
    }

    public function test_prepare_draft_does_not_duplicate_a_confirmed_sent_pdf(): void
    {
        [$quote, $manager] = $this->fixture();
        $before = $quote->getRawOriginal();
        try {
            app(CommercialDocumentWorkflow::class)->createMailDraft($quote, $manager);
            $this->fail('A second draft must not be created.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Уже найдено отправленное письмо', $exception->getMessage());
        }
        $this->assertSame($before, $quote->fresh()->getRawOriginal());
        $this->assertDatabaseCount('crm_mail_messages', 1);
        $this->assertDatabaseCount('commercial_document_portal_links', 0);
    }

    public function test_link_rechecks_closed_document_and_message_visibility(): void
    {
        [$quote, $manager, $message, $thread, $mailbox] = $this->fixture();
        $quote->update(['status' => 'cancelled']);
        try {
            app(CommercialDocumentSentMail::class)->link($quote, $message->id, $manager);
            $this->fail('Closed quote must remain unchanged.');
        } catch (RuntimeException) {
            $this->assertNull($quote->fresh()->sent_mail_message_id);
        }
        $quote->update(['status' => 'draft']);
        $message->update(['to' => [['email' => 'changed@example.test']]]);
        try {
            app(CommercialDocumentSentMail::class)->link($quote, $message->id, $manager);
            $this->fail('Stale modal choice must be rechecked.');
        } catch (RuntimeException) {
            $this->assertNull($quote->fresh()->crm_mail_thread_id);
        }
        $client = User::factory()->create(['role' => 'client', 'is_active' => true]);
        $this->expectException(HttpException::class);
        app(CommercialDocumentSentMail::class)->link($quote, $message->id, $client);
    }

    public function test_missing_purchase_price_warns_for_quote_but_still_blocks_invoice(): void
    {
        [$quote] = $this->fixture();
        $category = Category::create(['name' => 'Test', 'slug' => 'missing-purchase-mail-link']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Горелка',
            'slug' => 'synthetic-burner', 'price' => 100]);
        $quote->items()->create(['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'unit_price' => 100]);
        $this->mock(CommercialOfferCopilotService::class)->shouldReceive('pricing')->andReturn(['purchase_price' => null]);
        $service = app(CommercialDocumentReadiness::class);
        $result = $service->assessment($quote->fresh());
        $this->assertContains('нет подтверждённой входной цены: Горелка', $result['warnings']);
        $this->assertNotContains('не удалось проверить закупочную цену и маржу: Горелка', $result['issues']);
        $quote->update(['type' => 'invoice']);
        $this->assertContains('не удалось проверить закупочную цену и маржу: Горелка', $service->issues($quote->fresh()));
    }

    public function test_new_revision_and_invoice_do_not_inherit_the_previous_sent_message(): void
    {
        [$quote, $manager, $message] = $this->fixture();
        app(CommercialDocumentSentMail::class)->link($quote, $message->id, $manager);
        $workflow = app(CommercialDocumentWorkflow::class);
        $revision = $workflow->createRevision($quote->fresh(), $manager);
        $this->assertNull($revision->sent_mail_message_id);
        $this->assertSame('draft', $revision->status);
        $this->assertCount(0, app(CommercialDocumentSentMail::class)->candidates($revision, $manager));
        $invoice = $workflow->convertToInvoice($quote->fresh(), $manager);
        $this->assertNull($invoice->sent_mail_message_id);
    }

    public function test_linked_private_thread_subject_is_not_exposed_to_another_manager(): void
    {
        [$quote, $manager, $message, $thread, $mailbox] = $this->fixture();
        $thread->update(['subject' => 'PRIVATE-SUBJECT-ONLY-FOR-OWNER']);
        $mailbox->users()->attach($manager);
        app(CommercialDocumentSentMail::class)->link($quote, $message->id, $manager);
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->actingAs($other);
        Livewire::test(ViewCommercialDocument::class, ['record' => $quote->id])
            ->assertDontSee('PRIVATE-SUBJECT-ONLY-FOR-OWNER')
            ->assertActionHidden('open_mail_thread');
    }

    public function test_native_link_cannot_be_submitted_without_manager_review(): void
    {
        [$quote, $manager, $message] = $this->fixture();
        $this->actingAs($manager);
        Livewire::test(ViewCommercialDocument::class, ['record' => $quote->id])
            ->callAction('link_sent_mail', data: ['message_id' => $message->id, 'verified' => false])
            ->assertHasActionErrors(['verified' => 'accepted']);
        $this->assertSame('draft', $quote->fresh()->status);
        $this->assertNull($quote->fresh()->sent_mail_message_id);
    }

    public function test_native_filament_action_requires_review_and_links_without_sending(): void
    {
        Mail::fake();
        [$quote, $manager, $message] = $this->fixture();
        $this->actingAs($manager);
        Livewire::test(ViewCommercialDocument::class, ['record' => $quote->id])
            ->assertActionVisible('link_sent_mail')
            ->callAction('link_sent_mail', data: ['message_id' => $message->id, 'verified' => true])
            ->assertHasNoActionErrors()
            ->assertActionHidden('mail')
            ->assertActionHidden('delete');
        $this->assertSame($message->id, $quote->fresh()->sent_mail_message_id);
        Mail::assertNothingSent();
    }
}
