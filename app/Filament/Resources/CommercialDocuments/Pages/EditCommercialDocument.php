<?php

namespace App\Filament\Resources\CommercialDocuments\Pages;

use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Services\CommercialDocuments\CommercialDocumentClientResolver;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditCommercialDocument extends EditRecord
{
    protected static string $resource = CommercialDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }

    private bool $calculationReset = false;

    protected function afterFill(): void
    {
        if ($this->record->calculation_method) {
            Notification::make()->warning()->title('У счёта сохранён расчёт НДС по строкам')
                ->body('После сохранения изменений расчёт сбросится. Перед выгрузкой в 1С откройте «Расчёт счёта» заново.')
                ->persistent()->send();
        }
    }

    protected function beforeSave(): void
    {
        if (! $this->record->calculation_method) {
            return;
        }
        // Edited lines would no longer match the reviewed net prices: drop the calculation before the
        // items are saved, so they are totalled the ordinary way. 1C product mappings are kept.
        $this->record->forceFill(['calculation_method' => null, 'net_total' => null, 'vat_total' => null])->saveQuietly();
        $this->record->items()->update([
            'accounting_unit' => null, 'accounting_quantity' => null, 'net_unit_price' => null,
            'net_total' => null, 'vat_amount' => null,
        ]);
        $this->calculationReset = true;
    }

    protected function afterSave(): void
    {
        app(CommercialDocumentClientResolver::class)->sync($this->record);
        $this->record->recalculate();
        if ($this->calculationReset) {
            Notification::make()->warning()->title('Расчёт счёта сброшен')
                ->body('Перед выгрузкой в 1С откройте «Расчёт счёта» и сохраните его заново.')->send();
        }
    }

    protected function getRedirectUrl(): string
    {
        return CommercialDocumentResource::getUrl('view', ['record' => $this->record]);
    }
}
