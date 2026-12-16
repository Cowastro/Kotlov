<?php

namespace App\Services\ProductLabels;

use App\Models\ProductLabelBatch;
use DomainException;
use Dompdf\Dompdf;
use Dompdf\Options;

final class LabelPdf
{
    private function engine(): Dompdf
    {
        $o = new Options;
        $o->set('defaultFont', 'DejaVu Sans');
        $o->set('isRemoteEnabled', false);

        return new Dompdf($o);
    }

    public function textLines(array $line, string $format, array $barcode): array
    {
        $width = $format === '40x42' ? 37 : 66;
        $size = $format === '40x42' ? 5.5 : 8;
        $pdf = $this->engine();
        $metrics = $pdf->getFontMetrics();
        $font = $metrics->getFont('DejaVu Sans', 'normal');
        $bold = $metrics->getFont('DejaVu Sans', 'bold');
        $result = [];
        $variant = $line['variant'] !== '' && ! str_contains($line['name'], $line['variant']) ? $line['variant'] : '';
        foreach (array_merge([$line['name'], $variant, $line['article']], $line['marking']['lines'] ?? []) as $textIndex => $text) {
            $measureFont = $textIndex === 0 ? $bold : $font;
            $current = '';
            foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $candidate = $current === '' ? $word : $current.' '.$word;
                if ($metrics->getTextWidth($candidate, $measureFont, $size) <= $width * 72 / 25.4) {
                    $current = $candidate;

                    continue;
                }
                if ($current !== '') {
                    $result[] = $current;
                    $current = '';
                }
                foreach (mb_str_split($word) as $char) {
                    if ($metrics->getTextWidth($current.$char, $measureFont, $size) > $width * 72 / 25.4) {
                        $result[] = $current;
                        $current = '';
                    }
                    $current .= $char;
                }
            }
            if ($current !== '') {
                $result[] = $current;
            }
        }
        $available = ($format === '40x42' ? 42 : 100) - 3 - $barcode['height'] - 5 * $barcode['x'] - 3.5;
        if (count($result) * $size * 1.25 * 25.4 / 72 > $available) {
            throw new DomainException($format === '40x42' ? 'Текст и обязательные сведения не помещаются без уменьшения штрихкода. Выберите 70 × 100 мм.' : 'Обязательные сведения не помещаются в 70 × 100 мм. Уточните состав текста по документу; печать с наложением запрещена.');
        }

        return $result;
    }

    public function render(ProductLabelBatch $batch): string
    {
        $format = $batch->format;
        $w = $format === '40x42' ? 40 : 70;
        $h = $format === '40x42' ? 42 : 100;
        $pdf = $this->engine();
        $pdf->setPaper([0, 0, $w * 72 / 25.4, $h * 72 / 25.4]);
        $pages = [];
        foreach ($batch->lines as $l) {
            for ($i = 0; $i < $l['quantity']; $i++) {
                $pages[] = $l;
            }
        }
        $pdf->loadHtml(view('pdf.product-labels', ['pages' => $pages, 'w' => $w, 'h' => $h, 'size' => $w === 40 ? 5.5 : 8])->render(), 'UTF-8');
        $pdf->render();

        return $pdf->output();
    }
}
