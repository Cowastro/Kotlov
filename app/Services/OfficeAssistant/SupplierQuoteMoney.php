<?php

namespace App\Services\OfficeAssistant;

use App\Models\User;
use App\Services\Pricing\CurrencyPriceConverter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

final class SupplierQuoteMoney
{
    public function parse(string $amount, ?string $currencyText, int $messageId): array
    {
        $amount = str_replace(',', '.', trim($amount));
        $text = trim((string) $currencyText);
        preg_match('/^([A-Z]{3})(?:\s+(с\s+НДС|без\s+НДС))?$/iu', $text, $match);
        $currency = isset($match[1]) ? strtoupper($match[1]) : null;
        $exclusive = isset($match[2]) && preg_match('/без/iu', $match[2]);
        $native = ! $exclusive && $currency === 'BYN' && is_numeric($amount) && is_finite((float) $amount) && (float) $amount > 0;

        return [
            'money_schema' => 1, 'original_amount' => $amount, 'original_currency' => $currency,
            'currency_text' => $text, 'amount_kind' => 'unit_price', 'source_message_id' => $messageId,
            'cost_byn_gross' => $native ? CurrencyPriceConverter::convertToByn($amount, 'BYN', 1) : null,
            'conversion' => ['state' => $native ? 'native_byn' : 'review'],
            'money_issue' => $exclusive ? 'final_price_required' : ($native ? null : (! $currency ? 'currency_required' : (! in_array($currency, CurrencyPriceConverter::SUPPORTED_CURRENCIES, true) ? 'currency_unsupported' : 'exchange_rate_required'))),
        ];
    }

    /** Explicit final unit amount in BYN and its rate must agree; no global supplier rate is inferred. */
    public function approve(array $quote, float $rate, float $byn, string $evidence, User $actor): array
    {
        Validator::make(['rate' => $rate, 'byn' => $byn, 'evidence' => $evidence], [
            'rate' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'byn' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'evidence' => ['required', 'string', 'min:5', 'max:500'],
        ])->validate();
        $currency = $quote['original_currency'] ?? null;
        if (! $actor->is_active || ! $actor->isManager() || ! $currency
            || ! in_array($currency, CurrencyPriceConverter::SUPPORTED_CURRENCIES, true)
            || ($quote['money_issue'] ?? null) === 'final_price_required'
            || ! is_numeric($quote['original_amount'] ?? null) || ! is_finite((float) $quote['original_amount']) || (float) $quote['original_amount'] <= 0
            || ! is_finite($rate) || ! is_finite($byn)) {
            throw new RuntimeException('Не подтверждены исходная сумма, валюта или полномочия.');
        }
        $calculated = CurrencyPriceConverter::convertToByn($quote['original_amount'], $currency, $rate);
        if ($calculated === null || abs($calculated - $byn) > 0.00001 || ($currency === 'BYN' && $rate !== 1.0)) {
            throw new RuntimeException('Курс и подтверждённая сумма в BYN не совпадают.');
        }
        $quote['cost_byn_gross'] = $calculated;
        $quote['money_issue'] = null;
        $quote['conversion'] = ['state' => 'approved', 'rate_to_byn' => $rate, 'amount_byn' => $calculated,
            'confirmed_by' => $actor->id, 'confirmed_at' => now()->toIso8601String(), 'evidence' => trim($evidence),
            'source_message_id' => $quote['source_message_id'],
            'original_hash' => hash('sha256', json_encode([$quote['original_amount'], $currency, $quote['source_message_id']]))];

        return $quote;
    }

    public function confirmed(array $quote): bool
    {
        // Old encrypted confirmations were produced only by the explicit BYN-with-VAT parser.
        if (! array_key_exists('money_schema', $quote)) {
            return ! array_key_exists('original_currency', $quote) && is_finite((float) ($quote['cost_byn_gross'] ?? 0)) && (float) ($quote['cost_byn_gross'] ?? 0) > 0;
        }
        $currency = $quote['original_currency'] ?? null;
        if (! $currency || ! is_numeric($quote['original_amount'] ?? null) || ! is_finite((float) $quote['original_amount'])
            || (float) $quote['original_amount'] <= 0 || ! empty($quote['money_issue'])
            || ! is_finite((float) ($quote['cost_byn_gross'] ?? 0)) || (float) ($quote['cost_byn_gross'] ?? 0) <= 0) {
            return false;
        }
        $conversion = $quote['conversion'] ?? [];
        if ($currency === 'BYN' && ($conversion['state'] ?? null) === 'native_byn') {
            return abs(round((float) $quote['original_amount'], 2) - $quote['cost_byn_gross']) < 0.00001;
        }
        if (($conversion['state'] ?? null) !== 'approved' || empty($conversion['evidence']) || empty($conversion['confirmed_at'])
            || ! in_array($currency, CurrencyPriceConverter::SUPPORTED_CURRENCIES, true)
            || ! User::whereKey($conversion['confirmed_by'] ?? 0)->where('is_active', true)->first()?->isManager()
            || ($conversion['source_message_id'] ?? null) !== ($quote['source_message_id'] ?? null)
            || ($conversion['original_hash'] ?? '') !== hash('sha256', json_encode([$quote['original_amount'], $currency, $quote['source_message_id']]))) {
            return false;
        }
        try {
            if (Carbon::parse($conversion['confirmed_at'])->isFuture() || ! is_finite((float) ($conversion['rate_to_byn'] ?? 0)) || ($conversion['rate_to_byn'] ?? 0) <= 0) {
                return false;
            }
            $calculated = CurrencyPriceConverter::convertToByn($quote['original_amount'], $currency, $conversion['rate_to_byn']);

            return $calculated !== null && abs($calculated - $quote['cost_byn_gross']) < 0.00001 && abs($calculated - ($conversion['amount_byn'] ?? -1)) < 0.00001;
        } catch (\Throwable) {
            return false;
        }
    }
}
