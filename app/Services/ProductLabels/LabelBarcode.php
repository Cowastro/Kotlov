<?php

namespace App\Services\ProductLabels;

use DomainException;

/** EAN encodes an existing verified GTIN; it never creates or repairs one. */
final class LabelBarcode
{
    private const L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];

    private const G = ['0100111', '0110011', '0011011', '0100001', '0011101', '0111001', '0000101', '0010001', '0001001', '0010111'];

    private const PARITY = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];

    public function layout(string $code, string $type, int $dpi, string $format): array
    {
        if (! in_array($dpi, [203, 300, 600], true) || ! in_array($format, ['40x42', '70x100'], true)) {
            throw new DomainException('Неизвестный формат или разрешение принтера.');
        }
        if (! in_array($type, ['EAN13', 'EAN8'], true)) {
            throw new DomainException('Тип штрихкода не поддержан. Нужен исходный тип и отдельный проверенный шаблон; преобразования в EAN нет.');
        }
        $n = $type === 'EAN13' ? 13 : 8;
        if (! preg_match('/^\d{'.$n.'}$/D', $code)) {
            throw new DomainException('Отсутствует или невалиден штрихкод.');
        }
        $sum = 0;
        for ($i = $n - 2,$j = 0; $i >= 0; $i--,$j++) {
            $sum += (int) $code[$i] * ($j % 2 === 0 ? 3 : 1);
        }
        if ((10 - $sum % 10) % 10 !== (int) $code[$n - 1]) {
            throw new DomainException('Неверная контрольная цифра штрихкода.');
        }
        $bits = '101';
        $left = $n === 13 ? 11 : 7;
        $right = 7;
        if ($n === 13) {
            for ($i = 1; $i <= 6; $i++) {
                $bits .= (self::PARITY[(int) $code[0]][$i - 1] === 'L' ? self::L : self::G)[(int) $code[$i]];
            } $start = 7;
        } else {
            for ($i = 0; $i < 4; $i++) {
                $bits .= self::L[(int) $code[$i]];
            }$start = 4;
        }
        $bits .= '01010';
        for ($i = $start; $i < $n; $i++) {
            $bits .= strtr(self::L[(int) $code[$i]], '01', '10');
        }$bits .= '101';
        $dots = (int) ceil(.264 * $dpi / 25.4);
        $x = $dots * 25.4 / $dpi;
        $width = (strlen($bits) + $left + $right) * $x;
        $paper = $format === '40x42' ? 40 : 70;
        if ($width > $paper - 1.5) {
            throw new DomainException('Штрихкод с полями занимает '.round($width, 2).' мм при '.$dpi.' dpi. Выберите 70 × 100 мм или другой принтер. Уменьшение запрещено.');
        }
        $height = ($n === 13 ? 69.24 : 55.23) * $x;

        return compact('code', 'type', 'bits', 'left', 'right', 'dots', 'x', 'width', 'height', 'dpi');
    }
}
