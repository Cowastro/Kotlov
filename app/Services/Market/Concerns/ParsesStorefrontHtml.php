<?php

namespace App\Services\Market\Concerns;

use App\Models\MarketPriceObservation;
use App\Models\MarketPriceSource;
use App\Models\Product;
use DOMDocument;
use DOMXPath;

trait ParsesStorefrontHtml
{
    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    /** «4 233 руб.», «1&nbsp;890,50 BYN», «54.43» → 4233.0 / 1890.5 / 54.43 */
    private function parsePrice(?string $text): ?float
    {
        $text = str_replace(["\u{00A0}", "\u{202F}", ' '], '', (string) $text);
        if (! preg_match('/(\d+(?:[.,]\d{1,2})?)/u', $text, $match)) {
            return null;
        }
        $price = (float) str_replace(',', '.', $match[1]);

        return $price > 0 ? $price : null;
    }

    private function availabilityFrom(?string $text): string
    {
        $text = mb_strtolower(trim((string) $text));

        return match (true) {
            $text === '' => 'unknown',
            str_contains($text, 'instock') || str_contains($text, 'в наличии') || str_contains($text, 'есть') => 'in_stock',
            str_contains($text, 'нет в наличии') || str_contains($text, 'outofstock') => 'out_of_stock',
            str_contains($text, 'заказ') || str_contains($text, 'preorder') || str_contains($text, 'backorder') => 'order',
            default => 'unknown',
        };
    }

    /**
     * A manager's earlier verdict on this exact competitor page and card sticks: a confirmed pair stays confirmed,
     * a rejected pair is never recorded again.
     *
     * @return 'confirmed'|'rejected'|null
     */
    private function previousVerdict(MarketPriceSource $source, Product $product, string $url): ?string
    {
        $hash = hash('sha256', MarketPriceObservation::canonicalUrl($url));
        $previous = MarketPriceObservation::query()
            ->where('market_price_source_id', $source->id)
            ->where('product_id', $product->id)
            ->where('url_hash', $hash)
            ->latest('observed_at')
            ->first(['is_confirmed', 'validation_flags']);
        if (! $previous) {
            return null;
        }
        if (in_array('rejected_match', (array) $previous->validation_flags, true)) {
            return 'rejected';
        }

        return $previous->is_confirmed ? 'confirmed' : null;
    }
}
