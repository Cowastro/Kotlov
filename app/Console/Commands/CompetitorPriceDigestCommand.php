<?php

namespace App\Console\Commands;

use App\Filament\Resources\CompetitorPrices\CompetitorPriceResource;
use App\Models\User;
use App\Services\Market\CompetitorPriceComparison;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;

/** Morning note to managers: where we are dearer than hot.by / teplodvor.by and where the price can go up. */
class CompetitorPriceDigestCommand extends Command
{
    protected $signature = 'market:competitor-digest';

    protected $description = 'Notify managers about competitor price differences (no price is changed).';

    public function handle(CompetitorPriceComparison $comparison): int
    {
        $digest = $comparison->digest();
        $this->line('metric.competitor_digest dearer='.$digest['dearer'].' cheaper='.$digest['cheaper'].' same='.$digest['same'].' total='.$digest['total'].' unconfirmed='.$digest['unconfirmed']);
        if ($digest['total'] === 0) {
            return self::SUCCESS;
        }

        $recipients = User::query()->whereIn('role', ['admin', 'manager'])->where('is_active', true)->get();
        if ($recipients->isEmpty()) {
            return self::SUCCESS;
        }

        Notification::make()
            ->title('Цены конкурентов: мы дороже в '.$digest['dearer'].' '.($digest['dearer'] % 10 === 1 && $digest['dearer'] % 100 !== 11 ? 'товаре' : 'товарах'))
            ->body('Можно поднять цену: '.$digest['cheaper'].'. Совпадает: '.$digest['same'].'. Всего сравнений: '.$digest['total']
                .($digest['unconfirmed'] ? '. Проверить сопоставление: '.$digest['unconfirmed'].'.' : '.'))
            ->icon('heroicon-o-scale')
            ->iconColor($digest['dearer'] > 0 ? 'danger' : 'success')
            ->actions([
                Action::make('open')->label('Открыть отчёт')->url(CompetitorPriceResource::getUrl('index', panel: 'admin'))->markAsRead(),
            ])
            ->sendToDatabase($recipients);

        return self::SUCCESS;
    }
}
