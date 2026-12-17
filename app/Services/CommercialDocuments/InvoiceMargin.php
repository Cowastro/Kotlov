<?php

namespace App\Services\CommercialDocuments;

use App\Models\CommercialDocument;
use App\Models\IntegrationProduct;
use App\Models\OneCItem;
use App\Services\Integrations\OneCBridge\OneCReferences;

final class InvoiceMargin
{
    public function report(CommercialDocument $invoice): array
    {
        $state = $invoice->onec_invoice_state ?? [];
        $items = $invoice->items;
        $ids = $state['item_ids'] ?? $items->pluck('id')->all();
        $lines = $state['expected']['Товары'] ?? [];
        $refs = IntegrationProduct::whereHas('source', fn ($q) => $q->where('code', 'onec'))
            ->whereIn('id', $items->pluck('onec_integration_product_id')->filter())->pluck('external_id', 'id');
        $cards = OneCItem::whereIn('ref_key', array_merge(array_column($lines, 'Номенклатура_Key'), $refs->values()->all()))
            ->where('deletion_mark', false)->get()->keyBy('ref_key');
        $rows = [];
        $net = $cost = 0;
        $known = 0;
        foreach ($items as $item) {
            $index = array_search($item->id, $ids, true);
            $line = $index === false ? [] : ($lines[$index] ?? []);
            $key = $refs->get($item->onec_integration_product_id);
            if (isset($state['item_ids'])) {
                $key = $line['Номенклатура_Key'] ?? null;
            } elseif ($key && $line && $key !== ($line['Номенклатура_Key'] ?? null)) {
                $line = [];
            }
            $card = $cards->get($key);
            $qty = $line['Количество'] ?? $item->accounting_quantity;
            $sale = $line['Сумма'] ?? $item->net_total;
            $usable = $card && $card->cost_net > 0 && $sale > 0 && $qty > 0 && $invoice->currency === 'BYN'
                && ! ($state['deleted'] ?? false) && ($state['matches'] ?? true)
                && ($line['Характеристика_Key'] ?? OneCReferences::ZERO) === OneCReferences::ZERO
                && ($line['Упаковка_Key'] ?? OneCReferences::ZERO) === OneCReferences::ZERO;
            $amount = $usable ? (int) round($card->cost_net * $qty * 100) : null;
            $revenue = (int) round($sale * 100);
            if ($usable) {
                $cost += $amount;
                $net += $revenue;
                $known++;
            }
            $rows[$item->id] = ['card' => $card, 'qty' => $qty, 'sale' => $sale, 'cost' => $amount,
                'unit_price' => $line['Цена'] ?? $item->net_unit_price,
                'vat' => $line['СуммаНДС'] ?? $item->vat_amount,
                'gross' => $line['СуммаСНДС'] ?? null,
                'margin' => $usable ? $revenue - $amount : null];
        }

        return compact('rows', 'known', 'net', 'cost') + ['complete' => $known === $items->count() && $net > 0];
    }
}
