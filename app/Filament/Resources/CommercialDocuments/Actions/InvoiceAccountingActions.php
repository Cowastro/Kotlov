<?php

namespace App\Filament\Resources\CommercialDocuments\Actions;

use App\Models\CommercialDocument;
use App\Models\IntegrationProduct;
use App\Models\OneCOrderProfile;
use App\Services\CommercialDocuments\InvoiceAccounting;
use App\Services\CommercialDocuments\InvoiceCalculator;
use App\Services\Integrations\OneCBridge\OneCInvoiceExport;
use App\Services\Integrations\OneCBridge\OneCOrderExport;
use App\Services\Integrations\OneCBridge\OneCSearch;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;

final class InvoiceAccountingActions
{
    public static function calculate(): Action
    {
        return Action::make('invoice_accounting')->label('Расчёт счёта')->icon('heroicon-o-calculator')
            ->visible(fn (CommercialDocument $record): bool => app(InvoiceAccounting::class)->editable($record))
            ->modalHeading('Счёт: расчёт по правилам 1С')
            ->modalDescription('Проверьте цену без НДС и учётную единицу каждой строки. НДС округляется по строкам. Для трубы в тоннах укажите массу и цену за тонну вручную. Исходный заказ и каталог сохранятся.')
            ->modalWidth('7xl')->modalSubmitActionLabel('Сохранить расчёт счёта')
            ->fillForm(fn (CommercialDocument $record): array => ['rows' => app(InvoiceAccounting::class)->defaults($record)])
            ->schema([
                Repeater::make('rows')->label('Учётные строки счёта')->addable(false)->deletable(false)->reorderable(false)->columns(12)
                    ->schema([
                        Hidden::make('id'),
                        TextInput::make('name')->label('Наименование')->readOnly()->dehydrated(false)->columnSpan(8),
                        TextInput::make('source')->label('В исходном документе')->readOnly()->dehydrated(false)->columnSpan(4),
                        TextInput::make('accounting_quantity')->label('Учётное кол-во')->numeric()->minValue(0.001)->required()->columnSpan(2),
                        TextInput::make('accounting_unit')->label('Учётная ед.')->maxLength(32)->required()->columnSpan(2),
                        TextInput::make('net_unit_price')->label('Цена без НДС')->numeric()->minValue(0)->required()->columnSpan(3),
                        TextInput::make('discount_percent')->label('Скидка, %')->numeric()->minValue(0)->maxValue(100)->required()->columnSpan(2),
                        TextInput::make('vat_rate')->label('НДС, %')->numeric()->minValue(0)->maxValue(100)->required()->columnSpan(3),
                        Select::make('onec_integration_product_id')->label('Номенклатура 1С (для выгрузки)')->searchable()->columnSpanFull()
                            ->helperText('Можно оставить пустым: однозначную связь карточки с 1С найдём автоматически. Товары и связи каталога не создаются.')
                            ->getSearchResultsUsing(fn (string $search): array => mb_strlen(trim($search)) < 2 ? [] : IntegrationProduct::query()
                                ->whereHas('source', fn ($query) => $query->where('code', 'onec'))
                                ->where(fn ($query) => $query->whereNull('match_status')->orWhere('match_status', '!=', 'ignored'))
                                ->where(fn ($query) => OneCSearch::constrain($query, $search))->limit(30)->get()
                                ->mapWithKeys(fn (IntegrationProduct $item): array => [$item->id => $item->external_code.' · '.$item->name])->all())
                            ->getOptionLabelUsing(fn ($value): ?string => app(OneCOrderExport::class)->itemLabel($value ? (int) $value : null)),
                    ])->live(onBlur: true),
                Placeholder::make('calculated_totals')->label('Итоги после сохранения')
                    ->content(function (Get $get): string {
                        try {
                            $calculator = app(InvoiceCalculator::class);
                            $lines = array_map(fn (array $row): array => $calculator->line($row['accounting_quantity'] ?? '', $row['net_unit_price'] ?? '', $row['vat_rate'] ?? '', $row['discount_percent'] ?? 0), array_values($get('rows') ?? []));
                            $totals = $calculator->totals($lines);

                            return 'Без НДС '.$totals['net_total'].' + НДС '.$totals['vat_total'].' = '.$totals['total'];
                        } catch (DomainException) {
                            return 'Заполните количество, цену и НДС во всех строках.';
                        }
                    }),
            ])
            ->action(function (CommercialDocument $record, array $data, $livewire): void {
                try {
                    app(InvoiceAccounting::class)->save($record, array_values($data['rows']), auth()->user());
                    $livewire->record->refresh();
                    Notification::make()->success()->title('Расчёт счёта сохранён')->body('PDF и выгрузка в 1С используют одни суммы строк.')->send();
                } catch (DomainException $exception) {
                    Notification::make()->warning()->title($exception->getMessage())->send();
                }
            });
    }

    public static function export(): Action
    {
        return Action::make('invoice_export')->label('Счёт в 1С')->icon('heroicon-o-arrow-up-tray')
            ->visible(fn (CommercialDocument $record): bool => $record->type === 'invoice'
                && $record->calculation_method === InvoiceCalculator::METHOD && ! $record->onec_invoice_guid
                && ! app(InvoiceAccounting::class)->hasExport($record))
            ->modalHeading('Передать счёт в 1С — заказ клиента')
            ->modalDescription('В действующем обмене 1С счёт передаётся как непроведённый «Заказ клиента». Проверьте суммы и реквизиты. Отправка клиенту и резервирование не выполняются.')
            ->modalWidth('5xl')->modalSubmitActionLabel('Передать в 1С')
            ->schema([
                Select::make('profile_id')->label('Схема 1С')->required()->live()
                    ->options(fn (): array => OneCOrderProfile::query()->where('document', OneCOrderProfile::INVOICE)
                        ->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('contract_key')->label('Договор покупателя')->live()
                    ->options(fn (CommercialDocument $record, Get $get): array => app(OneCInvoiceExport::class)->contracts($record, (int) $get('profile_id')))
                    ->helperText('Если у покупателя несколько договоров, выберите нужный. Единственный договор подставляется автоматически.'),
                Placeholder::make('preview')->label('Проверка выгрузки')->content(function (CommercialDocument $record, Get $get): HtmlString|string {
                    if (! $get('profile_id')) {
                        return 'Выберите схему 1С для проверки.';
                    }
                    try {
                        $preview = app(OneCInvoiceExport::class)->preview($record->fresh(), (int) $get('profile_id'), auth()->user(), $get('contract_key'));

                        return new HtmlString(view('filament.commercial-documents.invoice-export-preview', ['preview' => $preview])->render());
                    } catch (DomainException $exception) {
                        return $exception->getMessage();
                    }
                }),
            ])->action(function (CommercialDocument $record, array $data, $livewire): void {
                try {
                    $task = app(OneCInvoiceExport::class)->enqueue($record, (int) $data['profile_id'], auth()->user(), $data['contract_key'] ?? null);
                    $livewire->record->refresh();
                    Notification::make()->success()->title('Счёт в очереди 1С')->body('Задача №'.$task->id.'. Результат появится в «Мост 1С».')->send();
                } catch (DomainException $exception) {
                    Notification::make()->warning()->title($exception->getMessage())->send();
                }
            });
    }
}
