<?php

namespace App\Filament\Resources\Orders\Actions;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Services\Orders\OrderArchiveRestorer;
use App\Services\Orders\OrderManagerAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

final class RestoreOrderFromArchiveAction
{
    public static function make(?\Closure $afterRestore = null): Action
    {
        return Action::make('restoreFromArchive')
            ->label('Вернуть из архива')->icon('heroicon-o-arrow-uturn-left')->color('success')
            ->authorize(fn (Order $record): bool => auth()->user()
                && app(OrderManagerAccess::class)->allows(auth()->user(), $record) && OrderResource::canEdit($record))
            ->visible(fn (Order $record): bool => $record->archived_at !== null && $record->status === 'cancelled')
            ->disabled(fn (Order $record): bool => ! app(OrderArchiveRestorer::class)->previousTransition($record))
            ->tooltip(fn (Order $record): ?string => app(OrderArchiveRestorer::class)->previousTransition($record)
                ? null : 'Прежний этап не найден. Проверьте историю заказа.')
            ->modalHeading('Вернуть заказ из архива?')
            ->modalDescription(function (Order $record): string {
                $transition = app(OrderArchiveRestorer::class)->previousTransition($record);

                return 'Прежний этап: '.(Order::STATUSES[$transition?->status_from] ?? 'не найден')
                    .'. Восстановление сохранится в истории. Повторных уведомлений клиенту не будет.';
            })
            ->modalSubmitActionLabel('Вернуть из архива')
            ->fillForm(fn (Order $record): array => [
                'transition_id' => app(OrderArchiveRestorer::class)->previousTransition($record)?->id,
            ])
            ->schema([Hidden::make('transition_id')->required()->rules(['integer'])])
            ->action(function (Order $record, array $data) use ($afterRestore): void {
                try {
                    app(OrderArchiveRestorer::class)->restore($record, auth()->user(), (int) $data['transition_id']);
                } catch (ValidationException $exception) {
                    Notification::make()->warning()->title('Заказ не восстановлен')
                        ->body(collect($exception->errors())->flatten()->first())->send();

                    return;
                }
                $record->refresh();
                if ($afterRestore) {
                    $afterRestore();
                }
                Notification::make()->success()->title('Заказ возвращён из архива')
                    ->body('Этап: '.Order::STATUSES[$record->status].'. Клиенту уведомления не отправлялись.')->send();
            });
    }
}
