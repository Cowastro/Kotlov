<?php

namespace App\Console\Commands;

use App\Services\Marketplaces\Ozon\OzonCatalog;
use App\Services\Marketplaces\Ozon\OzonClient;
use App\Services\Marketplaces\Ozon\OzonStock;
use Illuminate\Console\Command;
use Throwable;

/**
 * Stock of our own 1C warehouse → the FBS warehouse on Ozon, for the goods of ozon_products.json only.
 * Free stock minus Ozon and site orders 1C does not know of (OzonHolds), at most «stock_limit». Without --apply nothing is sent,
 * and with it only while the sending is switched on. --zero takes the goods off sale and works at any time.
 */
class OzonSyncStockCommand extends Command
{
    protected $signature = 'ozon:sync-stock {--apply : Send the stock to Ozon} {--zero : Send 0 for every listed good}';

    protected $description = 'Send the free 1C stock of the listed goods to Ozon';

    public function handle(OzonCatalog $catalog, OzonStock $stock, OzonClient $client): int
    {
        $warehouse = (int) config('services.ozon.warehouse_id');
        if ($this->option('apply') && $warehouse <= 0) {
            $this->error('OZON_WAREHOUSE_ID не задан: сначала создайте склад в кабинете Ozon.');

            return self::FAILURE;
        }
        if ($this->option('apply') && ! $this->option('zero') && ! config('services.ozon.stock_sync_enabled')) {
            $this->error('Отправка остатков в Ozon выключена (OZON_STOCK_SYNC_ENABLED).');

            return self::FAILURE;
        }
        $sent = $failed = 0;
        try {
            $remote = $warehouse > 0 && $client->isConfigured() ? $client->warehouseStocks($warehouse) : [];
            $changes = [];
            foreach ($catalog->all() as $offerId => $entry) {
                $row = $remote[(string) $offerId] ?? [];
                $reserved = (int) ($row['reserved'] ?? 0);
                $now = isset($row['present']) ? (int) $row['present'] - $reserved : null;
                ['stock' => $free, 'reason' => $reason] = $this->option('zero')
                    ? ['stock' => 0, 'reason' => 'switched_off']
                    : $stock->available((string) $offerId, (array) $entry, $reserved);
                $this->line(sprintf('audit.ozon_stock.item=%s:%s:%d:%s', preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $offerId), $now ?? 'none', $free, $reason));
                if ($now !== $free && ! ($now === null && $free === 0)) {
                    $changes[] = ['offer_id' => (string) $offerId, 'stock' => $free, 'warehouse_id' => $warehouse];
                }
            }
            $this->line('metric.ozon_stock.changes='.count($changes));
            foreach ($this->option('apply') ? array_chunk($changes, 100) : [] as $chunk) {
                $answer = collect($client->updateStocks($chunk));
                foreach ($chunk as $change) {
                    $ok = (bool) data_get($answer->firstWhere('offer_id', $change['offer_id']), 'updated', false);
                    $ok ? $sent++ : $failed++;
                    if (! $ok) {
                        $this->warn($change['offer_id'].': Ozon не принял остаток '.json_encode(data_get($answer->firstWhere('offer_id', $change['offer_id']), 'errors', []), JSON_UNESCAPED_UNICODE));
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());
            $failed++;
        }
        $this->line('metric.ozon_stock.sent='.$sent);
        $this->line('metric.ozon_stock.failed='.$failed);

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
