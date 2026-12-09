<?php

namespace App\Filament\Resources\CrmMailThreads\Actions;

use App\Models\CrmMailThread;
use App\Services\Integrations\OneCBridge\OneCInquiryDocuments;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Validation\ValidationException;

final class PreviewOneCDocuments
{
    public static function make(): Action
    {
        return Action::make('previewOneCDocuments')->label('Проверить срез 1С')->icon('heroicon-o-magnifying-glass')->color('gray')
            ->visible(fn (CrmMailThread $record) => app(OneCInquiryDocuments::class)->allowed(auth()->user(), $record))
            ->modal()->modalHeading('Сохранённые документы 1С — без запросов к серверу')->modalWidth('4xl')->modalSubmitAction(false)->modalCancelActionLabel('Закрыть')
            ->schema([
                TextInput::make('unp')->label('Точный УНП')->default(fn (CrmMailThread $record) => $record->counterparty?->unp)->live(debounce: 500),
                TextInput::make('counterparty_key')->label('Точный ID контрагента 1С')->live(debounce: 500),
                TextInput::make('document_key')->label('Точный ID документа 1С')->live(debounce: 500),
                TextInput::make('number')->label('Точный номер документа')->live(debounce: 500),
                TextInput::make('name')->label('Название — только кандидаты, если нет точного идентификатора')->live(debounce: 500),
                DatePicker::make('from')->label('С даты (Минск)')->default(fn () => now('Europe/Minsk')->subDays(7)->toDateString())->live(),
                DatePicker::make('to')->label('По дату (Минск)')->default(fn () => now('Europe/Minsk')->toDateString())->live(),
                Repeater::make('items')->label('Ожидаемые позиции для сверки')->defaultItems(0)->schema([
                    TextInput::make('sku')->label('Точный артикул KOTLOV'),
                    TextInput::make('quantity')->label('Количество')->numeric(),
                ])->live(),
                Placeholder::make('documents')->hiddenLabel()->content(function (CrmMailThread $record, Get $get) {
                    $input = collect(['unp', 'counterparty_key', 'document_key', 'number', 'name', 'from', 'to', 'items'])->mapWithKeys(fn ($key) => [$key => $get($key)])->all();
                    try {
                        $result = app(OneCInquiryDocuments::class)->preview($record->id, $input, auth()->user());
                    } catch (ValidationException $e) {
                        return 'Укажите данные для поиска: '.collect($e->errors())->flatten()->first();
                    }

                    return view('filament.crm-mail.onec-documents', ['result' => $result]);
                }),
            ]);
    }
}
