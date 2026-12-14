<?php

namespace App\Services;

/** Paired, source-attested points only. Q: m³/h, H: m of water. */
final class PumpDutyPoint
{
    public const LABELS = ['passes' => 'Проходит при заданном Q', 'insufficient' => 'Не хватает напора', 'outside' => 'Вне диапазона кривой', 'unknown' => 'Нет достоверной кривой'];

    public static function flow(float $value, string $unit): float
    {
        return $unit === 'lmin' ? $value * .06 : $value;
    }

    public static function head(float $value, string $unit): float
    {
        return $unit === 'bar' ? $value * 100000 / (1000 * 9.80665) : $value;
    }

    public static function evaluate(?array $points, float $q, float $required, float $uncertainty = 0): array
    {
        $uncertainty = max(0, $uncertainty);
        $result = ['status' => 'unknown', 'head' => null, 'margin' => null, 'boundary' => false, 'excess' => false, 'uncertainty' => $uncertainty, 'uncertain' => false];
        if (! self::valid($points)) {
            return $result;
        }
        $first = $points[0][0];
        $last = $points[array_key_last($points)][0];
        if ($q < $first || $q > $last) {
            return array_replace($result, ['status' => 'outside']);
        }
        foreach (array_slice($points, 1, null, true) as $i => $point) {
            if ($q <= $point[0]) {
                [$x, $y] = $points[$i - 1];
                $h = $y + ($point[1] - $y) * ($q - $x) / ($point[0] - $x);
                $margin = $h - $required;

                $uncertain = $uncertainty > 0 && abs($margin) <= $uncertainty + .000001;

                return ['status' => $uncertain ? 'unknown' : ($margin >= -0.000001 ? 'passes' : 'insufficient'), 'head' => round($h, 3), 'margin' => round($margin, 3), 'boundary' => min($q - $first, $last - $q) <= ($last - $first) * .05, 'excess' => $margin > max(10, $required * .25), 'uncertainty' => $uncertainty, 'uncertain' => $uncertain];
            }
        }

        return $result;
    }

    public static function valid(?array $points): bool
    {
        if (! $points || ! array_is_list($points) || count($points) < 2 || count($points) > 500) {
            return false;
        }
        $previous = -1;
        foreach ($points as $point) {
            if (! is_array($point) || ! array_is_list($point) || count($point) !== 2 || ! is_numeric($point[0] ?? null) || ! is_numeric($point[1] ?? null)
                || ! is_finite((float) $point[0]) || ! is_finite((float) $point[1]) || $point[0] < 0 || $point[0] <= $previous || $point[1] < 0) {
                return false;
            }
            $previous = (float) $point[0];
        }

        return true;
    }
}
