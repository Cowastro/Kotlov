<?php

namespace App\Console\Commands\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Fetches and parses a single aqualider.by product card (Bitrix) — name, brand,
 * article, price, photo, description, characteristics and stock — and writes the
 * photo / specs onto a product. Shared by supplier:scrape-aqualider (catalogue
 * crawl) and supplier:enrich-tsk-nasosy (exact card per price-book link).
 */
trait ScrapesAqualiderCard
{
    /** Pause after every request to aqualider.by, ms (0 = none). */
    protected int $aqualiderPauseMs = 0;

    protected function aqualiderPause(): void
    {
        if ($this->aqualiderPauseMs > 0) {
            usleep($this->aqualiderPauseMs * 1000);
        }
    }

    /** Download a page; null on any failure. */
    protected function fetchCard(string $url): ?string
    {
        try {
            $r = Http::timeout(25)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124 Safari/537.36',
                    'Accept-Language' => 'ru-RU,ru;q=0.9'])->get($url);

            return $r->successful() ? $r->body() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Parse a product card into a structured array.
     *
     * @return array{name:string,brand:string,article:string,price:?float,specs:array<string,string>,image:?string,breadcrumb:string,desc:string,stockText:string,stockStatus:string,inStock:bool}
     */
    protected function parseCard(string $html, string $url): array
    {
        $schema = $this->productSchema($html);

        $name = trim((string) ($schema['name'] ?? '')) ?: $this->metaTag($html, 'og:title');
        $name = trim(preg_replace('/\s*купить.*$/iu', '', $name) ?? $name);

        $specs = [];
        preg_match_all(
            '/properties-group__name[^>]*>(?:\s*<[^>]+>)*\s*([^<]+).*?properties-group__value[^>]*>(?:\s*<[^>]+>)*\s*([^<]+)/su',
            $html, $m
        );
        for ($i = 0, $n = count($m[1]); $i < $n; $i++) {
            $k = trim(preg_replace('/\s+/u', ' ', html_entity_decode($m[1][$i], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            $v = trim(preg_replace('/\s+/u', ' ', html_entity_decode($m[2][$i], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if ($k !== '' && $v !== '' && mb_strlen($k) <= 80 && ! isset($specs[$k])) {
                $specs[$k] = $v;
            }
        }

        // Current aqualider.by cards use a semantic <dl><dt>/<dd> list.
        // Keep the Bitrix parser above as a fallback for legacy pages.
        if (preg_match_all('#<dt[^>]*>(.*?)</dt>\s*<dd[^>]*>(.*?)</dd>#isu', $html, $pairs, PREG_SET_ORDER)) {
            foreach ($pairs as $pair) {
                $k = $this->htmlText($pair[1]);
                $v = $this->htmlText($pair[2]);
                if ($k === 'Бренд' && $v === '' && preg_match('/(?:title|alt)="([^"]+)"/iu', $pair[2], $brandMatch)) {
                    $v = $this->cleanParsedText($brandMatch[1]);
                }
                if ($k !== '' && $v !== '' && mb_strlen($k) <= 80 && ! isset($specs[$k])) {
                    $specs[$k] = $v;
                }
            }
        }

        $schemaBrand = is_array($schema['brand'] ?? null)
            ? (string) ($schema['brand']['name'] ?? '')
            : (string) ($schema['brand'] ?? '');
        $brand = trim($schemaBrand) ?: ($specs['Бренд'] ?? '');
        unset($specs['Бренд']);

        $article = trim((string) ($schema['sku'] ?? ''));
        if ($article === '' && (preg_match('/class="tr-buybox__art"[^>]*>\s*Артикул:\s*<b[^>]*>\s*([^<]+)/iu', $html, $a)
            || preg_match('/Артикул:\s*<\/span>\s*<[^>]*>\s*([0-9A-Za-zА-Яа-я\-\/.]+)/u', $html, $a)
            || preg_match('/Артикул:[^0-9A-Za-z]*([0-9]{4,})/u', $html, $a))) {
            $article = trim($a[1]);
        }
        if ($article === '' && preg_match('#/(\d+)/?$#', $url, $idm)) {
            $article = 'AQ-'.$idm[1];
        }

        $offers = is_array($schema['offers'] ?? null) ? $schema['offers'] : [];
        $price = isset($offers['price']) && is_numeric($offers['price']) ? (float) $offers['price'] : null;
        if ($price === null && preg_match('/itemprop="price"\s+content="([0-9.]+)"/', $html, $pm)) {
            $price = (float) $pm[1];
        } elseif ($price === null && preg_match('/tr-buybox__sum[^>]*>.*?<b[^>]*>\s*([0-9\s.,]+)/su', $html, $pm)) {
            $price = (float) str_replace([' ', "\u{A0}", ','], ['', '', '.'], trim($pm[1]));
        }

        $schemaImages = $schema['image'] ?? [];
        $schemaImages = is_string($schemaImages) ? [$schemaImages] : (is_array($schemaImages) ? $schemaImages : []);
        $image = ($schemaImages[0] ?? null) ?: ($this->metaTag($html, 'og:image') ?: null);
        $images = array_values(array_unique(array_merge($schemaImages, $this->extractGallery($html, $image))));

        $crumbs = [];
        if (preg_match_all('/breadcrumbs__item-name[^>]*>([^<]+)</u', $html, $bm)) {
            $crumbs = array_map('trim', $bm[1]);
        }
        if ($crumbs === [] && preg_match('/<nav[^>]+class="[^"]*aq-crumbs[^"]*"[^>]*>(.*?)<\/nav>/isu', $html, $crumbNav)) {
            preg_match_all('#<(?:a|span)[^>]*>(.*?)</(?:a|span)>#isu', $crumbNav[1], $crumbMatches);
            $crumbs = array_values(array_filter(array_map(fn ($v) => $this->htmlText($v), $crumbMatches[1] ?? [])));
        }
        $breadcrumb = implode(' / ', $crumbs);

        $desc = trim((string) ($schema['description'] ?? '')) ?: $this->metaTag($html, 'og:description');

        // Availability from the site (Достаточно/Мало/Нет/Под заказ).
        $stockText = '';
        $stockStatus = 'unknown';
        $inStock = false;
        $schemaAvailability = (string) ($offers['availability'] ?? '');
        if (str_contains($schemaAvailability, 'InStock')) {
            $stockText = 'В наличии';
            $stockStatus = 'in_stock';
            $inStock = true;
        } elseif (str_contains($schemaAvailability, 'OutOfStock')) {
            $stockText = 'Нет в наличии';
            $stockStatus = 'out_of_stock';
        } elseif (preg_match('/(Нет в наличии|Под заказ(?:\s+\d+[\-–]\d+\s*(?:дн|нед|мес)\.?)?|Достаточно|Мало|В наличии)/u', $html, $sm)) {
            $stockText = $sm[1];
            $l = mb_strtolower($sm[1]);
            if (str_contains($l, 'нет')) {
                $stockStatus = 'out_of_stock';
            } elseif (str_contains($l, 'заказ')) {
                $stockStatus = 'preorder';
            } elseif (str_contains($l, 'мало')) {
                $stockStatus = 'low_stock';
                $inStock = true;
            } else { // Достаточно / В наличии
                $stockStatus = 'in_stock';
                $inStock = true;
            }
        }

        return compact('name', 'brand', 'article', 'price', 'specs', 'image', 'images', 'breadcrumb', 'desc',
            'stockText', 'stockStatus', 'inStock');
    }

    /**
     * Everything beyond the basics on a current aqualider.by card: full-size
     * photos (zoom «-lg»), the description pane, documents (PDF) and the
     * «Размеры и графики» pane (head/flow chart + dimension drawing).
     *
     * @return array{images: string[], desc_text: string, documents: array<int, array{label: string, url: string}>, drawings: array<int, array{label: string, url: string}>}
     */
    protected function parseCardExtras(string $html): array
    {
        $base = 'https://aqualider.by';
        $abs = fn (string $u): string => str_starts_with($u = html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'http') ? $u : $base.'/'.ltrim($u, '/');
        $markup = preg_replace('#<script\b.*?</script>#is', '', $html) ?? $html;

        $images = [];
        if (preg_match_all('#<img[^>]+class="aq-zoom__img"[^>]+src="([^"]+)"|<img[^>]+src="([^"]+)"[^>]+class="aq-zoom__img"#i', $markup, $zm, PREG_SET_ORDER)) {
            foreach ($zm as $z) {
                $images[$abs($z[1] ?: $z[2])] = true;
            }
        }
        if ($images === [] && preg_match_all('#aq-gallery__slide[^>]*>\s*<img[^>]+src="([^"]+)"#isu', $markup, $gm)) {
            foreach ($gm[1] as $u) {
                $images[$abs($u)] = true;
            }
        }

        $descText = '';
        if (preg_match('#aq-tabs__pane--desc">(.*?)<div class="aq-tabs__pane aq-tabs__pane--#su', $markup, $dm)) {
            $descText = trim((string) preg_replace("/\n{3,}/", "\n\n", strip_tags(str_replace(['</p>', '<br>', '<br/>', '</li>', '</h2>', '</h3>'], "\n", $dm[1]))));
            $descText = html_entity_decode($descText, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $documents = [];
        if (preg_match_all('#<a[^>]+href="[^"]*dokumenty\?file=([^"&]+)"[^>]*class="aq-doc"[^>]*>.*?<span>(.*?)</span>#su', $markup, $dc, PREG_SET_ORDER)) {
            foreach ($dc as $d) {
                $url = rawurldecode(html_entity_decode($d[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (preg_match('#^https://aqualider\.by/static/document-archive/[0-9a-f]{16,}\.pdf$#i', $url)) {
                    $documents[$url] = ['label' => $this->documentLabel($this->htmlText($d[2])), 'url' => $url];
                }
            }
        }

        $drawings = [];
        if (preg_match('#aq-tabs__pane--razmery">(.*?)(?:<div class="aq-tabs__pane aq-tabs__pane--|$)#su', $markup, $rm)
            && preg_match_all('#<img[^>]+src="([^"]+)"[^>]*alt="([^"]*)"#iu', $rm[1], $im, PREG_SET_ORDER)) {
            foreach ($im as $i) {
                $url = $abs($i[1]);
                $label = str_contains($url, '/api/grafik') ? 'График напора и расхода'
                    : (str_starts_with($this->htmlText($i[2]), 'Размеры') ? 'Габаритные размеры' : 'Схема');
                $drawings[$url] = ['label' => $label, 'url' => $url];
            }
        }

        return ['images' => array_keys($images), 'desc_text' => $descText,
            'documents' => array_values($documents), 'drawings' => array_values($drawings)];
    }

    /** «Instruktsiya-UNIPUMP-serii-ESO-VINT-0_V2312» → «Инструкция UNIPUMP серии ESO VINT 0». */
    protected function documentLabel(string $raw): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[-_]+/u', ' ', $raw)));
        // A Russian title («Инструкция UNIPUMP серии UPC (new)») is already readable.
        if (preg_match('/\p{Cyrillic}/u', $text)) {
            return $text.' (PDF)';
        }
        $low = mb_strtolower($text);
        $kind = match (true) {
            str_contains($low, 'sertifikat') || str_contains($low, 'сертификат') => 'Сертификат соответствия',
            str_contains($low, 'deklarats') || str_contains($low, 'декларац') => 'Декларация о соответствии',
            str_contains($low, 'pasport') || str_contains($low, 'паспорт') => 'Паспорт',
            str_contains($low, 'instruktsi') || str_contains($low, 'rukovodstv') || str_contains($low, 'инструкц') || str_contains($low, 'руководств') => 'Инструкция по эксплуатации',
            str_contains($low, 'katalog') || str_contains($low, 'каталог') => 'Каталог',
            str_contains($low, 'skhema') || str_contains($low, 'схем') => 'Схема',
            default => null,
        };
        if ($kind === null) {
            return ($text !== '' ? $text : 'Документ').' (PDF)';
        }
        // Keep the Latin model part («UNIPUMP ESO VINT 0»): it tells documents of a card apart.
        $model = trim((string) preg_replace('/\b(?:sertifikat|sootvetstviya|sootvetstvii|deklaratsiya|deklaratsii|o|pasport|instruktsiya|instruktsii|po|ekspluatatsii|rukovodstvo|serii|nasosy|pogruzhnye|skvazhinnye|tr|ts|\d{3}|\d{4}|v\d{3,4})\b/iu', ' ', $text));
        $model = trim((string) preg_replace('/\s+/u', ' ', $model));

        return $kind.($model !== '' && mb_strlen($model) <= 40 ? ' '.$model : '').' (PDF)';
    }

    /** @return array<string,mixed> */
    /** Product gallery/schema only: a site-wide Open Graph icon is not a product photo. */
    protected function productPhotoUrls(string $html): array
    {
        $images = $this->productSchema($html)['image'] ?? [];
        $images = is_string($images) ? [$images] : (is_array($images) ? $images : []);
        $images = array_merge($images, $this->parseCardExtras($html)['images']);

        return array_values(array_unique(array_filter($images, fn ($url) => is_string($url)
            && ! preg_match('#(?:favicon|site[-_]?icon|/logo[./_-]|/icons?/)#i', $url))));
    }

    protected function productSchema(string $html): array
    {
        if (! preg_match_all('#<script[^>]+type="application/ld\+json"[^>]*>(.*?)</script>#isu', $html, $matches)) {
            return [];
        }
        foreach ($matches[1] as $json) {
            $decoded = json_decode(html_entity_decode($json, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
            if (is_array($decoded) && ($decoded['@type'] ?? null) === 'Product') {
                return $decoded;
            }
        }

        return [];
    }

    protected function htmlText(string $html): string
    {
        return $this->cleanParsedText(strip_tags($html));
    }

    protected function cleanParsedText(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    /**
     * Full-resolution gallery of the product card. Bitrix keeps the originals in
     * /upload/iblock/<dir>/<file>; the detail slider renders resize_cache copies
     * at ≥400px (60/100px copies are unrelated carousel/menu thumbnails). We map
     * each detail-size copy back to its original and prepend og:image as primary.
     *
     * @return string[] absolute URLs, primary first, deduped
     */
    protected function extractGallery(string $html, ?string $primary): array
    {
        $base = 'https://aqualider.by';
        $urls = [];

        $abs = function (string $u) use ($base): string {
            $u = html_entity_decode($u, ENT_QUOTES, 'UTF-8');

            return str_starts_with($u, 'http') ? $u : $base.'/'.ltrim($u, '/');
        };

        if ($primary !== null && $primary !== '') {
            $urls[$abs($primary)] = true;
        }

        // Current storefront product gallery.
        if (preg_match_all('#aq-gallery__slide[^>]*>\s*<img[^>]+src="([^"]+)"#isu', $html, $gallery)) {
            foreach ($gallery[1] as $url) {
                $urls[$abs($url)] = true;
            }
        }

        // resize_cache detail copies (≥400×400) → originals
        if (preg_match_all(
            '#/upload/resize_cache/iblock/([0-9a-z]{3})/(\d{3,4})_(\d{3,4})_[0-9a-z]+/([^"\'?\s]+\.(?:jpe?g|png|webp))#i',
            $html, $m, PREG_SET_ORDER
        )) {
            foreach ($m as $x) {
                if ((int) $x[2] >= 400 && (int) $x[3] >= 400) {
                    $urls[$abs('/upload/iblock/'.$x[1].'/'.$x[4])] = true;
                }
            }
        }

        return array_keys($urls);
    }

    /** Read an og/meta property value (handles either attribute order). */
    protected function metaTag(string $html, string $prop): string
    {
        if (preg_match('/<meta[^>]+property="'.preg_quote($prop, '/').'"[^>]+content="([^"]*)"/i', $html, $m)
            || preg_match('/<meta[^>]+content="([^"]*)"[^>]+property="'.preg_quote($prop, '/').'"/i', $html, $m)) {
            return trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
        }

        return '';
    }

    /**
     * Write characteristics into product_attribute_values for the product's
     * category (creating attributes on demand). Returns the number written.
     */
    protected function writeCardSpecs(int $productId, int $catId, array $specs): int
    {
        $written = 0;
        foreach ($specs as $rawName => $rawVal) {
            // "Максимальная мощность, Вт" → name + suffix
            $suffix = '';
            $name = trim($rawName);
            if (preg_match('/^(.*),\s*([^,]{1,12})$/u', $name, $mm)) {
                $name = trim($mm[1]);
                $suffix = trim($mm[2]);
            }
            $low = mb_strtolower($rawVal);
            $isCheck = in_array($low, ['да', 'нет', 'есть'], true);
            $value = $isCheck ? null : trim($rawVal);
            if (! $isCheck && $suffix !== '' && preg_match('/-?\d+(?:[.,]\d+)?/u', $rawVal, $vm)) {
                $value = str_replace(',', '.', $vm[0]);
            } elseif (! $isCheck && $suffix !== '') {
                continue; // unit attr without a number — skip
            }

            $attr = DB::table('attributes')->where('category_id', $catId)->where('name', $name)
                ->first(['id', 'type', 'suffix']);
            if (! $attr) {
                $attrId = (int) DB::table('attributes')->insertGetId([
                    'category_id' => $catId, 'type' => $isCheck ? 'check' : 'value', 'name' => $name,
                    'suffix' => $suffix ?: null, 'in_product' => true, 'in_filter' => false,
                    'in_brief' => false, 'in_sort' => false, 'is_comparable' => false,
                    'sort_order' => (int) DB::table('attributes')->where('category_id', $catId)->max('sort_order') + 1,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $type = $isCheck ? 'check' : 'value';
            } else {
                $attrId = (int) $attr->id;
                $type = $attr->type;
            }

            if (DB::table('product_attribute_values')->where('product_id', $productId)->where('attribute_id', $attrId)->exists()) {
                continue;
            }
            DB::table('product_attribute_values')->insert([
                'product_id' => $productId, 'attribute_id' => $attrId, 'option_id' => null,
                'is_checked' => $type === 'check' ? ($low === 'да' || $low === 'есть' ? 1 : 0) : null,
                'value' => $type === 'check' ? null : $value,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $written++;
        }

        return $written;
    }

    /**
     * Download the card gallery into $imageDir and attach it to the product.
     * Rejects thumbnails / placeholders (anything below $minPx on a side) and
     * de-dupes identical files by content hash. Skips products that already have
     * a photo unless $overwrite. Returns the number of images stored (0 = none).
     */
    protected function downloadCardImages(int $productId, array $urls, string $imageDir, bool $overwrite = false, int $minPx = 300, int $max = 8): int
    {
        $urls = array_values(array_filter(array_unique($urls), fn ($u) => is_string($u) && trim($u) !== ''));
        if ($urls === []) {
            return 0;
        }
        if (! $overwrite) {
            $cur = json_decode((string) DB::table('products')->where('id', $productId)->value('images'), true);
            if (is_array($cur) && array_filter($cur, fn ($x) => is_string($x) && trim($x) !== '' && $x !== '[]')) {
                return 0; // already has a photo
            }
        }

        $dir = public_path($imageDir);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $stored = [];
        $seenHashes = [];
        $idx = 0;
        // Some aqualider.by models have one 276 px photo only: kept as a last resort.
        $smallest = 200;
        $fallback = null;
        foreach ($urls as $url) {
            if (count($stored) >= $max) {
                break;
            }
            if (preg_match('/no_?photo|noimage|nopic|zaglushka|placeholder|stub/i', $url)) {
                continue;
            }
            try {
                $resp = Http::timeout(25)->withHeaders(['User-Agent' => 'Mozilla/5.0'])->get($url);
            } catch (\Throwable) {
                continue;
            } finally {
                $this->aqualiderPause();
            }
            if (! $resp->successful() || ! str_starts_with((string) $resp->header('Content-Type'), 'image/')) {
                continue;
            }
            $body = $resp->body();
            $size = @getimagesizefromstring($body);
            if ($size === false || $size[0] < $minPx || $size[1] < $minPx) {
                if ($size !== false && min($size[0], $size[1]) >= $smallest && ($fallback === null || $fallback['area'] < $size[0] * $size[1])) {
                    $fallback = ['body' => $body, 'url' => $url, 'area' => $size[0] * $size[1]];
                }

                continue; // thumbnail / icon / corrupt — reject
            }
            $hash = md5($body);
            if (isset($seenHashes[$hash])) {
                continue; // same image at a different URL
            }
            $seenHashes[$hash] = true;

            $ext = match (true) {
                str_contains($url, '.png') => 'png',
                str_contains($url, '.webp') => 'webp',
                default => 'jpg',
            };
            $rel = $imageDir.'/aq-'.$productId.'-'.(++$idx).'.'.$ext;
            file_put_contents(public_path($rel), $body);
            $stored[] = $rel;
        }

        if ($stored === [] && $fallback !== null) {
            $ext = str_contains($fallback['url'], '.png') ? 'png' : (str_contains($fallback['url'], '.webp') ? 'webp' : 'jpg');
            $rel = $imageDir.'/aq-'.$productId.'-1.'.$ext;
            file_put_contents(public_path($rel), $fallback['body']);
            $stored[] = $rel;
        }
        if ($stored === []) {
            return 0;
        }
        DB::table('products')->where('id', $productId)->update([
            'images' => json_encode($stored, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
        ]);

        return count($stored);
    }

    /**
     * Normalise an article for cross-tab matching: uppercase, drop a trailing
     * «.0» (numeric cells export as 61656.0), and fold Cyrillic look-alikes to
     * Latin so «СС02428» (sheet) == «CC02428» (site).
     */
    protected function foldArticle(string $s): string
    {
        $s = mb_strtoupper(trim($s));
        $s = preg_replace('/\.0$/', '', $s) ?? $s;
        $s = strtr($s, ['А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'У' => 'Y', 'Х' => 'X']);

        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }
}
