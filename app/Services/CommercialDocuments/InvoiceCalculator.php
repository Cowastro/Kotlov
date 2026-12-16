<?php

namespace App\Services\CommercialDocuments;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;

/** Net price -> rounded net line -> rounded line VAT. No binary floats in accounting. */
final class InvoiceCalculator
{
    public const METHOD = 'net_lines_v1';

    public function decimal(mixed $value, int $scale): string
    {
        $text = str_replace(',', '.', trim((string) $value));
        if (! preg_match('/^\d+(?:\.\d+)?$/D', $text) || strlen($text) > 18) {
            throw new DomainException('Укажите неотрицательное число без разделителей тысяч.');
        }

        return (string) BigDecimal::of($text)->toScale($scale, RoundingMode::HalfUp);
    }

    public function netPrice(mixed $gross, mixed $rate): string
    {
        return (string) BigDecimal::of($this->decimal($gross, 2))
            ->multipliedBy(100)->dividedBy(BigDecimal::of($this->decimal($rate, 2))->plus(100), 2, RoundingMode::HalfUp);
    }

    public function line(mixed $quantity, mixed $price, mixed $rate, mixed $discount = 0): array
    {
        $quantity = $this->decimal($quantity, 3);
        $price = $this->decimal($price, 2);
        $rate = $this->decimal($rate, 2);
        $discount = $this->decimal($discount, 2);
        if (BigDecimal::of($quantity)->isZero() || BigDecimal::of($discount)->isGreaterThan(100) || BigDecimal::of($rate)->isGreaterThan(100)) {
            throw new DomainException('Количество должно быть больше нуля; скидка и НДС — от 0 до 100%.');
        }
        $net = BigDecimal::of($price)->multipliedBy($quantity)
            ->multipliedBy(BigDecimal::of(100)->minus($discount))->dividedBy(100, 2, RoundingMode::HalfUp);
        $vat = $net->multipliedBy($rate)->dividedBy(100, 2, RoundingMode::HalfUp);
        if ($net->plus($vat)->isGreaterThan('999999999999.99')) {
            throw new DomainException('Сумма строки превышает допустимую сумму счёта.');
        }

        return ['quantity' => $quantity, 'net_unit_price' => $price, 'vat_rate' => $rate, 'discount_percent' => $discount,
            'net_total' => (string) $net, 'vat_amount' => (string) $vat, 'line_total' => (string) $net->plus($vat)];
    }

    public function totals(iterable $lines): array
    {
        $net = BigDecimal::of('0.00');
        $vat = BigDecimal::of('0.00');
        foreach ($lines as $line) {
            $net = $net->plus($line['net_total']);
            $vat = $vat->plus($line['vat_amount']);
        }
        if ($net->plus($vat)->isGreaterThan('999999999999.99')) {
            throw new DomainException('Итог превышает допустимую сумму счёта.');
        }

        return ['net_total' => (string) $net, 'vat_total' => (string) $vat, 'subtotal' => (string) $net->plus($vat), 'total' => (string) $net->plus($vat)];
    }
}
