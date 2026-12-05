<?php

namespace App\Services\Integrations\OneCBridge;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Search of 1C items and groups as a manager types it: every word in any order and any part of the name
 * («electrolux 1500» finds «Конвектор Electrolux ECH/AG-1500 PE»), the best match first.
 */
final class OneCSearch
{
    /** @return Collection<int, string> the words of the query, lower case */
    public static function words(string $text): Collection
    {
        return collect(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)))
            ->filter(fn (string $w): bool => mb_strlen($w) >= 2 || ctype_digit($w))->unique()->take(6)->values();
    }

    /** Every word in the name, or the whole query at the start of the code or article. */
    public static function constrain(Builder $query, string $text, string $name = 'name', array $codes = ['external_code', 'external_sku']): Builder
    {
        $text = trim($text);
        $words = self::words($text);

        return $query->where(function (Builder $q) use ($text, $words, $name, $codes): void {
            $q->where(function (Builder $all) use ($words, $name, $codes): void {
                foreach ($words as $word) {
                    $all->where(function (Builder $one) use ($word, $name, $codes): void {
                        // As typed, capitalised and in capitals: not every database compares Cyrillic without case.
                        foreach (array_unique([$word, mb_convert_case($word, MB_CASE_TITLE), mb_strtoupper($word)]) as $variant) {
                            $one->orWhere($name, 'like', '%'.$variant.'%');
                        }
                        foreach ($codes as $code) {
                            $one->orWhere($code, 'like', '%'.$word.'%')->orWhere($code, 'like', '%'.mb_strtoupper($word).'%');
                        }
                    });
                }
            });
            foreach ($codes as $code) {
                $q->orWhere($code, 'like', $text.'%');
            }
        });
    }

    /** Higher is better: the whole query as typed, words at the start of words of the name, a short name. */
    public static function score(string $label, string $text): float
    {
        $label = mb_strtolower($label);
        $text = mb_strtolower(trim($text));
        $score = $text !== '' && str_contains($label, $text) ? 10 : 0;
        $labelWords = self::words($label);
        foreach (self::words($text) as $word) {
            if ($labelWords->contains($word)) {
                $score += 3;
            } elseif ($labelWords->contains(fn (string $w): bool => str_starts_with($w, $word))) {
                $score += 2;
            } elseif (str_contains($label, $word)) {
                $score += 1;
            }
        }

        return $score - mb_strlen($label) / 1000;
    }

    /**
     * @param  array<int|string, string>  $options  key => label
     * @return array<int|string, string> the options that have every word, best first
     */
    public static function filterOptions(array $options, string $text, int $limit = 50, ?\Closure $own = null): array
    {
        $words = self::words($text);
        if ($words->isEmpty()) {
            return [];
        }

        return collect($options)
            ->filter(fn (string $label): bool => $words->every(fn (string $w): bool => str_contains(mb_strtolower($label), $w)))
            ->map(fn (string $label, $key): array => ['label' => $label,
                'score' => self::score($own ? $own($key, $label) : $label, $text) * 2 + self::score($label, $text)])
            ->sortByDesc('score')->take($limit)->map(fn (array $o): string => $o['label'])->all();
    }
}
