<?php

namespace App\Filament\Resources\Orders\Actions;

use App\Models\OrderItem;
use App\Services\Orders\OrderItemRecommendation;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;

final class OrderItemRecommendationAction
{
    public static function make(bool $forItem = false): Action
    {
        return Action::make($forItem ? 'recommendItem' : 'itemRecommendations')->label('Что предложить / у кого закупить')->icon('heroicon-o-magnifying-glass')->color('gray')
            ->visible(fn ($record) => app(OrderItemRecommendation::class)->allowed(auth()->user(), $record instanceof OrderItem ? $record->order : $record))
            ->modal()->modalHeading('Рекомендации по позиции — только просмотр')->modalWidth('4xl')->modalSubmitAction(false)->modalCancelActionLabel('Закрыть')
            ->schema([
                Select::make('item_id')->label('Позиция')->hidden($forItem)->dehydrated(false)->options(fn ($record) => ($record instanceof OrderItem ? $record->order : $record)->items->pluck('product_name', 'id'))->default(fn ($record) => $record instanceof OrderItem ? $record->id : $record->items->first()?->id)->live(),
                Placeholder::make('recommendation')->hiddenLabel()->content(function ($record, Get $get) use ($forItem) {
                    $order = $record instanceof OrderItem ? $record->order : $record;
                    $id = $forItem ? $record->id : (int) ($get('item_id') ?? $order->items->first()?->id);
                    abort_unless($order->items()->whereKey($id)->exists(), 403);

                    return view('filament.resources.orders.item-recommendations', ['preview' => app(OrderItemRecommendation::class)->preview($id, auth()->user())]);
                }),
            ]);
    }
}
