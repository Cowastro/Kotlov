<?php

namespace App\Filament\Resources\YandexShipments\Pages;

use App\Filament\Resources\YandexShipments\YandexShipmentResource;
use App\Services\Shipping\YandexDeliveryException;
use App\Services\Shipping\YandexShipmentPayload;
use App\Services\Shipping\YandexShipmentWorkflow;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditYandexShipment extends EditRecord
{
    protected static string $resource = YandexShipmentResource::class;

    public function getTitle(): string
    {
        return $this->record->claim_id ? 'Изменить заявку Яндекс Доставки' : 'Изменить расчёт доставки';
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return app(YandexShipmentPayload::class)->formValues($this->record);
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label($this->record->claim_id ? 'Применить изменения у Яндекса без вызова курьера' : 'Пересчитать стоимость');
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return $record->claim_id ? app(YandexShipmentWorkflow::class)->amend($record, $data, auth()->user()) : app(YandexShipmentWorkflow::class)->quote($record->order, $data, auth()->user());
        } catch (YandexDeliveryException|ValidationException $error) {
            Notification::make()->danger()->title('Не удалось завершить действие')->body($error instanceof ValidationException ? $error->validator->errors()->first() : $error->getMessage())->send();
            if ($error instanceof ValidationException) {
                throw $error;
            }
            throw ValidationException::withMessages(['data.order_id' => $error->getMessage()]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return YandexShipmentResource::getUrl('view', ['record' => $this->record]);
    }
}
