<?php

namespace App\Filament\Resources\FinshopOrders\Pages;

use App\Filament\Resources\FinshopOrders\FinshopOrderResource;
use App\Services\Orders\FinshopOrderQueue;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListFinshopOrders extends ListRecords
{
    protected static string $resource = FinshopOrderResource::class;

    public function getDefaultActiveTab(): string|int|null
    {
        return 'work';
    }

    public function getTabs(): array
    {
        return [
            'work' => Tab::make('В работе')->modifyQueryUsing(fn (Builder $query): Builder => $query->operationallyActive()),
            'attention' => Tab::make('Нужна реакция')->modifyQueryUsing(FinshopOrderQueue::attention(...)),
            'all' => Tab::make('Все'),
        ];
    }
}
