<?php

namespace App\Services\CommercialDocuments;

use App\Models\CommercialDocument;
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
