<?php

namespace App\Filament\Resources\FinshopOrders;

use App\Filament\Resources\FinshopOrders\Pages\ListFinshopOrders;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Services\Orders\FinshopOrderQueue;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class FinshopOrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $slug = 'finshop-orders';

    protected static ?string $pluralModelLabel = 'Рассрочки';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return 'Продажи';
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->is_active && auth()->user()?->isManager() && OrderResource::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return OrderResource::getEloquentQuery()->where('payment_type', 'installment_6')
            ->with(['finshopApplication', 'manager:id,name', 'items:id,order_id,fulfillment_confirmed_at']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (Order $record): ?string => OrderResource::canView($record)
                ? OrderResource::getUrl('view', ['record' => $record]) : null)
            ->columns([
                TextColumn::make('number')->label('Заказ')->searchable()->sortable()
                    ->description(fn (Order $record): string => $record->customer_name),
                TextColumn::make('total')->label('Сумма')->money('BYN')->sortable(),
                TextColumn::make('finshopApplication.number')->label('Заявка Finshop')->searchable()
                    ->placeholder('—')
                    ->url(fn (Order $record): ?string => $record->finshopApplication?->portalUrl())
                    ->openUrlInNewTab(),
                TextColumn::make('finshop_status')->label('Статус Finshop')->badge()
                    ->state(fn (Order $record): string => FinshopOrderQueue::status($record))
                    ->color(fn (Order $record): string => FinshopOrderQueue::statusColor($record))
                    ->icon('heroicon-m-credit-card'),
                TextColumn::make('finshop_next')->label('Что сделать')->wrap()
                    ->state(fn (Order $record): string => FinshopOrderQueue::next($record))
                    ->url(fn (Order $record): ?string => OrderResource::canView($record)
                        ? FinshopOrderQueue::orderUrl($record) : null),
                TextColumn::make('manager.name')->label('Ответственный')->wrap()->placeholder('Не назначен'),
            ])
            ->emptyStateHeading('Заказов с рассрочкой нет');
    }

    public static function getPages(): array
    {
        return ['index' => ListFinshopOrders::route('/')];
    }
}
