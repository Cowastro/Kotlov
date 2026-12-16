<?php

namespace Tests\Feature;

use App\Filament\Pages\ProductLabels;
use App\Models\OneCAgentTask;
use App\Models\User;
use App\Services\Integrations\OneCBridge\LabelCardRepairTaskHandler as Handler;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler as Read;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\ProductLabels\LabelCardRepair as Repair;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class LabelCardRepairTest extends TestCase
{
    use RefreshDatabase;

    private array $keys;

    private array $values;

    private array $proofs;

    private array $rows;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->keys = [];
        foreach (Repair::ENTITIES as $name => $entity) {
            $this->keys[$name] = Str::uuid()->toString();
        }
        $this->values = array_fill_keys(Repair::PROPERTIES, 'synthetic confirmed value');
        $this->values = array_replace($this->values, ['manufacturer' => 'Fixture maker LLC', 'manufacturer_address' => 'Fixture maker address', 'manufacturer_tax_id' => '1234567890', 'importer_address' => 'Fixture importer address', 'importer_tax_id' => '123456789', 'importer_contacts' => 'fixture@example.test', 'purpose' => 'Technical flue element', 'warranty' => '12 months', 'barcode_type' => 'EAN13']);
        $this->proofs = array_fill_keys(Repair::PROPERTIES, 'Synthetic fixture only; not evidence about a real product');
        $this->rows = [];
        foreach ($this->keys as $name => $key) {
            $this->rows[$name] = [['Ref_Key' => $key, 'DeletionMark' => false, 'IsFolder' => false, 'DataVersion' => 'AAAAAAAB', 'Description' => 'Fixture '.$name]];
        }
        $this->rows['item'][0] += ['Артикул' => 'FIXTURE-D150', 'ВидНоменклатуры' => ['НаборСвойств_Key' => $this->keys['property_set']], 'ИспользоватьУпаковки' => false, 'ИспользованиеХарактеристик' => 'НеИспользовать', 'ЕдиницаИзмерения_Key' => $this->keys['item'], 'ЕдиницаИзмерения' => ['Ref_Key' => $this->keys['item'], 'DeletionMark' => false, 'ТипИзмеряемойВеличины' => 'КоличествоШтук'], 'ДополнительныеРеквизиты' => [], 'Производитель_Key' => Repair::ZERO, 'СтранаПроисхождения_Key' => Repair::ZERO, 'ПроизводительИмпортерКонтрагент_Key' => Repair::ZERO];
        $this->rows['maker_company'][0] += ['НаименованиеПолное' => $this->values['manufacturer'], 'ИНН' => $this->values['manufacturer_tax_id'], 'КонтактнаяИнформация' => [['Тип' => 'Адрес', 'Представление' => $this->values['manufacturer_address']]]];
        $this->rows['importer'][0] += ['НаименованиеПолное' => 'Fixture importer LLC', 'ИНН' => $this->values['importer_tax_id'], 'КонтактнаяИнформация' => [['Тип' => 'Адрес', 'Представление' => $this->values['importer_address']]]];
        $this->rows['properties'] = [];
        $this->rows['barcodes'] = [['Номенклатура_Key' => $this->keys['item'], 'Характеристика_Key' => Repair::ZERO, 'Упаковка_Key' => Repair::ZERO, 'Штрихкод' => '4680205441370']];
    }

    private function source(): OneCAgentTask
    {
        $task = app(Repair::class)->request($this->keys);
        $task->update(['status' => OneCAgentTask::SENDING]);
        foreach ($this->rows as $name => $rows) {
            app(Read::class)->storePart($task, $name, 200, json_encode(['value' => $rows]));
        }
        $task->update(['status' => OneCAgentTask::DONE, 'finished_at' => now()]);

        return $task->fresh();
    }

    private function propose(OneCAgentTask $source): OneCAgentTask
    {
        return app(Repair::class)->propose($source, $this->values, $this->proofs, Str::uuid()->toString(), true);
    }

    public function test_admin_entry_point_reads_exact_sources_and_exposes_a_separate_review(): void
    {
        $r = $this->post(route('product-labels.read-card'), ['keys' => $this->keys]);
        $t = OneCAgentTask::latest('id')->firstOrFail();
        $r->assertRedirect(ProductLabels::getUrl(['task' => $t->id]));
        $this->assertSame('odata_read', $t->type);
        foreach ($t->payload['queries'] as $path) {
            $this->assertStringNotContainsString('Document_', urldecode($path));
        }
        $this->get(ProductLabels::getUrl())->assertOk()->assertSee('Реквизиты одной карточки 1С');
        $this->assertDatabaseCount('orders', 0);
        Mail::assertNothingSent();
    }

    public function test_post_confirmation_is_idempotent_and_old_agent_cannot_claim_it(): void
    {
        $s = $this->source();
        $url = route('product-labels.repair-card', $s);
        $input = ['proposal' => json_encode(['values' => $this->values, 'proofs' => $this->proofs]), 'nonce' => Str::uuid()->toString(), 'reviewed' => 1];
        $this->post($url, $input)->assertRedirect();
        $this->post($url, $input)->assertRedirect();
        $this->assertSame(1, OneCAgentTask::where('type', Handler::TYPE)->count());
        $this->assertNull(app(OneCAgentTasks::class)->claimNext([Handler::TYPE], 21));
        $task = app(OneCAgentTasks::class)->claimNext([Handler::TYPE], 22);
        $this->assertSame(auth()->id(), $task->payload['approved_by']);
        $lines = app(Handler::class)->lines($task);
        $this->assertCount(1, $lines);
        $this->assertStringStartsWith('label_card_plan|', $lines[0]);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('product_label_documents', 0);
    }

    public function test_another_account_cannot_use_read_source(): void
    {
        $s = $this->source();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->post(route('product-labels.repair-card', $s), ['proposal' => '{}', 'nonce' => Str::uuid()->toString(), 'reviewed' => 1])->assertForbidden();
    }

    public function test_conflicting_definition_and_missing_proof_cannot_enqueue_write(): void
    {
        $this->rows['properties'] = [['Ref_Key' => Str::uuid()->toString(), 'Имя' => 'KOTLOVLabel_warranty', 'DeletionMark' => false, 'ValueType' => ['Types' => ['Date']], 'НаборСвойств_Key' => $this->keys['property_set']]];
        $this->expectException(DomainException::class);
        $this->propose($this->source());
    }

    public function test_missing_proof_and_fabricated_legal_data_are_rejected(): void
    {
        $s = $this->source();
        $this->proofs['warranty'] = '';
        try {
            $this->propose($s);
            $this->fail('missing proof');
        } catch (DomainException $e) {
            $this->assertStringContainsString('warranty', $e->getMessage());
        }
        $this->proofs['warranty'] = 'fixture';
        $this->values['manufacturer_tax_id'] = 'invented';
        try {
            $this->propose($s);
            $this->fail('invented data');
        } catch (DomainException $e) {
            $this->assertStringContainsString('manufacturer_tax_id', $e->getMessage());
        }
        $this->assertSame(0, OneCAgentTask::where('type', Handler::TYPE)->count());
    }

    public function test_old_confirmation_and_revoked_admin_fail_before_claim(): void
    {
        $t = $this->propose($this->source());
        $this->travel(31)->minutes();
        $this->assertNull(app(OneCAgentTasks::class)->claimNext([Handler::TYPE], 22));
        $this->assertSame(OneCAgentTask::FAILED, $t->fresh()->status);
    }

    public function test_pdf_only_after_independent_fresh_exact_readback_and_without_order(): void
    {
        $s = $this->source();
        $t = $this->propose($s);
        $plan = $t->payload['plan'];
        $item = $this->rows['item'][0];
        foreach ($plan['references'] as $r) {
            $item[$r['field']] = $r['key'];
        }
        foreach ($plan['properties'] as $i => $p) {
            $item['ДополнительныеРеквизиты'][] = ['LineNumber' => $i + 1, 'Свойство_Key' => $p['key'], 'Значение_Type' => 'Edm.String', 'Значение' => $p['value'], 'ТекстоваяСтрока' => ''];
        }
        $t->update(['status' => OneCAgentTask::SENDING]);
        app(Read::class)->storePart($t, 'label_item_readback', 200, json_encode(['value' => [$item]]));
        $done = app(OneCAgentTasks::class)->finish($t, ['ok' => true]);
        $this->assertSame(OneCAgentTask::DONE, $done->status);
        $this->rows['item'] = [$item];
        $fresh = $this->source();
        $fresh->update(['payload' => $fresh->payload + ['repair_task' => $done->id]]);
        $this->get(route('product-labels.card-pdf', $fresh))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('product_label_batches', 0);
        $this->travel(3)->minutes();
        $this->get(route('product-labels.card-pdf', $fresh))->assertStatus(409);
        Mail::assertNothingSent();
    }

    public function test_false_success_readback_is_failed_not_done(): void
    {
        $s = $this->source();
        $t = $this->propose($s);
        $t->update(['status' => OneCAgentTask::SENDING]);
        app(Read::class)->storePart($t, 'label_item_readback', 200, json_encode(['value' => $this->rows['item']]));
        $result = app(OneCAgentTasks::class)->finish($t, ['ok' => true]);
        $this->assertSame(OneCAgentTask::FAILED, $result->status);
    }
}
