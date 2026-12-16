<?php

namespace Tests\Feature;

use App\Filament\Pages\ProductLabels;
use App\Models\OneCAgentTask;
use App\Models\ProductLabelDocument;
use App\Models\User;
use App\Services\Integrations\OneCBridge\LabelItemUpdateTaskHandler;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\ProductLabels\LabelDocument;
use App\Services\ProductLabels\LabelPreview;
use App\Services\ProductLabels\LabelSync;
use Carbon\Carbon;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\LabelOneCFixture;
use Tests\TestCase;

class ProductLabelSyncTest extends TestCase
{
    use LabelOneCFixture,RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 12:00:00 UTC');
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function doc(bool $missing = false): ProductLabelDocument
    {
        $d = json_decode(file_get_contents(base_path('tests/Fixtures/product-labels/order.json')), true);
        $d['exported_at'] = now()->subMinute()->toIso8601String();
        if ($missing) {
            $d['lines'][0]['marking']['fields']['importer_address'] = '';
        }

        return app(LabelDocument::class)->save($d, $this->nativeSource($d));
    }

    private function propose($d, $nonce = null): OneCAgentTask
    {
        return app(LabelSync::class)->propose($d, $d->snapshot['lines'][0]['item_key'], ['importer_address' => 'Подтверждённый тестовый адрес'], ['importer_address' => 'Тестовый паспорт 1, стр.2'], $d->fingerprint, true, $nonce ?? (string) Str::uuid());
    }

    private function batch($d)
    {
        $p = app(LabelPreview::class)->inspect($d, null, '70x100', 203);

        return app(LabelPreview::class)->issue($d, null, ['fingerprint' => $p['fingerprint'], 'selected' => ['1', '2'], 'format' => '70x100', 'dpi' => 203, 'nonce' => (string) Str::uuid(), 'reviewed' => 1]);
    }

    public function test_confirmed_write_waits_for_exact_readback_then_fresh_document(): void
    {
        $d = $this->doc(true);
        $nonce = (string) Str::uuid();
        $t = $this->propose($d, $nonce);
        $this->assertSame($t->id, $this->propose($d, $nonce)->id);
        $this->get(ProductLabels::getUrl(['document' => $d->id, 'task' => $t->id]))->assertOk()->assertSee('Сохранить недостающее');
        $this->assertSame('', $d->fresh()->snapshot['lines'][0]['marking']['fields']['importer_address']);
        $bridge = app(OneCAgentTasks::class);
        $this->assertNull($bridge->claimNext([LabelItemUpdateTaskHandler::TYPE], 20));
        $this->assertNull($bridge->claimNext([LabelItemUpdateTaskHandler::TYPE]));
        $this->assertSame($t->id, $bridge->claimNext([LabelItemUpdateTaskHandler::TYPE], 21)->id);
        $item = ODataReadTaskHandler::part(OneCAgentTask::find($d->source_task_id), 'label_items')['json']['value'][0];
        $change = $t->payload['changes'][0];
        foreach ($item['ДополнительныеРеквизиты'] as &$r) {
            if ($r['Свойство_Key'] === $change['property_key']) {
                $r[$change['column']] = $change['value'];
            }
        }unset($r);
        $p = $t->fresh()->payload;
        $p['parts'] = ['label_item_readback' => ['code' => 200]];
        $t->update(['payload' => $p]);
        Storage::disk('local')->put(ODataReadTaskHandler::file($t, 'label_item_readback'), json_encode(['value' => [$item]]));
        $done = $bridge->finish($t, ['ok' => true]);
        $this->assertSame(OneCAgentTask::DONE, $done->status);
        $this->assertSame('', $d->fresh()->snapshot['lines'][0]['marking']['fields']['importer_address']);
        $parts = ODataReadTaskHandler::part(OneCAgentTask::find($d->source_task_id), 'label_items')['json'];
        $parts['value'][0] = $item;
        $read = OneCAgentTask::findOrFail($done->payload['refresh_task_id']);
        $result = $this->completeLabelRead($read, ['label_items' => $parts]);
        $this->assertSame(OneCAgentTask::DONE, $result->status, (string) $result->error);
        $d->refresh();
        $this->assertSame($change['value'], $d->snapshot['lines'][0]['marking']['fields']['importer_address']);
        $b = $this->batch($d);
        $this->get(route('product-labels.pdf', $b))->assertStatus(409);
        $this->completeBatch($b);
        $this->get(route('product-labels.pdf', $b))->assertOk();
        $this->assertDatabaseCount('orders', 0);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_native_write_failure_keeps_raw_response_without_confirming_or_refreshing(): void
    {
        $doc = $this->doc(true);
        $task = $this->propose($doc);
        $bridge = app(OneCAgentTasks::class);
        $bridge->claimNext([LabelItemUpdateTaskHandler::TYPE], 23);
        $raw = json_encode(['odata.error' => ['message' => ['value' => 'Нативная проверка 1С отклонила запись']]], JSON_UNESCAPED_UNICODE);
        app(ODataReadTaskHandler::class)->storePart($task, 'label_write_error', 500, $raw);
        $failed = $bridge->finish($task->fresh(), ['ok' => false, 'error' => 'HTTP 500: Нативная проверка 1С отклонила запись']);
        $this->assertSame(OneCAgentTask::FAILED, $failed->status);
        $this->assertSame($raw, ODataReadTaskHandler::part($failed, 'label_write_error')['raw']);
        $this->assertArrayNotHasKey('refresh_task_id', $failed->payload);
        $this->assertSame('', $doc->fresh()->snapshot['lines'][0]['marking']['fields']['importer_address']);
        $this->assertDatabaseCount('orders', 0);
        Mail::assertNothingSent();
    }

    public function test_wrong_readback_never_uses_pending_values(): void
    {
        $d = $this->doc(true);
        $t = $this->propose($d);
        app(OneCAgentTasks::class)->claimNext([LabelItemUpdateTaskHandler::TYPE], 21);
        $item = ODataReadTaskHandler::part(OneCAgentTask::find($d->source_task_id), 'label_items')['json']['value'][1];
        $p = $t->payload;
        $p['parts'] = ['label_item_readback' => ['code' => 200]];
        $t->update(['payload' => $p]);
        Storage::disk('local')->put(ODataReadTaskHandler::file($t, 'label_item_readback'), json_encode(['value' => [$item]]));
        $done = app(OneCAgentTasks::class)->finish($t, ['ok' => true]);
        $this->assertSame(OneCAgentTask::FAILED, $done->status);
        $this->assertArrayNotHasKey('refresh_task_id', $done->payload);
        $this->assertSame('', $d->fresh()->snapshot['lines'][0]['marking']['fields']['importer_address']);
    }

    public function test_inactive_operator_cannot_emit_write(): void
    {
        $d = $this->doc(true);
        $t = $this->propose($d);
        auth()->user()->update(['is_active' => false]);
        $this->assertNull(app(OneCAgentTasks::class)->claimNext([LabelItemUpdateTaskHandler::TYPE], 21));
        $this->assertSame(OneCAgentTask::FAILED, $t->fresh()->status);
    }

    public function test_expired_confirmation_requires_new_human_review(): void
    {
        $d = $this->doc(true);
        $t = $this->propose($d);
        $p = $t->payload;
        $p['approved_at'] = now()->subMinutes(31)->toIso8601String();
        $t->update(['payload' => $p]);
        $this->assertNull(app(OneCAgentTasks::class)->claimNext([LabelItemUpdateTaskHandler::TYPE], 21));
        $this->assertSame(OneCAgentTask::FAILED, $t->fresh()->status);
    }

    public function test_changed_quantity_blocks_pdf_and_shows_diff(): void
    {
        $d = $this->doc();
        $b = $this->batch($d);
        $parts = ODataReadTaskHandler::part(OneCAgentTask::find($d->source_task_id), 'label_orders')['json'];
        $parts['value'][0]['Товары'][0]['Количество'] = 4;
        $this->completeLabelRead(OneCAgentTask::find($b->verification_task_id), ['label_orders' => $parts]);
        $b->refresh();
        $this->assertSame('changed', $b->verification_status);
        $this->assertNotSame($b->verification_diff['before'], $b->verification_diff['after']);
        $this->get(route('product-labels.pdf', $b))->assertStatus(409);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_print_permission_expires_and_reverification_reuses_batch(): void
    {
        $d = $this->doc();
        $b = $this->batch($d);
        $this->completeBatch($b);
        $this->travel(31)->seconds();
        $this->get(route('product-labels.pdf', $b))->assertStatus(409);
        app(LabelSync::class)->verify($b, $d);
        $id = $b->verification_task_id;
        app(LabelSync::class)->verify($b, $d);
        $this->assertSame($id, $b->verification_task_id);
        $this->assertDatabaseCount('product_label_batches', 1);
        $this->completeBatch($b);
        $this->get(route('product-labels.pdf', $b))->assertOk();
    }

    public function test_failed_fresh_read_never_marks_ready(): void
    {
        $d = $this->doc();
        $b = $this->batch($d);
        $t = OneCAgentTask::find($b->verification_task_id);
        $t->update(['status' => OneCAgentTask::SENDING]);
        app(OneCAgentTasks::class)->finish($t, ['ok' => false, 'error' => '403 fixture']);
        $this->assertSame('failed', $b->fresh()->verification_status);
        $this->get(route('product-labels.pdf', $b))->assertStatus(409);
    }

    public function test_unconfirmed_values_are_rejected(): void
    {
        $d = $this->doc(true);
        $this->expectException(DomainException::class);
        app(LabelSync::class)->propose($d, $d->snapshot['lines'][0]['item_key'], ['importer_address' => 'x'], ['importer_address' => 'fixture'], $d->fingerprint, false, (string) Str::uuid());
    }

    public function test_nonempty_master_value_cannot_be_overwritten(): void
    {
        $d = $this->doc();
        $this->expectException(DomainException::class);
        $this->propose($d);
    }

    public function test_json_object_key_order_does_not_change_facts_but_types_and_list_order_do(): void
    {
        $this->assertTrue(LabelSync::sameJson(['a' => 1, 'b' => ['x' => '001', 'y' => 2]], ['b' => ['y' => 2, 'x' => '001'], 'a' => 1]));
        $this->assertFalse(LabelSync::sameJson(['a' => 1], ['a' => '1']));
        $this->assertFalse(LabelSync::sameJson(['a' => ['x', 'y']], ['a' => ['y', 'x']]));
        $d = $this->doc();
        $b = $this->batch($d);
        $p = $b->expected_facts;
        $p = array_reverse($p, true);
        $b->update(['expected_facts' => $p]);
        $task = OneCAgentTask::find($b->verification_task_id);
        $payload = $task->payload;
        $payload['label_field_map'] = array_reverse($payload['label_field_map'], true);
        foreach ($payload['label_field_map'] as &$spec) {
            $spec = array_reverse($spec, true);
        }unset($spec);
        $payload['expected_facts'] = array_reverse($payload['expected_facts'], true);
        $task->update(['payload' => $payload]);
        auth()->logout();
        $this->completeLabelRead($task);
        $this->assertNull(auth()->user());
        $this->assertSame('verified', $b->fresh()->verification_status, json_encode($b->fresh()->verification_diff));
    }
}
