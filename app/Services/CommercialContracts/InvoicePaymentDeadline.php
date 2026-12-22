<?php

namespace App\Services\CommercialContracts;

use App\Models\CommercialDocument;
use Carbon\CarbonImmutable;
use DomainException;

final class InvoicePaymentDeadline
{
    public function resolve(CommercialDocument $invoice, ?string $selectedLabel): ?CarbonImmutable
    {
        $matches = $invoice->availableContracts()
            ->whereIn('status', ['generated', 'sent', 'signed'])
            ->get()->filter(function ($contract) use ($invoice, $selectedLabel) {
                if ($selectedLabel === null) {
                    return $contract->commercial_document_id === $invoice->id;
                }

                return filled($contract->number)
                    && preg_match('/(?<![\pL\pN-])'.preg_quote($contract->number, '/').'(?![\pL\pN-])/iu', $selectedLabel);
            });
        if ($matches->count() > 1) {
            throw new DomainException('Уточните договор для расчёта срока оплаты.');
        }
        $contract = $matches->first();
        if ($contract?->template_mode !== 'standard') {
            return null;
        }
        $terms = $contract->terms_snapshot;
        if (($terms['payment_type'] ?? null) !== 'prepayment') {
            return null;
        }
        if (filled($contract->buyer_snapshot['unp'] ?? null) && $contract->buyer_snapshot['unp'] != $invoice->client_unp) {
            throw new DomainException('УНП покупателя в договоре и счёте различаются.');
        }
        $days = max(1, (int) ($terms['payment_days'] ?? 3));
        if (! $invoice->issued_at || $days > 366) {
            throw new DomainException('Проверьте дату счёта и срок предоплаты в договоре.');
        }
        $date = $invoice->issued_at->toImmutable();
        while ($days > 0) {
            $date = $date->addDay();
            if ($this->workingDay($date)) {
                $days--;
            }
        }

        return $date;
    }

    private function workingDay(CarbonImmutable $date): bool
    {
        $overrides = config('belarus_calendar.overrides', []);
        if (isset($overrides[$date->toDateString()])) {
            return $overrides[$date->toDateString()];
        }

        return $date->isWeekday()
            && ! in_array($date->format('m-d'), ['01-01', '01-02', '01-07', '03-08', '05-01', '05-09', '07-03', '11-07', '12-25'], true);
    }
}
