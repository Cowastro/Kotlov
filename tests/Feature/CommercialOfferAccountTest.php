<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CommercialDocument;
use App\Models\CommercialDocumentAccountSave;
use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use App\Models\Product;
use App\Models\User;
use App\Services\CommercialDocuments\CommercialDocumentPortal;
use App\Services\CommercialDocuments\CommercialOfferAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class CommercialOfferAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        config(['services.sms_by.enabled' => false, 'services.telegram.bot_token' => null]);
    }

    private function offer(): array
    {
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $box = CrmMailbox::firstOrCreate(['email' => 'shared@example.test'], ['name' => 'Synthetic shared', 'username' => 'fixture', 'is_enabled' => true]);
        $thread = CrmMailThread::create(['mailbox_id' => $box->id, 'thread_key' => uniqid('save1555'), 'subject' => 'Synthetic 1555', 'participant_email' => 'buyer@example.test', 'status' => 'in_progress', 'assigned_user_id' => $manager->id]);
        $category = Category::create(['name' => 'Synthetic products', 'slug' => 'demo-products-'.uniqid(), 'is_active' => true]);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Насос DEMO-1555', 'slug' => 'demo-pump-'.uniqid(), 'sku' => 'DEMO-1555-'.uniqid(), 'price' => 999, 'currency' => 'BYN', 'short_description' => 'Каталожный товар', 'is_active' => true, 'is_archived' => false]);
        $document = CommercialDocument::create(['type' => 'quote', 'status' => 'sent', 'manager_id' => $manager->id, 'created_by' => $manager->id, 'crm_mail_thread_id' => $thread->id,
            'client_name' => 'Synthetic buyer', 'client_email' => 'buyer@example.test', 'client_phone' => '+375290000000', 'currency' => 'BYN', 'payment_terms' => 'Предоплата', 'delivery_terms' => 'Самовывоз', 'valid_until' => today()->addDays(5)]);
        $document->items()->create(['product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'unit' => 'шт.', 'quantity' => 2, 'unit_price' => 123.45]);
        $document->recalculate();
        $link = app(CommercialDocumentPortal::class)->publish($document, $manager);

        return [$document->fresh('items'), $link, $product, $thread];
    }

    private function activate($link): void
    {
        $this->post(route('commercial-portal.activate', $link->token_encrypted))->assertRedirect(route('commercial-portal.show', $link->public_id));
    }

    private function buyer(bool $verified = true): User
    {
        $user = User::factory()->create(['email' => 'buyer@example.test', 'role' => 'client', 'password' => 'password123']);
        if (! $verified) {
            $user->forceFill(['email_verified_at' => null])->save();
        }

        return $user;
    }

    public function test_guest_sees_offer_catalog_and_save_button_without_registration_or_documents_created(): void
    {
        [$doc,$link,$product] = $this->offer();
        $this->activate($link);
        $this->get(route('commercial-portal.show', $link->public_id))->assertOk()->assertSeeInOrder(['Итого', 'Сохранить предложение', 'Открыть PDF'])->assertSee($product->name)->assertSee('246,90')->assertSee($product->url)->assertSee('Создайте кабинет, чтобы сохранить предложение в разделе «Мои КП»')->assertSee('Для компаний: стать B2B-партнёром')->assertSee(route('partners').'#company-connect');
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_long_offer_has_one_summary_target_and_one_save_form_for_mobile_jump(): void
    {
        [$doc, $link] = $this->offer();
        for ($i = 2; $i <= 23; $i++) {
            $doc->items()->create(['name' => 'Synthetic item '.$i, 'sku' => 'DEMO-LONG-'.$i, 'quantity' => 1, 'unit' => 'шт.', 'unit_price' => 10]);
        }
        $doc->recalculate();
        $this->activate($link);
        $response = $this->get(route('commercial-portal.show', $link->public_id))->assertOk()->assertSeeInOrder(['К итогу и сохранению', 'Synthetic item 23', 'Сохранить предложение']);
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//*[@id="offer-summary"]')->length);
        $this->assertSame(1, $xpath->query('//a[@href="#offer-summary"]')->length);
        $this->assertSame(1, $xpath->query('//form[contains(@action,"/save-account")]')->length);
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_existing_verified_recipient_saves_exact_document_twice_without_copies_or_order(): void
    {
        [$doc,$link,,$thread] = $this->offer();
        $user = $this->buyer();
        $this->activate($link);
        $before = $doc->fresh()->getAttributes();
        foreach ([1, 2] as $n) {
            $this->actingAs($user)->post(route('commercial-portal.save-account', $link->public_id))->assertRedirect(route('commercial-portal.show', $link->public_id));
        }
        $save = CommercialDocumentAccountSave::sole();
        $this->assertSame($doc->id, $save->commercial_document_id);
        $this->assertEquals($before, $doc->fresh()->getAttributes());
        $this->assertSame($thread->id, $save->document->crm_mail_thread_id);
        $this->assertDatabaseCount('commercial_document_account_saves', 1);
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertDatabaseCount('orders', 0);
        $this->get(route('account.offers.index'))->assertOk()->assertSee($doc->number)->assertSee('246,90')->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->get(route('account.offers.open', $save->id))->assertRedirect(route('commercial-portal.show', $link->public_id));
        $this->get(route('commercial-portal.show', $link->public_id))->assertSee('Сохранено · Мои КП');
    }

    public function test_forwarded_link_on_first_device_cannot_claim_for_other_verified_email_even_staff(): void
    {
        [, $link] = $this->offer();
        $this->activate($link);
        $other = User::factory()->create(['role' => 'admin', 'email' => 'other@example.test']);
        $this->actingAs($other)->from(route('commercial-portal.show', $link->public_id))->post(route('commercial-portal.save-account', $link->public_id))->assertSessionHasErrors('account_save');
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
    }

    public function test_verified_email_alone_does_not_bypass_portal_device_protection(): void
    {
        [, $link] = $this->offer();
        $user = $this->buyer();
        $this->actingAs($user)->post(route('commercial-portal.save-account', $link->public_id))->assertForbidden();
        $this->get(route('commercial-portal.show', $link->public_id))->assertForbidden();
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
    }

    public function test_guest_save_login_returns_to_same_offer_and_finishes_only_requested_save(): void
    {
        [$doc,$link] = $this->offer();
        $user = $this->buyer();
        $this->activate($link);
        $this->post(route('commercial-portal.save-account', $link->public_id))->assertRedirect(route('login'));
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
        $this->post(route('login.submit'), ['email' => $user->email, 'password' => 'password123'])->assertRedirect(route('commercial-portal.show', $link->public_id));
        $this->get(route('commercial-portal.show', $link->public_id))->assertOk()->assertSee('КП сохранено')->assertSee($doc->number);
        $this->get(route('commercial-portal.show', $link->public_id))->assertOk();
        $this->assertDatabaseCount('commercial_document_account_saves', 1);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_new_registration_email_verification_returns_to_offer_and_saves_same_document(): void
    {
        [$doc,$link] = $this->offer();
        $this->activate($link);
        $this->post(route('commercial-portal.save-account', $link->public_id))->assertRedirect(route('login'));
        $this->post(route('register'), ['account_type' => 'retail', 'name' => 'New synthetic user', 'phone' => '+375290000000', 'email' => 'buyer@example.test', 'password' => 'password123', 'password_confirmation' => 'password123', 'privacy_accepted' => 1])->assertRedirect(route('verification.notice'));
        $user = User::where('email', 'buyer@example.test')->sole();
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->get($url)->assertRedirect(route('commercial-portal.show', $link->public_id));
        $this->get(route('commercial-portal.show', $link->public_id))->assertOk()->assertSee('КП сохранено');
        $this->assertSame($doc->id, CommercialDocumentAccountSave::sole()->commercial_document_id);
        $this->assertDatabaseCount('b2b_clients', 0);
        $this->assertSame('sent', $doc->fresh()->status);
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_unverified_recipient_cannot_claim_until_email_is_confirmed(): void
    {
        [, $link] = $this->offer();
        $user = $this->buyer(false);
        $this->activate($link);
        $this->actingAs($user)->post(route('commercial-portal.save-account', $link->public_id))->assertRedirect(route('verification.notice'));
        $this->get(route('commercial-portal.show', $link->public_id))->assertOk();
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
    }

    public function test_expired_pending_intent_and_unrequested_get_never_save(): void
    {
        [, $link] = $this->offer();
        $user = $this->buyer();
        $this->activate($link);
        $this->actingAs($user);
        $this->get(route('commercial-portal.show', $link->public_id))->assertOk();
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
        $this->withSession([CommercialOfferAccount::PENDING_KEY => ['link_id' => $link->id, 'issued_at' => now()->subMinutes(31)->timestamp]])
            ->get(route('commercial-portal.show', $link->public_id))->assertOk()->assertSee('время входа истекло');
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
    }

    public function test_revoked_link_prevents_claim_and_saved_open_and_hides_price(): void
    {
        [$doc,$link] = $this->offer();
        $user = $this->buyer();
        $this->activate($link);
        $this->actingAs($user)->post(route('commercial-portal.save-account', $link->public_id));
        $save = CommercialDocumentAccountSave::sole();
        app(CommercialDocumentPortal::class)->revoke($link);
        $this->post(route('commercial-portal.save-account', $link->public_id))->assertStatus(410);
        $this->get(route('account.offers.open', $save->id))->assertStatus(410);
        $this->get(route('account.offers.index'))->assertOk()->assertSee('Ссылка недоступна')->assertDontSee('246,90');
        $this->assertDatabaseCount('commercial_document_account_saves', 1);
    }

    public function test_other_account_cannot_list_or_open_saved_offer_and_new_device_still_requires_email_code(): void
    {
        [$doc,$link] = $this->offer();
        $user = $this->buyer();
        $this->activate($link);
        $this->actingAs($user)->post(route('commercial-portal.save-account', $link->public_id));
        $save = CommercialDocumentAccountSave::sole();
        $other = User::factory()->create(['email' => 'other@example.test']);
        $this->actingAs($other)->get(route('account.offers.index'))->assertOk()->assertDontSee($doc->number);
        $this->get(route('account.offers.open', $save->id))->assertNotFound();
        $this->flushSession();
        $this->actingAs($user)->get(route('account.offers.open', $save->id))->assertRedirect(app(CommercialDocumentPortal::class)->url($link));
        $this->post(route('commercial-portal.activate', $link->token_encrypted))->assertRedirect();
        $this->assertDatabaseCount('commercial_document_portal_sessions', 1);
        $this->assertDatabaseCount('commercial_document_portal_challenges', 1);
        $this->assertDatabaseCount('commercial_document_account_saves', 1);
    }

    public function test_recipient_change_removes_account_access_without_exposing_document(): void
    {
        [$doc,$link] = $this->offer();
        $user = $this->buyer();
        $this->activate($link);
        $this->actingAs($user)->post(route('commercial-portal.save-account', $link->public_id));
        $save = CommercialDocumentAccountSave::sole();
        $doc->update(['client_email' => 'new-recipient@example.test']);
        $this->get(route('account.offers.index'))->assertOk()->assertDontSee($doc->number);
        $this->get(route('account.offers.open', $save->id))->assertNotFound();
    }

    public function test_expired_link_cannot_be_saved_even_on_previously_authorized_device(): void
    {
        [, $link] = $this->offer();
        $user = $this->buyer();
        $this->activate($link);
        $link->update(['expires_at' => now()->subMinute()]);
        $this->actingAs($user)->from(route('commercial-portal.show', $link->public_id))
            ->post(route('commercial-portal.save-account', $link->public_id))->assertSessionHasErrors('account_save');
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_pending_save_does_not_bind_another_request_for_same_recipient(): void
    {
        [, $first] = $this->offer();
        [, $second] = $this->offer();
        $user = $this->buyer();
        $this->activate($first);
        $this->activate($second);
        $this->post(route('commercial-portal.save-account', $first->public_id))->assertRedirect(route('login'));
        $this->actingAs($user)->get(route('commercial-portal.show', $second->public_id))->assertOk();
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
        $this->get(route('commercial-portal.show', $first->public_id))->assertOk();
        $this->assertSame($first->commercial_document_id, CommercialDocumentAccountSave::sole()->commercial_document_id);
    }
}
