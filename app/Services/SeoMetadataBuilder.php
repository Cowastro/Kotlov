<?php

namespace App\Services;

use App\Models\Product;

class SeoMetadataBuilder
{
    public const TITLE_LIMIT = 70;

    public const DESCRIPTION_LIMIT = 180;

    public function replaceCity(?string $text, string $cityIn): ?string
    {
        if (! filled($text)) {
            return null;
        }

        $cityName = preg_replace('/^в\s+/u', '', $cityIn);
        $text = str_replace('в %city%', $cityIn, $text);
        $text = str_replace('%city%', $cityName, $text);

        // Legacy sync jobs sometimes stored a ready-made Minsk phrase instead
        // of the %city% placeholder. Local storefronts must still receive the
        // city from their hostname, while the primary Minsk version is kept.
        if (mb_strtolower($cityIn) !== 'в минске') {
            $text = preg_replace('/\bв\s+Минске\b/ui', $cityIn, $text) ?: $text;
        }

        return $this->normalize($text);
    }

    public function productName(Product $product): string
    {
        $name = $this->normalize((string) $product->name);
        $brand = $this->normalize((string) ($product->brand?->name ?? ''));

        if ($brand === '' || mb_stripos($name, $brand) !== false) {
            return $name;
        }

        return trim($brand.' '.$name);
    }

    public function productTitle(Product $product, string $cityIn): string
    {
        if ($product->brand?->slug === 'ecokamin') {
            $name = $this->ecokaminName($product);
            foreach ([' — купить '.$cityIn, ' — цена в BYN'] as $suffix) {
                if (mb_strlen($name.$suffix) <= self::TITLE_LIMIT) {
                    return $name.$suffix;
                }
            }

            // Keep long, visually similar firebox variants distinct.
            if (mb_strlen($name) <= self::TITLE_LIMIT) {
                return $name;
            }
            $code = trim((string) $product->sku);
            $suffix = $code !== '' && mb_strlen($code) <= 16 ? ' · '.$code : '';

            return $this->truncate($name, self::TITLE_LIMIT - mb_strlen($suffix)).$suffix;
        }

        $stored = $this->replaceCity($product->meta_title, $cityIn);
        $brand = $this->normalize((string) ($product->brand?->name ?? ''));

        if ($stored && mb_strlen($stored) <= self::TITLE_LIMIT && ! $this->hasBrandSpam($stored, $brand)) {
            return $stored;
        }

        $name = $this->productName($product);
        $candidates = [
            $name.' — купить '.$cityIn.' | KOTLOV',
            $name.' — цена и доставка | KOTLOV',
            $name.' | KOTLOV',
        ];

        foreach ($candidates as $candidate) {
            if (mb_strlen($candidate) <= self::TITLE_LIMIT) {
                return $candidate;
            }
        }

        $suffix = ' | KOTLOV';

        return $this->truncate($name, self::TITLE_LIMIT - mb_strlen($suffix)).$suffix;
    }

    private function ecokaminName(Product $product): string
    {
        $name = preg_replace('/\bЭкоКамин\b/ui', 'ЭкоКамин', $this->productName($product));

        $name = preg_replace('/^ЭкоКамин (Печь-камин|Каминная топка|Топка|Камин) /ui', '$1 ЭкоКамин ', $name);

        return preg_replace('/^Каминная топка /ui', 'Топка ', $name);
    }

    public function productDescription(Product $product, string $cityIn, iterable $highlights = []): string
    {
        if ($product->brand?->slug === 'ecokamin') {
            $price = $product->hasVerifiedPublicPrice()
                ? 'Цена '.number_format((float) $product->price, 2, ',', ' ').' BYN.'
                : 'Цену уточняйте.';
            $stock = $product->publicAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK
                ? 'В наличии.' : 'Уточните наличие.';
            $delivery = in_array($product->category?->slug, ['topki', 'pechi-kaminy'], true)
                ? 'Подбор, монтаж и доставка по Беларуси.' : 'Доставка по Беларуси.';
            $suffix = ' '.$price.' '.$stock.' '.$delivery;
            $name = $this->truncate($this->ecokaminName($product), self::DESCRIPTION_LIMIT - mb_strlen($suffix) - 1);

            return rtrim($name, '.').(str_ends_with($name, '…') ? '' : '.').$suffix;
        }

        $stored = $this->replaceCity($product->meta_description, $cityIn);

        if ($stored && $product->price) {
            $currentPrice = 'Цена '.number_format((float) $product->price, 0, '.', ' ').' BYN';
            $stored = preg_replace(
                '/Цена\s+[\d\s.,]+\s*(?:руб\.?|BYN)/ui',
                $currentPrice,
                $stored
            ) ?: $stored;
        }

        $brand = $this->normalize((string) ($product->brand?->name ?? ''));

        if ($stored
            && mb_strlen($stored) <= self::DESCRIPTION_LIMIT
            && ! $this->hasBrandSpam($stored, $brand, 1)
            && ! $this->isWeakProductDescription($stored)
        ) {
            return $stored;
        }

        $description = $this->productName($product).' '.$cityIn;

        $details = collect($highlights)
            ->map(fn ($highlight) => $this->normalizeProductHighlight((string) $highlight))
            ->filter(fn (string $highlight) => $highlight !== '' && mb_strlen($highlight) <= 55)
            ->unique(fn (string $highlight) => mb_strtolower($highlight))
            ->take(2)
            ->implode(', ');

        if ($details !== '') {
            $description .= '. '
                .mb_strtoupper(mb_substr($details, 0, 1))
                .mb_substr($details, 1);
        }

        if ($product->price) {
            $description .= '. Цена '.number_format((float) $product->price, 0, '.', ' ').' BYN';
        }
        $description .= '. Доставка по Беларуси, гарантия и помощь с подбором.';

        return $this->truncate($description, self::DESCRIPTION_LIMIT);
    }

    public function title(?string $preferred, string $fallback): string
    {
        $title = $this->normalize((string) ($preferred ?: $fallback));

        if (mb_strlen($title) <= self::TITLE_LIMIT) {
            return $title;
        }

        $suffix = str_ends_with(mb_strtoupper($title), '| KOTLOV') ? ' | KOTLOV' : '';
        $base = $suffix ? preg_replace('/\s*\|\s*KOTLOV\s*$/ui', '', $title) : $title;

        return $this->truncate((string) $base, self::TITLE_LIMIT - mb_strlen($suffix)).$suffix;
    }

    public function categoryTitle(string $slug, string $name, string $cityIn, ?string $stored): string
    {
        $commercialNames = [
            'electric' => 'Электрические водонагреватели',
            'vodonagrevateli' => 'Водонагреватели',
        ];

        if ($slug === 'gazovye') {
            return $this->title(
                null,
                'Газовые котлы: цены, купить '.$cityIn.' | KOTLOV'
            );
        }

        if ($slug === 'elektricheskie') {
            return $this->title(
                null,
                'Электрические котлы: цены, купить '.$cityIn.' | KOTLOV'
            );
        }

        if ($slug === 'teplonositeli') {
            return $this->title(
                null,
                'Теплоноситель для отопления: цены, купить '.$cityIn.' | KOTLOV'
            );
        }

        if ($slug === 'tverdotoplivnye') {
            return $this->title(
                null,
                'Твердотопливные котлы: цены, купить '.$cityIn.' | KOTLOV'
            );
        }

        if ($slug === 'kotly-na-pelletah') {
            return $this->title(
                null,
                'Пеллетные котлы: цены, купить '.$cityIn.' | KOTLOV'
            );
        }

        if ($slug === 'teplovyie-nasosyi') {
            return $this->title(
                null,
                'Тепловые насосы для отопления дома — цены '.$cityIn.' | KOTLOV'
            );
        }

        $stoveCommercialNames = [
            'pechki' => 'Печи для дома',
            'pechi-kaminy' => 'Печи-камины для дома и дачи',
            'pechi' => 'Дровяные печи',
            'peci-drovianye-otopitelnye' => 'Дровяные печи',
        ];

        if (isset($stoveCommercialNames[$slug])) {
            return $this->title(
                null,
                $stoveCommercialNames[$slug].': цены, купить '.$cityIn.' | KOTLOV'
            );
        }

        if (isset($commercialNames[$slug])) {
            return $this->title(
                null,
                $commercialNames[$slug].' — купить '.$cityIn.' | KOTLOV'
            );
        }

        $preferred = $this->replaceCity($stored, $cityIn);

        if (mb_strtolower($cityIn) !== 'в минске') {
            $cityName = preg_replace('/^в\s+/ui', '', $cityIn) ?: $cityIn;
            if ($preferred && mb_stripos($preferred, $cityName) === false) {
                $preferred = null;
            }
        }

        return $this->title(
            $preferred && mb_strlen($preferred) <= self::TITLE_LIMIT ? $preferred : null,
            $name.' — купить '.$cityIn.' | KOTLOV'
        );
    }

    public function description(?string $preferred, string $fallback): string
    {
        return $this->truncate(
            $this->normalize((string) ($preferred ?: $fallback)),
            self::DESCRIPTION_LIMIT
        );
    }

    public function shortDescriptionFromContent(?string $content, int $limit = 220): ?string
    {
        $plain = $this->normalize(strip_tags((string) $content));

        if (mb_strlen($plain) < 80) {
            return null;
        }

        return $this->truncate($plain, max(80, $limit));
    }

    private function hasBrandSpam(string $title, string $brand, int $maximumOccurrences = 2): bool
    {
        if ($brand === '') {
            return false;
        }

        preg_match_all('/'.preg_quote($brand, '/').'/ui', $title, $matches);

        // One mention in the product name and one site-brand mention are acceptable.
        return count($matches[0]) > $maximumOccurrences;
    }

    private function isWeakProductDescription(string $description): bool
    {
        if (mb_strlen($description) >= 110) {
            return false;
        }

        $lower = mb_strtolower($description);

        foreach ([
            'купить по лучшей цене',
            'купить по выгодной цене',
            'купить в беларуси',
            'купить по хорошей цене',
        ] as $phrase) {
            if (str_contains($lower, $phrase)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeProductHighlight(string $highlight): string
    {
        $highlight = $this->normalize($highlight);

        return preg_replace(
            '/(кВт|Вт|мм|см|м²|м³|кг|л|бар|°C|%)\s+\1(?=\s|$)/ui',
            '$1',
            $highlight
        ) ?: $highlight;
    }

    private function normalize(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private function truncate(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $short = rtrim(mb_substr($text, 0, max(1, $limit - 1)));
        $lastSpace = mb_strrpos($short, ' ');
        if ($lastSpace !== false && $lastSpace >= (int) ($limit * 0.65)) {
            $short = mb_substr($short, 0, $lastSpace);
        }

        $short = preg_replace('/[\s—,.;:]+$/u', '', $short) ?? rtrim($short);

        return $short.'…';
    }
}
