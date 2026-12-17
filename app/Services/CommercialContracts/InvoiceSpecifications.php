<?php

namespace App\Services\CommercialContracts;

use App\Models\CommercialContract;
use App\Models\CommercialDocument;
use App\Models\InvoiceSpecification;
use App\Services\CommercialDocuments\CommercialDocumentPdf;
use App\Services\CommercialDocuments\InvoiceCalculator;
use DomainException;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;

final class InvoiceSpecifications
{
    public function contracts(CommercialDocument $invoice)
    {
        return $invoice->availableContracts()->whereNotNull('crm_counterparty_id')
            ->whereIn('status', ['generated', 'signed', 'sent'])
            ->whereDate('contract_date', '<=', $invoice->issued_at ?? today())
            ->where(function ($q) use ($invoice) {
                $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', $invoice->issued_at ?? today())
                    ->orWhere('terms_snapshot->auto_renew', true);
            });
    }

    public function create(CommercialDocument $invoice, int $contractId): InvoiceSpecification
    {
        return DB::transaction(function () use ($invoice, $contractId) {
            $doc = CommercialDocument::lockForUpdate()->findOrFail($invoice->id);
            $contract = $this->contracts($doc)->lockForUpdate()->find($contractId);
            if (! $contract || ! $doc->issued_at || $doc->type !== 'invoice' || $doc->currency !== 'BYN'
                || (($contract->seller_snapshot['unp'] ?? null) && ($contract->seller_snapshot['unp'] !== ($doc->seller_snapshot['unp'] ?? null)))) {
                throw new DomainException('Проверьте договор, стороны, валюту и дату счёта.');
            }
            $existing = $doc->specifications()->where('commercial_contract_id', $contractId)->first();
            if ($existing) {
                return $existing;
            }
            $print = app(CommercialDocumentPdf::class)->forPrint($doc);
            if ($print->calculation_method !== InvoiceCalculator::METHOD || $print->items->isEmpty()
                || (float) $doc->discount_total || (float) $doc->delivery_price
                || ($doc->onec_invoice_state['matches'] ?? true) === false) {
                throw new DomainException('Сначала сверьте расчёт счёта по строкам и данные 1С.');
            }
            $number = 1 + InvoiceSpecification::where('commercial_contract_id', $contractId)->max('number');

            return $doc->specifications()->create([
                'commercial_contract_id' => $contractId, 'number' => $number, 'issued_at' => $doc->issued_at,
                'snapshot' => $this->snapshot($print, $contract),
            ]);
        });
    }

    private function snapshot(CommercialDocument $print, CommercialContract $contract): array
    {
        $money = fn ($value) => number_format((float) $value, 2, ',', ' ');
        $rows = [];
        $net = $vat = 0;
        foreach ($print->items as $item) {
            $n = (int) round($item->net_total * 100);
            $v = (int) round($item->vat_amount * 100);
            if ($n + $v !== (int) round($item->line_total * 100) || ! $item->accounting_unit
                || $item->accounting_quantity <= 0 || $item->net_unit_price === null || $item->vat_amount === null) {
                throw new DomainException('Проверьте строку «'.$item->name.'».');
            }
            $net += $n;
            $vat += $v;
            $rows[] = [count($rows) + 1, $item->name, $item->accounting_unit,
                rtrim(rtrim(number_format($item->accounting_quantity, 3, ',', ''), '0'), ','),
                $money($item->net_unit_price), $money($item->net_total), str_replace('.', ',', (string) (float) $item->vat_rate),
                $money($item->vat_amount), $money($item->line_total)];
        }
        if ($net + $vat !== (int) round($print->total * 100) || $vat !== (int) round($print->vat_total * 100)
            || $net !== (int) round($print->net_total * 100)) {
            throw new DomainException('Итог строк не совпадает со счётом.');
        }
        $seller = $contract->seller_snapshot ?: $print->seller_snapshot;
        $buyer = $contract->buyer_snapshot;

        return [
            'contract' => $contract->number, 'date' => $contract->contract_date->format('d.m.Y'),
            'invoice' => $print->number,
            'terms' => array_intersect_key($contract->terms_snapshot ?? [], array_flip(['payment_type', 'prepayment_percent', 'delivery_method'])),
            'seller' => $seller['short_name'] ?? $seller['name'] ?? $print->seller_snapshot['name'] ?? '',
            'buyer' => $buyer['name'] ?? $print->client_company,
            'sellerSign' => $seller['director'] ?? '', 'buyerSign' => $buyer['signature'] ?? '',
            'rows' => $rows, 'net' => $money($print->net_total), 'vat' => $money($print->vat_total),
            'total' => $money($print->total),
        ];
    }

    public function render(InvoiceSpecification $spec, string $format): string
    {
        $data = $spec->snapshot;
        $data['title'] = 'СПЕЦИФИКАЦИЯ № '.$spec->number.' от '.$spec->issued_at->format('d.m.Y');
        $data['subtitle'] = 'к договору поставки № '.$data['contract'].' от '.$data['date'];
        $data['head'] = ['№', 'Наименование товара', 'Ед.', 'Кол-во', 'Цена без НДС', 'Сумма без НДС', 'НДС, %', 'НДС', 'Сумма с НДС'];
        $data['widths'] = [4, 33, 5, 8, 10, 11, 6, 10, 13];
        $data['summary'] = 'Без НДС   '.$data['net'].'     +     НДС   '.$data['vat'].'     =     Итого   '.$data['total'].' BYN';
        // Older snapshots predate the terms field. Only use their own framework agreement.
        $terms = $data['terms'] ?? CommercialContract::find($spec->commercial_contract_id)?->terms_snapshot ?? [];
        $data['note'] = implode(' ', array_filter([
            ($terms['payment_type'] ?? null) === 'prepayment' && (float) ($terms['prepayment_percent'] ?? 0) === 100.0
                ? '100% предоплата.' : null,
            ($terms['delivery_method'] ?? null) === 'pickup' ? 'Самовывоз.' : null,
        ]));
        $data['signatures'] = 'Поставщик  ______________  '.$data['sellerSign'].'             Покупатель  ______________  '.$data['buyerSign'];
        if ($format === 'docx') {
            return app(CommercialContractGenerator::class)->packageDocx(trim(view('pdf.specification-word', $data)->render()));
        }
        $pdf = new Dompdf;
        $pdf->setPaper('A4');
        $pdf->loadHtml(view('pdf.specification', $data)->render(), 'UTF-8');
        $pdf->render();

        return $pdf->output();
    }
}
