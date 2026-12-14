<?php

namespace App\Services\Suppliers;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** An item page on kiper.by: title, gallery photos, short text, description and the «Характеристики» table. */
class KiperCatalog
{
    /** @return array{title:string,images:list<string>,preview:string,description:string,specs:array<string,string>} */
    public function page(string $url): array
    {
        if (! str_starts_with($url, 'https://www.kiper.by/')) {
            throw new RuntimeException('Не страница kiper.by: '.$url);
        }
        $response = Http::timeout(60)->retry(3, 2000, throw: false)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; KotlovBot/1.0)'])->get($url);
        if (! $response->successful()) {
            throw new RuntimeException('Страница kiper.by не открылась: '.$response->status());
        }

        return self::parsePage($response->body());
    }

    /** @return array{title:string,images:list<string>,preview:string,description:string,specs:array<string,string>} */
    public static function parsePage(string $html): array
    {
        $text = fn (string $fragment): string => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ',
            html_entity_decode(strip_tags($fragment), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');

        $title = preg_match('~<h1[^>]*>(.*?)</h1>~su', $html, $m) ? $text($m[1]) : '';

        // The item's own gallery: og:image and the slides of the first «item_slider» (the page repeats it for mobile).
        $images = [];
        if (preg_match('~property="og:image"\s+content="(https://www\.kiper\.by/upload/[^"]+)"~i', $html, $m)) {
            $images[] = $m[1];
        }
        $sliderStart = strpos($html, 'class="item_slider');
        if ($sliderStart !== false) {
            $sliderEnd = strpos($html, 'class="item_slider', $sliderStart + 20) ?: $sliderStart + 6000;
            preg_match_all('~href="(/upload/iblock/[^"]+\.(?:jpe?g|png|webp))"~i', substr($html, $sliderStart, $sliderEnd - $sliderStart), $m);
            foreach ($m[1] as $path) {
                $images[] = 'https://www.kiper.by'.$path;
            }
        }
        $images = array_slice(array_values(array_unique($images)), 0, 6);

        $preview = preg_match('~<div class="preview_text">(.*?)</div>~su', $html, $m)
            ? $text((string) preg_replace('~<br\s*/?>~i', '. ', $m[1])) : '';
        $description = '';
        if (preg_match('~<div class="detail_text">(.*?)</div>\s*</li>~su', $html, $m)) {
            $description = $text((string) preg_replace('~<br\s*/?>|</p>|</li>~i', "\n", $m[1]));
            $description = trim(preg_replace("/\n\s*/u", "\n", $description) ?? $description);
        }

        $specs = [];
        if (preg_match('~<table class="props_list">(.*?)</table>~su', $html, $m)) {
            preg_match_all('~<td class="char_name">(.*?)</td>\s*<td class="char_value">(.*?)</td>~su', $m[1], $rows, PREG_SET_ORDER);
            foreach ($rows as $row) {
                // «Cрок службы» starts with a Latin C on the site.
                $name = (string) preg_replace('/^C(?=[а-яё])/u', 'С', $text($row[1]));
                $value = $text($row[2]);
                // The supplier's own article is not a property of the item.
                if ($name !== '' && $value !== '' && mb_strtolower($name) !== 'артикул' && ! str_contains($name, 'bat_type')) {
                    $specs[$name] ??= $value;
                }
            }
        }

        return ['title' => $title, 'images' => $images, 'preview' => $preview, 'description' => $description, 'specs' => $specs];
    }
}
