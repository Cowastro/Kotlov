<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\CommercialDocument;
use App\Models\IntegrationProduct;
use App\Models\Order;
use App\Models\User;
use App\Services\CommercialDocuments\InvoiceAccounting;
use App\Services\CommercialDocuments\InvoiceCalculator;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Attach an existing posted order. No order export or order status handlers. */
final class ExistingInvoice
{
    public function __construct(private InvoiceAccounting $accounting, private InvoiceCalculator $calculator) {}

    private function check(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new DomainException($reason);
        }
    }

    private function single(array $rows, string $field, string $value): array
    {
        $matches = array_values(array_filter($rows, fn ($r) => ($r[$field] ?? null) === $value));
        $this->check(count($matches) === 1 && ($matches[0]['DeletionMark'] ?? true) === false, "Нет однозначной записи 1С для $value.");

        return $matches[0];
    }

    public function prepare(CommercialDocument $invoice, string $number, array $data): array
    {
        // Compare persisted values on both passes. MySQL normalizes JSON and decimal
        // columns when saving, so the in-memory model after update can differ.
        $invoice = CommercialDocument::findOrFail($invoice->getKey());
        $this->check($this->accounting->editable($invoice) && ! $invoice->closed_at, 'Нужен актуальный черновик без выгрузки.');
        $this->check(count($data['orders']) === 1, 'Нужен ровно один заказ.');
        $row = $this->single($data['orders'], 'Number', $number);
        $guid = strtolower($row['Ref_Key'] ?? '');
        $this->check(Str::isUuid($guid) && $guid !== OneCReferences::ZERO && filled($row['DataVersion'] ?? null)
            && ! CommercialDocument::where('onec_invoice_guid', $guid)->exists()
            && ! Order::where('onec_order_guid', $guid)->exists(), 'Заказ уже связан или не получена версия 1С.');
        $this->check(($row['Posted'] ?? false) === true && ($row['ЦенаВключаетНДС'] ?? null) === false
            && substr($row['Date'] ?? '', 0, 10) === $invoice->issued_at?->format('Y-m-d'), 'Проверьте проведение, дату и цены без НДС.');
        foreach (['buyer' => ['Контрагент_Key', $invoice->client_unp], 'seller' => ['Организация_Key', $invoice->seller_snapshot['unp'] ?? '']] as $key => [$field, $unp]) {
            $party = $this->single($data[$key], 'Ref_Key', $row[$field]);
            $this->check(filled($unp) && trim($party['ИНН'] ?? '') === trim($unp), 'УНП участника не совпадает.');
        }
        $this->check($this->single($data['currency'], 'Ref_Key', $row['Валюта_Key'])['Description'] === 'BYN', 'Валюта не BYN.');
        $items = $invoice->items()->orderBy('id')->get();
        $this->check($items->isNotEmpty() && count($row['Товары']) === $items->count()
            && ! (float) $invoice->discount_total && ! (float) $invoice->delivery_price, 'Проверьте количество строк, скидку и доставку.');
        $ids = $data['item_ids'];
        $this->check(count($ids) === $items->count() && ! array_diff($items->modelKeys(), $ids), 'Укажите ID строк CRM в порядке 1С.');
        $lines = [];
        foreach ($row['Товары'] as $i => $line) {
            $this->check(($line['Отменено'] ?? true) === false && ($line['Упаковка_Key'] ?? '') === OneCReferences::ZERO
                && ($line['Характеристика_Key'] ?? '') === OneCReferences::ZERO
                && ! ($line['СуммаРучнойСкидки'] ?? 0) && ! ($line['СуммаАвтоматическойСкидки'] ?? 0),
                'Не поддерживаются отмены, отдельные упаковки, характеристики и скидки.');
            $goods = $this->single($data['goods'], 'Ref_Key', $line['Номенклатура_Key']);
            $unit = $goods['ЕдиницаИзмерения'] ?? [];
            $this->check(filled($goods['Description'] ?? '') && filled($unit['Description'] ?? '')
                && ($unit['DeletionMark'] ?? true) === false && $unit['Ref_Key'] === $goods['ЕдиницаИзмерения_Key'], 'Не подтверждена единица товара.');
            $vat = $this->single($data['vat'], 'Ref_Key', $line['СтавкаНДС_Key']);
            $this->check((bool) preg_match('/^20\s*%$/u', trim($vat['Description'])), 'Нужна подтверждённая ставка 20%.');
            $this->check(filled($goods['Ref_Key']) && Str::isUuid($goods['Ref_Key']), 'Нет ключа товара.');
            $mapping = IntegrationProduct::whereHas('source', fn ($q) => $q->where('code', 'onec'))
                ->where('external_id', $goods['Ref_Key'])->where(fn ($q) => $q->whereNull('match_status')->orWhere('match_status', '!=', 'ignored'))->get();
            $this->check($mapping->count() === 1, 'Нужна точная номенклатура в обмене 1С.');
            $this->check(is_numeric($line['Количество'] ?? null) && is_numeric($line['Цена'] ?? null)
                && (float) $this->calculator->decimal($line['Количество'], 3) === (float) $line['Количество']
                && (float) $this->calculator->decimal($line['Цена'], 2) === (float) $line['Цена'], 'Неподдерживаемая точность количества или цены.');
            $amounts = $this->calculator->line($line['Количество'], $line['Цена'], 20);
            foreach (['Сумма' => 'net_total', 'СуммаНДС' => 'vat_amount', 'СуммаСНДС' => 'line_total'] as $field => $target) {
                $this->check($this->calculator->decimal($line[$field] ?? null, 2) === $amounts[$target], "Расхождение $field в строке ".($i + 1));
            }
            $lines[] = $amounts + ['id' => $ids[$i], 'name' => $goods['Description'], 'sku' => filled($goods['Артикул'] ?? null) ? $goods['Артикул'] : null,
                'accounting_unit' => $unit['Description'], 'accounting_quantity' => $amounts['quantity'],
                'onec_integration_product_id' => $mapping->sole()->id, 'product_id' => $mapping->sole()->product_id];
        }
        $totals = $this->calculator->totals($lines);
        $this->check($totals['total'] === $this->calculator->decimal($row['СуммаДокумента'], 2), 'Итог не совпадает с 1С.');
        $expected = collect($row)->only(['Организация_Key', 'Контрагент_Key', 'Партнер_Key', 'Договор_Key', 'Валюта_Key'])->all();
        foreach ($row['Товары'] as $line) {
            $expected['Товары'][] = collect($line)->only(['Номенклатура_Key', 'Количество', 'Цена', 'Сумма', 'СуммаНДС', 'СуммаСНДС', 'Упаковка_Key', 'Характеристика_Key', 'СтавкаНДС_Key'])->all();
        }
        $before = $items->map->only(['id', 'product_id', 'name', 'sku', 'quantity', 'unit', 'unit_price', 'line_total'])->all();
        $token = hash('sha256', json_encode([$invoice->getAttributes(), $items->map->getAttributes(), $row['DataVersion'], $guid, $number, $lines, $expected], JSON_THROW_ON_ERROR));

        return compact('token', 'before', 'lines', 'guid', 'number', 'totals', 'expected');
    }

    public function link(CommercialDocument $invoice, string $number, array $data, string $token, User $actor): CommercialDocument
    {
        $this->check($actor->is_active && $actor->isAdmin(), 'Требуется активный администратор.');

        return DB::transaction(function () use ($invoice, $number, $data, $token, $actor) {
            $invoice = CommercialDocument::lockForUpdate()->findOrFail($invoice->id);
            $invoice->items()->lockForUpdate()->get();
            $plan = $this->prepare($invoice, $number, $data);
            $this->check(hash_equals($plan['token'], $token), 'Счёт или данные 1С изменились. Повторите просмотр.');
            $invoice = $this->accounting->save($invoice, $plan['lines'], $actor);
            foreach ($plan['lines'] as $index => $line) {
                $item = $invoice->items->find($line['id']);
                $item->forceFill(collect($line)->only(['name', 'sku', 'product_id', 'quantity'])->all() + [
                    'unit' => $line['accounting_unit'], 'unit_price' => $this->calculator->line(1, $line['net_unit_price'], 20)['line_total'],
                    'portal_snapshot' => null, 'sort_order' => $index + 1,
                ])->saveQuietly();
            }
            $this->check($invoice->total === $plan['totals']['total'], 'Ошибка пересчёта.');
            $invoice->forceFill(['onec_invoice_guid' => $plan['guid'], 'onec_invoice_number' => $number,
                'onec_invoice_exported_at' => now(), 'onec_invoice_state' => ['expected' => $plan['expected'], 'before' => $plan['before'],
                    'linked_by' => $actor->id, 'posted' => true, 'deleted' => false, 'matches' => true]])->saveQuietly();
            $this->check(app(OneCInvoiceSync::class)->apply($data['orders'][0], now()) && $invoice->refresh()->onec_invoice_state['matches'], 'Ошибка обратной сверки.');

            return $invoice->fresh('items');
        });
    }
}
