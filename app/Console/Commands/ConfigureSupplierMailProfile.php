<?php

namespace App\Console\Commands;

use App\Models\Supplier;
use App\Models\SupplierMailProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class ConfigureSupplierMailProfile extends Command
{
    protected $signature = 'crm:mail-price-profile {supplier} {--actor=} {--baseline-date=} {--max-price-percent=} {--max-stock-delta=} {--expected-by=} {--days=} {--approve} {--automatic} {--confirm-byn-vat}';

    protected $description = 'Явно подтвердить профиль ежедневного прайса; не импортирует файл и не включает глобальный режим записи';

    public function handle(): int
    {
        $supplier = Supplier::where('code', $this->argument('supplier'))->where('is_active', true)->first();
        $actor = User::find($this->option('actor'));
        $percent = filter_var($this->option('max-price-percent'), FILTER_VALIDATE_FLOAT);
        $stock = filter_var($this->option('max-stock-delta'), FILTER_VALIDATE_INT);
        $days = array_map('intval', explode(',', (string) $this->option('days')));
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->option('baseline-date'));
        } catch (\Throwable) {
            $date = null;
        }
        if (! $supplier || $supplier->code !== 'chisty_bereg' || ! $actor?->is_active || ! $actor->isManager() || ! $this->option('approve') || ! $this->option('confirm-byn-vat') || ! $date || $date->format('Y-m-d') !== $this->option('baseline-date') || $percent === false || $percent <= 0 || $percent > 25 || $stock === false || $stock < 0 || $stock > 100000 || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', (string) $this->option('expected-by')) || array_diff($days, range(1, 7))) {
            $this->error('Нужны действующий менеджер, исходная дата, подтверждение BYN/НДС, пределы цены/остатка и согласованный график.');

            return self::INVALID;
        }
        $existing = SupplierMailProfile::where('supplier_id', $supplier->id)->first();
        if ($existing?->watermark_date && $date->toDateString() < $existing->watermark_date->toDateString()) {
            $this->error('Исходную версию нельзя отодвинуть назад.');

            return self::INVALID;
        }
        SupplierMailProfile::updateOrCreate(['supplier_id' => $supplier->id], ['settings' => ['sender_emails' => ['ex@bereg.by'], 'currency' => 'BYN', 'vat' => 'included', 'max_price_change_percent' => $percent, 'max_stock_change' => $stock, 'expected_by_minsk' => $this->option('expected-by'), 'expected_days' => $days, 'full_snapshot' => false], 'approved_by' => $actor->id, 'approved_at' => now(), 'watermark_date' => $date->toDateString(), 'automatic_updates' => (bool) $this->option('automatic')]);
        $this->info('Профиль сохранён. Глобальное включение обновлений отдельно; цены и остатки не изменены.');

        return self::SUCCESS;
    }
}
