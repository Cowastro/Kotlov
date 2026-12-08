<?php

namespace App\Filament\Resources\YandexShipments\Pages;

use App\Filament\Resources\YandexShipments\YandexShipmentResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListYandexShipments extends ListRecords
{
    protected static string $resource = YandexShipmentResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Рассчитать доставку заказа')];
    }
}
