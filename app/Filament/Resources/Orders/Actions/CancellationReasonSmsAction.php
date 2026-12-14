<?php

namespace App\Filament\Resources\Orders\Actions;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Services\Orders\OrderManagerAccess;
use App\Services\Orders\OrderStatusSmsNotifier;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

final class CancellationReasonSmsAction
{
    public static function make(): Action
    {
        return Action::make('cancellation_reason_sms')
            ->label('Отправить причину отмены')->icon('heroicon-o-chat-bubble-left-ellipsis')
            ->authorize(fn (Order $record): bool => auth()->user() && app(OrderManagerAccess::class)->allows(auth()->user(), $record) && OrderResource::canEdit($record))
            ->visible(fn (Order $record): bool => app(OrderStatusSmsNotifier::class)->canClarifyCancellation($record))
            ->modalHeading('Отправить причину отмены')->modalWidth('md')
            ->modalDescription('Одно уточнение к общему СМС. Статус заказа не изменится. Внутренний комментарий не отправляется.')
            ->modalSubmitActionLabel('Подтвердить и поставить СМС в очередь')
            ->fillForm(fn (Order $record): array => [
                // Only an exact saved label is a safe default; free text is never interpreted.
                'reason_type' => array_search($record->archive_reason, Order::CLOSURE_REASONS, true) ?: null,
            ])
            ->schema([
                Select::make('reason_type')->label('Причина отмены')
                    ->options(Order::CLOSURE_REASONS)->required()->live()->native(false),
                TextEntry::make('recipient')->label('Телефон из заказа')
                    ->state(fn (Order $record): string => (string) $record->customer_phone),
                TextEntry::make('sms_preview')->label('Текст СМС')
                    ->state(fn (Order $record, Get $get): string => app(OrderStatusSmsNotifier::class)
                        ->cancellationMessage($record, $get('reason_type'))),
            ])
            ->action(function (Order $record, array $data, Schema $schema): void {
                try {
                    $queued = app(OrderStatusSmsNotifier::class)->queueCancellationReason($record, $data['reason_type']);
                } catch (ValidationException $error) {
                    $prefix = $schema->getStatePath();
                    throw ValidationException::withMessages(collect($error->errors())->mapWithKeys(
                        fn (array $messages, string $field): array => [($prefix ? $prefix.'.' : '').$field => $messages]
                    )->all());
                }
                Notification::make()->success()->title($queued ? 'Уточнение поставлено в очередь СМС' : 'Уточнение уже добавлено')
                    ->body('Статус отправки — в истории этапов и действий заказа.')->send();
            });
    }
}
