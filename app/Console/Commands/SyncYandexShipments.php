<?php

namespace App\Console\Commands;

use App\Models\YandexShipment;
use App\Services\Shipping\YandexShipmentWorkflow;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncYandexShipments extends Command
{
    protected $signature = 'yandex:sync-shipments {--limit=50}';

    protected $description = 'Read due Yandex delivery statuses without creating or confirming claims';

    public function handle(YandexShipmentWorkflow $workflow): int
    {
        $count = 0;
        $failed = 0;
        $rows = YandexShipment::whereNotNull('claim_id')->whereNotNull('next_check_at')->where('next_check_at', '<=', now())->orderBy('next_check_at')->limit(min(100, max(1, (int) $this->option('limit'))))->get();
        foreach ($rows as $row) {
            try {
                $workflow->refresh($row);
                $count++;
            } catch (\Throwable $error) {
                Log::warning('Yandex shipment status sync failed', ['shipment_id' => $row->id, 'error_type' => $error::class]);
                $row->update(['next_check_at' => now()->addMinutes(5)]);
                $failed++;
            }
        }
        $this->info('Проверено заявок: '.$count.'; не удалось проверить: '.$failed);

        return self::SUCCESS;
    }
}
