<?php

namespace App\Console\Commands;

use App\Services\Marketplaces\Ozon\OzonClient;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/** Read-only check of the Ozon Seller API key, the cabinet currency and the FBS warehouses. */
class OzonProbeCommand extends Command
{
    protected $signature = 'ozon:probe';

    protected $description = 'Check read-only access to the Ozon Seller API';

    public function handle(OzonClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->error('OZON_CLIENT_ID и OZON_API_KEY не заданы.');
            $this->line('metric.ozon_probe.configured=0');

            return self::FAILURE;
        }
        try {
            $this->line('audit.ozon_probe.currency='.(Str::lower((string) data_get($client->sellerInfo(), 'company.currency')) ?: 'none'));
            $this->line('audit.ozon_probe.key_expires='.(substr((string) ($client->roles()['expires_at'] ?? ''), 0, 10) ?: 'none'));
            $limits = $client->limits();
            $this->line('metric.ozon_probe.create_left='.max(0, (int) data_get($limits, 'daily_create.limit') - (int) data_get($limits, 'daily_create.usage')));
            $warehouses = $client->warehouses();
            foreach ($warehouses as $warehouse) {
                $this->line('audit.ozon_probe.warehouse='.(int) $warehouse['warehouse_id'].':'.(Str::slug((string) ($warehouse['status'] ?? '')) ?: 'none'));
            }
            $this->line('metric.ozon_probe.warehouses='.count($warehouses));
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());
            $this->line('metric.ozon_probe.failed=1');

            return self::FAILURE;
        }
        $this->line('metric.ozon_probe.configured=1');

        return self::SUCCESS;
    }
}
