<?php

namespace App\Console\Commands;

use App\Models\OzonListing;
use App\Services\Marketplaces\Ozon\OzonCatalog;
use App\Services\Marketplaces\Ozon\OzonClient;
use App\Services\Marketplaces\Ozon\OzonPriceIndex;
use App\Services\Marketplaces\Ozon\OzonPull;
use Illuminate\Console\Command;

/** Ozon → site: goods and orders for /admin/ozon. Nothing is changed on Ozon. */
class OzonPullCommand extends Command
{
    protected $signature = 'ozon:pull';

    protected $description = 'Read the state of our goods and the orders from Ozon';

    public function handle(OzonClient $client, OzonPull $pull, OzonCatalog $catalog): int
    {
        if (! $client->isConfigured()) {
            $this->error('OZON_CLIENT_ID и OZON_API_KEY не заданы.');

            return self::FAILURE;
        }
        $result = $pull->run();
        foreach ($result['errors'] as $error) {
            $this->error($error);
        }
        foreach (['listings', 'fees', 'ratings', 'postings', 'notified'] as $key) {
            $this->line('metric.ozon_pull.'.$key.'='.$result[$key]);
        }
        // Shows whether Ozon really sends these fields.
        $listings = OzonListing::query()->whereIn('offer_id', array_map('strval', array_keys($catalog->all())))->get();
        foreach (array_keys(OzonPriceIndex::LABELS) as $color) {
            $this->line('metric.ozon_pull.index_'.$color.'='.$listings->filter(fn (OzonListing $l): bool => ($l->price_index['color'] ?? null) === $color)->count());
        }
        $this->line('metric.ozon_pull.index_unknown='.$listings->whereNull('price_index')->count());
        $this->line('metric.ozon_pull.barcode_unknown='.$listings->whereNull('barcodes')->count());
        $this->line('metric.ozon_pull.barcode_missing='.$listings->filter(fn (OzonListing $l): bool => $l->barcodes === [])->count());
        $this->line('metric.ozon_pull.failed='.count($result['errors']));

        return $result['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
