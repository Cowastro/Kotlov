<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ScrapesAqualiderCard;
use App\Services\AiContentEnricher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Enrich ТСК Насосы products with photo / description / characteristics from
 * their EXACT aqualider.by card.
 *
 * The price workbook has a dedicated «aqualider» tab mapping each supplier
 * article (col A) to the product's aqualider.by card via a cell hyperlink
 * (col C). That gives a precise article → card URL link — no fuzzy brand/model
 * matching. We read that map straight from the XLSX (the CSV export drops cell
 * hyperlinks), then scrape each linked card and write the photo, description and
 * specs onto the matching product (joined through supplier_products.article).
 *
 *   php artisan supplier:enrich-tsk-nasosy --dry-run
 *   php artisan supplier:enrich-tsk-nasosy --in-stock-only --apply
 *
 * Pricing/stock stay owned by supplier:sync-tsk-nasosy (the price sheet); this
 * command only backfills content and never touches price.
 */
class EnrichTskNasosyCommand extends Command
{
    use ScrapesAqualiderCard;

    protected $signature = 'supplier:enrich-tsk-nasosy
        {--xlsx-file= : Local .xlsx path with an «aqualider» tab (default: the aqualider.by sitemap)}
        {--brand= : Only products of these brand slugs (comma-separated)}
        {--sheet-url= : Override the default Google Sheet URL}
        {--limit= : Process only the first N linked products}
        {--sleep=600 : Delay between card requests, ms}
        {--full : Everything from the card: full-size photos, missing specs, documents (PDF), charts and dimension drawings}
        {--redo : With --full: also cards done in the last 30 days}
        {--in-stock-only : Only products currently in stock}
        {--only-missing : Only products missing a photo or description}
        {--images-only : Fetch missing photos and exact source URLs only; leave texts, specs and documents unchanged}
        {--max-current-attrs= : Process only products with this many or fewer current attribute rows}
        {--overwrite-images : Replace existing photos (default: keep)}
        {--skip-ai : Skip AI description generation}
        {--only-ai : Regenerate AI texts only, skip images and specs}
        {--apply : Write changes (default: preview)}
        {--dry-run : Preview only (default)}';

    protected $description = 'Enrich ТСК Насосы products (photo/desc/specs) from their exact aqualider.by card via the price-book «aqualider» tab.';

    private const SUPPLIER_CODE = 'tsk_nasosy';
    private const IMAGE_DIR = 'img/products/tsk-nasosy';
    private const DEFAULT_SHEET_URL = 'https://docs.google.com/spreadsheets/d/1NlqXqVky2cDDAELEEKKAO0e07mpZjpkhLOQN13YWiuU/edit';

    private const DOCS_DIR = 'docs/tsk-nasosy';
    private const DRAWINGS_DIR = 'img/products/tsk-nasosy/razmery';
    private const SKIP_FILE = '';

    private const MAX_FILE_BYTES = 40 * 1024 * 1024;

    /** @var array<string, true> files that will never fit, per run */
    private array $skippedFiles = [];

    private const STATE_PATH = 'suppliers/tsk-nasosy/aqualider-full-done.json';

    private bool $apply;

    private bool $publicSearchUnavailable = false;

    /** @var array<int, string> product id => date of the last --full pass */
    private array $done = [];
    private array $stats = ['linked' => 0, 'candidates' => 0, 'scraped' => 0, 'images' => 0,
                            'content' => 0, 'attrs' => 0, 'url_updated' => 0, 'fetch_failed' => 0, 'errors' => 0,
                            'documents' => 0, 'drawings' => 0, 'files_downloaded' => 0, 'skipped_done' => 0,
                            'files_incomplete' => 0, 'files_skipped' => 0];

    public function handle(): int
    {
        $this->apply = (bool) $this->option('apply') && ! $this->option('dry-run');
        $this->publicSearchUnavailable = false;
        if ($this->option('images-only') && ($this->option('full') || $this->option('only-ai'))) {
            $this->error('--images-only cannot be combined with --full or --only-ai');
            return self::FAILURE;
        }
        $this->line($this->apply ? '<fg=red;options=bold>APPLY</>' : '<fg=yellow;options=bold>DRY RUN</>');

        $sid = (int) (DB::table('suppliers')->where('code', self::SUPPLIER_CODE)->value('id') ?? 0);
        if ($sid === 0) {
            $this->error('Supplier «' . self::SUPPLIER_CODE . '» not found — run supplier:sync-tsk-nasosy first.');
            return self::FAILURE;
        }

        // ── article → aqualider card URL ─────────────────────────────────────────
        // The price book lost its «aqualider» tab; card URLs end with the ТСК
        // article (/p/adaptivnaya-stanciya-qb-80-18969), so the sitemap is the map.
        try {
            $map = $this->option('xlsx-file') !== null || $this->option('sheet-url') !== null
                ? $this->buildAqualiderMap($this->resolveXlsxPath())
                : $this->buildSitemapMap();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->info(sprintf('aqualider map: %d article → card links', count($map)));
        if ($map === [] && ! $this->option('images-only')) {
            return self::SUCCESS;
        }

        // ── Our supplier products, joined to the map by article ──────────────────
        $attributeCounts = DB::table('product_attribute_values')
            ->select('product_id', DB::raw('COUNT(*) as attribute_rows'))
            ->groupBy('product_id');

        $rows = DB::table('supplier_products as sp')
            ->join('products as p', 'p.id', '=', 'sp.product_id')
            ->leftJoinSub($attributeCounts, 'pav', 'pav.product_id', '=', 'p.id')
            ->where('sp.supplier_id', $sid)
            ->whereNotNull('sp.product_id')
            ->when((bool) $this->option('in-stock-only'), fn ($q) => $q->where('sp.in_stock', true))
            ->when(trim((string) $this->option('brand')) !== '', fn ($q) => $q->whereIn('p.brand_id', DB::table('brands')->whereIn('slug', array_map('trim', explode(',', (string) $this->option('brand'))))->select('id')))
            ->where('p.is_archived', false)
            ->when(trim((string) $this->option('max-current-attrs')) !== '', fn ($q) => $q->whereRaw('COALESCE(pav.attribute_rows, 0) <= ?', [max(0, (int) $this->option('max-current-attrs'))]))
            ->get(['sp.id as sp_id', 'sp.supplier_article', 'sp.source_url', 'sp.in_stock',
                   'p.id as product_id', 'p.category_id', 'p.name', 'p.images', 'p.content', DB::raw('COALESCE(pav.attribute_rows, 0) as attribute_rows')]);

        $full = (bool) $this->option('full');
        if ($full) {
            $this->aqualiderPauseMs = max(0, (int) $this->option('sleep'));
            $this->done = json_decode((string) (\Illuminate\Support\Facades\Storage::disk('local')->get(self::STATE_PATH) ?? '[]'), true) ?: [];
        }
        $candidates = [];
        foreach ($rows as $r) {
            $article = $this->foldArticle((string) $r->supplier_article);
            $url = $map[$article] ?? $map[ltrim($article, '0')] ?? null;
            if ($url === null && ! $this->option('images-only')) {
                continue;
            }
            $this->stats['linked'] += (int) ($url !== null);
            if ($this->option('images-only') && ! $this->option('overwrite-images')
                && array_filter((array) json_decode((string) $r->images, true), fn ($image) => is_string($image) && trim($image) !== '' && $image !== '[]')) {
                continue;
            }
            if ($this->option('only-missing') && ! $this->needsContent($r)) {
                continue;
            }
            if ($full && ! $this->option('redo') && isset($this->done[(int) $r->product_id])
                && strtotime($this->done[(int) $r->product_id]) > time() - 30 * 86400) {
                $this->stats['skipped_done']++;
                continue;
            }
            $r->card_url = $url;
            $candidates[] = $r;
        }
        $this->stats['candidates'] = count($candidates);
        $this->info(sprintf('Linked products: %d  |  to process: %d', $this->stats['linked'], count($candidates)));

        $limit = $this->option('limit') ? (int) $this->option('limit') : count($candidates);
        $candidates = array_slice($candidates, 0, $limit);

        if (! $this->apply) {
            foreach (['linked', 'candidates', 'skipped_done'] as $key) {
                $this->line("metric.tsk_enrich.{$key}={$this->stats[$key]}");
            }
            $this->line('metric.tsk_enrich.map=' . count($map));
            $this->previewTable($candidates);
            $this->newLine();
            $this->line('Run with <fg=green>--apply</> to write photos/descriptions/specs.');
            return self::SUCCESS;
        }

        foreach ($candidates as $r) {
            try {
                $this->enrich($r);
            } catch (\Throwable $e) {
                $this->stats['errors']++;
                $this->warn("[error] {$r->supplier_article}: " . $e->getMessage());
            }
            usleep((int) $this->option('sleep') * 1000);
        }
        if ($full && $this->apply) {
            \Illuminate\Support\Facades\Storage::disk('local')->put(self::STATE_PATH, json_encode($this->done));
        }

        $this->newLine();
        $this->table(['metric', 'count'], array_map(fn ($k, $v) => [$k, $v], array_keys($this->stats), array_values($this->stats)));
        foreach ($this->stats as $key => $value) {
            $this->line("metric.tsk_enrich.{$key}={$value}");
        }
        return $this->stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    // ── Enrich one product from its exact card ───────────────────────────────────

    private function enrich(object $r): void
    {
        if ($r->card_url === null) {
            $found = $this->findExactPublicCard((string) $r->supplier_article);
            $html = $found['html'] ?? null;
            $r->card_url = $found['url'] ?? '';
        } else {
            $html = $this->fetchCard($r->card_url);
        }
        if ($html === null) {
            $this->stats['fetch_failed']++;
            $this->warn("[fetch] {$r->supplier_article}: {$r->card_url}");
            return;
        }
        $d = $this->parseCard($html, $r->card_url);
        if ($this->foldArticle((string) $d['article']) !== $this->foldArticle((string) $r->supplier_article)) {
            $this->stats['errors']++;
            $this->warn('[article mismatch] '.$r->supplier_article);
            return;
        }
        $this->stats['scraped']++;
        $now = now();

        $pid = (int) $r->product_id;
        $catId = (int) $r->category_id;

        if ($this->option('full')) {
            $this->enrichFull($r, $html, $d, $now);

            return;
        }

        $onlyAi = (bool) $this->option('only-ai');

        // Photos — skip if already present unless --overwrite-images.
        if (! $onlyAi) {
            $this->stats['images'] += $this->downloadCardImages(
                $pid, $d['images'], self::IMAGE_DIR, (bool) $this->option('overwrite-images')
            );
        }

        // Characteristics — skip if product already has any attribute values.
        if (! $onlyAi && ! $this->option('images-only')) {
            $hasSpecs = DB::table('product_attribute_values')->where('product_id', $pid)->exists();
            if (! $hasSpecs && $d['specs'] !== []) {
                $this->stats['attrs'] += $this->writeCardSpecs($pid, $catId, $d['specs']);
            }
        }

        // AI description: with --only-ai always regenerate; otherwise only when empty.
        if (! $this->option('images-only') && ! (bool) $this->option('skip-ai') && ($onlyAi || trim((string) $r->content) === '')) {
            $this->generateAiContent($pid, (string) $r->name, $d['desc'], $d['specs'], $now);
        }

        // Pin the exact card URL on the supplier link (was the generic homepage).
        if ($r->source_url !== $r->card_url) {
            DB::table('supplier_products')->where('id', $r->sp_id)
                ->update(['source_url' => $r->card_url, 'updated_at' => $now]);
            $this->stats['url_updated']++;
        }

        $this->line(sprintf('<fg=cyan>%s</> #%d %s | фото:%d specs:%d',
            $r->supplier_article, $pid, mb_substr((string) $r->name, 0, 40),
            count($d['images']), count($d['specs'])));
    }

    /** A public search result is only a candidate: the card must confirm the complete supplier SKU. */
    private function findExactPublicCard(string $article): ?array
    {
        if ($this->publicSearchUnavailable) {
            throw new \RuntimeException('Public supplier search unavailable for this run');
        }
        $html = $this->fetchCard('https://aqualider.by/search?q='.rawurlencode($article));
        if ($html === null || preg_match('#<title>[^<]*(?:Вход|Login)#iu', $html)) {
            $this->publicSearchUnavailable = true;
            throw new \RuntimeException('Public supplier search unavailable or requires authorization');
        }
        $urls = $this->exactSearchUrls($html, $article);
        foreach ($urls as $url) {
            $page = $this->fetchCard($url);
            if ($page !== null && $this->foldArticle((string) $this->parseCard($page, $url)['article']) === $this->foldArticle($article)) {
                return ['html' => $page, 'url' => $url];
            }
        }

        return null;
    }

    private function exactSearchUrls(string $html, string $article): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($document);
        $urls = [];
        foreach ($xpath->query('//button[starts-with(@aria-label, "Скопировать артикул ")]') as $button) {
            $sku = mb_substr($button->getAttribute('aria-label'), mb_strlen('Скопировать артикул '));
            if ($this->foldArticle($sku) !== $this->foldArticle($article)) {
                continue;
            }
            for ($node = $button, $i = 0; $node && $i < 7; $node = $node->parentNode, $i++) {
                $links = $xpath->query('.//a[contains(@href, "/p/")]', $node);
                if ($links->length < 1 || $links->length > 4) {
                    continue;
                }
                foreach ($links as $link) {
                    $url = $link->getAttribute('href');
                    $url = str_starts_with($url, '/') ? 'https://aqualider.by'.$url : $url;
                    if (str_starts_with($url, 'https://aqualider.by/p/')) {
                        $urls[$url] = true;
                    }
                }
                break;
            }
        }

        return array_slice(array_keys($urls), 0, 6);
    }

    /** --full: everything the card offers, without touching what our own sources filled. */
    private function enrichFull(object $r, string $html, array $d, $now): void
    {
        $pid = (int) $r->product_id;
        $x = $this->parseCardExtras($html);

        // Photos: our earlier aqualider downloads (aq-*) were medium size — replace them with the
        // full-size set; photos from any other source stay.
        $current = array_values(array_filter((array) json_decode((string) $r->images, true), fn ($v) => is_string($v) && trim($v) !== ''));
        $ownAqualider = $current !== [] && ! array_filter($current, fn (string $p) => ! str_contains($p, '/aq-'.$pid.'-'));
        $photos = $x['images'] !== [] ? $x['images'] : $d['images'];
        if ($current === [] || ($ownAqualider && count($photos) >= 1)) {
            $this->stats['images'] += $this->downloadCardImages($pid, $photos, self::IMAGE_DIR, true);
        }

        // Characteristics: add the ones the card lacks; existing values stay.
        if ($d['specs'] !== []) {
            $this->stats['attrs'] += $this->writeCardSpecs($pid, (int) $r->category_id, $d['specs']);
        }

        $update = [];
        $documents = [];
        $seenFiles = [];
        $labelCount = [];
        $documentsComplete = true;
        foreach ($x['documents'] as $doc) {
            $local = $this->storeFile($doc['url'], self::DOCS_DIR.'/'.basename(parse_url($doc['url'], PHP_URL_PATH)), 'application/pdf');
            if ($local === self::SKIP_FILE) {
                continue; // too large or gone at the supplier: the card gets the rest
            }
            if ($local === null) {
                $documentsComplete = false;

                continue;
            }
            // The supplier lists some files twice under different addresses.
            $hash = md5_file(public_path($local)) ?: $local;
            if (isset($seenFiles[$hash])) {
                continue;
            }
            $seenFiles[$hash] = true;
            $n = $labelCount[$doc['label']] = ($labelCount[$doc['label']] ?? 0) + 1;
            $label = $n > 1 ? preg_replace('/ \(PDF\)$/u', '', $doc['label']).", файл {$n} (PDF)" : $doc['label'];
            $documents[] = ['label' => $label, 'url' => '/'.$local];
        }
        // A partial download must not replace the documents the card already shows.
        if (! $documentsComplete) {
            $this->stats['files_incomplete']++;
        } elseif ($documents !== []) {
            $kept = array_values(array_filter((array) json_decode((string) DB::table('products')->where('id', $pid)->value('documents'), true),
                fn ($doc) => ! str_starts_with((string) (is_array($doc) ? ($doc['url'] ?? '') : $doc), '/'.self::DOCS_DIR.'/')));
            $update['documents'] = json_encode(array_merge($kept, $documents), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->stats['documents'] += count($documents);
        }

        $drawings = [];
        $drawingsComplete = true;
        foreach ($x['drawings'] as $drawing) {
            $file = str_contains($drawing['url'], '/api/grafik')
                ? 'grafik-'.preg_replace('/[^0-9A-Za-z]+/', '-', (string) $r->supplier_article).'-'.substr(md5($drawing['url']), 0, 8).'.png'
                : basename((string) parse_url($drawing['url'], PHP_URL_PATH));
            $local = $this->storeFile($drawing['url'], self::DRAWINGS_DIR.'/'.$file, 'image/');
            if ($local === self::SKIP_FILE) {
                continue;
            }
            if ($local === null) {
                $drawingsComplete = false;

                continue;
            }
            $drawings[] = ['label' => $drawing['label'], 'url' => '/'.$local];
        }
        if (! $drawingsComplete) {
            $this->stats['files_incomplete']++;
        } elseif ($drawings !== []) {
            $update['drawings'] = json_encode($drawings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->stats['drawings'] += count($drawings);
        }
        if ($update !== []) {
            DB::table('products')->where('id', $pid)->update($update + ['updated_at' => $now]);
        }

        if (! (bool) $this->option('skip-ai') && trim((string) $r->content) === '') {
            $this->generateAiContent($pid, (string) $r->name, $x['desc_text'] !== '' ? $x['desc_text'] : $d['desc'], $d['specs'], $now);
        }
        if ($r->source_url !== $r->card_url) {
            DB::table('supplier_products')->where('id', $r->sp_id)->update(['source_url' => $r->card_url, 'updated_at' => $now]);
            $this->stats['url_updated']++;
        }
        if ($documentsComplete && $drawingsComplete) {
            $this->done[$pid] = $now->toDateString(); // incomplete cards are retried next run
        }
        $this->line(sprintf('audit.tsk_enrich.card=%d:%d:%d:%d:%d', $pid, count($photos), count($d['specs']), count($documents), count($drawings)));
    }

    /**
     * Download once into public/$relative (documents and drawings repeat across a series).
     * Returns the relative path, null when the file could not be fetched this time (the card is
     * retried), or SKIP_FILE when it will never fit: larger than MAX_FILE_BYTES or gone (404/410).
     */
    private function storeFile(string $url, string $relative, string $typePrefix): ?string
    {
        if (isset($this->skippedFiles[$url])) {
            return self::SKIP_FILE;
        }
        $path = public_path($relative);
        if (is_file($path) && filesize($path) > 0) {
            // Charts saved before the mark was painted over are cleaned in place, no new request.
            if (str_contains($url, '/api/grafik')) {
                $png = (string) file_get_contents($path);
                $clean = $this->withoutChartWatermark($png);
                if ($clean !== $png) {
                    file_put_contents($path, $clean);
                }
            }

            return $relative;
        }
        $client = fn () => \Illuminate\Support\Facades\Http::timeout(60)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124 Safari/537.36']);
        try {
            // Ask the size first: a 67 MB series catalogue is not worth downloading on every card.
            if ($typePrefix === 'application/pdf') {
                $head = $client()->head($url);
                $length = (int) $head->header('Content-Length');
                if (in_array($head->status(), [404, 410], true) || $length > self::MAX_FILE_BYTES) {
                    return $this->skipFile($url);
                }
            }
            $response = $client()->get($url);
        } catch (\Throwable) {
            return null;
        } finally {
            $this->aqualiderPause();
        }
        if (in_array($response->status(), [404, 410], true)) {
            return $this->skipFile($url);
        }
        $body = $response->body();
        if (strlen($body) > self::MAX_FILE_BYTES) {
            return $this->skipFile($url);
        }
        if (! $response->successful() || ! str_starts_with((string) $response->header('Content-Type'), $typePrefix) || $body === '') {
            return null;
        }
        if (str_contains($url, '/api/grafik')) {
            $body = $this->withoutChartWatermark($body);
        }
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $body);
        $this->stats['files_downloaded']++;

        return $relative;
    }

    private function skipFile(string $url): string
    {
        $this->skippedFiles[$url] = true;
        $this->stats['files_skipped']++;

        return self::SKIP_FILE;
    }

    /**
     * The head/flow chart carries a light «aqualider.by» mark in its top-right corner;
     * the supplier stays hidden on our site, so the mark is painted over.
     */
    public function withoutChartWatermark(string $png): string
    {
        $image = @imagecreatefromstring($png);
        if ($image === false) {
            return $png;
        }
        $w = imagesx($image);
        $h = imagesy($image);
        $box = null;
        // The mark is drawn in a light slate grey (≈195,202,211); grid lines are lighter (≈232).
        for ($y = (int) ($h * 0.04); $y < (int) ($h * 0.12); $y++) {
            for ($x = (int) ($w * 0.80); $x < $w - 6; $x++) {
                $c = imagecolorat($image, $x, $y);
                [$r, $g, $b] = [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
                if ($r >= 170 && $r <= 225 && $b - $r >= 8 && $b - $r <= 30) {
                    $box = $box === null ? [$x, $y, $x, $y] : [min($box[0], $x), min($box[1], $y), max($box[2], $x), max($box[3], $y)];
                }
            }
        }
        if ($box === null) {
            imagedestroy($image);

            return $png;
        }
        imagefilledrectangle($image, $box[0] - 3, $box[1] - 3, min($w - 7, $box[2] + 3), $box[3] + 3, imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    private function generateAiContent(int $pid, string $name, string $rawDesc, array $specs, $now): void
    {
        $enricher = app(AiContentEnricher::class);
        if (! $enricher->isAvailable()) {
            $this->warn("[ai] NOT available (pid={$pid})");
            return;
        }

        $this->line("[ai] {$enricher->providerName()} → pid={$pid} " . mb_substr($name, 0, 40));

        $brand = (string) DB::table('products as p')
            ->join('brands as b', 'b.id', '=', 'p.brand_id')
            ->where('p.id', $pid)->value('b.name');

        $aiContent = $enricher->enrich($name, $brand, $rawDesc, $specs);
        if ($aiContent === null || trim(strip_tags($aiContent)) === '') {
            $this->warn("[ai] enrich() returned null/empty (pid={$pid})");
            return;
        }

        $short = $enricher->shortDescription($name, $brand, $specs)
            ?: mb_substr(trim(strip_tags($aiContent)), 0, 240);

        DB::table('products')->where('id', $pid)->update([
            'content'           => strip_tags($aiContent, '<p><ul><li><strong>'),
            'short_description' => mb_substr(trim($short), 0, 240),
            'meta_description'  => mb_substr(trim($short), 0, 250),
            'updated_at'        => $now,
        ]);
        $this->stats['content']++;
    }

    private function needsContent(object $r): bool
    {
        $arr = json_decode((string) $r->images, true);
        $hasImage = is_array($arr) && array_filter($arr, fn ($x) => is_string($x) && trim($x) !== '' && $x !== '[]');
        $hasContent = trim((string) $r->content) !== '';
        return ! $hasImage || ! $hasContent;
    }

    private function previewTable(array $candidates): void
    {
        $this->table(
            ['article', 'product_id', 'in_stock', 'has_img', 'has_desc', 'card_url'],
            array_map(function ($r) {
                $arr = json_decode((string) $r->images, true);
                $hasImage = is_array($arr) && array_filter($arr, fn ($x) => is_string($x) && trim($x) !== '' && $x !== '[]');
                return [
                    mb_substr((string) $r->supplier_article, 0, 18), $r->product_id,
                    $r->in_stock ? 'да' : 'нет', $hasImage ? 'да' : '—',
                    trim((string) $r->content) !== '' ? 'да' : '—', mb_substr((string) $r->card_url, 0, 60),
                ];
            }, array_slice($candidates, 0, 20))
        );
    }

    /** @return array<string,string> article → card URL from the aqualider.by sitemap */
    private function buildSitemapMap(): array
    {
        $xml = $this->fetchCard('https://aqualider.by/sitemap.xml');
        if ($xml === null) {
            throw new \RuntimeException('Failed to download the aqualider.by sitemap.');
        }
        $map = [];
        $supplierId = DB::table('suppliers')->where('code', self::SUPPLIER_CODE)->value('id');
        $articles = [];
        foreach (DB::table('supplier_products')->where('supplier_id', $supplierId)->pluck('supplier_article') as $article) {
            $key = $this->foldArticle((string) $article);
            $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $key) ?? '', '-'));
            if ($slug !== '') {
                $articles[$slug][] = $key;
                if (ctype_digit($slug)) {
                    $articles[ltrim($slug, '0')][] = $key;
                }
            }
        }
        if (preg_match_all('#<loc>(https://aqualider\.by/p/[^<]+)</loc>#', $xml, $matches)) {
            foreach ($matches[1] as $url) {
                $parts = explode('-', basename((string) parse_url($url, PHP_URL_PATH)));
                $suffix = '';
                while ($parts !== []) {
                    $suffix = array_pop($parts).($suffix !== '' ? '-'.$suffix : '');
                    foreach ($articles[$suffix] ?? [] as $key) {
                        if (isset($map[$key]) && $map[$key] !== $url) {
                            $map[$key] = null; // ambiguous URL suffix: never choose one silently
                        } elseif (! array_key_exists($key, $map)) {
                            $map[$key] = $url;
                        }
                    }
                }
            }
        }
        $map = array_filter($map, fn ($url) => is_string($url));

        return $map;
    }

    // ── XLSX «aqualider» tab → article → card URL ────────────────────────────────

    private function resolveXlsxPath(): string
    {
        $file = $this->option('xlsx-file');
        if ($file !== null) {
            if (! file_exists($file)) {
                throw new \RuntimeException("File not found: {$file}");
            }
            return $file;
        }

        $url = $this->option('sheet-url') ?: self::DEFAULT_SHEET_URL;
        if (! preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $url, $m)) {
            throw new \RuntimeException('Invalid Google Sheets URL.');
        }
        $export = "https://docs.google.com/spreadsheets/d/{$m[1]}/export?format=xlsx";
        $ctx = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => 180, 'follow_location' => 1, 'max_redirects' => 10,
                       'header' => "User-Agent: Mozilla/5.0 (compatible; KotlovBot/1.0)\r\nAccept: */*"],
        ]);
        $bin = @file_get_contents($export, false, $ctx);
        if ($bin === false || $bin === '' || str_starts_with(ltrim($bin), '<')) {
            throw new \RuntimeException('Failed to download the workbook (.xlsx).');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'tsk') . '.xlsx';
        file_put_contents($tmp, $bin);
        return $tmp;
    }

    /**
     * Read the «aqualider» tab from the XLSX and return article → card URL.
     * Hyperlinks live as worksheet relationships (the CSV export drops them);
     * the article sits in column A of the same row.
     *
     * @return array<string,string>
     */
    private function buildAqualiderMap(string $xlsxPath): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($xlsxPath) !== true) {
            throw new \RuntimeException('Cannot open workbook archive.');
        }

        // Locate the «aqualider» sheet file via workbook.xml + its rels.
        $wb  = (string) $zip->getFromName('xl/workbook.xml');
        $rel = (string) $zip->getFromName('xl/_rels/workbook.xml.rels');
        $relTarget = [];
        if (preg_match_all('/<Relationship Id="([^"]+)"[^>]*Target="([^"]+)"/', $rel, $rm)) {
            foreach ($rm[1] as $k => $id) {
                $relTarget[$id] = $rm[2][$k];
            }
        }
        $sheetFile = null;
        if (preg_match_all('/<sheet [^>]*name="([^"]+)"[^>]*r:id="([^"]+)"/', $wb, $sm)) {
            foreach ($sm[1] as $k => $name) {
                if (mb_stripos(html_entity_decode($name), 'aqualider') !== false) {
                    $sheetFile = 'xl/' . ltrim($relTarget[$sm[2][$k]] ?? '', '/');
                    break;
                }
            }
        }
        if ($sheetFile === null) {
            $zip->close();
            throw new \RuntimeException('Sheet «aqualider» not found in the workbook.');
        }

        $sheetXml = (string) $zip->getFromName($sheetFile);
        $relsName = preg_replace('#worksheets/#', 'worksheets/_rels/', $sheetFile) . '.rels';
        $sheetRels = (string) $zip->getFromName($relsName);

        // rId → external hyperlink target
        $hrefById = [];
        if (preg_match_all('/<Relationship Id="([^"]+)"[^>]*Target="([^"]+)"/', $sheetRels, $hm)) {
            foreach ($hm[1] as $k => $id) {
                $hrefById[$id] = html_entity_decode($hm[2][$k]);
            }
        }

        // row number → aqualider URL (any cell hyperlink in the row pointing there)
        $rowUrl = [];
        if (preg_match_all('/<hyperlink ([^>]*)\/?>/', $sheetXml, $hl)) {
            foreach ($hl[1] as $attrs) {
                if (preg_match('/r:id="([^"]+)"/', $attrs, $idm) && preg_match('/ref="[A-Z]+(\d+)"/', $attrs, $rfm)) {
                    $target = $hrefById[$idm[1]] ?? '';
                    if (stripos($target, 'aqualider') !== false) {
                        $rowUrl[(int) $rfm[1]] = $target;
                    }
                }
            }
        }
        if ($rowUrl === []) {
            $zip->close();
            return [];
        }

        $shared = $this->sharedStrings($zip);

        // Stream the sheet; capture column-A value for each linked row.
        $map = [];
        $reader = new \XMLReader();
        $reader->XML($sheetXml);
        $curRow = 0;
        while ($reader->read()) {
            if ($reader->nodeType === \XMLReader::ELEMENT && $reader->name === 'row') {
                $curRow = (int) $reader->getAttribute('r');
            }
            if ($reader->nodeType === \XMLReader::ELEMENT && $reader->name === 'c' && isset($rowUrl[$curRow])) {
                $ref = (string) $reader->getAttribute('r');
                if (preg_replace('/\d+/', '', $ref) !== 'A') {
                    continue;
                }
                $type = $reader->getAttribute('t');
                $xml  = $reader->readOuterXML();
                $val  = preg_match('/<v>(.*?)<\/v>/s', $xml, $vm) ? $vm[1] : '';
                if ($type === 's') {
                    $val = $shared[(int) $val] ?? '';
                }
                $article = $this->foldArticle((string) $val);
                if ($article !== '') {
                    $map[$article] = $rowUrl[$curRow];
                }
            }
        }
        $reader->close();
        $zip->close();
        return $map;
    }

    /** @return array<int,string> shared string table */
    private function sharedStrings(\ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }
        $out = [];
        $reader = new \XMLReader();
        $reader->XML($xml);
        while ($reader->read()) {
            if ($reader->nodeType === \XMLReader::ELEMENT && $reader->name === 'si') {
                $node = new \SimpleXMLElement($reader->readOuterXML());
                $t = '';
                foreach ($node->xpath('.//*[local-name()="t"]') as $tn) {
                    $t .= (string) $tn;
                }
                $out[] = $t;
            }
        }
        $reader->close();
        return $out;
    }
}
