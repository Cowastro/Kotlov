<?php

namespace App\Services\CommercialDocuments;

use App\Models\CommercialDocument;
use App\Models\CommercialDocumentItem;
use App\Models\IntegrationProduct;
use App\Models\OneCAgentTask;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Explicitly reviewed accounting units/prices; catalogue and source order are never rewritten. */
final class InvoiceAccounting
{
    public function editable(CommercialDocument $document): bool
    {
        return $document->type === 'invoice' && $document->currency === 'BYN' && $document->status === 'draft' && ! $document->onec_invoice_guid
            && ! $document->sent_at && ! $document->accepted_at && ! $this->hasExport($document);
    }

    public function hasExport(CommercialDocument $document): bool
    {
        return OneCAgentTask::query()->whereMorphedTo('subject', $document)
            ->where('type', 'onec_order')->exists();
    }

    public function linkedOrderLabel(CommercialDocument $document): string
    {
        return trim((string) $document->onec_invoice_number) ?: 'Без номера · '.$document->onec_invoice_guid;
    }

    public function exportStatus(CommercialDocument $document): string
    {
        if ($document->onec_invoice_guid) {
            return $this->linkedOrderLabel($document).' · '.$this->reconciliationStatus($document);
        }
        $task = OneCAgentTask::query()->whereMorphedTo('subject', $document)->where('type', 'onec_order')->latest('id')->first();

        return $task ? $task->statusLabel().' · задача №'.$task->id : match (true) {
            $document->calculation_method === InvoiceCalculator::METHOD => 'Не связан · привяжите существующий или отправьте новый заказ',
            $document->status === 'draft' => 'Не связан · привяжите заказ или подготовьте расчёт для 1С',
            default => 'Не связан · привяжите существующий заказ или создайте новый в 1С.',
        };
    }

    private function shipmentStage(array $state): string
    {
        $registered = $state['order_state']['Состояние'] ?? '';
        if ($registered !== '') {
            return match ($registered) {
                'ВПроцессеОтгрузки' => 'В процессе отгрузки',
                'ОжидаетсяОбеспечение' => 'Ожидается обеспечение',
                default => $registered,
            };
        }
        $supply = $state['supply'] ?? [];
        $total = $supply['total'] ?? 0;
        if (($state['posted'] ?? null) === false && ($state['status'] ?? '') === 'КОбеспечению'
            && ($state['agreed'] ?? null) !== false && $total > 0) {
            if (($supply['waiting'] ?? 0) > 0) {
                return 'Ожидается обеспечение';
            }
            if (($supply['ready'] ?? 0) === $total) {
                if (! isset($supply['covered'], $state['checked_at']) || now()->subHours(3)->gte(\Illuminate\Support\Carbon::parse($state['checked_at']))) {
                    return 'Проверить остатки';
                }

                return $supply['covered'] === $total ? 'Готов к отгрузке' : 'Ожидается обеспечение';
            }
        }

        return match ($state['status'] ?? '') {
            'КОбеспечению' => 'К обеспечению',
            'НеСогласован' => 'Не согласован',
            default => $state['status'] ?? '',
        };
    }

    public function shipmentColor(CommercialDocument $document): string
    {
        $state = $document->onec_invoice_state;
        if (! isset($state['matches'])) {
            return 'gray';
        }
        if (($state['deleted'] ?? false) || ! $state['matches']) {
            return 'danger';
        }

        return match ($this->shipmentStage($state)) {
            'Готов к отгрузке' => 'success',
            'В процессе отгрузки' => 'info',
            'Ожидается обеспечение', 'Проверить остатки' => 'warning',
            default => ($state['posted'] ?? false) ? 'success' : 'warning',
        };
    }

    public function shipmentSummary(CommercialDocument $document): string
    {
        $state = $document->onec_invoice_state ?? [];
        if ($state['deleted'] ?? false) {
            return 'Помечен на удаление';
        }
        if (! isset($state['matches'])) {
            return 'Сверка ожидается';
        }
        if (! $state['matches']) {
            $issues = $state['differences'] ?? [];
            if (! $issues) {
                return 'Расхождение с 1С';
            }

            $short = explode(' · CRM ', $issues[0])[0];

            return 'Расхождение · '.$short.(count($issues) > 1 ? ' +'.(count($issues) - 1) : '');
        }

        $stage = $this->shipmentStage($state) ?: (($state['posted'] ?? false) ? 'Проведён' : 'Не проведён');
        $supply = $state['supply'] ?? [];
        $count = $stage === 'Ожидается обеспечение' ? ($supply['covered'] ?? null) : ($supply['ready'] ?? null);

        return $stage.($count !== null && ($supply['total'] ?? 0) > 0 ? ' · '.$count.'/'.$supply['total'] : '');
    }

    public function reconciliationStatus(CommercialDocument $document): string
    {
        $state = $document->onec_invoice_state;

        $register = $state['order_state'] ?? [];
        $stage = $this->shipmentStage($state ?? []);
        $supply = $state['supply'] ?? [];
        $details = match ($state['delivery'] ?? null) {
            'Самовывоз' => ' · Самовывоз',
            'ДоКлиента' => ' · Доставка до клиента',
            default => '',
        };
        if (($supply['total'] ?? 0) > 0) {
            if ($stage === 'Ожидается обеспечение' && isset($supply['covered'])) {
                $details .= ' · На складе '.$supply['covered'].' из '.$supply['total'];
            } else {
                $details .= ' · Отгрузить '.$supply['ready'].' из '.$supply['total'];
            }
            if ($supply['waiting'] && $stage !== 'Ожидается обеспечение') {
                $details .= ' · Ожидается обеспечение ('.$supply['waiting'].')';
            }
        }
        $approval = match ($state['agreed'] ?? null) {
            true => ' · согласован в 1С',
            false => ' · согласование не подтверждено в 1С',
            default => '',
        };
        $percent = $register['ПроцентОплаты'] ?? null;
        $payment = match (true) {
            is_numeric($percent) && $percent >= 100 => 'оплачен по данным 1С',
            is_numeric($percent) && $percent > 0 => 'оплачено '.$percent.'% по данным 1С',
            $document->status !== 'paid' => 'оплата не подтверждена',
            is_numeric($percent) && (float) $percent === 0.0 => 'Оплата по данным 1С: 0%',
            default => 'Нет данных об оплате из 1С',
        };

        return match (true) {
            ! isset($state['matches']) => 'сверка ожидается',
            $state['deleted'] => 'помечен на удаление',
            ! $state['matches'] => 'расхождение с 1С'.(empty($state['differences']) ? '' : ' · '.implode(' / ', $state['differences'])).$approval,
            $state['posted'] => 'проведён · суммы совпадают'.($stage ? ' · '.$stage : '').' · '.$payment.$approval.$details,
            default => 'не проведён · суммы совпадают'.($stage ? ' · '.$stage : '').$approval.$details,
        };
    }

    public function defaults(CommercialDocument $document): array
    {
        return $document->items()->get()->map(fn (CommercialDocumentItem $item): array => [
            'id' => $item->id, 'name' => $item->name, 'source' => $item->quantity.' '.$item->unit,
            'accounting_unit' => $item->accounting_unit ?: $item->unit,
            'accounting_quantity' => $item->accounting_quantity ?? $item->quantity,
            'net_unit_price' => $item->net_unit_price ?? app(InvoiceCalculator::class)->netPrice($item->unit_price, $item->vat_rate),
            'vat_rate' => $item->vat_rate, 'discount_percent' => $item->discount_percent,
            'onec_integration_product_id' => $item->onec_integration_product_id,
        ])->all();
    }

    public function save(CommercialDocument $document, array $rows, User $actor): CommercialDocument
    {
        return DB::transaction(function () use ($document, $rows, $actor): CommercialDocument {
            $document = CommercialDocument::lockForUpdate()->findOrFail($document->id);
            if (! $this->editable($document)) {
                throw new DomainException('Расчёт доступен только для неотправленного черновика без выгрузки в 1С.');
            }
            if ((float) $document->discount_total !== 0.0 || (float) $document->delivery_price !== 0.0) {
                throw new DomainException('Распределите дополнительную скидку по строкам, доставку внесите отдельной строкой. Общая скидка и доставка должны быть нулевыми.');
            }
            $items = $document->items()->lockForUpdate()->get()->keyBy('id');
            $ids = array_column($rows, 'id');
            if ($items->isEmpty() || count($ids) !== count(array_unique($ids)) || count($ids) !== $items->count()
                || array_diff($items->keys()->all(), $ids)) {
                throw new DomainException('Состав счёта изменился. Откройте расчёт заново.');
            }
            $calculator = app(InvoiceCalculator::class);
            $document->forceFill(['calculation_method' => InvoiceCalculator::METHOD])->saveQuietly();
            foreach ($rows as $row) {
                Validator::make($row, ['accounting_unit' => 'required|string|max:32',
                    'accounting_quantity' => 'required|numeric|min:0.001|max:999999999.999',
                    'net_unit_price' => 'required|numeric|min:0|max:999999999.99',
                    'discount_percent' => 'required|numeric|min:0|max:100', 'vat_rate' => 'required|numeric|min:0|max:100',
                ])->validate();
                $mapping = filled($row['onec_integration_product_id'] ?? null) ? IntegrationProduct::query()
                    ->whereHas('source', fn ($query) => $query->where('code', 'onec'))
                    ->where(fn ($query) => $query->whereNull('match_status')->orWhere('match_status', '!=', 'ignored'))
                    ->find($row['onec_integration_product_id']) : null;
                if (filled($row['onec_integration_product_id'] ?? null) && ! $mapping) {
                    throw new DomainException('Выбранная номенклатура 1С недоступна.');
                }
                $amounts = $calculator->line($row['accounting_quantity'], $row['net_unit_price'], $row['vat_rate'], $row['discount_percent']);
                $items[$row['id']]->forceFill([
                    'accounting_unit' => trim($row['accounting_unit']), 'accounting_quantity' => $amounts['quantity'],
                    'net_unit_price' => $amounts['net_unit_price'], 'discount_percent' => $amounts['discount_percent'],
                    'vat_rate' => $amounts['vat_rate'], 'net_total' => $amounts['net_total'],
                    'vat_amount' => $amounts['vat_amount'], 'line_total' => $amounts['line_total'],
                    'onec_integration_product_id' => $mapping?->id,
                ])->saveQuietly();
            }
            $document->recalculate();
            $history = $document->contact_history ?? [];
            $history[] = ['contacted_at' => now()->toIso8601String(), 'user_id' => $actor->id, 'user_name' => $actor->name, 'result' => 'invoice_calculated',
                'note' => 'Расчёт по строкам без НДС: '.$document->net_total.' + НДС '.$document->vat_total.' = '.$document->total.' '.$document->currency];
            $document->forceFill(['contact_history' => array_slice($history, -100)])->saveQuietly();

            return $document->fresh('items');
        });
    }
}
