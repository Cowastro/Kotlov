<?php

namespace Tests\Feature;

use App\Filament\Resources\CommercialDocuments\Pages\ViewCommercialDocument;
use App\Models\Category;
use App\Models\CommercialDocument;
use App\Models\CommercialDocumentAccountSave;
use App\Models\CommercialDocumentPortalLink;
use App\Models\Product;
use App\Models\User;
use App\Services\CommercialDocuments\CommercialDocumentPdf;
use App\Services\CommercialDocuments\CommercialDocumentPortal;
use App\Services\CommercialDocuments\PublicCommercialOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use Tests\TestCase;

class CommercialOfferLinkAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        config(['services.telegram.bot_token' => null, 'services.sms_by.enabled' => false]);
    }

    private function fixture(): array
    {
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $category = Category::create(['name' => 'Synthetic', 'slug' => 'synthetic-'.uniqid(), 'is_active' => true]);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Насос DEMO 25/6', 'slug' => 'pump-'.uniqid(), 'sku' => 'SAFE-'.uniqid(), 'price' => 900, 'is_active' => true]);
        $doc = CommercialDocument::create(['type' => 'quote', 'status' => 'sent', 'manager_id' => $manager->id, 'created_by' => $manager->id, 'client_name' => 'SECRET RECIPIENT', 'client_company' => 'SECRET COMPANY', 'client_legal_name' => 'SECRET LEGAL', 'client_email' => 'recipient@example.test', 'client_phone' => '+375291234567', 'client_unp' => '123456789', 'client_address' => 'SECRET ADDRESS', 'delivery_terms' => 'SECRET DELIVERY ADDRESS', 'payment_terms' => 'SECRET BANK DETAILS', 'notes' => 'SECRET NOTES', 'currency' => 'BYN', 'valid_until' => today()->addDays(3)]);
        $doc->items()->create(['product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'unit' => 'шт.', 'quantity' => 2, 'unit_price' => 123.45]);
        $doc->recalculate();
        $portal = app(CommercialDocumentPortal::class);
        $device = $portal->publish($doc, $manager);
        $link = $portal->publish($doc, $manager, CommercialDocumentPortalLink::LINK);

        return [$doc->fresh('items'), $manager, $link, $device, $product];
    }

    private function assertPrivateFieldsAbsent(string $html): void
    {
        foreach (['SECRET RECIPIENT', 'SECRET COMPANY', 'SECRET LEGAL', 'recipient@example.test', '+375291234567', '123456789', 'SECRET ADDRESS', 'SECRET DELIVERY ADDRESS', 'SECRET BANK DETAILS', 'SECRET NOTES'] as $value) {
            $this->assertStringNotContainsString($value, $html);
        }
    }

    public function test_same_link_is_immediately_visible_to_two_clean_sessions_without_otp_or_orders(): void
    {
        [$doc,,$link,$device,$product] = $this->fixture();
        foreach ([1, 2] as $browser) {
            $this->flushSession();
            $response = $this->get(app(CommercialDocumentPortal::class)->url($link))->assertOk()->assertSee($product->name)->assertSee('246,90')->assertSee('Сохранить предложение')->assertDontSee('Открыть предложение')->assertDontSee('Принять предложение');
            $response->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
            $this->assertPrivateFieldsAbsent($response->getContent());
        }
        $this->assertDatabaseCount('commercial_document_portal_sessions', 0);
        $this->assertDatabaseCount('commercial_document_portal_challenges', 0);
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame('sent', $doc->fresh()->status);
        $this->get(route('commercial-portal.show', $device->public_id))->assertForbidden();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_public_projection_and_pdf_omit_recipient_conditions_notes_and_header_data(): void
    {
        [$doc,,$link] = $this->fixture();
        $service = app(PublicCommercialOffer::class);
        $this->assertPrivateFieldsAbsent(json_encode($service->data($doc)));
        $this->assertPrivateFieldsAbsent($service->pdfHtml($doc));
        $this->assertStringContainsString('https://kotlov.by/', $service->pdfHtml($doc));
        $this->get(route('commercial-portal.pdf', $link->public_id))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename=offer.pdf')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    public function test_shared_access_does_not_authorize_mutations_or_crm_documents_even_after_own_save(): void
    {
        [$doc,,$link,$device] = $this->fixture();
        $user = User::factory()->create(['email' => 'recipient@example.test', 'role' => 'client']);
        $this->actingAs($user)->post(route('commercial-portal.save-account', $link->public_id))->assertRedirect();
        foreach (['accept', 'revision', 'reject'] as $action) {
            $this->post(route('commercial-portal.'.$action, $link->public_id), ['confirmation' => 1, 'note' => 'test', 'reason' => 'other'])->assertForbidden();
        }
        $this->get(route('admin.commercial-documents.online-preview', $doc))->assertForbidden();
        $this->get(route('admin.commercial-documents.pdf', $doc))->assertForbidden();
        $this->get(route('commercial-portal.pdf', $device->public_id))->assertForbidden();
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame('sent', $doc->fresh()->status);
    }

    public function test_forwarded_link_cannot_be_claimed_by_other_verified_or_unverified_recipient(): void
    {
        [,, $link] = $this->fixture();
        $other = User::factory()->create(['email' => 'other@example.test']);
        $this->actingAs($other)->from(route('commercial-portal.show', $link->public_id))->post(route('commercial-portal.save-account', $link->public_id))->assertSessionHasErrors('account_save');
        $owner = User::factory()->create(['email' => 'recipient@example.test', 'email_verified_at' => null]);
        $this->actingAs($owner)->post(route('commercial-portal.save-account', $link->public_id))->assertRedirect(route('verification.notice'));
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
    }

    public function test_owner_save_uses_existing_login_return_and_is_idempotent(): void
    {
        [$doc,,$link] = $this->fixture();
        $owner = User::factory()->create(['email' => 'recipient@example.test', 'password' => 'password123']);
        $url = route('commercial-portal.show', $link->public_id);
        $this->post(route('commercial-portal.save-account', $link->public_id))->assertRedirect(route('login'));
        $this->post(route('login.submit'), ['email' => $owner->email, 'password' => 'password123'])->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('КП сохранено');
        $this->post(route('commercial-portal.save-account', $link->public_id))->assertRedirect($url);
        $this->assertDatabaseCount('commercial_document_account_saves', 1);
        $this->assertSame($doc->id, CommercialDocumentAccountSave::sole()->commercial_document_id);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_expired_revoked_and_cancelled_shared_links_never_serve_html_pdf_or_claim(): void
    {
        [$doc,,$link] = $this->fixture();
        foreach (['expired', 'revoked', 'cancelled'] as $state) {
            $link->update(['expires_at' => now()->addDay(), 'revoked_at' => null]);
            $doc->update(['status' => 'sent']);
            if ($state === 'expired') {
                $link->update(['expires_at' => now()->subMinute()]);
            }
            if ($state === 'revoked') {
                app(CommercialDocumentPortal::class)->revoke($link);
            }
            if ($state === 'cancelled') {
                $doc->update(['status' => 'cancelled']);
            }
            $this->get(route('commercial-portal.show', $link->public_id))->assertStatus(410);
            $this->get(route('commercial-portal.pdf', $link->public_id))->assertStatus(410);
            $this->post(route('commercial-portal.save-account', $link->public_id))->assertStatus(410);
        }
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
    }

    public function test_publication_is_separate_idempotent_and_does_not_change_old_protected_link(): void
    {
        [$doc,$manager,$link,$device] = $this->fixture();
        $portal = app(CommercialDocumentPortal::class);
        $before = $device->fresh()->getAttributes();
        $this->assertSame($device->id, $portal->publish($doc, $manager)->id);
        $this->assertSame($link->id, $portal->publish($doc, $manager, CommercialDocumentPortalLink::LINK)->id);
        $this->assertEquals($before, $device->fresh()->getAttributes());
        $this->assertDatabaseCount('commercial_document_portal_links', 2);
        $this->get($portal->url($device))->assertOk()->assertSee('Открыть предложение');
        $this->post(route('commercial-portal.activate', $device->token_encrypted))->assertRedirect();
        $this->flushSession();
        $this->post(route('commercial-portal.activate', $device->token_encrypted))->assertRedirect();
        $this->assertDatabaseCount('commercial_document_portal_challenges', 1);
        $portal->revoke($link);
        $this->assertTrue($device->fresh()->isUsable());
    }

    public function test_only_active_manager_can_explicitly_publish_shared_mode(): void
    {
        [$doc] = $this->fixture();
        foreach ([null, User::factory()->create(['role' => 'client']), User::factory()->create(['role' => 'manager', 'is_active' => false])] as $actor) {
            try {
                app(CommercialDocumentPortal::class)->publish($doc, $actor, CommercialDocumentPortalLink::LINK);
                $this->fail('An explicit active manager is required.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('активный менеджер', $e->getMessage());
            }
        }
        $this->assertDatabaseCount('commercial_document_portal_links', 2);
    }

    public function test_crm_pdf_still_receives_original_document_and_old_protected_qr_link(): void
    {
        [$doc,,$link,$device] = $this->fixture();
        $seen = null;
        View::composer('pdf.commercial-document', function ($view) use (&$seen) {
            $seen = $view->getData();
        });
        app(CommercialDocumentPdf::class)->render($doc);
        $this->assertSame('SECRET RECIPIENT', $seen['document']->client_name);
        $this->assertSame('recipient@example.test', $seen['document']->client_email);
        $this->assertSame(app(CommercialDocumentPortal::class)->url($device), $seen['portalUrl']);
        $this->assertNotSame(app(CommercialDocumentPortal::class)->url($link), $seen['portalUrl']);
    }

    public function test_known_recipient_data_embedded_in_a_position_is_redacted_in_both_public_outputs(): void
    {
        [$doc,,$link] = $this->fixture();
        $doc->items()->first()->update(['name' => 'Насос SECRET RECIPIENT recipient@example.test +375291234567']);
        $doc->unsetRelation('items');
        $service = app(PublicCommercialOffer::class);
        $this->assertPrivateFieldsAbsent($service->pdfHtml($doc));
        $html = $this->get(route('commercial-portal.show', $link->public_id))->assertOk()->getContent();
        $this->assertPrivateFieldsAbsent($html);
        $this->assertStringContainsString('[скрыто]', $html);
    }

    public function test_native_manager_action_creates_link_only_for_selected_document_and_preview_is_safe(): void
    {
        [$doc,$manager,$link] = $this->fixture();
        app(CommercialDocumentPortal::class)->revoke($link);
        $this->actingAs($manager);
        Livewire::test(ViewCommercialDocument::class, ['record' => $doc->id])->callAction('publish_online', data: ['access_mode' => CommercialDocumentPortalLink::LINK])->assertHasNoActionErrors();
        $new = $doc->portalLinks()->where('access_mode', 'link')->whereNull('revoked_at')->sole();
        $this->get(route('admin.commercial-documents.online-preview', $doc))->assertOk()->assertSee('У кого есть ссылка')->assertDontSee(route('commercial-portal.save-account', $new->public_id));
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertDatabaseCount('orders',0);
    }
}
