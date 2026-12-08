<?php

namespace App\Console\Commands;

use App\Models\CrmMailMessage;
use App\Models\SupplierMailBatch;
use App\Models\SupplierMailProfile;
use App\Models\User;
use App\Services\OfficeAssistant\MailMeaning;
use App\Services\Suppliers\BeregMailPrice;
use Illuminate\Console\Command;

final class ApplySupplierMailPrice extends Command
{
    protected $signature = 'crm:mail-price-apply {message?} {--actor=} {--apply} {--rollback-batch=}';

    protected $description = 'По умолчанию предварительный расчёт; применение и откат только с явным --apply и действующим менеджером';

    public function handle(MailMeaning $meaning, BeregMailPrice $prices): int
    {
        $actor = User::find($this->option('actor'));
        try {
            if ($this->option('rollback-batch')) {
                if (! $this->option('apply') || ! $actor) {
                    throw new \RuntimeException('Для отката укажите --apply и --actor.');
                }
                $prices->rollback(SupplierMailBatch::findOrFail($this->option('rollback-batch')), $actor);
                $this->info('Пакет отменён с проверкой последующих изменений.');

                return self::SUCCESS;
            }
            $m = CrmMailMessage::where('direction', 'incoming')->findOrFail($this->argument('message'));
            $p = $meaning->inspect($m)['price_preview'];
            if (! $p) {
                throw new \RuntimeException('Нет подтверждённого предварительного расчёта прайса.');
            }
            if (! $this->option('apply')) {
                $this->line(json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }
            if (! $actor) {
                throw new \RuntimeException('Укажите --actor.');
            }
            $batch = $prices->apply(SupplierMailProfile::findOrFail($p['profile_id']), $p, $actor);
            $this->info('Применён пакет №'.$batch->id.'. Изменены только закупочные цены и остатки.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
