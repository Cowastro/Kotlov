<?php

namespace App\Services\Marketplaces\Ozon;

use App\Models\Product;
use App\Services\Shipping\EvropochtaPackaging;

/** Weight and packed volume of a chimney part: from the card, or a volume estimate by the sizes in its name. */
class ChimneyParcel
{
    public const PACKED = 'packed';

    public const SPECS = 'specs';

    public const ESTIMATE = 'estimate';

    /** Room for the packing, added to every side, in millimetres. */
    private const PACKING_MM = 20;

    public function __construct(private readonly EvropochtaPackaging $packaging) {}

    /** @return array{weight: ?float, litres: ?float, source: ?string} weight in kg */
    public function of(Product $product): array
    {
        $parcel = $product->shipping_parcel ?? [];
        $sides = array_map(fn (string $side): float => (float) ($parcel[$side] ?? 0), ['length', 'width', 'height']);
        $measured = $this->packaging->measurements($product);
        $weight = (float) ($parcel['weight'] ?? 0) ?: (float) ($measured['item_weight'] ?? 0) ?: (float) $product->weight ?: self::weightFromSpecs($product);

        if (min($sides) > 0) {
            return ['weight' => $weight ?: null, 'litres' => self::litres(...array_map(fn (float $cm): float => $cm * 10, $sides)), 'source' => self::PACKED];
        }
        if ($measured !== null) {
            return ['weight' => $weight ?: null, 'litres' => self::litres(...array_map(fn (float $cm): float => $cm * 10 + self::PACKING_MM, $measured['item_dimensions'])), 'source' => self::SPECS];
        }
        $sides = self::sidesFromName((string) $product->name);

        return ['weight' => $weight ?: null, 'litres' => $sides ? self::litres(...$sides) : null, 'source' => $sides ? self::ESTIMATE : null];
    }

    /** Outer diameter of the part in millimetres: the larger one of «120/180», the upper one of «280-310». */
    public static function outerDiameter(string $name): ?int
    {
        if (! preg_match('/(?:[Øø⌀Фф]|(?<![\pL\d])[DdДд])\s*(\d{2,3}(?:\s*[\/-]\s*\d{2,3})*)/u', $name, $match)
            // «Труба ТермоВент … 115/150/210» has no diameter sign.
            && ! preg_match('/(?<![\d.,\/])(\d{2,3}(?:\/\d{2,3})+)(?![\d.,])/u', $name, $match)) {
            return null;
        }
        preg_match_all('/\d{2,3}/', $match[1], $numbers);

        return max(array_map('intval', $numbers[0]));
    }

    public static function length(string $name): ?int
    {
        // «L300-450» is a telescopic pipe: it travels folded.
        return preg_match('/(?<![\pL\d])L\s*=?\s*(\d{3,4})(?!\d)/u', $name, $match) ? (int) $match[1] : null;
    }

    public static function isPipe(string $name): bool
    {
        return preg_match('/^(?:Теплов и Сухов\s+)?Труба(?!\pL)/ui', trim($name)) === 1;
    }

    /** @return array{0: float, 1: float, 2: float}|null */
    public static function sidesFromName(string $name): ?array
    {
        $pack = self::PACKING_MM;
        // A plate says its own size: «ППУ-Р 500х500», «Лист 480 х 965».
        if (preg_match('/(?<!\d)(\d{3,4})\s*[xх×*]\s*(\d{3,4})(?!\d)/ui', $name, $match)) {
            return [(float) $match[1] + $pack, (float) $match[2] + $pack, 60.0];
        }
        $diameter = self::outerDiameter($name);
        // A tank, a stone net or a whole set is much larger than the pipe it is put on.
        if ($diameter === null || preg_match('/(?<!\pL)бак(?!\pL)|сетка|конвектор|комплект дымохода/ui', $name)) {
            return null;
        }
        if (self::isPipe($name)) {
            $length = self::length($name);

            return $length === null ? null : [(float) $length + $pack, (float) $diameter + $pack, (float) $diameter + $pack];
        }
        if (preg_match('/хомут|фартук|креплени|заглушк|лист|розет|кольцо/ui', self::withoutClamp($name))) {
            return [(float) $diameter + 40, (float) $diameter + 40, 60.0];
        }

        // Elbows, tees, adapters, dampers, caps: longer than their diameter.
        return [(float) $diameter + 170, (float) $diameter + 70, (float) $diameter + 70];
    }

    /** «Тройник …, с хомутом» is a tee, not a clamp. */
    public static function withoutClamp(string $name): string
    {
        return (string) preg_replace('/(?<!\pL)с\s+хомут\pL*/ui', '', $name);
    }

    private static function litres(float $a, float $b, float $c): float
    {
        return round($a * $b * $c / 1_000_000, 1);
    }

    private static function weightFromSpecs(Product $product): float
    {
        foreach ($product->specs ?? [] as $key => $spec) {
            $key = is_array($spec) ? (string) ($spec['key'] ?? '') : (string) $key;
            $value = is_array($spec) ? trim(($spec['value'] ?? '').' '.($spec['unit'] ?? '')) : (is_scalar($spec) ? (string) $spec : '');
            if (preg_match('/^\s*(?:вес|масса)(?!\pL)/ui', $key) && preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*(кг|г)?\.?\s*$/ui', $value, $match)) {
                $unit = mb_strtolower($match[2] ?? '') ?: (preg_match('/(?<!\pL)г(?!\pL)/ui', $key) ? 'г' : 'кг');

                return (float) str_replace(',', '.', $match[1]) * ($unit === 'г' ? 0.001 : 1);
            }
        }

        return 0.0;
    }
}
