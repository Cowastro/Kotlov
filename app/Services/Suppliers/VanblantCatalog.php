<?php

namespace App\Services\Suppliers;

use Illuminate\Support\Facades\Http;

/**
 * «Ванблант», the main supplier of Plamen stoves, and the shop «Камины Печи Бани» (pechibani.by, OpenCart). Two sources:
 *  - the Google Sheet of the Ванблант warehouse, one tab per brand: «артикул | наименование | … | товар на складе»
 *    («7+3 (резерв Ан)» = 7 free and 3 reserved, «1 (резерв СГ)» = reserved, nothing free). No prices there;
 *  - the brand page of pechibani.by (?limit=100) with the retail price in BYN of every model. Our purchase price is
 *    the retail minus the dealer discount of 20 %.
 * Rows of the sheet and the shop are matched by modelKey(): series and model in Latin letters, the colour and the
 * side of the firebox («левый/правый») kept apart.
 */
class VanblantCatalog
{
    public const BASE = 'https://pechibani.by';

    public const SHEET_ID = '1cNFmVHD6s7MPj7eLhdiAX72wOT1zs78f6MSKdiaFpx4';

    /** Brand => its shop page and the tab (gid) of the stock sheet. */
    public const BRANDS = [
        'plamen' => ['page' => 'https://pechibani.by/plamen/', 'gid' => '158007224', 'name' => 'Plamen'],
    ];

    public const DEALER_DISCOUNT = 0.2;

    private const COLORS = [
        'white' => 'бел', 'black' => 'ч[её]рн', 'red' => 'красн', 'cream' => '(?:крем|беж)', 'brown' => 'корич',
        'green' => 'зел[её]н', 'graphite' => 'графит',
    ];

    /** @return list<array{id:string,name:string,url:string,image:string,retail:float,status:string}> */
    public function siteItems(string $brand): array
    {
        $page = self::BRANDS[$brand]['page'] ?? null;

        return $page ? self::parseList($this->fetch($page.'?limit=100')) : [];
    }

    /** @return list<array{article:string,name:string,stock:int,reserved:int,stock_text:string,next_supply:string}> */
    public function sheetRows(string $brand): array
    {
        $gid = self::BRANDS[$brand]['gid'] ?? null;

        return $gid ? self::parseSheet($this->fetch('https://docs.google.com/spreadsheets/d/'.self::SHEET_ID.'/export?format=csv&gid='.$gid)) : [];
    }

    /** @return list<array{id:string,name:string,url:string,image:string,retail:float,status:string}> */
    public static function parseList(string $html): array
    {
        $rows = [];
        foreach (array_slice(explode('<div class="product">', $html), 1) as $block) {
            if (! preg_match('~<div class="name"><a href="([^"]+)">(.*?)</a>~s', $block, $title)
                || ! preg_match("/addToCart\\('(\\d+)'\\)/", $block, $id)) {
                continue;
            }
            preg_match_all('/class="pb-currency-amount">([\d\s.,]+?)(?:&nbsp;|<)/u', $block, $prices);
            $amounts = array_filter(array_map(fn (string $p) => (float) str_replace([' ', "\u{a0}", ','], ['', '', '.'], $p), $prices[1] ?? []));
            preg_match('~data-src="([^"]+)"~', $block, $image);
            preg_match('~<div class="oct-cat-stock"><span[^>]*>(.*?)</span>~su', $block, $status);
            $rows[] = [
                'id' => $id[1],
                'name' => trim(html_entity_decode(strip_tags($title[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'url' => $title[1],
                'image' => $image[1] ?? '',
                'retail' => $amounts ? min($amounts) : 0.0,
                'status' => trim(strip_tags($status[1] ?? '')),
            ];
        }

        return $rows;
    }

    /** @return list<array{article:string,name:string,stock:int,reserved:int,stock_text:string,next_supply:string}> */
    public static function parseSheet(string $csv): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        $cols = null;
        $rows = [];
        while (($line = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $cells = array_map(fn ($c) => trim((string) $c), $line);
            if ($cols === null) {
                $lower = array_map('mb_strtolower', $cells);
                $article = array_search('артикул', $lower, true);
                $stock = self::findColumn($lower, 'на склад');
                if ($article !== false && $stock !== null) {
                    $cols = ['article' => $article, 'name' => $article + 1, 'stock' => $stock, 'supply' => self::findColumn($lower, 'поставк')];
                }

                continue;
            }
            $name = $cells[$cols['name']] ?? '';
            if ($name === '') {
                continue;
            }
            $text = $cells[$cols['stock']] ?? '';
            [$free, $reserved] = self::stock($text);
            $rows[] = [
                'article' => $cells[$cols['article']] ?? '',
                'name' => $name,
                'stock' => $free,
                'reserved' => $reserved,
                'stock_text' => $text,
                'next_supply' => $cols['supply'] !== null ? ($cells[$cols['supply']] ?? '') : '',
            ];
        }
        fclose($handle);

        return $rows;
    }

    /**
     * «7+3 (резерв Ан)» → [7, 3]; «1 (резерв СГ)» → [0, 1]; «12» → [12, 0].
     *
     * @return array{0:int,1:int}
     */
    public static function stock(string $text): array
    {
        if (! preg_match_all('/\d+/', $text, $m)) {
            return [0, 0];
        }
        $numbers = array_map('intval', $m[0]);
        $reserve = (bool) preg_match('/резерв/ui', $text);
        if (str_contains($text, '+')) {
            return [$numbers[0], $reserve ? array_sum(array_slice($numbers, 1)) : 0];
        }

        return $reserve ? [0, $numbers[0]] : [$numbers[0], 0];
    }

    /**
     * «Печь отопительно-варочная TERMO 850 GLAS N (кремовый-левый)» → model «850 glas», colour cream, side L.
     *
     * @return array{model:string,color:?string,side:?string}
     */
    public static function modelKey(string $name): array
    {
        $text = mb_strtolower(str_replace('ё', 'е', $name));
        $color = null;
        foreach (self::COLORS as $key => $pattern) {
            if (preg_match('/(?<!\p{L})'.$pattern.'/u', $text)) {
                $color = $key;
                break;
            }
        }
        $side = preg_match('/(?<!\p{L})лев/u', $text) ? 'L' : (preg_match('/(?<!\p{L})прав/u', $text) ? 'R' : null);
        $tokens = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (preg_match('/[a-z]/', $token)) {
                // «ТENA»: a Cyrillic letter typed into a Latin word.
                $token = strtr($token, ['а' => 'a', 'в' => 'b', 'е' => 'e', 'к' => 'k', 'м' => 'm', 'н' => 'h', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'т' => 't', 'х' => 'x', 'у' => 'y']);
            }
            if (preg_match('/^[a-z0-9]+$/', $token) && ! in_array($token, ['plamen', 'n'], true)) {
                $tokens[] = $token === 'slovanac' ? 'slavonac' : $token;
            }
        }
        if (in_array('850', $tokens, true) || in_array('910', $tokens, true)) {
            $tokens = array_values(array_diff($tokens, ['termo']));
        }

        return ['model' => implode(' ', $tokens), 'color' => $color, 'side' => $side];
    }

    /**
     * How well two keys fit: null when the model, colour or side differ; 2 per attribute equal (or absent in both),
     * 1 per attribute known only on one side.
     *
     * @param  array{model:string,color:?string,side:?string}  $a
     * @param  array{model:string,color:?string,side:?string}  $b
     */
    public static function fit(array $a, array $b, bool $side = true): ?int
    {
        if ($a['model'] === '' || $a['model'] !== $b['model']) {
            return null;
        }
        $score = 0;
        foreach ($side ? ['color', 'side'] : ['color'] as $attr) {
            if ($a[$attr] !== null && $b[$attr] !== null && $a[$attr] !== $b[$attr]) {
                return null;
            }
            $score += $a[$attr] === $b[$attr] ? 2 : 1;
        }

        return $score;
    }

    private static function findColumn(array $lower, string $needle): ?int
    {
        foreach ($lower as $i => $cell) {
            if (str_contains($cell, $needle)) {
                return $i;
            }
        }

        return null;
    }

    private function fetch(string $url): string
    {
        $response = Http::withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; KotlovBot/1.0)'])->timeout(60)->retry(2, 2000, throw: false)->get($url);

        return $response->successful() ? (string) $response->body() : '';
    }
}
