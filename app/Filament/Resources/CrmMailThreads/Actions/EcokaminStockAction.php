<?php

namespace App\Filament\Resources\CrmMailThreads\Actions;

use App\Models\CrmMailThread;
use App\Services\Suppliers\EcokaminMailStockImport;
use Filament\Actions\Action;

final class EcokaminStockAction
{
    public static function make(): Action
    {
        $message = fn (CrmMailThread $record) => $record->messages()->where('direction', 'incoming')->latest('id')->get()
            ->first(fn ($m) => app(EcokaminMailStockImport::class)->candidate($m));

        return Action::make('previewEcokaminStock')->label('Остатки ЭкоКамина')->icon('heroicon-o-table-cells')->color('gray')
            ->authorize(fn () => auth()->user()?->is_active && auth()->user()?->isManager())
            ->visible(fn (CrmMailThread $record) => $message($record) !== null)
            ->modalHeading('Проверка остатков ЭкоКамина — без записи')
            ->modalSubmitAction(false)
            ->modalContent(function (CrmMailThread $record) use ($message) {
                try {
                    $result = app(EcokaminMailStockImport::class)->inspect($message($record));
                } catch (\Throwable $e) {
                    $result = ['error' => get_class($e) === \RuntimeException::class ? $e->getMessage() : 'Не удалось прочитать файл.'];
                }

                return view('filament.crm-mail.ecokamin-stock-preview', ['result' => $result]);
            });
    }
}
