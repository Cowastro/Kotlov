<?php

namespace App\Filament\Resources\YandexShipments\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\YandexShipments\YandexShipmentResource;
use App\Models\Order;
use App\Services\Shipping\YandexDeliveryException;
use App\Services\Shipping\YandexShipmentPayload;
use App\Services\Shipping\YandexShipmentWorkflow;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateYandexShipment extends CreateRecord
{
    protected static string $resource = YandexShipmentResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string
    {
        return 'Расчёт доставки по заказу';
    }

    public function getBreadcrumb(): string
    {
        return 'Расчёт по заказу';
    }

    public function mount(): void
    {
        parent::mount();
        if ($id = (int) request()->query('order')) {
            $order = OrderResource::getEloquentQuery()->findOrFail($id);
            abort_unless(OrderResource::canEdit($order), 403);
            $this->form->fill(app(YandexShipmentPayload::class)->defaults($order));
        }
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Рассчитать стоимость');
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(YandexShipmentWorkflow::class)->quote(Order::findOrFail($data['order_id']), $data, auth()->user());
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

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Предварительная стоимость получена. Курьер не вызван.';
    }
}
