<?php

namespace App\Filament\Resources\OneCItems\Actions;

use App\Filament\Resources\OneCAgentTasks\OneCAgentTaskResource;
use App\Models\OneCReference;
use App\Services\Integrations\OneCBridge\OneCItemRequisites;
use App\Services\ProductLabels\FerritLabels;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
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
            ->modalDescription('До 100 карточек за раз. Изготовитель, страна, импортёр и штрихкоды читаются из 1С по точным ID. Записи в 1С нет; после ответа агента обновите таблицу.')
            ->action(function (Collection $records, BulkAction $action): void {
                try {
                    $task = app(OneCItemRequisites::class)->read($records->pluck('ref_key')->all(), auth()->user(), null, true);
                    Notification::make()->success()->title('Чтение 1С · задача №'.$task->id)->body('Обновите таблицу после ответа агента.')->send();
                } catch (DomainException $e) {
                    Notification::make()->warning()->title($e->getMessage())->send();
                    $action->halt();
                }
            });
    }

    private static function preview(Collection $records): array
    {
        $service = app(FerritLabels::class);
        $plans = [];
        if ($records->count() > OneCItemRequisites::MAX_ITEMS) {
            throw new DomainException('Выберите до 100 карточек.');
        }
        foreach ($records as $record) {
            try {
                $plans[$record->ref_key] = $service->prepare($record, $service->template());
            } catch (DomainException $e) {
                $plans[$record->ref_key] = ['error' => $e->getMessage()];
            }
        }
        ksort($plans);

        return $plans;
    }

    private static function signature(array $plans): string
    {
        return hash_hmac('sha256', json_encode($plans, JSON_THROW_ON_ERROR), config('app.key'));
    }

    public static function manufacturer(): BulkAction
    {
        return BulkAction::make('assignManufacturer')->label('Заполнить данные')->icon('heroicon-o-pencil-square')
            ->modalHeading('Заполнить данные выбранных карточек')
            ->modalSubmitActionLabel('Сохранить и перечитать')
            ->fillForm(fn (Collection $records) => [
                'mode' => 'labels', 'nonce' => (string) Str::uuid(),
                'digest' => $records->count() <= OneCItemRequisites::MAX_ITEMS ? self::signature(self::preview($records)) : '',
            ])
            ->schema([
                Select::make('mode')->label('Какие данные заполнить')->options([
                    'labels' => 'Этикетки · Теплов и Сухов · Феррит 430',
                    'maker' => 'Только изготовитель в 1С',
                ])->live()->required()->in(['labels', 'maker']),
                Hidden::make('digest'),
                View::make('filament.onec.requisites-preview')
                    ->viewData(fn ($livewire) => ['records' => $livewire->getSelectedTableRecords()])
                    ->visible(fn (Get $get) => $get('mode') === 'maker'),
                View::make('filament.onec.ferrit-preview')
                    ->viewData(function ($livewire) {
                        $records = $livewire->getSelectedTableRecords();

                        return ['records' => $records, 'plans' => $records->count() <= 100 ? self::preview($records) : []];
                    })->visible(fn (Get $get) => $get('mode') === 'labels'),
                Select::make('manufacturer')->visible(fn (Get $get) => $get('mode') === 'maker')->label('Существующий изготовитель 1С')->required()->searchable()
                    ->options(fn () => OneCReference::where('kind', 'manufacturer')->where('deletion_mark', false)->orderBy('description')->pluck('description', 'ref_key')->all()),
                Textarea::make('proof')->visible(fn (Get $get) => $get('mode') === 'maker')->label('Чем подтверждён изготовитель для всего выбора')->required()->maxLength(250)->rows(2),
                Checkbox::make('replace')->visible(fn (Get $get) => $get('mode') === 'maker')->label('Подтверждаю замену уже заполненного изготовителя в перечисленных карточках')->default(false),
                Checkbox::make('reviewed')->label('Проверил весь список и источник. Чужих товаров и групп в выборе нет')->accepted()->required(),
                Hidden::make('nonce')->default(fn () => (string) Str::uuid())->required(),
            ])
            ->action(function (Collection $records, array $data, BulkAction $action): void {
                try {
                    if ($data['mode'] === 'labels') {
                        $plans = self::preview($records);
                        if (! hash_equals(self::signature($plans), (string) ($data['digest'] ?? ''))) {
                            throw new DomainException('Выбор или данные изменились. Откройте список заново.');
                        }
                        $tasks = $drafts = $saved = $review = 0;
                        foreach ($records as $record) {
                            $plan = $plans[$record->ref_key];
                            if (isset($plan['error'])) {
                                $review++;

                                continue;
                            }
                            $result = app(FerritLabels::class)->apply($record, hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)), auth()->user());
                            $tasks += (int) (bool) $result['task'];
                            $saved += (int) ! $result['warning'];
                            $drafts += (int) $result['draft'];
                            $review += (int) ($result['warning'] && ! $result['draft']);
                        }
                        Notification::make()->title("Шаблонов сохранено: $saved · заданий 1С: $tasks")
                            ->body("Черновики без печати: $drafts. Без нового шаблона: $review. Проверьте результаты записи в «Мост 1С».")->send();

                        return;
                    }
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
