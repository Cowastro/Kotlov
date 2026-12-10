<?php

namespace App\Filament\Resources\CrmMailThreads\Actions;

use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Models\CrmMailThread;
use App\Services\CommercialDocuments\MailQuoteHandoff;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;

final class MailQuoteHandoffAction
{
    public static function make(string $type = 'quote'): Action
    {
        if (! in_array($type, ['quote', 'invoice'], true)) {
            throw new \InvalidArgumentException('Unsupported mail document type');
        }
        $invoice = $type === 'invoice';
        $name = $invoice ? 'счёт' : 'КП';

        return Action::make($invoice ? 'mail_invoice_handoff' : 'mail_quote_handoff')
            ->label(fn (CrmMailThread $record): string => app(MailQuoteHandoff::class)->linkedDocument($record, $type) ? 'Открыть '.$name : 'Подготовить '.$name)
            ->icon('heroicon-o-document-text')->color('success')
            ->extraAttributes(['class' => 'crm-thread-action crm-thread-action--quote'])
            ->visible(fn (CrmMailThread $record): bool => $record->status !== 'draft' && auth()->user()?->isManager() && (CommercialDocumentResource::canCreate() || app(MailQuoteHandoff::class)->linkedDocument($record, $type)))
            ->url(fn (CrmMailThread $record): ?string => ($doc = app(MailQuoteHandoff::class)->linkedDocument($record, $type)) ? CommercialDocumentResource::getUrl('view', ['record' => $doc]) : null)
            ->modalHeading($invoice ? 'Подготовить счёт из переписки' : 'Перенос в КП и счета')->modalWidth('5xl')
            ->modalDescription('Проверьте строки по переписке. Откроется штатная форма '.($invoice ? 'счёта' : 'КП').'. Документ, договор и письмо автоматически не создаются.')
            ->fillForm(fn (CrmMailThread $record): array => app(MailQuoteHandoff::class)->prepare($record) + ['reviewed' => false])
            ->schema([
                Hidden::make('source')->dehydrated(false),
                Placeholder::make('source_hint')->label('Источник')->content(fn (Get $get) => $get('source')),
                Select::make('currency')->label('Валюта согласованной цены')->options(array_combine(['BYN', 'RUB', 'EUR', 'USD', 'PLN'], ['BYN', 'RUB', 'EUR', 'USD', 'PLN']))->required(),
                Repeater::make('items')->label('Позиции — сверить с письмом')->defaultItems(0)->minItems(1)->columns(4)->schema([
                    Hidden::make('product_id'), TextInput::make('name')->label('Наименование')->required()->columnSpan(2),
                    TextInput::make('sku')->label('Артикул, если подтверждён')->nullable(),
                    TextInput::make('unit')->label('Единица')->required(),
                    TextInput::make('quantity')->label('Количество')->numeric()->minValue(0.001)->required(),
                    TextInput::make('unit_price')->label('Цена за единицу')->numeric()->minValue(0)->required(),
                    TextInput::make('discount_percent')->label('Скидка, %')->numeric()->minValue(0)->maxValue(100)->default(0),
                    TextInput::make('vat_rate')->label('НДС, % — проверить')->numeric()->minValue(0)->nullable(),
                ]),
                Checkbox::make('reviewed')->label('Сверил состав, количество, цены и валюту с согласованным предложением')->accepted()->required(),
            ])
            ->modalSubmitActionLabel($invoice ? 'Открыть форму счёта' : 'Открыть форму КП')
            ->action(function (CrmMailThread $record, array $data) use ($type, $invoice) {
                $handoff = app(MailQuoteHandoff::class);
                if ($doc = $handoff->linkedDocument($record, $type)) {
                    return redirect(CommercialDocumentResource::getUrl('view', ['record' => $doc]));
                }
                $handoff->stage($record, $data, $type);

                return redirect(CommercialDocumentResource::getUrl('create', ['mail_thread' => $record->id] + ($invoice ? ['mail_document_type' => 'invoice'] : [])));
            });
    }
}
