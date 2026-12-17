<?php

namespace App\Services\CommercialDocuments;

use App\Models\CommercialDocument;
use App\Models\CommercialDocumentPortalLink;
use App\Services\Integrations\OneCBridge\OneCInvoiceExport;
use App\Support\ProductCanonicalUrl;
use chillerlan\QRCode\QRCode;
use DomainException;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Storage;
use Throwable;

class CommercialDocumentPdf
{
    public function forPrint(CommercialDocument $document): CommercialDocument
    {
        if ($document->type !== 'invoice' || $document->calculation_method || $document->currency !== 'BYN'
            || (float) $document->delivery_price !== 0.0 || (float) $document->discount_total !== 0.0) {
            return $document;
        }

        try {
            return app(OneCInvoiceExport::class)->accountingCopy($document);
        } catch (DomainException) {
            // Preserve the issued gross invoice if its lines do not reconcile with the payable total.
            return $document;
        }
    }

    public function render(CommercialDocument $document): string
    {
        $document->loadMissing(['items.product.category', 'manager', 'sourceDocument']);
        $portalLink = $document->portalLinks()->where('access_mode', CommercialDocumentPortalLink::DEVICE)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();
        $portalUrl = $portalLink ? app(CommercialDocumentPortal::class)->url($portalLink) : null;
        $productCards = [];
        if ($document->type === 'quote') {
            foreach ($document->items as $item) {
                $url = $item->product ? ProductCanonicalUrl::publicUrl($item->product) : null;
                $qr = $url ? $this->qrDataUri($url) : null;
                if ($qr) {
                    $productCards[$item->id] = ['url' => $url, 'qr' => $qr];
                }
            }
        }
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('pdf.commercial-document', [
            'document' => $this->forPrint($document),
            'seller' => $this->sellerDetails($document),
            'logo' => $this->logoDataUri(),
            'amountWords' => $this->amountWords((float) $document->total),
            'productCards' => $productCards,
            'portalUrl' => $portalUrl,
            'portalQr' => $portalUrl ? $this->qrDataUri($portalUrl) : null,
        ])->render(), 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return $dompdf->output();
    }

    public function storeForMail(CommercialDocument $document): array
    {
        $filename = $document->type === 'invoice'
            ? 'Счет-'.$document->number.'.pdf'
            : 'Коммерческое-предложение-'.$document->number
                .((int) $document->revision_number > 1 ? '-редакция-'.$document->revision_number : '')
                .'.pdf';
        $path = 'crm-mail-attachments/commercial-documents/'.$document->id.'/'.$filename;
        Storage::disk('local')->put($path, $this->render($document));

        return ['path' => $path, 'name' => $filename];
    }

    /** @return array<string, mixed> */
    public function sellerDetails(CommercialDocument $document): array
    {
        $seller = (array) $document->seller_snapshot;
        $current = (array) config('legal.commercial_documents', []);

        foreach (['phones', 'email', 'website'] as $contactField) {
            if (! empty($current[$contactField])) {
                $seller[$contactField] = $current[$contactField];
            }
        }

        return $seller;
    }

    private function logoDataUri(): ?string
    {
        $path = public_path('img/logo-black.png');
        if (! is_file($path)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode((string) file_get_contents($path));
    }

    private function qrDataUri(string $url): ?string
    {
        if (! class_exists(QRCode::class)) {
            return null;
        }

        try {
            return (new QRCode)->render($url);
        } catch (Throwable) {
            return null;
        }
    }

    private function amountWords(float $amount): string
    {
        $rubles = (int) floor($amount);
        $kopecks = (int) round(($amount - $rubles) * 100);

        return trim($this->integerWords($rubles)).' '.str_pad((string) $kopecks, 2, '0', STR_PAD_LEFT).' коп.';
    }

    private function integerWords(int $number): string
    {
        if ($number === 0) {
            return 'ноль рублей';
        }

        $ones = ['', 'один', 'два', 'три', 'четыре', 'пять', 'шесть', 'семь', 'восемь', 'девять'];
        $teens = [10 => 'десять', 11 => 'одиннадцать', 12 => 'двенадцать', 13 => 'тринадцать', 14 => 'четырнадцать', 15 => 'пятнадцать', 16 => 'шестнадцать', 17 => 'семнадцать', 18 => 'восемнадцать', 19 => 'девятнадцать'];
        $tens = [2 => 'двадцать', 3 => 'тридцать', 4 => 'сорок', 5 => 'пятьдесят', 6 => 'шестьдесят', 7 => 'семьдесят', 8 => 'восемьдесят', 9 => 'девяносто'];
        $hundreds = [1 => 'сто', 2 => 'двести', 3 => 'триста', 4 => 'четыреста', 5 => 'пятьсот', 6 => 'шестьсот', 7 => 'семьсот', 8 => 'восемьсот', 9 => 'девятьсот'];

        $chunk = function (int $value, bool $female = false) use ($ones, $teens, $tens, $hundreds): string {
            $parts = [];
            if ($value >= 100) {
                $parts[] = $hundreds[intdiv($value, 100)];
                $value %= 100;
            }
            if ($value >= 10 && $value <= 19) {
                $parts[] = $teens[$value];
            } else {
                if ($value >= 20) {
                    $parts[] = $tens[intdiv($value, 10)];
                    $value %= 10;
                }
                if ($value > 0) {
                    $parts[] = $female && $value === 1 ? 'одна' : ($female && $value === 2 ? 'две' : $ones[$value]);
                }
            }

            return implode(' ', $parts);
        };

        $form = static function (int $value, array $forms): string {
            $lastTwo = $value % 100;
            $last = $value % 10;
            if ($lastTwo >= 11 && $lastTwo <= 19) {
                return $forms[2];
            }

            return $last === 1 ? $forms[0] : (in_array($last, [2, 3, 4], true) ? $forms[1] : $forms[2]);
        };

        $parts = [];
        $millions = intdiv($number, 1_000_000);
        if ($millions > 0) {
            $parts[] = $chunk($millions).' '.$form($millions, ['миллион', 'миллиона', 'миллионов']);
        }
        $thousands = intdiv($number % 1_000_000, 1000);
        if ($thousands > 0) {
            $parts[] = $chunk($thousands, true).' '.$form($thousands, ['тысяча', 'тысячи', 'тысяч']);
        }
        $remainder = $number % 1000;
        if ($remainder > 0) {
            $parts[] = $chunk($remainder);
        }
        $parts[] = $form($number, ['рубль', 'рубля', 'рублей']);

        return implode(' ', $parts);
    }
}
