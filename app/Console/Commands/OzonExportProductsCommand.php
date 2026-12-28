<?php

namespace App\Console\Commands;

use App\Services\Marketplaces\Ozon\OzonCardBuilder;
use App\Services\Marketplaces\Ozon\OzonCatalog;
use App\Services\Marketplaces\Ozon\OzonClient;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends cards of database/data/ozon_products.json to Ozon. Without --apply only checks them against the live
 * dictionaries of Ozon. New goods go to moderation and cannot be bought until they have stock.
 *
 *   php artisan ozon:export-products
 *   php artisan ozon:export-products --offer=KOTLOV-000001 --apply
 */
class OzonExportProductsCommand extends Command
{
    protected $signature = 'ozon:export-products
        {--offer=* : Offer ids (articles) to send; required with --apply}
        {--apply : Send the cards to Ozon}';

    protected $description = 'Check or send the listed product cards to Ozon';

    public function handle(OzonCatalog $catalog, OzonCardBuilder $builder, OzonClient $client): int
    {
        $offers = array_values(array_filter((array) $this->option('offer')));
        if ($this->option('apply') && $offers === []) {
            $this->error('Укажите товары: --offer=АРТИКУЛ.');

            return self::FAILURE;
        }
        $failed = 0;
        $items = [];
        try {
            $rows = $catalog->all();
            foreach (array_diff($offers, array_keys($rows)) as $unknown) {
                $this->line('audit.ozon_export.item='.$this->safe($unknown).':unknown');
                $failed++;
            }
            foreach ($rows as $offerId => $entry) {
                if ($offers !== [] && ! in_array((string) $offerId, $offers, true)) {
                    continue;
                }
                if (empty($entry['card'])) {
                    $this->line('audit.ozon_export.item='.$this->safe($offerId).':manual');

                    continue;
                }
                ['item' => $item, 'problems' => $problems, 'notes' => $notes] = $builder->build((string) $offerId, (array) $entry['card']);
                $this->line('audit.ozon_export.item='.$this->safe($offerId).':'.($problems === [] ? 'ready' : 'problems'));
                foreach ($problems as $problem) {
                    $this->warn('  '.$problem);
                    $this->line('audit.ozon_export.problem='.$this->safe($offerId).':'.Str::slug(Str::limit($problem, 200, '')));
                }
                foreach ($notes as $note) {
                    $this->line('audit.ozon_export.note='.$this->safe($offerId).':'.Str::slug(Str::limit($note, 200, '')));
                }
                $problems === [] ? $items[] = $item : $failed++;
            }
            // All or nothing: a half-sent list is hard to notice.
            if ($this->option('apply') && $failed === 0 && $items !== []) {
                $failed += $this->send($client, $items);
            }
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());
            $failed++;
        }
        $this->line('metric.ozon_export.ready='.count($items));
        $this->line('metric.ozon_export.failed='.$failed);

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param  list<array<string, mixed>>  $items */
    private function send(OzonClient $client, array $items): int
    {
        $failed = 0;
        foreach (array_chunk($items, 100) as $chunk) {
            $task = $client->importProducts($chunk);
            $this->line('audit.ozon_export.task='.$task);
            $answer = [];
            for ($i = 0; $i < 12; $i++) {
                Sleep::for(5)->seconds();
                $answer = $client->importInfo($task);
                if ($answer !== [] && ! collect($answer)->contains(fn (array $row): bool => ($row['status'] ?? '') === 'pending')) {
                    break;
                }
            }
            foreach ($answer as $row) {
                $status = (string) ($row['status'] ?? 'unknown');
                $this->line('audit.ozon_export.sent='.$this->safe($row['offer_id'] ?? '').':'.(Str::slug($status, '_') ?: 'unknown'));
                foreach ((array) ($row['errors'] ?? []) as $error) {
                    $text = (string) ($error['message'] ?? $error['description'] ?? $error['code'] ?? '');
                    $this->warn('  '.$text);
                    $this->line('audit.ozon_export.problem='.$this->safe($row['offer_id'] ?? '').':'.(Str::slug(Str::limit($text, 200, '')) ?: 'none'));
                }
                $failed += (int) ! in_array($status, ['imported', 'skipped'], true);
            }
            $failed += max(0, count($chunk) - count($answer));
        }

        return $failed;
    }

    private function safe(mixed $offerId): string
    {
        return preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $offerId) ?: 'none';
    }
}
