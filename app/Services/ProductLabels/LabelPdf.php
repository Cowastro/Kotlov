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

    /** Supplementary compact layout for a reviewed document line only. */
    public function compact(array $line, array &$layout, ?array $p): ?array
    {
        if (! empty($p['await_exact_barcode'])) {
            $p = app(LabelParties::class)->resolved($p, $line);
        }
        $c = $p['compact'] ?? null;
        if (! $c || $line['item_key'] !== $p['item'] || $line['line_key'] !== $p['line'] ||
            $line['name'] !== $p['name'] || $line['article'] !== $p['article'] ||
            $layout['code'] !== $p['code'] || $layout['type'] !== 'EAN13' ||
            ! empty($line['marking']['lines']) || $line['variant'] !== '' ||
            ! str_contains($line['marking']['document'] ?? '', ' · Контрагенты, Организации 1С · ')) {
            return null;
        }
        if (! str_ends_with($line['marking']['document'], substr(hash('sha256', json_encode($p)), 0, 16))) {
            throw new DomainException('Настройки печати изменились. Обновите данные из 1С.');
        }
        $f = $line['marking']['fields'];
        foreach (['manufacturer' => 'maker_name', 'importer' => 'seller_name', 'country' => 'country',
            'manufacturer_address' => 'address_raw', 'importer_address' => 'office_raw'] as $key => $expected) {
            if ($f[$key] !== $c[$expected]) {
                throw new DomainException('Изменились реквизиты. Сверьте короткое обозначение для малой этикетки.');
            }
        }
        $text = [$c['title'], $c['spec'], $line['article'], $c['factory'], $c['address'],
            'ИНН '.$f['manufacturer_tax_id'].' · '.($f['warranty'] === '12 мес. (продавец)' ? 'Гар. продавца 12 мес.' : 'Гарантия '.$f['warranty']), $c['seller'], $c['office'],
            'УНП '.$f['importer_tax_id'].' · '.$f['importer_contacts'], $f['purpose']];
        $metrics = $this->engine()->getFontMetrics();
        $tops = [1, 4.6, 6.65, 10.45, 12.85, 15, 17.8, 20.2, 22.35, 25.15];
        $sizes = [7.3, 5, 6.5, 5.3, 4.8, 5.2, 5.3, 5.3, 5.3, 5.3];
        foreach ($text as $i => $value) {
            $bold = in_array($i, [0, 2, 3, 6], true);
            $font = $metrics->getFont('DejaVu Sans', $bold ? 'bold' : 'normal');
            $size = $sizes[$i];
            while ($metrics->getTextWidth($value, $font, $size) > 37.4 * 72 / 25.4) {
                $size = round($size - .1, 1);
                if ($size < 4.1) {
                    throw new DomainException('Текст не помещается на малой этикетке. Выберите 70 × 100 мм.');
                }
            }
            $layout['styles'][] = [$tops[$i], $size, $bold ? 'bold' : 'normal'];
        }
        $layout['height'] = 9.6;
        $layout['digits'] = substr($layout['code'], 0, 1).' '.substr($layout['code'], 1, 6).' '.substr($layout['code'], 7);

        return $text;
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
