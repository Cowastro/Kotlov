<?php

namespace App\Services\ProductLabels;

use App\Models\OneCAgentTask;
use App\Models\Order;
use App\Models\ProductLabelBatch;
use App\Models\ProductLabelDocument;
use App\Models\User;
use App\Services\Integrations\OneCBridge\LabelItemUpdateTaskHandler;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class LabelSync
{
    public function authorizeUpdateTask(OneCAgentTask $task): void
    {
        $actor = User::find($task->created_by);
        $doc = ProductLabelDocument::find($task->payload['document_id'] ?? null);
        if (! $actor || ! $doc || ($task->payload['approved_by'] ?? null) !== $actor->id || empty($task->payload['approved_at'])) {
            throw new DomainException('Нет действующего подтверждения человека.');
        }
        app(LabelPreview::class)->authorizeDocumentKey($doc->document_key, $actor);
        if (CarbonImmutable::parse($task->payload['approved_at'])->lt(now()->subMinutes(30))) {
            throw new DomainException('Подтверждение записи устарело. Перечитайте 1С и подтвердите заново.');
        }
        foreach (Order::where('onec_order_guid', $doc->document_key)->get() as $o) {
            if (! $actor->isAdmin() && ! Gate::forUser($actor)->allows('update', $o)) {
                abort(403);
            }
        }
    }

    /** MySQL JSON reorders object keys; array order and scalar types remain significant. */
    public static function sameJson(mixed $left, mixed $right): bool
    {
        return self::canonical($left) === self::canonical($right);
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $child) {
            $value[$key] = self::canonical($child);
        }

        return $value;
    }

    public static function facts(array $d): array
    {
        $rows = [];
        foreach ($d['lines'] as $l) {
            $b = $l['barcode'] ?? [];
            $fields = [];
            foreach (LabelMarking::FIELDS as $key => $name) {
                $fields[$key] = (string) ($l['marking']['fields'][$key] ?? '');
            }
            $rows[] = ['line_key' => (string) $l['line_key'], 'item_key' => $l['item_key'], 'characteristic_key' => $l['characteristic_key'], 'package_key' => $l['package_key'], 'quantity' => (int) $l['quantity'], 'name' => $l['name'], 'variant' => $l['variant'], 'article' => $l['article'],
                'barcode' => array_intersect_key($b, array_flip(['code', 'type', 'item_key', 'characteristic_key', 'package_key', 'origin'])), 'fields' => $fields, 'notes' => $l['marking']['lines'] ?? []];
        }usort($rows, fn ($a, $b) => strcmp($a['line_key'], $b['line_key']));

        return ['document_key' => $d['document_key'], 'number' => $d['number'], 'organization_key' => $d['organization_key'], 'rows' => $rows];
    }

    public function source(ProductLabelDocument $doc, User $actor): OneCAgentTask
    {
        app(LabelPreview::class)->authorizeDocumentKey($doc->document_key, $actor);
        $source = $doc->source_task_id ? OneCAgentTask::find($doc->source_task_id) : null;
        if (! $source || ! data_get($source->payload, 'product_labels') || ! isset($source->payload['queries']['label_items'])) {
            throw new DomainException('Сначала прочитайте полные данные этого заказа через мост. Выгрузка/локальные значения не заменяют обратного чтения перед печатью.');
        }
        if (! isset($source->payload['queries']['label_orders'])) {
            throw new DomainException('Источник не содержит точного заказа 1С.');
        }

        return $source;
    }

    private function readPayload(OneCAgentTask $source, ProductLabelDocument $doc): array
    {
        return ['label_entity' => $source->payload['label_entity'] ?? LabelOneCRead::ENTITIES['order'], 'label_template_key' => $source->payload['label_template_key'] ?? null, 'product_labels' => true, 'label_document_key' => $doc->document_key, 'queries' => app(LabelParties::class)->queries($source->payload['queries'], app(LabelLibrary::class)->bindings($doc->document_key, $doc->snapshot['organization_key'], $doc->snapshot['lines'])), 'label_field_map' => app(LabelOneCFields::class)->mapping(), 'metadata_task_id' => $source->payload['metadata_task_id'] ?? null, 'label_barcode_schema' => $source->payload['label_barcode_schema'] ?? ['unit_field' => 'Упаковка_Key', 'type_field' => 'ТипШтрихкода'], 'label_sync' => 'refresh', 'label_document_id' => $doc->id];
    }

    public function refresh(ProductLabelDocument $doc): OneCAgentTask
    {
        $source = $this->source($doc, auth()->user());

        return app(OneCAgentTasks::class)->enqueue(ODataReadTaskHandler::TYPE, null, 'Этикетки · обновить документ '.$doc->id, auth()->user(), $this->readPayload($source, $doc));
    }

    public function propose(ProductLabelDocument $doc, string $itemKey, array $values, array $proofs, string $fingerprint, bool $confirmed = false, ?string $nonce = null): OneCAgentTask
    {
        return DB::transaction(function () use ($doc, $itemKey, $values, $proofs, $fingerprint, $confirmed, $nonce) {
            $locked = ProductLabelDocument::whereKey($doc->id)->lockForUpdate()->firstOrFail();

            return $this->proposeLocked($locked, $itemKey, $values, $proofs, $fingerprint, $confirmed, $nonce);
        });
    }

    private function proposeLocked(ProductLabelDocument $doc, string $itemKey, array $values, array $proofs, string $fingerprint, bool $confirmed, ?string $nonce): OneCAgentTask
    {
        if (! Str::isUuid($nonce ?? '')) {
            throw new DomainException('Нужен ID подтверждённого запроса.');
        }
        if (! $confirmed) {
            throw new DomainException('Подтвердите проверку каждого нового значения и его источника.');
        }
        $actor = auth()->user();
        foreach (Order::where('onec_order_guid', $doc->document_key)->get() as $o) {
            if (! $actor->isAdmin() && ! Gate::forUser($actor)->allows('update', $o)) {
                abort(403);
            }
        }
        $source = $this->source($doc, $actor);
        $doc->refresh();
        if (! hash_equals($doc->fingerprint, $fingerprint)) {
            throw new DomainException('Источник изменился. Откройте свежий предпросмотр.');
        }
        if (! collect($doc->snapshot['lines'])->contains(fn ($l) => $l['item_key'] === $itemKey)) {
            throw new DomainException('Номенклатура не входит в этот документ.');
        }
        $part = ODataReadTaskHandler::part($source, 'label_items');
        $item = collect($part['json']['value'] ?? [])->firstWhere('Ref_Key', $itemKey);
        if ($part['code'] !== 200 || ! $item || ($item['DeletionMark'] ?? true) !== false || ! preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D', $item['DataVersion'] ?? '')) {
            throw new DomainException('Нет свежей точной карточки и DataVersion. Перечитайте номенклатуру.');
        }
        if (! $source->finished_at || $source->finished_at->lt(now()->subMinutes(15))) {
            throw new DomainException('Карточка для записи устарела. Сначала обновите из 1С.');
        }
        $values = array_filter($values, fn ($v) => is_string($v) && trim($v) !== '');
        foreach ($values as $key => $value) {
            if (! is_string($proofs[$key] ?? null) || trim($proofs[$key]) === '' || mb_strlen($proofs[$key]) > 250) {
                throw new DomainException('Для каждого нового значения укажите подтверждающий документ.');
            }
        }
        if (! self::sameJson($source->payload['label_field_map'] ?? [], app(LabelOneCFields::class)->mapping())) {
            throw new DomainException('Карта полей изменилась: сначала перечитайте 1С.');
        }
        $changes = app(LabelOneCFields::class)->changes($item, $values, app(LabelOneCFields::class)->mapping());
        ksort($values);
        $title = 'Этикетки · реквизиты '.substr(hash('sha256', json_encode([$actor->id, $itemKey, $item['DataVersion'], $values, $nonce])), 0, 24);
        if ($existing = OneCAgentTask::where('type', LabelItemUpdateTaskHandler::TYPE)->where('title', $title)->where('created_by', $actor->id)->first()) {
            return $existing;
        }

        return app(OneCAgentTasks::class)->enqueue(LabelItemUpdateTaskHandler::TYPE, null, $title, $actor, ['approved_by' => $actor->id, 'approved_at' => now()->toIso8601String(), 'document_id' => $doc->id, 'source_task_id' => $source->id, 'item_key' => $itemKey, 'data_version' => $item['DataVersion'], 'changes' => $changes, 'proofs' => array_intersect_key($proofs, $values),
            'queries' => ['label_write_error' => '', 'label_item_readback' => ODataReadTaskHandler::path('Catalog_Номенклатура', ['$filter' => "Ref_Key eq guid'".$itemKey."'", '$top' => '2'])]]);
    }

    public function verify(ProductLabelBatch $batch, ProductLabelDocument $doc): void
    {
        DB::transaction(function () use ($batch, $doc) {
            $locked = ProductLabelBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $this->verifyLocked($locked, $doc);
            $batch->refresh();
        });
    }

    private function verifyLocked(ProductLabelBatch $batch, ProductLabelDocument $doc): void
    {
        if ($batch->verification_status === 'waiting' || ($batch->verification_status === 'verified' && $batch->verified_at?->gte(now()->subSeconds(30)))) {
            return;
        }
        $actor = User::findOrFail($batch->user_id);
        $source = $this->source($doc, $actor);
        $payload = $this->readPayload($source, $doc);
        $payload['label_sync'] = 'verify';
        $payload['label_batch_id'] = $batch->id;
        $payload['expected_facts'] = $batch->expected_facts;
        $task = app(OneCAgentTasks::class)->enqueue(ODataReadTaskHandler::TYPE, null, 'Этикетки · проверка комплекта '.$batch->id, $actor, $payload);
        $batch->update(['verification_status' => 'waiting', 'verification_task_id' => $task->id, 'verified_at' => null, 'issued_at' => null, 'verification_diff' => null]);
    }

    public function afterUpdate(OneCAgentTask $task): void
    {
        $doc = ProductLabelDocument::findOrFail($task->payload['document_id']);
        $actor = User::findOrFail($task->created_by);
        $source = $this->source($doc, $actor);
        $next = app(OneCAgentTasks::class)->enqueue(ODataReadTaskHandler::TYPE, null, 'Этикетки · после записи '.$task->id, $actor, $this->readPayload($source, $doc));
        $p = $task->payload;
        $p['refresh_task_id'] = $next->id;
        $task->update(['payload' => $p]);
    }

    public function afterRead(OneCAgentTask $task, bool $ok = true): string
    {
        $batch = isset($task->payload['label_batch_id']) ? ProductLabelBatch::findOrFail($task->payload['label_batch_id']) : null;
        try {
            if (! $ok) {
                throw new DomainException('Агент не подтвердил чтение 1С.');
            }
            $actor = User::findOrFail($task->created_by);
            $doc = ProductLabelDocument::findOrFail($task->payload['label_document_id']);
            if (! self::sameJson($task->payload['label_field_map'] ?? [], app(LabelOneCFields::class)->mapping())) {
                throw new DomainException('Карта полей 1С изменилась. Выполните новое чтение.');
            }
            if ($batch && $batch->verification_task_id !== $task->id) {
                return 'Поздний ответ старой проверки не заменяет новый.';
            }
            $live = app(LabelOneCRead::class)->fromTask($task, $actor);
            if ($live['document_key'] !== $doc->document_key) {
                throw new DomainException('Ответ содержит другой заказ.');
            }
            $changed = $batch && ! self::sameJson(self::facts($live), $task->payload['expected_facts'] ?? null);
            $old = $doc->snapshot;
            app(LabelDocument::class)->save($live, $task, $actor);
            $doc->refresh();
            if ($batch) {
                if ($changed) {
                    $batch->update(['verification_status' => 'changed', 'verification_diff' => ['before' => self::facts($old), 'after' => self::facts($live)], 'verified_at' => null, 'issued_at' => null]);

                    return '1С изменилась: состав/количество/реквизиты. Обновите и подтвердите предпросмотр.';
                }
                $preview = app(LabelPreview::class)->inspect($doc, $batch->order_id ? Order::findOrFail($batch->order_id) : null, $batch->format, $batch->dpi, $actor);
                if ($preview['errors']) {
                    throw new DomainException(implode(' ', $preview['errors']));
                }
                $keys = array_column($batch->lines, 'line_key');
                $rows = array_values(array_filter($preview['rows'], fn ($l) => in_array($l['line_key'], $keys, true)));
                foreach ($rows as $row) {
                    if ($row['errors']) {
                        throw new DomainException(implode(' ', $row['errors']));
                    }
                }
                if (count($rows) !== count($keys)) {
                    throw new DomainException('Выбранные строки изменились.');
                }
                $batch->update(['lines' => $rows, 'verification_status' => 'verified', 'verified_at' => now(), 'issued_at' => now(), 'verified_fingerprint' => $preview['fingerprint']]);
            }

            return $batch ? 'Повторное чтение 1С подтвердило комплект. PDF доступен 30 секунд.' : 'Реквизиты получены из 1С, внутренний предпросмотр обновлён.';
        } catch (\Throwable $e) {
            if ($batch) {
                $batch->update(['verification_status' => 'failed', 'verified_at' => null, 'issued_at' => null, 'verification_diff' => ['error' => $e->getMessage()]]);
            }throw new DomainException($e->getMessage(), 0, $e);
        }
    }

    public function printable(ProductLabelBatch $batch): bool
    {
        return $batch->verification_status === 'verified' && $batch->verified_at?->gte(now()->subSeconds(30));
    }
}
