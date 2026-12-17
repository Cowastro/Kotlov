<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\CommercialDocument;
use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\Order;
use App\Models\User;
use App\Services\CommercialDocuments\InvoiceAccounting;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler as Read;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class InvoiceLookup
{
    private function check(bool $valid, string $reason): void
    {
        if (! $valid) {
            throw new DomainException($reason);
        }
    }

    public function lookup(CommercialDocument $invoice, User $actor, string $number): array
    {
        $this->check($actor->is_active && $actor->isAdmin() && $invoice->issued_at && preg_match('/^[\pL\d-]{1,32}$/uD', $number), 'Проверьте права, дату и номер.');
        $year = $invoice->issued_at->year;
        $next = $year + 1;
        $condition = ctype_digit($number) ? "endswith(Number,'$number')" : "Number eq '$number'";
        $orders = $this->read($invoice, $actor, ['orders' => Read::path('Document_ЗаказКлиента', [
            '$filter' => "$condition and Date ge datetime'$year-01-01T00:00:00' and Date lt datetime'$next-01-01T00:00:00'",
            '$top' => '20',
        ])])['orders'];
        if (ctype_digit($number)) {
            $orders = array_values(array_filter($orders, fn ($r) => preg_match('/(?:^|\D)0*'.$number.'$/D', $r['Number'])));
        }
        $this->check(count($orders) === 1, 'Нужен один заказ за год счёта. Уточните полный номер 1С.');
        $row = $orders[0];
        $this->check(Str::isUuid($row['Ref_Key'] ?? ''), 'Не получена ссылка на заказ.');
        $queries = OneCInvoiceSync::stateQueries([$row['Ref_Key']]);
        foreach (['buyer' => ['Контрагенты', 'Контрагент_Key'], 'seller' => ['Организации', 'Организация_Key'], 'currency' => ['Валюты', 'Валюта_Key']] as $name => [$catalog, $key]) {
            $this->check(Str::isUuid($row[$key] ?? ''), 'Не получены ссылки на стороны и валюту.');
            $queries[$name] = Read::path('Catalog_'.$catalog, [
                '$filter' => "Ref_Key eq guid'".$row[$key]."'", '$select' => 'Ref_Key,DeletionMark,'.($name === 'currency' ? 'Description' : 'ИНН'),
            ]);
        }

        return $this->prepare($invoice, $row, $this->read($invoice, $actor, $queries));
    }

    public function prepare(CommercialDocument $invoice, array $row, array $refs): array
    {
        $guid = strtolower($row['Ref_Key'] ?? '');
        $this->check($invoice->type === 'invoice' && in_array($invoice->status, ['draft', 'sent', 'accepted', 'paid'], true)
            && ! $invoice->onec_invoice_guid && ! app(InvoiceAccounting::class)->hasExport($invoice)
            && $invoice->currency === 'BYN' && $invoice->total > 0, 'Проверьте статус, валюту и предыдущие выгрузки.');
        $this->check(Str::isUuid($guid) && $guid !== OneCReferences::ZERO && filled($row['DataVersion'] ?? null)
            && ! CommercialDocument::where('onec_invoice_guid', $guid)->exists()
            && ! Order::where('onec_order_guid', $guid)->exists()
            && ! app(OneCInvoiceExport::class)->linkedOrders($invoice)->exists(), 'Заказ уже связан или у счёта есть заказ CRM.');
        $this->check(($row['Posted'] ?? false) && ! ($row['DeletionMark'] ?? true) && ($row['ЦенаВключаетНДС'] ?? null) === false
            && round($invoice->total * 100) === round(($row['СуммаДокумента'] ?? 0) * 100), 'Проверьте проведение, итог и цены без НДС.');
        foreach (['buyer' => ['Контрагент_Key', $invoice->client_unp], 'seller' => ['Организация_Key', $invoice->seller_snapshot['unp'] ?? null], 'currency' => ['Валюта_Key', 'BYN']] as $key => [$field, $value]) {
            $card = $refs[$key][0] ?? [];
            $this->check(count($refs[$key] ?? []) === 1 && ! ($card['DeletionMark'] ?? true) && ($card['Ref_Key'] ?? null) === ($row[$field] ?? '')
                && filled($value) && trim($card[$key === 'currency' ? 'Description' : 'ИНН'] ?? '') === trim($value), 'Не совпадают УНП сторон или валюта.');
        }
        $lines = $row['Товары'] ?? [];
        $this->check($lines && count($lines) === $invoice->items->count(), 'Разное число строк.');
        $expected = collect($row)->only(['Организация_Key', 'Контрагент_Key', 'Партнер_Key', 'Договор_Key', 'Валюта_Key'])->all();
        $cards = OneCItem::whereIn('ref_key', array_column($lines, 'Номенклатура_Key'))->where('deletion_mark', false)->get()->keyBy('ref_key');
        $labels = [];
        foreach ($lines as $line) {
            $card = $cards->get($line['Номенклатура_Key']);
            $this->check($card && ! ($line['Отменено'] ?? false) && ($line['Количество'] ?? 0) > 0, 'Проверьте отмены и номенклатуру 1С.');
            $expected['Товары'][] = collect($line)->only(['Номенклатура_Key', 'Количество', 'Цена', 'Сумма', 'СуммаНДС', 'СуммаСНДС', 'Упаковка_Key', 'Характеристика_Key', 'СтавкаНДС_Key'])->all();
            $labels[] = $card->code.' · '.$card->description.' × '.$line['Количество'].' · '.$line['СуммаСНДС'].' BYN';
        }
        $this->check(round(collect($lines)->sum('СуммаСНДС') * 100) === round($invoice->total * 100), 'Не сходится итог строк.');
        $token = hash('sha256', serialize([$guid, $row['DataVersion'], $expected, $invoice->getAttributes(), $invoice->items->sortBy('id')->values()->map->getAttributes()->all(), $labels]));

        return compact('token', 'labels', 'expected', 'guid', 'row', 'refs');
    }

    public function link(CommercialDocument $invoice, User $actor, array $preview, array $ids): void
    {
        $fresh = $this->lookup($invoice->fresh(), $actor, $preview['row']['Number']);
        DB::transaction(function () use ($invoice, $actor, $preview, $fresh, $ids) {
            $doc = CommercialDocument::lockForUpdate()->findOrFail($invoice->id);
            $doc->setRelation('items', $doc->items()->lockForUpdate()->get());
            $plan = $this->prepare($doc, $fresh['row'], $fresh['refs']);
            $this->check(hash_equals($plan['token'], $preview['token']) && collect($ids)->sort()->values()->all() === $doc->items->pluck('id')->sort()->values()->all(), 'Данные изменились или строки выбраны повторно. Повторите сверку.');
            $doc->forceFill(['onec_invoice_guid' => $plan['guid'], 'onec_invoice_number' => $plan['row']['Number'], 'onec_invoice_exported_at' => now(),
                'onec_invoice_state' => ['expected' => $plan['expected'], 'item_ids' => $ids, 'linked_by' => $actor->id]])->saveQuietly();
            $this->check(app(OneCInvoiceSync::class)->apply($plan['row'], now(), $plan['refs']['invoice_states_1'] ?? []) && $doc->refresh()->onec_invoice_state['matches'], 'Ошибка обратной сверки.');
        });
    }

    public function read(CommercialDocument $invoice, User $actor, array $queries): array
    {
        $task = app(OneCAgentTasks::class)->enqueue(Read::TYPE, $invoice, 'Сверка '.$invoice->number, $actor, ['queries' => $queries]);
        $deadline = time() + 60;
        while (in_array($task->status, OneCAgentTask::ACTIVE, true) && time() < $deadline) {
            sleep(1);
            $task->refresh();
        }
        $data = [];
        foreach (array_keys($queries) as $name) {
            $part = Read::part($task, $name);
            if ($task->status !== OneCAgentTask::DONE || $part['code'] !== 200 || ! is_array($part['json']['value'] ?? null)
                || isset($part['json']['odata.nextLink']) || isset($part['json']['@odata.nextLink'])) {
                throw new DomainException('Нет полного ответа 1С, задача №'.$task->id);
            }
            $data[$name] = $part['json']['value'];
        }

        return $data;
    }
}
