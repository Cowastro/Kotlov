<?php

namespace App\Filament\Resources\CommercialDocuments\Actions;

use App\Filament\Resources\OneCOrderProfiles\OneCOrderProfileResource;
use App\Filament\Resources\Products\ProductResource;
use App\Models\CommercialDocument;
use App\Models\IntegrationProduct;
use App\Models\OneCOrderProfile;
use App\Services\CommercialDocuments\InvoiceAccounting;
use App\Services\CommercialDocuments\InvoiceCalculator;
use App\Services\Integrations\OneCBridge\InvoiceLookup;
use App\Services\Integrations\OneCBridge\OneCInvoiceExport;
use App\Services\Integrations\OneCBridge\OneCInvoiceSync;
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
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;

final class InvoiceAccountingActions
{
    public static function refreshStatus(): Action
    {
        return Action::make('invoice_status')->label('Сверить с 1С')
            ->visible(fn (CommercialDocument $record) => $record->type === 'invoice' && $record->onec_invoice_guid && auth()->user()->isAdmin())
            ->action(function (CommercialDocument $record) {
                $task = app(OneCInvoiceSync::class)->enqueue($record, auth()->user());
                Notification::make()->title($task ? 'Сверка №'.$task->id.' начата. Обновите страницу через несколько секунд.' : 'Сверка уже запущена')->send();
            });
    }

    private static function previewKey(CommercialDocument $record, ?string $token): string
    {
        return 'invoice-link:'.auth()->id().':'.$record->id.':'.hash('sha256', (string) $token);
    }

    public static function attach(): Action
    {
        return Action::make('invoice_attach')->label('Привязать заказ 1С')
            ->visible(fn (CommercialDocument $record) => $record->type === 'invoice' && ! $record->onec_invoice_guid
                && auth()->user()->isAdmin() && ! app(InvoiceAccounting::class)->hasExport($record))
            ->modalDescription('Введите номер за год счёта и нажмите «Найти». Для каждой строки 1С выберите позицию счёта. Отправленный документ сохранится без изменений.')
            ->modalSubmitActionLabel('Подтвердить привязку')
            ->schema([
                Hidden::make('token')->live(),
                TextInput::make('number')->label('Номер заказа 1С')->required()->maxLength(32)->live(onBlur: true)
                    ->afterStateUpdated(fn (Set $set) => $set('token', null))
                    ->suffixAction(Action::make('findOrder')->label('Найти')->button()
                        ->action(function (CommercialDocument $record, Get $get, Set $set) {
                            $set('token', null);
                            $set('lines', []);
                            try {
                                $plan = app(InvoiceLookup::class)->lookup($record->fresh(), auth()->user(), trim((string) $get('number')));
                                $plan['input'] = $get('number');
                                Cache::put(self::previewKey($record, $plan['token']), $plan, now()->addMinutes(10));
                                $set('token', $plan['token']);
                            } catch (DomainException $e) {
                                Notification::make()->warning()->title($e->getMessage())->send();
                            }
                        })),
                Group::make()->schema(function (CommercialDocument $record, Get $get): array {
                    $plan = Cache::get(self::previewKey($record, $get('token')));
                    if (! $plan) {
                        return [];
                    }
                    $row = $plan['row'];
                    $fields = [Placeholder::make('found')->label('Заказ 1С')->content($row['Number'].' · '.$row['Date'].' · '.$row['СуммаДокумента'].' BYN')];
                    $options = $record->items->mapWithKeys(fn ($item) => [$item->id => $item->name.' × '.$item->quantity.' · '.$item->line_total.' BYN']);
                    foreach ($plan['labels'] as $i => $label) {
                        $fields[] = Select::make('lines.'.$i)->label($label)->required()->options($options->all());
                    }

                    return $fields;
                }),
            ])->action(function (CommercialDocument $record, array $data, $livewire, Action $action) {
                $key = self::previewKey($record, $data['token'] ?? null);
                $plan = Cache::get($key);
                try {
                    if (! $plan || $plan['input'] !== $data['number']) {
                        throw new DomainException('Нажмите «Найти» и сверьте позиции.');
                    }
                    $ids = [];
                    foreach (array_keys($plan['labels']) as $i) {
                        $ids[] = (int) ($data['lines'][$i] ?? 0);
                    }
                    app(InvoiceLookup::class)->link($record, auth()->user(), $plan, $ids);
                    Cache::forget($key);
                    $livewire->record->refresh();
                    Notification::make()->success()->title('Привязан заказ '.$plan['row']['Number'])->send();
                } catch (DomainException $e) {
                    Notification::make()->warning()->title($e->getMessage())->send();
                    $action->halt();
                }
            });
    }

    public static function calculate(): Action
    {
        return Action::make('invoice_accounting')->label('Подготовить заказ для 1С')->icon('heroicon-o-calculator')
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
        return Action::make('invoice_export')->label('Создать заказ в 1С')->icon('heroicon-o-arrow-up-tray')
            ->visible(fn (CommercialDocument $record): bool => $record->type === 'invoice'
                && ($record->calculation_method === InvoiceCalculator::METHOD || (! $record->calculation_method && in_array($record->status, ['sent', 'accepted', 'paid'], true))) && ! $record->onec_invoice_guid
                && ! app(InvoiceAccounting::class)->hasExport($record))
            ->fillForm(function (CommercialDocument $record): array {
                $profiles = OneCOrderProfile::where('document', OneCOrderProfile::INVOICE)->where('is_active', true)->pluck('id');

                return ['profile_id' => $profiles->count() === 1 ? $profiles->first() : null,
                    'delivery' => app(OneCInvoiceExport::class)->delivery($record), 'choices' => app(OneCInvoiceExport::class)->suggestions($record)];
            })
            ->modalHeading('Создать заказ в 1С')
            ->modalDescription('Проверьте подбор по артикулам и полным названиям и суммы. При подтверждении выбранные карточки привяжутся к товарам сайта. Перед созданием агент проверит свободный остаток на складе. Если товара хватает на всю строку, выберет «Отгрузить», иначе — «К обеспечению». Заказ создаётся без проведения и резерва.')
            ->modalWidth('5xl')->modalSubmitActionLabel('Передать в 1С')
            ->schema([
                Select::make('delivery')->label('Способ получения в 1С')->options(['Самовывоз' => 'Самовывоз', 'ДоКлиента' => 'Доставка до клиента'])->live()->required()->helperText('Подставляется из договора к счёту, при его отсутствии — из счёта.'),
                TextInput::make('address')->label('Адрес доставки в 1С')->visible(fn (Get $get) => $get('delivery') === 'ДоКлиента')->live(onBlur: true)->maxLength(500)->required(),
                Placeholder::make('missing_profile')->hiddenLabel()
                    ->visible(fn () => ! OneCOrderProfile::where('document', OneCOrderProfile::INVOICE)->where('is_active', true)->exists())
                    ->content(new HtmlString('Нет активной схемы для счетов. В разделе <a style="text-decoration:underline" href="'.e(OneCOrderProfileResource::getUrl('index')).'">Схемы заказов 1С</a> создайте «Счёт (заказ клиента)» по образцу и укажите УНП продавца.')),
                Select::make('profile_id')->label('Схема 1С')->required()->live()
                    ->options(fn (): array => OneCOrderProfile::query()->where('document', OneCOrderProfile::INVOICE)
                        ->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('contract_key')->label('Договор покупателя')->live()
                    ->options(fn (CommercialDocument $record, Get $get): array => app(OneCInvoiceExport::class)->contracts($record, (int) $get('profile_id')))
                    ->helperText('Если у покупателя несколько договоров, выберите нужный. Единственный договор подставляется автоматически.'),
                Group::make()->schema(function (CommercialDocument $record): array {
                    $missing = app(OneCInvoiceExport::class)->unresolved($record);
                    $fields = [];
                    foreach ($missing as $item) {
                        $field = Select::make('choices.'.$item->id)->label(trim($item->name.' '.$item->sku))
                            ->required()->live()->searchable()->placeholder('Найти по коду, артикулу или названию')
                            ->getSearchResultsUsing(fn (string $search): array => $item->product_id
                                ? app(OneCOrderExport::class)->searchItems($search)
                                : IntegrationProduct::whereHas('source', fn ($q) => $q->where('code', 'onec'))
                                    ->where(fn ($q) => $q->whereNull('match_status')->orWhere('match_status', '!=', 'ignored'))
                                    ->where(fn ($q) => OneCSearch::constrain($q, $search))->limit(30)->get()
                                    ->mapWithKeys(fn ($row) => [$row->id => $row->external_code.' · '.$row->name])->all())
                            ->getOptionLabelUsing(fn ($value) => app(OneCOrderExport::class)->itemLabel($value ? (int) $value : null));
                        if ($item->product_id) {
                            $url = ProductResource::getUrl('edit', ['record' => $item->product_id, 'action' => 'onecItem']);
                            $field->helperText(new HtmlString('<a style="text-decoration:underline" target="_blank" rel="noopener" href="'.e($url).'">Нет карточки? Создать в 1С</a> · после создания откройте счёт заново'));
                        }
                        $fields[] = $field;
                    }

                    return $fields;
                }),
                Placeholder::make('preview')->label('Проверка выгрузки')->content(function (CommercialDocument $record, Get $get): HtmlString|string {
                    if (! $get('profile_id')) {
                        return 'Выберите схему 1С для проверки.';
                    }
                    try {
                        $preview = app(OneCInvoiceExport::class)->preview($record->fresh(), (int) $get('profile_id'), auth()->user(), $get('contract_key'), $get('choices') ?? [], $get('delivery'), $get('address'));

                        return new HtmlString(view('filament.commercial-documents.invoice-export-preview', ['preview' => $preview])->render());
                    } catch (DomainException $exception) {
                        return $exception->getMessage();
                    }
                }),
            ])->action(function (CommercialDocument $record, array $data, $livewire, Action $action): void {
                try {
                    $task = app(OneCInvoiceExport::class)->enqueue($record, (int) $data['profile_id'], auth()->user(), $data['contract_key'] ?? null, $data['choices'] ?? [], $data['delivery'] ?? null, $data['address'] ?? null);
                    $livewire->record->refresh();
                    Notification::make()->success()->title('Счёт в очереди 1С')->body('Задача №'.$task->id.'. Результат появится в «Мост 1С».')->send();
                } catch (DomainException $exception) {
                    Notification::make()->warning()->title($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }
}
