<?php

namespace App\Console\Commands;

use App\Services\Marketplaces\Ozon\OzonClient;
use App\Services\Marketplaces\Ozon\OzonPull;
use Illuminate\Console\Command;

/** Ozon → site: goods and orders for /admin/ozon. Nothing is changed on Ozon. */
class OzonPullCommand extends Command
{
    protected $signature = 'ozon:pull';

    protected $description = 'Read the state of our goods and the orders from Ozon';

    public function handle(OzonClient $client, OzonPull $pull): int
    {
        if (! $client->isConfigured()) {
            $this->error('OZON_CLIENT_ID и OZON_API_KEY не заданы.');

            return self::FAILURE;
        }
        $result = $pull->run();
        foreach ($result['errors'] as $error) {
            $this->error($error);
        }
        foreach (['listings', 'fees', 'postings', 'notified'] as $key) {
            $this->line('metric.ozon_pull.'.$key.'='.$result[$key]);
        }
        $this->line('metric.ozon_pull.failed='.count($result['errors']));

        return $result['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
