<?php

namespace App\Console\Commands;

use App\Models\OzonListing;
use App\Services\Marketplaces\Ozon\OzonBarcodes;
use App\Services\Marketplaces\Ozon\OzonClient;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/** 1C → Ozon: adds the barcodes 1C has. Run with --read first; without --apply only the plan is shown. */
class OzonBarcodesCommand extends Command
{
    protected $signature = 'ozon:barcodes {--read : ask the 1C agent for the barcodes} {--offer=* : only these offer_id} {--apply : add them on Ozon}';

    protected $description = 'Add to Ozon the barcodes our 1C already has';

    public function handle(OzonBarcodes $barcodes, OzonClient $client): int
    {
        try {
            if ($this->option('read')) {
                $this->line('metric.ozon_barcodes.queued='.$barcodes->enqueue()->id);

                return self::SUCCESS;
            }
            $plan = $barcodes->plan();
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($this->option('offer') !== []) {
            $plan = array_intersect_key($plan, array_flip($this->option('offer')));
        }
        $listings = OzonListing::query()->whereIn('offer_id', array_map('strval', array_keys($plan)))->get()->keyBy('offer_id');
        $new = [];
        foreach ($plan as $offerId => $row) {
            $listing = $listings->get((string) $offerId);
            $reason = $row['reason'] === 'ok' && (! $listing?->sku || $listing->barcodes === null) ? 'not_on_ozon' : $row['reason'];
            $missing = $reason === 'ok' ? array_values(array_diff($row['codes'], $listing->barcodes)) : [];
            foreach ($missing as $code) {
                $new[] = ['barcode' => $code, 'sku' => (int) $listing->sku, 'offer_id' => (string) $offerId];
            }
            $this->line('audit.ozon_barcodes.item='.$this->id((string) $offerId).':'.($reason === 'ok' && $missing === [] ? 'already' : $reason).':'.(implode(',', $row['codes']) ?: '-'));
        }
        foreach (collect($plan)->countBy('reason') as $reason => $count) {
            $this->line('metric.ozon_barcodes.'.$reason.'='.$count);
        }
        $this->line('metric.ozon_barcodes.new='.count($new));
        if (! $this->option('apply') || $new === []) {
            return self::SUCCESS;
        }

        foreach (array_chunk($new, 100) as $chunk) {
            try {
                $errors = $client->addBarcodes($chunk);
            } catch (Throwable $e) {
                report($e);
                $this->error($e->getMessage());
                // The Actions log shows only lines of this shape.
                $this->line('audit.ozon_barcodes.failed='.(Str::limit(Str::slug($e->getMessage()), 250, '') ?: 'unknown'));

                return self::FAILURE;
            }
            foreach ($errors as $error) {
                $this->line('audit.ozon_barcodes.refused='.$this->id((string) (collect($chunk)->firstWhere('barcode', $error['barcode'])['offer_id'] ?? 'unknown')).':'.Str::limit(Str::slug($error['message']) ?: 'no-reason', 120, ''));
            }
        }
        // Not the answer but the card tells what was taken.
        $taken = 0;
        foreach (array_chunk(array_values(array_unique(array_column($new, 'offer_id'))), 100) as $offers) {
            foreach ($client->products($offers) as $item) {
                if (is_array($item['barcodes'] ?? null)) {
                    $codes = array_values(array_filter(array_map('strval', $item['barcodes'])));
                    $listings->get((string) $item['offer_id'])?->update(['barcodes' => $codes]);
                    $taken += count(array_filter($new, fn (array $row): bool => $row['offer_id'] === (string) $item['offer_id'] && in_array($row['barcode'], $codes, true)));
                }
            }
        }
        $this->line('metric.ozon_barcodes.taken='.$taken);

        return self::SUCCESS;
    }

    private function id(string $offerId): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_-]/', '_', $offerId);
    }
}
