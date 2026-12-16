<?php

namespace App\Services\ProductLabels;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\IntegrationProduct;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\ProductLabelBatch;
use App\Models\ProductLabelDocument;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCReferences;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class LabelPreview
{
    public function authorize(?Order $order = null, ?User $actor = null): void
    {
        $actor ??= auth()->user();
        abort_unless($actor?->is_active && $actor->isManager() && ($actor->isAdmin() || Gate::forUser($actor)->allows('viewAny', Order::class)), 403);
        if ($order) {
            abort_unless(OrderResource::getEloquentQuery()->whereKey($order->id)->exists() && ($actor->isAdmin() || Gate::forUser($actor)->allows('view', $order)), 403);
        }
    }

    public function authorizeDocumentKey(string $key, ?User $actor = null): void
    {
        $this->authorize(null, $actor);
        foreach (Order::where('onec_order_guid', strtolower($key))->get() as $linked) {
            $this->authorize($linked, $actor);
        }
    }

    public function inspect(ProductLabelDocument $doc, ?Order $order, string $format, int $dpi, ?User $actor = null): array
    {
        $this->authorize($order, $actor);
        $doc->refresh();
        $d = $doc->snapshot;
        $errors = [];
        if (CarbonImmutable::parse($d['exported_at'])->lt(now()->subHours(2))) {
            $errors[] = 'Выгрузка старше двух часов. Обновите данные 1С и предпросмотр перед печатью.';
        }
        $this->authorizeDocumentKey($doc->document_key, $actor);
        if ($order && strtolower((string) $order->onec_order_guid) !== $doc->document_key) {
            $errors[] = 'Документ не связан с выбранным заказом CRM по ID 1С.';
        }
        $ref = OneCReference::where('kind', 'order')->where('ref_key', $doc->document_key)->first();
        $expected = $this->totals($d['lines']);
        if ($ref && ! $doc->source_task_id) {
            $actual = collect($ref->data['transfer']['lines'] ?? [])->filter(fn ($r) => ! ($r['cancelled'] ?? false))->map(fn ($r) => ['item_key' => $r['key'], 'characteristic_key' => $r['characteristic'] ?: OneCReferences::ZERO, 'package_key' => $r['unit_key'], 'quantity' => $r['quantity']])->all();
            if ($ref->deletion_mark || ! $actual || $this->totals($actual) != $expected) {
                $errors[] = 'Состав/характеристики/упаковки/количество отличаются от среза 1С. Обновите выгрузку и предпросмотр.';
            }
        }
        $crm = [];
        if ($order) {
            $order->refresh();
            foreach ($order->items()->orderBy('id')->get() as $line) {
                $link = IntegrationProduct::with('source')->find($line->integration_product_id);
                if ($link?->source?->code !== 'onec' || ! $link->external_id) {
                    $errors[] = 'У строки CRM №'.$line->id.' нет точной связи с номенклатурой 1С.';

                    continue;
                }
                $parts = explode('#', strtolower($link->external_id));
                $crm[] = [$parts[0], $parts[1] ?? OneCReferences::ZERO, (int) $line->quantity, $link->product_id, $line->product_id];
            }
            $crmTotals = [];
            foreach ($crm as $l) {
                $k = $l[0].'|'.$l[1];
                $crmTotals[$k] = ($crmTotals[$k] ?? 0) + $l[2];
                if ($l[3] !== $l[4]) {
                    $errors[] = 'Привязка строки CRM к товару изменилась.';
                }
            }
            $docTotals = [];
            foreach ($d['lines'] as $l) {
                $k = $l['item_key'].'|'.$l['characteristic_key'];
                $docTotals[$k] = ($docTotals[$k] ?? 0) + (int) $l['quantity'];
            }
            ksort($crmTotals);
            ksort($docTotals);
            if ($crmTotals !== $docTotals) {
                $errors[] = 'Количество/состав CRM отличается от 1С: CRM '.json_encode($crmTotals, JSON_UNESCAPED_UNICODE).'; 1С '.json_encode($docTotals, JSON_UNESCAPED_UNICODE).'.';
            }
        }
        $owners = [];
        foreach ($d['lines'] as $line) {
            $code = $line['barcode']['code'] ?? '';
            if ($code !== '') {
                $owners[$code][$line['item_key'].'|'.$line['characteristic_key'].'|'.$line['package_key']] = true;
            }
        }
        $profile = $format === '40x42' ? app(LabelLibrary::class)->bindings($doc->document_key, $doc->snapshot['organization_key'], $doc->snapshot['lines']) : null;
        $rows = [];
        foreach ($d['lines'] as $l) {
            $row = $l;
            $resolved = app(LabelMarking::class)->resolve($l);
            $row['marking_resolved'] = $resolved;
            $row['errors'] = $resolved['errors'];
            $l['marking']['lines'] = array_merge($resolved['print'], $l['marking']['lines'] ?? []);
            $b = $l['barcode'] ?? [];
            if (count($owners[$b['code'] ?? ''] ?? []) > 1) {
                $row['errors'][] = 'Один штрихкод указан у разных товаров, характеристик или упаковок. Исправьте связь в 1С и перечитайте данные.';
            }
            foreach (['item_key', 'characteristic_key', 'package_key'] as $k) {
                if (($b[$k] ?? null) !== $l[$k]) {
                    $row['errors'][] = 'Штрихкод не подтверждён для точного товара/характеристики/упаковки.';
                }
            }
            if (! in_array($b['origin'] ?? null, ['onec_exact'], true) || empty($b['evidence'])) {
                $row['errors'][] = 'Нет подтверждения источника кода; унаследованный код запрещён.';
            }
            if (! $resolved['confirmed']) {
                $row['errors'][] = 'Нужны подтверждённые обязательные сведения по паспорту именно этой категории/исполнения.';
            }
            try {
                $row['layout'] = app(LabelBarcode::class)->layout($b['code'] ?? '', $b['type'] ?? '', $dpi, $format);
                $compact = $format === '40x42' && !$row['errors'] ? app(LabelPdf::class)->compact($row, $row['layout'], app(LabelParties::class)->forLine($profile, $row)) : null;
                $row['text'] = $compact ?? app(LabelPdf::class)->textLines($l, $format, $row['layout']);
            } catch (DomainException $e) {
                $row['errors'][] = $e->getMessage();
            }
            if (! isset($row['text'])) {
                try {
                    $row['preview_text'] = app(LabelPdf::class)->textLines($l, $format, ['height' => $format === '40x42' ? 8 : 23, 'x' => 0]);
                } catch (DomainException $e) {
                    // A diagnostic preview must not clip text or overlap its reserved barcode area either.
                }
            }
            $row['errors'] = array_values(array_unique($row['errors']));
            $rows[] = $row;
        }
        $fingerprint = hash('sha256', json_encode([$doc->fingerprint, $doc->source_task_id ? null : $ref?->data, $doc->source_task_id ? null : $ref?->synced_at?->toIso8601String(), $doc->source_task_id ? null : $ref?->deletion_mark, $crm, $order?->updated_at?->toIso8601String(), $rows, $errors, app(LabelOneCFields::class)->mapping()]));

        return ['document' => $d, 'document_id' => $doc->id, 'order_id' => $order?->id, 'rows' => $rows, 'errors' => array_values(array_unique($errors)), 'fingerprint' => $fingerprint, 'format' => $format, 'dpi' => $dpi];
    }

    private function totals(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $k = strtolower($l['item_key'].'|'.$l['characteristic_key'].'|'.$l['package_key']);
            $out[$k] = ($out[$k] ?? 0) + (float) $l['quantity'];
        }ksort($out);

        return $out;
    }

    public function issue(ProductLabelDocument $doc, ?Order $order, array $input): ProductLabelBatch
    {
        $input['dpi'] = (int) $input['dpi'];

        return DB::transaction(function () use ($doc, $order, $input) {
            $this->authorize($order);
            $this->authorizeDocumentKey($doc->document_key);
            $doc = ProductLabelDocument::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            $keys = array_values(array_unique($input['selected'] ?? []));
            sort($keys, SORT_STRING);
            $parent = null;
            if (! empty($input['reprint_of'])) {
                $parent = ProductLabelBatch::where('user_id', auth()->id())->findOrFail($input['reprint_of']);
                if ($parent->document_id !== $doc->id) {
                    throw new DomainException('Повторная печать другого документа запрещена.');
                }
            }
            $key = hash('sha256', auth()->id().'|'.json_encode([$doc->id, $input['fingerprint'], $keys, $input['format'], $input['dpi'], $parent?->id, $parent ? $input['nonce'] : null]));
            if ($existing = ProductLabelBatch::where('request_key', $key)->first()) {
                if (! LabelSync::sameJson(LabelSync::facts($doc->snapshot), $existing->expected_facts)) {
                    throw new DomainException('Данные 1С изменились после предпросмотра. Обновите предпросмотр.');
                }

                return $existing;
            }
            $p = $this->inspect($doc, $order, $input['format'], $input['dpi']);
            if (! hash_equals($p['fingerprint'], $input['fingerprint'])) {
                throw new DomainException('Данные изменились после предпросмотра. Обновите предпросмотр.');
            }
            if ($p['errors']) {
                throw new DomainException(implode(' ', $p['errors']));
            }
            $rows = array_values(array_filter($p['rows'], fn ($l) => in_array($l['line_key'], $keys, true)));
            if (! $rows || count($rows) !== count($keys)) {
                throw new DomainException('Выберите весь комплект или конкретные строки заново.');
            }
            foreach ($rows as $r) {
                if ($r['errors']) {
                    throw new DomainException($r['article'].': '.implode(' ', $r['errors']));
                }
            }
            if (array_sum(array_column($rows, 'quantity')) > 500) {
                throw new DomainException('Не более 500 этикеток за комплект.');
            }
            $batch = ProductLabelBatch::firstOrCreate(['request_key' => $key], ['user_id' => auth()->id(), 'document_id' => $doc->id, 'order_id' => $order?->id, 'fingerprint' => $p['fingerprint'], 'format' => $input['format'], 'dpi' => $input['dpi'], 'lines' => $rows, 'expected_facts' => LabelSync::facts($doc->snapshot), 'reprint_of' => $parent?->id]);
            app(LabelSync::class)->verify($batch, $doc);

            return $batch->refresh();
        });
    }
}
