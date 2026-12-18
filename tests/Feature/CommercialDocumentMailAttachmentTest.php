<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\CrmMailThreadResource;
use App\Filament\Resources\CrmMailThreads\Pages\ViewCrmMailThread;
use App\Models\CommercialDocument;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\User;
use App\Services\CommercialDocuments\CommercialDocumentWorkflow;
use App\Services\CrmMail\CrmMailSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class CommercialDocumentMailAttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_frameworks_belong_to_one_client_and_drafts_are_not_attachable(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        $client = \App\Models\CrmCounterparty::create(['name' => 'Клиент', 'unp' => '600421503']);
        $invoice = $client->commercialDocuments()->create(['type' => 'invoice', 'client_unp' => $client->unp]);
        $other = \App\Models\CrmCounterparty::create(['name' => 'Другой']);
        $second = $other->commercialDocuments()->create(['type' => 'invoice']);
        $page = Livewire::test(\App\Filament\Resources\CrmCounterparties\Pages\ViewCrmCounterparty::class, ['record' => $client->id]);
        foreach (['ДГ-1', 'ДГ-2'] as $name) {
            $page->callAction('addFramework', [
                'number' => $name, 'contract_date' => '2026-12-15',
                'pdf' => \Illuminate\Http\UploadedFile::fake()->create('contract.pdf', 5, 'application/pdf'),
            ])->assertHasNoActionErrors()->assertSee($name);
        }
        $this->assertSame(2, $invoice->availableContracts()->count());
        $this->assertSame(0, $second->availableContracts()->count());
        $this->assertSame(0, $invoice->contracts()->count());
        $first = $client->frameworkContracts()->firstOrFail();
        Storage::disk('local')->assertExists($first->generated_pdf_path);
        $first->update(['status' => 'draft']);
        $this->assertSame(1, $invoice->availableContracts()->whereIn('status', ['generated', 'sent', 'signed'])->count());
        $invoice->client_unp = '123456789';
        $this->assertSame(0, $invoice->availableContracts()->count());
    }

    public function test_invoice_can_include_its_own_contract_and_remove_it_on_refresh(): void
    {
        Storage::fake('local');

        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        CrmMailbox::query()->create([
            'name' => 'KOTLOV',
            'email' => 'documents@kotlov.by',
            'username' => 'documents@kotlov.by',
            'password' => 'secret',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_folder' => 'INBOX',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'is_enabled' => true,
        ]);

        $document = CommercialDocument::query()->create([
            'type' => 'invoice',
            'client_name' => 'Анна',
            'client_email' => 'anna@example.com',
        ]);
        $document->items()->create([
            'name' => 'Насос',
            'quantity' => 1,
            'unit_price' => 350,
            'vat_rate' => 20,
        ]);

        $this->actingAs($manager);
        $contract = $document->contracts()->create([
            'seller_snapshot' => [], 'buyer_snapshot' => [], 'terms_snapshot' => [],
            'generated_pdf_path' => 'contracts/sample.pdf',
        ]);
        Storage::disk('local')->put($contract->generated_pdf_path, '%PDF-test');
        Livewire::test(\App\Filament\Resources\CommercialDocuments\Pages\ViewCommercialDocument::class, ['record' => $document->id])
            ->mountAction('mail')->assertActionDataSet(['mail_files' => ['invoice']]);
        $workflow = app(CommercialDocumentWorkflow::class);
        $thread = $workflow->createMailDraft($document, $manager, $contract->id);
        $data = CrmMailThreadResource::draftData($thread);
        $this->assertCount(2, $data['attachments']);
        $this->assertContains('Договор-'.$contract->number.'.pdf', $data['attachment_file_names']);
        $this->assertSame('%PDF-test', Storage::disk('local')->get($data['attachments'][1]));
        $updated = $workflow->createMailDraft($document->fresh(), $manager);
        $this->assertSame($thread->id, $updated->id);
        $this->assertCount(1, CrmMailThreadResource::draftData($updated->fresh())['attachments']);
        $spec = $document->specifications()->create([
            'commercial_contract_id' => $contract->id, 'issued_at' => today(), 'number' => 3,
            'snapshot' => ['contract' => $contract->number, 'date' => '15.12.2026', 'invoice' => $document->number,
                'seller' => 'Компания', 'buyer' => 'Анна', 'sellerSign' => '', 'buyerSign' => '', 'rows' => [],
                'total' => '350', 'net' => '300', 'vat' => '50'],
        ]);
        $selection = ['invoice', 'contract-'.$contract->id, 'spec-'.$spec->id];
        $all = $workflow->prepareSelectedFiles($document->fresh(), $manager, $selection);
        $this->assertCount(3, CrmMailThreadResource::draftData($all->fresh())['attachments']);
        Livewire::test(\App\Filament\Resources\CommercialDocuments\Pages\ViewCommercialDocument::class, ['record' => $document->id])
            ->mountAction('mail')->assertActionDataSet(['mail_files' => $selection]);
        $only = $workflow->prepareSelectedFiles($document->fresh(), $manager, ['spec-'.$spec->id]);
        $draft = $only->messages()->where('direction', 'draft')->sole();
        $this->assertSame([$spec->pdfName()], array_column($draft->metadata['attachments'], 'name'));
        $this->assertSame(0, app(CrmMailSender::class)->markCommercialDocumentsSent($only, $draft->metadata));
        $this->assertSame('draft', $document->fresh()->status);
        $contract->update(['status' => 'cancelled']);
        $this->expectException(\RuntimeException::class);
        $workflow->createMailDraft($document->fresh(), $manager, $contract->id);
    }

    public function test_send_button_preserves_generated_pdf_attachment(): void
    {
        Storage::fake('local');

        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        CrmMailbox::query()->create([
            'name' => 'KOTLOV',
            'email' => 'documents@kotlov.by',
            'username' => 'documents@kotlov.by',
            'password' => 'secret',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_folder' => 'INBOX',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'is_enabled' => true,
        ]);

        $document = CommercialDocument::query()->create([
            'type' => 'quote',
            'client_name' => 'Анна',
            'client_email' => 'anna@example.com',
        ]);
        $document->items()->create([
            'name' => 'Насос',
            'quantity' => 1,
            'unit_price' => 350,
            'vat_rate' => 20,
        ]);

        $thread = app(CommercialDocumentWorkflow::class)->createMailDraft($document, $manager);
        $formData = CrmMailThreadResource::draftData($thread);
        $attachmentPath = $formData['attachments'][0];
        $attachmentName = $formData['attachment_file_names'][$attachmentPath];

        $observedAttachment = null;
        $sender = Mockery::mock(CrmMailSender::class);
        $sender->shouldReceive('sendDraft')
            ->once()
            ->andReturnUsing(function (CrmMailThread $updatedThread, User $user) use ($manager, &$observedAttachment): CrmMailMessage {
                $draft = $updatedThread->messages()->where('direction', 'draft')->firstOrFail();
                $observedAttachment = [
                    'user_matches' => $user->is($manager),
                    'count' => $draft->attachments_count,
                    'metadata' => $draft->metadata['attachments'] ?? [],
                ];

                return $draft;
            });
        $this->app->instance(CrmMailSender::class, $sender);

        Livewire::actingAs($manager)
            ->test(ViewCrmMailThread::class, ['record' => $thread->getRouteKey()])
            ->assertActionExists('send_draft')
            ->assertActionVisible('send_draft')
            ->assertActionEnabled('send_draft')
            ->mountAction('send_draft')
            ->assertSchemaStateSet([
                'attachments' => [$attachmentPath],
                'attachment_file_names' => [$attachmentPath => $attachmentName],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertTrue($observedAttachment['user_matches']);
        $this->assertSame(1, $observedAttachment['count']);
        $this->assertSame($attachmentPath, $observedAttachment['metadata'][0]['path']);
        $this->assertSame($attachmentName, $observedAttachment['metadata'][0]['name']);
        Storage::disk('local')->assertExists($attachmentPath);
    }

    public function test_mail_sender_builds_a_real_mime_pdf_attachment_from_draft_metadata(): void
    {
        Storage::fake('local');
        $path = 'crm-mail-attachments/commercial-documents/1/offer.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 test');

        $message = new CrmMailMessage([
            'metadata' => ['attachments' => [[
                'path' => $path,
                'name' => 'Коммерческое предложение.pdf',
            ]]],
        ]);
        $email = new Email;

        $method = new \ReflectionMethod(CrmMailSender::class, 'attachFiles');
        $method->invoke(app(CrmMailSender::class), $email, $message);

        $this->assertCount(1, $email->getAttachments());
        $this->assertSame(
            'Коммерческое предложение.pdf',
            $email->getAttachments()[0]->getPreparedHeaders()->getHeaderParameter('Content-Disposition', 'filename'),
        );
    }

    public function test_branded_email_uses_the_site_identity_and_embeds_the_real_logo(): void
    {
        $manager = User::factory()->create([
            'name' => 'Денис Готто',
            'role' => 'manager',
            'is_active' => true,
        ]);
        $sender = app(CrmMailSender::class);
        $html = $sender->brandedHtml('Здравствуйте!', $manager);

        $this->assertStringContainsString('src="cid:kotlov-logo"', $html);
        $this->assertStringContainsString('#DC4646', $html);
        $this->assertStringNotContainsString('#f28c00', $html);

        $email = (new Email)
            ->from('info@kotlov.by')
            ->to('client@example.com')
            ->subject('Коммерческое предложение')
            ->html($html);
        $method = new \ReflectionMethod(CrmMailSender::class, 'embedBrandAssets');
        $method->invoke($sender, $email);
        $rawMessage = $email->toString();

        $this->assertStringContainsString('Content-Type: image/png; name=kotlov-logo', $rawMessage);
        $this->assertStringContainsString('src=3D"cid:', $rawMessage);
        $this->assertStringContainsString('Content-Disposition: inline', $rawMessage);
    }
}
