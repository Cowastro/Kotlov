<?php

namespace App\Filament\Resources\OneCItems\Actions;

use App\Filament\Resources\OneCAgentTasks\OneCAgentTaskResource;
use App\Models\OneCReference;
use App\Services\Integrations\OneCBridge\OneCItemRequisites;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

final class OneCRequisitesActions
{
    public static function read(): BulkAction
    {
        return BulkAction::make('readRequisites')->label('Прочитать реквизиты из 1С')->icon('heroicon-o-arrow-path')
            ->requiresConfirmation()->modalHeading('Прочитать штатные реквизиты выбранных карточек?')
            ->modalDescription('До 100 карточек за раз. Изготовитель, страна и импортёр читаются из 1С по точным ID. Записи в 1С нет; после ответа агента обновите таблицу.')
            ->action(function (Collection $records, BulkAction $action): void {
                try {
                    $task = app(OneCItemRequisites::class)->read($records->pluck('ref_key')->all(), auth()->user());
                    Notification::make()->success()->title('Чтение 1С · задача №'.$task->id)->body('Обновите таблицу после ответа агента.')->send();
                } catch (DomainException $e) {
                    Notification::make()->warning()->title($e->getMessage())->send();
                    $action->halt();
                }
            });
    }

    public static function manufacturer(): BulkAction
    {
        return BulkAction::make('assignManufacturer')->label('Заполнить изготовителя в 1С')->icon('heroicon-o-building-office')
            ->modalHeading('Изготовитель выбранных карточек · штатное поле 1С')
            ->modalDescription('Сначала прочитайте реквизиты выбранных карточек. Проверьте каждую строку ниже: один изготовитель будет назначен всему выбору. Цены, заказы, резервы, страна и импортёр не меняются.')
            ->modalContent(fn (Collection $records) => view('filament.onec.requisites-preview', ['records' => $records]))
            ->modalSubmitActionLabel('Записать в 1С и перечитать')
            ->schema([
                Select::make('manufacturer')->label('Существующий изготовитель 1С')->required()->searchable()
                    ->options(fn () => OneCReference::where('kind', 'manufacturer')->where('deletion_mark', false)->orderBy('description')->pluck('description', 'ref_key')->all()),
                Textarea::make('proof')->label('Чем подтверждён изготовитель для всего выбора')->required()->maxLength(250)->rows(2),
                Checkbox::make('replace')->label('Подтверждаю замену уже заполненного изготовителя в перечисленных карточках')->default(false),
                Checkbox::make('reviewed')->label('Проверил весь список и источник. Чужих товаров и групп в выборе нет')->accepted()->required(),
                Hidden::make('nonce')->default(fn () => (string) Str::uuid())->required(),
            ])
            ->action(function (Collection $records, array $data, BulkAction $action): void {
                try {
                    $result = app(OneCItemRequisites::class)->assignManufacturer($records->pluck('ref_key')->all(), $data['manufacturer'], $data['proof'], (bool) ($data['replace'] ?? false), $data['nonce'], auth()->user());
                    Notification::make()->success()->title('Заданий на запись: '.count($result['tasks']).'; уже заполнено: '.$result['unchanged'])
                        ->body('Получение задания не означает запись. Результаты и ошибки — в «Мост 1С», таблица обновится после обратного чтения.')
                        ->actions([Action::make('bridge')->label('Мост 1С')->url(OneCAgentTaskResource::getUrl('index'))])->send();
                } catch (DomainException $e) {
                    Notification::make()->warning()->title($e->getMessage())->send();
                    $action->halt();
                }
            });
    }
}
