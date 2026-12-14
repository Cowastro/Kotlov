<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CrmCounterparty;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierMailProfile;
use App\Models\SupplierProduct;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AssistantSelectedPreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private CrmMailbox $box;

    private string $since;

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
        $this->box = CrmMailbox::create(['name' => 'Shared fixture', 'email' => 'preview@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        $this->since = now()->subHour()->toIso8601String();
        config(['office_assistant.enabled' => false, 'office_assistant.mailbox_ids' => [$this->box->id],
            'office_assistant.intake_review' => false, 'mail_intent.enabled' => false, 'mail_intent.automatic_price_updates' => false,
            'services.serper.key' => 'must-never-be-used']);
    }

    private function incoming(string $body = "Просим рассчитать:\nPUMP-50;2", array $fields = [], array $messageFields = []): CrmMailMessage
    {
        $t = CrmMailThread::create($fields + ['mailbox_id' => $this->box->id, 'thread_key' => uniqid('preview', true), 'participant_email' => 'client@example.test', 'subject' => 'Synthetic request', 'status' => 'new']);

        return CrmMailMessage::create($messageFields + ['thread_id' => $t->id, 'mailbox_id' => $this->box->id, 'direction' => 'incoming', 'from_email' => 'client@example.test', 'received_at' => now(), 'text_body' => $body]);
    }

    private function product(bool $offer): void
    {
        $c = Category::create(['name' => 'Fixture pumps', 'slug' => 'fixture-pumps']);
        $p = Product::create(['name' => 'Насос PUMP-50 DN50', 'sku' => 'PUMP-50', 'slug' => 'fixture-pump', 'category_id' => $c->id,
            'is_active' => true, 'is_archived' => false, 'unit' => 'шт.', 'currency' => 'BYN', 'price' => 130]);
        if ($offer) {
            $s = Supplier::create(['name' => 'Approved fixture', 'code' => 'fixture', 'is_active' => true]);
            SupplierProduct::create(['supplier_id' => $s->id, 'product_id' => $p->id, 'product_sku' => $p->sku, 'supplier_article' => 'PUMP-50', 'supplier_name' => $p->name,
                'match_status' => 'matched', 'match_confidence' => 'manual_admin', 'price_byn' => 77, 'stock_quantity' => 8, 'in_stock' => true, 'stock_status' => 'in_stock', 'last_stock_synced_at' => now()]);
        }
    }

    private function preview(array $ids, ?string $since = null): array
    {
        $before = $this->snapshot();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $exit = Artisan::call('crm:assistant-pilot', [
            '--preview' => true, '--thread' => $ids, '--since' => $since ?? $this->since, '--actor' => $this->actor->id,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $writes);
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Notification::assertNothingSent();

        return $result;
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['crm_mail_threads', 'crm_mail_messages', 'crm_mail_assessments', 'office_assistant_cases', 'office_assistant_drafts', 'office_assistant_events',
            'office_assistant_pilots', 'office_assistant_pilot_entries', 'office_assistant_controls', 'products', 'supplier_products', 'orders', 'order_items', 'onec_items', 'onec_agent_tasks'] as $table) {
            $result[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }

        return $result;
    }

    public function test_explicit_one_request_outputs_full_useful_draft_without_a_case_or_assignment(): void
    {
        $this->product(true);
        $m = $this->incoming();
        $result = $this->preview([$m->thread_id]);
        $row = $result['items'][0];
        $this->assertTrue($result['read_only']);
        $this->assertFalse($result['assignment']);
        $this->assertSame('preview', $row['state']);
        $this->assertSame('customer_mail', $row['draft']['kind']);
        $this->assertStringContainsString('PUMP-50', $row['draft']['body']);
        $this->assertStringContainsString('2 шт.', $row['draft']['body']);
        $this->assertStringContainsString('130,00 BYN', $row['draft']['body']);
        $this->assertStringNotContainsString('77', $row['draft']['body']);
        $this->assertSame('Approved fixture', $row['review']['recommended']['supplier']);
        $this->assertFalse($row['review']['onec']['absence_proven']);
        $again = $this->preview([$m->thread_id]);
        $this->assertSame($row['input_hash'], $again['items'][0]['input_hash']);
        $this->assertNull($m->thread->fresh()->assigned_user_id);
        $this->assertDatabaseCount('office_assistant_cases', 0);
        $this->assertDatabaseCount('office_assistant_drafts', 0);
    }

    public function test_no_supplier_outputs_complete_rfq_with_empty_recipient_and_no_search_even_with_key(): void
    {
        $this->product(false);
        $m = $this->incoming();
        $row = $this->preview([$m->thread_id])['items'][0];
        $this->assertSame('supplier_request', $row['draft']['kind']);
        $this->assertNull($row['draft']['recipient']);
        $this->assertStringContainsString('PUMP-50', $row['draft']['body']);
        $this->assertStringContainsString('срок поставки', $row['draft']['body']);
        $this->assertSame('disabled_for_preview', $row['review']['external']['status']);
    }

    public function test_unreadable_nameplate_outputs_precise_clarification_not_an_empty_report(): void
    {
        $m = $this->incoming('Нужен насос 1 шт., шильдик не читается.', [], [
            'metadata' => ['attachments' => [['name' => 'pump.jpg', 'path' => 'crm-mail-attachments/missing.jpg']]],
        ]);
        $row = $this->preview([$m->thread_id])['items'][0];
        $this->assertStringContainsString('читаемое фото шильдика', $row['draft']['body']);
        $this->assertStringContainsString('Наличие не подтверждено', $row['draft']['body']);
        $this->assertSame('customer_mail', $row['draft']['kind']);
    }

    public function test_five_explicit_cards_skip_employee_closed_answered_old_and_marketing_without_scanning_sixth(): void
    {
        $active = $this->incoming(fields: ['assigned_user_id' => $this->actor->id]);
        $closed = $this->incoming(fields: ['status' => 'closed']);
        $answered = $this->incoming();
        CrmMailMessage::create(['thread_id' => $answered->thread_id, 'mailbox_id' => $this->box->id, 'direction' => 'outgoing',
            'from_email' => $this->box->email, 'to' => [['email' => 'client@example.test']], 'text_body' => 'Ответ', 'message_id' => 'reply@example.test', 'sent_at' => now()->addSecond()]);
        $old = $this->incoming(messageFields: ['received_at' => now()->subDays(3)]);
        $ad = $this->incoming('Предлагаем котлы по акции. Отписаться от рассылки.');
        $sixth = $this->incoming();
        $result = $this->preview([$active->thread_id, $closed->thread_id, $answered->thread_id, $old->thread_id, $ad->thread_id]);
        $this->assertCount(5, $result['items']);
        $this->assertSame(['skipped'], array_values(array_unique(array_column($result['items'], 'state'))));
        $this->assertStringContainsString('сотрудник', $result['items'][0]['reason']);
        $this->assertStringContainsString('закрыта', $result['items'][1]['reason']);
        $this->assertStringContainsString('ответил', $result['items'][2]['reason']);
        $this->assertStringContainsString('свежего', $result['items'][3]['reason']);
        $this->assertSame('Рекламная рассылка', $result['items'][4]['reason']);
        $this->assertNotContains($sixth->thread_id, array_column($result['items'], 'thread_id'));
    }

    public function test_no_visible_onec_match_never_means_order_absent(): void
    {
        $buyer = CrmCounterparty::create(['name' => 'Fixture buyer', 'type' => 'organization', 'unp' => '123456789']);
        $this->product(true);
        $m = $this->incoming(fields: ['crm_counterparty_id' => $buyer->id]);
        $row = $this->preview([$m->thread_id])['items'][0];
        $this->assertFalse($row['review']['onec']['complete']);
        $this->assertFalse($row['review']['onec']['absence_proven']);
        $this->assertStringContainsString('не означает', $row['review']['onec']['note']);
        $this->assertNotNull($row['draft']);
    }

    public function test_controls_limits_and_actor_are_required_before_bodies_are_read(): void
    {
        $m = $this->incoming();
        $base = ['--preview' => true, '--thread' => [$m->thread_id], '--since' => $this->since, '--actor' => $this->actor->id];
        $this->assertSame(1, Artisan::call('crm:assistant-pilot', array_replace($base, ['--thread' => range(1, 6)])));
        $this->assertSame(1, Artisan::call('crm:assistant-pilot', array_replace($base, ['--thread' => [$m->thread_id, $m->thread_id]])));
        $this->assertSame(1, Artisan::call('crm:assistant-pilot', array_replace($base, ['--since' => now()->subDays(2)->toIso8601String()])));
        $this->assertSame(1, Artisan::call('crm:assistant-pilot', array_replace($base, ['--since' => '2026-12-09 12:00:00'])));
        $this->assertSame(1, Artisan::call('crm:assistant-pilot', array_replace($base, ['--actor' => User::where('service_key', AssistantOwnership::SERVICE_KEY)->value('id')])));
        $this->assertSame(1, Artisan::call('crm:assistant-pilot', array_replace($base, ['--prepare' => true])));
        $this->assertSame(1, Artisan::call('crm:assistant-pilot', ['--thread' => [$m->thread_id]]));
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
        $this->assertSame(1, Artisan::call('crm:assistant-pilot', $base));
        $this->assertDatabaseCount('office_assistant_drafts', 0);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_new_request_and_buyer_attachment_are_read_without_using_old_quoted_order(): void
    {
        $this->product(true);
        Storage::disk('local')->put('crm-mail-attachments/buyer.txt', 'УНП: 123456789. IBAN BYSECRET. Юридический адрес PRIVATE. Директор PRIVATE.');
        $m = $this->incoming("Просим рассчитать:\nPUMP-50;2\nFrom: old@example.test\nPUMP-50;999", [], [
            'metadata' => ['attachments' => [['name' => 'buyer.txt', 'path' => 'crm-mail-attachments/buyer.txt']]],
        ]);
        $row = $this->preview([$m->thread_id])['items'][0];
        $this->assertStringContainsString('2 шт.', $row['draft']['body']);
        $this->assertStringNotContainsString('999', $row['draft']['body']);
        $this->assertStringNotContainsString('PRIVATE', $row['draft']['body']);
        $this->assertStringNotContainsString('BYSECRET', $row['draft']['body']);
        $this->assertSame('buyer_details', $row['review']['documents'][0]['role']);
    }

    public function test_terse_product_quantity_without_buying_verb_gets_specific_variant_question(): void
    {
        $m = $this->incoming('Реле потока CALEFFI 626, 2 шт.');
        $row = $this->preview([$m->thread_id])['items'][0];
        $this->assertSame('preview', $row['state']);
        $this->assertSame('customer_mail', $row['draft']['kind']);
        $this->assertSame(['name' => 'Реле потока CALEFFI 626', 'quantity' => 2], $row['review']['requested_description']);
        $this->assertSame("Здравствуйте!\nДля подбора 2 шт. «Реле потока CALEFFI 626» уточните полный артикул и размер/тип присоединения (либо пришлите фото маркировки), чтобы выбрать подходящий вариант.\n\nОтдел продаж KOTLOV.BY", $row['draft']['body']);
        $this->assertStringContainsString('полный артикул', $row['question']);
        $this->assertStringContainsString('присоединения', $row['question']);
        $this->assertStringContainsString('CALEFFI 626', $row['draft']['body']);
        $this->assertStringNotContainsString('в наличии', $row['draft']['body']);
        $this->assertSame([], $row['review']['offers']);
    }

    public static function outlookListMarkers(): array
    {
        return ['plain' => ['', false], 'production_list_without_space' => ['-', true], 'production_list_with_space' => ['- ', true]];
    }

    #[DataProvider('outlookListMarkers')]
    public function test_outlook_utf8_body_with_stale_koi8r_meta_prepares_exact_one_relay_question(string $marker, bool $production): void
    {
        if ($production) {
            $this->app->instance('env', 'production');
        }
        $html = <<<'HTML'
<html xmlns:o="urn:schemas-microsoft-com:office:office"><head>
<meta http-equiv="Content-Type" content="text/html; charset=koi8-r">
<style><!-- p.MsoNormal { margin:0; } --></style>
<!--[if gte mso 9]><xml><o:OfficeDocumentSettings><o:AllowPNG/></o:OfficeDocumentSettings></xml><![endif]-->
</head><body><div class="WordSection1">
<p class="MsoNormal">Добрый день!<o:p></o:p></p>
<p class="MsoNormal">Прошу рассмотреть возможность поставки в адрес ОАО &lt;ПОКУПАТЕЛЬ&gt;:<o:p></o:p></p>
<p class="MsoNormal"><span>Реле потока CALEFFI 626 в количестве 1 шт.</span><o:p></o:p></p>
<p class="MsoNormal">&nbsp;<o:p></o:p></p>
<p class="MsoNormal">С уважением,<o:p></o:p></p>
<p class="MsoNormal">Контакт покупателя PRIVATE BUYER<br><a href="mailto:buyer@example.test">buyer@example.test</a></p>
</div></body></html>
HTML;
        $html = str_replace('<span>Реле потока', '<span>'.$marker.'Реле потока', $html);
        $text = "Добрый день!\n\nПрошу рассмотреть возможность поставки в адрес ОАО <ПОКУПАТЕЛЬ>:\n\n{$marker}Реле потока CALEFFI 626 в количестве 1 шт.\n\nС уважением,\nPRIVATE BUYER buyer@example.test";
        $message = $this->incoming($text, [], ['html_body' => $html]);
        $row = $this->preview([$message->thread_id])['items'][0];
        $this->assertSame('preview', $row['state']);
        $this->assertSame("Здравствуйте!\nДля подбора 1 шт. «Реле потока CALEFFI 626» уточните полный артикул и размер/тип присоединения (либо пришлите фото маркировки), чтобы выбрать подходящий вариант.\n\nОтдел продаж KOTLOV.BY", $row['draft']['body']);
        $this->assertSame(['name' => 'Реле потока CALEFFI 626', 'quantity' => 1], $row['review']['requested_description']);
        $this->assertSame('customer_mail', $row['draft']['kind']);
        $this->assertSame([], $row['review']['offers']);
        $this->assertStringNotContainsString('PRIVATE', $row['draft']['body']);
        $this->assertStringNotContainsString('buyer@example.test', $row['draft']['body']);
        $this->assertStringNotContainsString('в наличии', $row['draft']['body']);
    }

    public function test_outlook_charset_fix_does_not_promote_a_quoted_client_request_in_new_marketing(): void
    {
        $html = '<html><head><meta charset="koi8-r"></head><body><p>Предлагаем оборудование по акции!</p><blockquote><p>Прошу рассмотреть возможность поставки в адрес покупателя:</p><p>-Реле потока CALEFFI 626 в количестве 99 шт.</p></blockquote></body></html>';
        $message = $this->incoming('Unused MIME text', [], ['html_body' => $html]);
        $row = $this->preview([$message->thread_id])['items'][0];
        $this->assertSame('skipped', $row['state']);
        $this->assertNull($row['draft']);
    }

    public function test_terse_product_in_supplier_price_or_only_in_quote_is_not_a_new_request(): void
    {
        $supplier = Supplier::create(['name' => 'Fixture supplier', 'code' => 'terse-fixture', 'is_active' => true]);
        SupplierMailProfile::create(['supplier_id' => $supplier->id, 'settings' => ['sender_emails' => ['supplier@example.test']]]);
        $price = $this->incoming("Прайс поставщика\nРеле потока CALEFFI 626 — 2 шт. 50 BYN", [], ['from_email' => 'supplier@example.test']);
        $knownBare = $this->incoming('Реле потока CALEFFI 626 — 2 шт.', [], ['from_email' => 'supplier@example.test']);
        $quoted = $this->incoming("Спасибо.\nFrom: old@example.test\nРеле потока CALEFFI 626 — 2 шт.");
        $ad = $this->incoming("Предлагаем по акции!\nРеле потока CALEFFI 626 — 2 шт.");
        $result = $this->preview([$price->thread_id, $knownBare->thread_id, $quoted->thread_id, $ad->thread_id]);
        foreach ($result['items'] as $row) {
            $this->assertSame('skipped', $row['state']);
            $this->assertNull($row['draft']);
        }
    }

    public function test_terse_request_does_not_override_active_owner_or_an_existing_reply(): void
    {
        $owned = $this->incoming('Реле потока CALEFFI 626 — 2 шт.', ['assigned_user_id' => $this->actor->id]);
        $answered = $this->incoming('Реле потока CALEFFI 626 — 2 шт.');
        CrmMailMessage::create(['thread_id' => $answered->thread_id, 'mailbox_id' => $this->box->id, 'direction' => 'outgoing',
            'from_email' => $this->box->email, 'to' => [['email' => 'client@example.test']], 'text_body' => 'Ответ уже отправлен',
            'message_id' => 'terse-reply@example.test', 'sent_by_user_id' => $this->actor->id, 'sent_at' => now()->addSecond()]);
        $rows = $this->preview([$owned->thread_id, $answered->thread_id])['items'];
        $this->assertStringContainsString('сотрудник', $rows[0]['reason']);
        $this->assertStringContainsString('ответил', $rows[1]['reason']);
        foreach ($rows as $row) {
            $this->assertSame('skipped', $row['state']);
            $this->assertNull($row['draft']);
        }
    }

    public function test_terse_product_does_not_hide_conflicting_specification_attachment(): void
    {
        Storage::disk('local')->put('crm-mail-attachments/spec.txt', 'Реле потока CALEFFI 626 — 5 шт.');
        $m = $this->incoming('Реле потока CALEFFI 626 — 2 шт.', [], [
            'metadata' => ['attachments' => [['name' => 'spec.txt', 'path' => 'crm-mail-attachments/spec.txt']]],
        ]);
        $row = $this->preview([$m->thread_id])['items'][0];
        $this->assertStringContainsString('в письме 2 шт.', $row['question']);
        $this->assertStringContainsString('5 шт.', $row['question']);
        $this->assertNull($row['review']['recommended']);
    }
}
