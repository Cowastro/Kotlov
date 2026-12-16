<?php

namespace App\Services\ProductLabels;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\IntegrationProduct;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\ProductLabelBatch;
use App\Models\ProductLabelDocument;
use App\Services\Integrations\OneCBridge\OneCReferences;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

final class LabelPreview
{
    public function authorize(?Order $order = null): void
    {
        abort_unless(auth()->user()?->is_active && auth()->user()?->isManager() && OrderResource::canViewAny(), 403);
        if ($order) {
            abort_unless(OrderResource::getEloquentQuery()->whereKey($order->id)->exists() && OrderResource::canView($order), 403);
        }
    }

    public function authorizeDocumentKey(string $key): void
    {
        $this->authorize();
        foreach (Order::where('onec_order_guid', strtolower($key))->get() as $linked) {
            $this->authorize($linked);
        }
    }

    public function inspect(ProductLabelDocument $doc, ?Order $order, string $format, int $dpi): array
    {
        $this->authorize($order);
        $doc->refresh();
        $d = $doc->snapshot;
        $errors = [];
        if (CarbonImmutable::parse($d['exported_at'])->lt(now()->subHours(2))) {
            $errors[] = 'Выгрузка старше двух часов. Обновите данные 1С и предпросмотр перед печатью.';
        }
        $this->authorizeDocumentKey($doc->document_key);
        if ($order && strtolower((string) $order->onec_order_guid) !== $doc->document_key) {
            $errors[] = 'Документ не связан с выбранным заказом CRM по ID 1С.';
        }
        $ref = OneCReference::where('kind', 'order')->where('ref_key', $doc->document_key)->first();
        $expected = $this->totals($d['lines']);
        if ($ref) {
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
                $row['text'] = app(LabelPdf::class)->textLines($l, $format, $row['layout']);
            } catch (DomainException $e) {
                $row['errors'][] = $e->getMessage();
            }
            $row['errors'] = array_values(array_unique($row['errors']));
            $rows[] = $row;
        }
        $fingerprint = hash('sha256', json_encode([$doc->fingerprint, $ref?->data, $ref?->synced_at?->toIso8601String(), $ref?->deletion_mark, $crm, $order?->updated_at?->toIso8601String(), $rows, $errors]));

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
            $doc = ProductLabelDocument::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            $p = $this->inspect($doc, $order, $input['format'], (int) $input['dpi']);
            if (! hash_equals($p['fingerprint'], $input['fingerprint'])) {
                throw new DomainException('Данные изменились после предпросмотра. Обновите предпросмотр: состав, количество или сведения этикетки изменены.');
            }
            if ($p['errors']) {
                throw new DomainException(implode(' ', $p['errors']));
            }
            $keys = array_values(array_unique($input['selected'] ?? []));
            sort($keys, SORT_STRING);
            $rows = array_values(array_filter($p['rows'], fn ($l) => in_array($l['line_key'], $keys, true)));
            if (! $rows || count($rows) !== count(array_unique($keys))) {
                throw new DomainException('Выберите весь комплект или конкретные строки заново.');
            }
            foreach ($rows as $row) {
                if ($row['errors']) {
                    throw new DomainException($row['article'].': '.implode(' ', $row['errors']));
                }
            }
            if (array_sum(array_column($rows, 'quantity')) > 500) {
                throw new DomainException('Не более 500 этикеток за один комплект.');
            }
            $parent = null;
            if (! empty($input['reprint_of'])) {
                $parent = ProductLabelBatch::where('user_id', auth()->id())->findOrFail($input['reprint_of']);
                if ($parent->document_id !== $doc->id) {
                    throw new DomainException('Повторная печать другого документа запрещена.');
                }
            }
            $key = hash('sha256', auth()->id().'|'.json_encode([$doc->id, $p['fingerprint'], $keys, $input['format'], $input['dpi'], $parent?->id, $parent ? $input['nonce'] : null]));

            return ProductLabelBatch::firstOrCreate(['request_key' => $key], ['user_id' => auth()->id(), 'document_id' => $doc->id, 'order_id' => $order?->id, 'fingerprint' => $p['fingerprint'], 'format' => $input['format'], 'dpi' => $input['dpi'], 'lines' => $rows, 'reprint_of' => $parent?->id, 'issued_at' => now()]);
        });
    }
}
