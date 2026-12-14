<?php

namespace App\Console\Commands;

use App\Models\ProductWarehouseStock;
use App\Models\Supplier;
use App\Models\SupplierMailProfile;
use App\Models\User;
use App\Support\Suppliers\EcokaminChannel;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ConfigureEcokaminMailStock extends Command
{
    protected $signature = 'crm:ecokamin-stock-profile {--actor=} {--baseline-date=} {--min-rows=} {--max-quantity-delta=} {--approve} {--automatic} {--blank-is-zero} {--full-snapshot}';

    protected $description = 'Отдельное подтверждение профиля остатков ЭкоКамина; не включает глобальный импорт и не меняет цены';

    public function handle(): int
    {
        $actor = User::find($this->option('actor'));
        $id = EcokaminChannel::supplierId();
        $min = filter_var($this->option('min-rows'), FILTER_VALIDATE_INT);
        $delta = filter_var($this->option('max-quantity-delta'), FILTER_VALIDATE_FLOAT);
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->option('baseline-date'));
        } catch (\Throwable) {
            $date = null;
        }
        if (! $id || ! $actor?->is_active || ! $actor->isAdmin() || ! $this->option('approve') || ! $date
            || $date->format('Y-m-d') !== $this->option('baseline-date') || $date->isFuture()
            || ! $min || $min < 100 || $min > 10000 || ! $delta || $delta < 1 || $delta > 100000) {
            $this->error('Нужны действующий администратор, исходная дата, минимум строк и предел изменения количества.');

            return self::INVALID;
        }
        try {
            DB::transaction(function () use ($id, $actor, $date, $min, $delta): void {
                $profile = SupplierMailProfile::where('supplier_id', $id)->lockForUpdate()->first()
                    ?? new SupplierMailProfile(['supplier_id' => $id]);
                Supplier::whereKey($id)->where('is_active', true)->lockForUpdate()->firstOrFail();
                $settings = $profile->settings ?? [];
                $latest = max((string) ($settings['ecokamin_stock']['watermark_date'] ?? ''),
                    (string) ProductWarehouseStock::where('supplier_id', $id)->where('warehouse_code', 'ecokamin-moscow')->max('as_of_date'));
                if (substr($latest, 0, 10) > $date->toDateString()) {
                    throw new \RuntimeException('Нельзя отодвинуть применённую дату назад.');
                }
                $settings['ecokamin_stock'] = ['approved_by' => $actor->id, 'approved_at' => now()->toIso8601String(),
                    'automatic' => (bool) $this->option('automatic'), 'blank_is_zero' => (bool) $this->option('blank-is-zero'),
                    'full_snapshot' => (bool) $this->option('full-snapshot'), 'min_rows' => $min,
                    'max_quantity_delta' => $delta, 'watermark_date' => $date->toDateString()];
                $profile->settings = $settings;
                $profile->save();
            });
        } catch (\Throwable $e) {
            $this->error(get_class($e) === \RuntimeException::class ? $e->getMessage() : 'Профиль не сохранён. Проверьте поставщика и повторите.');

            return self::INVALID;
        }
        $this->info('Профиль сохранён отдельно от цен. Глобальный переключатель и список общих ящиков не изменены.');

        return self::SUCCESS;
    }
}
