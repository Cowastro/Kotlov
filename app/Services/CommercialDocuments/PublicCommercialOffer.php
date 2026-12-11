<?php

namespace App\Services\CommercialDocuments;

use App\Models\CommercialDocument;
use App\Models\Product;
use App\Models\SupplierProduct;
use App\Support\ProductCanonicalUrl;
use Dompdf\Dompdf;
use Dompdf\Options;

/** An allowlisted projection shared by the public screen and its separate PDF. */
final class PublicCommercialOffer
{
    public function data(CommercialDocument $document): array
    {
        $document->loadMissing('items.product.category');
        $private = collect($document->getAttributes())->filter(fn ($v, $k) => str_starts_with($k, 'client_') && is_string($v) && mb_strlen(trim($v)) >= 4)->values()->all();
        $clean = function (?string $value) use ($private): string {
            $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            foreach ($private as $secret) {
                $text = preg_replace('/'.preg_quote(trim($secret), '/').'/iu', '[скрыто]', $text);
            }
            $text = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '[скрыто]', $text);
            $text = preg_replace('/(?:\+375|8[\s(.-]*0)[\s().-]*\d(?:[\s().-]*\d){8}/u', '[скрыто]', $text);

            return trim($text);
        };

        return [
            'number' => $clean($document->number), 'issued_at' => $document->issued_at?->format('d.m.Y'),
            'valid_until' => $document->valid_until?->format('d.m.Y'), 'currency' => $clean($document->currency),
            'subtotal' => $document->subtotal, 'discount_total' => $document->discount_total,
            'delivery_price' => $document->delivery_price, 'total' => $document->total,
            'items' => $document->items->map(fn ($item) => [
                'name' => $clean($item->name), 'sku' => $clean($item->sku), 'unit' => $clean($item->unit),
                'quantity' => $item->quantity, 'unit_price' => $item->unit_price, 'line_total' => $item->line_total,
                'catalog_url' => $item->product ? ProductCanonicalUrl::publicUrl($item->product) : null,
            ])->all(),
        ];
    }

    /** Live public catalogue details belong to the screen, never the printed offer. */
    public function screenData(CommercialDocument $document): array
    {
        $offer = $this->data($document);
        $document->loadMissing([
            'items.product.supplierProducts.supplier.latestChannelTransition',
            'items.product.integrationProducts.source.supplier',
            'items.product.purchasePriceSources.supplier',
        ]);
        $quantities = $document->items->groupBy(fn ($item) => $item->product_id.'|'.$this->unit($item->unit))
            ->map(fn ($items) => (float) $items->sum('quantity'));
        foreach ($document->items->values() as $index => $item) {
            $product = $item->product;
            $image = $product && $product->imagePaths() !== [] ? $product->imageUrl() : null;
            // Catalogue image paths may be relative or HTTP(S); never emit another URL scheme.
            if ($image && (! preg_match('~^(https?://|/(?!/))~i', $image)
                || preg_match('~^(?!https?://)[a-z][a-z0-9+.-]*:~i', $product->imagePaths()[0]))) {
                $image = null;
            }
            $quantity = $quantities[$item->product_id.'|'.$this->unit($item->unit)];
            $status = $this->availability($product, $quantity, $item->unit);
            $offer['items'][$index] += [
                'image_url' => $image,
                'availability' => $status,
                'availability_label' => match ($status) {
                    'in_stock' => 'В наличии',
                    'preorder' => 'Под заказ',
                    'out_of_stock' => 'Нет в наличии',
                    default => 'Наличие уточняется',
                },
            ];
        }

        return $offer;
    }

    private function unit(?string $unit): string
    {
        return rtrim(mb_strtolower(trim((string) $unit)), '.');
    }

    private function availability(?Product $product, float $quantity, ?string $unit): string
    {
        if (! $product) {
            return 'unknown';
        }
        // Reuse catalogue rules, restricting their input to operational channels.
        $catalogue = clone $product;
        $catalogue->setRelation('integrationProducts', $product->operationalIntegrationProducts());
        $catalogue->setRelation('supplierProducts', $product->operationalSupplierProducts()
            ->filter(fn (SupplierProduct $link) => $link->exactFileStock() === null
                && ($link->last_stock_synced_at ?? $link->last_synced_at) !== null)->values());
        if ($catalogue->effectiveAvailabilityStatus() === Product::AVAILABILITY_OUT_OF_STOCK) {
            return 'out_of_stock';
        }
        if ($quantity <= 0 || $this->unit($unit) !== $this->unit($product->unit ?: 'шт.')) {
            return 'unknown';
        }
        $status = $catalogue->publicAvailabilityStatus();
        if ($status === Product::AVAILABILITY_IN_STOCK) {
            $available = $catalogue->confirmedStockQuantity();

            return $available !== null && $available >= $quantity ? 'in_stock' : 'unknown';
        }
        if (! $catalogue->requires_price_confirmation && $catalogue->operationalSupplierProducts()
            ->contains(fn (SupplierProduct $link) => $link->stock_status === 'preorder'
                && ($link->last_stock_synced_at ?? $link->last_synced_at)?->gte(now()->subHours(SupplierProduct::STALE_AFTER_HOURS)))) {
            return 'preorder';
        }

        return 'unknown';
    }

    public function pdfHtml(CommercialDocument $document): string
    {
        return view('pdf.public-commercial-offer', ['offer' => $this->data($document)])->render();
    }

    public function pdf(CommercialDocument $document): string
    {
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $pdf = new Dompdf($options);
        $pdf->loadHtml($this->pdfHtml($document), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }
}
